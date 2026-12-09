"""
FlixGrab OTT Background Daemon - Main Service
Servicio en segundo plano que:
1. Expone un micro-servidor HTTP embebido (/trigger, /jobs, /cancel, /health) para ejecución
   inmediata (< 10 ms) cuando Laravel inserta una tarea en `download_jobs`.
2. Monitorea `download_jobs` y `ott_download_tasks` como respaldo automático.
3. Ejecuta descargas concurrentes reportando progreso real en MySQL.
"""

import os
import re
import sys
import json
import time
import queue
import random
import shutil
import signal
import logging
import argparse
import tempfile
import subprocess
import threading
import ctypes
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from typing import Any, Callable, Optional

import requests

# Cargar configuración interna
from config import (
    PID_FILE,
    LOG_FILE,
    MEDIA_DIR,
    DOWNLOADS_DIR,
    POLL_INTERVAL_SECONDS,
    MAX_CONCURRENT_DOWNLOADS,
    DAEMON_HTTP_HOST,
    DAEMON_HTTP_PORT,
    DAEMON_SECRET,
)
from db import (
    get_connected_accounts,
    get_pending_tasks,
    get_queued_download_jobs,
    get_download_job,
    claim_download_job,
    mark_download_job_cancelled,
    get_connection,
)
from downloader import FlixGrabDownloader, DownloadJobExecutor
from ott_scraper import sync_auto_downloads_for_account

# Configuración de Logging profesional
logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] [%(name)s] %(message)s",
    handlers=[
        logging.FileHandler(LOG_FILE, encoding="utf-8"),
        logging.StreamHandler(sys.stdout),
    ],
)
logger = logging.getLogger("FlixGrabDaemon")

running = True
wakeup_event = threading.Event()
urgent_queue: "queue.Queue[Any]" = queue.Queue()
remote_ingest_queue: "queue.Queue[dict[str, Any]]" = queue.Queue()
cancelled_refs: set = set()
cancelled_lock = threading.Lock()
active_futures_lock = threading.Lock()
active_job_ids: set = set()

# Parámetros de resiliencia, almacenamiento y Session-Based Ingestion
MIN_FREE_DISK_GB = float(os.getenv("MIN_FREE_DISK_GB", "2.0"))
MAX_DOWNLOAD_RETRIES = max(1, int(os.getenv("MAX_DOWNLOAD_RETRIES", "3")))
RETRY_BASE_DELAY_SECONDS = float(os.getenv("RETRY_BASE_DELAY_SECONDS", "5.0"))
AUTH_WORKER_URL = os.getenv("AUTH_WORKER_URL", "http://auth_worker:4000").rstrip("/")
LOCAL_HLS_STORAGE_DIR = Path(os.getenv("LOCAL_HLS_STORAGE_DIR", str(MEDIA_DIR)))
YTDLP_BINARY = os.getenv("YTDLP_PATH", "yt-dlp")
FFMPEG_BINARY = os.getenv("FFMPEG_PATH", "ffmpeg")
HLS_CONVERTER_SCRIPT = Path(
    os.getenv(
        "HLS_CONVERTER_SCRIPT",
        str(Path(__file__).resolve().parent.parent / "scripts" / "convert_to_hls.sh"),
    )
)

RETRYABLE_EXCEPTIONS = (
    ConnectionError,
    TimeoutError,
    OSError,
    requests.RequestException,
    subprocess.TimeoutExpired,
    subprocess.CalledProcessError,
)


def check_disk_space(target_path: Optional[Path] = None, min_free_gb: float = MIN_FREE_DISK_GB) -> tuple[bool, float]:
    """
    Verifica el espacio libre en disco antes de iniciar una ingesta o descarga.
    Retorna (hay_espacio_suficiente, gigabytes_libres).
    """
    check_path = Path(target_path or LOCAL_HLS_STORAGE_DIR)
    while not check_path.exists() and check_path.parent != check_path:
        check_path = check_path.parent

    usage = shutil.disk_usage(check_path)
    free_gb = usage.free / (1024 ** 3)
    return free_gb >= min_free_gb, round(free_gb, 2)


def _sleep_with_cancel(seconds: float, is_cancelled_fn: Optional[Callable[[], bool]] = None) -> bool:
    """Espera de backoff interrumpible si se cancela la tarea o se detiene el daemon."""
    deadline = time.time() + max(0.0, seconds)
    while time.time() < deadline:
        if not running or (is_cancelled_fn and is_cancelled_fn()):
            return False
        time.sleep(min(0.5, max(0.05, deadline - time.time())))
    return running and not (is_cancelled_fn and is_cancelled_fn())


def _is_retryable_error(exc: Exception) -> bool:
    """Determina si una excepción corresponde a un fallo transitorio de red/conexión."""
    if isinstance(exc, RETRYABLE_EXCEPTIONS):
        return True
    msg = str(exc).lower()
    transient_markers = (
        "connection",
        "timed out",
        "timeout",
        "temporarily unavailable",
        "network",
        "reset by peer",
        "broken pipe",
        "502",
        "503",
        "504",
        "http error 5",
    )
    return any(marker in msg for marker in transient_markers)


def _run_with_retries(
    operation_name: str,
    fn: Callable[[], Any],
    max_retries: int = MAX_DOWNLOAD_RETRIES,
    base_delay: float = RETRY_BASE_DELAY_SECONDS,
    is_cancelled_fn: Optional[Callable[[], bool]] = None,
) -> Any:
    """Ejecuta una operación con reintentos automáticos y backoff exponencial ante fallos de conexión."""
    last_exc: Optional[Exception] = None
    for attempt in range(1, max_retries + 1):
        if not running or (is_cancelled_fn and is_cancelled_fn()):
            raise RuntimeError(f"Operación '{operation_name}' cancelada antes del intento {attempt}.")
        try:
            return fn()
        except Exception as exc:
            last_exc = exc
            if attempt >= max_retries or not _is_retryable_error(exc):
                logger.error(
                    f"[{operation_name}] Falló definitivamente en intento {attempt}/{max_retries}: {exc}"
                )
                raise

            delay = (base_delay * (2 ** (attempt - 1))) + random.uniform(0.25, 1.5)
            logger.warning(
                f"[{operation_name}] Fallo transitorio en intento {attempt}/{max_retries} ({exc}). "
                f"Reintentando en {delay:.1f}s..."
            )
            if not _sleep_with_cancel(delay, is_cancelled_fn):
                raise RuntimeError(f"Operación '{operation_name}' cancelada durante espera de reintento.")

    if last_exc:
        raise last_exc
    return None


def _sanitize_slug(title: str) -> str:
    slug = re.sub(r"[^a-zA-Z0-9_-]+", "-", (title or "").strip().lower()).strip("-")
    return (slug or f"media-{int(time.time())}")[:120]


def _fetch_session_cookies(session_id: str) -> list[dict[str, Any]]:
    """Obtiene cookies de sesión JSON desde el servicio auth-worker."""
    endpoints = [
        f"{AUTH_WORKER_URL}/sessions/{session_id}/cookies",
        f"{AUTH_WORKER_URL}/cookies/{session_id}",
    ]
    last_error = "No response"
    for endpoint in endpoints:
        try:
            resp = requests.get(endpoint, headers={"Accept": "application/json"}, timeout=20)
            if resp.status_code == 200:
                payload = resp.json()
                cookies = payload.get("cookies") if isinstance(payload, dict) else payload
                if isinstance(cookies, list) and cookies:
                    return [c for c in cookies if isinstance(c, dict)]
            last_error = f"HTTP {resp.status_code} ({endpoint})"
        except requests.RequestException as exc:
            last_error = str(exc)
            raise
    raise RuntimeError(f"No se pudieron obtener cookies de sesión '{session_id}' desde auth-worker: {last_error}")


def _write_netscape_cookies(cookies: list[dict[str, Any]], cookie_file: Path) -> None:
    lines = ["# Netscape HTTP Cookie File", "# FlixHN Session-Based Ingestion", ""]
    for c in cookies:
        domain = str(c.get("domain", ""))
        name = str(c.get("name", ""))
        value = str(c.get("value", ""))
        if not domain or not name:
            continue
        include_subdomains = "TRUE" if domain.startswith(".") else "FALSE"
        c_path = str(c.get("path", "/"))
        secure = "TRUE" if c.get("secure") else "FALSE"
        raw_exp = c.get("expires", c.get("expirationDate", 0))
        try:
            expires = str(int(float(raw_exp))) if float(raw_exp) > 0 else "0"
        except (TypeError, ValueError):
            expires = "0"
        lines.append("\t".join([domain, include_subdomains, c_path, secure, expires, name, value]))

    if len(lines) <= 3:
        raise RuntimeError("El payload de auth-worker no contiene cookies válidas.")

    cookie_file.write_text("\n".join(lines) + "\n", encoding="utf-8")
    try:
        os.chmod(cookie_file, 0o600)
    except OSError:
        pass


def execute_remote_media_ingestion(job: dict[str, Any]) -> dict[str, Any]:
    """
    Ejecuta un pipeline completo de Session-Based Ingestion (OTT Provider Agnostic):
    1. Verifica espacio libre en disco.
    2. Obtiene cookies desde auth-worker con reintentos automáticos.
    3. Descarga el Remote Media Source a un MP4 temporal con yt-dlp.
    4. Convierte el MP4 a Local HLS Storage mediante scripts/convert_to_hls.sh o ffmpeg.
    5. Publica los archivos finales en /var/www/html/storage/media/{title}/.
    """
    url = str(job.get("url") or "").strip()
    session_id = str(job.get("session_id") or "").strip()
    title = str(job.get("title") or "").strip() or f"media-{int(time.time())}"
    multi_bitrate = bool(job.get("multi_bitrate", True))

    if not url.startswith(("http://", "https://")):
        raise ValueError("URL de Remote Media Source inválida.")
    if not session_id:
        raise ValueError("session_id es obligatorio para Session-Based Ingestion.")

    has_space, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
    if not has_space:
        raise RuntimeError(
            f"Espacio insuficiente en Local HLS Storage ({free_gb:.2f} GB libres, "
            f"mínimo requerido {MIN_FREE_DISK_GB:.2f} GB)."
        )

    slug = _sanitize_slug(title)
    work_dir = Path(tempfile.mkdtemp(prefix="flixhn_ingest_"))
    cookie_file = work_dir / "cookies.txt"
    temp_mp4 = work_dir / "source.mp4"
    temp_hls_dir = work_dir / "hls"
    temp_hls_dir.mkdir(parents=True, exist_ok=True)

    try:
        logger.info(f"[RemoteIngest] Iniciando ingesta para '{title}' (session={session_id}, libre={free_gb:.2f} GB)")

        cookies = _run_with_retries(
            f"AuthWorker:{session_id}",
            lambda: _fetch_session_cookies(session_id),
        )
        _write_netscape_cookies(cookies, cookie_file)

        def _download_step():
            cmd = [
                YTDLP_BINARY,
                "--cookies", str(cookie_file),
                "--no-playlist",
                "--retries", "5",
                "--fragment-retries", "10",
                "-f", "bv*[ext=mp4]+ba[ext=m4a]/b[ext=mp4]/bv*+ba/b",
                "--merge-output-format", "mp4",
                "-o", str(temp_mp4),
                url,
            ]
            subprocess.run(cmd, check=True, capture_output=True, text=True, timeout=3600)

        _run_with_retries(f"YtDlp:{slug}", _download_step)

        if not temp_mp4.exists() or temp_mp4.stat().st_size < 1024:
            raise RuntimeError("El archivo temporal MP4 no fue generado correctamente por yt-dlp.")

        if HLS_CONVERTER_SCRIPT.exists() and sys.platform != "win32":
            hls_cmd = ["bash", str(HLS_CONVERTER_SCRIPT), str(temp_mp4), str(temp_hls_dir), "multi" if multi_bitrate else "single"]
        else:
            hls_cmd = [
                FFMPEG_BINARY,
                "-y",
                "-i", str(temp_mp4),
                "-c:v", "libx264",
                "-c:a", "aac",
                "-hls_time", "6",
                "-hls_list_size", "0",
                "-hls_segment_filename", str(temp_hls_dir / "segment_%05d.ts"),
                "-f", "hls",
                str(temp_hls_dir / "index.m3u8"),
            ]

        subprocess.run(hls_cmd, check=True, capture_output=True, text=True, timeout=7200)

        LOCAL_HLS_STORAGE_DIR.mkdir(parents=True, exist_ok=True)
        final_dir = LOCAL_HLS_STORAGE_DIR / slug
        if final_dir.exists():
            shutil.rmtree(final_dir)
        shutil.copytree(temp_hls_dir, final_dir)

        playlist = "master.m3u8" if (final_dir / "master.m3u8").exists() else "index.m3u8"
        logger.info(f"[RemoteIngest] Completado '{title}' -> {final_dir / playlist}")
        return {
            "status": "completed",
            "title": title,
            "slug": slug,
            "storage_path": str(final_dir),
            "playlist": str(final_dir / playlist),
        }
    finally:
        shutil.rmtree(work_dir, ignore_errors=True)


def signal_handler(signum, frame):
    """Manejo de señales de detención para cierre ordenado."""
    global running
    logger.info("Recibida señal de detención. Cerrando FlixGrab Daemon de forma segura...")
    running = False
    wakeup_event.set()


signal.signal(signal.SIGINT, signal_handler)
signal.signal(signal.SIGTERM, signal_handler)


def _is_job_cancelled(job_db_id: int, job_uuid: Optional[str] = None) -> bool:
    with cancelled_lock:
        if job_db_id in cancelled_refs or str(job_db_id) in cancelled_refs:
            return True
        if job_uuid and job_uuid in cancelled_refs:
            return True
    return not running


def _clear_cancelled(job_db_id: int, job_uuid: Optional[str] = None):
    with cancelled_lock:
        cancelled_refs.discard(job_db_id)
        cancelled_refs.discard(str(job_db_id))
        if job_uuid:
            cancelled_refs.discard(job_uuid)


def _execute_download_job_worker(job_dict: dict):
    job_db_id = int(job_dict["id"])
    job_uuid = job_dict.get("job_id")
    cancel_check = lambda: _is_job_cancelled(job_db_id, job_uuid)

    try:
        has_space, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
        if not has_space:
            logger.error(
                f"DownloadJob #{job_db_id} omitido por espacio insuficiente en disco "
                f"({free_gb:.2f} GB libres < {MIN_FREE_DISK_GB:.2f} GB requeridos)."
            )
            return

        def _run_attempt():
            executor = DownloadJobExecutor(
                job_dict,
                is_cancelled_fn=cancel_check,
            )
            executor.execute()

        _run_with_retries(
            operation_name=f"DownloadJob #{job_db_id}",
            fn=_run_attempt,
            max_retries=MAX_DOWNLOAD_RETRIES,
            base_delay=RETRY_BASE_DELAY_SECONDS,
            is_cancelled_fn=cancel_check,
        )
    except Exception as exc:
        logger.error(f"Error inesperado ejecutando DownloadJob #{job_db_id}: {exc}")
    finally:
        _clear_cancelled(job_db_id, job_uuid)
        with active_futures_lock:
            active_job_ids.discard(job_db_id)


def _submit_download_job(executor_pool: ThreadPoolExecutor, job_ref: Any) -> bool:
    """Verifica espacio en disco, reclama atómicamente una tarea en `download_jobs` y la envía al pool."""
    has_space, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
    if not has_space:
        logger.warning(
            f"Cola en pausa temporal: espacio libre insuficiente ({free_gb:.2f} GB < {MIN_FREE_DISK_GB:.2f} GB). "
            f"No se despachará job={job_ref}."
        )
        return False

    claimed = claim_download_job(job_ref)
    if not claimed:
        return False

    job_db_id = int(claimed["id"])
    with active_futures_lock:
        if job_db_id in active_job_ids:
            return False
        active_job_ids.add(job_db_id)

    _clear_cancelled(job_db_id, claimed.get("job_id"))
    logger.info(f"Despachando DownloadJob #{job_db_id} ('{claimed.get('title')}') al pool de descarga inmediata.")
    executor_pool.submit(_execute_download_job_worker, claimed)
    return True


def _execute_remote_ingest_worker(job: dict[str, Any]):
    title = job.get("title") or job.get("url")
    try:
        execute_remote_media_ingestion(job)
    except Exception as exc:
        logger.error(f"[RemoteIngest] Error procesando '{title}': {exc}")


class ImmediateTriggerHandler(BaseHTTPRequestHandler):
    """Micro-servidor HTTP ligero para recibir notificaciones instantáneas desde Laravel."""

    def _reply(self, status_code: int, payload: dict):
        body = json.dumps(payload, ensure_ascii=False, default=str).encode("utf-8")
        self.send_response(status_code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _is_authorized(self) -> bool:
        if not DAEMON_SECRET:
            return True
        return self.headers.get("X-FlixGrab-Token", "") == DAEMON_SECRET

    def do_GET(self):
        path = self.path.split("?", 1)[0].rstrip("/") or "/"
        if path == "/health":
            disk_ok, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
            self._reply(200, {
                "status": "healthy" if disk_ok else "degraded",
                "service": "FlixGrab OTT Background Daemon",
                "pid": os.getpid(),
                "downloads_dir": str(DOWNLOADS_DIR),
                "local_hls_storage": str(LOCAL_HLS_STORAGE_DIR),
                "disk_free_gb": free_gb,
                "min_free_disk_gb": MIN_FREE_DISK_GB,
                "disk_space_ok": disk_ok,
                "max_retries": MAX_DOWNLOAD_RETRIES,
                "timestamp": datetime.now().isoformat(),
            })
            return

        if path.startswith("/jobs/"):
            job_ref = path.split("/jobs/", 1)[1].split("/", 1)[0]
            job = get_download_job(job_ref)
            if not job:
                self._reply(404, {"success": False, "message": "Trabajo no encontrado"})
            else:
                self._reply(200, {"success": True, "job": job})
            return

        self._reply(404, {"success": False, "message": "Ruta no encontrada"})

    def do_POST(self):
        if not self._is_authorized():
            self._reply(401, {"success": False, "message": "Token inválido"})
            return

        path = self.path.split("?", 1)[0].rstrip("/")
        length = int(self.headers.get("Content-Length", 0))
        raw = self.rfile.read(length).decode("utf-8", errors="replace") if length > 0 else "{}"
        try:
            body = json.loads(raw) if raw.strip() else {}
        except Exception:
            self._reply(400, {"success": False, "message": "JSON inválido"})
            return

        # Encolado directo de Session-Based Ingestion (Remote Media Source -> Local HLS Storage)
        if path == "/ingest":
            remote_url = body.get("url")
            session_id = body.get("session_id")
            if not remote_url or not session_id:
                self._reply(400, {"success": False, "message": "Los campos 'url' y 'session_id' son obligatorios."})
                return

            disk_ok, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
            if not disk_ok:
                self._reply(507, {
                    "success": False,
                    "message": f"Espacio insuficiente en disco ({free_gb:.2f} GB libres < {MIN_FREE_DISK_GB:.2f} GB).",
                })
                return

            remote_ingest_queue.put({
                "url": remote_url,
                "session_id": session_id,
                "title": body.get("title"),
                "multi_bitrate": body.get("multi_bitrate", True),
            })
            wakeup_event.set()
            logger.info(f"[HTTP /ingest] Encolada ingesta remota para session={session_id}")
            self._reply(202, {
                "success": True,
                "message": "Ingesta remota encolada para procesamiento HLS.",
                "disk_free_gb": free_gb,
            })
            return

        # Disparo inmediato: compatible con /trigger y /jobs
        if path in ("/trigger", "/jobs"):
            job_ref = body.get("id") or body.get("job_id")
            if job_ref is not None:
                urgent_queue.put(job_ref)
            wakeup_event.set()
            logger.info(f"[HTTP {path}] Señal de ejecución inmediata recibida para job={job_ref}")
            self._reply(202, {
                "success": True,
                "message": "Daemon notificado para ejecución inmediata.",
                "job_ref": job_ref,
            })
            return

        # Cancelación inmediata: compatible con /cancel y /jobs/{id}/cancel
        if path == "/cancel" or (path.startswith("/jobs/") and path.endswith("/cancel")):
            job_ref = body.get("id") or body.get("job_id")
            if job_ref is None and path.startswith("/jobs/"):
                parts = path.split("/")
                if len(parts) >= 3:
                    job_ref = parts[2]

            if job_ref is not None:
                with cancelled_lock:
                    cancelled_refs.add(job_ref)
                    cancelled_refs.add(str(job_ref))
                    if body.get("job_id"):
                        cancelled_refs.add(str(body["job_id"]))
                try:
                    mark_download_job_cancelled(job_ref)
                except Exception as e:
                    logger.warning(f"Error marcando cancelación en BD para {job_ref}: {e}")

            self._reply(200, {"success": True, "message": "Cancelación registrada.", "job_ref": job_ref})
            return

        self._reply(404, {"success": False, "message": "Ruta no encontrada"})

    def log_message(self, format, *args):
        logger.debug("TriggerHTTP: " + (format % args))


def start_trigger_server() -> Optional[ThreadingHTTPServer]:
    """Inicia el micro-servidor HTTP embebido en un hilo daemon sin bloquear el bucle principal."""
    try:
        server = ThreadingHTTPServer((DAEMON_HTTP_HOST, DAEMON_HTTP_PORT), ImmediateTriggerHandler)
        thread = threading.Thread(target=server.serve_forever, name="FlixGrabTriggerHTTP", daemon=True)
        thread.start()
        logger.info(f"  Trigger HTTP Activo: http://{DAEMON_HTTP_HOST}:{DAEMON_HTTP_PORT}/trigger")
        return server
    except OSError as e:
        logger.warning(
            f"No se pudo enlazar Trigger HTTP en {DAEMON_HTTP_HOST}:{DAEMON_HTTP_PORT} ({e}). "
            "El daemon continuará operando mediante sondeo en MySQL."
        )
        return None


def is_pid_active(pid: int) -> bool:
    """Comprueba si un proceso sigue activo usando la API nativa del SO."""
    if pid <= 0:
        return False

    if sys.platform == "win32":
        try:
            PROCESS_QUERY_LIMITED_INFORMATION = 0x1000
            SYNCHRONIZE = 0x00100000
            handle = ctypes.windll.kernel32.OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION | SYNCHRONIZE, False, pid)
            if handle:
                exit_code = ctypes.c_ulong()
                ctypes.windll.kernel32.GetExitCodeProcess(handle, ctypes.byref(exit_code))
                ctypes.windll.kernel32.CloseHandle(handle)
                return exit_code.value == 259  # STILL_ACTIVE
            return False
        except Exception:
            return False
    else:
        try:
            os.kill(pid, 0)
            return True
        except (OSError, ProcessLookupError):
            return False


def is_daemon_running() -> tuple[bool, int]:
    """Comprueba si el proceso daemon está activo a partir del archivo PID."""
    if not PID_FILE.exists():
        return False, 0

    try:
        pid = int(PID_FILE.read_text().strip())
        if is_pid_active(pid):
            return True, pid
    except Exception:
        pass

    try:
        PID_FILE.unlink(missing_ok=True)
    except Exception:
        pass

    return False, 0


def write_pid_file():
    """Registra el PID del proceso actual."""
    PID_FILE.write_text(str(os.getpid()))


def remove_pid_file():
    """Elimina el archivo PID al terminar."""
    try:
        PID_FILE.unlink(missing_ok=True)
    except Exception:
        pass


def run_daemon_loop(run_once: bool = False):
    """
    Bucle principal reactivo del servicio en segundo plano:
    1. Despierta inmediatamente (< 10 ms) ante cualquier POST /trigger desde Laravel.
    2. Procesa `download_jobs` pendientes en un ThreadPool concurrente.
    3. Mantiene la sincronización periódica de cuentas OTT y `ott_download_tasks`.
    """
    global running
    logger.info("=======================================================")
    logger.info("  FlixGrab OTT Background Daemon - INICIADO EXITOSAMENTE")
    logger.info(f"  PID: {os.getpid()} | Sondeo respaldo: {POLL_INTERVAL_SECONDS}s | Workers: {MAX_CONCURRENT_DOWNLOADS}")
    logger.info(f"  Carpeta de descargas: {DOWNLOADS_DIR}")
    logger.info(f"  Ruta de Logs: {LOG_FILE}")
    logger.info("=======================================================")

    write_pid_file()
    trigger_server = None if run_once else start_trigger_server()
    executor_pool = ThreadPoolExecutor(max_workers=max(1, MAX_CONCURRENT_DOWNLOADS), thread_name_prefix="DownloadWorker")

    try:
        last_account_check = 0.0

        while running:
            now = time.time()

            # 1. Procesar inmediatamente cualquier job disparado por HTTP (/trigger o /jobs)
            while True:
                try:
                    urgent_ref = urgent_queue.get_nowait()
                except queue.Empty:
                    break
                try:
                    _submit_download_job(executor_pool, urgent_ref)
                except Exception as e:
                    logger.error(f"Error procesando trigger inmediato para job={urgent_ref}: {e}")

            # 1b. Procesar cola de Session-Based Ingestion (/ingest)
            while True:
                try:
                    ingest_job = remote_ingest_queue.get_nowait()
                except queue.Empty:
                    break
                disk_ok, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
                if not disk_ok:
                    logger.warning(
                        f"[RemoteIngest] Espacio insuficiente ({free_gb:.2f} GB < {MIN_FREE_DISK_GB:.2f} GB). "
                        "Re-encolando tarea para siguiente ciclo."
                    )
                    remote_ingest_queue.put(ingest_job)
                    break
                executor_pool.submit(_execute_remote_ingest_worker, ingest_job)

            # 2. Respaldo: recoger cualquier fila QUEUED en `download_jobs`
            try:
                queued_jobs = get_queued_download_jobs(limit=MAX_CONCURRENT_DOWNLOADS * 2)
                for job in queued_jobs:
                    if not running:
                        break
                    _submit_download_job(executor_pool, job["id"])
            except Exception as e:
                logger.error(f"Error consultando download_jobs: {e}")

            # 3. Monitoreo de cuentas OTT conectadas cada 30 segundos
            if (now - last_account_check) >= 30.0:
                try:
                    accounts = get_connected_accounts()
                    for acc in accounts:
                        if acc.get("auto_download"):
                            queued = sync_auto_downloads_for_account(acc)
                            if queued > 0:
                                logger.info(f"[{acc['provider']}] {queued} nuevos estrenos encolados para descarga automática.")
                    last_account_check = now
                except Exception as e:
                    logger.warning(f"Error verificando cuentas OTT: {e}")

            # 4. Compatibilidad: procesar cola heredada `ott_download_tasks`
            try:
                disk_ok, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
                if not disk_ok:
                    logger.warning(
                        f"Saltando ott_download_tasks por espacio en disco insuficiente "
                        f"({free_gb:.2f} GB libres < {MIN_FREE_DISK_GB:.2f} GB)."
                    )
                else:
                    tasks = get_pending_tasks()
                    if tasks:
                        logger.info(f"Encontradas {len(tasks)} tareas en ott_download_tasks.")
                        for task in tasks:
                            if not running:
                                break
                            _run_with_retries(
                                operation_name=f"OttTask #{task.get('id')}",
                                fn=lambda t=task: FlixGrabDownloader(t).execute(),
                                max_retries=MAX_DOWNLOAD_RETRIES,
                                base_delay=RETRY_BASE_DELAY_SECONDS,
                            )
            except Exception as e:
                logger.error(f"Error procesando ott_download_tasks: {e}")

            if run_once:
                logger.info("Ejecución única finalizada (run_once).")
                break

            # 5. Espera reactiva: despierta instantáneamente con wakeup_event.set() o al cumplirse POLL_INTERVAL_SECONDS
            wakeup_event.wait(timeout=POLL_INTERVAL_SECONDS)
            wakeup_event.clear()

    finally:
        if trigger_server is not None:
            try:
                trigger_server.shutdown()
                trigger_server.server_close()
            except Exception:
                pass
        executor_pool.shutdown(wait=False)
        remove_pid_file()
        logger.info("FlixGrab OTT Background Daemon DETENIDO.")


def start_daemon_background():
    """Lanza el daemon como proceso en segundo plano desacoplado en Windows o Linux."""
    active, pid = is_daemon_running()
    if active:
        print(f"[!] FlixGrab Daemon ya se encuentra en ejecución con PID {pid}.")
        return

    script_path = Path(__file__).resolve()
    python_exe = sys.executable

    if sys.platform == "win32":
        creation_flags = 0x08000000 | 0x00000200  # CREATE_NO_WINDOW | CREATE_NEW_PROCESS_GROUP
        proc = subprocess.Popen(
            [python_exe, str(script_path), "run"],
            creationflags=creation_flags,
            close_fds=True,
        )
        print(f"[+] FlixGrab Daemon iniciado en segundo plano con PID {proc.pid}.")
    else:
        proc = subprocess.Popen(
            [python_exe, str(script_path), "run"],
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            start_new_session=True,
        )
        print(f"[+] FlixGrab Daemon iniciado en segundo plano con PID {proc.pid}.")


def stop_daemon():
    """Detiene el proceso del daemon en ejecución."""
    active, pid = is_daemon_running()
    if not active:
        print("[-] FlixGrab Daemon no está en ejecución.")
        return

    try:
        print(f"[*] Deteniendo FlixGrab Daemon (PID {pid})...")
        if sys.platform == "win32":
            subprocess.run(["taskkill", "/F", "/PID", str(pid)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        else:
            os.kill(pid, signal.SIGTERM)
            time.sleep(1)
            if is_pid_active(pid):
                os.kill(pid, signal.SIGKILL)
        print("[+] FlixGrab Daemon detenido correctamente.")
    except Exception as e:
        print(f"[-] Error deteniendo daemon: {e}")
    finally:
        remove_pid_file()


def print_status():
    """Muestra el estado detallado del servicio en consola o para consumo de API."""
    active, pid = is_daemon_running()
    status_str = "ACTIVO (En segundo plano)" if active else "DETENIDO"

    accounts = []
    pending_tasks = []
    queued_jobs = []
    completed_count = 0
    ready_jobs_count = 0
    try:
        accounts = get_connected_accounts()
        pending_tasks = get_pending_tasks()
        queued_jobs = get_queued_download_jobs()
        conn = get_connection()
        cur = conn.cursor()
        cur.execute("SELECT COUNT(*) FROM ott_download_tasks WHERE status = 'completed'")
        completed_count = cur.fetchone()[0]
        cur.execute("SELECT COUNT(*) FROM download_jobs WHERE status = 'READY'")
        ready_jobs_count = cur.fetchone()[0]
        cur.close()
        conn.close()
    except Exception:
        pass

    print("--------------------------------------------------")
    print("  FlixGrab OTT Background Daemon - Estado Actual")
    print("--------------------------------------------------")
    print(f"  Estado del Servicio:  {status_str}")
    if active:
        print(f"  PID:                  {pid}")
    print(f"  Trigger HTTP:         http://{DAEMON_HTTP_HOST}:{DAEMON_HTTP_PORT}/trigger")
    print(f"  Cuentas Conectadas:   {len(accounts)} {[a['provider'] for a in accounts]}")
    print(f"  download_jobs Cola:   {len(queued_jobs)} | Completados: {ready_jobs_count}")
    print(f"  OTT Tasks Cola:       {len(pending_tasks)} | Completados: {completed_count}")
    print(f"  Archivo de Logs:      {LOG_FILE}")
    print("--------------------------------------------------")


def main():
    parser = argparse.ArgumentParser(description="FlixGrab OTT Background Daemon Manager")
    parser.add_argument("action", choices=["run", "start", "stop", "status", "restart", "run-once"], help="Acción a realizar")
    args = parser.parse_args()

    if args.action == "run":
        run_daemon_loop(run_once=False)
    elif args.action == "run-once":
        run_daemon_loop(run_once=True)
    elif args.action == "start":
        start_daemon_background()
    elif args.action == "stop":
        stop_daemon()
    elif args.action == "restart":
        stop_daemon()
        time.sleep(1)
        start_daemon_background()
    elif args.action == "status":
        print_status()


if __name__ == "__main__":
    main()

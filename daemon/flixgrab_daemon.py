"""
FlixGrab OTT Background Daemon - Main Service
Servicio en segundo plano que:
1. Expone un micro-servidor HTTP embebido (/trigger, /ingest, /jobs, /queue, /cancel, /health)
   para ejecución inmediata (< 10 ms) cuando Laravel inserta una tarea.
2. Gestiona una cola de trabajos con reintentos automáticos y backoff exponencial con jitter
   ante errores de red (IncompleteRead, ConnectionError, timeouts, HTTP 5xx).
3. Ejecuta descargas concurrentes con soporte opcional de límite de velocidad (--limit-rate),
   validación de integridad con ffprobe y publicación atómica hacia Local HLS Storage.
"""

import os
import re
import sys
import json
import time
import heapq
import queue
import random
import shutil
import signal
import uuid
import logging
import argparse
import tempfile
import subprocess
import threading
import ctypes
from concurrent.futures import ThreadPoolExecutor
from dataclasses import dataclass, field
from datetime import datetime
from http.client import IncompleteRead as HttpIncompleteRead
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from typing import Any, Callable, Optional

import requests

try:
    from urllib3.exceptions import (
        IncompleteRead as Urllib3IncompleteRead,
        ProtocolError as Urllib3ProtocolError,
        ReadTimeoutError as Urllib3ReadTimeoutError,
    )
except ImportError:
    Urllib3IncompleteRead = HttpIncompleteRead  # type: ignore[misc,assignment]
    Urllib3ProtocolError = ConnectionError  # type: ignore[misc,assignment]
    Urllib3ReadTimeoutError = TimeoutError  # type: ignore[misc,assignment]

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
    mark_download_job_failed,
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
cancelled_refs: set = set()
cancelled_lock = threading.Lock()
active_futures_lock = threading.Lock()
active_job_ids: set = set()

# Parámetros de resiliencia, límite de velocidad y Session-Based Ingestion
DEFAULT_USER_AGENT = (
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
    "AppleWebKit/537.36 (KHTML, like Gecko) "
    "Chrome/120.0.0.0 Safari/537.36"
)
MIN_FREE_DISK_GB = float(os.getenv("MIN_FREE_DISK_GB", "2.0"))
MAX_DOWNLOAD_RETRIES = max(1, int(os.getenv("MAX_DOWNLOAD_RETRIES", "3")))
RETRY_BASE_DELAY_SECONDS = max(0.5, float(os.getenv("RETRY_BASE_DELAY_SECONDS", "5.0")))
RETRY_MAX_DELAY_SECONDS = max(RETRY_BASE_DELAY_SECONDS, float(os.getenv("RETRY_MAX_DELAY_SECONDS", "120.0")))
YTDLP_USER_AGENT = os.getenv("YTDLP_USER_AGENT", DEFAULT_USER_AGENT).strip() or DEFAULT_USER_AGENT
YTDLP_RETRIES = max(5, int(os.getenv("YTDLP_RETRIES", "5")))
YTDLP_FRAGMENT_RETRIES = max(10, int(os.getenv("YTDLP_FRAGMENT_RETRIES", "10")))
YTDLP_RETRY_SOURCES = max(3, int(os.getenv("YTDLP_RETRY_SOURCES", "3")))
YTDLP_SOCKET_TIMEOUT = max(60, int(os.getenv("YTDLP_SOCKET_TIMEOUT", "60")))
YTDLP_NO_CHECK_CERTIFICATE = os.getenv("YTDLP_NO_CHECK_CERTIFICATE", "true").strip().lower() not in ("0", "false", "no")
YTDLP_LIMIT_RATE: Optional[str] = os.getenv("YTDLP_LIMIT_RATE", "").strip() or None

AUTH_WORKER_URL = os.getenv("AUTH_WORKER_URL", "http://auth_worker:4000").rstrip("/")
LOCAL_HLS_STORAGE_DIR = Path(os.getenv("LOCAL_HLS_STORAGE_DIR", str(MEDIA_DIR)))
YTDLP_BINARY = os.getenv("YTDLP_PATH", "yt-dlp")
CURL_BINARY = os.getenv("CURL_PATH", "curl")
CURL_CONNECT_TIMEOUT = max(60, int(os.getenv("CURL_CONNECT_TIMEOUT", str(YTDLP_SOCKET_TIMEOUT))))
CURL_MAX_TIME = max(300, int(os.getenv("CURL_MAX_TIME", "3600")))
CURL_RETRIES = max(5, int(os.getenv("CURL_RETRIES", str(YTDLP_RETRIES))))
FFMPEG_BINARY = os.getenv("FFMPEG_PATH", "ffmpeg")
FFPROBE_BINARY = os.getenv("FFPROBE_PATH", "ffprobe")
HLS_CONVERTER_SCRIPT = Path(
    os.getenv(
        "HLS_CONVERTER_SCRIPT",
        str(Path(__file__).resolve().parent.parent / "scripts" / "convert_to_hls.sh"),
    )
)

_ytdlp_source_retry_flag_cache: Optional[str] = None
_ytdlp_flag_lock = threading.Lock()

INCOMPLETE_READ_EXCEPTIONS = (
    HttpIncompleteRead,
    Urllib3IncompleteRead,
    requests.exceptions.ChunkedEncodingError,
)

RETRYABLE_EXCEPTIONS = (
    HttpIncompleteRead,
    Urllib3IncompleteRead,
    Urllib3ProtocolError,
    Urllib3ReadTimeoutError,
    ConnectionError,
    ConnectionResetError,
    ConnectionAbortedError,
    BrokenPipeError,
    TimeoutError,
    OSError,
    requests.RequestException,
    subprocess.TimeoutExpired,
    subprocess.CalledProcessError,
)


class MediaIntegrityError(RuntimeError):
    """Error lanzado cuando ffprobe rechaza un archivo descargado corrupto o incompleto."""


@dataclass
class RetryableJob:
    """Representa un trabajo encolado con seguimiento detallado de intentos y reintentos."""

    task_id: str
    job_type: str
    payload: dict[str, Any]
    max_retries: int = MAX_DOWNLOAD_RETRIES
    base_delay: float = RETRY_BASE_DELAY_SECONDS
    attempt: int = 0
    status: str = "queued"
    created_at: str = field(default_factory=lambda: datetime.now().isoformat())
    next_run_at: float = field(default_factory=time.time)
    last_error: Optional[str] = None
    work_dir: Optional[str] = None
    attempt_logs: list[dict[str, Any]] = field(default_factory=list)


class ResilientJobQueue:
    """
    Cola de trabajos thread-safe con reintentos automáticos y backoff exponencial con jitter.
    Separa trabajos listos para ejecución inmediata de trabajos en espera de reintento,
    evitando bloquear el pool de workers mientras esperan su ventana de backoff.
    """

    def __init__(self, max_history: int = 100):
        self._lock = threading.Lock()
        self._ready: "queue.Queue[RetryableJob]" = queue.Queue()
        self._delayed_heap: list[tuple[float, int, RetryableJob]] = []
        self._seq = 0
        self._in_progress: dict[str, RetryableJob] = {}
        self._completed: list[dict[str, Any]] = []
        self._failed: list[dict[str, Any]] = []
        self._max_history = max_history

    def enqueue(
        self,
        job_type: str,
        payload: dict[str, Any],
        max_retries: int = MAX_DOWNLOAD_RETRIES,
        base_delay: float = RETRY_BASE_DELAY_SECONDS,
        task_id: Optional[str] = None,
    ) -> RetryableJob:
        job = RetryableJob(
            task_id=task_id or str(uuid.uuid4())[:12],
            job_type=job_type,
            payload=dict(payload),
            max_retries=max(1, max_retries),
            base_delay=max(0.5, base_delay),
        )
        self._ready.put(job)
        logger.info(
            f"[JobQueue] Trabajo encolado task_id={job.task_id} tipo={job.job_type} "
            f"max_retries={job.max_retries} base_delay={job.base_delay}s "
            f"limit_rate={job.payload.get('limit_rate') or YTDLP_LIMIT_RATE or 'unlimited'}"
        )
        return job

    def promote_due_retries(self) -> int:
        """Promueve trabajos cuya espera de backoff exponencial ya expiró hacia la cola lista."""
        now = time.time()
        promoted = 0
        with self._lock:
            while self._delayed_heap and self._delayed_heap[0][0] <= now:
                _, _, job = heapq.heappop(self._delayed_heap)
                job.status = "queued"
                self._ready.put(job)
                promoted += 1
        return promoted

    def next_retry_wait_seconds(self, default_timeout: float) -> float:
        """Devuelve cuánto tiempo falta para el próximo reintento programado."""
        with self._lock:
            if not self._delayed_heap:
                return default_timeout
            wait = max(0.1, self._delayed_heap[0][0] - time.time())
            return min(default_timeout, wait)

    def get_nowait(self) -> Optional[RetryableJob]:
        self.promote_due_retries()
        try:
            job = self._ready.get_nowait()
        except queue.Empty:
            return None
        with self._lock:
            job.status = "running"
            self._in_progress[job.task_id] = job
        return job

    def requeue_immediate(self, job: RetryableJob, delay_seconds: float = 5.0) -> None:
        """Re-encola un trabajo sin consumir un intento (ej. pausa temporal por disco lleno)."""
        with self._lock:
            self._in_progress.pop(job.task_id, None)
            job.status = "deferred"
            job.next_run_at = time.time() + max(1.0, delay_seconds)
            self._seq += 1
            heapq.heappush(self._delayed_heap, (job.next_run_at, self._seq, job))

    def schedule_retry(
        self,
        job: RetryableJob,
        exc: Exception,
        attempt_record: dict[str, Any],
    ) -> tuple[bool, float]:
        """
        Evalúa si el trabajo debe reintentarse automáticamente usando backoff exponencial.
        Retorna (fue_reencolado, delay_segundos).
        """
        retryable = _is_retryable_error(exc)
        job.attempt_logs.append(attempt_record)
        job.last_error = str(exc)

        with self._lock:
            self._in_progress.pop(job.task_id, None)

        if not retryable or (job.attempt + 1) >= job.max_retries:
            job.status = "failed"
            if job.work_dir:
                shutil.rmtree(job.work_dir, ignore_errors=True)
                job.work_dir = None
            with self._lock:
                self._failed.append({
                    "task_id": job.task_id,
                    "job_type": job.job_type,
                    "title": job.payload.get("title") or job.payload.get("url"),
                    "attempts": job.attempt + 1,
                    "max_retries": job.max_retries,
                    "last_error": job.last_error,
                    "retryable": retryable,
                    "failed_at": datetime.now().isoformat(),
                    "history": job.attempt_logs[-5:],
                })
                self._failed = self._failed[-self._max_history:]
            logger.error(
                f"[JobQueue] task_id={job.task_id} FALLÓ DEFINITIVAMENTE tras "
                f"{job.attempt + 1}/{job.max_retries} intento(s) | retryable={retryable} | error={exc}"
            )
            return False, 0.0

        delay, random_jitter = compute_exponential_backoff(job.attempt, job.base_delay)
        job.attempt += 1
        job.status = "retrying"
        job.next_run_at = time.time() + delay

        with self._lock:
            self._seq += 1
            heapq.heappush(self._delayed_heap, (job.next_run_at, self._seq, job))

        logger.warning(
            f"[JobQueue] task_id={job.task_id} reintento programado "
            f"(próximo intento {job.attempt + 1}/{job.max_retries}) en {delay:.2f}s "
            f"[base={job.base_delay}s, jitter={random_jitter:.2f}s] | causa={type(exc).__name__}: {exc}"
        )
        wakeup_event.set()
        return True, delay

    def mark_completed(self, job: RetryableJob, result: dict[str, Any], attempt_record: dict[str, Any]) -> None:
        job.attempt_logs.append(attempt_record)
        job.status = "completed"
        if job.work_dir:
            shutil.rmtree(job.work_dir, ignore_errors=True)
            job.work_dir = None
        with self._lock:
            self._in_progress.pop(job.task_id, None)
            self._completed.append({
                "task_id": job.task_id,
                "job_type": job.job_type,
                "title": job.payload.get("title") or result.get("title"),
                "attempts": job.attempt + 1,
                "completed_at": datetime.now().isoformat(),
                "storage_path": result.get("storage_path"),
            })
            self._completed = self._completed[-self._max_history:]

    def stats(self) -> dict[str, Any]:
        with self._lock:
            return {
                "ready": self._ready.qsize(),
                "retrying_or_deferred": len(self._delayed_heap),
                "in_progress": len(self._in_progress),
                "completed_total": len(self._completed),
                "failed_total": len(self._failed),
                "recent_completed": self._completed[-5:],
                "recent_failed": self._failed[-5:],
            }


resilient_ingest_queue = ResilientJobQueue()


def compute_exponential_backoff(
    attempt: int,
    base_delay: float = RETRY_BASE_DELAY_SECONDS,
    max_delay: float = RETRY_MAX_DELAY_SECONDS,
) -> tuple[float, float]:
    """
    Calcula backoff exponencial con jitter aleatorio:
        delay = base_delay * (2 ** attempt) + random_jitter
    Retorna (delay_final, random_jitter).
    """
    random_jitter = random.uniform(0.25, max(1.5, base_delay * 0.5))
    delay = base_delay * (2 ** max(0, attempt)) + random_jitter
    delay = min(delay, max_delay)
    return delay, random_jitter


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
    """Espera de backoff con time.sleep interrumpible si se cancela la tarea o se detiene el daemon."""
    if is_cancelled_fn is None and seconds <= 0.5:
        if not running:
            return False
        time.sleep(max(0.0, seconds))
        return running

    deadline = time.time() + max(0.0, seconds)
    while time.time() < deadline:
        if not running or (is_cancelled_fn and is_cancelled_fn()):
            return False
        slice_delay = min(0.5, max(0.05, deadline - time.time()))
        time.sleep(slice_delay)
    return running and not (is_cancelled_fn and is_cancelled_fn())


def _extract_error_text(exc: Exception) -> str:
    """Extrae un resumen legible del error incluyendo stderr de subprocesos."""
    parts = [f"{type(exc).__name__}: {exc}"]
    if isinstance(exc, subprocess.CalledProcessError):
        stderr = (exc.stderr or "").strip()
        stdout = (exc.stdout or "").strip()
        tail_source = stderr or stdout
        if tail_source:
            lines = [line.strip() for line in tail_source.splitlines() if line.strip()]
            parts.append(" | ".join(lines[-5:]))
    return " :: ".join(parts)


def _is_incomplete_read_error(exc: Exception, output_text: str = "") -> bool:
    """Identifica errores IncompleteRead / cortes prematuros de flujo HTTP."""
    if isinstance(exc, INCOMPLETE_READ_EXCEPTIONS):
        return True
    combined = f"{exc}\n{output_text}".lower()
    markers = (
        "incompleteread",
        "incomplete read",
        "chunkedencodingerror",
        "connection broken",
        "prematurely",
        "unexpected eof",
        "bytes remaining",
        "did not get any data blocks",
        "unable to read data",
    )
    return any(marker in combined for marker in markers)


def _is_retryable_error(exc: Exception) -> bool:
    """Determina si una excepción corresponde a un fallo transitorio de red/conexión o integridad recuperable."""
    if isinstance(exc, (MediaIntegrityError, *INCOMPLETE_READ_EXCEPTIONS, *RETRYABLE_EXCEPTIONS)):
        # Para CalledProcessError revisamos que no sea un error permanente (401/403/404/unsupported URL)
        if isinstance(exc, subprocess.CalledProcessError):
            combined = f"{exc.stderr or ''}\n{exc.stdout or ''}".lower()
            non_retryable_markers = (
                "http error 401",
                "http error 403",
                "http error 404",
                "unsupported url",
                "video unavailable",
                "private video",
                "drm",
                "no such option",
            )
            if any(marker in combined for marker in non_retryable_markers):
                return False
        return True

    msg = _extract_error_text(exc).lower()
    transient_markers = (
        "incompleteread",
        "incomplete read",
        "chunkedencodingerror",
        "connection",
        "remotedisconnected",
        "timed out",
        "timeout",
        "temporarily unavailable",
        "temporary failure in name resolution",
        "network",
        "reset by peer",
        "broken pipe",
        "unexpected eof",
        "ssl",
        "429",
        "500",
        "502",
        "503",
        "504",
        "http error 5",
        "fragment not found",
        "giving up after",
    )
    return any(marker in msg for marker in transient_markers)


def _resolve_ytdlp_source_retry_flag() -> str:
    """
    Resuelve la bandera de reintentos de fuentes soportada por el binario yt-dlp instalado.
    Usa --retry-sources si está disponible; en yt-dlp estándar utiliza --extractor-retries
    para evitar fallos por opción desconocida.
    """
    global _ytdlp_source_retry_flag_cache
    with _ytdlp_flag_lock:
        if _ytdlp_source_retry_flag_cache is not None:
            return _ytdlp_source_retry_flag_cache
        try:
            probe = subprocess.run(
                [YTDLP_BINARY, "--help"],
                capture_output=True,
                text=True,
                timeout=10,
                check=False,
            )
            help_text = f"{probe.stdout}\n{probe.stderr}"
            _ytdlp_source_retry_flag_cache = (
                "--retry-sources" if "--retry-sources" in help_text else "--extractor-retries"
            )
        except Exception:
            _ytdlp_source_retry_flag_cache = "--extractor-retries"
        return _ytdlp_source_retry_flag_cache


def _capture_partial_stream_info(work_dir: Path) -> tuple[int, list[str]]:
    """Inspecciona archivos parciales (.part / fragmentos) presentes tras una interrupción IncompleteRead."""
    total_bytes = 0
    files: list[str] = []
    if not work_dir.exists():
        return 0, files

    for item in work_dir.iterdir():
        if not item.is_file() or item.name == "cookies.txt":
            continue
        if ".part" in item.name or item.suffix in (".mp4", ".m4a", ".ts", ".ytdl"):
            try:
                size = item.stat().st_size
            except OSError:
                size = 0
            total_bytes += size
            files.append(f"{item.name} ({size} B)")

    return total_bytes, files


def _purge_staging_media(work_dir: Path) -> None:
    """Elimina archivos de medios temporales corruptos cuando se requiere reiniciar la descarga limpia."""
    if not work_dir.exists():
        return
    for item in work_dir.iterdir():
        if item.is_file() and item.name != "cookies.txt":
            try:
                item.unlink(missing_ok=True)
            except OSError:
                pass


def _validate_media_with_ffprobe(media_path: Path) -> dict[str, Any]:
    """
    Valida la integridad del archivo descargado con ffprobe antes de convertirlo o moverlo.
    Lanza MediaIntegrityError si el archivo está corrupto, truncado o sin pista de video válida.
    """
    if not media_path.exists():
        raise MediaIntegrityError(f"Archivo de video inexistente: {media_path}")

    size_bytes = media_path.stat().st_size
    if size_bytes < 1024:
        raise MediaIntegrityError(f"Archivo demasiado pequeño o vacío ({size_bytes} bytes): {media_path}")

    cmd = [
        FFPROBE_BINARY,
        "-v", "error",
        "-show_entries", "format=duration,size,bit_rate,format_name:stream=index,codec_type,codec_name,width,height",
        "-of", "json",
        str(media_path),
    ]
    proc = subprocess.run(cmd, capture_output=True, text=True, timeout=60, check=False)
    stderr = (proc.stderr or "").strip()

    if proc.returncode != 0:
        raise MediaIntegrityError(
            f"ffprobe rechazó '{media_path.name}' (rc={proc.returncode}): {stderr or 'sin detalle'}"
        )

    stderr_lower = stderr.lower()
    for fatal_marker in ("moov atom not found", "invalid data found", "truncated", "corrupt", "end of file"):
        if fatal_marker in stderr_lower:
            raise MediaIntegrityError(f"ffprobe detectó corrupción ({fatal_marker}): {stderr}")

    try:
        metadata = json.loads(proc.stdout or "{}")
    except json.JSONDecodeError as exc:
        raise MediaIntegrityError(f"ffprobe devolvió JSON inválido: {exc}") from exc

    streams = metadata.get("streams") or []
    fmt = metadata.get("format") or {}
    video_stream = next((s for s in streams if isinstance(s, dict) and s.get("codec_type") == "video"), None)
    audio_stream = next((s for s in streams if isinstance(s, dict) and s.get("codec_type") == "audio"), None)

    if not video_stream:
        raise MediaIntegrityError("ffprobe no encontró ninguna pista de video válida.")

    try:
        duration = float(fmt.get("duration") or 0.0)
    except (TypeError, ValueError):
        duration = 0.0

    if duration <= 0.0:
        raise MediaIntegrityError(f"ffprobe reportó duración inválida ({duration}s).")

    return {
        "format_name": fmt.get("format_name", "unknown"),
        "duration_seconds": round(duration, 3),
        "size_bytes": size_bytes,
        "video_codec": video_stream.get("codec_name", "unknown"),
        "width": video_stream.get("width"),
        "height": video_stream.get("height"),
        "audio_codec": audio_stream.get("codec_name") if audio_stream else None,
        "stream_count": len(streams),
    }


def _get_ytdlp_resilience_flags(user_agent: Optional[str] = None) -> list[str]:
    """
    Construye el conjunto estándar de flags de resiliencia para yt-dlp:
    User-Agent moderno, reintentos de fragmentos HLS (10), reintentos generales (5),
    socket-timeout extendido (60s), --no-check-certificate y --continue.
    """
    source_retry_flag = _resolve_ytdlp_source_retry_flag()
    effective_ua = (user_agent or "").strip() or YTDLP_USER_AGENT
    flags = [
        "--user-agent", effective_ua,
        "--no-playlist",
        "--no-progress",
        "--newline",
        "--continue",
        "--part",
        "--retries", str(YTDLP_RETRIES),
        "--fragment-retries", str(YTDLP_FRAGMENT_RETRIES),
        source_retry_flag, str(YTDLP_RETRY_SOURCES),
        "--file-access-retries", "3",
        "--socket-timeout", str(YTDLP_SOCKET_TIMEOUT),
        "--concurrent-fragments", "4",
    ]
    if YTDLP_NO_CHECK_CERTIFICATE:
        flags.append("--no-check-certificate")
    return flags


def _build_cookie_header(cookie_file: Optional[Path] = None, raw_cookies: Any = None) -> str:
    """
    Convierte cookies (archivo Netscape cookies.txt, lista JSON de cookies o texto plano)
    en un valor de header HTTP Cookie: 'nombre1=valor1; nombre2=valor2'.
    """
    pairs: dict[str, str] = {}

    if cookie_file is not None and cookie_file.is_file():
        content = cookie_file.read_text(encoding="utf-8", errors="ignore")
        for line in content.splitlines():
            trimmed = line.strip()
            if not trimmed:
                continue
            if trimmed.startswith("#HttpOnly_"):
                trimmed = trimmed[len("#HttpOnly_"):]
            elif trimmed.startswith("#"):
                continue
            parts = trimmed.split("\t")
            if len(parts) >= 7:
                name = parts[5].strip()
                value = parts[6].strip()
                if name:
                    pairs[name] = f"{name}={value}"
        if pairs:
            return "; ".join(pairs.values())
        stripped = content.strip()
        if stripped and not stripped.startswith("#") and "=" in stripped:
            return re.sub(r"\s+", " ", stripped)

    if isinstance(raw_cookies, list):
        for item in raw_cookies:
            if isinstance(item, dict):
                name = str(item.get("name") or "").strip()
                value = str(item.get("value") or "").strip()
                if name:
                    pairs[name] = f"{name}={value}"
        if pairs:
            return "; ".join(pairs.values())
    elif isinstance(raw_cookies, str):
        trimmed = raw_cookies.strip()
        if trimmed:
            try:
                parsed = json.loads(trimmed)
                if isinstance(parsed, dict) and isinstance(parsed.get("cookies"), list):
                    return _build_cookie_header(raw_cookies=parsed["cookies"])
                if isinstance(parsed, list):
                    return _build_cookie_header(raw_cookies=parsed)
            except json.JSONDecodeError:
                if "=" in trimmed and not trimmed.startswith("#"):
                    return re.sub(r"\s+", " ", trimmed)

    return ""


def _build_curl_command(
    stream_url: str,
    output_mp4: Path,
    cookie_header: str = "",
    user_agent: Optional[str] = None,
    limit_rate: Optional[str] = None,
) -> list[str]:
    """
    Construye el comando curl de fallback conservando cookies y User-Agent:
        curl -H "Cookie: $cookies" -H "User-Agent: $user_agent" -o output.mp4 "$stream_url"
    """
    effective_ua = (user_agent or "").strip() or YTDLP_USER_AGENT
    cmd = [
        CURL_BINARY,
        "--fail",
        "--location",
        "--silent",
        "--show-error",
        "--continue-at", "-",
        "--connect-timeout", str(CURL_CONNECT_TIMEOUT),
        "--max-time", str(CURL_MAX_TIME),
        "--retry", str(CURL_RETRIES),
        "--retry-delay", "5",
    ]
    if YTDLP_NO_CHECK_CERTIFICATE:
        cmd.append("--insecure")
    if cookie_header:
        cmd.extend(["-H", f"Cookie: {cookie_header}"])
    if effective_ua:
        cmd.extend(["-H", f"User-Agent: {effective_ua}"])

    effective_rate = (limit_rate or "").strip() or YTDLP_LIMIT_RATE
    if effective_rate:
        cmd.extend(["--limit-rate", effective_rate])

    cmd.extend(["-o", str(output_mp4), stream_url])
    return cmd


def _download_stream_with_curl_fallback(
    stream_url: str,
    output_mp4: Path,
    work_dir: Path,
    cookie_file: Optional[Path] = None,
    raw_cookies: Any = None,
    user_agent: Optional[str] = None,
    limit_rate: Optional[str] = None,
    op_tag: str = "RemoteIngest",
) -> dict[str, Any]:
    """
    Fallback directo con curl tras 3 fallos consecutivos de yt-dlp.
    Utiliza las mismas cookies y User-Agent para descargar el stream.
    Si curl obtiene un manifiesto HLS (#EXTM3U), remuxea el stream a MP4 con ffmpeg
    preservando los mismos headers para superar la validación ffprobe.
    """
    _purge_staging_media(work_dir)
    effective_ua = (user_agent or "").strip() or YTDLP_USER_AGENT
    cookie_header = _build_cookie_header(cookie_file=cookie_file, raw_cookies=raw_cookies)
    curl_cmd = _build_curl_command(
        stream_url=stream_url,
        output_mp4=output_mp4,
        cookie_header=cookie_header,
        user_agent=effective_ua,
        limit_rate=limit_rate,
    )

    logger.warning(
        f"[{op_tag}:CurlFallback] Ejecutando descarga directa con curl "
        f"| has_cookies={bool(cookie_header)} | timeout={CURL_CONNECT_TIMEOUT}s "
        f"| retries={CURL_RETRIES} | url={stream_url}"
    )

    started = time.time()
    subprocess.run(curl_cmd, check=True, capture_output=True, text=True, timeout=CURL_MAX_TIME)

    if not output_mp4.exists() or output_mp4.stat().st_size == 0:
        raise MediaIntegrityError("curl fallback generó un archivo vacío o inexistente.")

    download_method = "curl_fallback"
    with open(output_mp4, "rb") as fh:
        head_bytes = fh.read(128).lstrip()

    if head_bytes.startswith(b"#EXTM3U"):
        logger.info(
            f"[{op_tag}:CurlFallback] curl descargó un manifiesto HLS (#EXTM3U); "
            f"remuxeando stream HLS a MP4 con ffmpeg usando las mismas cookies y User-Agent."
        )
        remuxed_mp4 = work_dir / "curl_hls_remux.mp4"
        ffmpeg_cmd = [
            FFMPEG_BINARY,
            "-y",
            "-user_agent", effective_ua,
            "-reconnect", "1",
            "-reconnect_streamed", "1",
            "-reconnect_delay_max", "5",
            "-rw_timeout", str(YTDLP_SOCKET_TIMEOUT * 1_000_000),
        ]
        if cookie_header:
            ffmpeg_cmd.extend(["-headers", f"Cookie: {cookie_header}\r\n"])
        ffmpeg_cmd.extend([
            "-i", stream_url,
            "-c", "copy",
            "-movflags", "+faststart",
            str(remuxed_mp4),
        ])
        subprocess.run(ffmpeg_cmd, check=True, capture_output=True, text=True, timeout=CURL_MAX_TIME)
        if not remuxed_mp4.exists() or remuxed_mp4.stat().st_size == 0:
            raise MediaIntegrityError("ffmpeg no generó un MP4 válido tras el manifiesto HLS de curl.")
        os.replace(remuxed_mp4, output_mp4)
        download_method = "curl_hls_ffmpeg_fallback"

    probe = _validate_media_with_ffprobe(output_mp4)
    probe["download_method"] = download_method
    elapsed = time.time() - started
    logger.info(
        f"[{op_tag}:CurlFallback] Fallback completado y validado con ffprobe en {elapsed:.2f}s "
        f"| method={download_method} | bytes={probe.get('size_bytes')}"
    )
    return probe


def _run_with_retries(
    operation_name: str,
    fn: Callable[..., Any],
    max_retries: int = MAX_DOWNLOAD_RETRIES,
    base_delay: float = RETRY_BASE_DELAY_SECONDS,
    is_cancelled_fn: Optional[Callable[[], bool]] = None,
    on_retry_fn: Optional[Callable[[int, Exception, float], None]] = None,
    ytdlp_flags: Optional[list[str]] = None,
    pass_ytdlp_flags: bool = False,
    fallback_fn: Optional[Callable[[Exception], Any]] = None,
    curl_fallback_context: Optional[dict[str, Any]] = None,
) -> Any:
    """
    Ejecuta una operación con reintentos automáticos, backoff exponencial con jitter,
    flags de resiliencia de yt-dlp (--user-agent, --fragment-retries 10, --retries 5,
    --socket-timeout 60, --no-check-certificate, --continue) y fallback automático a curl
    cuando yt-dlp falla después de agotar los intentos (por defecto 3).
    """
    effective_ytdlp_flags = list(ytdlp_flags) if ytdlp_flags is not None else _get_ytdlp_resilience_flags()
    last_exc: Optional[Exception] = None

    for attempt in range(max_retries):
        human_attempt = attempt + 1
        if not running or (is_cancelled_fn and is_cancelled_fn()):
            raise RuntimeError(f"Operación '{operation_name}' cancelada antes del intento {human_attempt}/{max_retries}.")

        attempt_started = time.time()
        logger.info(
            f"[{operation_name}] [INTENTO {human_attempt}/{max_retries}] Iniciando ejecución "
            f"(base_delay={base_delay}s, ytdlp_retries={YTDLP_RETRIES}, "
            f"fragment_retries={YTDLP_FRAGMENT_RETRIES}, socket_timeout={YTDLP_SOCKET_TIMEOUT}s)"
        )

        try:
            result = fn(effective_ytdlp_flags) if pass_ytdlp_flags else fn()
            elapsed = time.time() - attempt_started
            logger.info(
                f"[{operation_name}] [INTENTO {human_attempt}/{max_retries}] COMPLETADO exitosamente "
                f"en {elapsed:.2f}s"
            )
            return result
        except Exception as exc:
            elapsed = time.time() - attempt_started
            last_exc = exc
            retryable = _is_retryable_error(exc)
            incomplete_read = _is_incomplete_read_error(exc, getattr(exc, "stderr", "") or "")
            error_summary = _extract_error_text(exc)

            if human_attempt >= max_retries or not retryable:
                logger.error(
                    f"[{operation_name}] [INTENTO {human_attempt}/{max_retries}] FALLO DEFINITIVO "
                    f"tras {elapsed:.2f}s | error_type={type(exc).__name__} | "
                    f"incomplete_read={incomplete_read} | retryable={retryable} | detalle={error_summary}"
                )

                if fallback_fn is not None or curl_fallback_context is not None:
                    if not running or (is_cancelled_fn and is_cancelled_fn()):
                        raise
                    logger.warning(
                        f"[{operation_name}] yt-dlp falló tras {human_attempt}/{max_retries} intento(s); "
                        f"activando fallback directo con curl..."
                    )
                    try:
                        if fallback_fn is not None:
                            return fallback_fn(exc)
                        assert curl_fallback_context is not None
                        return _download_stream_with_curl_fallback(**curl_fallback_context)
                    except Exception as fallback_exc:
                        logger.error(
                            f"[{operation_name}] Fallback con curl también falló: "
                            f"{_extract_error_text(fallback_exc)}"
                        )
                        raise RuntimeError(
                            f"yt-dlp falló tras {human_attempt}/{max_retries} intento(s) ({error_summary}); "
                            f"fallback curl también falló: {_extract_error_text(fallback_exc)}"
                        ) from fallback_exc

                raise

            delay, random_jitter = compute_exponential_backoff(attempt, base_delay)
            logger.warning(
                f"[{operation_name}] [INTENTO {human_attempt}/{max_retries}] FALLO TRANSITORIO "
                f"tras {elapsed:.2f}s | error_type={type(exc).__name__} | "
                f"incomplete_read={incomplete_read} | reintento_en={delay:.2f}s "
                f"(base={base_delay}s, 2^{attempt}={2 ** attempt}, jitter={random_jitter:.2f}s) | "
                f"detalle={error_summary}"
            )

            if on_retry_fn is not None:
                try:
                    on_retry_fn(attempt, exc, delay)
                except Exception as hook_exc:
                    logger.debug(f"[{operation_name}] Error en hook on_retry_fn: {hook_exc}")

            if not _sleep_with_cancel(delay, is_cancelled_fn):
                raise RuntimeError(
                    f"Operación '{operation_name}' cancelada durante backoff de reintento ({delay:.2f}s)."
                )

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


def _publish_directory_atomically(source_dir: Path, final_dir: Path) -> None:
    """
    Publica un directorio HLS ya validado hacia el destino final de forma atómica,
    usando un directorio de staging en el mismo filesystem antes del intercambio.
    """
    final_dir.parent.mkdir(parents=True, exist_ok=True)
    staging_dir = final_dir.parent / f".staging_{final_dir.name}_{uuid.uuid4().hex[:8]}"
    backup_dir = final_dir.parent / f".backup_{final_dir.name}_{uuid.uuid4().hex[:8]}"

    try:
        shutil.copytree(source_dir, staging_dir)
        if final_dir.exists():
            os.replace(final_dir, backup_dir)
        os.replace(staging_dir, final_dir)
        if backup_dir.exists():
            shutil.rmtree(backup_dir, ignore_errors=True)
    except Exception:
        if staging_dir.exists():
            shutil.rmtree(staging_dir, ignore_errors=True)
        if backup_dir.exists() and not final_dir.exists():
            try:
                os.replace(backup_dir, final_dir)
            except OSError:
                pass
        raise


def _validate_local_hls_dir(hls_dir: Path, multi_bitrate: bool) -> str:
    """Valida que los playlists .m3u8 y segmentos .ts generados localmente estén completos."""
    if multi_bitrate:
        master = hls_dir / "master.m3u8"
        if not master.exists() or master.stat().st_size == 0:
            raise MediaIntegrityError("master.m3u8 no fue generado o está vacío.")
        master_content = master.read_text(encoding="utf-8", errors="ignore")
        if "#EXTM3U" not in master_content or "#EXT-X-STREAM-INF" not in master_content:
            raise MediaIntegrityError("master.m3u8 tiene un formato HLS inválido.")
        for variant in ("v0", "v1", "v2"):
            v_playlist = hls_dir / variant / "index.m3u8"
            if not v_playlist.exists():
                raise MediaIntegrityError(f"Playlist de variante faltante: {v_playlist}")
            v_text = v_playlist.read_text(encoding="utf-8", errors="ignore")
            if "#EXT-X-ENDLIST" not in v_text:
                raise MediaIntegrityError(f"Playlist de variante incompleto (sin #EXT-X-ENDLIST): {v_playlist}")
            segments = list((hls_dir / variant).glob("*.ts"))
            if not segments or any(seg.stat().st_size == 0 for seg in segments):
                raise MediaIntegrityError(f"Segmentos .ts faltantes o vacíos en variante {variant}.")
        return "master.m3u8"

    playlist = hls_dir / "index.m3u8"
    if not playlist.exists() or playlist.stat().st_size == 0:
        raise MediaIntegrityError("index.m3u8 no fue generado o está vacío.")
    text = playlist.read_text(encoding="utf-8", errors="ignore")
    if "#EXTM3U" not in text or "#EXT-X-ENDLIST" not in text:
        raise MediaIntegrityError("index.m3u8 incompleto o inválido (sin #EXT-X-ENDLIST).")
    segments = list(hls_dir.glob("*.ts"))
    if not segments or any(seg.stat().st_size == 0 for seg in segments):
        raise MediaIntegrityError("No se encontraron segmentos .ts válidos en la salida HLS.")
    return "index.m3u8"


def _prepare_cookie_file(
    work_dir: Path,
    session_id: str = "",
    cookies: Any = None,
    op_tag: str = "RemoteIngest",
    max_retries: int = MAX_DOWNLOAD_RETRIES,
    base_delay: float = RETRY_BASE_DELAY_SECONDS,
) -> Optional[Path]:
    """Prepara el archivo Netscape de cookies desde auth-worker (session_id) o payload directo."""
    cookie_file = work_dir / "cookies.txt"

    if cookies:
        if isinstance(cookies, str):
            trimmed = cookies.strip()
            if not trimmed:
                return None
            existing = Path(trimmed)
            if existing.is_file():
                return existing
            try:
                parsed = json.loads(trimmed)
                if isinstance(parsed, dict) and isinstance(parsed.get("cookies"), list):
                    _write_netscape_cookies(parsed["cookies"], cookie_file)
                    return cookie_file
                if isinstance(parsed, list):
                    _write_netscape_cookies(parsed, cookie_file)
                    return cookie_file
            except json.JSONDecodeError:
                pass
            cookie_file.write_text(trimmed + "\n", encoding="utf-8")
            try:
                os.chmod(cookie_file, 0o600)
            except OSError:
                pass
            return cookie_file

        if isinstance(cookies, list):
            _write_netscape_cookies(cookies, cookie_file)
            return cookie_file

    if session_id:
        fetched = _run_with_retries(
            f"{op_tag}:AuthWorker:{session_id}",
            lambda: _fetch_session_cookies(session_id),
            max_retries=max(1, max_retries),
            base_delay=base_delay,
        )
        _write_netscape_cookies(fetched, cookie_file)
        return cookie_file

    return None


def _build_ytdlp_command(
    url: str,
    cookie_file: Optional[Path],
    output_mp4: Path,
    limit_rate: Optional[str] = None,
    resilience_flags: Optional[list[str]] = None,
) -> list[str]:
    """Construye el comando yt-dlp con flags de resiliencia, User-Agent moderno, reanudación parcial y límite de velocidad opcional."""
    cmd = [YTDLP_BINARY]
    if cookie_file is not None:
        cmd.extend(["--cookies", str(cookie_file)])

    flags = list(resilience_flags) if resilience_flags is not None else _get_ytdlp_resilience_flags()
    cmd.extend(flags)
    cmd.extend([
        "-f", "bv*[ext=mp4]+ba[ext=m4a]/b[ext=mp4]/bv*+ba/b",
        "--merge-output-format", "mp4",
    ])

    effective_rate = (limit_rate or "").strip() or YTDLP_LIMIT_RATE
    if effective_rate:
        cmd.extend(["--limit-rate", effective_rate])

    cmd.extend(["-o", str(output_mp4), url])
    return cmd


def execute_remote_media_ingestion(
    job: dict[str, Any],
    task_id: Optional[str] = None,
    work_dir_override: Optional[Path] = None,
    manage_retries: bool = True,
    is_final_attempt: bool = False,
) -> dict[str, Any]:
    """
    Ejecuta un pipeline completo y resiliente de Session-Based Ingestion (OTT Provider Agnostic):
    1. Verifica espacio libre en disco.
    2. Obtiene cookies desde auth-worker (si session_id) o usa cookies directas / URL tokenizada.
    3. Descarga el Remote Media Source a un MP4 temporal con yt-dlp (--user-agent, --retries 5,
       --fragment-retries 10, --socket-timeout 60, --no-check-certificate, --continue, --limit-rate opcional
       y recuperación de flujo parcial ante IncompleteRead), con fallback automático a curl tras 3 fallos.
    4. Valida integridad del MP4 con ffprobe antes de convertir.
    5. Convierte el MP4 a HLS en un directorio temporal y solo mueve a /var/www/html/storage/media/{title}/
       cuando la conversión esté completa y validada.
    """
    url = str(job.get("url") or "").strip()
    session_id = str(job.get("session_id") or "").strip()
    direct_cookies = job.get("cookies")
    title = str(job.get("title") or "").strip() or f"media-{int(time.time())}"
    multi_bitrate = bool(job.get("multi_bitrate", True))
    limit_rate = str(job.get("limit_rate") or "").strip() or YTDLP_LIMIT_RATE
    user_agent = str(job.get("user_agent") or "").strip() or YTDLP_USER_AGENT
    op_tag = f"RemoteIngest:{task_id}" if task_id else f"RemoteIngest:{_sanitize_slug(title)}"

    if not url.startswith(("http://", "https://")):
        raise ValueError("URL de Remote Media Source inválida.")

    has_space, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
    if not has_space:
        raise RuntimeError(
            f"Espacio insuficiente en Local HLS Storage ({free_gb:.2f} GB libres, "
            f"mínimo requerido {MIN_FREE_DISK_GB:.2f} GB)."
        )

    slug = _sanitize_slug(title)
    owns_work_dir = work_dir_override is None
    work_dir = Path(work_dir_override) if work_dir_override is not None else Path(tempfile.mkdtemp(prefix="flixhn_ingest_"))
    work_dir.mkdir(parents=True, exist_ok=True)
    temp_mp4 = work_dir / "source.mp4"
    temp_hls_dir = work_dir / "hls"
    if temp_hls_dir.exists():
        shutil.rmtree(temp_hls_dir, ignore_errors=True)
    temp_hls_dir.mkdir(parents=True, exist_ok=True)

    try:
        logger.info(
            f"[{op_tag}] Iniciando ingesta para '{title}' | session={session_id or 'none'} | "
            f"has_direct_cookies={bool(direct_cookies)} | libre={free_gb:.2f} GB | "
            f"limit_rate={limit_rate or 'unlimited'} | multi_bitrate={multi_bitrate} | "
            f"manage_retries={manage_retries} | is_final_attempt={is_final_attempt}"
        )

        cookie_file = _prepare_cookie_file(
            work_dir=work_dir,
            session_id=session_id,
            cookies=direct_cookies,
            op_tag=op_tag,
            max_retries=MAX_DOWNLOAD_RETRIES if manage_retries else 1,
            base_delay=RETRY_BASE_DELAY_SECONDS,
        )

        resilience_flags = _get_ytdlp_resilience_flags(user_agent=user_agent)
        curl_fallback_ctx: dict[str, Any] = {
            "stream_url": url,
            "output_mp4": temp_mp4,
            "work_dir": work_dir,
            "cookie_file": cookie_file,
            "raw_cookies": direct_cookies,
            "user_agent": user_agent,
            "limit_rate": limit_rate,
            "op_tag": op_tag,
        }

        def _download_and_validate_step(flags: Optional[list[str]] = None) -> dict[str, Any]:
            partial_bytes_before, partial_files_before = _capture_partial_stream_info(work_dir)
            active_flags = flags if flags is not None else resilience_flags
            cmd = _build_ytdlp_command(
                url,
                cookie_file,
                temp_mp4,
                limit_rate=limit_rate,
                resilience_flags=active_flags,
            )
            logger.info(
                f"[{op_tag}:YtDlp] Ejecutando extracción | partial_resume_bytes={partial_bytes_before} "
                f"| partial_files={partial_files_before} | limit_rate={limit_rate or 'unlimited'} "
                f"| retries={YTDLP_RETRIES} | fragment_retries={YTDLP_FRAGMENT_RETRIES} "
                f"| socket_timeout={YTDLP_SOCKET_TIMEOUT}s | no_check_cert={YTDLP_NO_CHECK_CERTIFICATE} "
                f"| source_retry_flag={_resolve_ytdlp_source_retry_flag()}={YTDLP_RETRY_SOURCES}"
            )
            subprocess.run(cmd, check=True, capture_output=True, text=True, timeout=3600)
            probe = _validate_media_with_ffprobe(temp_mp4)
            probe["download_method"] = "yt-dlp"
            return probe

        def _handle_download_failure(exc: Exception, attempt_label: str, next_delay: Optional[float] = None) -> None:
            stderr_text = getattr(exc, "stderr", "") or ""
            partial_bytes, partial_files = _capture_partial_stream_info(work_dir)
            delay_note = f" tras {next_delay:.2f}s" if next_delay is not None else ""
            if isinstance(exc, MediaIntegrityError):
                logger.warning(
                    f"[{op_tag}:YtDlp] Archivo corrupto detectado por ffprobe ({attempt_label}); "
                    f"eliminando temporales antes de reintentar{delay_note}."
                )
                _purge_staging_media(work_dir)
            elif _is_incomplete_read_error(exc, stderr_text):
                if "http error 416" in stderr_text.lower() or "range not satisfiable" in stderr_text.lower():
                    logger.warning(
                        f"[{op_tag}:YtDlp] IncompleteRead con HTTP 416 ({attempt_label}); "
                        f"limpiando archivos parciales antes del reintento."
                    )
                    _purge_staging_media(work_dir)
                else:
                    logger.warning(
                        f"[{op_tag}:YtDlp] IncompleteRead capturado ({attempt_label}); conservando flujo parcial "
                        f"({partial_bytes} bytes en {partial_files}) para reanudar con --continue{delay_note}."
                    )

        if manage_retries:
            probe_info = _run_with_retries(
                f"{op_tag}:YtDlp:{slug}",
                _download_and_validate_step,
                max_retries=MAX_DOWNLOAD_RETRIES,
                base_delay=RETRY_BASE_DELAY_SECONDS,
                on_retry_fn=lambda idx, exc, delay: _handle_download_failure(exc, f"intento {idx + 1}", delay),
                ytdlp_flags=resilience_flags,
                pass_ytdlp_flags=True,
                curl_fallback_context=curl_fallback_ctx,
            )
        else:
            try:
                probe_info = _download_and_validate_step(resilience_flags)
            except Exception as exc:
                _handle_download_failure(exc, "cola-resiliente")
                if is_final_attempt or not _is_retryable_error(exc):
                    logger.warning(
                        f"[{op_tag}] yt-dlp agotó los intentos en cola resiliente "
                        f"(is_final_attempt={is_final_attempt}); ejecutando fallback con curl..."
                    )
                    probe_info = _download_stream_with_curl_fallback(**curl_fallback_ctx)
                else:
                    raise

        logger.info(
            f"[{op_tag}] Validación ffprobe aprobada | codec={probe_info.get('video_codec')} "
            f"| duracion={probe_info.get('duration_seconds')}s | bytes={probe_info.get('size_bytes')}"
        )

        LOCAL_HLS_STORAGE_DIR.mkdir(parents=True, exist_ok=True)
        final_dir = LOCAL_HLS_STORAGE_DIR / slug

        if HLS_CONVERTER_SCRIPT.exists() and sys.platform != "win32":
            # convert_to_hls.sh escribe primero en un directorio temporal, valida y mueve atómicamente a final_dir
            hls_cmd = [
                "bash",
                str(HLS_CONVERTER_SCRIPT),
                str(temp_mp4),
                str(final_dir),
                "multi" if multi_bitrate else "single",
            ]
            logger.info(f"[{op_tag}] Ejecutando convert_to_hls.sh -> {final_dir} (modo={'multi' if multi_bitrate else 'single'})")
            subprocess.run(hls_cmd, check=True, capture_output=True, text=True, timeout=7200)
            playlist = "master.m3u8" if (final_dir / "master.m3u8").exists() else "index.m3u8"
        else:
            # Fallback directo con ffmpeg: siempre escribir primero en temp_hls_dir, validar y publicar atómicamente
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
            logger.info(f"[{op_tag}] Ejecutando ffmpeg en directorio temporal {temp_hls_dir}")
            subprocess.run(hls_cmd, check=True, capture_output=True, text=True, timeout=7200)
            playlist = _validate_local_hls_dir(temp_hls_dir, multi_bitrate=False)
            _publish_directory_atomically(temp_hls_dir, final_dir)

        logger.info(f"[{op_tag}] Ingesta completada y publicada atómicamente -> {final_dir / playlist}")
        return {
            "status": "completed",
            "task_id": task_id,
            "title": title,
            "slug": slug,
            "storage_path": str(final_dir),
            "playlist": str(final_dir / playlist),
            "limit_rate": limit_rate,
            "ffprobe": probe_info,
        }
    finally:
        if owns_work_dir:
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
                raise_on_retryable=True,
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
        err_msg = _extract_error_text(exc)
        logger.error(f"Error definitivo ejecutando DownloadJob #{job_db_id} tras reintentos: {err_msg}")
        try:
            mark_download_job_failed(job_db_id, err_msg[:1000])
        except Exception as db_err:
            logger.warning(f"No se pudo marcar DownloadJob #{job_db_id} como FAILED: {db_err}")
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


def _execute_queued_ingest_worker(task: RetryableJob):
    """Ejecuta un trabajo de la cola ResilientJobQueue preservando parciales y reintentos automáticos."""
    title = task.payload.get("title") or task.payload.get("url")
    started = time.time()
    if not task.work_dir:
        task.work_dir = tempfile.mkdtemp(prefix=f"flixhn_q_{task.task_id}_")

    logger.info(
        f"[JobQueue] Ejecutando task_id={task.task_id} '{title}' "
        f"(intento {task.attempt + 1}/{task.max_retries}) | work_dir={task.work_dir}"
    )
    try:
        result = execute_remote_media_ingestion(
            task.payload,
            task_id=task.task_id,
            work_dir_override=Path(task.work_dir),
            manage_retries=False,
            is_final_attempt=(task.attempt + 1) >= task.max_retries,
        )
        elapsed = round(time.time() - started, 2)
        resilient_ingest_queue.mark_completed(
            task,
            result,
            {
                "attempt": task.attempt + 1,
                "status": "completed",
                "elapsed_seconds": elapsed,
                "timestamp": datetime.now().isoformat(),
            },
        )
    except Exception as exc:
        elapsed = round(time.time() - started, 2)
        resilient_ingest_queue.schedule_retry(
            task,
            exc,
            {
                "attempt": task.attempt + 1,
                "status": "error",
                "error_type": type(exc).__name__,
                "error": _extract_error_text(exc),
                "elapsed_seconds": elapsed,
                "timestamp": datetime.now().isoformat(),
            },
        )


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
                "retry_base_delay_seconds": RETRY_BASE_DELAY_SECONDS,
                "ytdlp_retries": YTDLP_RETRIES,
                "ytdlp_fragment_retries": YTDLP_FRAGMENT_RETRIES,
                "ytdlp_socket_timeout": YTDLP_SOCKET_TIMEOUT,
                "ytdlp_no_check_certificate": YTDLP_NO_CHECK_CERTIFICATE,
                "ytdlp_user_agent": YTDLP_USER_AGENT,
                "ytdlp_limit_rate": YTDLP_LIMIT_RATE,
                "curl_fallback_enabled": True,
                "retry_queue": resilient_ingest_queue.stats(),
                "timestamp": datetime.now().isoformat(),
            })
            return

        if path == "/queue":
            self._reply(200, {
                "success": True,
                "queue": resilient_ingest_queue.stats(),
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
            cookies = body.get("cookies")
            if not remote_url:
                self._reply(400, {"success": False, "message": "El campo 'url' es obligatorio."})
                return

            disk_ok, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
            if not disk_ok:
                self._reply(507, {
                    "success": False,
                    "message": f"Espacio insuficiente en disco ({free_gb:.2f} GB libres < {MIN_FREE_DISK_GB:.2f} GB).",
                })
                return

            max_retries = int(body.get("max_retries", MAX_DOWNLOAD_RETRIES))
            base_delay = float(body.get("retry_base_delay", RETRY_BASE_DELAY_SECONDS))
            task = resilient_ingest_queue.enqueue(
                job_type="remote_ingest",
                payload={
                    "url": remote_url,
                    "session_id": session_id or "",
                    "cookies": cookies,
                    "title": body.get("title"),
                    "multi_bitrate": body.get("multi_bitrate", True),
                    "limit_rate": body.get("limit_rate") or YTDLP_LIMIT_RATE,
                },
                max_retries=max_retries,
                base_delay=base_delay,
            )
            wakeup_event.set()
            logger.info(
                f"[HTTP /ingest] Encolada ingesta remota task_id={task.task_id} "
                f"session={session_id} limit_rate={task.payload.get('limit_rate') or 'unlimited'}"
            )
            self._reply(202, {
                "success": True,
                "task_id": task.task_id,
                "message": "Ingesta remota encolada en cola resiliente con reintentos automáticos.",
                "max_retries": task.max_retries,
                "limit_rate": task.payload.get("limit_rate"),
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
    1. Despierta inmediatamente (< 10 ms) ante cualquier POST /trigger o /ingest desde Laravel.
    2. Procesa la cola resiliente con reintentos automáticos y backoff exponencial.
    3. Procesa `download_jobs` pendientes en un ThreadPool concurrente.
    4. Mantiene la sincronización periódica de cuentas OTT y `ott_download_tasks`.
    """
    global running
    logger.info("=======================================================")
    logger.info("  FlixGrab OTT Background Daemon - INICIADO EXITOSAMENTE")
    logger.info(
        f"  PID: {os.getpid()} | Sondeo respaldo: {POLL_INTERVAL_SECONDS}s | "
        f"Workers: {MAX_CONCURRENT_DOWNLOADS}"
    )
    logger.info(
        f"  Resiliencia: max_retries={MAX_DOWNLOAD_RETRIES} | base_delay={RETRY_BASE_DELAY_SECONDS}s | "
        f"yt-dlp limit_rate={YTDLP_LIMIT_RATE or 'unlimited'}"
    )
    logger.info(f"  Carpeta de descargas: {DOWNLOADS_DIR}")
    logger.info(f"  Local HLS Storage: {LOCAL_HLS_STORAGE_DIR}")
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

            # 1b. Procesar cola resiliente de Session-Based Ingestion (/ingest + reintentos vencidos)
            while running:
                queued_task = resilient_ingest_queue.get_nowait()
                if queued_task is None:
                    break
                disk_ok, free_gb = check_disk_space(LOCAL_HLS_STORAGE_DIR)
                if not disk_ok:
                    logger.warning(
                        f"[JobQueue] Espacio insuficiente ({free_gb:.2f} GB < {MIN_FREE_DISK_GB:.2f} GB). "
                        f"Difiriendo task_id={queued_task.task_id} por 15s."
                    )
                    resilient_ingest_queue.requeue_immediate(queued_task, delay_seconds=15.0)
                    break
                executor_pool.submit(_execute_queued_ingest_worker, queued_task)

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

            # 5. Espera reactiva: despierta instantáneamente con wakeup_event.set() o al vencer el próximo reintento
            wait_seconds = resilient_ingest_queue.next_retry_wait_seconds(POLL_INTERVAL_SECONDS)
            wakeup_event.wait(timeout=wait_seconds)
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
    print(f"  Límite de Velocidad:  {YTDLP_LIMIT_RATE or 'Sin límite (opcional vía YTDLP_LIMIT_RATE)'}")
    print(f"  Reintentos Máximos:   {MAX_DOWNLOAD_RETRIES} (base={RETRY_BASE_DELAY_SECONDS}s)")
    print(f"  Cuentas Conectadas:   {len(accounts)} {[a['provider'] for a in accounts]}")
    print(f"  download_jobs Cola:   {len(queued_jobs)} | Completados: {ready_jobs_count}")
    print(f"  OTT Tasks Cola:       {len(pending_tasks)} | Completados: {completed_count}")
    print(f"  Archivo de Logs:      {LOG_FILE}")
    print("--------------------------------------------------")


def main():
    global YTDLP_LIMIT_RATE
    parser = argparse.ArgumentParser(description="FlixGrab OTT Background Daemon Manager")
    parser.add_argument("action", choices=["run", "start", "stop", "status", "restart", "run-once"], help="Acción a realizar")
    parser.add_argument(
        "--limit-rate",
        dest="limit_rate",
        default=None,
        help="Límite opcional de velocidad para yt-dlp (ej. 5M, 2.5M) para evitar saturar la red del ISP.",
    )
    args = parser.parse_args()

    if args.limit_rate:
        YTDLP_LIMIT_RATE = args.limit_rate.strip() or None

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

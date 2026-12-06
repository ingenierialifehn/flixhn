"""
FlixGrab OTT Background Daemon - Main Service
Servicio en segundo plano que:
1. Expone un micro-servidor HTTP embebido (/trigger, /jobs, /cancel, /health) para ejecución
   inmediata (< 10 ms) cuando Laravel inserta una tarea en `download_jobs`.
2. Monitorea `download_jobs` y `ott_download_tasks` como respaldo automático.
3. Ejecuta descargas concurrentes reportando progreso real en MySQL.
"""

import os
import sys
import json
import time
import queue
import signal
import logging
import argparse
import subprocess
import threading
import ctypes
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from typing import Any, Optional

# Cargar configuración interna
from config import (
    PID_FILE,
    LOG_FILE,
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
cancelled_refs: set = set()
cancelled_lock = threading.Lock()
active_futures_lock = threading.Lock()
active_job_ids: set = set()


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
    try:
        executor = DownloadJobExecutor(
            job_dict,
            is_cancelled_fn=lambda: _is_job_cancelled(job_db_id, job_uuid),
        )
        executor.execute()
    except Exception as exc:
        logger.error(f"Error inesperado ejecutando DownloadJob #{job_db_id}: {exc}")
    finally:
        _clear_cancelled(job_db_id, job_uuid)
        with active_futures_lock:
            active_job_ids.discard(job_db_id)


def _submit_download_job(executor_pool: ThreadPoolExecutor, job_ref: Any) -> bool:
    """Reclama atómicamente una tarea en `download_jobs` y la envía al pool de descarga."""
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
            self._reply(200, {
                "status": "healthy",
                "service": "FlixGrab OTT Background Daemon",
                "pid": os.getpid(),
                "downloads_dir": str(DOWNLOADS_DIR),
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
                tasks = get_pending_tasks()
                if tasks:
                    logger.info(f"Encontradas {len(tasks)} tareas en ott_download_tasks.")
                    for task in tasks:
                        if not running:
                            break
                        downloader = FlixGrabDownloader(task)
                        downloader.execute()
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

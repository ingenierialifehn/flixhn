#!/usr/bin/env python3
"""
Descargador de video con urllib y reintentos (Paso 1) - FlixHN
Uso: python3 downloader.py <url> <title_id>
"""

import re
import sys
import time
from http.client import IncompleteRead
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlparse
from urllib.request import Request, urlopen

TEMP_DOWNLOADS_DIR = Path("temp_downloads")
CHUNK_SIZE = 1024 * 1024  # 1 MB
DEFAULT_TIMEOUT = 60  # segundos (urllib requiere un único número)
MAX_RETRIES = 3
RETRY_DELAY_SECONDS = 5
DEFAULT_EXTENSION = ".mp4"
ALLOWED_EXTENSIONS = {".mp4", ".mkv", ".webm", ".mov", ".ts", ".avi", ".bin"}


def log_info(message: str) -> None:
    print(f"[INFO] {message}", file=sys.stdout, flush=True)


def log_error(message: str) -> None:
    print(f"[ERROR] {message}", file=sys.stderr, flush=True)


def sanitize_title_id(title_id: str) -> str:
    cleaned = re.sub(r"[^a-zA-Z0-9._-]", "_", title_id.strip()).strip("._")
    if not cleaned:
        raise ValueError(f"title_id inválido: '{title_id}'")
    return cleaned


def resolve_output_filename(url: str, title_id: str) -> str:
    safe_id = sanitize_title_id(title_id)
    if Path(safe_id).suffix.lower() in ALLOWED_EXTENSIONS:
        return safe_id
    url_suffix = Path(urlparse(url).path).suffix.lower()
    extension = url_suffix if url_suffix in ALLOWED_EXTENSIONS else DEFAULT_EXTENSION
    return f"{safe_id}{extension}"


def cleanup_part(part_path: Path) -> None:
    if part_path.exists():
        try:
            part_path.unlink()
        except OSError:
            pass


def download_video(url: str, title_id: str, output_dir: Path = TEMP_DOWNLOADS_DIR) -> Path:
    parsed = urlparse(url)
    if parsed.scheme not in ("http", "https") or not parsed.netloc:
        raise ValueError(f"URL inválida: '{url}'. Debe comenzar con http:// o https://")

    output_dir.mkdir(parents=True, exist_ok=True)
    filename = resolve_output_filename(url, title_id)
    final_path = output_dir / filename
    part_path = output_dir / f"{filename}.part"

    headers = {"User-Agent": "FlixHN-OTTSync-Downloader/1.0"}
    log_info(f"Iniciando descarga para título '{title_id}' desde: {url}")

    for attempt in range(1, MAX_RETRIES + 1):
        try:
            req = Request(url, headers=headers)
            with urlopen(req, timeout=DEFAULT_TIMEOUT) as response:
                raw_length = response.headers.get("Content-Length")
                total_bytes = int(raw_length) if raw_length and raw_length.isdigit() else 0
                downloaded_bytes = 0
                last_reported_pct = -1

                with open(part_path, "wb") as f:
                    while True:
                        chunk = response.read(CHUNK_SIZE)
                        if not chunk:
                            break
                        f.write(chunk)
                        downloaded_bytes += len(chunk)

                        if total_bytes > 0:
                            pct = int((downloaded_bytes / total_bytes) * 100)
                            if pct >= last_reported_pct + 10 or pct == 100:
                                last_reported_pct = pct
                                log_info(f"Progreso: {pct}% ({downloaded_bytes}/{total_bytes} bytes)")

                if downloaded_bytes == 0:
                    raise IOError("El archivo descargado está vacío (0 bytes).")

                if total_bytes > 0 and downloaded_bytes < total_bytes:
                    raise IOError(
                        f"Descarga incompleta: {downloaded_bytes} de {total_bytes} bytes recibidos."
                    )

                part_path.replace(final_path)
                log_info(f"Descarga completada: {final_path} ({downloaded_bytes} bytes)")
                return final_path

        except HTTPError as exc:
            cleanup_part(part_path)
            log_error(f"Error HTTP ({exc.code}) en intento {attempt}/{MAX_RETRIES}: {exc.reason}")
            if 400 <= exc.code < 500 and exc.code not in (408, 429):
                raise
            if attempt < MAX_RETRIES:
                log_info(f"Reintentando en {RETRY_DELAY_SECONDS} segundos...")
                time.sleep(RETRY_DELAY_SECONDS)
            else:
                raise

        except (URLError, TimeoutError, IncompleteRead, IOError) as exc:
            cleanup_part(part_path)
            log_error(f"Error de red/descarga en intento {attempt}/{MAX_RETRIES}: {exc}")
            if attempt < MAX_RETRIES:
                log_info(f"Reintentando en {RETRY_DELAY_SECONDS} segundos...")
                time.sleep(RETRY_DELAY_SECONDS)
            else:
                raise

        except Exception:
            cleanup_part(part_path)
            raise

    raise IOError("Máximo de reintentos alcanzado.")


def main() -> int:
    if len(sys.argv) < 3:
        log_error("Uso: python3 downloader.py <url> <title_id>")
        return 1

    url = sys.argv[1]
    title_id = sys.argv[2]

    try:
        download_video(url, title_id)
        return 0
    except HTTPError as exc:
        log_error(f"Error HTTP ({exc.code}) al descargar '{url}': {exc.reason}")
        return 1
    except URLError as exc:
        log_error(f"Error de conexión al descargar '{url}': {exc.reason}")
        return 1
    except TimeoutError:
        log_error(f"Tiempo de espera agotado al descargar: {url}")
        return 1
    except Exception as exc:
        log_error(f"Error durante la descarga: {exc}")
        return 1


if __name__ == "__main__":
    sys.exit(main())

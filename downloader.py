#!/usr/bin/env python3
"""
Daemon de Descarga (Paso 1) - OTTSync / FlixHN
----------------------------------------------
Descarga un archivo binario de video desde una URL dada utilizando la librería
`requests` en modo streaming y lo almacena temporalmente en `temp_downloads/`
con el nombre correspondiente al ID del título.

Uso desde la línea de comandos:
    python downloader.py <url> <title_id>

Ejemplo:
    python downloader.py https://example.com/video_demo.mp4 1024
"""

import argparse
import logging
import re
import sys
from pathlib import Path
from typing import List, Optional
from urllib.parse import urlparse

import requests

# Configuración básica del sistema de registro (logs)
logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
    datefmt="%Y-%m-%d %H:%M:%S",
)
logger = logging.getLogger("ottsync_downloader")

# Constantes de configuración
TEMP_DOWNLOADS_DIR = Path("temp_downloads")
CHUNK_SIZE = 1024 * 1024  # 1 MB por bloque para descargas eficientes en memoria
DEFAULT_TIMEOUT = (10, 60)  # (timeout de conexión, timeout de lectura) en segundos
DEFAULT_EXTENSION = ".mp4"
ALLOWED_EXTENSIONS = {".mp4", ".mkv", ".webm", ".mov", ".ts", ".avi", ".bin"}


def sanitize_title_id(title_id: str) -> str:
    """
    Limpia el ID del título para evitar caracteres inválidos o rutas peligrosas
    (como '..' o separadores de directorio) al construir el nombre del archivo.
    """
    cleaned = re.sub(r"[^a-zA-Z0-9._-]", "_", title_id.strip())
    cleaned = cleaned.strip("._")
    if not cleaned:
        raise ValueError(f"El title_id proporcionado no es válido: '{title_id}'")
    return cleaned


def resolve_output_filename(url: str, title_id: str) -> str:
    """
    Construye el nombre final del archivo usando el ID del título.
    Si el title_id ya incluye una extensión conocida, la conserva; de lo contrario,
    toma la extensión desde la URL o usa '.mp4' por defecto.
    """
    safe_id = sanitize_title_id(title_id)

    # Si el ID ya tiene una extensión soportada, no la duplicamos
    existing_suffix = Path(safe_id).suffix.lower()
    if existing_suffix in ALLOWED_EXTENSIONS:
        return safe_id

    # Intentar detectar la extensión desde la ruta de la URL
    url_path = urlparse(url).path
    url_suffix = Path(url_path).suffix.lower()
    extension = url_suffix if url_suffix in ALLOWED_EXTENSIONS else DEFAULT_EXTENSION

    return f"{safe_id}{extension}"


def download_video(url: str, title_id: str, output_dir: Path = TEMP_DOWNLOADS_DIR) -> Path:
    """
    Descarga un archivo binario desde `url` y lo guarda en `output_dir`
    con el nombre basado en `title_id`.

    Args:
        url: URL de origen del video (por ejemplo, enlace crudo de OTTSync).
        title_id: Identificador único del título a descargar.
        output_dir: Carpeta destino para los archivos temporales.

    Returns:
        Path del archivo descargado exitosamente.

    Raises:
        ValueError: Si la URL o el title_id son inválidos.
        requests.RequestException: Si ocurre un error HTTP o de red.
        OSError: Si ocurre un error al escribir en disco.
    """
    # Validar esquema básico de la URL
    parsed_url = urlparse(url)
    if parsed_url.scheme not in ("http", "https") or not parsed_url.netloc:
        raise ValueError(f"URL inválida: '{url}'. Debe comenzar con http:// o https://")

    # Crear la carpeta temp_downloads/ si aún no existe
    output_dir.mkdir(parents=True, exist_ok=True)

    filename = resolve_output_filename(url, title_id)
    final_path = output_dir / filename
    temp_part_path = output_dir / f"{filename}.part"

    headers = {
        "User-Agent": "FlixHN-OTTSync-Downloader/1.0",
    }

    logger.info("Iniciando descarga para título '%s' desde: %s", title_id, url)

    try:
        # Realizar solicitud GET en modo streaming para no cargar todo el video en RAM
        with requests.get(url, headers=headers, stream=True, timeout=DEFAULT_TIMEOUT) as response:
            # Lanza HTTPError si el código de estado es 4xx o 5xx
            response.raise_for_status()

            total_bytes = int(response.headers.get("Content-Length", 0))
            downloaded_bytes = 0

            # Escribir primero en un archivo temporal .part para evitar archivos corruptos
            with open(temp_part_path, "wb") as file_handle:
                for chunk in response.iter_content(chunk_size=CHUNK_SIZE):
                    if chunk:  # Filtrar chunks vacíos de keep-alive
                        file_handle.write(chunk)
                        downloaded_bytes += len(chunk)

            if downloaded_bytes == 0:
                raise IOError("El archivo descargado está vacío (0 bytes).")

            # Mover el archivo temporal al nombre final una vez completada la descarga
            temp_part_path.replace(final_path)

            if total_bytes > 0:
                logger.info(
                    "Descarga completada: '%s' (%d / %d bytes)",
                    final_path,
                    downloaded_bytes,
                    total_bytes,
                )
            else:
                logger.info(
                    "Descarga completada: '%s' (%d bytes)",
                    final_path,
                    downloaded_bytes,
                )

            return final_path

    except Exception:
        # Limpiar archivo parcial si la descarga falló a mitad de camino
        if temp_part_path.exists():
            try:
                temp_part_path.unlink()
            except OSError:
                pass
        raise


def parse_args(argv: Optional[List[str]] = None) -> argparse.Namespace:
    """Define y analiza los argumentos recibidos por línea de comandos."""
    parser = argparse.ArgumentParser(
        description="Descarga un archivo de video binario desde una URL hacia temp_downloads/."
    )
    parser.add_argument(
        "url",
        help="URL del archivo de video a descargar (ej. https://ejemplo.com/video.mp4).",
    )
    parser.add_argument(
        "title_id",
        help="ID del título con el que se guardará el archivo descargado.",
    )
    return parser.parse_args(argv)


def main(argv: Optional[List[str]] = None) -> int:
    """Punto de entrada principal del script CLI."""
    args = parse_args(argv)

    try:
        download_video(args.url, args.title_id)
        return 0
    except ValueError as exc:
        logger.error("Error de validación en los argumentos: %s", exc)
        return 1
    except requests.exceptions.Timeout:
        logger.error("Error de descarga: tiempo de espera agotado al conectar con %s", args.url)
        return 1
    except requests.exceptions.HTTPError as exc:
        status_code = exc.response.status_code if exc.response is not None else "desconocido"
        logger.error("Error HTTP (%s) al descargar '%s': %s", status_code, args.url, exc)
        return 1
    except requests.exceptions.RequestException as exc:
        logger.error("Error de red al descargar '%s': %s", args.url, exc)
        return 1
    except OSError as exc:
        logger.error("Error de escritura en disco para el título '%s': %s", args.title_id, exc)
        return 1
    except Exception as exc:
        logger.error("Error inesperado durante la descarga: %s", exc)
        return 1


if __name__ == "__main__":
    sys.exit(main())
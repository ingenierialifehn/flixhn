#!/usr/bin/env python3
"""
FlixHn - Offline Media Ingestion Worker (Stream Processing & Local Storage)

Procesa streams HLS (.m3u8) autorizados para uso personal/local y los guarda
en almacenamiento local en formato MP4 utilizando FFmpeg sin recodificación.

Uso CLI:
    python3 video_downloader.py --stream-url "https://example.com/playlist.m3u8" --title "Mi Película 2026"
    python3 video_downloader.py "https://example.com/playlist.m3u8" "Mi Película 2026"
"""

# from __future__ import annotations

import argparse
import json
import logging
import os
import re
import shutil
import subprocess
import sys
import unicodedata
from pathlib import Path
from typing import Any, Dict, List, Optional, Union
from urllib.parse import urlparse

# Configuración de Local Storage
DEFAULT_STORAGE_DIR = os.getenv("FLIXHN_MEDIA_DIR", "/var/www/html/storage/media")
MAX_FILENAME_LENGTH = 50
MP4_EXTENSION = ".mp4"

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(name)s: %(message)s",
)
logger = logging.getLogger("flixhn.media_ingestion")


def _normalize_ascii(text: str) -> str:
    """Normaliza caracteres Unicode (acentos/diacríticos) a su equivalente ASCII."""
    normalized = unicodedata.normalize("NFKD", text)
    return "".join(ch for ch in normalized if unicodedata.category(ch) != "Mn")


def clean_filename(
    title: str,
    storage_dir: Union[str, Path] = DEFAULT_STORAGE_DIR,
    max_length: int = MAX_FILENAME_LENGTH,
) -> str:
    """
    Genera un nombre de archivo seguro y único para almacenamiento local en MP4.

    Reglas:
    - Reemplaza espacios por guiones bajos (_).
    - Elimina caracteres especiales no alfanuméricos excepto '-' y '_'.
    - Limita la longitud total del nombre de archivo a 50 caracteres (incluyendo '.mp4').
    - Asegura la extensión '.mp4'.
    - Verifica si el archivo ya existe en `storage_dir`; si existe, agrega un sufijo
      numérico incremental (_1, _2, ...) para evitar sobrescritura.
    """
    raw_title = _normalize_ascii(str(title or "").strip())

    # Quitar extensión .mp4 si ya venía incluida en el título
    if raw_title.lower().endswith(MP4_EXTENSION):
        raw_title = raw_title[: -len(MP4_EXTENSION)]

    # 1. Reemplazar espacios (uno o más) por guiones bajos '_'
    sanitized = re.sub(r"\s+", "_", raw_title)

    # 2. Eliminar caracteres especiales no alfanuméricos excepto '-' y '_'
    sanitized = re.sub(r"[^A-Za-z0-9_-]", "", sanitized)

    # Colapsar guiones bajos duplicados y limpiar extremos
    sanitized = re.sub(r"_+", "_", sanitized).strip("_-")

    if not sanitized:
        sanitized = "media_asset"

    # 3. Limitar la longitud máxima reservando espacio para '.mp4'
    max_base_len = max(1, max_length - len(MP4_EXTENSION))
    base_name = sanitized[:max_base_len].rstrip("_-") or "media_asset"

    # 4. Asegurar la extensión '.mp4'
    candidate_filename = f"{base_name}{MP4_EXTENSION}"
    target_dir = Path(storage_dir)

    # 5. Verificar colisiones en disco y añadir sufijo numérico (_1, _2, ...)
    counter = 1
    while (target_dir / candidate_filename).exists():
        suffix = f"_{counter}"
        allowed_stem_len = max(1, max_base_len - len(suffix))
        trimmed_base = base_name[:allowed_stem_len].rstrip("_-") or "media"
        candidate_filename = f"{trimmed_base}{suffix}{MP4_EXTENSION}"
        counter += 1

    return candidate_filename


def validate_stream_url(stream_url: str) -> str:
    """Valida que la URL del stream HLS utilice un esquema HTTP/HTTPS seguro."""
    url = str(stream_url or "").strip()
    if not url:
        raise ValueError("El parámetro 'stream_url' no puede estar vacío.")

    if url.startswith("-"):
        raise ValueError("El parámetro 'stream_url' contiene un formato inválido.")

    parsed = urlparse(url)
    if parsed.scheme not in ("http", "https") or not parsed.netloc:
        raise ValueError(
            "La URL del stream debe ser una dirección HTTP o HTTPS válida."
        )

    return url


def find_ffmpeg_binary() -> str:
    """Resuelve la ruta al ejecutable de FFmpeg en el sistema."""
    env_ffmpeg = os.getenv("FFMPEG_PATH", "").strip()
    if env_ffmpeg:
        resolved = shutil.which(env_ffmpeg) or (
            env_ffmpeg if os.path.isfile(env_ffmpeg) else None
        )
        if resolved:
            return resolved

    system_ffmpeg = shutil.which("ffmpeg")
    if system_ffmpeg:
        return system_ffmpeg

    raise FileNotFoundError(
        "No se encontró el binario 'ffmpeg' en el sistema. "
        "Instálalo con: sudo apt update && sudo apt install -y ffmpeg"
    )


def ingest_media_stream(
    stream_url: str,
    title: str,
    storage_dir: Union[str, Path] = DEFAULT_STORAGE_DIR,
) -> Dict[str, Any]:
    """
    Ejecuta el proceso de Media Ingestion y Stream Processing con FFmpeg.

    Convierte el stream HLS (.m3u8) a un archivo MP4 local usando copia directa
    de streams (`-c copy`) sin recodificar y formato MP4 (`-f mp4`).
    """
    output_path: Optional[Path] = None

    try:
        validated_url = validate_stream_url(stream_url)
        clean_title = str(title or "").strip()
        if not clean_title:
            raise ValueError("El parámetro 'title' no puede estar vacío.")

        target_dir = Path(storage_dir)
        target_dir.mkdir(parents=True, exist_ok=True)

        if not os.access(target_dir, os.W_OK):
            raise PermissionError(
                f"El directorio de Local Storage '{target_dir}' no tiene permisos de escritura."
            )

        filename = clean_filename(clean_title, storage_dir=target_dir)
        output_path = target_dir / filename
        ffmpeg_bin = find_ffmpeg_binary()

        # Comando FFmpeg: ffmpeg -i [stream_url] -c copy -f mp4 [output_path].mp4
        command = [
            ffmpeg_bin,
            "-i",
            validated_url,
            "-c",
            "copy",
            "-f",
            "mp4",
            str(output_path),
        ]

        logger.info(
            "Iniciando Media Ingestion | title='%s' | output='%s'",
            clean_title,
            output_path,
        )

        completed = subprocess.run(
            command,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            universal_newlines=True,
            check=True,
        )

        file_size = output_path.stat().st_size if output_path.exists() else 0
        logger.info(
            "Stream Processing completado | file='%s' | size=%d bytes",
            output_path,
            file_size,
        )

        return {
            "status": "success",
            "message": "Media ingestion completed successfully",
            "title": clean_title,
            "filename": filename,
            "output_path": str(output_path),
            "size_bytes": file_size,
            "returncode": completed.returncode,
        }

    except ValueError as exc:
        logger.error("Error de validación: %s", exc)
        return {
            "status": "error",
            "message": str(exc),
        }
    except FileNotFoundError as exc:
        logger.error("Dependencia faltante: %s", exc)
        return {
            "status": "error",
            "message": str(exc),
        }
    except PermissionError as exc:
        logger.error("Error de permisos en Local Storage: %s", exc)
        return {
            "status": "error",
            "message": str(exc),
        }
    except subprocess.CalledProcessError as exc:
        stderr_tail = (exc.stderr or "").strip().splitlines()[-5:]
        error_detail = " | ".join(stderr_tail) if stderr_tail else str(exc)
        logger.error(
            "FFmpeg falló durante Stream Processing (código %s): %s",
            exc.returncode,
            error_detail,
        )
        # Eliminar archivo parcial vacío si se creó antes del fallo
        if output_path is not None and output_path.exists():
            try:
                if output_path.stat().st_size == 0:
                    output_path.unlink()
            except OSError:
                pass
        return {
            "status": "error",
            "message": f"FFmpeg exited with code {exc.returncode}: {error_detail}",
            "returncode": exc.returncode,
            "output_path": str(output_path) if output_path else None,
        }
    except Exception as exc:
        logger.exception("Error inesperado durante Media Ingestion: %s", exc)
        return {
            "status": "error",
            "message": f"Unexpected error during stream processing: {exc}",
        }


def start_background_ingestion(
    stream_url: str,
    title: str,
    storage_dir: Union[str, Path] = DEFAULT_STORAGE_DIR,
    log_file: Optional[Union[str, Path]] = None,
) -> Dict[str, Any]:
    """
    Inicia el worker en segundo plano mediante `subprocess.Popen` sin bloquear
    al proceso invocador (ideal para integración con APIs REST en Python).
    """
    try:
        validated_url = validate_stream_url(stream_url)
        clean_title = str(title or "").strip()
        if not clean_title:
            raise ValueError("El parámetro 'title' no puede estar vacío.")

        script_path = Path(__file__).resolve()
        cmd = [
            sys.executable,
            str(script_path),
            "--stream-url",
            validated_url,
            "--title",
            clean_title,
            "--storage-dir",
            str(storage_dir),
        ]

        log_handle = (
            open(log_file, "a", encoding="utf-8")
            if log_file
            else subprocess.DEVNULL
        )

        popen_kwargs: Dict[str, Any] = {
            "stdout": log_handle,
            "stderr": subprocess.STDOUT,
            "stdin": subprocess.DEVNULL,
        }
        if os.name == "posix":
            popen_kwargs["start_new_session"] = True

        process = subprocess.Popen(cmd, **popen_kwargs)

        if log_file and log_handle is not subprocess.DEVNULL:
            log_handle.close()

        return {
            "status": "success",
            "message": "Download started",
            "pid": process.pid,
        }
    except Exception as exc:
        logger.error("No se pudo iniciar la ingesta en segundo plano: %s", exc)
        return {
            "status": "error",
            "message": str(exc),
        }


def _parse_args(argv: Optional[List[str]] = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="FlixHn Offline Media Ingestion Worker (HLS/M3U8 -> MP4 Local Storage)"
    )
    parser.add_argument(
        "positional_url",
        nargs="?",
        help="URL directa del stream HLS (.m3u8) (posicional opcional).",
    )
    parser.add_argument(
        "positional_title",
        nargs="?",
        help="Título del contenido multimedia (posicional opcional).",
    )
    parser.add_argument(
        "--stream-url",
        dest="stream_url",
        help="URL directa del stream HLS (.m3u8).",
    )
    parser.add_argument(
        "--title",
        dest="title",
        help="Título de la película o serie.",
    )
    parser.add_argument(
        "--storage-dir",
        default=DEFAULT_STORAGE_DIR,
        help=f"Directorio de Local Storage (por defecto: {DEFAULT_STORAGE_DIR}).",
    )
    parser.add_argument(
        "--background",
        action="store_true",
        help="Lanza el procesamiento en segundo plano con subprocess.Popen y retorna de inmediato.",
    )
    parser.add_argument(
        "--json",
        dest="json_output",
        action="store_true",
        help="Imprime el resultado en formato JSON.",
    )

    args = parser.parse_args(argv)
    args.stream_url = args.stream_url or args.positional_url
    args.title = args.title or args.positional_title

    if not args.stream_url or not args.title:
        parser.error("Se requieren 'stream_url' y 'title' (posicionales o con --stream-url y --title).")

    return args


def main(argv: Optional[List[str]] = None) -> int:
    args = _parse_args(argv)

    if args.background:
        result = start_background_ingestion(
            stream_url=args.stream_url,
            title=args.title,
            storage_dir=args.storage_dir,
        )
    else:
        result = ingest_media_stream(
            stream_url=args.stream_url,
            title=args.title,
            storage_dir=args.storage_dir,
        )

    if args.json_output:
        print(json.dumps(result, ensure_ascii=False))
    else:
        stream = sys.stdout if result["status"] == "success" else sys.stderr
        print(json.dumps(result, ensure_ascii=False, indent=2), file=stream)

    return 0 if result["status"] == "success" else 1


if __name__ == "__main__":
    sys.exit(main())

#!/usr/bin/env python3
"""
download_worker.py

Worker FFmpeg para integrar FlixHN con OTTSync / FlixGrab.
Genera nombres de archivo .mp4 dinámicos y seguros a partir del título
de la película y su ID único, garantiza la existencia del directorio
/var/www/html/storage/media/ y evita colisiones agregando sufijos numéricos.
"""

import argparse
import json
import os
import re
import shutil
import subprocess
import sys
import unicodedata
from pathlib import Path
from typing import Any, Dict, Optional, Union

DEFAULT_MEDIA_DIR = os.getenv("FLIXHN_MEDIA_DIR", "/var/www/html/storage/media")
MAX_FILENAME_LENGTH = 50


def _strip_accents(text: str) -> str:
    """Elimina acentos y diacríticos manteniendo los caracteres base ASCII."""
    normalized = unicodedata.normalize("NFKD", text)
    return "".join(ch for ch in normalized if unicodedata.category(ch) != "Mn")


def clean_title(
    title: str,
    unique_id: Optional[Union[str, int]] = None,
    max_length: int = MAX_FILENAME_LENGTH,
) -> str:
    """
    Convierte el título de la película (y su ID único opcional) en un nombre de archivo .mp4 seguro.

    Reglas:
    - Reemplaza espacios con guiones bajos (_).
    - Elimina caracteres especiales como :, /, \\, *, ?, ", <, >, | y otros no alfanuméricos.
    - Incorpora el unique_id si se proporciona para evitar colisiones entre títulos iguales.
    - Limita la longitud máxima del nombre base a 50 caracteres (sin contar '.mp4').
    """
    raw_title = _strip_accents(str(title or "").strip())
    # Reemplazar espacios (uno o más) con guiones bajos
    clean = re.sub(r"\s+", "_", raw_title)
    # Eliminar caracteres especiales: permitir solo letras ASCII, números, guiones y guiones bajos
    clean = re.sub(r"[^A-Za-z0-9_\-]", "", clean)
    # Colapsar guiones bajos repetidos y limpiar extremos
    clean = re.sub(r"_+", "_", clean).strip("_")

    if not clean:
        clean = "video"

    clean_id = ""
    if unique_id is not None:
        raw_id = _strip_accents(str(unique_id).strip())
        clean_id = re.sub(r"[^A-Za-z0-9\-_]", "", raw_id).strip("_")

    if clean_id:
        suffix = f"_{clean_id}"
        if clean.lower().endswith(suffix.lower()):
            stem = clean[:max_length].rstrip("_") or clean_id[:max_length]
        elif len(clean_id) >= max_length:
            stem = clean_id[:max_length]
        else:
            title_budget = max_length - len(suffix)
            base_part = clean[:title_budget].rstrip("_")
            stem = f"{base_part}{suffix}" if base_part else clean_id
    else:
        stem = clean[:max_length].rstrip("_") or "video"

    return f"{stem}.mp4"


def clean_filename(
    title: str,
    output_dir: Union[str, Path] = DEFAULT_MEDIA_DIR,
    unique_id: Optional[Union[str, int]] = None,
    max_length: int = MAX_FILENAME_LENGTH,
) -> str:
    """
    Limpia el título de una película y devuelve un nombre de archivo .mp4 único y seguro.

    - Reemplaza espacios por guiones bajos (_).
    - Elimina cualquier carácter que no sea letra, número, guion bajo (_) o guion medio (-).
    - Limita el nombre base a un máximo de 50 caracteres y asegura la extensión .mp4.
    - Si el archivo ya existe en `output_dir`, agrega un sufijo numérico (_1, _2, ...)
      para evitar sobrescritura.
    """
    filename = clean_title(title, unique_id=unique_id, max_length=max_length)
    stem, ext = os.path.splitext(filename)

    target_dir = Path(output_dir)
    candidate_name = f"{stem}{ext}"
    candidate_path = target_dir / candidate_name

    counter = 1
    while candidate_path.exists() or Path(f"{candidate_path}.part").exists():
        suffix = f"_{counter}"
        max_stem_len = max(1, max_length - len(suffix))
        trimmed_stem = stem[:max_stem_len].rstrip("_") or "video"
        candidate_name = f"{trimmed_stem}{suffix}{ext}"
        candidate_path = target_dir / candidate_name
        counter += 1

    return candidate_name


def ensure_media_directory(media_dir: Union[str, Path] = DEFAULT_MEDIA_DIR) -> Path:
    """Asegura que el directorio de salida (/var/www/html/storage/media/) exista."""
    target_dir = Path(media_dir)
    target_dir.mkdir(parents=True, exist_ok=True)
    return target_dir


def generate_output_path(
    title: str,
    unique_id: Optional[Union[str, int]] = None,
    media_dir: Union[str, Path] = DEFAULT_MEDIA_DIR,
    max_length: int = MAX_FILENAME_LENGTH,
) -> str:
    """
    Genera la ruta dinámica de salida en /var/www/html/storage/media/{titulo_limpio}.mp4.
    Si el archivo ya existe (o está en descarga .part), agrega un sufijo numérico
    (_1, _2, ...) para evitar sobrescritura accidental.
    """
    target_dir = ensure_media_directory(media_dir)
    unique_name = clean_filename(
        title=title,
        output_dir=target_dir,
        unique_id=unique_id,
        max_length=max_length,
    )
    candidate = target_dir / unique_name
    return candidate.as_posix() if str(media_dir).startswith("/") else str(candidate)


def find_ffmpeg_binary() -> str:
    """Localiza el ejecutable de FFmpeg configurado o disponible en PATH."""
    configured = os.getenv("FFMPEG_PATH", "").strip()
    if configured:
        resolved = shutil.which(configured)
        if resolved:
            return resolved
        if os.path.isfile(configured):
            return configured

    system_bin = shutil.which("ffmpeg")
    if system_bin:
        return system_bin

    return "ffmpeg"


def download_video(
    stream_url: str,
    output_path: str,
    ffmpeg_bin: Optional[str] = None,
    media_dir: Union[str, Path] = DEFAULT_MEDIA_DIR,
) -> bool:
    """
    Descarga un stream HLS (.m3u8) y lo empaqueta en MP4 usando FFmpeg.
    Acepta tanto una ruta completa (/var/www/html/storage/media/archivo.mp4)
    como un título o nombre limpio (ej: 'Fall_for_Me.mp4').
    """
    stream_url = str(stream_url or "").strip()
    if not stream_url:
        print("Error: stream_url está vacío.", file=sys.stderr)
        return False

    raw_output = str(output_path or "").strip()
    if not raw_output:
        print("Error: output_path/título está vacío.", file=sys.stderr)
        return False

    # Si solo se pasó el nombre o título limpio (sin directorio), resolver dentro de media_dir
    if "/" not in raw_output and "\\" not in raw_output:
        target_dir = ensure_media_directory(media_dir)
        base_input = raw_output[:-4] if raw_output.lower().endswith(".mp4") else raw_output
        safe_name = clean_filename(base_input, output_dir=target_dir)
        output_file = target_dir / safe_name
        output_path = output_file.as_posix() if str(media_dir).startswith("/") else str(output_file)
    else:
        output_file = Path(raw_output)
        ensure_media_directory(output_file.parent)
        # Si el destino ya existiera al invocarse directamente, generar nombre con sufijo numérico
        if output_file.exists():
            safe_name = clean_filename(output_file.stem, output_dir=output_file.parent)
            output_file = output_file.parent / safe_name
            output_path = output_file.as_posix() if raw_output.startswith("/") else str(output_file)

    ffmpeg_executable = ffmpeg_bin or find_ffmpeg_binary()

    # Comando FFmpeg exacto: ffmpeg -i [URL] -c copy -f mp4 [RUTA_ARCHIVO].mp4
    cmd = [
        ffmpeg_executable,
        "-i",
        stream_url,
        "-c",
        "copy",
        "-f",
        "mp4",
        output_path,
    ]

    try:
        subprocess.run(cmd, check=True)
        return True
    except FileNotFoundError:
        print(
            f"Error: No se encontró FFmpeg ('{ffmpeg_executable}'). Instala ffmpeg (sudo apt install -y ffmpeg).",
            file=sys.stderr,
        )
        return False
    except PermissionError as exc:
        print(
            f"Error de permisos escribiendo en '{output_path}' (verificar propietario www-data): {exc}",
            file=sys.stderr,
        )
        return False
    except subprocess.CalledProcessError as exc:
        print(f"Error ejecutando FFmpeg (código {exc.returncode}): {exc}", file=sys.stderr)
        # Limpiar archivo incompleto si quedó vacío tras un fallo
        try:
            if output_file.exists() and output_file.stat().st_size == 0:
                output_file.unlink()
        except OSError:
            pass
        return False
    except Exception as exc:
        print(f"Error: {exc}", file=sys.stderr)
        return False


def download_from_flixgrab(
    title: str,
    stream_url: str,
    unique_id: Optional[Union[str, int]] = None,
    media_dir: Union[str, Path] = DEFAULT_MEDIA_DIR,
    dry_run: bool = False,
) -> Dict[str, Any]:
    """
    Flujo integrado FlixHN -> FlixGrab -> FFmpeg:
    1. Limpia el título (y el ID único si se provee) para construir un nombre .mp4 seguro.
    2. Asegura el directorio de salida y agrega sufijo numérico si ya existe el archivo.
    3. Ejecuta FFmpeg con la ruta dinámica generada.
    """
    output_path = generate_output_path(title=title, unique_id=unique_id, media_dir=media_dir)
    filename = os.path.basename(output_path)

    if dry_run:
        return {
            "success": True,
            "dry_run": True,
            "title": title,
            "unique_id": unique_id,
            "filename": filename,
            "output_path": output_path,
            "stream_url": stream_url,
        }

    ok = download_video(stream_url=stream_url, output_path=output_path)
    return {
        "success": ok,
        "dry_run": False,
        "title": title,
        "unique_id": unique_id,
        "filename": filename,
        "output_path": output_path,
        "stream_url": stream_url,
    }


def _build_arg_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        description="FlixHN FFmpeg Worker: descarga streams HLS (.m3u8) con nombres dinámicos seguros."
    )
    parser.add_argument("--title", required=True, help="Título de la película o episodio (ej: 'Fall for Me').")
    parser.add_argument("--stream-url", required=True, help="URL del stream HLS (.m3u8) obtenida desde FlixGrab/OTTSync.")
    parser.add_argument("--id", dest="unique_id", default=None, help="ID único de la película (TMDB/OTT/DB) para evitar conflictos.")
    parser.add_argument(
        "--media-dir",
        default=DEFAULT_MEDIA_DIR,
        help=f"Directorio de salida para los .mp4 (por defecto: {DEFAULT_MEDIA_DIR}).",
    )
    parser.add_argument(
        "--dry-run",
        action="store_true",
        help="Genera la ruta dinámica y valida el directorio sin ejecutar FFmpeg.",
    )
    parser.add_argument(
        "--json",
        dest="json_output",
        action="store_true",
        help="Imprime el resultado en formato JSON.",
    )
    return parser


def main(argv: Optional[list[str]] = None) -> int:
    parser = _build_arg_parser()
    args = parser.parse_args(argv)

    result = download_from_flixgrab(
        title=args.title,
        stream_url=args.stream_url,
        unique_id=args.unique_id,
        media_dir=args.media_dir,
        dry_run=args.dry_run,
    )

    if args.json_output:
        print(json.dumps(result, ensure_ascii=False))
    else:
        print(f"Archivo a descargar: {result['output_path']}")
        if result["dry_run"]:
            print("Modo dry-run completado (FFmpeg no ejecutado).")
        elif result["success"]:
            print("Descarga exitosa")
        else:
            print("Error en la descarga", file=sys.stderr)

    return 0 if result["success"] else 1


if __name__ == "__main__":
    sys.exit(main())

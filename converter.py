#!/usr/bin/env python3
"""
Conversor MP4 a HLS con FFmpeg (Paso 2) - FlixHN
Uso: python3 converter.py <input_file> <output_dir>
"""

import shutil
import subprocess
import sys
from pathlib import Path

PLAYLIST_FILENAME = "index.m3u8"


def log_info(message: str) -> None:
    print(f"[INFO] {message}", file=sys.stdout, flush=True)


def log_error(message: str) -> None:
    print(f"[ERROR] {message}", file=sys.stderr, flush=True)


def check_ffmpeg() -> str:
    ffmpeg_bin = shutil.which("ffmpeg")
    if not ffmpeg_bin:
        raise RuntimeError(
            "FFmpeg no está instalado o no se encuentra en PATH."
        )
    return ffmpeg_bin


def convert_to_hls(input_file: str, output_dir: str) -> Path:
    ffmpeg_bin = check_ffmpeg()

    input_path = Path(input_file)
    if not input_path.is_file():
        raise FileNotFoundError(f"El archivo de entrada no existe: '{input_path}'")
    if input_path.stat().st_size == 0:
        raise ValueError(f"El archivo de entrada está vacío (0 bytes): '{input_path}'")

    output_path = Path(output_dir)
    if output_path.exists() and not output_path.is_dir():
        raise ValueError(f"La ruta de salida no es un directorio: '{output_path}'")
    output_path.mkdir(parents=True, exist_ok=True)

    playlist_path = output_path / PLAYLIST_FILENAME
    segment_pattern = output_path / "segment_%03d.ts"

    command = [
        ffmpeg_bin,
        "-y",
        "-i", str(input_path),
        "-c:v", "libx264",
        "-profile:v", "baseline",
        "-level", "3.0",
        "-s", "1280x720",
        "-c:a", "aac",
        "-start_number", "0",
        "-hls_time", "6",
        "-hls_list_size", "0",
        "-hls_segment_filename", str(segment_pattern),
        "-f", "hls",
        str(playlist_path),
    ]

    log_info(f"Iniciando conversión HLS: '{input_path}' -> '{playlist_path}'")

    try:
        subprocess.run(
            command,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
            encoding="utf-8",
            errors="replace",
            check=True,
            stdin=subprocess.DEVNULL,
        )
    except subprocess.CalledProcessError as exc:
        stderr_tail = "\n".join((exc.stderr or "").strip().splitlines()[-15:])
        raise RuntimeError(
            f"FFmpeg falló con código {exc.returncode}:\n{stderr_tail or 'Sin salida en stderr.'}"
        ) from exc

    if not playlist_path.is_file() or playlist_path.stat().st_size == 0:
        raise RuntimeError(f"No se generó un '{PLAYLIST_FILENAME}' válido en '{output_path}'.")

    ts_count = len(list(output_path.glob("*.ts")))
    log_info(f"Conversión completada: '{playlist_path}' ({ts_count} segmentos .ts)")
    return playlist_path


def main() -> int:
    if len(sys.argv) < 3:
        log_error("Uso: python3 converter.py <input_file> <output_dir>")
        return 1

    input_file = sys.argv[1]
    output_dir = sys.argv[2]

    try:
        convert_to_hls(input_file, output_dir)
        return 0
    except Exception as exc:
        log_error(str(exc))
        return 1


if __name__ == "__main__":
    sys.exit(main())

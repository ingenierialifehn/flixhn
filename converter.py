#!/usr/bin/env python3
"""
Conversor HLS con FFmpeg (Paso 2) - OTTSync / FlixHN
----------------------------------------------------
Convierte un archivo de video MP4 descargado en una lista de reproducción
y segmentos HLS (.m3u8 y .ts) listos para streaming adaptativo.

Uso desde la línea de comandos:
    python converter.py <input_file> <output_dir>

Ejemplo:
    python converter.py temp_downloads/1024.mp4 media/movies/1024/
"""

import argparse
import logging
import shutil
import subprocess
import sys
from pathlib import Path
from typing import List, Optional

# Configuración básica del sistema de registro (logs)
logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
    datefmt="%Y-%m-%d %H:%M:%S",
)
logger = logging.getLogger("ottsync_converter")

PLAYLIST_FILENAME = "index.m3u8"


class FFmpegNotFoundError(RuntimeError):
    """Error lanzado cuando FFmpeg no está instalado o no está disponible en PATH."""


class FFmpegConversionError(RuntimeError):
    """Error lanzado cuando el proceso de transcodificación con FFmpeg falla."""


def check_ffmpeg_installed() -> str:
    """
    Verifica si FFmpeg está instalado y ejecutable en el sistema.

    Returns:
        Ruta absoluta al ejecutable de FFmpeg.

    Raises:
        FFmpegNotFoundError: Si FFmpeg no se encuentra en PATH o no responde.
    """
    ffmpeg_path = shutil.which("ffmpeg")
    if not ffmpeg_path:
        raise FFmpegNotFoundError(
            "FFmpeg no está instalado o no se encuentra en la variable de entorno PATH. "
            "Instálalo antes de ejecutar este script (ej. 'winget install Gyan.FFmpeg' en Windows, "
            "'sudo apt install ffmpeg' en Ubuntu/Debian o 'brew install ffmpeg' en macOS)."
        )

    try:
        result = subprocess.run(
            [ffmpeg_path, "-version"],
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
            encoding="utf-8",
            errors="replace",
            check=True,
            stdin=subprocess.DEVNULL,
        )
        version_line = result.stdout.splitlines()[0] if result.stdout else "versión desconocida"
        logger.info("FFmpeg detectado correctamente: %s (%s)", version_line, ffmpeg_path)
    except (OSError, subprocess.SubprocessError) as exc:
        raise FFmpegNotFoundError(
            f"Se encontró el binario en '{ffmpeg_path}', pero no se pudo ejecutar FFmpeg: {exc}"
        ) from exc

    return ffmpeg_path


def build_ffmpeg_command(
    input_file: Path,
    output_dir: Path,
    ffmpeg_executable: str = "ffmpeg",
) -> List[str]:
    """
    Construye el comando FFmpeg exacto para generar los segmentos HLS y el manifiesto index.m3u8.
    """
    playlist_path = output_dir / PLAYLIST_FILENAME
    return [
        ffmpeg_executable,
        "-i", str(input_file),
        "-profile:v", "baseline",
        "-level", "3.0",
        "-s", "1280x720",
        "-start_number", "0",
        "-hls_time", "6",
        "-hls_list_size", "0",
        "-f", "hls",
        str(playlist_path),
    ]


def convert_mp4_to_hls(input_file: str, output_dir: str) -> Path:
    """
    Convierte un archivo MP4 en segmentos HLS dentro de la carpeta de destino.

    Args:
        input_file: Ruta al archivo MP4 de entrada (ej. temp_downloads/1024.mp4).
        output_dir: Carpeta destino donde se guardarán los segmentos y el index.m3u8.

    Returns:
        Path del archivo index.m3u8 generado.

    Raises:
        FFmpegNotFoundError: Si FFmpeg no está disponible en el sistema.
        FileNotFoundError: Si el archivo de entrada no existe.
        ValueError: Si la ruta de entrada no es un archivo válido o está vacía.
        OSError: Si no se puede crear el directorio de salida.
        FFmpegConversionError: Si FFmpeg retorna un código de salida distinto de cero.
    """
    # 1. Verificar que FFmpeg esté instalado antes de iniciar la conversión
    ffmpeg_executable = check_ffmpeg_installed()

    # 2. Validar archivo de entrada
    input_path = Path(input_file)
    if not input_path.exists():
        raise FileNotFoundError(f"El archivo de entrada no existe: '{input_path}'")
    if not input_path.is_file():
        raise ValueError(f"La ruta de entrada no corresponde a un archivo válido: '{input_path}'")
    if input_path.stat().st_size == 0:
        raise ValueError(f"El archivo de entrada está vacío (0 bytes): '{input_path}'")

    # 3. Asegurar que la carpeta de salida exista
    output_path = Path(output_dir)
    if output_path.exists() and not output_path.is_dir():
        raise ValueError(
            f"La ruta de salida existe pero no es una carpeta: '{output_path}'"
        )
    output_path.mkdir(parents=True, exist_ok=True)
    logger.info("Carpeta de salida verificada/creada: '%s'", output_path)

    # 4. Construir y ejecutar comando FFmpeg
    playlist_path = output_path / PLAYLIST_FILENAME
    command = build_ffmpeg_command(
        input_file=input_path,
        output_dir=output_path,
        ffmpeg_executable=ffmpeg_executable,
    )

    logger.info("Iniciando conversión HLS: '%s' -> '%s'", input_path, playlist_path)
    logger.info("Ejecutando comando: %s", subprocess.list2cmdline(command))

    try:
        completed = subprocess.run(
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
        stderr_output = (exc.stderr or "").strip()
        tail_lines = (
            "\n".join(stderr_output.splitlines()[-15:])
            if stderr_output
            else "Sin detalles en stderr."
        )
        raise FFmpegConversionError(
            f"FFmpeg finalizó con código de error {exc.returncode}.\n"
            f"Últimas líneas de salida de FFmpeg:\n{tail_lines}"
        ) from exc
    except OSError as exc:
        raise FFmpegConversionError(
            f"No se pudo iniciar el subproceso de FFmpeg: {exc}"
        ) from exc

    # 5. Validar que el manifiesto HLS y los segmentos se hayan generado correctamente
    if not playlist_path.exists() or playlist_path.stat().st_size == 0:
        raise FFmpegConversionError(
            f"FFmpeg terminó sin error, pero no se generó un '{PLAYLIST_FILENAME}' válido en '{output_path}'."
        )

    ts_segments = sorted(output_path.glob("*.ts"))
    logger.info(
        "Conversión HLS completada con éxito: '%s' (%d segmentos .ts generados).",
        playlist_path,
        len(ts_segments),
    )

    if completed.stderr:
        logger.debug("Salida detallada de FFmpeg:\n%s", completed.stderr.strip())

    return playlist_path


def parse_args(argv: Optional[List[str]] = None) -> argparse.Namespace:
    """Define y analiza los argumentos recibidos por línea de comandos."""
    parser = argparse.ArgumentParser(
        description="Convierte un archivo MP4 en segmentos HLS (.m3u8 y .ts) usando FFmpeg."
    )
    parser.add_argument(
        "input_file",
        help="Ruta al archivo MP4 descargado (ej. temp_downloads/1024.mp4).",
    )
    parser.add_argument(
        "output_dir",
        help="Carpeta de destino donde se guardarán los segmentos HLS (ej. media/movies/1024/).",
    )
    return parser.parse_args(argv)


def main(argv: Optional[List[str]] = None) -> int:
    """Punto de entrada principal del script CLI."""
    args = parse_args(argv)

    try:
        convert_mp4_to_hls(args.input_file, args.output_dir)
        return 0
    except FFmpegNotFoundError as exc:
        logger.error("Error de dependencia: %s", exc)
        return 1
    except FileNotFoundError as exc:
        logger.error("Archivo no encontrado: %s", exc)
        return 1
    except ValueError as exc:
        logger.error("Error de validación: %s", exc)
        return 1
    except FFmpegConversionError as exc:
        logger.error("Error durante la conversión con FFmpeg: %s", exc)
        return 1
    except OSError as exc:
        logger.error("Error del sistema de archivos: %s", exc)
        return 1
    except KeyboardInterrupt:
        logger.warning("Conversión cancelada por el usuario (Ctrl+C).")
        return 130
    except Exception as exc:
        logger.error("Error inesperado durante la conversión HLS: %s", exc)
        return 1


if __name__ == "__main__":
    sys.exit(main())
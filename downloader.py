#!/usr/bin/env python3
"""
Descargador de video con yt-dlp corregido (Paso 1) - FlixHN
Uso: python3 downloader.py <url> <title_id>
"""
import re
import sys
import subprocess
from pathlib import Path

TEMP_DOWNLOADS_DIR = Path("temp_downloads")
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
    # Intentar obtener la extensión de la URL
    suffix = ""
    if "." in safe_id:
        parts = safe_id.rsplit(".", 1)
        suffix = "." + parts[-1].lower()
    
    extension = suffix if suffix in ALLOWED_EXTENSIONS else DEFAULT_EXTENSION
    return f"{safe_id}{extension}"

def download_with_ytdlp(url: str, title_id: str, output_dir: Path = TEMP_DOWNLOADS_DIR) -> Path:
    """Usa yt-dlp para descargar el video."""
    parsed = urllib.parse.urlparse(url)
    if parsed.scheme not in ("http", "https") or not parsed.netloc:
        raise ValueError(f"URL inválida: '{url}'. Debe comenzar con http:// o https://")
    
    output_dir.mkdir(parents=True, exist_ok=True)
    filename = resolve_output_filename(url, title_id)
    final_path = output_dir / filename
    
    # Construir el comando yt-dlp simplificado
    command = [
        "/home/server01/.local/bin/yt-dlp",
        "--newline",
        "--no-check-certificate",
        "--restrict-filenames",
        "-o", str(output_dir / "%(id)s.%(ext)s"),
        url
    ]
    
    log_info(f"Iniciando descarga para título '{title_id}' desde: {url}")
    
    try:
        # Ejecutar yt-dlp
        process = subprocess.Popen(
            command,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            text=True,
            bufsize=1
        )
        
        # Leer la salida en tiempo real
        progress_lines = []
        for line in iter(process.stdout.readline, ''):
            line = line.strip()
            if line:
                progress_lines.append(line)
                # Imprimir líneas importantes
                if "DEBUG:" in line or "ERROR" in line.upper() or "%" in line:
                    print(f"[YT-DLP] {line}", file=sys.stdout, flush=True)
        
        process.wait()
        
        if process.returncode != 0:
            # Últimas líneas de error
            last_errors = "\n".join(progress_lines[-10:])
            raise RuntimeError(f"yt-dlp falló. Últimos logs: {last_errors}")
        
        # Buscar el archivo creado
        created_files = list(output_dir.glob("*"))
        if not created_files:
            raise RuntimeError("yt-dlp no creó ningún archivo.")
        
        # Tomar el último archivo creado
        final_path = max(created_files, key=lambda x: x.stat().st_mtime)
        
        log_info(f"Descarga completada: {final_path} ({final_path.stat().st_size} bytes)")
        return final_path
        
    except subprocess.TimeoutExpired:
        raise TimeoutError("Timeout en descarga con yt-dlp")
    except Exception as e:
        raise RuntimeError(f"Error en descarga con yt-dlp: {str(e)}")

def main() -> int:
    if len(sys.argv) < 3:
        log_error("Uso: python3 downloader.py <url> <title_id>")
        return 1
    
    url = sys.argv[1]
    title_id = sys.argv[2]
    
    try:
        download_with_ytdlp(url, title_id)
        return 0
    except Exception as exc:
        log_error(str(exc))
        return 1

if __name__ == "__main__":
    import urllib.parse
    sys.exit(main())
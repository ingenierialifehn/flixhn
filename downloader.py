#!/usr/bin/env python3
"""
Descargador de video usando curl (Paso 1) - FlixHN
Uso: python3 downloader.py <url> <title_id>
"""
import re
import sys
import subprocess
from pathlib import Path
from urllib.parse import urlparse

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
    if Path(safe_id).suffix.lower() in ALLOWED_EXTENSIONS:
        return safe_id
    url_suffix = Path(urlparse(url).path).suffix.lower()
    extension = url_suffix if url_suffix in ALLOWED_EXTENSIONS else DEFAULT_EXTENSION
    return f"{safe_id}{extension}"

def download_video(url: str, title_id: str, output_dir: Path = TEMP_DOWNLOADS_DIR) -> Path:
    parsed = urlparse(url)
    if parsed.scheme not in ("http", "https") or not parsed.netloc:
        raise ValueError(f"URL inválida: '{url}'. Debe comenzar con http:// o https://")
    
    output_dir.mkdir(parents=True, exist_ok=True)
    filename = resolve_output_filename(url, title_id)
    final_path = output_dir / filename
    
    log_info(f"Iniciando descarga para título '{title_id}' desde: {url}")
    
    try:
        # Comando curl con opciones para Netflix
        cmd = [
            "curl",
            "-L",  # Seguir redirecciones
            "-C", "-",  # Continuar descarga si se interrumpe
            "-o", str(final_path),
            "-A", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
            "-H", "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8",
            "-H", "Accept-Language: en-US,en;q=0.5",
            "-H", "Accept-Encoding: gzip, deflate, br",
            "-H", "Connection: keep-alive",
            "-H", "Upgrade-Insecure-Requests: 1",
            url
        ]
        
        result = subprocess.run(cmd, capture_output=True, text=True)
        
        if result.returncode != 0:
            raise RuntimeError(f"curl falló: {result.stderr}")
        
        # Verificar que el archivo existe y no está vacío
        if not final_path.exists():
            raise FileNotFoundError(f"El archivo no se encontró después de la descarga: {final_path}")
        
        if final_path.stat().st_size == 0:
            raise IOError("El archivo descargado está vacío (0 bytes).")
        
        log_info(f"Descarga completada: {final_path} ({final_path.stat().st_size} bytes)")
        return final_path
        
    except Exception as e:
        log_error(f"Error durante la descarga: {e}")
        raise

def main() -> int:
    if len(sys.argv) < 3:
        log_error("Uso: python3 downloader.py <url> <title_id>")
        return 1
    url = sys.argv[1]
    title_id = sys.argv[2]
    try:
        download_video(url, title_id)
        return 0
    except Exception as exc:
        log_error(f"Error durante la descarga: {exc}")
        return 1

if __name__ == "__main__":
    sys.exit(main())
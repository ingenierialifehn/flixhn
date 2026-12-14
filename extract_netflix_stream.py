import subprocess
import sys
import json

def get_netflix_full_stream(netflix_id, cookie_file):
    """
    Extrae el stream completo (no solo el tráiler) usando yt-dlp.
    """
    url = f"https://www.netflix.com/watch/{netflix_id}"
    
    # Comando actualizado para forzar la búsqueda del video completo
    cmd = [
        "yt-dlp",
        "--print", "%(url)s", # Imprime la URL final
        "--no-check-certificates",
        "--user-agent", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36",
        f"--cookies={cookie_file}",
        "-f", "best", # Mejor calidad disponible
        "--no-warnings",
        url
    ]
    
    try:
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=60)
        if result.returncode == 0 and result.stdout.strip():
            return {"success": True, "url": result.stdout.strip()}
        else:
            return {"success": False, "error": result.stderr or "No se pudo extraer el stream completo"}
    except Exception as e:
        return {"success": False, "error": str(e)}

if __name__ == "__main__":
    if len(sys.argv) < 3:
        print("Uso: python3 extract_netflix_stream.py <ID> <ruta_cookies>")
        sys.exit(1)
        
    n_id = sys.argv[1]
    c_file = sys.argv[2]
    
    res = get_netflix_full_stream(n_id, c_file)
    print(json.dumps(res))
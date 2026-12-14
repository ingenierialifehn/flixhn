import subprocess
import sys
import json

def get_netflix_best_quality(netflix_id, cookie_file):
    """
    Obtiene la mejor calidad de video disponible (MP4 o M3U8) usando yt-dlp.
    """
    url = f"https://www.netflix.com/watch/{netflix_id}"
    
    # Comando optimizado para forzar la mejor calidad y evitar trailers si es posible
    cmd = [
        "yt-dlp",
        "--print", "%(url)s",
        "--no-check-certificates",
        "--user-agent", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36",
        f"--cookies={cookie_file}",
        "-f", "bestvideo[ext=mp4]+bestaudio[ext=m4a]/best[ext=mp4]/best", # Prioriza MP4 de alta calidad
        "--no-warnings",
        "--quiet",
        url
    ]
    
    try:
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=60)
        if result.returncode == 0 and result.stdout.strip():
            # Limpiar cualquier carácter extraño y tomar la primera URL válida
            urls = [u.strip() for u in result.stdout.strip().split('\n') if u.strip()]
            if urls:
                return {"success": True, "url": urls[0]}
        
        return {"success": False, "error": "No se pudo encontrar una URL de video válida"}
    except Exception as e:
        return {"success": False, "error": str(e)}

if __name__ == "__main__":
    if len(sys.argv) < 3:
        print("Uso: python3 extract_netflix_stream.py <ID> <ruta_cookies>")
        sys.exit(1)
        
    n_id = sys.argv[1]
    c_file = sys.argv[2]
    
    res = get_netflix_best_quality(n_id, c_file)
    print(json.dumps(res))
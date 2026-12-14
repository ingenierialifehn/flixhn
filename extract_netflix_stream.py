import subprocess
import sys
import json

def get_netflix_stream(netflix_id, cookie_file):
    """
    Usa yt-dlp para extraer la URL del stream HLS más alta disponible.
    """
    url = f"https://www.netflix.com/watch/{netflix_id}"
    
    # Comando yt-dlp robusto para Netflix
    cmd = [
        "yt-dlp",
        "--flat-playlist", # Solo metadata si falla el video directo
        "--print", "%(url)s", # Imprime la URL final del video
        "--no-check-certificates",
        "--user-agent", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36",
        f"--cookies={cookie_file}",
        "-f", "bestvideo+bestaudio/best", # Mejor calidad posible
        url
    ]
    
    try:
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=30)
        if result.returncode == 0 and result.stdout.strip():
            return {"success": True, "url": result.stdout.strip()}
        else:
            # Si falla, intentamos buscar el m3u8 en el stderr o stdout crudo
            return {"success": False, "error": result.stderr or "No se pudo extraer"}
    except Exception as e:
        return {"success": False, "error": str(e)}

if __name__ == "__main__":
    if len(sys.argv) < 3:
        print("Uso: python3 extract_netflix_stream.py <ID> <ruta_cookies>")
        sys.exit(1)
        
    n_id = sys.argv[1]
    c_file = sys.argv[2]
    
    # Ajusta esta ruta a tu archivo de cookies real
    if not c_file.startswith("/"):
        c_file = f"/home/server01/MediaImporter/configs/Cookies/{c_file}"
        
    res = get_netflix_stream(n_id, c_file)
    print(json.dumps(res))
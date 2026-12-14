import subprocess
import sys
import json

def get_netflix_dash_manifest(netflix_id, cookie_file):
    """
    Extrae el manifiesto DASH (.mpd) para la calidad más alta disponible.
    """
    url = f"https://www.netflix.com/watch/{netflix_id}"
    
    # Forzamos yt-dlp a que nos dé la URL del manifiesto o el mejor video fragmentado
    cmd = [
        "yt-dlp",
        "--print", "%(url)s",
        "--no-check-certificates",
        "--user-agent", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36",
        f"--cookies={cookie_file}",
        "-f", "best", # Dejar que yt-dlp elija la mejor calidad disponible
        "--no-warnings",
        "--quiet",
        url
    ]
    
    try:
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=60)
        if result.returncode == 0 and result.stdout.strip():
            urls = [u.strip() for u in result.stdout.strip().split('\n') if u.strip()]
            if urls:
                # Si empieza con http y termina en mpd, es el manifiesto maestro
                if urls[0].endswith('.mpd'):
                    return {"success": True, "url": urls[0], "type": "dash"}
                # Si es mp4, es probablemente solo el tráiler
                return {"success": True, "url": urls[0], "type": "mp4_trailer"}
        
        return {"success": False, "error": "No se pudo encontrar el manifiesto"}
    except Exception as e:
        return {"success": False, "error": str(e)}

if __name__ == "__main__":
    if len(sys.argv) < 3:
        print("Uso: python3 extract_netflix_stream.py <ID> <ruta_cookies>")
        sys.exit(1)
        
    n_id = sys.argv[1]
    c_file = sys.argv[2]
    
    res = get_netflix_dash_manifest(n_id, c_file)
    print(json.dumps(res))
import subprocess
import sys
import json

def get_netflix_dash_manifest(netflix_id, cookie_file):
    """
    Extrae EXCLUSIVAMENTE el manifiesto DASH (.mpd) para la mejor calidad disponible.
    """
    url = f"https://www.netflix.com/watch/{netflix_id}"
    
    # Comando optimizado para forzar la salida del manifiesto maestro
    cmd = [
        "yt-dlp",
        "--print", "%(url)s",
        "--no-check-certificates",
        "--user-agent", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36",
        f"--cookies={cookie_file}",
        "-f", "best", 
        "--no-warnings",
        "--quiet",
        "--verbose", # Para ver qué está buscando yt-dlp si falla
        url
    ]
    
    try:
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=60)
        if result.returncode == 0 and result.stdout.strip():
            urls = [u.strip() for u in result.stdout.strip().split('\n') if u.strip()]
            if urls:
                first_url = urls[0]
                # Verificar si es un manifiesto maestro real
                if first_url.endswith('.mpd'):
                    return {"success": True, "url": first_url, "type": "dash_master"}
                else:
                    # Si no es mpd, intentar buscar dentro del stderr o stdout crudo por .mpd
                    combined_output = result.stdout + result.stderr
                    import re
                    match = re.search(r'(https?://[^"\s]+\.mpd)', combined_output)
                    if match:
                        return {"success": True, "url": match.group(1), "type": "dash_found_in_log"}
                    
                    return {"success": False, "error": f"Se obtuvo {first_url} pero no es .mpd. Tipo: mp4_trailer"}
        
        return {"success": False, "error": "No se pudo extraer ninguna URL"}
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
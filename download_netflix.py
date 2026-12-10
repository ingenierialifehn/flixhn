import requests
import json
import re
import subprocess
import sys

def download_netflix(title_id, cookies_file):
    url = f"https://www.netflix.com/title/{title_id}"
    
    # Leer cookies del archivo Netscape
    session = requests.Session()
    try:
        with open(cookies_file, 'r') as f:
            for line in f:
                if line.startswith('#'): continue
                parts = line.strip().split('\t')
                if len(parts) >= 7:
                    session.cookies.set(parts[4], parts[6], domain=parts[2])
    except Exception as e:
        print(f"Error leyendo cookies: {e}")
        return

    headers = {
        'User-Agent': 'Mozilla/5.0 (Linux; Android 13; SM-G998B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/114.0.0.0 Mobile Safari/537.36',
        'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
        'Accept-Language': 'es-ES,es;q=0.8,en-US;q=0.5,en;q=0.3',
    }
    
    # Deshabilitar redirecciones automáticas para manejarlas manualmente
    session.allow_redirects = False
    
    print(f"Conectando a {url}...")
    response = session.get(url, headers=headers, timeout=30)
    
    # Si hay redirección, seguir la URL final
    if response.status_code in [301, 302, 303, 307, 308]:
        redirect_url = response.headers.get('Location')
        if redirect_url and not redirect_url.startswith('intent://'):
            print(f"Redirigido a: {redirect_url}")
            response = session.get(redirect_url, headers=headers, timeout=30)
        else:
            print(f"Redirección intent no manejada: {redirect_url}")
            return
    elif response.status_code != 200:
        print(f"Error HTTP: {response.status_code}")
        return
    
    # Buscar el JSON de configuración en el source
    match = re.search(r'window\.__NETFLIX__ = ({.*?});', response.text, re.DOTALL)
    if not match:
        print("No se encontró el JSON de configuración en la página.")
        # Intentar buscar otros patrones comunes
        match = re.search(r'"playabilityStatus":\s*({.*?})', response.text, re.DOTALL)
    
    if not match:
        print("No se pudo extraer el stream. Verifica que las cookies sean válidas.")
        return

    try:
        config = json.loads(match.group(1))
    except json.JSONDecodeError:
        print("Error decodificando JSON.")
        return

    # Extraer streams
    playability = config.get('playabilityStatus', {})
    streaming_data = playability.get('streamingData', {})
    formats = streaming_data.get('formats', [])
    
    if not formats:
        print("No se encontraron formatos de video.")
        return

    # Obtener el primer formato disponible (normalmente el mejor disponible)
    stream_url = formats[0].get('url')
    if not stream_url:
        print("No se encontró URL de stream en los formatos.")
        return

    print(f"Stream encontrado: {stream_url[:100]}...")
    
    # Descargar con ffmpeg
    output_path = "/var/www/html/storage/media/Fall_for_Me_test.mp4"
    print(f"Descargando a: {output_path}")
    
    try:
        subprocess.run(['ffmpeg', '-i', stream_url, '-c', 'copy', output_path], check=True)
        print("¡Descarga completada!")
    except subprocess.CalledProcessError as e:
        print(f"Error con ffmpeg: {e}")

if __name__ == "__main__":
    download_netflix("81678621", "/home/server01/netflix_cookies.txt")
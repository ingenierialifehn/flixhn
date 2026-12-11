import requests
from bs4 import BeautifulSoup
import json
import re
import subprocess

def download_netflix(title_id):
    url = f"https://www.netflix.com/watch/{title_id}"
    
    # 1. Leer las cookies desde tu archivo
    session = requests.Session()
    try:
        with open('/home/server01/fixed_cookies.txt', 'r') as f:
            for line in f:
                if line.startswith('#'): continue
                parts = line.strip().split('\t')
                if len(parts) >= 7:
                    session.cookies.set(parts[4], parts[6], domain=parts[2])
    except Exception as e:
        print(f"Error leyendo cookies: {e}")
        return

    headers = {
        'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
    }

    print(f"Conectando a Netflix...")
    response = session.get(url, headers=headers)
    
    if response.status_code != 200:
        print(f"Error HTTP: {response.status_code}")
        return

    # 2. Buscar el objeto JSON de configuración
    # Netflix suele guardar los datos de reproducción en window.__NETFLIX__ o en scripts específicos
    match = re.search(r'window\.__NETFLIX__ = ({.*?});', response.text, re.DOTALL)
    
    if not match:
        # Intento alternativo: buscar playabilityStatus directamente
        match = re.search(r'"playabilityStatus":\s*({.*?})\s*,\s*"streamingData"', response.text, re.DOTALL)
        
    if match:
        try:
            config = json.loads(match.group(1))
            
            # Extraer streams
            playability = config.get('playabilityStatus', {})
            streaming_data = playability.get('streamingData', {})
            formats = streaming_data.get('formats', [])
            
            if formats:
                # Obtener el primer formato disponible (usualmente el mejor)
                stream_url = formats[0].get('url')
                if stream_url:
                    print(f"Stream encontrado: {stream_url[:100]}...")
                    
                    # Descargar con ffmpeg
                    output_path = "/var/www/html/storage/media/house_of_dynamite.mp4"
                    print(f"Descargando a: {output_path}")
                    
                    try:
                        subprocess.run(['ffmpeg', '-i', stream_url, '-c', 'copy', output_path], check=True)
                        print("¡Descarga completada!")
                    except subprocess.CalledProcessError as e:
                        print(f"Error con ffmpeg: {e}")
                else:
                    print("No se encontró URL de stream en los formatos.")
            else:
                print("No se encontraron formatos de video.")
                
        except json.JSONDecodeError:
            print("Error decodificando JSON.")
    else:
        print("No se pudo extraer el JSON de configuración.")
        # Imprimir primeras líneas para depurar
        print(response.text[:500])

if __name__ == "__main__":
    download_netflix("81744537")
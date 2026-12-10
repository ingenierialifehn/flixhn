import requests
from bs4 import BeautifulSoup
import json
import re

def get_netflix_stream(title_id, cookies_file):
    url = f"https://www.netflix.com/title/{title_id}"
    
    # Leer cookies del archivo Netscape
    session = requests.Session()
    with open(cookies_file, 'r') as f:
        for line in f:
            if line.startswith('#'): continue
            parts = line.strip().split('\t')
            if len(parts) >= 7:
                session.cookies.set(parts[4], parts[6], domain=parts[2])
    
    headers = {
        'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
    }
    
    response = session.get(url, headers=headers)
    if response.status_code != 200:
        print(f"Error HTTP: {response.status_code}")
        return
    
    soup = BeautifulSoup(response.text, 'html.parser')
    
    # Buscar el JSON de configuración
    match = re.search(r'window\.__NETFLIX__ = ({.*?});', response.text, re.DOTALL)
    if not match:
        print("No se encontró el JSON de configuración")
        return
    
    config = json.loads(match.group(1))
    
    # Extraer streams
    playability = config.get('playabilityStatus', {})
    streaming_data = playability.get('streamingData', {})
    formats = streaming_data.get('formats', [])
    
    if not formats:
        print("No se encontraron formatos")
        return
    
    # Obtener el primer stream disponible
    stream_url = formats[0].get('url')
    if not stream_url:
        print("No se encontró URL de stream")
        return
    
    print(stream_url)

if __name__ == "__main__":
    get_netflix_stream("81678621", "/home/server01/fresh_netflix_cookies.txt")
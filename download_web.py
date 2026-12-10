import requests
from bs4 import BeautifulSoup
import json
import os

def download_netflix_web(title_id, cookies_file):
    session = requests.Session()
    
    # Leer cookies del archivo Netscape
    with open(cookies_file, 'r') as f:
        for line in f:
            if line.startswith('#') or not line.strip(): continue
            parts = line.strip().split('\t')
            if len(parts) >= 7:
                session.cookies.set(parts[4], parts[6], domain=parts[2])
    
    # URL base sin parámetros de app
    url = f"https://www.netflix.com/title/{title_id}"
    
    headers = {
        'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        'Accept-Language': 'es-ES,es;q=0.9,en-US;q=0.8,en;q=0.7',
        'Connection': 'keep-alive'
    }
    
    print(f"Conectando a {url}...")
    response = session.get(url, headers=headers, timeout=30)
    
    if response.status_code != 200:
        print(f"Error HTTP: {response.status_code}")
        return
    
    soup = BeautifulSoup(response.text, 'html.parser')
    
    # Buscar el objeto JSON con el stream
    script_tags = soup.find_all('script', {'id': 'nf-player-data'})
    if not script_tags:
        # Intentar buscar en otros scripts
        script_tags = soup.find_all('script')
        
    for tag in script_tags:
        if tag.string and 'playabilityStatus' in tag.string:
            try:
                data = json.loads(tag.string)
                # Imprimir los primeros datos para depurar
                print("Datos encontrados:")
                print(json.dumps(data, indent=2)[:1000])
                
                # Aquí iría la lógica para descargar el m3u8 si se encuentra
                # Por ahora, solo imprimimos para ver qué devuelve
                
            except json.JSONDecodeError:
                pass

if __name__ == "__main__":
    download_netflix_web("81678621", "/home/server01/netflix_cookies.txt")
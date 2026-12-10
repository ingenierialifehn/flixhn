import requests
from bs4 import BeautifulSoup
import json

def download_netflix_video(title_id, cookies_file):
    # Leer cookies del archivo Netscape
    session = requests.Session()
    with open(cookies_file, 'r') as f:
        for line in f:
            if line.startswith('#'): continue
            parts = line.strip().split('\t')
            if len(parts) >= 7:
                session.cookies.set(parts[4], parts[6], domain=parts[2])
    
    url = f"https://www.netflix.com/title/{title_id}"
    headers = {
        'User-Agent': 'Mozilla/5.0 (Linux; Android 13; SM-G998B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/114.0.0.0 Mobile Safari/537.36'
    }
    
    response = session.get(url, headers=headers)
    if response.status_code != 200:
        print(f"Error: No se pudo acceder a {url}")
        return
    
    soup = BeautifulSoup(response.text, 'html.parser')
    
    # Buscar el objeto JSON que contiene el stream
    script_tags = soup.find_all('script', type='application/json')
    for tag in script_tags:
        try:
            data = json.loads(tag.string)
            if 'playabilityStatus' in str(data):
                # Aquí podrías extraer el enlace m3u8 si está presente
                print("Datos encontrados:", json.dumps(data, indent=2)[:500])
                break
        except:
            pass

if __name__ == "__main__":
    download_netflix_video("82180967", "/home/server01/netflix_cookies.txt")
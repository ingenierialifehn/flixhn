import requests
from bs4 import BeautifulSoup
import json
import re
import subprocess
import os

def download_final():
    url = "https://www.netflix.com/watch/81744537"
    
    session = requests.Session()
    with open('/home/server01/fixed_cookies.txt', 'r') as f:
        for line in f:
            if line.startswith('#'): continue
            parts = line.strip().split('\t')
            if len(parts) >= 7:
                session.cookies.set(parts[4], parts[6], domain=parts[2])
    
    headers = {'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'}
    response = session.get(url, headers=headers)
    
    # Buscar el ID de título en el HTML (suele estar en scripts)
    match_id = re.search(r'"id":(\d+)', response.text)
    if not match_id:
        print("No se encontró ID interno.")
        return

    title_id = match_id.group(1)
    print(f"ID Interno encontrado: {title_id}")
    
    # Intentar buscar el stream en el objeto __NETFLIX__ oculto
    # A veces está en un script con id="__NEXT_DATA__" o similar
    soup = BeautifulSoup(response.text, 'html.parser')
    scripts = soup.find_all('script')
    
    for script in scripts:
        if script.string and 'streamingData' in script.string:
            try:
                # Extraer el JSON completo del script
                start = script.string.find('{')
                end = script.string.rfind('}') + 1
                if start != -1 and end > start:
                    data_str = script.string[start:end]
                    data = json.loads(data_str)
                    
                    # Buscar playabilityStatus
                    if 'playabilityStatus' in data:
                        ps = data['playabilityStatus']
                        if 'streamingData' in ps:
                            formats = ps['streamingData'].get('formats', [])
                            if formats:
                                stream_url = formats[0]['url']
                                print(f"Stream encontrado: {stream_url[:100]}...")
                                
                                output_path = "/var/www/html/storage/media/house_of_dynamite.mp4"
                                subprocess.run(['ffmpeg', '-i', stream_url, '-c', 'copy', output_path], check=True)
                                print("Descarga completada.")
                                return
            except Exception as e:
                pass
                
    print("No se pudo extraer el stream directamente. Descargando tráiler como fallback.")
    # Fallback: Usar yt-dlp para bajar el mejor formato disponible (tráiler)
    subprocess.run([
        'python3.11', '-m', 'yt_dlp', 
        '--cookies', '/home/server01/fixed_cookies.txt',
        '-f', 'best',
        '-o', '/var/www/html/storage/media/house_of_dynamite_trailer.mp4',
        url
    ])

if __name__ == "__main__":
    download_final()
#!/usr/bin/env python3
import os
import re
import subprocess
from playwright.sync_api import sync_playwright

def run():
    # Usar el Chromium del sistema (v112) que ya tienes instalado
    browser = sync_playwright().start().chromium.launch(
        headless=True,
        executable_path="/usr/bin/chromium-browser",
        args=["--no-sandbox", "--disable-dev-shm-usage"]
    )
    
    context = browser.new_context()
    
    # Cargar cookies desde tu archivo
    try:
        with open('/tmp/netflix.cookies', 'r') as f:
            lines = f.readlines()
        
        for line in lines:
            line = line.strip()
            if not line or line.startswith('#'): continue
            parts = line.split('\t')
            if len(parts) >= 7:
                context.add_cookie({
                    'name': parts[5],
                    'value': parts[6],
                    'domain': parts[0],
                    'path': '/'
                })
    except Exception as e:
        print(f"[!] Error cargando cookies: {e}")
        browser.close()
        return

    page = context.new_page()
    
    print("[*] Navegando a Netflix...")
    try:
        page.goto("https://www.netflix.com/title/81228456", timeout=60000)
        page.wait_for_timeout(5000)
        
        html = page.content()
        
        # Buscar el manifiesto HLS (m3u8)
        manifests = re.findall(r'(https?://[^"\s]+\.(?:m3u8)[^"\s]*)', html)
        
        # Filtrar los válidos
        valid = [m for m in manifests if 'ads' not in m.lower()]
        
        if not valid:
            print("[!] No se encontró manifiesto. Guardando debug.")
            with open("/tmp/debug.html", "w") as f:
                f.write(html)
            browser.close()
            return

        manifest_url = valid[0]
        print(f"[+] Manifiesto encontrado: {manifest_url[:80]}...")
        
        # Descargar con yt-dlp
        cmd = [
            "yt-dlp",
            "-o", "/home/server01/flixhn/downloads/%(title)s.%(ext)s",
            "--no-check-certificate",
            "--restrict-filenames",
            manifest_url
        ]
        
        print("[*] Descargando con yt-dlp...")
        result = subprocess.run(cmd, capture_output=True, text=True)
        
        if result.returncode == 0:
            print("[+] ¡Éxito!")
        else:
            print(f"[!] Error: {result.stderr[-200:]}")
            
    except Exception as e:
        print(f"[!] Error general: {e}")
    finally:
        browser.close()

if __name__ == "__main__":
    run()
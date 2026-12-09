#!/usr/bin/env python3
# -*- coding: utf-8 -*-

import subprocess
import json
import sys

def get_stream_url(netflix_id, cookies_file):
    """
    Extrae la URL del stream HLS de Netflix usando yt-dlp.
    """
    # URL de reproducción de Netflix
    url = f"https://www.netflix.com/watch/{netflix_id}"
    
    # Comando yt-dlp para solo mostrar la URL del stream (sin descargar)
    cmd = [
        'yt-dlp',
        '--cookies', cookies_file,
        '--print', 'url',
        '-f', 'bestvideo+bestaudio/best',
        url
    ]
    
    try:
        result = subprocess.run(cmd, capture_output=True, text=True, check=True)
        return result.stdout.strip()
    except Exception as e:
        print(f"Error obteniendo stream: {e}", file=sys.stderr)
        return None

if __name__ == "__main__":
    if len(sys.argv) != 3:
        print("Uso: python3 get_netflix_stream.py <NETFLIX_ID> <COOKIES_FILE>")
        sys.exit(1)
    
    netflix_id = sys.argv[1]
    cookies_file = sys.argv[2]
    
    stream_url = get_stream_url(netflix_id, cookies_file)
    
    if stream_url:
        print(json.dumps({"status": "success", "stream_url": stream_url}))
    else:
        print(json.dumps({"status": "error", "message": "No se pudo obtener el stream"}))
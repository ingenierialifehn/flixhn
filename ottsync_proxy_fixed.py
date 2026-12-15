#!/usr/bin/env python3
import http.server
import urllib.request
import ssl
import json
import sys

class OTTSyncProxyHandler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        # Extraer title_id de la URL
        if 'title_id=' in self.path:
            title_id = self.path.split('title_id=')[1].split('&')[0]
        else:
            title_id = None

        if not title_id:
            self.send_response(400)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(json.dumps({'error': 'Falta title_id'}).encode())
            return

        url = f"https://ottsync.com/api/v1/stream/{title_id}"
        
        # Crear contexto SSL que ignore errores de certificado
        ctx = ssl.create_default_context()
        ctx.check_hostname = False
        ctx.verify_mode = ssl.CERT_NONE
        
        # Preparar la petición
        req = urllib.request.Request(url)
        req.add_header('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36')
        req.add_header('Accept', 'application/json')

        try:
            # Abrir la conexión
            response = urllib.request.urlopen(req, context=ctx, timeout=30)
            data = response.read().decode('utf-8')
            
            # Responder al cliente local
            self.send_response(200)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(data.encode('utf-8'))
            
        except Exception as e:
            self.send_response(500)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(json.dumps({'error': str(e)}).encode())

if __name__ == '__main__':
    port = 8081
    server = http.server.HTTPServer(('0.0.0.0', port), OTTSyncProxyHandler)
    print(f"Servidor corriendo en puerto {port}")
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    server.server_close()
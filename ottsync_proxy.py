#!/usr/bin/env python3
# /home/server01/flixhn/ottsync_proxy.py

import http.server
import urllib.request
import json
import ssl


class OTTSyncProxyHandler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        if 'title_id' in self.path:
            title_id = self.path.split('title_id=')[1].split('&')[0]

            url = f"https://ottsync.com/api/v1/stream/{title_id}"

            # Crear contexto SSL sin verificación
            ctx = ssl.create_default_context()
            ctx.check_hostname = False
            ctx.verify_mode = ssl.CERT_NONE

            req = urllib.request.Request(url, headers={'User-Agent': 'Mozilla/5.0'})

            try:
                response = urllib.request.urlopen(req, context=ctx, timeout=30)
                data = response.read().decode('utf-8')

                self.send_response(200)
                self.send_header('Content-Type', 'application/json')
                self.end_headers()
                self.wfile.write(data.encode('utf-8'))
            except Exception as e:
                self.send_response(500)
                self.send_header('Content-Type', 'application/json')
                self.end_headers()
                error_data = json.dumps({
                    'error': str(e),
                    'http_code': 0
                })
                self.wfile.write(error_data.encode('utf-8'))
        else:
            self.send_response(400)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(json.dumps({'error': 'Falta title_id'}).encode('utf-8'))


if __name__ == '__main__':
    server = http.server.HTTPServer(('0.0.0.0', 8080), OTTSyncProxyHandler)
    print("Servidor corriendo en puerto 8080")
    server.serve_forever()

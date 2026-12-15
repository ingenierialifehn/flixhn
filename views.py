# Agrega esto al FINAL de /home/server01/flixhn/views.py

import requests
from django.http import JsonResponse
from django.views.decorators.csrf import csrf_exempt

@csrf_exempt
def get_netflix_token(request, title_id):
    """
    Obtiene cookies frescas de OTTSync y construye la URL del manifiesto DASH
    """
    otsync_url = f"https://ottsync.com/api/v1/stream/{title_id}"
    
    headers = {
        'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        'Accept': 'application/json'
    }
    
    try:
        response = requests.get(otsync_url, headers=headers)
        
        if response.status_code == 200:
            data = response.json()
            manifest_url = data.get('url')
            
            if not manifest_url:
                return JsonResponse({'error': 'No se encontró URL del manifiesto'}, status=404)
            
            # Construir la URL final con el token de reproducción
            if '?' in manifest_url:
                final_url = f"{manifest_url}&token={data.get('token', '')}"
            else:
                final_url = f"{manifest_url}?token={data.get('token', '')}"
                
            return JsonResponse({'url': final_url})
        else:
            return JsonResponse({'error': f'Error de OTTSync: {response.status_code}'}, status=500)
            
    except Exception as e:
        return JsonResponse({'error': str(e)}, status=500)
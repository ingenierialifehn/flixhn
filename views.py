# views.py
import requests
from django.http import JsonResponse

def get_netflix_token(request, title_id):
    # Obtener cookies frescas de OTTSync
    otsync_url = f"https://ottsync.com/api/v1/stream/{title_id}"
    response = requests.get(otsync_url)
    
    if response.status_code == 200:
        data = response.json()
        # Extraer la URL del manifiesto DASH
        manifest_url = data.get('url')
        
        # Si la URL contiene "watch", agregar el token de reproducción
        if "watch" in manifest_url:
            # Agregar el token necesario para reproducir
            manifest_url += "&token=YOUR_TOKEN_HERE"
            
        return JsonResponse({'url': manifest_url})
    else:
        return JsonResponse({'error': 'No se pudo obtener la URL'}, status=500)
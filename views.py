# flixhn/api/views.py
import requests
from django.http import JsonResponse, HttpResponse
from django.views.decorators.csrf import csrf_exempt
from django.utils.decorators import method_decorator
from django.views import View

@csrf_exempt
def get_netflix_manifest(request):
    """
    Proxy completo: obtiene el manifiesto DASH desde el backend y lo devuelve al frontend
    evitando problemas de CORS
    """
    if request.method != 'GET':
        return JsonResponse({'error': 'Método no permitido'}, status=405)
    
    title_id = request.GET.get('title_id')
    if not title_id:
        return JsonResponse({'error': 'Falta title_id'}, status=400)
    
    try:
        # 1. Obtener URL base de OTTSync
        otsync_url = f"https://ottsync.com/api/v1/stream/{title_id}"
        
        headers = {
            'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'Accept': 'application/json'
        }
        
        response = requests.get(otsync_url, headers=headers)
        
        if response.status_code != 200:
            return JsonResponse({'error': 'Error obteniendo datos de OTTSync'}, status=500)
        
        data = response.json()
        manifest_url = data.get('url')
        
        if not manifest_url:
            return JsonResponse({'error': 'No se encontró URL del manifiesto'}, status=404)
        
        # 2. Obtener el contenido del manifiesto DASH
        manifest_response = requests.get(manifest_url, headers=headers)
        
        if manifest_response.status_code == 200:
            # Devolver el contenido directamente con los headers correctos
            response = HttpResponse(
                manifest_response.content,
                content_type=manifest_response.headers.get('Content-Type', 'application/dash+xml'),
                status=200
            )
            # Headers adicionales para permitir reproducción
            response['Access-Control-Allow-Origin'] = '*'
            response['Access-Control-Allow-Methods'] = 'GET, OPTIONS'
            response['Access-Control-Allow-Headers'] = '*'
            return response
        else:
            return JsonResponse({'error': f'Error accediendo al manifiesto: {manifest_response.status_code}'}, status=500)
            
    except Exception as e:
        return JsonResponse({'error': str(e)}, status=500)
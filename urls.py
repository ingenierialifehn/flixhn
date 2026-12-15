# urls.py
from django.urls import path
from . import views

urlpatterns = [
    path('api/get-netflix-token/<str:title_id>/', views.get_netflix_token, name='get_netflix_token'),
]
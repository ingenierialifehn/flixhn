#!/bin/bash
# download.sh

YT_DLP="/home/server01/.local/bin/yt-dlp"
COOKIES="/home/server01/netflix_cookies.txt"
OUTPUT_DIR="/var/www/html/storage/media/"

# Obtener argumentos
NETFLIX_ID=$1
TITLE=$2

if [ -z "$NETFLIX_ID" ] || [ -z "$TITLE" ]; then
    echo "Uso: ./download.sh <ID> <Titulo>"
    exit 1
fi

# Limpiar título para nombre de archivo
SAFE_TITLE=$(echo $TITLE | sed 's/[^a-zA-Z0-9_-]/_/g' | cut -c1-50)

OUTPUT_FILE="${OUTPUT_DIR}${SAFE_TITLE}.mp4"

echo "Descargando: $TITLE (ID: $NETFLIX_ID)"
echo "Salida: $OUTPUT_FILE"

# Ejecutar yt-dlp
$YT_DLP --cookies $COOKIES "https://www.netflix.com/watch/$NETFLIX_ID" -o "$OUTPUT_FILE"

if [ $? -eq 0 ]; then
    echo "✅ Descarga completada: $OUTPUT_FILE"
else
    echo "❌ Error en la descarga"
fi
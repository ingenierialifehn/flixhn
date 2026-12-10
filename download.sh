#!/bin/bash

# Variables
NETFLIX_ID=$1
TITLE=$2
YT_DLP="python3.10 -m yt_dlp"
COOKIES="/home/server01/netflix_cookies.txt"
OUTPUT_DIR="/var/www/html/storage/media"

# Generar nombre de archivo seguro
SAFE_TITLE=$(echo $TITLE | sed 's/[^a-zA-Z0-9_-]/_/g' | cut -c1-50)
OUTPUT_FILE="${OUTPUT_DIR}/${SAFE_TITLE}.mp4"

echo "Descargando: $TITLE (ID: $NETFLIX_ID)"
echo "Salida: $OUTPUT_FILE"

# Comando yt-dlp optimizado para Netflix
$YT_DLP \
  --cookies "$COOKIES" \
  --extractor-args "netflix:language=es" \
  --user-agent "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36" \
  --fragment-retries 10 \
  --retries 5 \
  --socket-timeout 60 \
  --no-check-certificate \
  --continue \
  --output "$OUTPUT_FILE" \
  "https://www.netflix.com/watch/$NETFLIX_ID"

if [ $? -eq 0 ]; then
    echo "✅ Descarga completada: $OUTPUT_FILE"
else
    echo "❌ Error en la descarga"
fi
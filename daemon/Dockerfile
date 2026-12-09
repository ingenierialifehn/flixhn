FROM python:3.11-slim

RUN apt-get update && apt-get install -y --no-install-recommends \
    ffmpeg \
    curl \
    bash \
    ca-certificates \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY daemon/requirements.txt /app/requirements.txt
RUN pip install --no-cache-dir -r /app/requirements.txt yt-dlp

COPY daemon /app/daemon
COPY scripts /app/scripts

RUN chmod +x /app/scripts/convert_to_hls.sh \
    && mkdir -p /app/backend/storage /var/www/html/storage/media /var/www/html/storage/logs \
    && ln -sfn /var/www/html/storage/media /app/backend/storage/media \
    && ln -sfn /var/www/html/storage/logs /app/backend/storage/logs

EXPOSE 8001

CMD ["python3", "/app/daemon/flixgrab_daemon.py", "run"]

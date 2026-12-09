#!/usr/bin/env bash
# ==============================================================================
# FlixHn - Verificación y Configuración de Permisos para Local Storage
# Stack objetivo: Ubuntu Linux 18.04 | PHP 7.4+ | yt-dlp 2022.7.18+ | FFmpeg 3.4+
#
# Asegura que /var/www/html/storage/media/ (y /var/www/html/storage/logs/)
# existan y tengan permisos de escritura para el usuario www-data, y verifica
# las herramientas requeridas para Media Ingestion y Stream Processing.
# ==============================================================================

set -euo pipefail

MEDIA_DIR="${1:-/var/www/html/storage/media}"
LOG_DIR="${2:-/var/www/html/storage/logs}"
WEB_USER="www-data"
WEB_GROUP="www-data"

echo "[FlixHn] Verificando configuración de Local Storage: ${MEDIA_DIR}"

# 1. Verificar privilegios de superusuario para aplicar chown/chmod
if [[ "${EUID}" -ne 0 ]]; then
    echo "[ERROR] Ejecuta este script con privilegios de superusuario (sudo)." >&2
    exit 1
fi

# 2. Verificar que el usuario y grupo www-data existan
if ! id "${WEB_USER}" >/dev/null 2>&1; then
    echo "[ERROR] El usuario '${WEB_USER}' no existe en este servidor." >&2
    exit 1
fi

# 3. Crear directorios de Local Storage y logs si no existen
for dir in "${MEDIA_DIR}" "${LOG_DIR}"; do
    if [[ ! -d "${dir}" ]]; then
        echo "[INFO] Creando directorio ${dir}..."
        mkdir -p "${dir}"
    fi
done

# 4. Asegurar permisos de recorrido (+x) en directorios padre si es necesario
PARENT_DIR="$(dirname "${MEDIA_DIR}")"
if [[ -d "${PARENT_DIR}" ]]; then
    chmod a+rx "${PARENT_DIR}" || true
fi

# 5. Asignar propietario www-data:www-data y permisos 775/664
echo "[INFO] Aplicando propietario ${WEB_USER}:${WEB_GROUP} y permisos 775..."
chown -R "${WEB_USER}:${WEB_GROUP}" "${MEDIA_DIR}" "${LOG_DIR}"
chmod 775 "${MEDIA_DIR}" "${LOG_DIR}"
find "${MEDIA_DIR}" -type d -exec chmod 775 {} +
find "${MEDIA_DIR}" -type f -exec chmod 664 {} +
find "${LOG_DIR}" -type d -exec chmod 775 {} +
find "${LOG_DIR}" -type f -exec chmod 664 {} +

# 6. Verificar permisos reales de escritura ejecutando como www-data
TEST_FILE="${MEDIA_DIR}/.flixhn_write_check_$$"
if su -s /bin/sh "${WEB_USER}" -c "test -w '${MEDIA_DIR}' && touch '${TEST_FILE}' && rm -f '${TEST_FILE}'"; then
    echo "[OK] El usuario '${WEB_USER}' tiene permisos de escritura confirmados en ${MEDIA_DIR}."
else
    echo "[ERROR] El usuario '${WEB_USER}' NO puede escribir en ${MEDIA_DIR}." >&2
    echo "        Revisa permisos de directorios padre (ej. chmod o+rx /var/www /var/www/html /var/www/html/storage)." >&2
    exit 1
fi

# 7. Verificar dependencias de Media Ingestion (php, python3, ffmpeg, yt-dlp)
echo "[INFO] Verificando herramientas de Stream Processing..."

if command -v php >/dev/null 2>&1; then
    echo "[OK] php: $(command -v php) ($(php -v | head -n 1))"
else
    echo "[WARN] 'php' no está instalado (requerido: PHP 7.4+)." >&2
fi

if command -v python3 >/dev/null 2>&1; then
    echo "[OK] python3: $(command -v python3) ($(python3 --version 2>&1))"
else
    echo "[WARN] 'python3' no está instalado." >&2
fi

if command -v ffmpeg >/dev/null 2>&1; then
    echo "[OK] ffmpeg: $(command -v ffmpeg) ($(ffmpeg -version | head -n 1))"
else
    echo "[WARN] 'ffmpeg' no está instalado (requerido: v3.4+). Instala con: sudo apt update && sudo apt install -y ffmpeg" >&2
fi

if command -v yt-dlp >/dev/null 2>&1; then
    echo "[OK] yt-dlp: $(command -v yt-dlp) (v$(yt-dlp --version 2>&1))"
else
    echo "[WARN] 'yt-dlp' no está instalado (recomendado: v2022.7.18+)." >&2
fi

echo "[OK] Resumen actual de permisos:"
ls -ld "${MEDIA_DIR}" "${LOG_DIR}"

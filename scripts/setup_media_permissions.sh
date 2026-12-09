#!/usr/bin/env bash
# ==============================================================================
# FlixHn - Verificación y Configuración de Permisos para Local Storage
# Asegura que /var/www/html/storage/media/ exista y sea escribible por www-data
# y valida la disponibilidad de Python 3 y FFmpeg para Stream Processing.
# ==============================================================================

set -euo pipefail

MEDIA_DIR="${1:-/var/www/html/storage/media}"
WEB_USER="www-data"
WEB_GROUP="www-data"

echo "[FlixHn] Verificando configuración de Local Storage: ${MEDIA_DIR}"

# 1. Verificar privilegios de root para ajustar propietario/permisos si es necesario
if [[ "${EUID}" -ne 0 ]]; then
    echo "[ERROR] Ejecuta este script con privilegios de superusuario (sudo)." >&2
    exit 1
fi

# 2. Verificar que el usuario www-data exista en el sistema
if ! id "${WEB_USER}" >/dev/null 2>&1; then
    echo "[ERROR] El usuario '${WEB_USER}' no existe en este servidor." >&2
    exit 1
fi

# 3. Crear el directorio si no existe
if [[ ! -d "${MEDIA_DIR}" ]]; then
    echo "[INFO] Creando directorio ${MEDIA_DIR}..."
    mkdir -p "${MEDIA_DIR}"
fi

# 4. Asignar propietario y permisos adecuados para www-data
echo "[INFO] Aplicando propietario ${WEB_USER}:${WEB_GROUP} y permisos 775..."
chown -R "${WEB_USER}:${WEB_GROUP}" "${MEDIA_DIR}"
chmod 775 "${MEDIA_DIR}"
find "${MEDIA_DIR}" -type d -exec chmod 775 {} +
find "${MEDIA_DIR}" -type f -exec chmod 664 {} +

# 5. Validar que www-data tenga permisos reales de lectura y escritura
TEST_FILE="${MEDIA_DIR}/.flixhn_write_check_$$"
if su -s /bin/sh "${WEB_USER}" -c "test -w '${MEDIA_DIR}' && touch '${TEST_FILE}' && rm -f '${TEST_FILE}'"; then
    echo "[OK] El usuario '${WEB_USER}' tiene permisos de escritura confirmados en ${MEDIA_DIR}."
else
    echo "[ERROR] El usuario '${WEB_USER}' NO puede escribir en ${MEDIA_DIR}." >&2
    echo "        Verifica permisos de directorios padres (ej. chmod o+rx /var/www /var/www/html /var/www/html/storage)." >&2
    exit 1
fi

# 6. Verificar dependencias de Media Ingestion (Python 3 y FFmpeg)
for bin in python3 ffmpeg; do
    if command -v "${bin}" >/dev/null 2>&1; then
        echo "[OK] Dependencia encontrada: ${bin} ($(command -v "${bin}"))"
    else
        echo "[WARN] '${bin}' no está instalado. Instálalo con: sudo apt update && sudo apt install -y ${bin}" >&2
    fi
done

echo "[OK] Resumen actual del directorio:"
ls -ld "${MEDIA_DIR}"

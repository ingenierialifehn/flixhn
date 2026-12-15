param (
    [string]$CommitMessage = "deploy: auto update flixhn to PowerEdge R720 (65.187.110.22)"
)

$ServerUser = "server01"
$ServerHost = "65.187.110.22"
$ServerPort = "22"
$ServerPass = "soporteuma2120"

$Branch = (git branch --show-current).Trim()
Write-Host ">>> Haciendo push a la rama $Branch..." -ForegroundColor Cyan

git add .
$PendingChanges = git status --porcelain
if ($PendingChanges) {
    git commit -m "$CommitMessage"
    if ($LASTEXITCODE -ne 0) {
        Write-Host ">>> Error al hacer commit local. Abortando deploy." -ForegroundColor Red
        exit 1
    }
} else {
    Write-Host ">>> Sin cambios locales pendientes de commit; sincronizando rama $Branch..." -ForegroundColor Yellow
}

git push origin $Branch
if ($LASTEXITCODE -ne 0) {
    Write-Host ">>> Error al hacer push a origin/$Branch. Abortando deploy." -ForegroundColor Red
    exit 1
}

Write-Host ">>> Conectando al Servidor Flix ($ServerUser@$ServerHost`:$ServerPort)..." -ForegroundColor Cyan

$RemoteCommands = @(
    "cd ~/flixhn",
    # Asegurar permisos sobre Docker y restaurar propietario de bootstrap/cache antes de git para evitar 'Permiso denegado'
    "echo '$ServerPass' | sudo -S chmod 666 /var/run/docker.sock 2>/dev/null || true",
    "echo '$ServerPass' | sudo -S chown -R ${ServerUser}:${ServerUser} ~/.docker 2>/dev/null || true",
    "echo '$ServerPass' | sudo -S chown -R ${ServerUser}:${ServerUser} ~/flixhn/backend/bootstrap/cache 2>/dev/null || true",
    "git config core.fileMode false",
    "git fetch origin $Branch",
    "git reset --hard origin/$Branch",
    "git clean -fd -e frontend/public/mpegts.js -e backend/storage/media",
    "chmod +x ~/flixhn/scripts/convert_to_hls.sh 2>/dev/null || true",
    "docker compose up -d --build frontend backend flixgrab_daemon 2>/dev/null || docker-compose up -d --build frontend backend flixgrab_daemon 2>/dev/null || true",
    "docker compose up -d 2>/dev/null || docker-compose up -d 2>/dev/null || true",

    # 1. Blindar contenedor Frontend (eliminar /node_modules raíz duplicado, enlazar /tmp/node_modules y asegurar mpegts.js)
    "docker exec -u root flixhn_frontend rm -rf /node_modules /tmp/.vite 2>/dev/null || true",
    "docker exec -u root flixhn_frontend sh -c 'ln -sfn /app/node_modules /tmp/node_modules && cp /app/node_modules/mpegts.js/dist/mpegts.js /app/public/mpegts.js 2>/dev/null || true && chown -R node:node /app/node_modules'",

    # 2. Tareas de Backend (Laravel)
    "mkdir -p /home/server01/MediaImporter && chmod 777 /home/server01/MediaImporter 2>/dev/null || true",
    "chmod 666 /home/server01/MediaImporter/datos.json 2>/dev/null || true",
    "docker exec -u root flixhn_backend mkdir -p /var/www/html/storage/media /var/www/html/storage/logs",
    "docker exec -u root flixhn_backend chown -R www-data:www-data storage bootstrap/cache /var/www/html/storage/media",
    "docker exec -u root flixhn_backend chmod -R 775 storage /var/www/html/storage/media",
    "docker exec -u root flixhn_backend chmod -R 777 bootstrap/cache",
    "docker exec flixhn_backend sh -c '[ -L public/storage ] || php artisan storage:link'",
    "docker exec flixhn_backend php artisan migrate --force",
    "docker exec flixhn_backend php artisan view:clear",
    "docker exec flixhn_backend php artisan cache:clear",
    "docker exec flixhn_backend php artisan config:clear",

    # 3. Reiniciar servicios y asegurar conectividad de red con Nginx
    "docker restart flixhn_frontend flixhn_backend flixhn_flixgrab_daemon 2>/dev/null || docker restart flixhn_frontend flixhn_backend",
    "sleep 3",
    "NET_NAME=`$(docker inspect flixhn_backend -f '{{range `$k, `$v := .NetworkSettings.Networks}}{{`$k}} {{end}}' | awk '{print `$1}')",
    "docker network connect --alias frontend `"`$NET_NAME`" flixhn_frontend 2>/dev/null || true",
    "docker network connect --alias backend `"`$NET_NAME`" flixhn_backend 2>/dev/null || true",
    "docker restart flixhn_nginx",
    # Ejecutar sincronización de carátulas en segundo plano (-d) tras reiniciar backend para no bloquear el deploy
    "docker exec -d flixhn_backend php artisan media:sync-posters",
    "docker ps"
) -join " && "

ssh -p $ServerPort "$ServerUser@$ServerHost" $RemoteCommands
if ($LASTEXITCODE -ne 0) {
    Write-Host ">>> Error durante el despliegue en $ServerHost (código $LASTEXITCODE)." -ForegroundColor Red
    exit $LASTEXITCODE
}

Write-Host ">>> Despliegue de FlixHN finalizado con exito en $ServerHost." -ForegroundColor Green

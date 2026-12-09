<?php
/**
 * FlixHn - Endpoint REST para Media Ingestion Offline (/api/download)
 *
 * Recibe una petición POST con JSON:
 *   { "title": "Nombre de la Película", "stream_url": "https://.../playlist.m3u8" }
 *
 * Inicia el worker de Stream Processing (`video_downloader.py`) en segundo plano
 * sin bloquear la respuesta HTTP y almacena el resultado MP4 en:
 *   /var/www/html/storage/media/
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

/**
 * Envía una respuesta JSON y finaliza la ejecución del endpoint.
 */
function send_json_response(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Localiza la ruta física del script Python `video_downloader.py`.
 */
function resolve_worker_script(): ?string
{
    $candidates = array_filter([
        getenv('FLIXHN_DOWNLOADER_SCRIPT') ?: null,
        '/var/www/html/video_downloader.py',
        dirname(__DIR__, 2) . '/video_downloader.py',
        dirname(__DIR__, 3) . '/video_downloader.py',
    ]);

    foreach ($candidates as $path) {
        if (is_file($path)) {
            return $path;
        }
    }

    return null;
}

// 1. Validar método HTTP
if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    send_json_response([
        'status' => 'error',
        'message' => 'Method not allowed. Use POST.',
    ], 405);
}

// 2. Leer y validar el cuerpo JSON
$rawBody = file_get_contents('php://input');
$payload = is_string($rawBody) && trim($rawBody) !== ''
    ? json_decode($rawBody, true)
    : $_POST;

if (!is_array($payload)) {
    send_json_response([
        'status' => 'error',
        'message' => 'Invalid JSON payload.',
    ], 400);
}

$title = trim((string) ($payload['title'] ?? ''));
$streamUrl = trim((string) ($payload['stream_url'] ?? ''));

if ($title === '' || $streamUrl === '') {
    send_json_response([
        'status' => 'error',
        'message' => 'Both "title" and "stream_url" are required.',
    ], 422);
}

// 3. Validar formato seguro de stream_url (solo HTTP/HTTPS)
$parsedUrl = parse_url($streamUrl);
$scheme = strtolower((string) ($parsedUrl['scheme'] ?? ''));
if (
    !filter_var($streamUrl, FILTER_VALIDATE_URL)
    || !in_array($scheme, ['http', 'https'], true)
    || str_starts_with($streamUrl, '-')
) {
    send_json_response([
        'status' => 'error',
        'message' => 'Invalid "stream_url". Must be a valid http:// or https:// URL.',
    ], 422);
}

// 4. Verificar Local Storage y worker Python
$storageDir = rtrim(getenv('FLIXHN_MEDIA_DIR') ?: '/var/www/html/storage/media', '/');
if (!is_dir($storageDir) && !@mkdir($storageDir, 0775, true)) {
    send_json_response([
        'status' => 'error',
        'message' => 'Local storage directory could not be initialized.',
    ], 500);
}

if (!is_writable($storageDir)) {
    send_json_response([
        'status' => 'error',
        'message' => 'Local storage directory is not writable by www-data.',
    ], 500);
}

$workerScript = resolve_worker_script();
if ($workerScript === null) {
    send_json_response([
        'status' => 'error',
        'message' => 'Media ingestion worker script (video_downloader.py) not found.',
    ], 500);
}

$pythonBin = getenv('FLIXHN_PYTHON_BIN') ?: '/usr/bin/python3';
if (!is_file($pythonBin) || !is_executable($pythonBin)) {
    $pythonBin = 'python3';
}

// 5. Ejecutar worker en segundo plano sin bloquear la respuesta HTTP
$logDir = '/var/www/html/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$logFile = is_writable($logDir)
    ? ($logDir . '/media_ingestion.log')
    : (sys_get_temp_dir() . '/flixhn_media_ingestion.log');

$command = sprintf(
    'nohup %s %s --stream-url %s --title %s --storage-dir %s >> %s 2>&1 < /dev/null &',
    escapeshellarg($pythonBin),
    escapeshellarg($workerScript),
    escapeshellarg($streamUrl),
    escapeshellarg($title),
    escapeshellarg($storageDir),
    escapeshellarg($logFile)
);

$descriptors = [
    0 => ['file', '/dev/null', 'r'],
    1 => ['file', '/dev/null', 'w'],
    2 => ['file', '/dev/null', 'w'],
];

$process = @proc_open($command, $descriptors, $pipes);
if (!is_resource($process)) {
    send_json_response([
        'status' => 'error',
        'message' => 'Failed to start background stream processing worker.',
    ], 500);
}

// Liberar manejador del proceso padre; el subproceso desacoplado continúa en segundo plano
proc_close($process);

// 6. Responder inmediatamente al cliente
send_json_response([
    'status' => 'success',
    'message' => 'Download started',
], 200);

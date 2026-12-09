<?php
/**
 * FlixHn - Endpoint REST para Media Ingestion Local (/api/download.php)
 *
 * Recibe una petición POST con JSON:
 *   { "title": "Nombre de la Película", "stream_url": "https://.../playlist.m3u8" }
 *
 * Funciones principales:
 * - Limpieza segura del nombre de archivo mediante clean_filename($title)
 *   para Local Storage en formato MP4 sin sobrescritura.
 * - Ejecución asíncrona en segundo plano del worker `video_downloader.py`
 *   usando `nohup` y `proc_open` para no bloquear la respuesta HTTP.
 * - Compatible con Ubuntu Linux 18.04 y PHP 7.4+.
 */

declare(strict_types=1);

const FLIXHN_MEDIA_STORAGE_DIR = '/var/www/html/storage/media';
const FLIXHN_MAX_FILENAME_LENGTH = 50;
const FLIXHN_MP4_EXTENSION = '.mp4';

/**
 * Envía una respuesta JSON y finaliza la ejecución HTTP.
 *
 * @param array<string, mixed> $payload
 * @param int                  $statusCode
 * @return void
 */
function send_json_response(array $payload, int $statusCode = 200): void
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Normaliza caracteres acentuados comunes a ASCII antes de sanitizar.
 *
 * @param string $text
 * @return string
 */
function normalize_ascii_title(string $text): string
{
    $transliterationMap = [
        'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ã' => 'A', 'Å' => 'A',
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
        'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Ö' => 'O', 'Õ' => 'O',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
        'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'Ñ' => 'N', 'ñ' => 'n', 'Ç' => 'C', 'ç' => 'c', 'Ý' => 'Y', 'ý' => 'y', 'ÿ' => 'y',
    ];

    return strtr($text, $transliterationMap);
}

/**
 * Safe Filename Generator para Local Storage de FlixHn.
 *
 * Reglas aplicadas:
 * 1. Reemplaza espacios por guiones bajos (_).
 * 2. Elimina caracteres especiales no alfanuméricos excepto '-' y '_'.
 * 3. Limita la longitud total del nombre de archivo a 50 caracteres (incluyendo '.mp4').
 * 4. Asegura la extensión '.mp4'.
 * 5. Verifica si el archivo ya existe en el directorio de almacenamiento; si es así,
 *    agrega un sufijo numérico (_1, _2, ...) para evitar sobrescritura.
 *
 * @param string      $title      Título original del video.
 * @param string|null $storageDir Directorio de almacenamiento local (opcional).
 * @return string Nombre de archivo seguro y único terminado en .mp4.
 */
function clean_filename(string $title, ?string $storageDir = null): string
{
    $targetDir = rtrim(
        $storageDir !== null && $storageDir !== ''
            ? $storageDir
            : (getenv('FLIXHN_MEDIA_DIR') ?: FLIXHN_MEDIA_STORAGE_DIR),
        "/\\"
    );

    $normalized = trim(normalize_ascii_title($title));

    // Quitar extensión .mp4 previa si el título ya la incluía
    $extLen = strlen(FLIXHN_MP4_EXTENSION);
    if (strlen($normalized) >= $extLen && strtolower(substr($normalized, -$extLen)) === FLIXHN_MP4_EXTENSION) {
        $normalized = substr($normalized, 0, -$extLen);
    }

    // 1. Reemplazar espacios por guiones bajos '_'
    $sanitized = preg_replace('/\s+/', '_', $normalized);
    if ($sanitized === null) {
        $sanitized = '';
    }

    // 2. Eliminar caracteres especiales no alfanuméricos excepto '-' y '_'
    $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', $sanitized);
    if ($sanitized === null) {
        $sanitized = '';
    }

    // Normalizar múltiples guiones bajos y limpiar bordes
    $sanitized = preg_replace('/_+/', '_', $sanitized);
    $sanitized = trim((string) $sanitized, '_-');

    if ($sanitized === '') {
        $sanitized = 'media_asset';
    }

    // 3. Limitar longitud total a 50 caracteres (reservando 4 caracteres para '.mp4')
    $maxBaseLength = max(1, FLIXHN_MAX_FILENAME_LENGTH - $extLen);
    $baseName = rtrim(substr($sanitized, 0, $maxBaseLength), '_-');
    if ($baseName === '') {
        $baseName = 'media_asset';
    }

    // 4. Asegurar extensión .mp4
    $candidate = $baseName . FLIXHN_MP4_EXTENSION;

    // 5. Evitar sobrescritura agregando sufijo numérico (_1, _2, ...)
    $counter = 1;
    while (file_exists($targetDir . DIRECTORY_SEPARATOR . $candidate)) {
        $suffix = '_' . $counter;
        $allowedBaseLen = max(1, $maxBaseLength - strlen($suffix));
        $trimmedBase = rtrim(substr($baseName, 0, $allowedBaseLen), '_-');
        if ($trimmedBase === '') {
            $trimmedBase = 'media';
        }
        $candidate = $trimmedBase . $suffix . FLIXHN_MP4_EXTENSION;
        $counter++;
    }

    return $candidate;
}

/**
 * Localiza la ruta física del script Python `video_downloader.py`.
 *
 * @return string|null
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

// Permitir importar clean_filename() desde pruebas o CLI sin ejecutar el flujo HTTP
if (PHP_SAPI !== 'cli' || isset($_SERVER['REQUEST_METHOD'])) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }

    // 1. Validar método HTTP POST
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        send_json_response([
            'status' => 'error',
            'message' => 'Method not allowed. Use POST.',
        ], 405);
    }

    // 2. Leer y validar el payload JSON (con respaldo de $_POST)
    $rawBody = file_get_contents('php://input');
    $payload = (is_string($rawBody) && trim($rawBody) !== '')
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

    // 3. Validar formato seguro de stream_url (HTTP/HTTPS, compatible con PHP 7.4+)
    $parsedUrl = parse_url($streamUrl);
    $scheme = strtolower((string) ($parsedUrl['scheme'] ?? ''));
    if (
        filter_var($streamUrl, FILTER_VALIDATE_URL) === false
        || !in_array($scheme, ['http', 'https'], true)
        || strpos($streamUrl, '-') === 0
    ) {
        send_json_response([
            'status' => 'error',
            'message' => 'Invalid "stream_url". Must be a valid http:// or https:// URL.',
        ], 422);
    }

    // 4. Verificar Local Storage y permisos de escritura para www-data
    $storageDir = rtrim(getenv('FLIXHN_MEDIA_DIR') ?: FLIXHN_MEDIA_STORAGE_DIR, '/');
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

    // 5. Generar nombre seguro único en PHP
    $safeFilename = clean_filename($title, $storageDir);

    // 6. Resolver worker Python y binario python3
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

    // 7. Configurar archivo de log para Stream Processing en segundo plano
    $logDir = '/var/www/html/storage/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    $logFile = is_writable($logDir)
        ? ($logDir . '/media_ingestion.log')
        : (sys_get_temp_dir() . '/flixhn_media_ingestion.log');

    // 8. Ejecutar worker en segundo plano con nohup + proc_open sin bloquear HTTP
    $command = sprintf(
        'nohup %s %s --stream-url %s --title %s --storage-dir %s --filename %s >> %s 2>&1 < /dev/null &',
        escapeshellarg($pythonBin),
        escapeshellarg($workerScript),
        escapeshellarg($streamUrl),
        escapeshellarg($title),
        escapeshellarg($storageDir),
        escapeshellarg($safeFilename),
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

    // Cerrar el handle del proceso lanzador; el proceso con nohup continúa en segundo plano
    proc_close($process);

    // 9. Retornar respuesta JSON inmediata
    send_json_response([
        'status' => 'success',
        'message' => 'Download started',
    ], 200);
}

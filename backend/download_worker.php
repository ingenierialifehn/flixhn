<?php
/**
 * download_worker.php
 *
 * Worker HTTP/CLI para descargar streams HLS (.m3u8) de OTTSync en segundo plano
 * usando yt-dlp + ffmpeg y guardarlos como un único archivo .mp4 en:
 * /var/www/html/storage/media/
 *
 * Endpoints soportados (directo o vía /api/download.php):
 * - POST (form-data o JSON): { title, stream_url } -> inicia la descarga en segundo plano.
 * - GET ?title=... (o ?filename=...): verifica si el archivo .mp4 ya está disponible o sigue descargando.
 * - GET ?action=list: lista las descargas activas y los .mp4 disponibles en /var/www/html/storage/media/.
 */

declare(strict_types=1);

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

// Manejar preflight CORS si el frontend consulta desde otro puerto/origen
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * Resuelve la carpeta física de destino para los archivos .mp4.
 * Prioriza /var/www/html/storage/media en Ubuntu/Docker y usa fallback local en desarrollo.
 */
function flixhn_resolve_media_dir(): string
{
    $envDir = getenv('FLIXHN_MEDIA_DIR');
    if (is_string($envDir) && trim($envDir) !== '') {
        return rtrim(trim($envDir), "/\\");
    }

    $ubuntuMediaDir = '/var/www/html/storage/media';
    if (is_dir($ubuntuMediaDir) || is_dir('/var/www/html/storage')) {
        return $ubuntuMediaDir;
    }

    return __DIR__ . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'media';
}

/**
 * Limpia el título para generar un nombre de archivo seguro (.mp4).
 */
function flixhn_sanitize_title(string $title): string
{
    $clean = preg_replace('/[^A-Za-z0-9_\-]/', '_', trim($title)) ?? '';
    $clean = preg_replace('/_+/', '_', $clean) ?? '';
    $clean = trim($clean, '_');

    return $clean !== '' ? $clean : ('video_' . time());
}

/**
 * Retorna las rutas de archivos de control temporal para un título sanitizado.
 */
function flixhn_meta_paths(string $safeTitle): array
{
    $tmpDir = rtrim(sys_get_temp_dir(), "/\\");
    $prefix = $tmpDir . DIRECTORY_SEPARATOR . 'flixhn_dl_' . $safeTitle;

    return [
        'pid'  => $prefix . '.pid',
        'log'  => $prefix . '.log',
        'exit' => $prefix . '.exit',
        'meta' => $prefix . '.json',
    ];
}

/**
 * Verifica si un proceso con el PID indicado sigue ejecutándose.
 */
function flixhn_is_pid_running(?int $pid): bool
{
    if ($pid === null || $pid <= 0) {
        return false;
    }

    if (DIRECTORY_SEPARATOR === '\\') {
        return false;
    }

    if (function_exists('posix_kill')) {
        return @posix_kill($pid, 0);
    }

    if (is_dir('/proc/' . $pid)) {
        return true;
    }

    $out = [];
    $code = 1;
    @exec('kill -0 ' . (int) $pid . ' 2>/dev/null', $out, $code);
    return $code === 0;
}

/**
 * Extrae el porcentaje de progreso, velocidad y ETA desde el log de yt-dlp.
 */
function flixhn_parse_ytdlp_progress(string $logFile): array
{
    $result = [
        'progress' => null,
        'speed' => null,
        'eta' => null,
        'last_error' => null,
    ];

    if (!is_file($logFile) || !is_readable($logFile)) {
        return $result;
    }

    $content = @file_get_contents($logFile);
    if (!is_string($content) || $content === '') {
        return $result;
    }

    // Buscar la última línea de progreso de yt-dlp:
    // [download]  42.5% of ~1.20GiB at  8.50MiB/s ETA 01:12
    if (preg_match_all('/\[download\]\s+(\d+(?:\.\d+)?)%(?:\s+of\s+~?[^\s]+)?(?:\s+at\s+([^\s]+))?(?:\s+ETA\s+([^\s]+))?/i', $content, $matches, PREG_SET_ORDER)) {
        $last = end($matches);
        $result['progress'] = min(99.9, max(0.0, (float) $last[1]));
        $result['speed'] = $last[2] ?? null;
        $result['eta'] = $last[3] ?? null;
    }

    // Detectar último error explícito de yt-dlp/ffmpeg si existe
    if (preg_match_all('/^ERROR:\s*(.+)$/mi', $content, $errMatches) && !empty($errMatches[1])) {
        $result['last_error'] = trim((string) end($errMatches[1]));
    }

    return $result;
}

/**
 * Encuentra el binario yt-dlp instalado en el servidor.
 */
function flixhn_find_ytdlp_binary(): ?string
{
    $candidates = [
        '/usr/bin/yt-dlp',
        '/usr/local/bin/yt-dlp',
        '/home/server01/yt-dlp-bin',
    ];

    foreach ($candidates as $bin) {
        if (is_file($bin) && is_executable($bin)) {
            return $bin;
        }
    }

    if (DIRECTORY_SEPARATOR !== '\\') {
        $which = trim((string) @shell_exec('command -v yt-dlp 2>/dev/null'));
        if ($which !== '' && is_file($which)) {
            return $which;
        }
    }

    return null;
}

/**
 * Obtiene el estado actual de descarga/disponibilidad para un título sanitizado.
 */
function flixhn_get_download_status(string $mediaDir, string $safeTitle, ?string $displayTitle = null): array
{
    $filename = $safeTitle . '.mp4';
    $outputPath = $mediaDir . DIRECTORY_SEPARATOR . $filename;
    $mediaUrl = '/media/' . rawurlencode($filename);
    $metaPaths = flixhn_meta_paths($safeTitle);

    $meta = [];
    if (is_file($metaPaths['meta'])) {
        $decoded = json_decode((string) @file_get_contents($metaPaths['meta']), true);
        if (is_array($decoded)) {
            $meta = $decoded;
        }
    }

    $pid = null;
    if (is_file($metaPaths['pid'])) {
        $rawPid = trim((string) @file_get_contents($metaPaths['pid']));
        if (ctype_digit($rawPid)) {
            $pid = (int) $rawPid;
        }
    }

    $isRunning = flixhn_is_pid_running($pid);

    clearstatcache(true, $outputPath);
    $basePrefix = $mediaDir . DIRECTORY_SEPARATOR . $safeTitle;
    $partExists = is_file($outputPath . '.part')
        || is_file($outputPath . '.ytdl')
        || !empty(glob($basePrefix . '.*.part') ?: [])
        || !empty(glob($outputPath . '*.part') ?: []);
    $fileExists = is_file($outputPath) && @filesize($outputPath) > 0;

    $logInfo = flixhn_parse_ytdlp_progress($metaPaths['log']);

    $exitCode = null;
    if (is_file($metaPaths['exit'])) {
        $rawExit = trim((string) @file_get_contents($metaPaths['exit']));
        if ($rawExit !== '' && is_numeric($rawExit)) {
            $exitCode = (int) $rawExit;
        }
    }

    $titleLabel = $displayTitle ?: ($meta['title'] ?? $safeTitle);

    // 1. Si el proceso está corriendo o existe archivo .part activo -> Descargando
    if ($isRunning || $partExists) {
        $partSize = 0;
        if (is_file($outputPath . '.part')) {
            $partSize = (int) @filesize($outputPath . '.part');
        } elseif ($fileExists) {
            $partSize = (int) @filesize($outputPath);
        }

        return [
            'status' => 'downloading',
            'state' => 'downloading',
            'available' => false,
            'downloading' => true,
            'exists' => false,
            'title' => $titleLabel,
            'safe_title' => $safeTitle,
            'filename' => $filename,
            'path' => $outputPath,
            'media_url' => $mediaUrl,
            'progress' => $logInfo['progress'] ?? 0.0,
            'download_speed' => $logInfo['speed'],
            'eta' => $logInfo['eta'],
            'size_bytes' => $partSize,
            'message' => 'Descargando en segundo plano...',
        ];
    }

    // 2. Si el archivo .mp4 final existe en el servidor y no hay proceso activo -> Disponible
    if ($fileExists) {
        $sizeBytes = (int) @filesize($outputPath);
        return [
            'status' => 'available',
            'state' => 'available',
            'available' => true,
            'downloading' => false,
            'exists' => true,
            'title' => $titleLabel,
            'safe_title' => $safeTitle,
            'filename' => $filename,
            'path' => $outputPath,
            'media_url' => $mediaUrl,
            'progress' => 100.0,
            'download_speed' => null,
            'eta' => '00:00',
            'size_bytes' => $sizeBytes,
            'updated_at' => date('c', (int) @filemtime($outputPath)),
            'message' => 'Disponible',
        ];
    }

    // 3. Si el proceso terminó con error
    if ($exitCode !== null && $exitCode !== 0) {
        return [
            'status' => 'error',
            'state' => 'error',
            'available' => false,
            'downloading' => false,
            'exists' => false,
            'title' => $titleLabel,
            'safe_title' => $safeTitle,
            'filename' => $filename,
            'path' => $outputPath,
            'media_url' => $mediaUrl,
            'progress' => 0.0,
            'exit_code' => $exitCode,
            'message' => $logInfo['last_error'] ?: "yt-dlp finalizó con código de error {$exitCode}.",
        ];
    }

    // 4. No encontrado / aún no descargado
    return [
        'status' => 'not_found',
        'state' => 'idle',
        'available' => false,
        'downloading' => false,
        'exists' => false,
        'title' => $titleLabel,
        'safe_title' => $safeTitle,
        'filename' => $filename,
        'path' => $outputPath,
        'media_url' => $mediaUrl,
        'progress' => 0.0,
        'message' => 'Archivo aún no disponible en el servidor.',
    ];
}

/**
 * Lee datos tanto de $_POST como de un payload JSON (application/json).
 */
function flixhn_read_request_payload(): array
{
    $data = $_POST;

    $rawBody = @file_get_contents('php://input');
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $json = json_decode($rawBody, true);
        if (is_array($json)) {
            $data = array_merge($json, $data);
        }
    }

    return $data;
}

/**
 * Ejecuta el endpoint HTTP cuando este archivo es solicitado (directamente o vía /api/download.php).
 */
function flixhn_handle_download_request(): void
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $mediaDir = flixhn_resolve_media_dir();

    // Asegurar que la carpeta de destino exista
    if (!is_dir($mediaDir)) {
        @mkdir($mediaDir, 0755, true);
    }

    // GET: verificar estado de un título o listar descargas disponibles/activas
    if ($method === 'GET') {
        $action = strtolower(trim((string) ($_GET['action'] ?? '')));

        if ($action === 'list') {
            $items = [];
            $seen = [];

            // 1. Descargas registradas en metadatos temporales (activas, completadas o con error)
            $tmpDir = rtrim(sys_get_temp_dir(), "/\\");
            foreach (glob($tmpDir . DIRECTORY_SEPARATOR . 'flixhn_dl_*.json') ?: [] as $metaFile) {
                $decoded = json_decode((string) @file_get_contents($metaFile), true);
                if (!is_array($decoded) || empty($decoded['safe_title'])) {
                    continue;
                }
                $safe = (string) $decoded['safe_title'];
                $seen[$safe] = true;
                $statusInfo = flixhn_get_download_status($mediaDir, $safe, $decoded['title'] ?? $safe);
                $statusInfo['stream_url'] = $decoded['stream_url'] ?? null;
                $statusInfo['started_at'] = $decoded['started_at'] ?? null;
                $items[] = $statusInfo;
            }

            // 2. Archivos .mp4 ya presentes en /var/www/html/storage/media/
            if (is_dir($mediaDir)) {
                foreach (glob($mediaDir . DIRECTORY_SEPARATOR . '*.mp4') ?: [] as $mp4Path) {
                    $safe = pathinfo($mp4Path, PATHINFO_FILENAME);
                    if ($safe === '' || isset($seen[$safe])) {
                        continue;
                    }
                    $seen[$safe] = true;
                    $items[] = flixhn_get_download_status($mediaDir, $safe, str_replace('_', ' ', $safe));
                }
            }

            echo json_encode([
                'status' => 'success',
                'storage_dir' => $mediaDir,
                'items' => $items,
            ]);
            return;
        }

        $titleParam = trim((string) ($_GET['title'] ?? ''));
        $filenameParam = trim((string) ($_GET['filename'] ?? ''));

        if ($filenameParam !== '') {
            $base = pathinfo(basename($filenameParam), PATHINFO_FILENAME);
            $safeTitle = flixhn_sanitize_title($base);
        } elseif ($titleParam !== '') {
            $safeTitle = flixhn_sanitize_title($titleParam);
        } else {
            http_response_code(400);
            echo json_encode([
                'status' => 'error',
                'message' => 'Debes indicar title o filename para consultar el estado.',
            ]);
            return;
        }

        echo json_encode(flixhn_get_download_status($mediaDir, $safeTitle, $titleParam !== '' ? $titleParam : null));
        return;
    }

    // POST: iniciar descarga en segundo plano con yt-dlp
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'status' => 'error',
            'message' => 'Método no permitido. Usa POST para descargar o GET para consultar estado.',
        ]);
        return;
    }

    $payload = flixhn_read_request_payload();
    $title = trim((string) ($payload['title'] ?? ''));
    $streamUrl = trim((string) ($payload['stream_url'] ?? $payload['download_url'] ?? $payload['source_url'] ?? $payload['url'] ?? ''));

    if ($title === '' || $streamUrl === '') {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'message' => 'Faltan datos: se requieren title y stream_url.',
        ]);
        return;
    }

    // Validar que stream_url sea una URL HTTP/HTTPS válida
    $parsedUrl = parse_url($streamUrl);
    $scheme = strtolower((string) ($parsedUrl['scheme'] ?? ''));
    if (!filter_var($streamUrl, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
        http_response_code(422);
        echo json_encode([
            'status' => 'error',
            'message' => 'La URL del stream (stream_url) debe ser una URL http:// o https:// válida.',
        ]);
        return;
    }

    // Verificar permisos de escritura en la carpeta de almacenamiento
    if (!is_dir($mediaDir) && !@mkdir($mediaDir, 0755, true)) {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => "No se pudo crear la carpeta de almacenamiento: {$mediaDir}",
        ]);
        return;
    }

    if (!is_writable($mediaDir)) {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => "Sin permisos de escritura en {$mediaDir}. Ejecuta chown -R www-data:www-data {$mediaDir} y chmod -R 755 {$mediaDir}.",
        ]);
        return;
    }

    $safeTitle = flixhn_sanitize_title($title);
    $filename = $safeTitle . '.mp4';
    $outputPath = $mediaDir . DIRECTORY_SEPARATOR . $filename;
    $mediaUrl = '/media/' . rawurlencode($filename);

    // Verificar si ya está disponible o descargando actualmente
    $currentStatus = flixhn_get_download_status($mediaDir, $safeTitle, $title);
    if ($currentStatus['available']) {
        echo json_encode([
            'status' => 'success',
            'state' => 'available',
            'available' => true,
            'downloading' => false,
            'message' => 'El video ya está disponible en el servidor.',
            'title' => $title,
            'safe_title' => $safeTitle,
            'filename' => $filename,
            'path' => $outputPath,
            'media_url' => $mediaUrl,
            'size_bytes' => $currentStatus['size_bytes'] ?? 0,
        ]);
        return;
    }

    if ($currentStatus['downloading']) {
        echo json_encode([
            'status' => 'success',
            'state' => 'downloading',
            'available' => false,
            'downloading' => true,
            'message' => 'La descarga ya está en curso en segundo plano.',
            'title' => $title,
            'safe_title' => $safeTitle,
            'filename' => $filename,
            'path' => $outputPath,
            'media_url' => $mediaUrl,
            'progress' => $currentStatus['progress'] ?? 0.0,
        ]);
        return;
    }

    // Verificar que yt-dlp esté instalado
    $ytdlpBin = flixhn_find_ytdlp_binary();
    if ($ytdlpBin === null) {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'yt-dlp no está instalado en el servidor. Instala las dependencias con: sudo apt update && sudo apt install -y ffmpeg yt-dlp',
        ]);
        return;
    }

    // Preparar archivos de seguimiento (PID, log, código de salida y metadatos)
    $metaPaths = flixhn_meta_paths($safeTitle);
    @unlink($metaPaths['exit']);
    @unlink($metaPaths['pid']);
    @file_put_contents($metaPaths['log'], '');
    @file_put_contents($metaPaths['meta'], json_encode([
        'title' => $title,
        'safe_title' => $safeTitle,
        'filename' => $filename,
        'stream_url' => $streamUrl,
        'path' => $outputPath,
        'started_at' => date('c'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    // Construir comando yt-dlp sin comillas duplicadas alrededor de escapeshellarg():
    // -f "bestvideo+bestaudio/best": mejor calidad disponible (compatible con HLS muxed o pistas separadas)
    // --no-playlist: solo descargar este video específico
    // --merge-output-format mp4 --remux-video mp4: une los fragmentos HLS en un solo archivo .mp4 vía ffmpeg
    // -o: ruta de salida final en /var/www/html/storage/media/<safeTitle>.mp4
    $ytdlpCmd = sprintf(
        '%s -f %s --no-playlist --newline --no-colors --merge-output-format mp4 --remux-video mp4 -o %s %s',
        escapeshellarg($ytdlpBin),
        escapeshellarg('bestvideo+bestaudio/best'),
        escapeshellarg($outputPath),
        escapeshellarg($streamUrl)
    );

    $runnerScript = sprintf(
        '%s > %s 2>&1; CODE=$?; echo "$CODE" > %s; rm -f %s',
        $ytdlpCmd,
        escapeshellarg($metaPaths['log']),
        escapeshellarg($metaPaths['exit']),
        escapeshellarg($metaPaths['pid'])
    );

    $backgroundCommand = sprintf(
        'nohup sh -c %s > /dev/null 2>&1 & echo $! > %s',
        escapeshellarg($runnerScript),
        escapeshellarg($metaPaths['pid'])
    );

    // Ejecutar en segundo plano desacoplado de PHP-FPM
    exec($backgroundCommand);

    // Responder inmediatamente al usuario que la descarga comenzó
    echo json_encode([
        'status' => 'success',
        'state' => 'downloading',
        'available' => false,
        'downloading' => true,
        'message' => 'Descarga iniciada en segundo plano',
        'title' => $title,
        'safe_title' => $safeTitle,
        'filename' => $filename,
        'path' => $outputPath,
        'media_url' => $mediaUrl,
        'status_url' => '/api/download.php?filename=' . rawurlencode($filename),
    ]);
}

// Ejecutar solo cuando se invoca vía petición HTTP (no al importar en pruebas CLI)
if (php_sapi_name() !== 'cli' || defined('FLIXHN_RUN_DOWNLOAD_WORKER')) {
    flixhn_handle_download_request();
}

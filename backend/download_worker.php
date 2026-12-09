<?php
/**
 * download_worker.php
 *
 * Worker HTTP/CLI para descargar streams HLS (.m3u8) de OTTSync / FlixGrab en segundo plano
 * usando FFmpeg (o yt-dlp como respaldo) y guardarlos con nombres dinámicos seguros en:
 * /var/www/html/storage/media/{titulo_limpio}.mp4
 *
 * Reglas de nomenclatura:
 * - Reemplaza espacios por guiones bajos (_).
 * - Elimina caracteres especiales (:, /, \, *, ?, ", <, >, |, &, etc.).
 * - Incorpora el ID único de la película cuando se proporciona para evitar conflictos.
 * - Limita la longitud máxima del nombre base a 50 caracteres.
 * - Garantiza que /var/www/html/storage/media/ exista.
 * - Si el archivo ya existe, agrega sufijo numérico (_1, _2, ...) para evitar sobrescritura.
 *
 * Endpoints soportados (directo o vía /api/download.php):
 * - POST (form-data o JSON): { title, stream_url, id? } -> inicia la descarga en segundo plano.
 * - GET ?filename=... (o ?title=...&id=...): verifica si el archivo .mp4 ya está disponible o sigue descargando.
 * - GET ?action=list: lista las descargas activas y los .mp4 disponibles en /var/www/html/storage/media/.
 */

declare(strict_types=1);

const FLIXHN_MAX_FILENAME_LENGTH = 50;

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
 * Elimina acentos y caracteres diacríticos conservando letras base ASCII.
 */
function flixhn_strip_accents(string $text): string
{
    $map = [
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

    return strtr($text, $map);
}

/**
 * Limpia el título (y su ID único opcional) para generar un nombre base seguro (sin extensión).
 *
 * - Reemplaza espacios por guiones bajos (_).
 * - Elimina caracteres especiales como :, /, \, *, ?, ", <, >, | y otros no permitidos.
 * - Limita la longitud máxima a 50 caracteres.
 */
function flixhn_sanitize_title(
    string $title,
    ?string $uniqueId = null,
    int $maxLength = FLIXHN_MAX_FILENAME_LENGTH
): string {
    $rawTitle = flixhn_strip_accents(trim($title));
    // Reemplazar espacios con guiones bajos
    $clean = preg_replace('/\s+/', '_', $rawTitle) ?? '';
    // Eliminar caracteres especiales: solo letras ASCII, números, guiones y guiones bajos
    $clean = preg_replace('/[^A-Za-z0-9_\-]/', '', $clean) ?? '';
    // Colapsar guiones bajos múltiples y limpiar extremos
    $clean = preg_replace('/_+/', '_', $clean) ?? '';
    $clean = trim($clean, '_');

    if ($clean === '') {
        $clean = 'video';
    }

    $cleanId = '';
    if ($uniqueId !== null && trim($uniqueId) !== '') {
        $rawId = flixhn_strip_accents(trim($uniqueId));
        $cleanId = trim(preg_replace('/[^A-Za-z0-9\-_]/', '', $rawId) ?? '', '_');
    }

    if ($cleanId !== '') {
        $suffix = '_' . $cleanId;
        if (str_ends_with(strtolower($clean), strtolower($suffix))) {
            $stem = rtrim(substr($clean, 0, $maxLength), '_');
            return $stem !== '' ? $stem : substr($cleanId, 0, $maxLength);
        }

        if (strlen($cleanId) >= $maxLength) {
            return substr($cleanId, 0, $maxLength);
        }

        $titleBudget = $maxLength - strlen($suffix);
        $basePart = rtrim(substr($clean, 0, $titleBudget), '_');
        return $basePart !== '' ? ($basePart . $suffix) : $cleanId;
    }

    $stem = rtrim(substr($clean, 0, $maxLength), '_');
    return $stem !== '' ? $stem : ('video_' . time());
}

/**
 * Convierte un título (y un ID único opcional) en el nombre final seguro con extensión .mp4.
 */
function flixhn_clean_title(
    string $title,
    ?string $uniqueId = null,
    int $maxLength = FLIXHN_MAX_FILENAME_LENGTH
): string {
    return flixhn_sanitize_title($title, $uniqueId, $maxLength) . '.mp4';
}

/**
 * Función de utilidad estándar `clean_filename`:
 * - Reemplaza espacios por guiones bajos (_).
 * - Elimina todo carácter fuera de letras, números, guiones bajos y guiones medios (-).
 * - Limita la longitud máxima del nombre base a 50 caracteres y asegura la extensión .mp4.
 * - Si el archivo ya existe en $outputDir, agrega un sufijo numérico (_1, _2, ...) para evitar sobrescritura.
 */
function clean_filename(
    string $title,
    string $outputDir = '/var/www/html/storage/media',
    ?string $uniqueId = null,
    int $maxLength = FLIXHN_MAX_FILENAME_LENGTH
): string {
    $baseSafeTitle = flixhn_sanitize_title($title, $uniqueId, $maxLength);
    $resolved = flixhn_resolve_unique_output_path($outputDir, $baseSafeTitle, $maxLength);

    return $resolved['filename'];
}

/**
 * Genera una ruta dinámica de salida dentro de $mediaDir asegurando que la carpeta exista
 * y agregando sufijos numéricos (_1, _2, ...) si el archivo ya existe para evitar sobrescritura.
 */
function flixhn_resolve_unique_output_path(
    string $mediaDir,
    string $baseSafeTitle,
    int $maxLength = FLIXHN_MAX_FILENAME_LENGTH
): array {
    if (!is_dir($mediaDir)) {
        @mkdir($mediaDir, 0755, true);
    }

    $safeTitle = $baseSafeTitle;
    $filename = $safeTitle . '.mp4';
    $outputPath = $mediaDir . DIRECTORY_SEPARATOR . $filename;

    $counter = 1;
    while (
        is_file($outputPath)
        || is_file($outputPath . '.part')
        || is_file($outputPath . '.ytdl')
    ) {
        $suffix = '_' . $counter;
        $maxStemLen = max(1, $maxLength - strlen($suffix));
        $trimmedStem = rtrim(substr($baseSafeTitle, 0, $maxStemLen), '_');
        if ($trimmedStem === '') {
            $trimmedStem = 'video';
        }
        $safeTitle = $trimmedStem . $suffix;
        $filename = $safeTitle . '.mp4';
        $outputPath = $mediaDir . DIRECTORY_SEPARATOR . $filename;
        $counter++;
    }

    return [
        'safe_title' => $safeTitle,
        'filename' => $filename,
        'path' => $outputPath,
    ];
}

/**
 * Retorna las rutas de archivos de control temporal para un nombre base sanitizado.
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
 * Convierte un timestamp HH:MM:SS.xx de FFmpeg a segundos flotantes.
 */
function flixhn_hms_to_seconds(string $hms): float
{
    $parts = explode(':', $hms);
    if (count($parts) !== 3) {
        return 0.0;
    }

    return ((float) $parts[0] * 3600.0) + ((float) $parts[1] * 60.0) + (float) $parts[2];
}

/**
 * Extrae el porcentaje de progreso, velocidad y ETA desde el log de FFmpeg o yt-dlp.
 */
function flixhn_parse_download_progress(string $logFile): array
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

    // 1. Progreso de yt-dlp: [download]  42.5% of ~1.20GiB at  8.50MiB/s ETA 01:12
    if (preg_match_all('/\[download\]\s+(\d+(?:\.\d+)?)%(?:\s+of\s+~?[^\s]+)?(?:\s+at\s+([^\s]+))?(?:\s+ETA\s+([^\s]+))?/i', $content, $matches, PREG_SET_ORDER)) {
        $last = end($matches);
        $result['progress'] = min(99.9, max(0.0, (float) $last[1]));
        $result['speed'] = $last[2] ?? null;
        $result['eta'] = $last[3] ?? null;
    } else {
        // 2. Progreso de FFmpeg: Duration: HH:MM:SS.xx y time=HH:MM:SS.xx speed=4.5x
        $durationSec = 0.0;
        if (preg_match('/Duration:\s*(\d{2}:\d{2}:\d{2}(?:\.\d+)?)/i', $content, $durMatch)) {
            $durationSec = flixhn_hms_to_seconds($durMatch[1]);
        }

        if (preg_match_all('/time=(\d{2}:\d{2}:\d{2}(?:\.\d+)?)(?:.*?speed=\s*([0-9.]+x))?/i', $content, $ffMatches, PREG_SET_ORDER)) {
            $lastFf = end($ffMatches);
            $currentSec = flixhn_hms_to_seconds($lastFf[1]);
            $speedLabel = $lastFf[2] ?? null;
            $result['speed'] = $speedLabel;

            if ($durationSec > 0.0) {
                $pct = ($currentSec / $durationSec) * 100.0;
                $result['progress'] = round(min(99.9, max(0.0, $pct)), 1);

                if ($speedLabel !== null && preg_match('/([0-9.]+)/', $speedLabel, $spMatch)) {
                    $speedFactor = (float) $spMatch[1];
                    if ($speedFactor > 0.0) {
                        $remaining = max(0.0, ($durationSec - $currentSec) / $speedFactor);
                        $mins = (int) floor($remaining / 60);
                        $secs = (int) floor($remaining % 60);
                        $result['eta'] = sprintf('%02d:%02d', $mins, $secs);
                    }
                }
            }
        }
    }

    // Detectar último error explícito de yt-dlp o FFmpeg si existe
    if (preg_match_all('/^ERROR:\s*(.+)$/mi', $content, $errMatches) && !empty($errMatches[1])) {
        $result['last_error'] = trim((string) end($errMatches[1]));
    } elseif (preg_match_all('/(?:Invalid data found|HTTP error \d+|Server returned \d+|Connection refused|Unable to open|No such file|Failed to open)(.*)$/mi', $content, $ffErrs) && !empty($ffErrs[0])) {
        $result['last_error'] = trim((string) end($ffErrs[0]));
    }

    return $result;
}

/**
 * Encuentra el binario FFmpeg instalado en el servidor.
 */
function flixhn_find_ffmpeg_binary(): ?string
{
    $envBin = getenv('FFMPEG_PATH');
    if (is_string($envBin) && trim($envBin) !== '') {
        $trimmed = trim($envBin);
        if (is_file($trimmed) && is_executable($trimmed)) {
            return $trimmed;
        }
    }

    $candidates = [
        '/usr/bin/ffmpeg',
        '/usr/local/bin/ffmpeg',
    ];

    foreach ($candidates as $bin) {
        if (is_file($bin) && is_executable($bin)) {
            return $bin;
        }
    }

    if (DIRECTORY_SEPARATOR !== '\\') {
        $which = trim((string) @shell_exec('command -v ffmpeg 2>/dev/null'));
        if ($which !== '' && is_file($which)) {
            return $which;
        }
    }

    return null;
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
 * Detecta si la URL de stream corresponde a un manifiesto HLS (.m3u8).
 */
function flixhn_is_hls_stream(string $url): bool
{
    $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));
    if (str_ends_with($path, '.m3u8') || str_contains($path, '.m3u8')) {
        return true;
    }

    return str_contains(strtolower($url), '.m3u8');
}

/**
 * Obtiene el estado actual de descarga/disponibilidad para un nombre base sanitizado.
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
    $partPath = $outputPath . '.part';
    clearstatcache(true, $partPath);
    $basePrefix = $mediaDir . DIRECTORY_SEPARATOR . $safeTitle;
    $partExists = is_file($partPath)
        || is_file($outputPath . '.ytdl')
        || !empty(glob($basePrefix . '.*.part') ?: [])
        || !empty(glob($outputPath . '*.part') ?: []);
    $fileExists = is_file($outputPath) && @filesize($outputPath) > 0;

    $logInfo = flixhn_parse_download_progress($metaPaths['log']);

    $exitCode = null;
    if (is_file($metaPaths['exit'])) {
        $rawExit = trim((string) @file_get_contents($metaPaths['exit']));
        if ($rawExit !== '' && is_numeric($rawExit)) {
            $exitCode = (int) $rawExit;
        }
    }

    $titleLabel = $displayTitle ?: ($meta['title'] ?? $safeTitle);
    $uniqueId = $meta['unique_id'] ?? null;
    $engine = $meta['engine'] ?? null;

    // 1. Si el proceso está corriendo o existe archivo .part activo -> Descargando
    if ($isRunning || $partExists) {
        $partSize = 0;
        if (is_file($partPath)) {
            $partSize = (int) @filesize($partPath);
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
            'unique_id' => $uniqueId,
            'safe_title' => $safeTitle,
            'filename' => $filename,
            'path' => $outputPath,
            'media_url' => $mediaUrl,
            'engine' => $engine,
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
            'unique_id' => $uniqueId,
            'safe_title' => $safeTitle,
            'filename' => $filename,
            'path' => $outputPath,
            'media_url' => $mediaUrl,
            'engine' => $engine,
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
        $engineLabel = $engine === 'ffmpeg' ? 'FFmpeg' : 'yt-dlp';
        return [
            'status' => 'error',
            'state' => 'error',
            'available' => false,
            'downloading' => false,
            'exists' => false,
            'title' => $titleLabel,
            'unique_id' => $uniqueId,
            'safe_title' => $safeTitle,
            'filename' => $filename,
            'path' => $outputPath,
            'media_url' => $mediaUrl,
            'engine' => $engine,
            'progress' => 0.0,
            'exit_code' => $exitCode,
            'message' => $logInfo['last_error'] ?: "{$engineLabel} finalizó con código de error {$exitCode}.",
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
        'unique_id' => $uniqueId,
        'safe_title' => $safeTitle,
        'filename' => $filename,
        'path' => $outputPath,
        'media_url' => $mediaUrl,
        'engine' => $engine,
        'progress' => 0.0,
        'message' => 'Archivo aún no disponible en el servidor.',
    ];
}

/**
 * Busca si existe ya una descarga activa (en curso) para la misma película y stream_url.
 */
function flixhn_find_active_download_for_stream(string $mediaDir, string $baseSafeTitle, string $streamUrl): ?array
{
    $tmpDir = rtrim(sys_get_temp_dir(), "/\\");
    foreach (glob($tmpDir . DIRECTORY_SEPARATOR . 'flixhn_dl_*.json') ?: [] as $metaFile) {
        $decoded = json_decode((string) @file_get_contents($metaFile), true);
        if (!is_array($decoded) || empty($decoded['safe_title'])) {
            continue;
        }
        $metaBase = (string) ($decoded['base_safe_title'] ?? $decoded['safe_title']);
        $metaUrl = (string) ($decoded['stream_url'] ?? '');
        if ($metaBase === $baseSafeTitle && $metaUrl === $streamUrl) {
            $status = flixhn_get_download_status($mediaDir, (string) $decoded['safe_title'], $decoded['title'] ?? null);
            if ($status['downloading']) {
                return $status;
            }
        }
    }

    return null;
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
 * Extrae el ID único opcional desde un arreglo de parámetros (POST o GET).
 */
function flixhn_extract_unique_id(array $source): ?string
{
    foreach (['unique_id', 'id', 'content_id', 'title_id', 'external_id'] as $key) {
        if (isset($source[$key]) && trim((string) $source[$key]) !== '') {
            return trim((string) $source[$key]);
        }
    }

    return null;
}

/**
 * Procesa una petición GET/POST de descarga y devuelve ['code' => int, 'body' => array].
 * Puede invocarse tanto desde el script directo (/api/download.php) como desde Laravel (/api/download).
 */
function flixhn_process_download_request(string $method, array $query = [], array $payload = []): array
{
    $method = strtoupper($method);
    $mediaDir = flixhn_resolve_media_dir();

    // Asegurar que la carpeta de destino (/var/www/html/storage/media/) exista
    if (!is_dir($mediaDir)) {
        @mkdir($mediaDir, 0755, true);
    }

    // GET: verificar estado de un título/archivo o listar descargas disponibles/activas
    if ($method === 'GET') {
        $action = strtolower(trim((string) ($query['action'] ?? '')));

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
                $statusInfo['base_safe_title'] = $decoded['base_safe_title'] ?? $safe;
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

            return [
                'code' => 200,
                'body' => [
                    'status' => 'success',
                    'storage_dir' => $mediaDir,
                    'items' => $items,
                ],
            ];
        }

        $titleParam = trim((string) ($query['title'] ?? ''));
        $filenameParam = trim((string) ($query['filename'] ?? ''));
        $uniqueIdParam = flixhn_extract_unique_id($query);

        if ($filenameParam !== '') {
            $base = pathinfo(basename($filenameParam), PATHINFO_FILENAME);
            $safeTitle = flixhn_sanitize_title($base);
        } elseif ($titleParam !== '') {
            $safeTitle = flixhn_sanitize_title($titleParam, $uniqueIdParam);
        } else {
            return [
                'code' => 400,
                'body' => [
                    'status' => 'error',
                    'message' => 'Debes indicar title o filename para consultar el estado.',
                ],
            ];
        }

        return [
            'code' => 200,
            'body' => flixhn_get_download_status($mediaDir, $safeTitle, $titleParam !== '' ? $titleParam : null),
        ];
    }

    // POST: iniciar descarga en segundo plano con FFmpeg (HLS .m3u8 -> .mp4) o yt-dlp
    if ($method !== 'POST') {
        return [
            'code' => 405,
            'body' => [
                'status' => 'error',
                'message' => 'Método no permitido. Usa POST para descargar o GET para consultar estado.',
            ],
        ];
    }

    $title = trim((string) ($payload['title'] ?? ''));
    $uniqueId = flixhn_extract_unique_id($payload);
    $streamUrl = trim((string) ($payload['stream_url'] ?? $payload['download_url'] ?? $payload['source_url'] ?? $payload['url'] ?? ''));
    $preferredEngine = strtolower(trim((string) ($payload['engine'] ?? 'auto')));

    if ($title === '' || $streamUrl === '') {
        return [
            'code' => 400,
            'body' => [
                'status' => 'error',
                'message' => 'Faltan datos: se requieren title y stream_url.',
            ],
        ];
    }

    // Validar que stream_url sea una URL HTTP/HTTPS válida
    $parsedUrl = parse_url($streamUrl);
    $scheme = strtolower((string) ($parsedUrl['scheme'] ?? ''));
    if (!filter_var($streamUrl, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
        return [
            'code' => 422,
            'body' => [
                'status' => 'error',
                'message' => 'La URL del stream (stream_url) debe ser una URL http:// o https:// válida.',
            ],
        ];
    }

    // Verificar permisos de escritura en la carpeta de almacenamiento
    if (!is_dir($mediaDir) && !@mkdir($mediaDir, 0755, true)) {
        return [
            'code' => 500,
            'body' => [
                'status' => 'error',
                'message' => "No se pudo crear la carpeta de almacenamiento: {$mediaDir}",
            ],
        ];
    }

    if (!is_writable($mediaDir)) {
        return [
            'code' => 500,
            'body' => [
                'status' => 'error',
                'message' => "Sin permisos de escritura en {$mediaDir}. Ejecuta chown -R www-data:www-data {$mediaDir} y chmod -R 755 {$mediaDir}.",
            ],
        ];
    }

    $baseSafeTitle = flixhn_sanitize_title($title, $uniqueId);

    // Evitar iniciar una descarga duplicada si el mismo stream ya está descargando actualmente
    $activeDownload = flixhn_find_active_download_for_stream($mediaDir, $baseSafeTitle, $streamUrl);
    if ($activeDownload !== null) {
        return [
            'code' => 200,
            'body' => [
                'status' => 'success',
                'state' => 'downloading',
                'available' => false,
                'downloading' => true,
                'message' => 'La descarga ya está en curso en segundo plano.',
                'title' => $title,
                'unique_id' => $uniqueId,
                'safe_title' => $activeDownload['safe_title'],
                'base_safe_title' => $baseSafeTitle,
                'filename' => $activeDownload['filename'],
                'path' => $activeDownload['path'],
                'media_url' => $activeDownload['media_url'],
                'engine' => $activeDownload['engine'],
                'progress' => $activeDownload['progress'] ?? 0.0,
                'status_url' => '/api/download?filename=' . rawurlencode($activeDownload['filename']),
            ],
        ];
    }

    // Generar ruta dinámica segura y evitar sobrescritura agregando sufijo numérico (_1, _2, ...) si ya existe
    $resolved = flixhn_resolve_unique_output_path($mediaDir, $baseSafeTitle);
    $safeTitle = $resolved['safe_title'];
    $filename = $resolved['filename'];
    $outputPath = $resolved['path'];
    $mediaUrl = '/media/' . rawurlencode($filename);

    // Seleccionar motor de descarga: FFmpeg directo para HLS (.m3u8) o cuando se solicita; yt-dlp como alternativa
    $ffmpegBin = flixhn_find_ffmpeg_binary();
    $ytdlpBin = flixhn_find_ytdlp_binary();
    $useFfmpeg = false;

    if ($preferredEngine === 'ffmpeg') {
        $useFfmpeg = ($ffmpegBin !== null);
    } elseif ($preferredEngine === 'ytdlp') {
        $useFfmpeg = ($ytdlpBin === null && $ffmpegBin !== null);
    } else {
        $useFfmpeg = ($ffmpegBin !== null) && (flixhn_is_hls_stream($streamUrl) || $ytdlpBin === null);
    }

    if (!$useFfmpeg && $ytdlpBin === null) {
        return [
            'code' => 500,
            'body' => [
                'status' => 'error',
                'message' => 'No se encontró FFmpeg ni yt-dlp en el servidor. Instala las dependencias con: sudo apt update && sudo apt install -y ffmpeg yt-dlp',
            ],
        ];
    }

    $engine = $useFfmpeg ? 'ffmpeg' : 'yt-dlp';

    // Preparar archivos de seguimiento (PID, log, código de salida y metadatos)
    $metaPaths = flixhn_meta_paths($safeTitle);
    @unlink($metaPaths['exit']);
    @unlink($metaPaths['pid']);
    @file_put_contents($metaPaths['log'], '');
    @file_put_contents($metaPaths['meta'], json_encode([
        'title' => $title,
        'unique_id' => $uniqueId,
        'base_safe_title' => $baseSafeTitle,
        'safe_title' => $safeTitle,
        'filename' => $filename,
        'stream_url' => $streamUrl,
        'path' => $outputPath,
        'engine' => $engine,
        'started_at' => date('c'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    if ($useFfmpeg) {
        // Escribir a .part con FFmpeg (-c copy -f mp4 -movflags +faststart) y mover atómicamente al completar
        $partPath = $outputPath . '.part';
        $ffmpegCmd = sprintf(
            '%s -hide_banner -loglevel info -stats -i %s -c copy -movflags +faststart -f mp4 -y %s',
            escapeshellarg((string) $ffmpegBin),
            escapeshellarg($streamUrl),
            escapeshellarg($partPath)
        );

        $runnerScript = sprintf(
            '%s > %s 2>&1; CODE=$?; if [ "$CODE" -eq 0 ] && [ -s %s ]; then mv -n %s %s; else rm -f %s; fi; echo "$CODE" > %s; rm -f %s',
            $ffmpegCmd,
            escapeshellarg($metaPaths['log']),
            escapeshellarg($partPath),
            escapeshellarg($partPath),
            escapeshellarg($outputPath),
            escapeshellarg($partPath),
            escapeshellarg($metaPaths['exit']),
            escapeshellarg($metaPaths['pid'])
        );
    } else {
        // Respaldo con yt-dlp para URLs no-HLS directas
        $ytdlpCmd = sprintf(
            '%s -f %s --no-playlist --newline --no-colors --merge-output-format mp4 --remux-video mp4 -o %s %s',
            escapeshellarg((string) $ytdlpBin),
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
    }

    $backgroundCommand = sprintf(
        'nohup sh -c %s > /dev/null 2>&1 & echo $! > %s',
        escapeshellarg($runnerScript),
        escapeshellarg($metaPaths['pid'])
    );

    // Ejecutar en segundo plano desacoplado de PHP-FPM (soporta múltiples descargas simultáneas)
    exec($backgroundCommand);

    // Responder inmediatamente al usuario con la ruta dinámica generada
    return [
        'code' => 200,
        'body' => [
            'status' => 'success',
            'state' => 'downloading',
            'available' => false,
            'downloading' => true,
            'message' => 'Descarga iniciada en segundo plano',
            'title' => $title,
            'unique_id' => $uniqueId,
            'base_safe_title' => $baseSafeTitle,
            'safe_title' => $safeTitle,
            'filename' => $filename,
            'path' => $outputPath,
            'media_url' => $mediaUrl,
            'engine' => $engine,
            'status_url' => '/api/download?filename=' . rawurlencode($filename),
        ],
    ];
}

/**
 * Ejecuta el endpoint HTTP cuando este archivo es solicitado directamente o vía /api/download.php.
 */
function flixhn_handle_download_request(): void
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $payload = $method === 'POST' ? flixhn_read_request_payload() : [];
    $result = flixhn_process_download_request($method, $_GET, $payload);

    http_response_code($result['code']);
    echo json_encode($result['body']);
}

// Ejecutar solo cuando se invoca vía petición HTTP directa (no cuando Laravel o pruebas CLI lo importan)
if (!defined('FLIXHN_DOWNLOAD_WORKER_LIBRARY_ONLY') && (php_sapi_name() !== 'cli' || defined('FLIXHN_RUN_DOWNLOAD_WORKER'))) {
    flixhn_handle_download_request();
}

<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * OTT Provider Agnostic Remote Media Source ingestion service.
 *
 * Orchestrates Session-Based Ingestion:
 * 1. Retrieves session cookies JSON from the internal auth-worker service.
 * 2. Resolves and downloads the remote stream into a temporary MP4 using yt-dlp.
 * 3. Transcodes the MP4 into multi-bitrate HLS (.m3u8 + .ts) using ffmpeg.
 * 4. Publishes the HLS assets to Local HLS Storage (/var/www/html/storage/media/{title}/).
 */
class OttDownloadService
{
    private string $authWorkerUrl;
    private string $mediaStorageRoot;
    private string $ytDlpBinary;
    private string $ffmpegBinary;
    private string $ffprobeBinary;
    private ?string $hlsConverterScript;
    private int $minFreeDiskBytes;
    private int $downloadTimeoutSeconds;
    private int $transcodeTimeoutSeconds;

    public function __construct(
        ?string $authWorkerUrl = null,
        ?string $mediaStorageRoot = null,
        ?string $ytDlpBinary = null,
        ?string $ffmpegBinary = null,
        ?string $ffprobeBinary = null,
        ?string $hlsConverterScript = null,
        ?int $minFreeDiskMb = null
    ) {
        $this->authWorkerUrl = rtrim(
            $authWorkerUrl ?? (string) env('AUTH_WORKER_URL', 'http://auth_worker:4000'),
            '/'
        );
        $this->mediaStorageRoot = rtrim(
            $mediaStorageRoot ?? (string) config('flixgrab.storage_path', '/var/www/html/storage/media'),
            '/\\'
        );
        $this->ytDlpBinary = $ytDlpBinary ?? (string) env('YTDLP_PATH', 'yt-dlp');
        $this->ffmpegBinary = $ffmpegBinary ?? (string) config('flixgrab.ffmpeg_path', 'ffmpeg');
        $this->ffprobeBinary = $ffprobeBinary ?? (string) config('flixgrab.ffprobe_path', 'ffprobe');
        $this->hlsConverterScript = $hlsConverterScript ?? $this->resolveConverterScript();
        $minMb = $minFreeDiskMb ?? (int) config('flixgrab.min_free_space_mb', 2048);
        $this->minFreeDiskBytes = max(256, $minMb) * 1024 * 1024;
        $this->downloadTimeoutSeconds = (int) env('OTT_DOWNLOAD_TIMEOUT', 3600);
        $this->transcodeTimeoutSeconds = (int) env('OTT_TRANSCODE_TIMEOUT', 7200);
    }

    /**
     * Downloads a stream from a Remote Media Source using session credentials
     * and converts it to multi-bitrate Local HLS Storage.
     *
     * @param  string       $url       External playback URL (OTT Provider Agnostic).
     * @param  string       $sessionId Session identifier managed by auth-worker.
     * @param  string|null  $title     Optional media title for destination directory naming.
     * @param  bool         $multiBitrate Whether to generate multi-bitrate ABR HLS ladder.
     * @return array<string, mixed>
     */
    public function downloadFromRemoteUrl(
        string $url,
        string $sessionId,
        ?string $title = null,
        bool $multiBitrate = true
    ): array {
        $this->validateInputs($url, $sessionId);
        $this->ensureSufficientDiskSpace($this->mediaStorageRoot);

        $jobUuid = (string) Str::uuid();
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flixhn_ingest_' . $jobUuid;
        $cookieFile = $workDir . DIRECTORY_SEPARATOR . 'session_cookies.txt';
        $tempMp4 = $workDir . DIRECTORY_SEPARATOR . 'source.mp4';
        $tempHlsDir = $workDir . DIRECTORY_SEPARATOR . 'hls';

        if (!mkdir($workDir, 0750, true) && !is_dir($workDir)) {
            throw new RuntimeException("Unable to create temporary ingestion workspace: {$workDir}");
        }

        if (!mkdir($tempHlsDir, 0755, true) && !is_dir($tempHlsDir)) {
            throw new RuntimeException("Unable to create temporary HLS output directory: {$tempHlsDir}");
        }

        Log::info('[OttDownloadService] Starting Session-Based Ingestion', [
            'job_uuid' => $jobUuid,
            'session_id' => $sessionId,
            'url' => $url,
            'multi_bitrate' => $multiBitrate,
        ]);

        try {
            // 1. Obtain session cookies JSON from auth-worker
            $cookies = $this->fetchSessionCookies($sessionId);
            $this->writeNetscapeCookieFile($cookies, $cookieFile);

            // 2. Resolve title if not explicitly supplied
            $resolvedTitle = $title ?: $this->probeRemoteTitle($url, $cookieFile, $jobUuid);
            $safeTitleSlug = $this->sanitizeDirectoryName($resolvedTitle);

            // 3. Download remote stream to temporary MP4 with yt-dlp
            $this->downloadStreamWithYtDlp($url, $cookieFile, $tempMp4);

            if (!is_file($tempMp4) || filesize($tempMp4) < 1024) {
                throw new RuntimeException('Downloaded temporary MP4 is missing or unexpectedly small.');
            }

            // 4. Transcode temporary MP4 into multi-bitrate HLS
            $hlsManifestInfo = $this->transcodeToHls($tempMp4, $tempHlsDir, $multiBitrate);

            // 5. Publish HLS output to Local HLS Storage (/var/www/html/storage/media/{title}/)
            $finalDir = $this->publishToLocalHlsStorage($tempHlsDir, $safeTitleSlug);

            $totalBytes = $this->calculateDirectorySize($finalDir);

            $result = [
                'status' => 'completed',
                'job_uuid' => $jobUuid,
                'session_id' => $sessionId,
                'title' => $resolvedTitle,
                'slug' => $safeTitleSlug,
                'storage_path' => $finalDir,
                'master_playlist' => $finalDir . DIRECTORY_SEPARATOR . $hlsManifestInfo['master_playlist'],
                'primary_playlist' => $finalDir . DIRECTORY_SEPARATOR . $hlsManifestInfo['primary_playlist'],
                'multi_bitrate' => $hlsManifestInfo['multi_bitrate'],
                'variants' => $hlsManifestInfo['variants'],
                'size_bytes' => $totalBytes,
                'ingested_at' => now()->toIso8601String(),
            ];

            Log::info('[OttDownloadService] Session-Based Ingestion completed', $result);

            return $result;
        } catch (Throwable $e) {
            Log::error('[OttDownloadService] Session-Based Ingestion failed', [
                'job_uuid' => $jobUuid,
                'session_id' => $sessionId,
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        } finally {
            // Always clean up temporary cookies, MP4, and workspace
            $this->cleanupDirectory($workDir);
        }
    }

    /**
     * Calls auth-worker to retrieve session cookies in JSON format.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetchSessionCookies(string $sessionId): array
    {
        $encodedSessionId = rawurlencode($sessionId);
        $endpoints = [
            "{$this->authWorkerUrl}/sessions/{$encodedSessionId}/cookies",
            "{$this->authWorkerUrl}/cookies/{$encodedSessionId}",
        ];

        $lastError = null;

        foreach ($endpoints as $endpoint) {
            try {
                $response = Http::acceptJson()
                    ->timeout(20)
                    ->retry(2, 500, throw: false)
                    ->get($endpoint);

                if ($response->successful()) {
                    $payload = $response->json();
                    $cookies = $this->extractCookiesArray($payload);

                    if (!empty($cookies)) {
                        Log::debug('[OttDownloadService] Retrieved session cookies from auth-worker', [
                            'session_id' => $sessionId,
                            'endpoint' => $endpoint,
                            'cookie_count' => count($cookies),
                        ]);

                        return $cookies;
                    }
                }

                $lastError = sprintf('HTTP %d from %s', $response->status(), $endpoint);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        throw new RuntimeException(
            "Failed to obtain valid session cookies from auth-worker for session '{$sessionId}': {$lastError}"
        );
    }

    /**
     * Normalizes JSON responses from auth-worker into a list of cookie objects.
     *
     * @param  mixed  $payload
     * @return array<int, array<string, mixed>>
     */
    protected function extractCookiesArray(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }

        if (isset($payload['cookies']) && is_array($payload['cookies'])) {
            return array_values(array_filter($payload['cookies'], 'is_array'));
        }

        if (array_is_list($payload)) {
            return array_values(array_filter($payload, 'is_array'));
        }

        return [];
    }

    /**
     * Converts JSON session cookies into Netscape HTTP Cookie File format for yt-dlp.
     *
     * @param  array<int, array<string, mixed>>  $cookies
     */
    protected function writeNetscapeCookieFile(array $cookies, string $cookieFilePath): void
    {
        $lines = [
            '# Netscape HTTP Cookie File',
            '# Generated by FlixHN OttDownloadService (Session-Based Ingestion)',
            '',
        ];

        foreach ($cookies as $cookie) {
            $domain = (string) ($cookie['domain'] ?? '');
            $name = (string) ($cookie['name'] ?? '');
            $value = (string) ($cookie['value'] ?? '');

            if ($domain === '' || $name === '') {
                continue;
            }

            $includeSubdomains = str_starts_with($domain, '.') ? 'TRUE' : 'FALSE';
            $path = (string) ($cookie['path'] ?? '/');
            $secure = !empty($cookie['secure']) ? 'TRUE' : 'FALSE';
            $expiresRaw = $cookie['expires'] ?? $cookie['expirationDate'] ?? 0;
            $expires = is_numeric($expiresRaw) && (float) $expiresRaw > 0
                ? (string) (int) floor((float) $expiresRaw)
                : '0';

            $lines[] = implode("\t", [
                $domain,
                $includeSubdomains,
                $path,
                $secure,
                $expires,
                $name,
                $value,
            ]);
        }

        if (count($lines) <= 3) {
            throw new RuntimeException('No usable cookies were found in auth-worker payload.');
        }

        if (file_put_contents($cookieFilePath, implode("\n", $lines) . "\n") === false) {
            throw new RuntimeException("Unable to write temporary cookie file: {$cookieFilePath}");
        }

        @chmod($cookieFilePath, 0600);
    }

    /**
     * Attempts to extract a clean title from the Remote Media Source via yt-dlp metadata.
     */
    protected function probeRemoteTitle(string $url, string $cookieFile, string $fallbackId): string
    {
        $process = new Process([
            $this->ytDlpBinary,
            '--cookies', $cookieFile,
            '--no-playlist',
            '--print', '%(title)s',
            '--skip-download',
            $url,
        ]);
        $process->setTimeout(60);
        $process->run();

        if ($process->isSuccessful()) {
            $title = trim(strtok($process->getOutput(), "\r\n") ?: '');
            if ($title !== '' && strtolower($title) !== 'na') {
                return $title;
            }
        }

        return 'media-' . substr($fallbackId, 0, 8);
    }

    /**
     * Resolves and downloads the Remote Media Source into a temporary MP4 file via yt-dlp.
     */
    protected function downloadStreamWithYtDlp(string $url, string $cookieFile, string $outputMp4Path): void
    {
        $command = [
            $this->ytDlpBinary,
            '--cookies', $cookieFile,
            '--no-playlist',
            '--no-progress',
            '--newline',
            '--retries', '5',
            '--fragment-retries', '10',
            '--concurrent-fragments', '4',
            '-f', 'bv*[ext=mp4]+ba[ext=m4a]/b[ext=mp4]/bv*+ba/b',
            '--merge-output-format', 'mp4',
            '-o', $outputMp4Path,
            $url,
        ];

        $process = new Process($command);
        $process->setTimeout($this->downloadTimeoutSeconds);
        $process->run();

        if (!$process->isSuccessful()) {
            $errorDetail = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new RuntimeException("yt-dlp failed to ingest Remote Media Source: {$errorDetail}");
        }
    }

    /**
     * Converts the downloaded MP4 into multi-bitrate HLS (or single-bitrate fallback).
     *
     * @return array{master_playlist: string, primary_playlist: string, multi_bitrate: bool, variants: array<int, array<string, mixed>>}
     */
    protected function transcodeToHls(string $inputMp4, string $outputDir, bool $multiBitrate): array
    {
        // Prefer the reusable convert_to_hls.sh script when available on Linux/Docker
        if ($this->hlsConverterScript !== null && PHP_OS_FAMILY !== 'Windows') {
            $command = [
                'bash',
                $this->hlsConverterScript,
                $inputMp4,
                $outputDir,
                $multiBitrate ? 'multi' : 'single',
            ];

            $process = new Process($command);
            $process->setTimeout($this->transcodeTimeoutSeconds);
            $process->run();

            if (!$process->isSuccessful()) {
                $errorDetail = trim($process->getErrorOutput() ?: $process->getOutput());
                throw new RuntimeException("HLS conversion script failed: {$errorDetail}");
            }

            if ($multiBitrate && is_file($outputDir . DIRECTORY_SEPARATOR . 'master.m3u8')) {
                return [
                    'master_playlist' => 'master.m3u8',
                    'primary_playlist' => 'master.m3u8',
                    'multi_bitrate' => true,
                    'variants' => [
                        ['label' => '1080p', 'playlist' => 'v0/index.m3u8', 'video_bitrate' => '5000k'],
                        ['label' => '720p', 'playlist' => 'v1/index.m3u8', 'video_bitrate' => '2800k'],
                        ['label' => '480p', 'playlist' => 'v2/index.m3u8', 'video_bitrate' => '1400k'],
                    ],
                ];
            }

            return [
                'master_playlist' => 'index.m3u8',
                'primary_playlist' => 'index.m3u8',
                'multi_bitrate' => false,
                'variants' => [
                    ['label' => 'source', 'playlist' => 'index.m3u8'],
                ],
            ];
        }

        // Direct ffmpeg multi-bitrate HLS execution
        if ($multiBitrate) {
            $hasAudio = $this->inputHasAudioStream($inputMp4);
            $command = $this->buildMultiBitrateFfmpegCommand($inputMp4, $outputDir, $hasAudio);

            $process = new Process($command);
            $process->setTimeout($this->transcodeTimeoutSeconds);
            $process->run();

            if (!$process->isSuccessful()) {
                $errorDetail = trim($process->getErrorOutput() ?: $process->getOutput());
                throw new RuntimeException("ffmpeg multi-bitrate HLS conversion failed: {$errorDetail}");
            }

            return [
                'master_playlist' => 'master.m3u8',
                'primary_playlist' => 'master.m3u8',
                'multi_bitrate' => true,
                'variants' => [
                    ['label' => '1080p', 'playlist' => 'v0/index.m3u8', 'video_bitrate' => '5000k'],
                    ['label' => '720p', 'playlist' => 'v1/index.m3u8', 'video_bitrate' => '2800k'],
                    ['label' => '480p', 'playlist' => 'v2/index.m3u8', 'video_bitrate' => '1400k'],
                ],
            ];
        }

        // Direct ffmpeg single-bitrate HLS execution
        $process = new Process([
            $this->ffmpegBinary,
            '-y',
            '-i', $inputMp4,
            '-c:v', 'libx264',
            '-preset', 'veryfast',
            '-c:a', 'aac',
            '-b:a', '128k',
            '-hls_time', '6',
            '-hls_list_size', '0',
            '-hls_segment_filename', $outputDir . DIRECTORY_SEPARATOR . 'segment_%05d.ts',
            '-f', 'hls',
            $outputDir . DIRECTORY_SEPARATOR . 'index.m3u8',
        ]);
        $process->setTimeout($this->transcodeTimeoutSeconds);
        $process->run();

        if (!$process->isSuccessful()) {
            $errorDetail = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new RuntimeException("ffmpeg HLS conversion failed: {$errorDetail}");
        }

        return [
            'master_playlist' => 'index.m3u8',
            'primary_playlist' => 'index.m3u8',
            'multi_bitrate' => false,
            'variants' => [
                ['label' => 'source', 'playlist' => 'index.m3u8'],
            ],
        ];
    }

    /**
     * Builds the ffmpeg command array for 1080p / 720p / 480p ABR HLS output.
     *
     * @return array<int, string>
     */
    protected function buildMultiBitrateFfmpegCommand(string $inputMp4, string $outputDir, bool $hasAudio): array
    {
        foreach (['v0', 'v1', 'v2'] as $variantDir) {
            $dir = $outputDir . DIRECTORY_SEPARATOR . $variantDir;
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException("Unable to create HLS variant directory: {$dir}");
            }
        }

        $filterComplex = '[0:v]split=3[v1080][v720][v480];'
            . '[v1080]scale=w=1920:h=1080:force_original_aspect_ratio=decrease:force_divisible_by=2[v1080out];'
            . '[v720]scale=w=1280:h=720:force_original_aspect_ratio=decrease:force_divisible_by=2[v720out];'
            . '[v480]scale=w=854:h=480:force_original_aspect_ratio=decrease:force_divisible_by=2[v480out]';

        $cmd = [
            $this->ffmpegBinary,
            '-y',
            '-i', $inputMp4,
            '-filter_complex', $filterComplex,
            '-map', '[v1080out]',
            '-c:v:0', 'libx264', '-preset', 'veryfast', '-b:v:0', '5000k', '-maxrate:v:0', '5350k', '-bufsize:v:0', '7500k',
            '-map', '[v720out]',
            '-c:v:1', 'libx264', '-preset', 'veryfast', '-b:v:1', '2800k', '-maxrate:v:1', '2996k', '-bufsize:v:1', '4200k',
            '-map', '[v480out]',
            '-c:v:2', 'libx264', '-preset', 'veryfast', '-b:v:2', '1400k', '-maxrate:v:2', '1498k', '-bufsize:v:2', '2100k',
            '-g', '48', '-keyint_min', '48', '-sc_threshold', '0',
        ];

        if ($hasAudio) {
            array_push(
                $cmd,
                '-map', '0:a:0', '-c:a:0', 'aac', '-b:a:0', '192k', '-ac', '2',
                '-map', '0:a:0', '-c:a:1', 'aac', '-b:a:1', '128k', '-ac', '2',
                '-map', '0:a:0', '-c:a:2', 'aac', '-b:a:2', '96k', '-ac', '2',
                '-var_stream_map', 'v:0,a:0,name:v0 v:1,a:1,name:v1 v:2,a:2,name:v2'
            );
        } else {
            array_push(
                $cmd,
                '-var_stream_map', 'v:0,name:v0 v:1,name:v1 v:2,name:v2'
            );
        }

        array_push(
            $cmd,
            '-f', 'hls',
            '-hls_time', '6',
            '-hls_list_size', '0',
            '-hls_flags', 'independent_segments',
            '-master_pl_name', 'master.m3u8',
            '-hls_segment_filename', $outputDir . '/%v/segment_%05d.ts',
            $outputDir . '/%v/index.m3u8'
        );

        return $cmd;
    }

    /**
     * Checks via ffprobe whether the source MP4 contains at least one audio stream.
     */
    protected function inputHasAudioStream(string $inputMp4): bool
    {
        $process = new Process([
            $this->ffprobeBinary,
            '-v', 'error',
            '-select_streams', 'a',
            '-show_entries', 'stream=index',
            '-of', 'csv=p=0',
            $inputMp4,
        ]);
        $process->setTimeout(30);
        $process->run();

        return $process->isSuccessful() && trim($process->getOutput()) !== '';
    }

    /**
     * Moves generated HLS files into /var/www/html/storage/media/{title}/ safely,
     * supporting cross-filesystem Docker volume mounts.
     */
    protected function publishToLocalHlsStorage(string $sourceHlsDir, string $safeTitleSlug): string
    {
        if (!is_dir($this->mediaStorageRoot) && !mkdir($this->mediaStorageRoot, 0775, true) && !is_dir($this->mediaStorageRoot)) {
            throw new RuntimeException("Unable to initialize Local HLS Storage root: {$this->mediaStorageRoot}");
        }

        $targetDir = $this->mediaStorageRoot . DIRECTORY_SEPARATOR . $safeTitleSlug;
        $stagingDir = $this->mediaStorageRoot . DIRECTORY_SEPARATOR . '.staging_' . $safeTitleSlug . '_' . Str::random(6);

        // Copy into same filesystem staging directory first to allow atomic rename
        if (!File::copyDirectory($sourceHlsDir, $stagingDir)) {
            throw new RuntimeException("Failed to stage HLS assets into Local HLS Storage: {$stagingDir}");
        }

        if (is_dir($targetDir)) {
            File::deleteDirectory($targetDir);
        }

        if (!@rename($stagingDir, $targetDir)) {
            // Fallback if rename is restricted by bind mount permissions
            if (!File::copyDirectory($stagingDir, $targetDir)) {
                File::deleteDirectory($stagingDir);
                throw new RuntimeException("Failed to publish HLS directory to {$targetDir}");
            }
            File::deleteDirectory($stagingDir);
        }

        return $targetDir;
    }

    protected function validateInputs(string $url, string $sessionId): void
    {
        $parsed = parse_url($url);
        if (
            !filter_var($url, FILTER_VALIDATE_URL)
            || !isset($parsed['scheme'])
            || !in_array(strtolower($parsed['scheme']), ['http', 'https'], true)
        ) {
            throw new RuntimeException('Invalid Remote Media Source URL. Only HTTP(S) URLs are allowed.');
        }

        if (trim($sessionId) === '' || !preg_match('/^[a-zA-Z0-9._-]{1,128}$/', $sessionId)) {
            throw new RuntimeException('Invalid sessionId format.');
        }
    }

    protected function ensureSufficientDiskSpace(string $path): void
    {
        $checkPath = is_dir($path) ? $path : dirname($path);
        if (!is_dir($checkPath)) {
            $checkPath = sys_get_temp_dir();
        }

        $freeBytes = @disk_free_space($checkPath);
        if ($freeBytes !== false && $freeBytes < $this->minFreeDiskBytes) {
            $freeMb = round($freeBytes / 1048576, 1);
            $requiredMb = round($this->minFreeDiskBytes / 1048576, 1);
            throw new RuntimeException(
                "Insufficient disk space in Local HLS Storage ({$freeMb} MB available, {$requiredMb} MB required)."
            );
        }
    }

    protected function sanitizeDirectoryName(string $title): string
    {
        $slug = Str::slug($title, '-');
        if ($slug === '') {
            $slug = 'media-' . Str::lower(Str::random(8));
        }

        return substr($slug, 0, 120);
    }

    protected function resolveConverterScript(): ?string
    {
        $candidates = [
            (string) env('HLS_CONVERTER_SCRIPT', ''),
            '/var/www/scripts/convert_to_hls.sh',
            base_path('../scripts/convert_to_hls.sh'),
            base_path('scripts/convert_to_hls.sh'),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    protected function calculateDirectorySize(string $directory): int
    {
        $size = 0;
        foreach (File::allFiles($directory) as $file) {
            $size += $file->getSize();
        }

        return $size;
    }

    protected function cleanupDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            File::deleteDirectory($directory);
        }
    }
}

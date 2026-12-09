<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * OTT Provider Agnostic Remote Media Source ingestion service.
 *
 * Orchestrates Resilient Session-Based Ingestion:
 * 1. Retrieves session cookies JSON from the internal auth-worker service.
 * 2. Downloads the remote stream with yt-dlp using retry/resilience flags,
 *    IncompleteRead partial-stream recovery, exponential backoff, and optional rate limiting.
 * 3. Validates downloaded file integrity with ffprobe before moving to final destination.
 * 4. Transcodes the MP4 into multi-bitrate HLS (.m3u8 + .ts) using ffmpeg / convert_to_hls.sh.
 * 5. Atomically publishes validated HLS assets to Local HLS Storage (/var/www/html/storage/media/{title}/).
 */
class OttDownloadService
{
    public const DEFAULT_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    private string $authWorkerUrl;
    private string $mediaStorageRoot;
    private string $ytDlpBinary;
    private string $curlBinary;
    private string $ffmpegBinary;
    private string $ffprobeBinary;
    private ?string $hlsConverterScript;
    private int $minFreeDiskBytes;
    private int $downloadTimeoutSeconds;
    private int $transcodeTimeoutSeconds;

    // Resilience & rate-limiting settings
    private int $maxDownloadRetries;
    private float $retryBaseDelaySeconds;
    private int $ytDlpRetries;
    private int $ytDlpFragmentRetries;
    private int $ytDlpSourceRetries;
    private int $ytDlpSocketTimeout;
    private bool $ytDlpNoCheckCertificate;
    private string $ytDlpUserAgent;
    private ?string $ytDlpLimitRate;
    private ?bool $supportsRetrySourcesFlag = null;

    public function __construct(
        ?string $authWorkerUrl = null,
        ?string $mediaStorageRoot = null,
        ?string $ytDlpBinary = null,
        ?string $ffmpegBinary = null,
        ?string $ffprobeBinary = null,
        ?string $hlsConverterScript = null,
        ?int $minFreeDiskMb = null,
        ?int $maxDownloadRetries = null,
        ?float $retryBaseDelaySeconds = null,
        ?string $ytDlpLimitRate = null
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
        $this->curlBinary = (string) env('CURL_PATH', 'curl');
        $this->ffmpegBinary = $ffmpegBinary ?? (string) config('flixgrab.ffmpeg_path', 'ffmpeg');
        $this->ffprobeBinary = $ffprobeBinary ?? (string) config('flixgrab.ffprobe_path', 'ffprobe');
        $this->hlsConverterScript = $hlsConverterScript ?? $this->resolveConverterScript();
        $minMb = $minFreeDiskMb ?? (int) config('flixgrab.min_free_space_mb', 2048);
        $this->minFreeDiskBytes = max(256, $minMb) * 1024 * 1024;
        $this->downloadTimeoutSeconds = (int) env('OTT_DOWNLOAD_TIMEOUT', 3600);
        $this->transcodeTimeoutSeconds = (int) env('OTT_TRANSCODE_TIMEOUT', 7200);

        $this->maxDownloadRetries = max(1, $maxDownloadRetries ?? (int) env('OTT_MAX_RETRIES', 3));
        $this->retryBaseDelaySeconds = max(0.5, $retryBaseDelaySeconds ?? (float) env('OTT_RETRY_BASE_DELAY', 5.0));
        $this->ytDlpRetries = max(5, (int) env('YTDLP_RETRIES', 5));
        $this->ytDlpFragmentRetries = max(10, (int) env('YTDLP_FRAGMENT_RETRIES', 10));
        $this->ytDlpSourceRetries = max(3, (int) env('YTDLP_RETRY_SOURCES', 3));
        $this->ytDlpSocketTimeout = max(60, (int) env('YTDLP_SOCKET_TIMEOUT', 60));
        $this->ytDlpNoCheckCertificate = filter_var(
            env('YTDLP_NO_CHECK_CERTIFICATE', true),
            FILTER_VALIDATE_BOOLEAN
        );

        $configuredUserAgent = trim((string) env('YTDLP_USER_AGENT', self::DEFAULT_USER_AGENT));
        $this->ytDlpUserAgent = $configuredUserAgent !== '' ? $configuredUserAgent : self::DEFAULT_USER_AGENT;

        $configuredLimitRate = $ytDlpLimitRate ?? (string) env('YTDLP_LIMIT_RATE', '');
        $this->ytDlpLimitRate = trim($configuredLimitRate) !== '' ? trim($configuredLimitRate) : null;
    }

    /**
     * Downloads a remote media stream using yt-dlp with resilience options,
     * IncompleteRead partial-stream recovery, exponential backoff, and ffprobe
     * integrity validation before moving the file to its final destination.
     *
     * @param  string                            $url             Remote stream playback URL.
     * @param  array<int, array<string, mixed>>|string $cookies   Cookie objects array, path to a Netscape cookie file, or raw cookie text.
     * @param  string|null                       $destinationPath Final MP4 path (defaults to Local HLS Storage downloads directory).
     * @param  string|null                       $limitRate       Optional yt-dlp rate limit (e.g. "5M").
     * @return array<string, mixed>
     */
    public function downloadRemoteStream(
        string $url,
        array|string $cookies = [],
        ?string $destinationPath = null,
        ?string $limitRate = null
    ): array {
        $this->validateUrl($url);

        $targetRoot = $destinationPath !== null ? dirname($destinationPath) : $this->mediaStorageRoot;
        $this->ensureSufficientDiskSpace($targetRoot);

        $jobUuid = (string) Str::uuid();
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flixhn_stream_' . $jobUuid;
        if (!mkdir($workDir, 0750, true) && !is_dir($workDir)) {
            throw new RuntimeException("Unable to create temporary download workspace: {$workDir}");
        }

        $stagingMp4 = $workDir . DIRECTORY_SEPARATOR . 'stream_source.mp4';
        $cookieContext = $this->prepareCookieFile($cookies, $workDir);
        $effectiveLimitRate = ($limitRate !== null && trim($limitRate) !== '')
            ? trim($limitRate)
            : $this->ytDlpLimitRate;

        $partialResumes = 0;
        $lastError = 'Unknown yt-dlp download error';
        $probeResult = null;
        $successfulAttempt = 0;
        $downloadMethod = 'yt-dlp';
        $ytDlpExhausted = false;

        Log::info('[OttDownloadService] Starting resilient downloadRemoteStream', [
            'job_uuid' => $jobUuid,
            'url' => $url,
            'has_cookies' => $cookieContext['path'] !== null,
            'max_retries' => $this->maxDownloadRetries,
            'user_agent' => $this->ytDlpUserAgent,
            'yt_dlp_retries' => $this->ytDlpRetries,
            'yt_dlp_fragment_retries' => $this->ytDlpFragmentRetries,
            'yt_dlp_source_retries' => $this->ytDlpSourceRetries,
            'yt_dlp_socket_timeout' => $this->ytDlpSocketTimeout,
            'yt_dlp_no_check_certificate' => $this->ytDlpNoCheckCertificate,
            'limit_rate' => $effectiveLimitRate,
        ]);

        try {
            for ($attempt = 1; $attempt <= $this->maxDownloadRetries; $attempt++) {
                $attemptStart = microtime(true);
                $prePartialState = $this->capturePartialStreamState($workDir, $stagingMp4);

                Log::info('[OttDownloadService] Executing yt-dlp download attempt', [
                    'job_uuid' => $jobUuid,
                    'attempt' => $attempt,
                    'max_attempts' => $this->maxDownloadRetries,
                    'resuming_partial_bytes' => $prePartialState['total_bytes'],
                    'partial_files' => $prePartialState['files'],
                    'limit_rate' => $effectiveLimitRate,
                ]);

                $command = $this->buildYtDlpCommand(
                    $url,
                    $cookieContext['path'],
                    $stagingMp4,
                    $effectiveLimitRate
                );

                $stdoutBuffer = '';
                $stderrBuffer = '';
                $timedOut = false;
                $processExceptionMessage = null;

                $process = new Process($command);
                $process->setTimeout($this->downloadTimeoutSeconds);

                try {
                    $process->run(function (string $type, string $chunk) use (&$stdoutBuffer, &$stderrBuffer): void {
                        if ($type === Process::ERR) {
                            $stderrBuffer .= $chunk;
                            if (strlen($stderrBuffer) > 65536) {
                                $stderrBuffer = substr($stderrBuffer, -65536);
                            }
                        } else {
                            $stdoutBuffer .= $chunk;
                            if (strlen($stdoutBuffer) > 65536) {
                                $stdoutBuffer = substr($stdoutBuffer, -65536);
                            }
                        }
                    });
                } catch (ProcessTimedOutException $timeoutException) {
                    $timedOut = true;
                    $processExceptionMessage = 'TimeoutError: ' . $timeoutException->getMessage();
                } catch (Throwable $processException) {
                    $processExceptionMessage = get_class($processException) . ': ' . $processException->getMessage();
                }

                $elapsedSeconds = round(microtime(true) - $attemptStart, 2);

                if (!$timedOut && $processExceptionMessage === null && $process->isSuccessful()) {
                    try {
                        $probeResult = $this->validateDownloadedFileWithFfprobe($stagingMp4);
                        $successfulAttempt = $attempt;

                        Log::info('[OttDownloadService] Downloaded stream passed ffprobe integrity validation', [
                            'job_uuid' => $jobUuid,
                            'attempt' => $attempt,
                            'elapsed_seconds' => $elapsedSeconds,
                            'probe' => $probeResult,
                        ]);

                        break;
                    } catch (Throwable $validationError) {
                        $lastError = 'ffprobe integrity check failed: ' . $validationError->getMessage();

                        Log::warning('[OttDownloadService] Downloaded file failed ffprobe validation; removing corrupt artifact', [
                            'job_uuid' => $jobUuid,
                            'attempt' => $attempt,
                            'max_attempts' => $this->maxDownloadRetries,
                            'error' => $validationError->getMessage(),
                        ]);

                        // Corrupt/truncated final file cannot be safely resumed; wipe staging before retrying
                        $this->purgeStagingMediaFiles($workDir, $stagingMp4);

                        if ($attempt >= $this->maxDownloadRetries) {
                            $ytDlpExhausted = true;
                            break;
                        }

                        $this->sleepWithExponentialBackoff($attempt, $jobUuid, 'IntegrityValidationError');
                        continue;
                    }
                }

                $combinedError = trim(implode("\n", array_filter([
                    $processExceptionMessage,
                    $stderrBuffer,
                    $stdoutBuffer,
                ])));
                $lastError = $combinedError !== ''
                    ? $this->summarizeProcessOutput($combinedError)
                    : sprintf('yt-dlp exited with code %d', (int) ($process->getExitCode() ?? -1));

                $isIncompleteRead = $this->isIncompleteReadError($combinedError);
                $isRetryable = $timedOut || $isIncompleteRead || $this->isRetryableNetworkError($combinedError);
                $postPartialState = $this->capturePartialStreamState($workDir, $stagingMp4);

                if ($isIncompleteRead) {
                    $partialResumes++;

                    // If the remote server rejected byte-range resume (HTTP 416), reset partial files cleanly
                    if ($this->isRangeNotSatisfiableError($combinedError)) {
                        Log::warning('[OttDownloadService] IncompleteRead with HTTP 416 range error; resetting partial files before retry', [
                            'job_uuid' => $jobUuid,
                            'attempt' => $attempt,
                            'captured_partial_bytes' => $postPartialState['total_bytes'],
                        ]);
                        $this->purgeStagingMediaFiles($workDir, $stagingMp4);
                    } else {
                        Log::warning('[OttDownloadService] IncompleteRead detected; preserving partial stream for connection retry', [
                            'job_uuid' => $jobUuid,
                            'attempt' => $attempt,
                            'max_attempts' => $this->maxDownloadRetries,
                            'elapsed_seconds' => $elapsedSeconds,
                            'captured_partial_bytes' => $postPartialState['total_bytes'],
                            'partial_files' => $postPartialState['files'],
                            'error' => $lastError,
                        ]);
                    }
                } else {
                    Log::warning('[OttDownloadService] yt-dlp download attempt failed', [
                        'job_uuid' => $jobUuid,
                        'attempt' => $attempt,
                        'max_attempts' => $this->maxDownloadRetries,
                        'elapsed_seconds' => $elapsedSeconds,
                        'retryable' => $isRetryable,
                        'captured_partial_bytes' => $postPartialState['total_bytes'],
                        'exit_code' => $process->getExitCode(),
                        'error' => $lastError,
                    ]);
                }

                if (!$isRetryable || $attempt >= $this->maxDownloadRetries) {
                    $ytDlpExhausted = true;
                    break;
                }

                $errorLabel = $isIncompleteRead ? 'IncompleteRead' : 'NetworkError';
                $this->sleepWithExponentialBackoff($attempt, $jobUuid, $errorLabel);
            }

            // Fallback to direct curl download (with the same cookies & User-Agent) if yt-dlp failed repeatedly
            if ($probeResult === null && $ytDlpExhausted) {
                Log::warning('[OttDownloadService] yt-dlp failed after retries; attempting direct curl fallback', [
                    'job_uuid' => $jobUuid,
                    'url' => $url,
                    'yt_dlp_error' => $lastError,
                ]);

                try {
                    $fallbackOutcome = $this->downloadWithCurlFallback(
                        $url,
                        $cookieContext['path'],
                        $workDir,
                        $stagingMp4,
                        $effectiveLimitRate,
                        $jobUuid
                    );
                    $probeResult = $fallbackOutcome['probe'];
                    $downloadMethod = $fallbackOutcome['method'];
                    $successfulAttempt = $this->maxDownloadRetries + 1;
                } catch (Throwable $curlError) {
                    throw new RuntimeException(
                        "yt-dlp failed to ingest Remote Media Source after {$this->maxDownloadRetries} attempt(s) ({$lastError}); "
                        . "curl fallback also failed: {$curlError->getMessage()}",
                        0,
                        $curlError
                    );
                }
            }

            if ($probeResult === null || !is_file($stagingMp4)) {
                throw new RuntimeException("Remote stream download did not produce a validated file: {$lastError}");
            }

            $finalPath = $destinationPath ?? $this->buildDefaultDownloadPath($url, $jobUuid);
            $this->moveValidatedFileToDestination($stagingMp4, $finalPath);

            $result = [
                'status' => 'completed',
                'job_uuid' => $jobUuid,
                'url' => $url,
                'file_path' => $finalPath,
                'size_bytes' => (int) (filesize($finalPath) ?: 0),
                'attempts' => $successfulAttempt,
                'partial_resumes' => $partialResumes,
                'download_method' => $downloadMethod,
                'limit_rate' => $effectiveLimitRate,
                'ffprobe' => $probeResult,
                'downloaded_at' => now()->toIso8601String(),
            ];

            Log::info('[OttDownloadService] downloadRemoteStream completed and published validated file', $result);

            return $result;
        } finally {
            if ($cookieContext['temporary'] && $cookieContext['path'] !== null && is_file($cookieContext['path'])) {
                @unlink($cookieContext['path']);
            }
            $this->cleanupDirectory($workDir);
        }
    }

    /**
     * Downloads a stream from a Remote Media Source using session credentials
     * and converts it to multi-bitrate Local HLS Storage.
     *
     * @param  string       $url          External playback URL (OTT Provider Agnostic).
     * @param  string       $sessionId    Session identifier managed by auth-worker.
     * @param  string|null  $title        Optional media title for destination directory naming.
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

            // 3. Download remote stream to temporary MP4 with resilience & ffprobe validation
            $downloadMeta = $this->downloadRemoteStream($url, $cookieFile, $tempMp4);

            // 4. Transcode validated MP4 into multi-bitrate HLS (written to temp first)
            $hlsManifestInfo = $this->transcodeToHls($tempMp4, $tempHlsDir, $multiBitrate);

            // 4b. Validate generated HLS playlists and segments before publishing
            $this->validateHlsDirectory($tempHlsDir, $hlsManifestInfo['multi_bitrate']);

            // 5. Publish validated HLS output atomically to Local HLS Storage (/var/www/html/storage/media/{title}/)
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
                'download_attempts' => $downloadMeta['attempts'],
                'partial_resumes' => $downloadMeta['partial_resumes'],
                'ffprobe' => $downloadMeta['ffprobe'],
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
     * Validates media file integrity using ffprobe before publishing to final storage.
     *
     * Verifies:
     * - File exists and meets minimum byte size.
     * - ffprobe exits cleanly with valid JSON and no fatal container corruption errors.
     * - At least one valid video stream is present.
     * - Duration is strictly positive.
     *
     * @return array<string, mixed>
     */
    public function validateDownloadedFileWithFfprobe(string $filePath): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException("Downloaded media file does not exist: {$filePath}");
        }

        $fileSize = filesize($filePath);
        if ($fileSize === false || $fileSize < 1024) {
            throw new RuntimeException("Downloaded media file is empty or unexpectedly small ({$fileSize} bytes).");
        }

        $process = new Process([
            $this->ffprobeBinary,
            '-v', 'error',
            '-show_entries', 'format=duration,size,bit_rate,format_name:stream=index,codec_type,codec_name,width,height',
            '-of', 'json',
            $filePath,
        ]);
        $process->setTimeout(60);
        $process->run();

        $stderr = trim($process->getErrorOutput());
        if (!$process->isSuccessful()) {
            throw new RuntimeException(
                "ffprobe rejected media file '{$filePath}': " . ($stderr !== '' ? $stderr : 'non-zero exit code')
            );
        }

        $fatalMarkers = [
            'moov atom not found',
            'invalid data found when processing input',
            'truncated',
            'corrupt',
            'end of file',
        ];
        $stderrLower = strtolower($stderr);
        foreach ($fatalMarkers as $marker) {
            if ($stderrLower !== '' && str_contains($stderrLower, $marker)) {
                throw new RuntimeException("ffprobe detected container corruption ({$marker}): {$stderr}");
            }
        }

        $decoded = json_decode($process->getOutput(), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('ffprobe returned invalid JSON metadata.');
        }

        $streams = is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [];
        $format = is_array($decoded['format'] ?? null) ? $decoded['format'] : [];

        $videoStream = null;
        $audioStream = null;
        foreach ($streams as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $type = $stream['codec_type'] ?? null;
            if ($type === 'video' && $videoStream === null) {
                $videoStream = $stream;
            } elseif ($type === 'audio' && $audioStream === null) {
                $audioStream = $stream;
            }
        }

        if ($videoStream === null) {
            throw new RuntimeException('ffprobe validation failed: no valid video stream found.');
        }

        $duration = isset($format['duration']) && is_numeric($format['duration'])
            ? (float) $format['duration']
            : 0.0;

        if ($duration <= 0.0) {
            throw new RuntimeException("ffprobe validation failed: invalid or zero duration ({$duration}s).");
        }

        return [
            'format_name' => (string) ($format['format_name'] ?? 'unknown'),
            'duration_seconds' => round($duration, 3),
            'size_bytes' => (int) $fileSize,
            'bit_rate' => isset($format['bit_rate']) ? (int) $format['bit_rate'] : null,
            'video_codec' => (string) ($videoStream['codec_name'] ?? 'unknown'),
            'width' => isset($videoStream['width']) ? (int) $videoStream['width'] : null,
            'height' => isset($videoStream['height']) ? (int) $videoStream['height'] : null,
            'has_audio' => $audioStream !== null,
            'audio_codec' => $audioStream !== null ? (string) ($audioStream['codec_name'] ?? 'unknown') : null,
            'stream_count' => count($streams),
        ];
    }

    /**
     * Builds the yt-dlp command with resilience flags, partial-resume support, and optional rate limiting.
     *
     * @return array<int, string>
     */
    protected function buildYtDlpCommand(
        string $url,
        ?string $cookieFile,
        string $outputMp4Path,
        ?string $limitRate = null
    ): array {
        $command = [$this->ytDlpBinary];

        if ($cookieFile !== null && $cookieFile !== '') {
            $command[] = '--cookies';
            $command[] = $cookieFile;
        }

        $sourceRetryFlag = $this->resolveYtDlpSourceRetryFlag();

        array_push(
            $command,
            '--user-agent', $this->ytDlpUserAgent,
            '--no-playlist',
            '--no-progress',
            '--newline',
            '--continue',
            '--part',
            '--retries', (string) $this->ytDlpRetries,
            '--fragment-retries', (string) $this->ytDlpFragmentRetries,
            $sourceRetryFlag, (string) $this->ytDlpSourceRetries,
            '--file-access-retries', '3',
            '--socket-timeout', (string) $this->ytDlpSocketTimeout,
            '--concurrent-fragments', '4',
            '-f', 'bv*[ext=mp4]+ba[ext=m4a]/b[ext=mp4]/bv*+ba/b',
            '--merge-output-format', 'mp4'
        );

        if ($this->ytDlpNoCheckCertificate) {
            $command[] = '--no-check-certificate';
        }

        if ($limitRate !== null && $limitRate !== '') {
            $command[] = '--limit-rate';
            $command[] = $limitRate;
        }

        $command[] = '-o';
        $command[] = $outputMp4Path;
        $command[] = $url;

        return $command;
    }

    /**
     * Fallback downloader using curl (with the same Cookie & User-Agent headers) when yt-dlp
     * fails repeatedly (e.g. persistent IncompleteRead on HLS fragments).
     * If curl fetches an HLS playlist (#EXTM3U), transparently remuxes the HLS stream via ffmpeg
     * using the same session headers so the resulting MP4 passes ffprobe validation.
     *
     * @return array{probe: array<string, mixed>, method: string}
     */
    protected function downloadWithCurlFallback(
        string $url,
        ?string $cookieFile,
        string $workDir,
        string $outputMp4Path,
        ?string $limitRate,
        string $jobUuid
    ): array {
        $this->purgeStagingMediaFiles($workDir, $outputMp4Path);

        $cookieHeader = $this->buildCookieHeaderFromFile($cookieFile);
        $curlCommand = [
            $this->curlBinary,
            '--fail',
            '--location',
            '--silent',
            '--show-error',
            '--continue-at', '-',
            '--connect-timeout', (string) $this->ytDlpSocketTimeout,
            '--max-time', (string) $this->downloadTimeoutSeconds,
            '--retry', (string) $this->ytDlpRetries,
            '--retry-delay', '5',
        ];

        if ($this->ytDlpNoCheckCertificate) {
            $curlCommand[] = '--insecure';
        }

        if ($cookieHeader !== '') {
            $curlCommand[] = '-H';
            $curlCommand[] = "Cookie: {$cookieHeader}";
        }

        $curlCommand[] = '-H';
        $curlCommand[] = "User-Agent: {$this->ytDlpUserAgent}";

        if ($limitRate !== null && $limitRate !== '') {
            $curlCommand[] = '--limit-rate';
            $curlCommand[] = $limitRate;
        }

        $curlCommand[] = '-o';
        $curlCommand[] = $outputMp4Path;
        $curlCommand[] = $url;

        $attemptStart = microtime(true);
        $process = new Process($curlCommand);
        $process->setTimeout($this->downloadTimeoutSeconds);
        $process->run();

        if (!$process->isSuccessful()) {
            $detail = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new RuntimeException(
                sprintf('curl exited with code %d: %s', (int) ($process->getExitCode() ?? -1), $this->summarizeProcessOutput($detail))
            );
        }

        if (!is_file($outputMp4Path) || (filesize($outputMp4Path) ?: 0) === 0) {
            throw new RuntimeException('curl fallback produced an empty output file.');
        }

        $method = 'curl_fallback';
        $headBytes = (string) file_get_contents($outputMp4Path, false, null, 0, 128);

        // If curl downloaded an HLS manifest (#EXTM3U), remux the stream into MP4 via ffmpeg with identical headers
        if (str_starts_with(ltrim($headBytes), '#EXTM3U')) {
            Log::info('[OttDownloadService] curl fallback retrieved HLS manifest (#EXTM3U); remuxing stream via ffmpeg', [
                'job_uuid' => $jobUuid,
                'url' => $url,
            ]);

            $remuxedMp4 = $workDir . DIRECTORY_SEPARATOR . 'curl_hls_remux.mp4';
            $ffmpegCommand = [
                $this->ffmpegBinary,
                '-y',
                '-user_agent', $this->ytDlpUserAgent,
                '-reconnect', '1',
                '-reconnect_streamed', '1',
                '-reconnect_delay_max', '5',
                '-rw_timeout', (string) ($this->ytDlpSocketTimeout * 1_000_000),
            ];

            if ($cookieHeader !== '') {
                $ffmpegCommand[] = '-headers';
                $ffmpegCommand[] = "Cookie: {$cookieHeader}\r\n";
            }

            array_push(
                $ffmpegCommand,
                '-i', $url,
                '-c', 'copy',
                '-movflags', '+faststart',
                $remuxedMp4
            );

            $ffmpegProcess = new Process($ffmpegCommand);
            $ffmpegProcess->setTimeout($this->downloadTimeoutSeconds);
            $ffmpegProcess->run();

            if (!$ffmpegProcess->isSuccessful() || !is_file($remuxedMp4)) {
                $detail = trim($ffmpegProcess->getErrorOutput() ?: $ffmpegProcess->getOutput());
                throw new RuntimeException(
                    'curl fetched HLS playlist (#EXTM3U) but ffmpeg remux failed: ' . $this->summarizeProcessOutput($detail)
                );
            }

            @unlink($outputMp4Path);
            if (!@rename($remuxedMp4, $outputMp4Path)) {
                if (!@copy($remuxedMp4, $outputMp4Path)) {
                    throw new RuntimeException('Failed to finalize ffmpeg HLS remuxed MP4 from curl fallback.');
                }
                @unlink($remuxedMp4);
            }

            $method = 'curl_hls_ffmpeg_fallback';
        }

        $probe = $this->validateDownloadedFileWithFfprobe($outputMp4Path);

        Log::info('[OttDownloadService] curl fallback completed and passed ffprobe validation', [
            'job_uuid' => $jobUuid,
            'method' => $method,
            'elapsed_seconds' => round(microtime(true) - $attemptStart, 2),
            'probe' => $probe,
        ]);

        return [
            'probe' => $probe,
            'method' => $method,
        ];
    }

    /**
     * Parses a Netscape cookies.txt file (or raw Cookie header text) into a "name=value; ..." header string.
     */
    protected function buildCookieHeaderFromFile(?string $cookieFile): string
    {
        if ($cookieFile === null || $cookieFile === '' || !is_file($cookieFile)) {
            return '';
        }

        $content = (string) file_get_contents($cookieFile);
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $pairs = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if (str_starts_with($trimmed, '#HttpOnly_')) {
                $trimmed = substr($trimmed, strlen('#HttpOnly_'));
            } elseif (str_starts_with($trimmed, '#')) {
                continue;
            }

            $parts = explode("\t", $trimmed);
            if (count($parts) >= 7) {
                $name = trim($parts[5]);
                $value = trim($parts[6]);
                if ($name !== '') {
                    $pairs[$name] = "{$name}={$value}";
                }
            }
        }

        if (!empty($pairs)) {
            return implode('; ', array_values($pairs));
        }

        // Fallback for raw single-line Cookie header string
        $fallback = trim($content);
        if ($fallback !== '' && !str_starts_with($fallback, '#') && str_contains($fallback, '=')) {
            return preg_replace('/\s+/', ' ', $fallback) ?? $fallback;
        }

        return '';
    }

    /**
     * Resolves the source/extractor retry flag supported by the installed yt-dlp binary.
     * Uses --retry-sources when supported by a custom build, and falls back to the standard
     * --extractor-retries flag so upstream yt-dlp never aborts with an unknown option error.
     */
    protected function resolveYtDlpSourceRetryFlag(): string
    {
        if ($this->supportsRetrySourcesFlag === null) {
            try {
                $probe = new Process([$this->ytDlpBinary, '--help']);
                $probe->setTimeout(10);
                $probe->run();
                $helpOutput = $probe->getOutput() . "\n" . $probe->getErrorOutput();
                $this->supportsRetrySourcesFlag = str_contains($helpOutput, '--retry-sources');
            } catch (Throwable) {
                $this->supportsRetrySourcesFlag = false;
            }
        }

        return $this->supportsRetrySourcesFlag ? '--retry-sources' : '--extractor-retries';
    }

    /**
     * Prepares a Netscape cookie file from an array of cookie objects, existing file path, or raw text.
     *
     * @param  array<int, array<string, mixed>>|string  $cookies
     * @return array{path: ?string, temporary: bool}
     */
    protected function prepareCookieFile(array|string $cookies, string $workDir): array
    {
        if (is_string($cookies)) {
            $trimmed = trim($cookies);
            if ($trimmed === '') {
                return ['path' => null, 'temporary' => false];
            }

            if (is_file($trimmed)) {
                return ['path' => $trimmed, 'temporary' => false];
            }

            $tempCookiePath = $workDir . DIRECTORY_SEPARATOR . 'session_cookies.txt';

            // Support JSON cookie payload passed as string
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $normalized = $this->extractCookiesArray($decoded);
                if (!empty($normalized)) {
                    $this->writeNetscapeCookieFile($normalized, $tempCookiePath);
                    return ['path' => $tempCookiePath, 'temporary' => true];
                }
            }

            // Otherwise treat as raw Netscape cookie text
            if (file_put_contents($tempCookiePath, $trimmed . "\n") === false) {
                throw new RuntimeException("Unable to write temporary cookie file: {$tempCookiePath}");
            }
            @chmod($tempCookiePath, 0600);

            return ['path' => $tempCookiePath, 'temporary' => true];
        }

        if (empty($cookies)) {
            return ['path' => null, 'temporary' => false];
        }

        $tempCookiePath = $workDir . DIRECTORY_SEPARATOR . 'session_cookies.txt';
        $this->writeNetscapeCookieFile($cookies, $tempCookiePath);

        return ['path' => $tempCookiePath, 'temporary' => true];
    }

    /**
     * Captures partial stream files (.part / fragments) generated prior to an IncompleteRead interruption.
     *
     * @return array{total_bytes: int, files: array<int, string>}
     */
    protected function capturePartialStreamState(string $workDir, string $stagingMp4): array
    {
        $files = [];
        $totalBytes = 0;

        $candidates = glob($workDir . DIRECTORY_SEPARATOR . '*') ?: [];
        foreach ($candidates as $path) {
            if (!is_file($path)) {
                continue;
            }
            $base = basename($path);
            if ($base === 'session_cookies.txt') {
                continue;
            }
            if (
                $path === $stagingMp4
                || str_contains($base, '.part')
                || str_ends_with($base, '.ytdl')
                || str_ends_with($base, '.mp4')
                || str_ends_with($base, '.m4a')
                || str_ends_with($base, '.ts')
            ) {
                $size = filesize($path) ?: 0;
                $totalBytes += (int) $size;
                $files[] = "{$base} ({$size} B)";
            }
        }

        return [
            'total_bytes' => $totalBytes,
            'files' => $files,
        ];
    }

    /**
     * Removes corrupt staging media and partial files when a clean restart is required.
     */
    protected function purgeStagingMediaFiles(string $workDir, string $stagingMp4): void
    {
        $candidates = glob($workDir . DIRECTORY_SEPARATOR . '*') ?: [];
        foreach ($candidates as $path) {
            if (!is_file($path) || basename($path) === 'session_cookies.txt') {
                continue;
            }
            if ($path === $stagingMp4 || str_contains(basename($path), 'stream_source')) {
                @unlink($path);
            }
        }
    }

    /**
     * Detects IncompleteRead / partial-transfer exceptions emitted by yt-dlp or HTTP transport layers.
     */
    protected function isIncompleteReadError(string $errorText): bool
    {
        $lower = strtolower($errorText);
        $markers = [
            'incompleteread',
            'incomplete read',
            'chunkedencodingerror',
            'connection broken',
            'prematurely',
            'unexpected eof',
            'bytes remaining',
            'did not get any data blocks',
            'unable to read data',
        ];

        foreach ($markers as $marker) {
            if (str_contains($lower, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detects transient network errors eligible for automatic retry with exponential backoff.
     */
    protected function isRetryableNetworkError(string $errorText): bool
    {
        $lower = strtolower($errorText);
        $markers = [
            'connectionerror',
            'connection reset',
            'connection refused',
            'connection aborted',
            'remotedisconnected',
            'read timed out',
            'timed out',
            'timeouterror',
            'timeout',
            'temporarily unavailable',
            'temporary failure in name resolution',
            'network is unreachable',
            'broken pipe',
            'reset by peer',
            'ssl',
            'tls',
            'http error 429',
            'http error 500',
            'http error 502',
            'http error 503',
            'http error 504',
            'unable to download webpage',
            'fragment not found',
            'giving up after',
            'socket',
        ];

        foreach ($markers as $marker) {
            if (str_contains($lower, $marker)) {
                return true;
            }
        }

        return false;
    }

    protected function isRangeNotSatisfiableError(string $errorText): bool
    {
        $lower = strtolower($errorText);

        return str_contains($lower, 'http error 416') || str_contains($lower, 'requested range not satisfiable');
    }

    /**
     * Waits using exponential backoff with random jitter before the next retry attempt.
     */
    protected function sleepWithExponentialBackoff(int $attempt, string $jobUuid, string $reason): void
    {
        $jitterSeconds = random_int(250, 1500) / 1000;
        $delaySeconds = ($this->retryBaseDelaySeconds * (2 ** max(0, $attempt - 1))) + $jitterSeconds;

        Log::warning('[OttDownloadService] Backing off before retry', [
            'job_uuid' => $jobUuid,
            'reason' => $reason,
            'failed_attempt' => $attempt,
            'next_attempt' => $attempt + 1,
            'delay_seconds' => round($delaySeconds, 2),
        ]);

        usleep((int) round($delaySeconds * 1_000_000));
    }

    /**
     * Moves a validated MP4 file atomically into its final destination (supporting cross-filesystem mounts).
     */
    protected function moveValidatedFileToDestination(string $sourceFile, string $destinationFile): void
    {
        $destDir = dirname($destinationFile);
        if (!is_dir($destDir) && !mkdir($destDir, 0775, true) && !is_dir($destDir)) {
            throw new RuntimeException("Unable to create destination directory: {$destDir}");
        }

        $stagingTarget = $destDir . DIRECTORY_SEPARATOR . '.tmp_' . basename($destinationFile) . '_' . Str::random(6);

        if (!@rename($sourceFile, $stagingTarget)) {
            if (!@copy($sourceFile, $stagingTarget)) {
                throw new RuntimeException("Failed to stage validated media file to {$stagingTarget}");
            }
            @unlink($sourceFile);
        }

        if (is_file($destinationFile)) {
            @unlink($destinationFile);
        }

        if (!@rename($stagingTarget, $destinationFile)) {
            @unlink($stagingTarget);
            throw new RuntimeException("Failed to move validated media file into final path: {$destinationFile}");
        }
    }

    protected function buildDefaultDownloadPath(string $url, string $jobUuid): string
    {
        $pathPart = (string) parse_url($url, PHP_URL_PATH);
        $baseName = pathinfo($pathPart, PATHINFO_FILENAME);
        $slug = $this->sanitizeDirectoryName($baseName !== '' ? $baseName : 'stream-' . substr($jobUuid, 0, 8));

        return $this->mediaStorageRoot
            . DIRECTORY_SEPARATOR
            . 'downloads'
            . DIRECTORY_SEPARATOR
            . $slug . '_' . substr($jobUuid, 0, 8) . '.mp4';
    }

    protected function summarizeProcessOutput(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $output) ?: [])));
        $tail = array_slice($lines, -6);

        return implode(' | ', $tail);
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
        $command = [
            $this->ytDlpBinary,
            '--cookies', $cookieFile,
            '--user-agent', $this->ytDlpUserAgent,
            '--no-playlist',
            '--retries', (string) $this->ytDlpRetries,
            '--socket-timeout', (string) $this->ytDlpSocketTimeout,
        ];

        if ($this->ytDlpNoCheckCertificate) {
            $command[] = '--no-check-certificate';
        }

        array_push(
            $command,
            '--print', '%(title)s',
            '--skip-download',
            $url
        );

        $process = new Process($command);
        $process->setTimeout($this->ytDlpSocketTimeout);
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
     * Backwards-compatible wrapper that delegates resilient extraction to downloadRemoteStream().
     */
    protected function downloadStreamWithYtDlp(string $url, string $cookieFile, string $outputMp4Path): void
    {
        $this->downloadRemoteStream($url, $cookieFile, $outputMp4Path);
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
     * Validates generated HLS playlists (.m3u8) and non-empty transport segments (.ts)
     * before publishing into the public catalog.
     */
    protected function validateHlsDirectory(string $hlsDir, bool $multiBitrate): void
    {
        if ($multiBitrate) {
            $master = $hlsDir . DIRECTORY_SEPARATOR . 'master.m3u8';
            if (!is_file($master) || filesize($master) === 0) {
                throw new RuntimeException("HLS validation failed: missing or empty master playlist '{$master}'.");
            }
            $masterContent = (string) file_get_contents($master);
            if (!str_contains($masterContent, '#EXTM3U') || !str_contains($masterContent, '#EXT-X-STREAM-INF')) {
                throw new RuntimeException("HLS validation failed: malformed master playlist '{$master}'.");
            }

            foreach (['v0', 'v1', 'v2'] as $variant) {
                $this->validateVariantPlaylist($hlsDir . DIRECTORY_SEPARATOR . $variant . DIRECTORY_SEPARATOR . 'index.m3u8');
            }

            return;
        }

        $this->validateVariantPlaylist($hlsDir . DIRECTORY_SEPARATOR . 'index.m3u8');
    }

    /**
     * Validates an individual HLS variant playlist and all referenced .ts segments.
     */
    protected function validateVariantPlaylist(string $playlistPath): void
    {
        if (!is_file($playlistPath) || filesize($playlistPath) === 0) {
            throw new RuntimeException("HLS validation failed: missing or empty playlist '{$playlistPath}'.");
        }

        $content = (string) file_get_contents($playlistPath);
        if (!str_contains($content, '#EXTM3U') || !str_contains($content, '#EXT-X-ENDLIST')) {
            throw new RuntimeException("HLS validation failed: incomplete playlist (missing #EXTM3U/#EXT-X-ENDLIST) in '{$playlistPath}'.");
        }

        $baseDir = dirname($playlistPath);
        $segmentCount = 0;
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $segPath = $baseDir . DIRECTORY_SEPARATOR . $trimmed;
            if (!is_file($segPath) || (filesize($segPath) ?: 0) === 0) {
                throw new RuntimeException("HLS validation failed: missing or empty segment '{$segPath}'.");
            }
            $segmentCount++;
        }

        if ($segmentCount < 1) {
            throw new RuntimeException("HLS validation failed: zero segments referenced in '{$playlistPath}'.");
        }
    }

    /**
     * Moves generated HLS files into /var/www/html/storage/media/{title}/ atomically,
     * with backup/rollback protection and support for cross-filesystem Docker volume mounts.
     */
    protected function publishToLocalHlsStorage(string $sourceHlsDir, string $safeTitleSlug): string
    {
        if (!is_dir($this->mediaStorageRoot) && !mkdir($this->mediaStorageRoot, 0775, true) && !is_dir($this->mediaStorageRoot)) {
            throw new RuntimeException("Unable to initialize Local HLS Storage root: {$this->mediaStorageRoot}");
        }

        $targetDir = $this->mediaStorageRoot . DIRECTORY_SEPARATOR . $safeTitleSlug;
        $suffix = Str::random(6);
        $stagingDir = $this->mediaStorageRoot . DIRECTORY_SEPARATOR . '.staging_' . $safeTitleSlug . '_' . $suffix;
        $backupDir = $this->mediaStorageRoot . DIRECTORY_SEPARATOR . '.backup_' . $safeTitleSlug . '_' . $suffix;

        // Copy into same-filesystem staging directory first so final rename is atomic
        if (!File::copyDirectory($sourceHlsDir, $stagingDir)) {
            File::deleteDirectory($stagingDir);
            throw new RuntimeException("Failed to stage HLS assets into Local HLS Storage: {$stagingDir}");
        }

        $movedExistingToBackup = false;
        try {
            if (is_dir($targetDir)) {
                if (@rename($targetDir, $backupDir)) {
                    $movedExistingToBackup = true;
                } else {
                    File::deleteDirectory($targetDir);
                }
            }

            if (!@rename($stagingDir, $targetDir)) {
                // Fallback if rename is restricted by bind-mount permissions
                if (!File::copyDirectory($stagingDir, $targetDir)) {
                    throw new RuntimeException("Failed to publish HLS directory to {$targetDir}");
                }
                File::deleteDirectory($stagingDir);
            }

            if ($movedExistingToBackup && is_dir($backupDir)) {
                File::deleteDirectory($backupDir);
            }
        } catch (Throwable $e) {
            if (is_dir($stagingDir)) {
                File::deleteDirectory($stagingDir);
            }
            if ($movedExistingToBackup && is_dir($backupDir) && !is_dir($targetDir)) {
                @rename($backupDir, $targetDir);
            }
            throw $e;
        }

        return $targetDir;
    }

    protected function validateUrl(string $url): void
    {
        $parsed = parse_url($url);
        if (
            !filter_var($url, FILTER_VALIDATE_URL)
            || !isset($parsed['scheme'])
            || !in_array(strtolower($parsed['scheme']), ['http', 'https'], true)
        ) {
            throw new RuntimeException('Invalid Remote Media Source URL. Only HTTP(S) URLs are allowed.');
        }
    }

    protected function validateInputs(string $url, string $sessionId): void
    {
        $this->validateUrl($url);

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

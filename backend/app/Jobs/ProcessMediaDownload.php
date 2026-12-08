<?php

namespace App\Jobs;

use App\Models\DownloadJob;
use App\Models\Title;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class ProcessMediaDownload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Tiempo máximo de ejecución del Job en segundos (2 horas).
     */
    public int $timeout = 7200;

    /**
     * Número máximo de reintentos si ocurre un error.
     */
    public int $tries = 3;

    /**
     * Segundos de espera antes de reintentar un Job fallido.
     */
    public int $backoff = 60;

    private const POLL_INTERVAL_SECONDS = 2;
    private const DOWNLOAD_MAX_WAIT_SECONDS = 3600;
    private const CONVERSION_TIMEOUT_SECONDS = 3600;

    private string $downloadDir = '/var/www/temp_downloads';

    /**
     * Crea una nueva instancia del Job.
     *
     * @param string     $url     URL del video obtenida desde OTTSync.
     * @param int|string $titleId ID del título en la base de datos.
     */
    public function __construct(
        public string $url,
        public int|string $titleId,
    ) {
        $this->downloadDir = '/var/www/temp_downloads';
    }

    /**
     * Ejecuta el flujo completo:
     * 1) Registrar/actualizar DownloadJob en estado DOWNLOADING.
     * 2) Descargar video en segundo plano con downloader.py usando Process::start().
     * 3) Convertir MP4 a HLS con converter.py en media/movies/<titleId>/.
     * 4) Actualizar DownloadJob a READY guardando local_path y hls_path.
     */
    public function handle(): void
    {
        $titleIdInt = (int) $this->titleId;
        $safeTitleId = $this->sanitizeTitleId((string) $this->titleId);
        $workingDir = $this->resolveWorkingDirectory();
        $pythonBin = $this->resolvePythonBinary($workingDir);

        // 1. Buscar o crear el registro DownloadJob con estado DOWNLOADING
        $title = Title::find($titleIdInt);

        $downloadJob = DownloadJob::updateOrCreate(
            [
                'title_id' => $titleIdInt,
                'download_url' => $this->url,
            ],
            [
                'title' => $title?->name,
                'provider' => 'ottsync',
                'status' => DownloadJob::STATUS_DOWNLOADING,
                'progress' => 0.0,
                'local_path' => null,
                'hls_path' => null,
                'bytes_downloaded' => 0,
                'total_bytes' => null,
                'error_message' => null,
                'started_at' => now(),
                'completed_at' => null,
            ]
        );

        Log::info('ProcessMediaDownload: Iniciando descarga y conversión multimedia.', [
            'download_job_id' => $downloadJob->id,
            'title_id' => $titleIdInt,
            'url' => $this->url,
            'working_dir' => $workingDir,
            'python' => $pythonBin,
        ]);

        try {
            // 2. Verificar existencia de scripts Python
            $downloaderScript = $workingDir . DIRECTORY_SEPARATOR . 'downloader.py';
            $converterScript = $workingDir . DIRECTORY_SEPARATOR . 'converter.py';

            if (!File::exists($downloaderScript)) {
                throw new RuntimeException("No se encontró el script downloader.py en: {$workingDir}");
            }
            if (!File::exists($converterScript)) {
                throw new RuntimeException("No se encontró el script converter.py en: {$workingDir}");
            }

            // 3. Ejecutar python downloader.py <url> <titleId> en segundo plano con Process::start()
            $downloadProcess = Process::path($workingDir)
                ->timeout(self::DOWNLOAD_MAX_WAIT_SECONDS)
                ->start([$pythonBin, 'downloader.py', $this->url, (string) $this->titleId]);

            // 4. Esperar a que termine la descarga monitoreando el directorio de descargas
            $startedAt = time();
            $lastReportedBytes = 0;

            while ($downloadProcess->running()) {
                if ((time() - $startedAt) > self::DOWNLOAD_MAX_WAIT_SECONDS) {
                    throw new RuntimeException(
                        "Tiempo de espera agotado descargando el título #{$titleIdInt}."
                    );
                }

                // Actualizar bytes_downloaded en vivo si el archivo .part está creciendo
                $partialBytes = $this->measureTempDownloadBytes($safeTitleId);
                if ($partialBytes > $lastReportedBytes) {
                    $lastReportedBytes = $partialBytes;
                    $downloadJob->update([
                        'bytes_downloaded' => $partialBytes,
                    ]);
                }

                sleep(self::POLL_INTERVAL_SECONDS);
            }

            $downloadResult = $downloadProcess->wait();
            if ($downloadResult->failed()) {
                $errorDetail = trim($downloadResult->errorOutput() ?: $downloadResult->output());
                throw new RuntimeException(
                    "downloader.py falló con código {$downloadResult->exitCode()}: {$errorDetail}"
                );
            }

            Log::info("DEBUG_START: Buscando en " . $this->downloadDir);
            $files = glob($this->downloadDir . "/*");
            Log::info("DEBUG_FILES: " . json_encode($files));

            // Verificar que el archivo descargado exista en el directorio de descargas
            $downloadedFile = $this->findDownloadedFile($safeTitleId);
            if ($downloadedFile === null || !File::exists($downloadedFile) || File::size($downloadedFile) === 0) {
                throw new RuntimeException(
                    "La descarga finalizó pero no se encontró un archivo válido en {$this->downloadDir} para el título #{$titleIdInt}."
                );
            }

            $fileSize = (int) File::size($downloadedFile);
            $relativeInputFile = rtrim($this->downloadDir, '/\\') . '/' . basename($downloadedFile);
            $relativeOutputDir = "media/movies/{$safeTitleId}/";

            $downloadJob->update([
                'status' => DownloadJob::STATUS_PROCESSING,
                'local_path' => $relativeInputFile,
                'bytes_downloaded' => $fileSize,
                'total_bytes' => $fileSize,
                'progress' => 50.0,
            ]);

            Log::info('ProcessMediaDownload: Descarga completada; iniciando conversión HLS.', [
                'download_job_id' => $downloadJob->id,
                'title_id' => $titleIdInt,
                'local_path' => $relativeInputFile,
                'size_bytes' => $fileSize,
            ]);

            // 5. Ejecutar python converter.py <ruta_archivo_mp4> media/movies/<titleId>/
            $convertResult = Process::path($workingDir)
                ->timeout(self::CONVERSION_TIMEOUT_SECONDS)
                ->run([$pythonBin, 'converter.py', $relativeInputFile, $relativeOutputDir]);

            if ($convertResult->failed()) {
                $errorDetail = trim($convertResult->errorOutput() ?: $convertResult->output());
                throw new RuntimeException(
                    "converter.py falló con código {$convertResult->exitCode()}: {$errorDetail}"
                );
            }

            // Validar que el manifiesto index.m3u8 se haya generado correctamente
            $hlsOutputFullDir = $workingDir
                . DIRECTORY_SEPARATOR . 'media'
                . DIRECTORY_SEPARATOR . 'movies'
                . DIRECTORY_SEPARATOR . $safeTitleId;
            $hlsManifestFullPath = $hlsOutputFullDir . DIRECTORY_SEPARATOR . 'index.m3u8';

            if (!File::exists($hlsManifestFullPath) || File::size($hlsManifestFullPath) === 0) {
                throw new RuntimeException(
                    "La conversión terminó sin generar un index.m3u8 válido en {$relativeOutputDir}."
                );
            }

            $hlsRelativePath = "media/movies/{$safeTitleId}/index.m3u8";
            $segmentsCount = count(glob($hlsOutputFullDir . DIRECTORY_SEPARATOR . '*.ts') ?: []);

            // 6. Actualizar el DownloadJob a READY guardando local_path y hls_path
            $downloadJob->update([
                'status' => DownloadJob::STATUS_READY,
                'progress' => 100.0,
                'local_path' => $relativeInputFile,
                'hls_path' => $hlsRelativePath,
                'bytes_downloaded' => $fileSize,
                'total_bytes' => $fileSize,
                'segments_ready' => $segmentsCount,
                'can_play_progressive' => true,
                'error_message' => null,
                'completed_at' => now(),
            ]);

            // Actualizar las rutas locales en el modelo Title
            $this->markTitleAsReady($title, $hlsRelativePath);

            // Limpiar el archivo temporal .mp4 una vez confirmada la salida HLS
            if (File::exists($downloadedFile)) {
                File::delete($downloadedFile);
            }

            Log::info('ProcessMediaDownload: Procesamiento HLS completado y DownloadJob marcado como READY.', [
                'download_job_id' => $downloadJob->id,
                'title_id' => $titleIdInt,
                'local_path' => $relativeInputFile,
                'hls_path' => $hlsRelativePath,
                'segments_ready' => $segmentsCount,
            ]);
        } catch (Throwable $e) {
            Log::error('ProcessMediaDownload: Error durante el procesamiento multimedia.', [
                'download_job_id' => $downloadJob->id,
                'title_id' => $titleIdInt,
                'url' => $this->url,
                'error' => $e->getMessage(),
            ]);

            $downloadJob->update([
                'status' => DownloadJob::STATUS_ERROR,
                'error_message' => mb_substr($e->getMessage(), 0, 65000),
            ]);

            throw $e;
        }
    }

    /**
     * Se ejecuta cuando el Job agota todos sus intentos y falla definitivamente.
     */
    public function failed(?Throwable $exception): void
    {
        $titleIdInt = (int) $this->titleId;

        Log::error('ProcessMediaDownload: El Job falló definitivamente.', [
            'title_id' => $titleIdInt,
            'url' => $this->url,
            'error' => $exception?->getMessage(),
        ]);

        DownloadJob::query()
            ->where('title_id', $titleIdInt)
            ->where('download_url', $this->url)
            ->latest('id')
            ->first()
            ?->update([
                'status' => DownloadJob::STATUS_ERROR,
                'error_message' => mb_substr($exception?->getMessage() ?? 'Error desconocido en la cola.', 0, 65000),
            ]);
    }

    /**
     * Resuelve el directorio raíz donde residen downloader.py, converter.py, temp_downloads/ y media/.
     */
    private function resolveWorkingDirectory(): string
    {
        if (File::exists(base_path('downloader.py'))) {
            return base_path();
        }

        return dirname(base_path());
    }

    /**
     * Detecta el binario de Python configurado o del entorno virtual local (.venv).
     */
    private function resolvePythonBinary(string $workingDir): string
    {
        $configured = config('flixgrab.python_binary') ?: env('PYTHON_BINARY');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $venvCandidates = [
            $workingDir . DIRECTORY_SEPARATOR . '.venv' . DIRECTORY_SEPARATOR . 'Scripts' . DIRECTORY_SEPARATOR . 'python.exe',
            $workingDir . DIRECTORY_SEPARATOR . '.venv' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'python',
        ];

        foreach ($venvCandidates as $candidate) {
            if (File::exists($candidate)) {
                return $candidate;
            }
        }

        return PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3';
    }

    /**
     * Aplica la misma sanitización de title_id que downloader.py.
     */
    private function sanitizeTitleId(string $titleId): string
    {
        $cleaned = preg_replace('/[^a-zA-Z0-9._-]/', '_', trim($titleId)) ?? '';
        $cleaned = trim($cleaned, '._');

        if ($cleaned === '') {
            throw new RuntimeException("El titleId proporcionado no es válido: '{$titleId}'.");
        }

        return $cleaned;
    }

    /**
     * Mide los bytes descargados actualmente (archivo temporal .part o final) en el directorio de descargas.
     */
    private function measureTempDownloadBytes(string $safeTitleId): int
    {
        $tempDir = rtrim($this->downloadDir, '/\\');
        if (!File::isDirectory($tempDir)) {
            return 0;
        }

        $matches = array_merge([$tempDir . DIRECTORY_SEPARATOR . $safeTitleId], glob($tempDir . DIRECTORY_SEPARATOR . "{$safeTitleId}.*") ?: []);
        $maxSize = 0;

        foreach ($matches as $file) {
            if (is_file($file)) {
                clearstatcache(true, $file);
                $size = (int) @filesize($file);
                if ($size > $maxSize) {
                    $maxSize = $size;
                }
            }
        }

        return $maxSize;
    }

    /**
     * Busca el archivo final descargado por downloader.py dentro del directorio de descargas.
     */
    private function findDownloadedFile(string $safeTitleId): ?string
    {
        $tempDir = rtrim($this->downloadDir, '/\\');
        $extensions = ['mp4', 'mkv', 'webm', 'mov', 'ts', 'avi', 'bin'];

        // Si el titleId ya trae extensión soportada
        $directPath = $tempDir . DIRECTORY_SEPARATOR . $safeTitleId;
        if (File::isFile($directPath)) {
            return $directPath;
        }

        foreach ($extensions as $ext) {
            $candidate = $tempDir . DIRECTORY_SEPARATOR . "{$safeTitleId}.{$ext}";
            if (File::isFile($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Actualiza las rutas de streaming local en el modelo Title cuando la conversión HLS termina.
     */
    private function markTitleAsReady(?Title $title, string $hlsRelativePath): void
    {
        if (!$title) {
            Log::warning("ProcessMediaDownload: No se encontró el Title #{$this->titleId} para actualizar su ruta HLS.");
            return;
        }

        $attributes = [
            'stream_path' => $hlsRelativePath,
            'file_path' => $hlsRelativePath,
            'source_type' => 'local',
        ];

        if (Schema::hasColumn('titles', 'status')) {
            $attributes['status'] = DownloadJob::STATUS_READY;
        }

        $title->forceFill($attributes)->save();
    }
}

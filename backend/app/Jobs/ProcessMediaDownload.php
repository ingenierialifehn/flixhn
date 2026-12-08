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

    private const CONVERSION_TIMEOUT_SECONDS = 3600;
    private const YT_DLP_BINARY = '/home/server01/yt-dlp-bin';
    private const YT_DLP_COOKIES = '/home/server01/cookies.txt';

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
     * 2) Descargar video directamente con el binario yt-dlp hacia /var/www/temp_downloads/video_<titleId>.mp4.
     * 3) Verificar que el archivo descargado exista y no esté vacío.
     * 4) Convertir MP4 a HLS con converter.py en media/movies/<titleId>/.
     * 5) Actualizar DownloadJob a READY guardando local_path y hls_path.
     */
    public function handle(): void
    {
        $titleIdInt = (int) $this->titleId;
        $safeTitleId = $this->sanitizeTitleId((string) $this->titleId);
        $workingDir = $this->resolveWorkingDirectory();
        $pythonBin = $this->resolvePythonBinary($workingDir);
        $outputFile = rtrim($this->downloadDir, '/\\') . "/video_{$safeTitleId}.mp4";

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

        Log::info('ProcessMediaDownload: Iniciando descarga con yt-dlp y conversión multimedia.', [
            'download_job_id' => $downloadJob->id,
            'title_id' => $titleIdInt,
            'url' => $this->url,
            'yt_dlp_binary' => self::YT_DLP_BINARY,
            'output_file' => $outputFile,
            'working_dir' => $workingDir,
            'python' => $pythonBin,
        ]);

        try {
            // 2. Verificar binario yt-dlp, archivo de cookies, directorio de descargas y converter.py
            if (!File::exists(self::YT_DLP_BINARY)) {
                throw new RuntimeException('No se encontró el binario yt-dlp en: ' . self::YT_DLP_BINARY);
            }

            if (!File::exists(self::YT_DLP_COOKIES)) {
                throw new RuntimeException('No se encontró el archivo de cookies en: ' . self::YT_DLP_COOKIES);
            }

            $converterScript = $workingDir . DIRECTORY_SEPARATOR . 'converter.py';
            if (!File::exists($converterScript)) {
                throw new RuntimeException("No se encontró el script converter.py en: {$workingDir}");
            }

            if (!File::isDirectory($this->downloadDir)) {
                File::makeDirectory($this->downloadDir, 0775, true);
            }

            // 3. Ejecutar el binario yt-dlp directamente con exec()
            $command = sprintf(
                '%s --cookies %s -f %s --no-playlist --restrict-filenames -o %s %s 2>&1',
                escapeshellarg(self::YT_DLP_BINARY),
                escapeshellarg(self::YT_DLP_COOKIES),
                escapeshellarg('bestvideo+bestaudio/best'),
                escapeshellarg($outputFile),
                escapeshellarg($this->url)
            );

            $outputLines = [];
            $exitCode = 0;

            exec($command, $outputLines, $exitCode);

            $commandOutput = trim(implode("\n", $outputLines));

            if ($exitCode !== 0) {
                $errorTail = trim(implode("\n", array_slice($outputLines, -15)));
                throw new RuntimeException(
                    "yt-dlp falló con código {$exitCode}: " . ($errorTail !== '' ? $errorTail : 'Sin salida.')
                );
            }

            // 4. Verificar que el archivo de salida se creó correctamente
            clearstatcache(true, $outputFile);
            if (!File::exists($outputFile) || File::size($outputFile) === 0) {
                $errorTail = trim(implode("\n", array_slice($outputLines, -15)));
                throw new RuntimeException(
                    "La descarga con yt-dlp finalizó pero no se encontró un archivo válido en {$outputFile} para el título #{$titleIdInt}."
                    . ($errorTail !== '' ? " Salida: {$errorTail}" : '')
                );
            }

            $fileSize = (int) File::size($outputFile);
            $relativeOutputDir = "media/movies/{$safeTitleId}/";

            $downloadJob->update([
                'status' => DownloadJob::STATUS_PROCESSING,
                'local_path' => $outputFile,
                'bytes_downloaded' => $fileSize,
                'total_bytes' => $fileSize,
                'progress' => 50.0,
            ]);

            Log::info('ProcessMediaDownload: Descarga con yt-dlp completada; iniciando conversión HLS.', [
                'download_job_id' => $downloadJob->id,
                'title_id' => $titleIdInt,
                'local_path' => $outputFile,
                'size_bytes' => $fileSize,
                'yt_dlp_output' => mb_substr($commandOutput, -1000),
            ]);

            // 5. Ejecutar python converter.py <ruta_archivo_mp4> media/movies/<titleId>/
            $convertResult = Process::path($workingDir)
                ->timeout(self::CONVERSION_TIMEOUT_SECONDS)
                ->run([$pythonBin, 'converter.py', $outputFile, $relativeOutputDir]);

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
                'local_path' => $outputFile,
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
            if (File::exists($outputFile)) {
                File::delete($outputFile);
            }

            Log::info('ProcessMediaDownload: Procesamiento HLS completado y DownloadJob marcado como READY.', [
                'download_job_id' => $downloadJob->id,
                'title_id' => $titleIdInt,
                'local_path' => $outputFile,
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
     * Resuelve el directorio raíz donde residen converter.py y media/.
     */
    private function resolveWorkingDirectory(): string
    {
        if (File::exists(base_path('converter.py'))) {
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
     * Sanitiza el titleId para construir nombres de archivo y directorios seguros.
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

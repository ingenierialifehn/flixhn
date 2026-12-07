<?php

namespace App\Jobs;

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

    /**
     * Crea una nueva instancia del Job.
     *
     * @param string     $url     URL del video obtenida desde OTTSync.
     * @param int|string $titleId ID del título en la base de datos.
     */
    public function __construct(
        public string $url,
        public int|string $titleId,
    ) {}

    /**
     * Ejecuta el flujo completo: descarga (downloader.py) -> conversión HLS (converter.py) -> actualización en BD.
     */
    public function handle(): void
    {
        $safeTitleId = $this->sanitizeTitleId((string) $this->titleId);
        $workingDir = $this->resolveWorkingDirectory();
        $pythonBin = $this->resolvePythonBinary($workingDir);

        Log::info('ProcessMediaDownload: Iniciando procesamiento multimedia.', [
            'title_id' => $this->titleId,
            'url' => $this->url,
            'working_dir' => $workingDir,
            'python' => $pythonBin,
        ]);

        try {
            $this->updateTitleStatus('DOWNLOADING');

            // 1. Verificar existencia de scripts Python
            $downloaderScript = $workingDir . DIRECTORY_SEPARATOR . 'downloader.py';
            $converterScript = $workingDir . DIRECTORY_SEPARATOR . 'converter.py';

            if (!File::exists($downloaderScript)) {
                throw new RuntimeException("No se encontró el script downloader.py en: {$workingDir}");
            }
            if (!File::exists($converterScript)) {
                throw new RuntimeException("No se encontró el script converter.py en: {$workingDir}");
            }

            // 2. Ejecutar python downloader.py <url> <titleId> en segundo plano con Process::start()
            $downloadProcess = Process::path($workingDir)
                ->timeout(self::DOWNLOAD_MAX_WAIT_SECONDS)
                ->start([$pythonBin, 'downloader.py', $this->url, (string) $this->titleId]);

            // 3. Bucle de espera mientras el proceso de descarga está en ejecución
            $startedAt = time();
            while ($downloadProcess->running()) {
                if ((time() - $startedAt) > self::DOWNLOAD_MAX_WAIT_SECONDS) {
                    throw new RuntimeException(
                        "Tiempo de espera agotado descargando el título #{$this->titleId}."
                    );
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

            // Verificar que el archivo descargado exista en temp_downloads/
            $downloadedFile = $this->findDownloadedFile($workingDir, $safeTitleId);
            if ($downloadedFile === null || !File::exists($downloadedFile) || File::size($downloadedFile) === 0) {
                throw new RuntimeException(
                    "La descarga finalizó pero no se encontró un archivo válido en temp_downloads/ para el título #{$this->titleId}."
                );
            }

            Log::info('ProcessMediaDownload: Descarga completada.', [
                'title_id' => $this->titleId,
                'file' => $downloadedFile,
                'size_bytes' => File::size($downloadedFile),
            ]);

            $this->updateTitleStatus('CONVERTING');

            // 4. Ejecutar python converter.py <ruta_archivo_mp4> media/movies/<titleId>/
            $relativeInputFile = 'temp_downloads/' . basename($downloadedFile);
            $relativeOutputDir = "media/movies/{$safeTitleId}/";

            $convertResult = Process::path($workingDir)
                ->timeout(self::CONVERSION_TIMEOUT_SECONDS)
                ->run([$pythonBin, 'converter.py', $relativeInputFile, $relativeOutputDir]);

            if ($convertResult->failed()) {
                $errorDetail = trim($convertResult->errorOutput() ?: $convertResult->output());
                throw new RuntimeException(
                    "converter.py falló con código {$convertResult->exitCode()}: {$errorDetail}"
                );
            }

            // Validar que el manifiesto HLS se haya generado correctamente
            $hlsManifestFullPath = $workingDir
                . DIRECTORY_SEPARATOR . 'media'
                . DIRECTORY_SEPARATOR . 'movies'
                . DIRECTORY_SEPARATOR . $safeTitleId
                . DIRECTORY_SEPARATOR . 'index.m3u8';

            if (!File::exists($hlsManifestFullPath) || File::size($hlsManifestFullPath) === 0) {
                throw new RuntimeException(
                    "La conversión terminó sin generar un index.m3u8 válido en {$relativeOutputDir}."
                );
            }

            // 5. Actualizar el estado y rutas del título en la base de datos a READY / LOCAL
            $hlsRelativePath = "media/movies/{$safeTitleId}/index.m3u8";
            $this->markTitleAsReady($hlsRelativePath);

            // 6. Limpiar el archivo temporal de temp_downloads/ una vez convertido
            if (File::exists($downloadedFile)) {
                File::delete($downloadedFile);
            }

            Log::info('ProcessMediaDownload: Procesamiento HLS completado y título marcado como READY.', [
                'title_id' => $this->titleId,
                'hls_path' => $hlsRelativePath,
            ]);
        } catch (Throwable $e) {
            Log::error('ProcessMediaDownload: Error durante el procesamiento multimedia.', [
                'title_id' => $this->titleId,
                'url' => $this->url,
                'error' => $e->getMessage(),
            ]);

            $this->updateTitleStatus('FAILED');

            // Re-lanzar la excepción para que la cola gestione los reintentos / failed_jobs
            throw $e;
        }
    }

    /**
     * Se ejecuta cuando el Job agota todos sus intentos y falla definitivamente.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('ProcessMediaDownload: Job falló definitivamente.', [
            'title_id' => $this->titleId,
            'url' => $this->url,
            'error' => $exception?->getMessage(),
        ]);

        $this->updateTitleStatus('FAILED');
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
        $configured = env('PYTHON_BINARY');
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
     * Busca el archivo descargado por downloader.py dentro de temp_downloads/.
     */
    private function findDownloadedFile(string $workingDir, string $safeTitleId): ?string
    {
        $tempDir = $workingDir . DIRECTORY_SEPARATOR . 'temp_downloads';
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
     * Marca el título en la base de datos como READY / local y registra la ruta HLS.
     */
    private function markTitleAsReady(string $hlsRelativePath): void
    {
        $title = Title::find($this->titleId);
        if (!$title) {
            Log::warning("ProcessMediaDownload: No se encontró el Title #{$this->titleId} para actualizar su estado.");
            return;
        }

        $attributes = [
            'stream_path' => $hlsRelativePath,
            'file_path' => $hlsRelativePath,
            'source_type' => 'local',
        ];

        if (Schema::hasColumn('titles', 'status')) {
            $attributes['status'] = 'READY';
        }

        $title->forceFill($attributes)->save();
    }

    /**
     * Actualiza únicamente la columna status si existe en la tabla titles.
     */
    private function updateTitleStatus(string $status): void
    {
        if (!Schema::hasColumn('titles', 'status')) {
            return;
        }

        $title = Title::find($this->titleId);
        if ($title) {
            $title->forceFill(['status' => $status])->save();
        }
    }
}
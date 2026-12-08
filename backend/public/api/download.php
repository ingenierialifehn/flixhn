<?php
/**
 * Punto de entrada público HTTP: /api/download.php
 *
 * Delega la descarga HLS (.m3u8) -> .mp4 y la verificación de disponibilidad
 * al script backend/download_worker.php.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'download_worker.php';

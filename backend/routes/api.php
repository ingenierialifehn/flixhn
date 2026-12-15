<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\TitleController;
use App\Http\Controllers\PlaybackController;
use App\Http\Controllers\AdminTitleController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\NetworkSettingController;
use App\Http\Controllers\ServerControlController;
use App\Http\Controllers\MediaNodeController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\TvSourceController;
use App\Http\Controllers\TvGuideSourceController;
use App\Http\Controllers\LiveTvController;
use App\Http\Controllers\TranscodingSettingController;
use App\Http\Controllers\DatabaseAdminController;
use App\Http\Controllers\ScheduledTaskController;
use App\Http\Controllers\LogAdminController;
use App\Http\Controllers\DeviceSessionController;
use App\Http\Controllers\PluginAdminController;
use App\Http\Controllers\ApiKeyAdminController;
use App\Http\Controllers\MetadataManagerController;
use App\Http\Controllers\AnalyticsAdminController;
use App\Http\Controllers\OttProviderController;
use App\Http\Controllers\OttSyncController;
use App\Http\Controllers\FilesystemAdminController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\MediaIngestController;
use App\Http\Controllers\Api\MediaIngestionController;
use App\Http\Controllers\MediaStreamController;
use App\Http\Controllers\LiveOttController;
use App\Http\Controllers\DownloadController;
use App\Http\Controllers\FlixIntegrationController;
use App\Http\Controllers\MediaCatalogController;
use App\Http\Controllers\StreamingController;

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\AuthenticateApiKey;

/*
|--------------------------------------------------------------------------
| Rutas Públicas (Sin Autenticación)
|--------------------------------------------------------------------------
*/
Route::get('/health', function () {
    return response()->json([
        'status' => 'online',
        'service' => 'FlixHN Streaming API',
        'timestamp' => now()->toIso8601String(),
    ]);
});

Route::get('/media/poster', function (\Illuminate\Http\Request $request) {
    $title = $request->query('title', 'FlixHN');
    $svg = app(\App\Services\MediaSyncService::class)->getSvgPosterContent($title);
    return response($svg, 200, [
        'Content-Type' => 'image/svg+xml; charset=utf-8',
        'Cache-Control' => 'public, max-age=86400',
    ]);
});

Route::get('/media/backdrop', function (\Illuminate\Http\Request $request) {
    $title = $request->query('title', 'FlixHN');
    $svg = app(\App\Services\MediaSyncService::class)->getSvgBackdropContent($title);
    return response($svg, 200, [
        'Content-Type' => 'image/svg+xml; charset=utf-8',
        'Cache-Control' => 'public, max-age=86400',
    ]);
});

Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/login', [AuthController::class, 'login'])->name('login');

// Recuperación de Contraseña de Clientes (Email y WhatsApp/Teléfono)
Route::post('/auth/password/forgot', [PasswordResetController::class, 'forgot']);
Route::post('/auth/password/verify-code', [PasswordResetController::class, 'verifyCode']);
Route::post('/auth/password/reset', [PasswordResetController::class, 'resetPassword']);

// Acceso público al portal Live TV y proxy de streaming
Route::get('/livetv/channels', [LiveTvController::class, 'getChannels']);
Route::get('/livetv/channels/{id}', [LiveTvController::class, 'showChannel']);
Route::get('/channels', [LiveTvController::class, 'getChannels']);
Route::get('/channels/{id}', [LiveTvController::class, 'showChannel']);
Route::get('/tv-channels/{id}/logo', [LiveTvController::class, 'getChannelLogo'])->name('tv-channels.logo');
Route::get('/livetv/channels/{id}/logo', [LiveTvController::class, 'getChannelLogo']);
Route::get('/livetv/proxy', [LiveTvController::class, 'proxy']);
Route::match(['get', 'post'], '/livetv/playback-info', [LiveTvController::class, 'getPlaybackInfo']);
Route::match(['delete', 'post'], '/livetv/active-encoding', [LiveTvController::class, 'stopActiveEncoding']);

// Endpoint prioritario de carátulas locales (declarado antes de /media/{id} para evitar colisiones)
Route::get('/media/local-image', [App\Http\Controllers\MediaStreamController::class, 'localImage'])->name('media.local-image');

// Catálogo público unificado y endpoints de integridad

// =========================================================================
// FLIXHN FLIXGRAB & STREAMING PROGRESIVO INTELIGENTE
// =========================================================================
Route::post('/media/search', [MediaCatalogController::class, 'search']);
Route::get('/media/{id}/availability', [MediaCatalogController::class, 'availability']);

Route::match(['get', 'post'], '/download', [DownloadController::class, 'directDownload']);
Route::post('/download/request', [DownloadController::class, 'requestDownload']);
Route::get('/download/{id}/status', [DownloadController::class, 'status']);
Route::post('/download/{id}/cancel', [DownloadController::class, 'cancel']);

// Streaming inteligente (Local inmediato / HLS progresivo)
Route::get('/media/{id}/play', [StreamingController::class, 'play'])->name('media.play');
Route::get('/streaming/hls/{jobId}/{file}', [StreamingController::class, 'serveHls'])->where('file', '.*');
Route::get('/streaming/progressive/{jobId}', [StreamingController::class, 'serveProgressive']);

// Panel Administrativo FlixGrab
Route::prefix('admin/download')->group(function () {
    Route::get('/jobs', [DownloadController::class, 'adminJobs']);
    Route::post('/{id}/priority', [DownloadController::class, 'updatePriority']);
    Route::post('/{id}/retry', [DownloadController::class, 'retryJob']);
    Route::delete('/{id}', [DownloadController::class, 'destroy']);
});
Route::get('/admin/flixgrab/jobs', [DownloadController::class, 'adminJobs']);
Route::post('/admin/flixgrab/{id}/priority', [DownloadController::class, 'updatePriority']);
Route::post('/admin/flixgrab/{id}/retry', [DownloadController::class, 'retryJob']);
Route::delete('/admin/flixgrab/{id}', [DownloadController::class, 'destroy']);

Route::get('/media', [TitleController::class, 'index']);
Route::get('/catalog', [TitleController::class, 'index']);
Route::get('/media/{id}', [TitleController::class, 'show'])->whereNumber('id');

// Streaming directo HTTP 206 y carátulas locales (sin depender de Emby)
Route::match(['get', 'head'], '/stream/title/{id}', [App\Http\Controllers\MediaStreamController::class, 'streamTitle'])->name('stream.title');
Route::match(['get', 'head'], '/stream/episode/{id}', [App\Http\Controllers\MediaStreamController::class, 'streamEpisode'])->name('stream.episode');
Route::match(['get', 'head'], '/media/{id}/stream', [App\Http\Controllers\MediaStreamController::class, 'streamTitle'])->name('media.stream');
Route::match(['get', 'head'], '/episodes/{id}/stream', [App\Http\Controllers\MediaStreamController::class, 'streamEpisode'])->name('episodes.stream');
// Route::get('/media/{id}/play', [App\Http\Controllers\MediaStreamController::class, 'playMedia'])->name('media.play');
Route::get('/episodes/{id}/play', [App\Http\Controllers\MediaStreamController::class, 'playEpisode'])->name('episodes.play');
Route::match(['get', 'head'], '/stream/{id}', [App\Http\Controllers\MediaStreamController::class, 'stream'])->name('stream.direct');
Route::match(['get', 'head'], '/media/stream', [App\Http\Controllers\MediaStreamController::class, 'stream']);

/*
|--------------------------------------------------------------------------
| Rutas Protegidas por Token Sanctum (Abonados y Administradores)
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    // Autenticación de Sesión
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Sistema Multiperfil (Estilo Netflix / Streaming Familiar)
    Route::get('/profiles', [ProfileController::class, 'index']);
    Route::post('/profiles', [ProfileController::class, 'store']);
    Route::get('/profiles/{id}', [ProfileController::class, 'show']);
    Route::put('/profiles/{id}', [ProfileController::class, 'update']);
    Route::delete('/profiles/{id}', [ProfileController::class, 'destroy']);
    Route::post('/profiles/{id}/select', [ProfileController::class, 'select']);

    // Catálogo de Video y Streaming
    Route::get('/titles', [TitleController::class, 'index']);
    Route::get('/catalog', [TitleController::class, 'index']);
    Route::get('/titles/active-downloads', [TitleController::class, 'activeDownloads']);
    Route::get('/home', [TitleController::class, 'index']);
    Route::get('/browse', [TitleController::class, 'index']);
    Route::get('/titles/{id}', [TitleController::class, 'show']);

    // Sincronización de Reproducción (Continuar Viendo y Sesiones de Streaming)
    Route::get('/playback/info', [PlaybackController::class, 'getPlaybackInfo']);
    Route::post('/playback/progress', [PlaybackController::class, 'updateProgress']);
    Route::get('/playback/progress', [PlaybackController::class, 'getProgress']);
    Route::delete('/watch-history/{titleId}', [PlaybackController::class, 'destroy']);
    Route::delete('/playback/progress/{titleId}', [PlaybackController::class, 'destroy']);

    /*
    |--------------------------------------------------------------------------
    | Módulo Administrativo (/admin) - Solo Rol Admin
    |--------------------------------------------------------------------------
    */
    Route::middleware(EnsureUserIsAdmin::class)->prefix('admin')->group(function () {
        // Métricas en tiempo real y monitoreo de telemetría
        Route::get('/dashboard-stats', [AdminTitleController::class, 'dashboardStats']);
        Route::get('/stats', [AdminTitleController::class, 'dashboardStats']);
        Route::post('/sessions/{id}/stop', [AdminTitleController::class, 'stopSession']);

        // Gestión del Catálogo y Sincronización de Medios Remotos
        Route::post('/sync-media', [AdminTitleController::class, 'syncMedia']);
        Route::post('/media/sync', [AdminTitleController::class, 'syncRemoteMedia']);
        Route::post('/sync-emby', [AdminTitleController::class, 'syncEmby']);
        Route::get('/titles', [AdminTitleController::class, 'index']);
        Route::post('/titles', [AdminTitleController::class, 'store']);
        Route::put('/titles/{id}', [AdminTitleController::class, 'update']);
        Route::delete('/titles/{id}', [AdminTitleController::class, 'destroy']);
        Route::post('/titles/{id}/seasons', [AdminTitleController::class, 'addSeason']);
        Route::post('/titles/{id}/episodes', [AdminTitleController::class, 'addEpisode']);

        // Gestión de Carpetas de Biblioteca en el Servidor (Renombrar / Eliminar)
        Route::put('/library/folders/rename', [AdminTitleController::class, 'renameFolder']);
        Route::post('/library/folders/rename', [AdminTitleController::class, 'renameFolder']);
        Route::delete('/library/folders', [AdminTitleController::class, 'deleteFolder']);
        Route::post('/library/folders/delete', [AdminTitleController::class, 'deleteFolder']);

        // Gestión de Suscriptores del ISP
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::put('/users/{id}', [AdminUserController::class, 'update']);
        Route::post('/users/{id}/toggle-active', [AdminUserController::class, 'toggleActive']);
        Route::post('/users/{id}/reset-password', [AdminUserController::class, 'resetPassword']);
        Route::delete('/users/{id}', [AdminUserController::class, 'destroy']);

        // Parámetros y Configuración de Red / Conexiones y Almacenamiento Local
        Route::get('/network', [NetworkSettingController::class, 'index']);
        Route::post('/network', [NetworkSettingController::class, 'updateSettings']);
        Route::get('/network-settings', [NetworkSettingController::class, 'index']);
        Route::post('/network-settings', [NetworkSettingController::class, 'updateSettings']);
        Route::get('/local-storage/status', [NetworkSettingController::class, 'localStorageStatus']);
        Route::post('/media/scan-local', [AdminTitleController::class, 'scanLocalMedia']);
        Route::post('/media/sync-posters', [AdminTitleController::class, 'syncPosters']);

        // Parámetros y Motor de Transcodificación / Mapeo de Tonos
        Route::get('/transcoding', [TranscodingSettingController::class, 'index']);
        Route::post('/transcoding', [TranscodingSettingController::class, 'update']);
        Route::post('/transcoding/validate-path', [TranscodingSettingController::class, 'validatePath']);

        // Administración y Mantenimiento de Base de Datos
        Route::get('/database/settings', [DatabaseAdminController::class, 'settings']);
        Route::post('/database/settings', [DatabaseAdminController::class, 'updateSettings']);
        Route::get('/database/backups', [DatabaseAdminController::class, 'backups']);
        Route::post('/database/backups/create', [DatabaseAdminController::class, 'createBackup']);
        Route::get('/database/backups/download/{filename}', [DatabaseAdminController::class, 'downloadBackup']);
        Route::post('/database/backups/restore/{filename}', [DatabaseAdminController::class, 'restoreBackup']);
        Route::delete('/database/backups/{filename}', [DatabaseAdminController::class, 'deleteBackup']);
        Route::post('/database/optimize', [DatabaseAdminController::class, 'optimize']);

        // Control de Servidor (Reiniciar, Detener, Iniciar y Cambio de Nombre)
        Route::post('/server/{action}', [ServerControlController::class, 'control']);
        Route::patch('/server/name', [ServerControlController::class, 'updateName']);
        Route::get('/server/status', [ServerControlController::class, 'status']);

        // Soporte Multi-Servidor (Nodos de Medios)
        Route::get('/nodes', [MediaNodeController::class, 'index']);
        Route::post('/nodes', [MediaNodeController::class, 'store']);
        Route::post('/nodes/{id}/activate', [MediaNodeController::class, 'activate']);
        Route::post('/nodes/{id}/sync', [MediaNodeController::class, 'sync']);
        Route::delete('/nodes/{id}', [MediaNodeController::class, 'destroy']);

        // Alertas del Sistema en Tiempo Real
        Route::get('/alerts', [AlertController::class, 'index']);
        Route::post('/alerts/{id}/dismiss', [AlertController::class, 'dismiss']);
        Route::post('/alerts/dismiss-all', [AlertController::class, 'dismissAll']);

        // Gestión de TV en Vivo (Fuentes IPTV, Canales y Sincronización)
        Route::get('/tv-sources', [TvSourceController::class, 'index']);
        Route::post('/tv-sources', [TvSourceController::class, 'store']);
        Route::get('/tv-sources/{id}', [TvSourceController::class, 'show']);
        Route::put('/tv-sources/{id}', [TvSourceController::class, 'update']);
        Route::post('/tv-sources/{id}/refresh', [TvSourceController::class, 'refresh']);
        Route::post('/tv-sources/{id}/sync', [TvSourceController::class, 'refresh']);
        Route::post('/tv-sources/{id}/seed-demo', [TvSourceController::class, 'seedDemo']);
        Route::delete('/tv-sources/{id}', [TvSourceController::class, 'destroy']);
        Route::get('/tv-channels', [TvSourceController::class, 'channels']);

        // Fuentes de Datos de Guía (EPG / XMLTV)
        Route::get('/tv-guide-sources', [TvGuideSourceController::class, 'index']);
        Route::post('/tv-guide-sources', [TvGuideSourceController::class, 'store']);
        Route::post('/tv-guide-sources/{id}/refresh', [TvGuideSourceController::class, 'refresh']);
        Route::delete('/tv-guide-sources/{id}', [TvGuideSourceController::class, 'destroy']);

        // Gestión de Tareas Programadas del Servidor (Scheduled Tasks)
        Route::get('/tasks', [ScheduledTaskController::class, 'index']);
        Route::post('/tasks/{key}/run', [ScheduledTaskController::class, 'run']);
        Route::get('/tasks/{key}/status', [ScheduledTaskController::class, 'status']);

        // Gestión y Visualización de Logs del Servidor
        Route::get('/logs/settings', [LogAdminController::class, 'settings']);
        Route::post('/logs/settings', [LogAdminController::class, 'updateSettings']);
        Route::get('/logs/files', [LogAdminController::class, 'files']);
        Route::get('/logs/content', [LogAdminController::class, 'content']);
        Route::get('/logs/download/{filename}', [LogAdminController::class, 'download']);
        Route::post('/logs/clear', [LogAdminController::class, 'clear']);

        // Gestión y Monitoreo de Dispositivos Conectados en Tiempo Real
        Route::get('/devices', [DeviceSessionController::class, 'index']);
        Route::get('/devices/{id}', [DeviceSessionController::class, 'show']);
        Route::put('/devices/{id}/name', [DeviceSessionController::class, 'updateName']);
        Route::post('/devices/{id}/playback-control', [DeviceSessionController::class, 'playbackControl']);
        Route::post('/devices/{id}/toggle-block', [DeviceSessionController::class, 'toggleBlock']);
        Route::delete('/devices/{id}/session', [DeviceSessionController::class, 'terminateSession']);

        // Gestión de Extensiones y Complementos del Servidor (Plugins)
        Route::get('/plugins/installed', [PluginAdminController::class, 'installed']);
        Route::get('/plugins/catalog', [PluginAdminController::class, 'catalog']);
        Route::post('/plugins/{slug}/install', [PluginAdminController::class, 'install']);
        Route::post('/plugins/{slug}/uninstall', [PluginAdminController::class, 'uninstall']);
        Route::post('/plugins/{slug}/toggle', [PluginAdminController::class, 'toggle']);
        Route::get('/plugins/{slug}/settings', [PluginAdminController::class, 'settings']);
        Route::put('/plugins/{slug}/settings', [PluginAdminController::class, 'updateSettings']);

        // Gestión de Claves API y Tokens de Integración
        Route::get('/api-keys', [ApiKeyAdminController::class, 'index']);
        Route::post('/api-keys', [ApiKeyAdminController::class, 'store']);
        Route::put('/api-keys/{id}', [ApiKeyAdminController::class, 'update']);
        Route::post('/api-keys/{id}/toggle', [ApiKeyAdminController::class, 'toggle']);
        Route::delete('/api-keys/{id}', [ApiKeyAdminController::class, 'destroy']);

        // Gestor de Metadatos de Medios y Árbol Explorer
        Route::get('/metadata/tree', [MetadataManagerController::class, 'tree']);
        Route::get('/metadata/item/{type}/{id}', [MetadataManagerController::class, 'showItem']);
        Route::put('/metadata/item/{type}/{id}', [MetadataManagerController::class, 'updateItem']);
        Route::post('/metadata/item/{type}/{id}/refresh', [MetadataManagerController::class, 'refresh']);
        Route::post('/metadata/item/{type}/{id}/toggle-lock', [MetadataManagerController::class, 'toggleLock']);
        Route::delete('/metadata/item/{type}/{id}', [MetadataManagerController::class, 'destroy']);
        Route::get('/metadata/search-external', [MetadataManagerController::class, 'searchExternal']);

        // Estadísticas y Analíticas Avanzadas del Servidor (On-Net & Telemetría)
        Route::prefix('stats')->group(function () {
            Route::get('/overview', [AnalyticsAdminController::class, 'overview']);
            Route::get('/playback-chart', [AnalyticsAdminController::class, 'playbackChart']);
            Route::get('/top-content', [AnalyticsAdminController::class, 'topContent']);
            Route::get('/top-users', [AnalyticsAdminController::class, 'topUsers']);
            Route::get('/device-distribution', [AnalyticsAdminController::class, 'deviceDistribution']);
            Route::get('/live-tv', [AnalyticsAdminController::class, 'liveTvRanking']);
            Route::get('/export', [AnalyticsAdminController::class, 'export']);
        });

        // Cuentas y Sincronización OTT (Netflix, Disney+, HBO Max, Prime Video, Apple TV+, Paramount+)
        Route::match(['get', 'post'], '/ott-sync/search-netflix-internal', [OttSyncController::class, 'searchNetflixInternal']);
        Route::prefix('ott-providers')->group(function () {
            Route::get('/', [OttProviderController::class, 'index']);
            Route::get('/search', [OttProviderController::class, 'search']);
            Route::match(['get', 'post'], '/search-netflix-internal', [OttSyncController::class, 'searchNetflixInternal']);
            Route::post('/extract-access', [OttProviderController::class, 'extractAccess']);
            Route::post('/save-access-json', [OttProviderController::class, 'saveAccessJson']);
            Route::post('/download', [OttProviderController::class, 'download']);
            Route::get('/tasks', [OttProviderController::class, 'tasks']);
            Route::post('/tasks/clear-completed', [OttProviderController::class, 'clearCompleted']);
            Route::post('/tasks/{id}/cancel', [OttProviderController::class, 'cancelTask']);
            Route::post('/tasks/{id}/retry', [OttProviderController::class, 'retryTask']);
            Route::delete('/tasks/{id}', [OttProviderController::class, 'deleteTask']);
            Route::post('/connect', [OttProviderController::class, 'connect']);
            Route::post('/{provider}/connect', [OttProviderController::class, 'connect']);
            Route::post('/{provider}/disconnect', [OttProviderController::class, 'disconnect']);
            Route::post('/{provider}/toggle-auto-download', [OttProviderController::class, 'toggleAutoDownload']);
            Route::post('/{provider}/sync', [OttProviderController::class, 'sync']);
            Route::post('/{provider}/reset-status', [OttProviderController::class, 'resetStatus']);
            Route::delete('/{provider}', [OttProviderController::class, 'destroy']);

            // FlixGrab OTT Background Daemon Endpoints
            Route::get('/daemon/status', [OttProviderController::class, 'daemonStatus']);
            Route::post('/daemon/control', [OttProviderController::class, 'daemonControl']);

            // On-Demand Play & Ingestión de fondo
            Route::post('/on-demand-play', [OttProviderController::class, 'onDemandPlay']);
            Route::get('/on-demand-status', [OttProviderController::class, 'onDemandStatus']);
        });

        Route::post('/ott/on-demand-play', [OttProviderController::class, 'onDemandPlay']);
        Route::get('/ott/on-demand-status', [OttProviderController::class, 'onDemandStatus']);

        // Endpoint canónico directo para tareas de ingesta OTT
        Route::get('/ott-tasks', [OttProviderController::class, 'tasks']);

        // Motor Flix Engine (Port de plugin.video.flix: TMDB, Providers 2-fases, Library Sync, OpenSubtitles, Historial)
        Route::prefix('flix')->group(function () {
            Route::get('/status', [FlixIntegrationController::class, 'status']);
            Route::get('/genres/{type?}', [FlixIntegrationController::class, 'genres']);
            Route::get('/discover', [FlixIntegrationController::class, 'discover']);
            Route::get('/search', [FlixIntegrationController::class, 'search']);
            Route::get('/details/{type}/{tmdbId}', [FlixIntegrationController::class, 'details'])->whereNumber('tmdbId');
            Route::get('/season/{tmdbId}/{seasonNumber}', [FlixIntegrationController::class, 'season'])->whereNumber(['tmdbId', 'seasonNumber']);
            Route::get('/trailer/{type}/{tmdbId}', [FlixIntegrationController::class, 'trailer'])->whereNumber('tmdbId');
            Route::post('/providers/search', [FlixIntegrationController::class, 'providersSearch']);
            Route::post('/providers/resolve', [FlixIntegrationController::class, 'providersResolve']);
            Route::post('/library/sync', [FlixIntegrationController::class, 'librarySync']);
            Route::post('/library/update-shows', [FlixIntegrationController::class, 'libraryUpdateShows']);
            Route::post('/subtitles/search', [FlixIntegrationController::class, 'subtitlesSearch']);
            Route::post('/subtitles/download', [FlixIntegrationController::class, 'subtitlesDownload']);
            Route::get('/history', [FlixIntegrationController::class, 'history']);
            Route::delete('/history/{id}', [FlixIntegrationController::class, 'deleteHistoryEntry'])->whereNumber('id');
            Route::post('/history/clear', [FlixIntegrationController::class, 'clearHistory']);
            Route::post('/cache/clear', [FlixIntegrationController::class, 'clearCache']);
        });

        // Explorador Interactivo de Directorios del Servidor (Server Directory Picker)
        Route::match(['get', 'post'], '/filesystem/browse-directories', [FilesystemAdminController::class, 'browseDirectories']);
        Route::post('/filesystem/make-directory', [FilesystemAdminController::class, 'makeDirectory']);

        // Módulo Nativo de Ingesta y Sincronización de Activos Multimedia (MediaIngestionModule)
        Route::prefix('ingestion')->group(function () {
            Route::post('/enqueue', [MediaIngestionController::class, 'enqueue']);
            Route::get('/status', [MediaIngestionController::class, 'status']);
            Route::delete('/{id}', [MediaIngestionController::class, 'destroy'])->whereNumber('id');
        });

        // Motor FlixEngine Ingest (Descargas y Procesamiento Automatizado en Segundo Plano)
        Route::prefix('ingest')->group(function () {
            Route::get('/tasks', [MediaIngestController::class, 'tasks']);
            Route::post('/tasks', [MediaIngestController::class, 'store']);
            Route::post('/tasks/clear-completed', [MediaIngestController::class, 'clearCompleted']);
            Route::delete('/tasks/clear-completed', [MediaIngestController::class, 'clearCompleted']);
            Route::post('/tasks/{id}/cancel', [MediaIngestController::class, 'cancel']);
            Route::delete('/tasks/delete-all', [MediaIngestController::class, 'deleteAll']);
            Route::delete('/tasks/{id}', [MediaIngestController::class, 'destroy']);
            Route::post('/tasks/{id}/retry', [MediaIngestController::class, 'retry']);
            Route::get('/metrics', [MediaIngestController::class, 'metrics']);
        });
    });

    // Telemetría y Latido de Reproducción Real en Vivo
    Route::post('/telemetry/heartbeat', [DeviceSessionController::class, 'heartbeat']);
    Route::post('/telemetry/stop', [DeviceSessionController::class, 'stopPlayback']);
    Route::post('/devices/heartbeat', [DeviceSessionController::class, 'heartbeat']);
});

// Detención de telemetría de dispositivo (Compatible con sendBeacon y keepalive al cerrar pestaña)
Route::post('/telemetry/stop', [DeviceSessionController::class, 'stopPlayback']);

/*
|--------------------------------------------------------------------------
| API v1 - Integración de Terceros mediante API Key (Radarr, Sonarr, Home Assistant, etc.)
|--------------------------------------------------------------------------
*/
// Endpoints directos de compatibilidad FlixGrab para descarga y cola
Route::post('/ott-providers/download', [OttProviderController::class, 'download']);
Route::get('/ott-providers/tasks', [OttProviderController::class, 'tasks']);
Route::get('/ott-tasks', [OttProviderController::class, 'tasks']);
Route::delete('/ott-providers/tasks/{id}', [OttProviderController::class, 'deleteTask']);
Route::post('/ott-providers/tasks/clear-completed', [OttProviderController::class, 'clearCompleted']);
Route::post('/ott-providers/tasks/{id}/retry', [OttProviderController::class, 'retryTask']);
Route::post('/ott-providers/tasks/{id}/cancel', [OttProviderController::class, 'cancelTask']);

Route::post('/ott/on-demand-play', [OttProviderController::class, 'onDemandPlay']);
Route::get('/ott/on-demand-status', [OttProviderController::class, 'onDemandStatus']);
Route::post('/ott-providers/on-demand-play', [OttProviderController::class, 'onDemandPlay']);
Route::get('/ott-providers/on-demand-status', [OttProviderController::class, 'onDemandStatus']);

Route::post('/admin/ott-providers/download', [OttProviderController::class, 'download']);
Route::get('/admin/ott-providers/tasks', [OttProviderController::class, 'tasks']);
Route::get('/admin/ott-tasks', [OttProviderController::class, 'tasks']);
Route::delete('/admin/ott-providers/tasks/{id}', [OttProviderController::class, 'deleteTask']);
Route::post('/admin/ott-providers/tasks/clear-completed', [OttProviderController::class, 'clearCompleted']);
Route::post('/admin/ott-providers/tasks/{id}/retry', [OttProviderController::class, 'retryTask']);
Route::post('/admin/ott-providers/tasks/{id}/cancel', [OttProviderController::class, 'cancelTask']);

// Endpoints compatibles para FlixEngine Ingest
Route::delete('/admin/ingest/tasks/{id}', [OttProviderController::class, 'deleteTask']);
Route::post('/admin/ingest/tasks/clear-completed', [OttProviderController::class, 'clearCompleted']);
Route::delete('/ingest/tasks/{id}', [OttProviderController::class, 'deleteTask']);
Route::post('/ingest/tasks/clear-completed', [OttProviderController::class, 'clearCompleted']);
Route::post('/admin/ingest/tasks/{id}/cancel', [OttProviderController::class, 'cancelTask']);
Route::post('/admin/ingest/tasks/{id}/retry', [OttProviderController::class, 'retryTask']);
Route::post('/ingest/tasks/{id}/cancel', [OttProviderController::class, 'cancelTask']);
Route::post('/ingest/tasks/{id}/retry', [OttProviderController::class, 'retryTask']);

// Búsqueda de metadatos y resultados OTT sin forzar URL de reproducción (/watch/)
Route::get('/ottsync/search/{query}', [OttSyncController::class, 'search']);
Route::match(['get', 'post'], '/ottsync/search-netflix-internal/{query?}', [OttSyncController::class, 'searchNetflixInternal']);
// Resolución explícita de reproducción (/watch/) solo cuando el usuario solicita reproducir
Route::get('/ottsync/play/{netflixId}', [OttSyncController::class, 'play']);
Route::get('/ottsync/stream/{netflixId}', [OttSyncController::class, 'play']);
Route::get('/get-netflix-token/{titleId}', [OttSyncController::class, 'getNetflixToken']);
Route::get('/get-netflix-token/{title_id}/manifest', function ($title_id) {
    $ch = curl_init();
    
    $url = "https://ottsync.com/api/v1/stream/" . $title_id;
    
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // Desactivar verificación SSL
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);   // Desactivar verificación de host
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
    
    // Opciones adicionales para evitar problemas de TLS
    curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
    curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_NONE);
    
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    
    if ($http_code === 200 && $response) {
        $data = json_decode($response, true);
        
        if (!$data || !isset($data['url'])) {
            return response()->json(['error' => 'Respuesta inválida de OTTSync'], 500);
        }
        
        $manifest_url = $data['url'];
        $final_url = strpos($manifest_url, '?') !== false 
            ? $manifest_url . "&token=" . ($data['token'] ?? '')
            : $manifest_url . "?token=" . ($data['token'] ?? '');
            
        return response()->json(['url' => $final_url]);
    }
    
    return response()->json([
        'error' => 'Error obteniendo datos de OTTSync', 
        'http_code' => $http_code,
        'curl_error' => $error
    ], 500);
});

Route::prefix('v1')->group(function () {
    Route::post('/download', [OttProviderController::class, 'download']);
    Route::get('/tasks', [OttProviderController::class, 'tasks']);
    Route::get('/search', [OttSyncController::class, 'search']);
    Route::get('/netflix/search', [OttSyncController::class, 'searchNetflix']);
    Route::match(['get', 'post'], '/netflix/search-internal', [OttSyncController::class, 'searchNetflixInternal']);
    Route::get('/{provider}/search', [OttSyncController::class, 'searchProvider']);
    Route::delete('/ott/cache', [OttSyncController::class, 'clearCache']);
    Route::post('/ott/cache/clear', [OttSyncController::class, 'clearCache']);
    Route::middleware(AuthenticateApiKey::class)->group(function () {
        Route::get('/ping', [ApiKeyAdminController::class, 'ping']);
        Route::get('/titles', [TitleController::class, 'index']);
    });
});

/*
|--------------------------------------------------------------------------
| Módulo: Integración y Reproductor OTT Dinámico (FlixHN)
|--------------------------------------------------------------------------
*/
Route::prefix('ott')->group(function () {
    Route::post('/search', [LiveOttController::class, 'search']);
    Route::post('/stream-link', [LiveOttController::class, 'streamLink']);
    Route::get('/providers', [LiveOttController::class, 'getProviders']);
    Route::get('/provider/{id}/status', [LiveOttController::class, 'getProviderStatus']);
});

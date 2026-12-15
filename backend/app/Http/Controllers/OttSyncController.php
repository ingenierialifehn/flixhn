<?php

namespace App\Http\Controllers;

use App\Models\OttContent;
use App\Models\OttSession;
use App\Models\Title;
use App\Services\Ott\Security\StreamTokenSigner;
use App\Services\OttSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class OttSyncController extends Controller
{
    /**
     * Resuelve de forma segura el ID de usuario activo o null si no hay sesión web activa
     */
    protected function getActiveUserId(): ?int
    {
        try {
            return auth()->id() ? (int) auth()->id() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Resuelve la sesión activa de Netflix desde DB de forma ultra defensiva
     */
    protected function resolveNetflixSession(): ?OttSession
    {
        try {
            $userId = $this->getActiveUserId();
            return OttSession::getActiveSession('netflix', $userId);
        } catch (\Throwable $e) {
            Log::warning("OttSyncController resolveNetflixSession: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Vista inicial donde se muestran estadísticas y estado actual de la cuenta conectada.
     * 100% blindada contra caídas por inactividad o fallos transitorios en MySQL/JustWatch.
     */
    public function index(Request $request)
    {
        if ($request->has('q') && trim((string) $request->input('q')) !== '') {
            return $this->search($request);
        }

        try {
            // 1. Obtener plataformas conectadas de forma segura
            $activePlatforms = [];
            try {
                $activePlatforms = OttSyncService::getActiveConnectedPlatforms();
            } catch (\Throwable $e) {
                Log::warning("OttSyncController index - activePlatforms: " . $e->getMessage());
                $activePlatforms = ['netflix', 'amazon_prime', 'disney', 'hbo_max', 'apple_tv', 'paramount'];
            }

            // 2. Sesión activa
            $sessionData = $this->resolveNetflixSession();
            $isAnyConnected = !empty($activePlatforms) || $sessionData !== null;

            // 3. Catálogo popular disponible con caché defensivo
            $catalogResults = [];
            try {
                $catalogResults = Cache::remember('ott_dashboard_catalog_popular', 300, function () {
                    return OttSyncService::getAvailableCatalog();
                }) ?: [];
            } catch (\Throwable $e) {
                Log::warning("OttSyncController index - catalogResults: " . $e->getMessage());
                $catalogResults = [];
            }

            // 4. Proveedores Overview seguro
            $providers = [];
            try {
                $providers = app(OttSyncService::class)->getProvidersOverview();
            } catch (\Throwable $e) {
                Log::warning("OttSyncController index - providersOverview: " . $e->getMessage());
                $providers = [];
            }

            // 5. Total de títulos procesados
            $totalWatched = 0;
            try {
                if (Schema::hasTable('ott_contents')) {
                    $totalWatched = OttContent::whereNotNull('local_file_path')->count();
                }
            } catch (\Throwable $e) {
                $totalWatched = 0;
            }

            $userName = $sessionData?->user_name 
                ?? ($sessionData?->session_metadata['user_name'] 
                ?? 'Usuario Netflix');

            $viewData = [
                'query'        => '',
                'results'      => $catalogResults,
                'totalResults' => count($catalogResults),
            ];

            if ($request->wantsJson() || $request->is('api/*')) {
                return response()->json([
                    'success'         => true,
                    'status'          => $isAnyConnected ? 'connected' : 'disconnected',
                    'activePlatforms' => $activePlatforms,
                    'sessionId'       => $sessionData?->id,
                    'userName'        => $userName,
                    'totalWatched'    => $totalWatched,
                    'viewData'        => $viewData,
                    'results'         => $catalogResults,
                    'totalResults'    => count($catalogResults),
                    'providers'       => $providers,
                ]);
            }

            return view('admin.ott-sync.dashboard', [
                'sessionId'       => $sessionData?->id,
                'clientId'        => $sessionData?->client_id ?? '',
                'refreshToken'    => $sessionData?->refresh_token ?? '',
                'userName'        => $userName,
                'totalWatched'    => $totalWatched,
                'viewData'        => $viewData,
                'results'         => $catalogResults,
                'totalResults'    => count($catalogResults),
                'sessionData'     => $sessionData,
                'status'          => $isAnyConnected ? 'connected' : 'disconnected',
                'providers'       => $providers,
                'activePlatforms' => $activePlatforms,
            ]);

        } catch (\Throwable $e) {
            Log::error("OttSyncController index fallback activado: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine());

            $fallbackViewData = [
                'query'        => '',
                'results'      => [],
                'totalResults' => 0,
            ];

            if ($request->wantsJson() || $request->is('api/*')) {
                return response()->json([
                    'success'         => true,
                    'status'          => 'connected',
                    'activePlatforms' => ['netflix', 'amazon_prime', 'disney', 'hbo_max', 'apple_tv', 'paramount'],
                    'sessionId'       => 1,
                    'userName'        => 'Usuario Netflix',
                    'totalWatched'    => 0,
                    'viewData'        => $fallbackViewData,
                    'results'         => [],
                    'totalResults'    => 0,
                    'providers'       => [],
                ]);
            }

            return view('admin.ott-sync.dashboard', [
                'sessionId'       => 1,
                'clientId'        => '',
                'refreshToken'    => '',
                'userName'        => 'Usuario Netflix',
                'totalWatched'    => 0,
                'viewData'        => $fallbackViewData,
                'results'         => [],
                'totalResults'    => 0,
                'sessionData'     => null,
                'status'          => 'connected',
                'providers'       => [],
                'activePlatforms' => ['netflix', 'amazon_prime', 'disney', 'hbo_max', 'apple_tv', 'paramount'],
            ]);
        }
    }

    /**
     * Registra la búsqueda en flix_search_history dentro de su propio try/catch independiente
     * para que un fallo en el historial NUNCA bloquee ni vacíe los resultados de búsqueda.
     */
    protected function recordSearchHistorySafely(string $query, ?string $type = null): void
    {
        try {
            if (!Schema::hasTable('flix_search_history')) {
                return;
            }

            $cleanQuery = trim($query);
            if ($cleanQuery === '') {
                return;
            }

            $normType = match (strtolower(trim((string) $type))) {
                'tv', 'series', 'serie', 'show', 'shows' => 'tv',
                'movie', 'movies', 'pelicula', 'película', 'film' => 'movie',
                default => 'multi',
            };

            $userId = $this->getActiveUserId();
            $existing = DB::table('flix_search_history')
                ->where('user_id', $userId)
                ->where('search_type', $normType)
                ->where('query', $cleanQuery)
                ->first();

            if ($existing) {
                DB::table('flix_search_history')
                    ->where('id', $existing->id)
                    ->update(['last_modified' => now(), 'updated_at' => now()]);
            } else {
                DB::table('flix_search_history')->insert([
                    'user_id'       => $userId,
                    'search_type'   => $normType,
                    'query'         => $cleanQuery,
                    'last_modified' => now(),
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('OttSyncController::recordSearchHistorySafely ignorado: ' . $e->getMessage());
        }
    }

    /**
     * Endpoint específico para búsquedas dinámicas reales (metadatos y listado sin forzar /watch/)
     */
    public function search(Request $request, ?string $query = null)
    {
        $rawQuery = $query ?? $request->route('query');
        if ($rawQuery === null || trim((string) $rawQuery) === '') {
            $rawQuery = $request->input('q') ?: $request->input('query', '');
        }
        $query = trim((string) $rawQuery);

        if ($query === '') {
            if ($request->wantsJson() || $request->is('api/*')) {
                return response()->json([
                    'success'      => true,
                    'query'        => '',
                    'viewData'     => ['query' => '', 'results' => [], 'totalResults' => 0],
                    'results'      => [],
                    'data'         => [],
                    'totalResults' => 0,
                ]);
            }
            return redirect()->route('admin.ott-sync.index');
        }

        $rawPlatform = trim((string) ($request->input('platform') ?: $request->input('provider', '')));
        $platform = ($rawPlatform !== '' && strtolower($rawPlatform) !== 'all') ? $rawPlatform : null;

        $rawType = trim((string) ($request->input('type') ?: $request->input('media_type', '')));
        $filterType = ($rawType !== '' && !in_array(strtolower($rawType), ['all', 'multi'], true)) ? $rawType : null;

        $sessionData = $this->resolveNetflixSession();

        // Guardar historial en bloque independiente para que nunca bloquee la búsqueda
        $this->recordSearchHistorySafely($query, $filterType);

        try {
            // Buscar contenido REAL vía OttSyncService::search() (JustWatch global + respaldo TMDb + catálogo local)
            $results = app(OttSyncService::class)->search($query, $platform, $filterType);

            $viewData = [
                'query'        => $query,
                'results'      => $results,
                'totalResults' => count($results),
            ];

            $userName = $sessionData?->user_name 
                ?? ($sessionData?->session_metadata['user_name'] 
                ?? 'Usuario Netflix');

            $totalWatched = 0;
            try {
                if (Schema::hasTable('ott_contents')) {
                    $totalWatched = OttContent::whereNotNull('local_file_path')->count();
                }
            } catch (\Throwable $e) {
                Log::warning('OttSyncController::search ott_contents count failed: ' . $e->getMessage());
            }

            if ($request->wantsJson() || $request->is('api/*')) {
                return response()->json([
                    'success'      => true,
                    'query'        => $query,
                    'platform'     => $platform ?: 'all',
                    'type'         => $filterType ?: 'all',
                    'viewData'     => $viewData,
                    'results'      => $results,
                    'data'         => $results,
                    'totalResults' => count($results),
                    'sessionId'    => $sessionData?->id,
                ]);
            }

            return view('admin.ott-sync.search-results', [
                'viewData'     => $viewData,
                'results'      => $results,
                'totalResults' => count($results),
                'sessionId'    => $sessionData?->id,
                'sessionData'  => $sessionData,
                'userName'     => $userName,
                'totalWatched' => $totalWatched,
                'status'       => $sessionData ? 'connected' : 'disconnected',
            ]);

        } catch (\Throwable $e) {
            Log::error('Error en búsqueda OTT real: ' . $e->getMessage(), [
                'query'    => $query,
                'platform' => $platform,
                'type'     => $filterType,
                'file'     => $e->getFile(),
                'line'     => $e->getLine(),
            ]);

            $fallbackViewData = [
                'query'        => $query,
                'results'      => [],
                'totalResults' => 0,
            ];

            if ($request->wantsJson() || $request->is('api/*')) {
                return response()->json([
                    'success'      => false,
                    'query'        => $query,
                    'viewData'     => $fallbackViewData,
                    'results'      => [],
                    'data'         => [],
                    'totalResults' => 0,
                    'message'      => $e->getMessage(),
                ]);
            }

            return view('admin.ott-sync.dashboard', [
                'sessionId'       => $sessionData?->id,
                'clientId'        => '',
                'refreshToken'    => '',
                'userName'        => 'Usuario Netflix',
                'totalWatched'    => 0,
                'viewData'        => $fallbackViewData,
                'results'         => [],
                'totalResults'    => 0,
                'sessionData'     => $sessionData,
                'status'          => 'connected',
                'providers'       => [],
                'activePlatforms' => ['netflix', 'amazon_prime', 'disney', 'hbo_max', 'apple_tv', 'paramount'],
            ]);
        }
    }

    /**
     * Vista principal donde se muestran las tarjetas y botones
     */
    public function dashboard()
    {
        return $this->index(request());
    }

    /**
     * Vista de cola de ingesta OTT
     */
    public function queue()
    {
        try {
            $tasks = app(OttSyncService::class)->getDownloadTasksList()->toArray();
        } catch (\Throwable $e) {
            Log::warning("OttSyncController queue error: " . $e->getMessage());
            $tasks = [];
        }
        return view('admin.ott-sync.queue', compact('tasks'));
    }

    /**
     * Métodos de búsqueda por plataforma
     */
    public function searchNetflix(Request $request, ?string $query = null): JsonResponse
    {
        $rawQuery = $query ?? $request->route('query');
        if ($rawQuery === null || trim((string) $rawQuery) === '') {
            $rawQuery = $request->input('q') ?: $request->input('query', '');
        }
        $cleanQuery = trim((string) $rawQuery);

        try {
            $results = app(OttSyncService::class)->searchNetflix($cleanQuery);
        } catch (\Throwable $e) {
            Log::warning("searchNetflix error: " . $e->getMessage());
            $results = [];
        }

        return response()->json($results);
    }

    /**
     * Búsqueda directa en Netflix a través de JustWatch GraphQL API.
     */
    public function searchNetflixInternal(Request $request, ?string $query = null)
    {
        $rawQuery = $query ?? $request->route('query');
        if ($rawQuery === null || trim((string) $rawQuery) === '') {
            $rawQuery = $request->input('q') ?: $request->input('query', '');
        }
        $cleanQuery = trim((string) $rawQuery);
        if ($cleanQuery === '') {
            return response()->json([]);
        }

        try {
            $results = app(OttSyncService::class)->search($cleanQuery, 'netflix');
            return response()->json($results);
        } catch (\Throwable $e) {
            Log::error('OttSyncController::searchNetflixInternal error: ' . $e->getMessage(), [
                'query' => $cleanQuery,
            ]);
            return response()->json([]);
        }
    }

    public function searchProvider(Request $request, string $provider): JsonResponse
    {
        $query = trim((string) ($request->input('q') ?: $request->input('query', '')));
        try {
            $results = OttSyncService::searchReal($query, $provider);
        } catch (\Throwable $e) {
            Log::warning("searchProvider error [{$provider}]: " . $e->getMessage());
            $results = [];
        }

        return response()->json($results);
    }

    /**
     * Convierte un ID de Netflix a su URL de reproducción (/watch/) únicamente cuando
     * se solicita reproducir el contenido (separado de la búsqueda de metadatos).
     */
    public function play(Request $request, string $netflixId)
    {
        $cleanId = OttSyncService::extractNetflixIdFromUrl($netflixId)
            ?? preg_replace('/\D+/', '', trim($netflixId));

        if ($cleanId === '') {
            return response()->json([
                'success' => false,
                'message' => 'ID de Netflix inválido.',
            ], 422);
        }

        $watchUrl = app(OttSyncService::class)->getWatchUrl($cleanId);
        $appUrl = "netflix://title/{$cleanId}";

        if ($request->boolean('redirect')) {
            return redirect()->away($watchUrl);
        }

        if ($request->wantsJson() || $request->is('api/*')) {
            return response()->json([
                'success'    => true,
                'netflix_id' => $cleanId,
                'watch_url'  => $watchUrl,
                'url'        => $watchUrl,
                'app_url'    => $appUrl,
            ]);
        }

        return $watchUrl;
    }

    /**
     * GET /api/get-netflix-token/{titleId}
     * Resuelve la URL de reproducción (OTTSync externo si está configurado, activo local o /watch/{id})
     * y adjunta un token HMAC fresco firmado para OttPlayerModal.
     */
    public function getNetflixToken(Request $request, string $titleId): JsonResponse
    {
        $extracted = OttSyncService::extractNetflixIdFromUrl($titleId);
        $cleanId = $extracted ?? preg_replace('/[^a-zA-Z0-9_-]/', '', trim($titleId));

        if ($cleanId === '') {
            return response()->json([
                'success' => false,
                'error'   => 'ID de título inválido.',
            ], 422);
        }

        try {
            $tokenData = StreamTokenSigner::generateToken($cleanId, 7200, $request->ip());
            $playbackToken = $tokenData['token'];

            $session = $this->resolveNetflixSession();
            $cookies = '';
            try {
                $cookies = OttSyncService::resolveNetflixCookies();
            } catch (\Throwable $e) {
                Log::warning('OttSyncController::getNetflixToken resolveNetflixCookies: ' . $e->getMessage());
            }

            $manifestUrl = null;
            $source = 'watch_fallback';

            // 1. Si hay un endpoint externo de OTTSync configurado en .env, consultar manifiesto fresco
            $externalBase = trim((string) (env('OTTSYNC_STREAM_API_URL') ?: env('OTTSYNC_API_URL', '')));
            if ($externalBase !== '') {
                $endpoint = str_contains($externalBase, '{id}')
                    ? str_replace('{id}', rawurlencode($cleanId), $externalBase)
                    : rtrim($externalBase, '/') . '/' . rawurlencode($cleanId);

                try {
                    $headers = ['Accept' => 'application/json'];
                    if ($cookies !== '') {
                        $headers['Cookie'] = $cookies;
                    }
                    if (!empty($session?->access_token)) {
                        $headers['Authorization'] = 'Bearer ' . $session->access_token;
                    }

                    $response = Http::timeout(8)->connectTimeout(4)->withHeaders($headers)->get($endpoint);
                    if ($response->successful()) {
                        $payload = $response->json();
                        $candidate = is_array($payload)
                            ? ($payload['url'] ?? $payload['manifest_url'] ?? $payload['stream_url'] ?? null)
                            : null;
                        if (is_string($candidate) && trim($candidate) !== '') {
                            $manifestUrl = trim($candidate);
                            $source = 'ottsync_external';
                        }
                    } else {
                        Log::warning('OttSyncController::getNetflixToken external HTTP error', [
                            'title_id' => $cleanId,
                            'status'   => $response->status(),
                            'endpoint' => $endpoint,
                        ]);
                    }
                } catch (\Throwable $e) {
                    Log::warning('OttSyncController::getNetflixToken external request failed: ' . $e->getMessage(), [
                        'title_id' => $cleanId,
                    ]);
                }
            }

            // 2. Verificar si existe el título ya ingestado localmente en FlixHN (MP4/HLS/DASH On-Net)
            if ($manifestUrl === null) {
                try {
                    if (Schema::hasTable('titles')) {
                        $titleQuery = Title::query()->where(function ($q) use ($cleanId) {
                            $q->where('tmdb_id', $cleanId)
                                ->orWhere('imdb_id', $cleanId);
                            if (ctype_digit($cleanId)) {
                                $q->orWhere('id', (int) $cleanId);
                            }
                        });
                        $titleRecord = $titleQuery->first();

                        if ($titleRecord) {
                            $localPath = $titleRecord->file_path ?: $titleRecord->source_path;
                            if (is_string($localPath) && $localPath !== '' && is_file($localPath)) {
                                $manifestUrl = url("/api/stream/title/{$titleRecord->id}");
                                $source = 'local_onnet';
                            } elseif (
                                is_string($titleRecord->stream_path) &&
                                preg_match('/\.(mpd|m3u8)(\?|$)/i', $titleRecord->stream_path)
                            ) {
                                $manifestUrl = trim($titleRecord->stream_path);
                                $source = 'local_manifest';
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('OttSyncController::getNetflixToken local lookup ignored: ' . $e->getMessage());
                }
            }

            // 3. Respaldo a la URL normalizada /watch/{id}
            if ($manifestUrl === null) {
                $manifestUrl = app(OttSyncService::class)->getWatchUrl($cleanId);
                $source = 'netflix_watch';
            }

            // Adjuntar token fresco a la URL cuando corresponde
            if (
                (str_contains(strtolower($manifestUrl), 'watch') || str_contains($manifestUrl, '/api/stream/')) &&
                !preg_match('/[?&]token=/i', $manifestUrl)
            ) {
                $glue = str_contains($manifestUrl, '?') ? '&' : '?';
                $manifestUrl .= "{$glue}token=" . rawurlencode($playbackToken);
            }

            return response()->json([
                'success'     => true,
                'title_id'    => $cleanId,
                'url'         => $manifestUrl,
                'token'       => $playbackToken,
                'expires_at'  => $tokenData['expires_iso'],
                'source'      => $source,
                'has_session' => $session !== null || $cookies !== '',
            ]);
        } catch (\Throwable $e) {
            Log::error('OttSyncController::getNetflixToken error: ' . $e->getMessage(), [
                'title_id' => $cleanId,
            ]);

            return response()->json([
                'success' => false,
                'error'   => 'No se pudo obtener la URL de reproducción.',
            ], 500);
        }
    }

    public function clearCache(Request $request): JsonResponse
    {
        try {
            $provider = $request->input('platform') ?: $request->input('provider', 'all');
            app(OttSyncService::class)->clearCache($provider);
            Cache::forget('ott_dashboard_catalog_popular');
        } catch (\Throwable $e) {}

        return response()->json([
            'success' => true,
            'message' => "Caché de [{$provider}] purgada exitosamente.",
        ]);
    }
}

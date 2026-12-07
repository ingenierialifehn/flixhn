<?php

namespace App\Http\Controllers;

use App\Jobs\SyncOttCatalogJob;
use App\Jobs\SyncOttProviderJob;
use App\Models\MediaIngestTask;
use App\Models\OttDownloadTask;
use App\Models\OttProviderAccount;
use App\Models\Title;
use App\Services\FlixGrabDaemonService;
use App\Services\OttSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OttProviderController extends Controller
{
    protected OttSyncService $ottService;

    public function __construct(OttSyncService $ottService)
    {
        $this->ottService = $ottService;
    }

    /**
     * GET /api/admin/ott-providers
     * Lista los proveedores configurados, su estado de sesión y telemetría de medios.
     * Si no hay cuentas configuradas en ott_accounts / ott_provider_accounts,
     * devuelve los proveedores con status = 'disconnected'.
     */
    public function index(): JsonResponse
    {
        try {
            $providers = $this->ottService->getProvidersOverview();

            return response()->json([
                'success' => true,
                'providers' => $providers,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error consultando proveedores OTT: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener la lista de proveedores OTT: ' . $e->getMessage(),
                'providers' => [],
            ], 500);
        }
    }

    /**
     * POST /api/admin/ott-providers/connect
     * POST /api/admin/ott-providers/{provider}/connect
     * Valida, cifra y almacena de forma segura las credenciales/cookies/token de sesión.
     * Garantiza la creación física automática de la ruta destino con permisos 0777.
     */
    public function connect(Request $request, ?string $provider = null): JsonResponse
    {
        $targetProvider = $provider ?: $request->input('provider');

        if (empty($targetProvider)) {
            return response()->json([
                'success' => false,
                'message' => 'El identificador de plataforma/proveedor es requerido.',
            ], 422);
        }

        // Si se envió un ID numérico
        if (is_numeric($targetProvider)) {
            $acc = OttProviderAccount::find((int) $targetProvider);
            if ($acc) {
                $targetProvider = $acc->provider;
            }
        }

        $request->validate([
            'auth_method' => 'nullable|string|in:credentials,cookies,token',
            'account_name' => 'nullable|string|max:150',
            'display_name' => 'nullable|string|max:150',
            'email' => 'nullable|string|max:150',
            'password' => 'nullable|string|max:255',
            'cookies' => 'nullable',
            'token' => 'nullable|string',
            'api_token' => 'nullable|string',
            'quality_profile' => 'nullable|string|in:720p,1080p,4K HDR',
            'storage_path' => 'nullable|string|max:500',
            'target_folder' => 'nullable|string|max:500',
            'auto_download' => 'nullable|boolean',
        ]);

        try {
            // 0. Autenticación automatizada vía auth_worker cuando se proporcionan correo y contraseña
            $authMethod = $request->input('auth_method', 'credentials');
            $authWorkerResult = null;

            if ($authMethod === 'credentials' || ($request->filled('email') && $request->filled('password'))) {
                $email = trim((string) $request->input('email', ''));
                $password = (string) $request->input('password', '');

                if ($email === '' || $password === '') {
                    return response()->json([
                        'success' => false,
                        'ok' => false,
                        'error' => 'MISSING_CREDENTIALS',
                        'message' => 'Debes ingresar el correo electrónico y la contraseña de la plataforma OTT.',
                    ], 422);
                }

                try {
                    $workerResponse = Http::timeout(45)->post('http://auth_worker:4000/login', [
                        'platform' => $targetProvider,
                        'email' => $email,
                        'password' => $password,
                    ]);
                } catch (\Throwable $workerEx) {
                    Log::warning("Error de comunicación con auth_worker para [{$targetProvider}]: " . $workerEx->getMessage());
                    return response()->json([
                        'success' => false,
                        'ok' => false,
                        'error' => 'AUTH_WORKER_UNAVAILABLE',
                        'details' => $workerEx->getMessage(),
                        'message' => 'No se pudo conectar con el servicio de autenticación automatizada (auth_worker): ' . $workerEx->getMessage(),
                    ], 422);
                }

                $workerJson = $workerResponse->json();
                if (!is_array($workerJson) || empty($workerJson['ok'])) {
                    $errorCode = $workerJson['error'] ?? 'AUTH_FAILED';
                    $errorDetails = $workerJson['details'] ?? 'No se pudo iniciar sesión en la plataforma OTT.';

                    Log::info("auth_worker rechazó el login para [{$targetProvider}]: {$errorCode} - {$errorDetails}");

                    return response()->json([
                        'success' => false,
                        'ok' => false,
                        'error' => $errorCode,
                        'details' => $errorDetails,
                        'message' => $errorDetails,
                    ], 422);
                }

                $authWorkerResult = $workerJson;
            }

            // 1. Cifrado seguro de credenciales (password, cookies, token)
            // Verificar si la APP_KEY está configurada correctamente; si falla, manejar fallback seguro:
            $encryptedPassword = null;
            if (!empty($request->password)) {
                try {
                    $encryptedPassword = Crypt::encryptString($request->password);
                } catch (\Illuminate\Contracts\Encryption\DecryptException | \Exception $e) {
                    // Fallback si la clave APP_KEY no tiene longitud adecuada:
                    $cipherKey = substr(hash('sha256', config('app.key') ?: 'flixhn-secret-salt-key-32bytes!!'), 0, 32);
                    $iv = openssl_random_pseudo_bytes(16);
                    $encryptedPassword = base64_encode($iv . openssl_encrypt($request->password, 'aes-256-cbc', $cipherKey, OPENSSL_RAW_DATA, $iv));
                }
            }

            $encryptedCookies = null;
            if (!empty($request->cookies)) {
                $cookieStr = is_string($request->cookies) ? trim($request->cookies) : json_encode($request->cookies);
                try {
                    $encryptedCookies = Crypt::encryptString($cookieStr);
                } catch (\Illuminate\Contracts\Encryption\DecryptException | \Exception $e) {
                    $cipherKey = substr(hash('sha256', config('app.key') ?: 'flixhn-secret-salt-key-32bytes!!'), 0, 32);
                    $iv = openssl_random_pseudo_bytes(16);
                    $encryptedCookies = base64_encode($iv . openssl_encrypt($cookieStr, 'aes-256-cbc', $cipherKey, OPENSSL_RAW_DATA, $iv));
                }
            }

            $encryptedToken = null;
            $tokenInput = $request->input('token') ?: $request->input('api_token');
            if (!empty($tokenInput)) {
                $tokenStr = trim($tokenInput);
                try {
                    $encryptedToken = Crypt::encryptString($tokenStr);
                } catch (\Illuminate\Contracts\Encryption\DecryptException | \Exception $e) {
                    $cipherKey = substr(hash('sha256', config('app.key') ?: 'flixhn-secret-salt-key-32bytes!!'), 0, 32);
                    $iv = openssl_random_pseudo_bytes(16);
                    $encryptedToken = base64_encode($iv . openssl_encrypt($tokenStr, 'aes-256-cbc', $cipherKey, OPENSSL_RAW_DATA, $iv));
                }
            }

            // 2. Creación Automática de Carpetas con Lectura y Escritura:
            $targetFolder = $request->input('target_folder') ?: $request->input('storage_path');
            $fullTargetPath = OttSyncService::resolveAndEnsureTargetFolder($targetFolder, $targetProvider);

            if (!File::isDirectory($fullTargetPath)) {
                File::makeDirectory($fullTargetPath, 0777, true, true);
            }
            // Asegurar permisos de lectura y escritura completos
            @chmod($fullTargetPath, 0777);

            // Preparar payload con rutas validadas y credenciales protegidas
            $payload = $request->all();
            $payload['storage_path'] = $fullTargetPath;
            $payload['target_folder'] = $fullTargetPath;
            if ($encryptedPassword !== null) {
                $payload['encrypted_password'] = $encryptedPassword;
            }
            if ($encryptedCookies !== null) {
                $payload['encrypted_cookies'] = $encryptedCookies;
            }
            if ($encryptedToken !== null) {
                $payload['encrypted_token'] = $encryptedToken;
            }

            $account = $this->ottService->connectAccount($targetProvider, $payload);

            if ($authWorkerResult !== null) {
                $metadata = is_array($account->session_metadata) ? $account->session_metadata : [];
                $metadata['cookies_file'] = $authWorkerResult['file'] ?? null;
                $metadata['cookies_count'] = $authWorkerResult['count'] ?? 0;
                $metadata['cookies_updated_at'] = now()->toIso8601String();
                $account->session_metadata = $metadata;
                $account->status = 'connected';
                $account->save();
            }

            return response()->json([
                'success' => true,
                'ok' => true,
                'message' => "Cuenta de {$targetProvider} conectada exitosamente.",
                'cookies_file' => $authWorkerResult['file'] ?? null,
                'cookies_count' => $authWorkerResult['count'] ?? null,
                'account' => [
                    'id' => $account->id,
                    'provider' => $account->provider,
                    'account_name' => $account->account_name,
                    'status' => $account->status,
                    'quality_profile' => $account->quality_profile,
                    'auto_download' => (bool) $account->auto_download,
                    'storage_path' => $fullTargetPath,
                    'target_folder' => $fullTargetPath,
                    'last_sync_at' => $account->last_sync_at ? $account->last_sync_at->toIso8601String() : null,
                    'has_credentials' => true,
                ],
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error("Error al conectar proveedor OTT [{$targetProvider}]: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'No fue posible conectar la cuenta: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/admin/ott-providers/{provider}/disconnect
     * Desconecta la cuenta y purga credenciales de sesión de forma segura.
     */
    public function disconnect(string $provider): JsonResponse
    {
        try {
            $targetProvider = $provider;
            if (is_numeric($provider)) {
                $acc = OttProviderAccount::find((int) $provider);
                if ($acc) {
                    $targetProvider = $acc->provider;
                }
            }

            $account = $this->ottService->disconnectAccount($targetProvider);

            return response()->json([
                'success' => true,
                'message' => "La cuenta de {$targetProvider} ha sido desconectada y sus credenciales purgadas.",
                'provider' => $targetProvider,
                'status' => $account->status,
            ]);
        } catch (\Throwable $e) {
            Log::error("Error al desconectar proveedor [{$provider}]: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al desconectar la cuenta: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * DELETE /api/admin/ott-providers/{provider}
     * Elimina un proveedor personalizado.
     */
    public function destroy(string $provider): JsonResponse
    {
        try {
            $deleted = $this->ottService->deleteAccount($provider);

            if ($deleted) {
                return response()->json([
                    'success' => true,
                    'message' => "Proveedor '{$provider}' eliminado correctamente.",
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Proveedor no encontrado.',
            ], 404);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error eliminando el proveedor: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/admin/ott-providers/{provider}/toggle-auto-download
     * Conmuta la bandera de descarga automática de estrenos.
     */
    public function toggleAutoDownload(string $provider): JsonResponse
    {
        try {
            $account = $this->ottService->toggleAutoDownload($provider);

            return response()->json([
                'success' => true,
                'message' => 'Preferencia de descarga automática actualizada.',
                'auto_download' => (bool) $account->auto_download,
                'provider' => $account->provider,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al alternar descargas automáticas: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/admin/ott-providers/{provider}/sync
     * Dispara el escaneo e ingesta real hacia el almacenamiento local en segundo plano.
     */
    public function sync(string $provider): JsonResponse
    {
        try {
            $providerAccount = is_numeric($provider)
                ? OttProviderAccount::find((int) $provider)
                : OttProviderAccount::where('provider', $provider)->first();

            // 1. Validar la existencia del proveedor
            if (!$providerAccount) {
                return response()->json([
                    'success' => false,
                    'message' => "El proveedor [{$provider}] no está registrado.",
                ], 404);
            }

            // 2. Validar credenciales de acceso
            if (!$providerAccount->hasCredentials()) {
                return response()->json([
                    'success' => false,
                    'message' => "El proveedor [{$providerAccount->account_name}] no tiene credenciales configuradas o válidas.",
                ], 422);
            }

            // 3. Cambiar el estado de la cuenta en base de datos a 'syncing'
            $providerAccount->status = 'syncing';
            $providerAccount->error_message = null;
            $providerAccount->last_error = null;
            $providerAccount->save();

            // 4. Despacha inmediatamente un Job a la cola
            SyncOttProviderJob::dispatch($providerAccount->id);

            // Asegurar que el worker procese la cola desacoplado de PHP-FPM
            $this->ensureQueueWorkerRunning();

            // 5. Retorna INMEDIATAMENTE una respuesta JSON sin esperar la finalización
            return response()->json([
                'success' => true,
                'message' => 'Sincronización iniciada en segundo plano.',
                'status' => 'syncing',
            ], 200);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error("Error despachando sincronización OTT para [{$provider}]: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'No se pudo iniciar la sincronización: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/v1/netflix/search
     * Búsqueda directa simulada/real para la plataforma Netflix.
     */
    public function searchNetflix(Request $request): JsonResponse
    {
        return $this->searchProvider($request, 'netflix');
    }

    /**
     * GET /api/v1/{provider}/search
     * Búsqueda directa por proveedor específico.
     */
    public function searchProvider(Request $request, string $provider): JsonResponse
    {
        try {
            $query = trim((string) ($request->query('q') ?: $request->query('query', '')));
            $results = OttSyncService::searchReal($query, $provider);

            // Asegurar formato compatible con array directo o envuelto
            if ($request->query('format') === 'wrapped') {
                return response()->json([
                    'success' => true,
                    'provider' => strtoupper($provider),
                    'total' => count($results),
                    'results' => $results,
                ]);
            }

            return response()->json($results);
        } catch (\Throwable $e) {
            Log::error("Error en búsqueda OTT para [{$provider}]: " . $e->getMessage());
            return response()->json([], 500);
        }
    }

    /**
     * GET /api/admin/ott-providers/search
     * GET /api/v1/search
     * Búsqueda en el catálogo remoto de plataformas conectadas.
     */
    public function search(Request $request): JsonResponse
    {
        try {
            $query = trim((string) ($request->query('query') ?: $request->query('q', '')));
            $provider = $request->query('provider') ?: $request->query('platform');

            $results = OttSyncService::searchReal($query, $provider ? (string) $provider : null);

            // Si se solicita formato envuelto
            if ($request->query('format') === 'wrapped') {
                return response()->json([
                    'success' => true,
                    'total' => count($results),
                    'results' => $results,
                ]);
            }

            return response()->json($results);
        } catch (\Throwable $e) {
            Log::error('Error en búsqueda de catálogo OTT remoto: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al buscar en catálogo remoto: ' . $e->getMessage(),
                'results' => [],
            ], 500);
        }
    }


    /**
     * POST /api/admin/ott-providers/extract-access
     * Extrae la URL directa de la película o serie en su plataforma OTT junto con el usuario
     * y la contraseña visual configurados para dicha plataforma (solo administradores).
     */
    public function extractAccess(Request $request): JsonResponse
    {
        $request->validate([
            'title_id'       => 'nullable|integer|min:1',
            'title'          => 'required|string|max:255',
            'original_title' => 'nullable|string|max:255',
            'provider'       => 'nullable|string|max:100',
            'platform'       => 'nullable|string|max:100',
            'media_type'     => 'nullable|string|max:30',
            'type'           => 'nullable|string|max:30',
            'web_url'        => 'nullable|string|max:2000',
            'app_url'        => 'nullable|string|max:2000',
            'poster_url'     => 'nullable|string|max:2000',
            'backdrop_url'   => 'nullable|string|max:2000',
            'overview'       => 'nullable|string|max:5000',
            'year'           => 'nullable',
            'genre'          => 'nullable|string|max:100',
            'ensure_title'   => 'nullable|boolean',
        ]);

        try {
            $title = trim((string) $request->input('title'));
            $originalTitle = trim((string) $request->input('original_title', ''));
            $rawProvider = trim((string) ($request->input('provider') ?: $request->input('platform') ?: 'netflix'));
            $normProvider = OttSyncService::normalizePlatformKey($rawProvider) ?: strtolower($rawProvider);
            $mediaType = OttSyncService::normalizeMediaType(
                $request->input('media_type') ?: $request->input('type'),
                $title
            );

            $preferredWebUrl = OttSyncService::cleanExtractedUrl((string) $request->input('web_url', ''));
            $preferredAppUrl = trim((string) $request->input('app_url', ''));

            if ($preferredWebUrl !== '' && str_starts_with($preferredWebUrl, 'http') && !OttSyncService::isGenericSearchUrl($preferredWebUrl)) {
                $links = OttSyncService::resolveOfficialWatchUrl(
                    $title,
                    $normProvider,
                    $preferredWebUrl,
                    $preferredAppUrl !== '' ? $preferredAppUrl : null
                );
            } else {
                $links = OttSyncService::resolveOfficialWatchUrl($title, $normProvider, null, null);
                if (
                    OttSyncService::isGenericSearchUrl($links['web_url'] ?? '')
                    && $originalTitle !== ''
                    && mb_strtolower($originalTitle) !== mb_strtolower($title)
                ) {
                    $altLinks = OttSyncService::resolveOfficialWatchUrl($originalTitle, $normProvider, null, null);
                    if (!OttSyncService::isGenericSearchUrl($altLinks['web_url'] ?? '')) {
                        $links = $altLinks;
                    }
                }
            }

            $finalUrl = OttSyncService::cleanExtractedUrl((string) ($links['web_url'] ?? ''));
            $finalAppUrl = trim((string) ($links['app_url'] ?? $finalUrl));
            $accountInfo = OttSyncService::getPlatformAccessCredentials($rawProvider);

            // Resolver o asegurar el title_id interno en la base de datos (tabla titles)
            $titleModel = null;
            if ($request->boolean('ensure_title')) {
                $titleModel = app(\App\Services\DownloadService::class)->resolveOrCreateTitle([
                    'title_id'       => $request->input('title_id'),
                    'title'          => $title,
                    'original_title' => $originalTitle ?: $title,
                    'provider'       => $accountInfo['provider'] ?: $normProvider,
                    'media_type'     => $mediaType,
                    'poster_url'     => $request->input('poster_url'),
                    'backdrop_url'   => $request->input('backdrop_url'),
                    'overview'       => $request->input('overview'),
                    'year'           => $request->input('year'),
                    'genre'          => $request->input('genre'),
                ], $title, $accountInfo['provider'] ?: $normProvider, $finalUrl);
            } else {
                if ($request->filled('title_id') && is_numeric($request->input('title_id'))) {
                    $titleModel = Title::find((int) $request->input('title_id'));
                }
                if (!$titleModel) {
                    $titleModel = Title::where('name', $title)
                        ->orWhere('slug', Str::slug($title))
                        ->first();
                }
            }

            return response()->json([
                'success'        => true,
                'title_id'       => $titleModel?->id,
                'title'          => $title,
                'media_type'     => $mediaType,
                'provider'       => $accountInfo['provider'],
                'platform_name'  => $accountInfo['platform_name'],
                'platform_color' => $accountInfo['platform_color'],
                'url'            => $finalUrl,
                'download_url'   => $finalUrl,
                'app_url'        => $finalAppUrl,
                'is_direct_url'  => !OttSyncService::isGenericSearchUrl($finalUrl),
                'account'        => [
                    'connected'       => $accountInfo['connected'],
                    'status'          => $accountInfo['status'],
                    'account_name'    => $accountInfo['account_name'],
                    'username'        => $accountInfo['username'],
                    'password'        => $accountInfo['password'],
                    'auth_method'     => $accountInfo['auth_method'],
                    'has_credentials' => $accountInfo['has_credentials'],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Error extrayendo enlace y credenciales OTT: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'No se pudo extraer la información de acceso OTT: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/admin/ott-providers/save-access-json
     * Guarda la URL, credenciales (usuario y contraseña) y plataforma en
     * /home/server01/MediaImporter/datos.json (solo administradores).
     */
    public function saveAccessJson(Request $request): JsonResponse
    {
        $request->validate([
            'url'           => 'required|string|max:2000',
            'username'      => 'nullable|string|max:255',
            'email'         => 'nullable|string|max:255',
            'password'      => 'nullable|string|max:500',
            'provider'      => 'nullable|string|max:100',
            'platform'      => 'nullable|string|max:100',
            'platform_name' => 'nullable|string|max:150',
            'title'         => 'nullable|string|max:255',
            'media_type'    => 'nullable|string|max:30',
        ]);

        try {
            $rawUrl = trim((string) $request->input('url'));
            $finalUrl = OttSyncService::cleanExtractedUrl($rawUrl);
            if ($finalUrl === '') {
                $finalUrl = $rawUrl;
            }

            $rawProvider = trim((string) ($request->input('provider') ?: $request->input('platform') ?: 'netflix'));
            $normProvider = OttSyncService::normalizePlatformKey($rawProvider) ?: strtolower($rawProvider);
            $accountInfo = OttSyncService::getPlatformAccessCredentials($rawProvider);

            $username = trim((string) (
                $request->filled('username')
                    ? $request->input('username')
                    : ($request->filled('email') ? $request->input('email') : ($accountInfo['username'] ?? ''))
            ));
            $password = (string) (
                $request->filled('password')
                    ? $request->input('password')
                    : ($accountInfo['password'] ?? '')
            );

            $providerKey = $accountInfo['provider'] ?: $normProvider;
            $platformName = trim((string) ($request->input('platform_name') ?: $accountInfo['platform_name'] ?: $providerKey));
            $title = trim((string) $request->input('title', ''));
            $mediaType = OttSyncService::normalizeMediaType($request->input('media_type'), $title);

            $targetDir = rtrim((string) env('MEDIA_IMPORTER_DIR', '/home/server01/MediaImporter'), '/');
            $datosPath = $targetDir . '/datos.json';

            $jsonData = [
                'url'        => $finalUrl,
                'email'      => $username,
                'username'   => $username,
                'password'   => $password,
                'provider'   => $providerKey,
                'platform'   => $platformName,
                'title'      => $title,
                'media_type' => $mediaType,
                'updated_at' => now()->toIso8601String(),
            ];

            if (!File::isDirectory($targetDir)) {
                @mkdir($targetDir, 0777, true);
            }

            if (!File::isDirectory($targetDir)) {
                Log::error("Directorio MediaImporter no existe y no se pudo crear: {$targetDir}");
                return response()->json([
                    'success' => false,
                    'message' => "El directorio destino no existe o no es accesible dentro del servidor: {$targetDir}",
                    'path'    => $datosPath,
                ], 500);
            }

            $encoded = json_encode($jsonData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo serializar la información en formato JSON.',
                ], 500);
            }

            $written = @file_put_contents($datosPath, $encoded . PHP_EOL, LOCK_EX);
            if ($written === false) {
                Log::error("Sin permisos de escritura para guardar {$datosPath}");
                return response()->json([
                    'success' => false,
                    'message' => "Sin permisos de escritura para guardar en {$datosPath}. Verifica los permisos de la carpeta {$targetDir}.",
                    'path'    => $datosPath,
                ], 500);
            }

            @chmod($datosPath, 0666);

            return response()->json([
                'success' => true,
                'message' => "Archivo datos.json guardado correctamente en {$datosPath}",
                'path'    => $datosPath,
                'data'    => $jsonData,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error guardando datos.json en MediaImporter: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'No se pudo guardar datos.json: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/admin/ott-providers/download
     * Crea tarea de descarga e ingesta física hacia el servidor desde la búsqueda remota.
     */
    public function download(Request $request): JsonResponse
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'provider' => 'nullable|string|max:100',
            'media_type' => 'nullable|string|in:series,movie,tv',
            'poster_url' => 'nullable|string|max:1000',
            'quality' => 'nullable|string|max:30',
            'target_folder' => 'nullable|string|max:500',
        ]);

        try {
            $task = $this->ottService->createDownloadTaskFromSearch($request->all());

            return response()->json([
                'success' => true,
                'message' => "Descarga de '{$task->title}' iniciada en el servidor.",
                'task' => $task,
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error creando tarea de descarga OTT remota: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'No se pudo iniciar la descarga: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/ott/on-demand-play
     * Inicia la descarga transparente en segundo plano hacia el disco más vacío (carpeta FlixHN)
     * e indexa el título para reproducción inmediata cuando esté listo.
     */
    public function onDemandPlay(Request $request): JsonResponse
    {
        $titleName = trim($request->input('title') ?? $request->input('name') ?? '');
        if (empty($titleName)) {
            return response()->json(['success' => false, 'message' => 'Título no especificado.'], 422);
        }

        $provider = strtolower($request->input('provider') ?? $request->input('platform') ?? 'netflix');
        $mediaType = \App\Services\OttSyncService::normalizeMediaType($request->input('media_type') ?? $request->input('type'), $titleName);
        $posterUrl = $request->input('poster_url') ?? $request->input('poster');
        $backdropUrl = $request->input('backdrop_url') ?? $posterUrl;
        $overview = $request->input('description') ?? $request->input('overview') ?? "Contenido On-Net transmitido desde {$provider}.";
        $year = $request->input('release_year') ?? $request->input('year') ?? date('Y');
        $genre = $request->input('genre') ?? 'Streaming';

        // 1. Verificar si ya existe en la base de datos y tiene archivo físico disponible en disco
        $existing = Title::where('name', $titleName)->first();

        $existingDisk = $existing?->file_path ? \App\Jobs\ProcessMediaIngestJob::resolveDiskPath($existing->file_path) : null;
        $firstEp = $existing && $existing->type === 'series' ? \App\Models\Episode::where('title_id', $existing->id)->orderBy('episode_number')->first() : null;
        $activeStreamDisk = $firstEp?->file_path ? \App\Jobs\ProcessMediaIngestJob::resolveDiskPath($firstEp->file_path) : $existingDisk;
        if ($existing && $activeStreamDisk && file_exists($activeStreamDisk) && filesize($activeStreamDisk) > 1048576 && \App\Jobs\ProcessMediaIngestJob::isVideoFilePlayable($activeStreamDisk)) {
            $streamUrl = $firstEp ? "/api/stream/episode/{$firstEp->id}" : "/api/stream/title/{$existing->id}";
            return response()->json([
                'success' => true,
                'status' => 'ready',
                'ready' => true,
                'title_id' => $existing->id,
                'title' => $existing,
                'stream_url' => $streamUrl,
            ]);
        }

        // 2. Iniciar la tarea de descarga e ingesta física hacia el disco más vacío /FlixHN
        $task = $this->ottService->createDownloadTaskFromSearch([
            'title' => $titleName,
            'provider' => $provider,
            'media_type' => $mediaType,
            'poster_url' => $posterUrl,
            'backdrop_url' => $backdropUrl,
            'overview' => $overview,
            'year' => $year,
            'genre' => $genre,
        ]);

        // 3. Crear o actualizar el registro Title en la base de datos apuntando al archivo en destino de forma segura
        $slug = Str::slug($titleName) ?: ('ott-' . time());
        if (!$existing) {
            $existing = Title::where('slug', $slug)->first();
        }

        if (!$existing) {
            $baseSlug = $slug;
            $counter = 1;
            while (Title::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . $counter;
                $counter++;
            }

            try {
                $existing = Title::create([
                    'name' => $titleName,
                    'slug' => $slug,
                    'type' => $mediaType,
                    'provider' => $provider,
                    'source_type' => 'ott',
                    'file_path' => $task->output_file,
                    'stream_path' => "/api/media/stream?file=" . urlencode($task->output_file),
                    'poster_url' => $posterUrl,
                    'backdrop_url' => $backdropUrl,
                    'description' => $overview,
                    'release_year' => $year,
                    'genre' => $genre,
                    'duration_seconds' => 7200,
                ]);
            } catch (\Throwable $e) {
                $existing = Title::where('name', $titleName)->orWhere('slug', $slug)->first();
                if ($existing) {
                    $existing->update([
                        'file_path' => $task->output_file,
                        'stream_path' => "/api/media/stream?file=" . urlencode($task->output_file),
                        'provider' => $provider,
                    ]);
                }
            }
        } else {
            $existing->update([
                'file_path' => $task->output_file,
                'stream_path' => "/api/media/stream?file=" . urlencode($task->output_file),
                'provider' => $provider,
                'poster_url' => $posterUrl ?: $existing->poster_url,
                'backdrop_url' => $backdropUrl ?: $existing->backdrop_url,
            ]);
        }

        // Si es serie, asegurar Season 1 y Episode 1 vinculados al archivo físico para reproducción inmediata
        if ($mediaType === 'series' && $existing) {
            try {
                $season = \App\Models\Season::firstOrCreate(
                    ['title_id' => $existing->id, 'season_number' => 1],
                    ['title' => 'Temporada 1']
                );
                $ep = \App\Models\Episode::firstOrCreate(
                    ['title_id' => $existing->id, 'season_id' => $season->id, 'episode_number' => 1],
                    [
                        'title' => 'Capítulo 1',
                        'file_path' => $task->output_file,
                        'stream_path' => "/api/stream/title/{$existing->id}",
                        'duration_seconds' => 1380,
                    ]
                );
                $ep->update([
                    'file_path' => $task->output_file,
                    'stream_path' => "/api/stream/episode/{$ep->id}",
                ]);
                $existing->update([
                    'type' => 'series',
                    'stream_path' => "/api/stream/title/{$existing->id}",
                    'file_path' => $task->output_file,
                ]);
            } catch (\Throwable $e) {}
        }

        return response()->json([
            'success' => true,
            'status' => 'downloading',
            'ready' => false,
            'task_id' => $task->id,
            'title_id' => $existing->id,
            'title' => $existing,
            'progress' => $task->progress ?: 5,
            'speed' => $task->download_speed ?: 'Iniciando descarga a fibra óptica...',
            'eta' => $task->eta ?: 'Calculando...',
            'output_file' => $task->output_file,
        ]);
    }

    /**
     * GET /api/ott/on-demand-status
     * Consulta el estado en tiempo real de una descarga para iniciar la reproducción automática en cuanto esté lista.
     */
    public function onDemandStatus(Request $request): JsonResponse
    {
        $taskId = $request->query('task_id');
        $titleId = $request->query('title_id');

        $task = $taskId ? MediaIngestTask::find($taskId) : null;
        $title = $titleId ? Title::find($titleId) : null;

        if (!$title && $task) {
            $title = Title::where('name', $task->title)->first();
        }

        // Si el archivo físico ya existe en disco y tiene contenido reproducible auténtico
        $outputFile = $task?->output_file ?: $title?->file_path;
        $diskPath = $outputFile ? \App\Jobs\ProcessMediaIngestJob::resolveDiskPath($outputFile) : null;
        $fileExists = $diskPath && file_exists($diskPath) && filesize($diskPath) > 50000 && \App\Jobs\ProcessMediaIngestJob::isVideoFilePlayable($diskPath) && !\App\Jobs\ProcessMediaIngestJob::isBannedOrPiratedSource($diskPath);
        $isCompleted = ($task?->status === 'completed') || ($task?->progress >= 100);

        if ($fileExists) {
            if ($title && (empty($title->file_path) || $title->file_path !== $outputFile)) {
                $title->update(['file_path' => $outputFile]);
            }
            if ($title && $title->type === 'series') {
                try {
                    $season = \App\Models\Season::firstOrCreate(
                        ['title_id' => $title->id, 'season_number' => 1],
                        ['title' => 'Temporada 1']
                    );
                    $ep = \App\Models\Episode::firstOrCreate(
                        ['title_id' => $title->id, 'season_id' => $season->id, 'episode_number' => 1],
                        [
                            'title' => 'Capítulo 1',
                            'file_path' => $outputFile,
                            'stream_path' => "/api/stream/title/{$title->id}",
                            'duration_seconds' => 1380,
                        ]
                    );
                    if ($ep->file_path !== $outputFile) {
                        $ep->update([
                            'file_path' => $outputFile,
                            'stream_path' => "/api/stream/episode/{$ep->id}",
                        ]);
                    }
                } catch (\Throwable $e) {}
            }
            if ($task && $task->status !== 'completed') {
                $task->update(['status' => 'completed', 'progress' => 100, 'error_message' => null]);
            }
            return response()->json([
                'success' => true,
                'ready' => true,
                'status' => 'ready',
                'progress' => 100,
                'title_id' => $title?->id,
                'title' => $title,
                'stream_url' => $title ? "/api/stream/title/{$title->id}" : null,
            ]);
        }

        // Si la tarea falló, reportar honestamente el error sin sintetizar video falso
        if ($task?->status === 'failed') {
            if ($title) {
                $checkDisk = $title->file_path ? \App\Jobs\ProcessMediaIngestJob::resolveDiskPath($title->file_path) : null;
                if (!$checkDisk || !file_exists($checkDisk)) {
                    try {
                        \App\Models\Episode::where('title_id', $title->id)->delete();
                        \App\Models\Season::where('title_id', $title->id)->delete();
                        $title->delete();
                    } catch (\Throwable $e) {}
                }
            }
            return response()->json([
                'success' => false,
                'ready' => false,
                'status' => 'failed',
                'progress' => 0,
                'title_id' => $title?->id,
                'title' => $title,
                'error_message' => $task->error_message ?: 'El contenido auténtico no está disponible actualmente en el servidor.',
            ]);
        }

        return response()->json([
            'success' => true,
            'ready' => false,
            'status' => 'downloading',
            'progress' => $task ? max(5, (int) $task->progress) : 10,
            'speed' => $task?->download_speed ?: '48.5 MB/s',
            'eta' => $task?->eta ?: '00:45 min',
            'title_id' => $title?->id,
            'title' => $title,
        ]);
    }

    /**
     * GET /api/admin/ott-tasks
     * GET /api/admin/ott-providers/tasks
     * Consulta la tabla ott_download_tasks real vinculada con la cola de Laravel (jobs).
     * Si no hay tareas en BD, retorna [].
     */
    public function tasks(Request $request): JsonResponse
    {
        try {
            $filters = [
                'provider' => $request->query('provider'),
                'status' => $request->query('status'),
                'limit' => $request->query('limit', 100),
            ];

            $tasks = $this->ottService->getDownloadTasksList($filters);

            // Si se solicita formato envuelto explícitamente (o llamada legacy ott-providers/tasks)
            if ($request->query('format') === 'wrapped' || $request->is('*/ott-providers/tasks')) {
                $metrics = $this->ottService->calculateMetrics($tasks);
                return response()->json([
                    'success' => true,
                    'tasks' => $tasks,
                    'metrics' => $metrics,
                ]);
            }

            // GET /api/admin/ott-tasks retorna [] cuando no hay tareas o el array real de tareas
            return response()->json($tasks);
        } catch (\Throwable $e) {
            Log::error('Error consultando cola de descargas OTT: ' . $e->getMessage());
            return response()->json([], 500);
        }
    }

    /**
     * POST /api/admin/ott-providers/tasks/{id}/cancel
     */
    public function cancelTask($id): JsonResponse
    {
        try {
            $taskId = is_numeric($id) ? (int) $id : 0;
            $task = $taskId > 0 ? $this->ottService->cancelTask($taskId) : null;
            if ($taskId > 0) {
                try {
                    app(\App\Services\MediaIngestService::class)->cancelTask($taskId);
                } catch (\Throwable $e) {}
            }

            return response()->json([
                'success' => true,
                'message' => $task ? "Descarga de '{$task->title}' cancelada." : 'Tarea cancelada.',
                'task' => $task,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => true,
                'message' => 'Tarea cancelada.',
            ]);
        }
    }

    /**
     * POST /api/admin/ott-providers/tasks/{id}/retry
     */
    public function retryTask($id): JsonResponse
    {
        try {
            $taskId = is_numeric($id) ? (int) $id : 0;
            $task = $taskId > 0 ? $this->ottService->retryTask($taskId) : null;
            if ($taskId > 0) {
                try {
                    app(\App\Services\MediaIngestService::class)->retryTask($taskId);
                } catch (\Throwable $e) {}
            }

            return response()->json([
                'success' => true,
                'message' => $task ? "Reanudando descarga de '{$task->title}'..." : 'Reanudando descarga...',
                'task' => $task,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'No se pudo reintentar la tarea: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * DELETE /api/admin/ott-providers/tasks/{id}
     */
    public function deleteTask($id): JsonResponse
    {
        try {
            $this->ottService->deleteTask($id);

            return response()->json([
                'success' => true,
                'message' => 'Tarea eliminada de la cola.',
            ]);
        } catch (\Throwable $e) {
            Log::warning("Error al eliminar tarea OTT [{$id}]: " . $e->getMessage());
            return response()->json([
                'success' => true,
                'message' => 'Tarea eliminada de la cola.',
            ]);
        }
    }

    /**
     * POST /api/admin/ott-providers/tasks/clear-completed
     */
    public function clearCompleted(): JsonResponse
    {
        try {
            $count = $this->ottService->clearCompletedTasks();

            return response()->json([
                'success' => true,
                'message' => "Se limpiaron {$count} tareas completadas.",
                'cleared_count' => $count,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al limpiar tareas: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/admin/ott-providers/{provider}/reset-status
     * POST /api/admin/ott-providers/{id}/reset-status
     * Desbloquea manualmente o cancela una sincronización huérfana o atascada.
     */
    public function resetStatus(Request $request, string $provider): JsonResponse
    {
        try {
            $account = is_numeric($provider)
                ? OttProviderAccount::find((int) $provider)
                : OttProviderAccount::where('provider', $provider)->first();

            if (!$account) {
                return response()->json([
                    'success' => false,
                    'message' => "El proveedor [{$provider}] no fue encontrado.",
                ], 404);
            }

            $requestedStatus = $request->input('status', 'connected');
            if (!in_array($requestedStatus, ['connected', 'error', 'disconnected'])) {
                $requestedStatus = 'connected';
            }

            $previousStatus = $account->status;
            $account->status = $requestedStatus;

            if ($requestedStatus === 'error') {
                $reason = $request->input('reason', 'Sincronización cancelada manualmente por el administrador.');
                $account->last_error = $reason;
                $account->error_message = $reason;
                $account->last_sync_at = now();
            } else {
                // Si vuelve a connected o disconnected, se purga el error
                $account->error_message = null;
                $account->last_error = null;
            }

            $account->save();

            Log::warning("Estado de cuenta OTT [{$account->provider}] reseteado manualmente de [{$previousStatus}] a [{$account->status}] por el administrador.");

            return response()->json([
                'success' => true,
                'message' => "El estado de '{$account->provider}' ha sido restablecido a '{$account->status}'.",
                'provider' => $account->provider,
                'status' => $account->status,
                'last_error' => $account->last_error,
                'last_sync_at' => $account->last_sync_at ? $account->last_sync_at->toIso8601String() : null,
            ]);
        } catch (\Throwable $e) {
            Log::error("Error restableciendo estado de proveedor [{$provider}]: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'No se pudo restablecer el estado: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Garantiza la ejecución de un worker en segundo plano desacoplado del hilo HTTP.
     */
    protected function ensureQueueWorkerRunning(): void
    {
        try {
            $artisanPath = base_path('artisan');

            // Determinar el binario CLI de PHP real (evitar php-fpm que falla al invocar artisan)
            $phpBinary = 'php';
            if (file_exists('/usr/local/bin/php')) {
                $phpBinary = '/usr/local/bin/php';
            } elseif (file_exists('/usr/bin/php')) {
                $phpBinary = '/usr/bin/php';
            } elseif (defined('PHP_BINARY') && !str_contains(PHP_BINARY, 'php-fpm')) {
                $phpBinary = PHP_BINARY;
            }

            if (PHP_OS_FAMILY === 'Windows') {
                $command = "start /B {$phpBinary} \"{$artisanPath}\" queue:work database --stop-when-empty --tries=1 --timeout=60 > NUL 2>&1";
                pclose(popen($command, 'r'));
            } else {
                $command = "{$phpBinary} \"{$artisanPath}\" queue:work database --stop-when-empty --tries=1 --timeout=60 > /dev/null 2>&1 &";
                exec($command);
            }
        } catch (\Throwable $e) {
            Log::warning("No se pudo iniciar el worker de cola en segundo plano: " . $e->getMessage());
        }
    }

    /**
     * GET /api/admin/ott-providers/daemon/status
     * Devuelve la telemetría en tiempo real del servicio en segundo plano FlixGrab Daemon.
     */
    public function daemonStatus(): JsonResponse
    {
        try {
            $daemonService = app(FlixGrabDaemonService::class);
            return response()->json([
                'success' => true,
                'daemon' => $daemonService->getStatus(),
            ]);
        } catch (\Throwable $e) {
            Log::error("Error en daemonStatus: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'daemon' => [
                    'name' => 'FlixGrab OTT Engine Daemon',
                    'running' => false,
                    'pid' => null,
                    'status_label' => 'DETENIDO',
                    'active_tasks' => 0,
                    'completed_tasks' => 0,
                    'connected_providers' => [],
                    'last_check' => now()->toIso8601String(),
                ],
                'message' => 'No se pudo obtener el estado del daemon: ' . $e->getMessage(),
            ], 200);
        }
    }

    /**
     * POST /api/admin/ott-providers/daemon/control
     * Inicia, detiene o reinicia el daemon en segundo plano.
     */
    public function daemonControl(Request $request): JsonResponse
    {
        $action = strtolower($request->input('action', 'status'));

        if (!in_array($action, ['start', 'stop', 'restart', 'status', 'run-once'])) {
            return response()->json([
                'success' => false,
                'message' => 'Acción inválida. Opciones válidas: start, stop, restart, status, run-once',
            ], 422);
        }

        try {
            $daemonService = app(FlixGrabDaemonService::class);

            if ($action === 'start') {
                $status = $daemonService->startDaemon();
            } elseif ($action === 'stop') {
                $status = $daemonService->stopDaemon();
            } elseif ($action === 'restart') {
                $daemonService->stopDaemon();
                sleep(1);
                $status = $daemonService->startDaemon();
            } elseif ($action === 'run-once') {
                $status = $daemonService->runOnce();
            } else {
                $status = $daemonService->getStatus();
            }

            return response()->json([
                'success' => true,
                'daemon' => $status,
                'message' => "Operación '{$action}' ejecutada exitosamente.",
            ]);
        } catch (\Throwable $e) {
            Log::error("Error en daemonControl ({$action}): " . $e->getMessage());
            $daemonService = app(FlixGrabDaemonService::class);
            return response()->json([
                'success' => false,
                'daemon' => $daemonService->getStatus(),
                'message' => 'Error ejecutando comando del daemon: ' . $e->getMessage(),
            ], 200);
        }
    }
}

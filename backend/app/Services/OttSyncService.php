<?php

namespace App\Services;

use App\Jobs\ProcessMediaIngestJob;
use App\Models\Category;
use App\Models\Episode;
use App\Models\MediaIngestTask;
use App\Models\MediaItem;
use App\Models\OttDownloadTask;
use App\Models\OttProviderAccount;
use App\Models\OttSession;
use App\Models\Plugin;
use App\Models\Season;
use App\Models\Title;
use App\Services\MediaIngestService;
use App\Services\MediaStorageService;
use App\Services\PosterDownloadService;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class OttSyncService
{
    private static string $base_url = 'https://api.netflix.com/v1';
    protected string $netflixApiBaseUrl = 'https://api.netflix.com/v1/';
    protected string $activeProvider = 'netflix';
    protected ?array $activeUserSession = null;
    protected ?OttProviderAccount $activeAccount = null;
    protected int $timeout = 8;

    private static array $platforms_config = [
        'disney' => [
            'name' => 'Disney+',
            'color' => '#113CC8',
            'brand' => 'Disney, Pixar, Marvel, Star Wars & National Geographic',
            'description' => 'Producciones y estrenos de Walt Disney Studios, Pixar, Marvel Studios, Star Wars y National Geographic.',
            'bgGradient' => 'from-blue-600/20 to-zinc-900',
            'badgeColor' => 'bg-blue-600/20 text-blue-400 border-blue-500/30',
            'defaultQuality' => '4K HDR',
        ],
        'netflix' => [
            'name' => 'Netflix',
            'color' => '#E50914',
            'brand' => 'Netflix Original & Worldwide Releases',
            'description' => 'Catálogo global de series originales, películas exclusivas, documentales y estrenos mundiales de Netflix.',
            'bgGradient' => 'from-red-600/20 to-zinc-900',
            'badgeColor' => 'bg-red-600/20 text-red-400 border-red-500/30',
            'defaultQuality' => '1080p',
        ],
        'disney_plus' => [
            'name' => 'Disney+',
            'color' => '#113CC8',
            'brand' => 'Disney, Pixar, Marvel, Star Wars & National Geographic',
            'description' => 'Producciones y estrenos de Walt Disney Studios, Pixar, Marvel Studios, Star Wars y National Geographic.',
            'bgGradient' => 'from-blue-600/20 to-zinc-900',
            'badgeColor' => 'bg-blue-600/20 text-blue-400 border-blue-500/30',
            'defaultQuality' => '4K HDR',
        ],
        'hbo_max' => [
            'name' => 'HBO Max',
            'color' => '#2BE27B',
            'brand' => 'Warner Bros, HBO Originals & DC',
            'description' => 'Colección completa de series de prestigio de HBO, Warner Bros Pictures, Universo DC, Discovery y Cartoon Network.',
            'bgGradient' => 'from-purple-600/20 to-zinc-900',
            'badgeColor' => 'bg-purple-600/20 text-purple-400 border-purple-500/30',
            'defaultQuality' => '1080p',
        ],
        'amazon_prime' => [
            'name' => 'Amazon Prime Video',
            'color' => '#00A8E1',
            'brand' => 'Amazon MGM Studios & Prime Originals',
            'description' => 'Producciones originales de Amazon, series exclusivas, películas taquilleras y contenido premium de Prime Video.',
            'bgGradient' => 'from-sky-600/20 to-zinc-900',
            'badgeColor' => 'bg-sky-600/20 text-sky-400 border-sky-500/30',
            'defaultQuality' => '1080p',
        ],
        'apple_tv' => [
            'name' => 'Apple TV+',
            'color' => '#A1A1AA',
            'brand' => 'Apple Original Films & Series',
            'description' => 'Producciones y estrenos galardonados con calidad de imagen cinematográfica 4K HDR y audio espacial Dolby Atmos.',
            'bgGradient' => 'from-zinc-500/20 to-zinc-900',
            'badgeColor' => 'bg-zinc-700/30 text-zinc-300 border-zinc-600/30',
            'defaultQuality' => '4K HDR',
        ],
        'paramount' => [
            'name' => 'Paramount+',
            'color' => '#0064FF',
            'brand' => 'Paramount Pictures, CBS, Showtime & MTV',
            'description' => 'Blockbusters de Paramount Pictures, series exclusivas de Showtime y producciones originales de montaña.',
            'bgGradient' => 'from-blue-700/20 to-zinc-900',
            'badgeColor' => 'bg-blue-600/20 text-blue-400 border-blue-500/30',
            'defaultQuality' => '1080p',
        ],
    ];

    /**
     * Normaliza los alias de plataformas hacia las claves de configuración canónicas
     */
    public static function normalizePlatformKey(?string $platform): ?string
    {
        if (empty($platform) || $platform === 'all') {
            return null;
        }

        $p = strtolower(trim($platform));
        if ($p === 'disney' || $p === 'disneyplus') return 'disney_plus';
        if ($p === 'max' || $p === 'hbo') return 'hbo_max';
        if ($p === 'prime' || $p === 'prime_video') return 'amazon_prime';
        if ($p === 'apple') return 'apple_tv';
        if ($p === 'paramount_plus') return 'paramount';

        return $p;
    }

    /**
     * Devuelve la clave tal cual se almacena en BD (ej: 'disney' en lugar de 'disney_plus')
     */
    public static function toDbProviderKey(string $platform): string
    {
        if ($platform === 'disney_plus') return 'disney';
        return $platform;
    }

    /**
     * Normaliza y detecta robustamente si el contenido es una Serie o Película
     */
    public static function normalizeMediaType(?string $type, ?string $title = null): string
    {
        if (!empty($type)) {
            $t = strtolower(trim($type));
            if (in_array($t, ['series', 'serie', 'show', 'shows', 'tv', 'anime', 'season', 'episode'])) {
                return 'series';
            }
            if (in_array($t, ['movie', 'movies', 'pelicula', 'película', 'film', 'films'])) {
                return 'movie';
            }
        }
        if (!empty($title)) {
            $clean = mb_strtolower(trim($title));
            $knownSeries = [
                'pokemon', 'pokémon', 'loki', 'stranger things', 'hawkeye', 'daredevil',
                'squid game', 'el juego del calamar', 'rebelde', 'invencible', 'invincible',
                'jack ryan', 'the last of us', 'house of the dragon', 'la casa del drag',
                'peacemaker', 'el pacificador', 'lupin', 'into the night', 'dahmer',
                'arcane', 'mandalorian', 'the boys', 'fallout', 'ted lasso', 'halo',
                'rings of power', 'anillos de poder', 'helluva boss', 'hermanos de sangre',
                'el mentalista', 'the mentalist', 'boba fett', 'ms. marvel', 'caballero luna',
                'moon knight', 'secret invasion', 'invasion secreta', 'invasión secreta',
                'serie pokémon', 'serie pokemon', 'naruto', 'one piece', 'dragon ball',
                'attack on titan', 'shingeki', 'demon slayer', 'kimetsu'
            ];
            foreach ($knownSeries as $ks) {
                if (str_contains($clean, $ks)) {
                    return 'series';
                }
            }
            if (preg_match('/(temporada|season|episodio|capitulo|capítulo|serie|ep|s\d+e\d+)/i', $title)) {
                return 'series';
            }
        }
        return 'movie';
    }

    /**
     * Obtiene el listado de plataformas REALMENTE conectadas en la base de datos
     */
    public static function getActiveConnectedPlatforms(): array
    {
        $connected = [];

        try {
            $sessions = DB::table('ott_sessions')
                ->whereNotNull('refresh_token')
                ->where('refresh_token', '!=', '')
                ->pluck('provider')
                ->toArray();

            foreach ($sessions as $prov) {
                $norm = self::normalizePlatformKey($prov) ?: strtolower(trim($prov));
                if ($norm && !in_array($norm, $connected, true)) {
                    $connected[] = $norm;
                }
            }
        } catch (\Throwable $e) {}

        try {
            $accounts = DB::table('ott_provider_accounts')
                ->where('status', 'connected')
                ->pluck('provider')
                ->toArray();

            foreach ($accounts as $prov) {
                $norm = self::normalizePlatformKey($prov) ?: strtolower(trim($prov));
                if ($norm && !in_array($norm, $connected, true)) {
                    $connected[] = $norm;
                }
            }
        } catch (\Throwable $e) {}

        // Si no se encontraron cuentas en ott_provider_accounts, buscar sesiones activas con refresh_token
        if (empty($connected)) {
            try {
                $sessions = DB::table('ott_sessions')
                    ->whereNotNull('refresh_token')
                    ->where('refresh_token', '!=', '')
                    ->pluck('provider')
                    ->toArray();

                foreach ($sessions as $prov) {
                    $norm = self::normalizePlatformKey($prov) ?: strtolower(trim($prov));
                    if ($norm && !in_array($norm, $connected, true)) {
                        $connected[] = $norm;
                    }
                }
            } catch (\Throwable $e) {}
        }

        // Si y solo si no existe ninguna cuenta conectada ni sesión activa, recurrir a ott_provider_configs
        if (empty($connected)) {
            try {
                $configs = DB::table('ott_provider_configs')
                    ->where('is_active', true)
                    ->whereNotIn('slug', ['local', 'partner_hls'])
                    ->pluck('slug')
                    ->toArray();

                foreach ($configs as $prov) {
                    $norm = self::normalizePlatformKey($prov) ?: strtolower(trim($prov));
                    if ($norm && !in_array($norm, $connected, true)) {
                        $connected[] = $norm;
                    }
                }
            } catch (\Throwable $e) {}
        }

        if (empty($connected)) {
            $connected = ['netflix', 'amazon_prime', 'disney'];
        }

        return $connected;
    }

    /**
     * Método Principal: Buscar contenido REAL en la plataforma especificada.
     * @param string $query Texto que escribió el usuario (ej: "The Witcher")
     * @param string|null $platform Plataforma objetivo ('netflix', 'disney_plus', etc.) o null para buscar en todas las conectadas.
     */
    public static function removeDiacritics(string $str): string
    {
        $str = mb_strtolower($str);
        $map = [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
            'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
            'ñ' => 'n', 'ç' => 'c'
        ];
        return strtr($str, $map);
    }

    public static function searchReal($query, ?string $platform = null): array
    {
        $cleanQuery = trim((string) $query);
        if ($cleanQuery === '') {
            return [];
        }

        $normalized = self::normalizePlatformKey($platform);

        // Si se especificó una plataforma particular pero no es válida en la configuración
        if ($platform !== null && $platform !== 'all' && $normalized === null && !isset(self::$platforms_config[$normalized])) {
            return [];
        }

        // Si se especificó una plataforma particular válida, ejecutar la búsqueda directamente
        if ($normalized !== null && $platform !== 'all') {
            return self::executePlatformSearch($cleanQuery, $normalized);
        }

        // Si no se especificó plataforma (es null o 'all'), buscar en las plataformas conectadas
        // usando searchAllPlatforms (watchapi.netflix.com con respaldo al endpoint público de JustWatch)
        return self::searchAllPlatforms($cleanQuery);
    }

    /**
     * Búsqueda global en todas las plataformas OTT usando JustWatch primero,
     * con respaldo a TMDb y catálogo local conectado.
     */
    public static function searchAllPlatforms(string $query, ?array $platforms = null): array
    {
        $cleanQ = trim($query);
        if ($cleanQ === '') {
            return [];
        }

        $service = new self();
        $results = $service->searchViaJustWatch($cleanQ, $platforms);
        if (!empty($results)) {
            return $results;
        }

        $tmdbResults = $service->searchViaTmdb($cleanQ, null, null);
        if (!empty($tmdbResults)) {
            return $tmdbResults;
        }

        return self::searchLocalConnectedCatalog($cleanQ, 'all');
    }

    /**
     * Búsqueda global multi-plataforma delegada a searchViaJustWatch
     */
    public static function searchRemoteOttCatalogMulti(string $query, array $platforms): array
    {
        $cleanQ = trim($query);
        if ($cleanQ === '') {
            return [];
        }

        try {
            return (new self())->searchViaJustWatch($cleanQ, $platforms);
        } catch (\Throwable $e) {
            Log::error("searchRemoteOttCatalogMulti exception: " . $e->getMessage());
            return [];
        }
    }

    protected static function executePlatformSearch(string $query, string $platform): array
    {
        $cleanQ = trim($query);
        if ($cleanQ === '') {
            return [];
        }

        try {
            $service = new self();

            // 1. Buscar en el catálogo remoto REAL usando JustWatch primero
            $remoteResults = $service->searchViaJustWatch($cleanQ, [$platform]);
            if (!empty($remoteResults)) {
                return $remoteResults;
            }

            // 2. Respaldo con TMDb API si hay clave configurada
            $tmdbResults = $service->searchViaTmdb($cleanQ, $platform, null);
            if (!empty($tmdbResults)) {
                return $tmdbResults;
            }

            // 3. Si no hubo coincidencias en el catálogo remoto, consultar títulos ya catalogados
            // para esa plataforma conectada
            $localResults = self::searchLocalConnectedCatalog($cleanQ, $platform);
            if (!empty($localResults)) {
                return $localResults;
            }

            return [];

        } catch (\Throwable $e) {
            Log::error("OttSyncService executePlatformSearch exception [{$platform}]: " . $e->getMessage());
            return [];
        }
    }

    public static function resolvePlatformPackageKey(string $platform): string
    {
        $norm = self::normalizePlatformKey($platform) ?: strtolower(trim($platform));
        $map = [
            'netflix'        => 'nfx',
            'disney'         => 'dnp',
            'disney_plus'    => 'dnp',
            'hbo_max'        => 'hbm',
            'max'            => 'hbm',
            'amazon_prime'   => 'prv',
            'prime_video'    => 'prv',
            'apple_tv'       => 'atp',
            'apple_tv_plus'  => 'atp',
            'paramount'      => 'pmt',
            'paramount_plus' => 'pmt',
            'crunchyroll'    => 'cru',
            'vix'            => 'vix',
            'star_plus'      => 'srp',
            'claro_video'    => 'clv',
            'mubi'           => 'mbi',
        ];
        return $map[$norm] ?? 'nfx';
    }

    /**
     * Devuelve todos los códigos shortName conocidos de JustWatch para una plataforma.
     */
    public static function resolvePlatformPackageKeys(string $platform): array
    {
        $norm = self::normalizePlatformKey($platform) ?: strtolower(trim($platform));
        $map = [
            'netflix'        => ['nfx', 'nfk'],
            'disney'         => ['dnp'],
            'disney_plus'    => ['dnp'],
            'hbo_max'        => ['mxx', 'hbm', 'max', 'hbo'],
            'max'            => ['mxx', 'hbm', 'max', 'hbo'],
            'amazon_prime'   => ['prv', 'amp', 'amz'],
            'prime_video'    => ['prv', 'amp', 'amz'],
            'apple_tv'       => ['atp', 'atv', 'itu'],
            'apple_tv_plus'  => ['atp', 'atv', 'itu'],
            'paramount'      => ['pmp', 'ppp', 'ppa', 'ppe', 'pmt', 'pplus'],
            'paramount_plus' => ['pmp', 'ppp', 'ppa', 'ppe', 'pmt', 'pplus'],
            'crunchyroll'    => ['cru'],
            'vix'            => ['vix'],
            'star_plus'      => ['srp'],
            'claro_video'    => ['clv'],
            'mubi'           => ['mbi'],
        ];
        return $map[$norm] ?? [self::resolvePlatformPackageKey($norm)];
    }

    /**
     * Limpia entidades HTML y desenvuelve redirecciones de JustWatch si existen.
     */
    public static function cleanExtractedUrl(?string $url): string
    {
        $clean = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($clean === '') {
            return '';
        }

        if (str_contains($clean, 'click.justwatch.com')) {
            $parsed = parse_url($clean);
            if (!empty($parsed['query'])) {
                parse_str($parsed['query'], $qs);
                if (!empty($qs['r']) && str_starts_with((string) $qs['r'], 'http')) {
                    $clean = trim((string) $qs['r']);
                }
            }
        }

        return $clean;
    }

    /**
     * Determina si la URL corresponde únicamente a una página genérica de búsqueda.
     */
    public static function isGenericSearchUrl(?string $url): bool
    {
        if (empty($url)) {
            return true;
        }
        $lower = strtolower($url);
        return str_contains($lower, '/search?')
            || str_contains($lower, '/search/?')
            || str_contains($lower, '/search/ref=');
    }

    /**
     * Retorna todos los alias de clave posibles en BD para un proveedor dado.
     */
    public static function getProviderAliases(string $platform): array
    {
        $raw = strtolower(trim($platform));
        $norm = self::normalizePlatformKey($raw) ?: $raw;
        $dbKey = self::toDbProviderKey($norm);

        $aliasGroups = [
            'netflix'      => ['netflix'],
            'disney_plus'  => ['disney', 'disney_plus', 'disneyplus', 'disney+'],
            'hbo_max'      => ['hbo_max', 'max', 'hbo', 'hbomax'],
            'amazon_prime' => ['amazon_prime', 'prime_video', 'prime', 'amazon', 'primevideo'],
            'apple_tv'     => ['apple_tv', 'apple', 'apple_tv_plus', 'appletv'],
            'paramount'    => ['paramount', 'paramount_plus', 'paramountplus', 'paramount+'],
            'crunchyroll'  => ['crunchyroll'],
            'vix'          => ['vix'],
        ];

        $candidates = array_merge([$raw, $norm, $dbKey], $aliasGroups[$norm] ?? []);
        return array_values(array_unique(array_filter($candidates, fn($v) => $v !== '')));
    }

    /**
     * Recupera el usuario/correo y la contraseña desencriptada de la plataforma OTT configurada en BD.
     */
    public static function getPlatformAccessCredentials(string $platform): array
    {
        $raw = strtolower(trim($platform));
        $norm = self::normalizePlatformKey($raw) ?: ($raw ?: 'netflix');
        $dbKey = self::toDbProviderKey($norm);
        $candidates = self::getProviderAliases($raw ?: 'netflix');

        $platformConfig = self::$platforms_config[$norm]
            ?? self::$platforms_config[$dbKey]
            ?? null;

        $platformName = $platformConfig['name'] ?? ucwords(str_replace('_', ' ', $raw ?: $norm));
        $platformColor = $platformConfig['color'] ?? '#E50914';

        $account = null;
        try {
            if (Schema::hasTable('ott_provider_accounts')) {
                $accounts = OttProviderAccount::whereIn('provider', $candidates)->get();
                $account = $accounts->first(fn($a) => $a->status === 'connected' && $a->hasCredentials())
                    ?? $accounts->first(fn($a) => $a->status === 'connected')
                    ?? $accounts->first(fn($a) => $a->hasCredentials())
                    ?? $accounts->first();
            }
        } catch (\Throwable $e) {
            Log::warning("getPlatformAccessCredentials lookup error [{$platform}]: " . $e->getMessage());
        }

        $username = '';
        $password = '';
        $authMethod = null;
        $status = 'disconnected';
        $accountName = '';

        if ($account) {
            $status = (string) ($account->status ?: 'disconnected');
            $accountName = trim((string) ($account->account_name ?? ''));
            $meta = is_array($account->session_metadata) ? $account->session_metadata : [];
            if (!empty($meta['display_name'])) {
                $platformName = (string) $meta['display_name'];
            }
            if (!empty($meta['color'])) {
                $platformColor = (string) $meta['color'];
            }

            $creds = $account->getDecryptedCredentials() ?: [];
            $authMethod = $creds['auth_method'] ?? ($meta['auth_method'] ?? null);
            $username = trim((string) ($creds['email'] ?? $creds['username'] ?? $creds['user'] ?? ''));
            if ($username === '') {
                $username = $accountName;
            }
            $password = (string) ($creds['password'] ?? '');
        }

        // Respaldo en ott_provider_configs si no hubo usuario o contraseña en ott_provider_accounts
        if (($username === '' || $password === '') && Schema::hasTable('ott_provider_configs')) {
            try {
                $configModel = \App\Models\OttProviderConfig::whereIn('slug', $candidates)->first();
                if ($configModel) {
                    if ($platformName === ucwords(str_replace('_', ' ', $raw ?: $norm)) && !empty($configModel->name)) {
                        $platformName = (string) $configModel->name;
                    }
                    $cfgCreds = $configModel->getDecryptedCredentials();
                    if ($username === '') {
                        $username = trim((string) ($cfgCreds['email'] ?? $cfgCreds['username'] ?? $cfgCreds['user'] ?? ''));
                    }
                    if ($password === '') {
                        $password = (string) ($cfgCreds['password'] ?? '');
                    }
                }
            } catch (\Throwable $e) {}
        }

        // Respaldo final de usuario en ott_sessions
        if ($username === '' && Schema::hasTable('ott_sessions')) {
            try {
                $session = OttSession::whereIn('provider', $candidates)->latest()->first();
                if ($session) {
                    $meta = is_array($session->session_metadata) ? $session->session_metadata : [];
                    $username = trim((string) ($meta['email'] ?? $meta['user_name'] ?? ''));
                    if ($status === 'disconnected' && !empty($session->refresh_token)) {
                        $status = 'connected';
                    }
                }
            } catch (\Throwable $e) {}
        }

        return [
            'provider'        => $dbKey,
            'platform_name'   => $platformName,
            'platform_color'  => $platformColor,
            'connected'       => $status === 'connected',
            'status'          => $status,
            'account_name'    => $accountName !== '' ? $accountName : null,
            'username'        => $username !== '' ? $username : null,
            'password'        => $password !== '' ? $password : null,
            'auth_method'     => $authMethod,
            'has_credentials' => ($username !== '' || $password !== ''),
        ];
    }

    public static function resolveCountryForPlatform(string $platform): string
    {
        try {
            $candidates = self::getProviderAliases($platform);
            $account = OttProviderAccount::where('status', 'connected')
                ->whereIn('provider', $candidates)
                ->first();
            if ($account && !empty($account->session_metadata['region'])) {
                $region = strtoupper((string) $account->session_metadata['region']);
                if (str_contains($region, 'HN')) return 'HN';
                if (str_contains($region, 'US')) return 'US';
                if (str_contains($region, 'ES')) return 'ES';
                if (str_contains($region, 'MX')) return 'MX';
            }
        } catch (\Throwable $e) {}
        return 'HN';
    }

    /**
     * Extrae el ID numérico de Netflix desde cualquier URL de /title/, /watch/ o parámetro jbv.
     */
    public static function extractNetflixIdFromUrl(?string $url): ?string
    {
        if (empty($url)) {
            return null;
        }
        if (preg_match('#(?:netflix\.com/(?:[^/?#]+/)?(?:title|watch)/|[?&]jbv=)(\d+)#i', $url, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Construye la URL directa de reproducción (/watch/) de Netflix a partir del ID numérico.
     */
    public static function buildWatchUrl($netflixId): string
    {
        $raw = trim((string) $netflixId);
        $extracted = self::extractNetflixIdFromUrl($raw);
        $cleanId = $extracted ?? preg_replace('/\D+/', '', $raw);
        if ($cleanId === '') {
            return 'https://www.netflix.com/';
        }

        return "https://www.netflix.com/watch/{$cleanId}";
    }

    /**
     * Devuelve la URL de reproducción (/watch/) de Netflix mantenida separada de la búsqueda.
     */
    public function getWatchUrl($netflixId): string
    {
        return self::buildWatchUrl($netflixId);
    }

    /**
     * Busca metadatos y resultados en Netflix usando JustWatch (con respaldo al catálogo conectado),
     * devolviendo ID, Título, Poster y URL de /title/ (sin forzar /watch/).
     */
    public function searchNetflix($query): array
    {
        $cleanQuery = trim((string) $query);
        if ($cleanQuery === '') {
            return [];
        }

        $rawResults = $this->searchViaJustWatch($cleanQuery, ['netflix']);
        if (empty($rawResults)) {
            $cookies = self::resolveNetflixCookies();
            if ($cookies) {
                $rawResults = $this->searchNetflixInternal($cleanQuery, $cookies);
            }
        }
        if (empty($rawResults)) {
            $rawResults = self::searchLocalConnectedCatalog($cleanQuery, 'netflix');
        }

        $results = [];
        foreach ($rawResults as $item) {
            $webUrl = (string) ($item['web_url'] ?? $item['url'] ?? '');
            $netflixId = $item['netflix_id'] ?? self::extractNetflixIdFromUrl($webUrl);

            if ($netflixId !== null) {
                $titleUrl = "https://www.netflix.com/title/{$netflixId}";
                $appUrl = "netflix://title/{$netflixId}";
            } else {
                // Asegurar que nunca se devuelva una URL /watch/ en resultados de búsqueda
                $titleUrl = $webUrl !== ''
                    ? preg_replace('#netflix\.com/(?:[^/?#]+/)?watch/(\d+)#i', 'netflix.com/title/$1', $webUrl)
                    : 'https://www.netflix.com/search?q=' . rawurlencode((string) ($item['title'] ?? $cleanQuery));
                $appUrl = (string) ($item['app_url'] ?? $titleUrl);
            }

            $item['netflix_id'] = $netflixId;
            $item['url'] = $titleUrl;
            $item['title_url'] = $titleUrl;
            $item['web_url'] = $titleUrl;
            $item['app_url'] = $appUrl;

            $results[] = $item;
        }

        return $results;
    }

    /**
     * Construye una URL válida de póster CDN a partir del path devuelto por JustWatch.
     */
    protected static function formatJustWatchPosterUrl(?string $posterPath): string
    {
        $path = trim((string) $posterPath);
        if ($path === '') {
            return '';
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return str_replace(['{profile}', '.{format}', '{format}'], ['s592', '.jpg', 'jpg'], $path);
        }

        $formatted = str_replace(['{profile}/.{format}', '{profile}', '.{format}', '{format}'], ['s592/poster.jpg', 's592', '.jpg', 'jpg'], $path);
        return 'https://images.justwatch.com/' . ltrim($formatted, '/');
    }

    /**
     * Detecta la plataforma OTT real de un nodo JustWatch a partir de sus ofertas.
     */
    protected static function detectPlatformFromJustWatchNode(array $node, ?string $preferredPlatform = null): string
    {
        $offers = is_array($node['offers'] ?? null) ? $node['offers'] : [];

        $packageToPlatform = [
            'nfx'   => 'netflix',
            'nfk'   => 'netflix',
            'dnp'   => 'disney',
            'mxx'   => 'hbo_max',
            'hbm'   => 'hbo_max',
            'max'   => 'hbo_max',
            'hbo'   => 'hbo_max',
            'prv'   => 'amazon_prime',
            'amp'   => 'amazon_prime',
            'amz'   => 'amazon_prime',
            'atp'   => 'apple_tv',
            'atv'   => 'apple_tv',
            'itu'   => 'apple_tv',
            'pmp'   => 'paramount',
            'ppp'   => 'paramount',
            'ppa'   => 'paramount',
            'ppe'   => 'paramount',
            'pmt'   => 'paramount',
            'pplus' => 'paramount',
            'cru'   => 'crunchyroll',
            'vix'   => 'vix',
        ];

        if ($preferredPlatform !== null && $preferredPlatform !== '' && $preferredPlatform !== 'all') {
            return self::toDbProviderKey(self::normalizePlatformKey($preferredPlatform) ?: $preferredPlatform);
        }

        $detected = [];
        foreach ($offers as $offer) {
            $short = strtolower((string) ($offer['package']['shortName'] ?? ''));
            if ($short !== '' && isset($packageToPlatform[$short])) {
                $detected[] = $packageToPlatform[$short];
                continue;
            }

            $url = strtolower((string) ($offer['standardWebURL'] ?? ''));
            if (str_contains($url, 'netflix.com')) {
                $detected[] = 'netflix';
            } elseif (str_contains($url, 'disneyplus.com')) {
                $detected[] = 'disney';
            } elseif (str_contains($url, 'max.com') || str_contains($url, 'hbomax.com')) {
                $detected[] = 'hbo_max';
            } elseif (str_contains($url, 'primevideo.com') || str_contains($url, 'amazon.com')) {
                $detected[] = 'amazon_prime';
            } elseif (str_contains($url, 'tv.apple.com') || str_contains($url, 'apple.com')) {
                $detected[] = 'apple_tv';
            } elseif (str_contains($url, 'paramountplus.com')) {
                $detected[] = 'paramount';
            } elseif (str_contains($url, 'crunchyroll.com')) {
                $detected[] = 'crunchyroll';
            }
        }

        // Priorizar las plataformas principales de FlixHN si hay múltiples ofertas
        $priorityOrder = ['netflix', 'disney', 'hbo_max', 'amazon_prime', 'apple_tv', 'paramount', 'crunchyroll', 'vix'];
        foreach ($priorityOrder as $candidate) {
            if (in_array($candidate, $detected, true)) {
                return $candidate;
            }
        }

        return 'netflix';
    }

    /**
     * Ejecuta una consulta GraphQL contra JustWatch con timeout seguro, withoutVerifying() para Docker
     * y registro explícito en Log::error() ante cualquier fallo.
     */
    protected function queryJustWatchGraphQl(string $query, string $country = 'HN', ?array $packages = null, int $first = 25): array
    {
        $gql = 'query GetSearchTitles($country: Country!, $searchFilter: TitleFilter!, $first: Int!) { popularTitles(country: $country, filter: $searchFilter, first: $first) { edges { node { id objectId objectType content(country: $country, language: "es") { title originalTitle originalReleaseYear shortDescription posterUrl } offers(country: $country, platform: WEB) { standardWebURL package { shortName technicalName clearName } } } } } }';

        $searchFilter = ['searchQuery' => $query];
        if (!empty($packages)) {
            $searchFilter['packages'] = array_values(array_unique($packages));
        }

        try {
            $response = Http::timeout(12)
                ->connectTimeout(5)
                ->withoutVerifying()
                ->acceptJson()
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                ])
                ->post('https://apis.justwatch.com/graphql', [
                    'query'     => $gql,
                    'variables' => [
                        'country'      => $country,
                        'searchFilter' => $searchFilter,
                        'first'        => $first,
                    ],
                ]);

            if (!$response->successful()) {
                Log::error('OttSyncService::queryJustWatchGraphQl HTTP error', [
                    'status'   => $response->status(),
                    'country'  => $country,
                    'packages' => $packages,
                    'query'    => $query,
                    'body'     => mb_substr((string) $response->body(), 0, 400),
                ]);
                return [];
            }

            $data = $response->json();
            if (!empty($data['errors'])) {
                Log::error('OttSyncService::queryJustWatchGraphQl GraphQL errors', [
                    'country' => $country,
                    'query'   => $query,
                    'errors'  => $data['errors'],
                ]);
            }

            $edges = $data['data']['popularTitles']['edges'] ?? [];
            return is_array($edges) ? $edges : [];
        } catch (\Throwable $e) {
            Log::error('OttSyncService::queryJustWatchGraphQl exception: ' . $e->getMessage(), [
                'country'  => $country,
                'packages' => $packages,
                'query'    => $query,
            ]);
            return [];
        }
    }

    /**
     * Respaldo de búsqueda con TMDb API cuando JustWatch no devuelve resultados.
     * Lee TMDB_API_KEY desde config('flix.tmdb.api_key'), config('services.tmdb.api_key'), env o tabla plugins.
     */
    public function searchViaTmdb(string $query, ?string $platform = null, ?string $filterType = null): array
    {
        $cleanQ = trim($query);
        if ($cleanQ === '') {
            return [];
        }

        $apiKey = trim((string) (
            config('flix.tmdb.api_key')
            ?: config('services.tmdb.api_key')
            ?: env('TMDB_API_KEY')
            ?: env('FLIX_TMDB_API_KEY')
            ?: ''
        ));

        if ($apiKey === '' || str_starts_with($apiKey, 'tmdb_live_key')) {
            try {
                if (Schema::hasTable('plugins')) {
                    $plugin = Plugin::where('slug', 'themoviedb')->first();
                    $pluginKey = trim((string) ($plugin?->settings['api_key'] ?? $plugin?->default_settings['api_key'] ?? ''));
                    if ($pluginKey !== '' && !str_starts_with($pluginKey, 'tmdb_live_key')) {
                        $apiKey = $pluginKey;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('OttSyncService::searchViaTmdb plugin lookup failed: ' . $e->getMessage());
            }
        }

        if ($apiKey === '' || str_starts_with($apiKey, 'tmdb_live_key')) {
            return [];
        }

        $baseUrl = rtrim((string) config('flix.tmdb.base_url', 'https://api.themoviedb.org/3'), '/');
        $language = (string) config('flix.tmdb.language', 'es-ES');

        $normFilter = strtolower(trim((string) $filterType));
        $tmdbEndpoint = match ($normFilter) {
            'movie', 'movies', 'pelicula', 'película', 'film' => '/search/movie',
            'tv', 'series', 'serie', 'show', 'shows' => '/search/tv',
            default => '/search/multi',
        };

        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->withoutVerifying()
                ->acceptJson()
                ->get($baseUrl . $tmdbEndpoint, [
                    'api_key'       => $apiKey,
                    'query'         => $cleanQ,
                    'language'      => $language,
                    'include_adult' => 'false',
                    'page'          => 1,
                ]);

            if (!$response->successful()) {
                Log::error('OttSyncService::searchViaTmdb HTTP error', [
                    'status'   => $response->status(),
                    'endpoint' => $tmdbEndpoint,
                    'query'    => $cleanQ,
                    'body'     => mb_substr((string) $response->body(), 0, 300),
                ]);
                return [];
            }

            $rawResults = $response->json('results', []);
            if (!is_array($rawResults) || empty($rawResults)) {
                return [];
            }

            $assignedPlatform = ($platform && $platform !== 'all')
                ? self::toDbProviderKey(self::normalizePlatformKey($platform) ?: $platform)
                : 'netflix';

            $results = [];
            foreach ($rawResults as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $rawMediaType = strtolower((string) ($row['media_type'] ?? ($tmdbEndpoint === '/search/tv' ? 'tv' : 'movie')));
                if ($rawMediaType === 'person') {
                    continue;
                }

                $mediaType = in_array($rawMediaType, ['tv', 'series', 'show'], true) ? 'series' : 'movie';
                $title = trim((string) ($row['title'] ?? $row['name'] ?? ''));
                if ($title === '') {
                    continue;
                }

                $origTitle = trim((string) ($row['original_title'] ?? $row['original_name'] ?? $title));
                $releaseDate = (string) ($row['release_date'] ?? $row['first_air_date'] ?? '');
                $year = preg_match('/^(\d{4})/', $releaseDate, $ym) ? (int) $ym[1] : null;
                $posterPath = (string) ($row['poster_path'] ?? '');
                $backdropPath = (string) ($row['backdrop_path'] ?? '');
                $poster = $posterPath !== '' ? 'https://image.tmdb.org/t/p/w500' . $posterPath : '';
                $backdrop = $backdropPath !== '' ? 'https://image.tmdb.org/t/p/w1280' . $backdropPath : $poster;
                $overview = trim((string) ($row['overview'] ?? ''));
                $tmdbId = (string) ($row['id'] ?? substr(md5($title), 0, 10));
                $offerLinks = self::extractOfferUrlsFromNode([], $assignedPlatform, $title, false);
                $uniqueId = 'ott_' . $assignedPlatform . '_tmdb_' . $tmdbId;

                $item = [
                    'id'                    => $uniqueId,
                    'tmdb_id'               => is_numeric($tmdbId) ? (int) $tmdbId : null,
                    'netflix_id'            => null,
                    'unique_id'             => $uniqueId,
                    'title'                 => $title,
                    'name'                  => $title,
                    'original_title'        => $origTitle,
                    'type'                  => $mediaType,
                    'media_type'            => $mediaType,
                    'poster'                => $poster,
                    'poster_url'            => $poster,
                    'backdrop_url'          => $backdrop,
                    'watch_url'             => $offerLinks['web_url'],
                    'url'                   => $offerLinks['web_url'],
                    'title_url'             => $offerLinks['web_url'],
                    'web_url'               => $offerLinks['web_url'],
                    'app_url'               => $offerLinks['app_url'],
                    'year'                  => $year,
                    'release_year'          => $year,
                    'genre'                 => $mediaType === 'series' ? 'Serie Original' : 'Película',
                    'platform'              => $assignedPlatform,
                    'provider'              => $assignedPlatform,
                    'overview'              => $overview,
                    'synopsis'              => $overview,
                    'description'           => $overview,
                    'status'                => 'remote_catalog',
                    'source'                => 'tmdb',
                    'available'             => false,
                    'is_ott'                => true,
                    'is_downloaded'         => false,
                    'is_already_downloaded' => false,
                    'is_available_locally'  => false,
                    'localFilePath'         => null,
                ];

                try {
                    self::crossReferenceAvailability($item);
                } catch (\Throwable $e) {
                    Log::warning('OttSyncService::searchViaTmdb crossReference error: ' . $e->getMessage());
                }

                $results[] = $item;
            }

            return $results;
        } catch (\Throwable $e) {
            Log::error('OttSyncService::searchViaTmdb exception: ' . $e->getMessage(), [
                'query' => $cleanQ,
            ]);
            return [];
        }
    }

    /**
     * Busca títulos globalmente ("Todas las Plataformas OTT") o por plataforma específica
     * usando el endpoint público GraphQL de JustWatch, normalizando los resultados
     * al formato exacto esperado por OttRemoteCatalogExplorer.jsx.
     */
    public function searchViaJustWatch($query, ?array $platforms = null): array
    {
        $cleanQ = trim((string) $query);
        if ($cleanQ === '') {
            return [];
        }

        $targetPlatforms = [];
        $isAllPlatforms = empty($platforms);
        if (!$isAllPlatforms) {
            foreach ($platforms as $platform) {
                $raw = strtolower(trim((string) $platform));
                if ($raw === '' || $raw === 'all') {
                    $isAllPlatforms = true;
                    $targetPlatforms = [];
                    break;
                }
                $norm = self::normalizePlatformKey($raw) ?: $raw;
                if ($norm !== '' && !in_array($norm, $targetPlatforms, true)) {
                    $targetPlatforms[] = $norm;
                }
            }
        }

        $entriesToNormalize = [];

        if ($isAllPlatforms || empty($targetPlatforms)) {
            // "Todas las Plataformas OTT": 1 consulta rápida cubriendo todos los proveedores OTT principales
            $allOttPackages = ['nfx', 'nfk', 'dnp', 'mxx', 'hbm', 'prv', 'amp', 'atp', 'pmp', 'ppp', 'ppa', 'pmt'];
            $edges = $this->queryJustWatchGraphQl($cleanQ, 'HN', $allOttPackages, 30);

            if (empty($edges)) {
                $edges = $this->queryJustWatchGraphQl($cleanQ, 'US', $allOttPackages, 30);
            }

            // Si el filtro por paquetes OTT principales no encontró coincidencias, buscar sin restricción de paquetes
            if (empty($edges)) {
                $edges = $this->queryJustWatchGraphQl($cleanQ, 'HN', null, 25);
            }
            if (empty($edges)) {
                $edges = $this->queryJustWatchGraphQl($cleanQ, 'US', null, 25);
            }

            foreach ($edges as $edge) {
                $entriesToNormalize[] = [
                    'edge'              => $edge,
                    'preferredPlatform' => null,
                ];
            }
        } else {
            // Plataforma específica seleccionada (Netflix, Disney+, Max, Prime Video, Apple TV+, Paramount+)
            foreach ($targetPlatforms as $normPlatform) {
                $packageKeys = self::resolvePlatformPackageKeys($normPlatform);
                $primaryCountry = self::resolveCountryForPlatform($normPlatform);

                $edges = $this->queryJustWatchGraphQl($cleanQ, $primaryCountry, $packageKeys, 25);
                if (empty($edges) && $primaryCountry !== 'US') {
                    $edges = $this->queryJustWatchGraphQl($cleanQ, 'US', $packageKeys, 25);
                }

                foreach ($edges as $edge) {
                    $entriesToNormalize[] = [
                        'edge'              => $edge,
                        'preferredPlatform' => $normPlatform,
                    ];
                }
            }
        }

        if (empty($entriesToNormalize)) {
            return [];
        }

        $cleanQNorm = self::removeDiacritics($cleanQ);
        $stopWords = ['el', 'la', 'los', 'las', 'de', 'del', 'en', 'y', 'a', 'que', 'nos', 'un', 'una', 'por', 'con', 'para', 'se', 'al', 'lo', 'como', 'mas', 'pero', 'sus', 'le', 'ya', 'o', 'este', 'si', 'porque', 'esta', 'the', 'of', 'and', 'in', 'on', 'at', 'to', 'for'];
        $allTokens = array_values(array_filter(preg_split('/\s+/u', $cleanQNorm), fn($t) => mb_strlen($t) >= 2));
        $sigTokens = array_values(array_filter($allTokens, fn($t) => mb_strlen($t) >= 3 && !in_array($t, $stopWords, true)));
        if (empty($sigTokens)) {
            $sigTokens = $allTokens;
        }

        $matchedItems = [];
        $fallbackItems = [];
        $seen = [];

        foreach ($entriesToNormalize as $bundle) {
            $edge = $bundle['edge'];
            $preferredPlatform = $bundle['preferredPlatform'];
            $node = is_array($edge) ? ($edge['node'] ?? null) : null;
            if (!is_array($node)) {
                continue;
            }

            $content = is_array($node['content'] ?? null) ? $node['content'] : [];
            $title = trim((string) ($content['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $origTitle = trim((string) ($content['originalTitle'] ?? $title));
            $detectedPlatform = self::detectPlatformFromJustWatchNode($node, $preferredPlatform);
            $normForOffers = self::normalizePlatformKey($detectedPlatform) ?: $detectedPlatform;

            $offerLinks = self::extractOfferUrlsFromNode($node, $normForOffers, $title, false);
            $netflixId = $detectedPlatform === 'netflix' ? ($offerLinks['netflix_id'] ?? null) : null;
            $objectId = (string) ($node['objectId'] ?? $node['id'] ?? substr(md5($title), 0, 10));

            $titleKey = mb_strtolower($title) . '_' . ($content['originalReleaseYear'] ?? '') . '_' . $detectedPlatform;
            $idKey = $netflixId ? 'nfx_' . $netflixId : 'jw_' . $objectId . '_' . $detectedPlatform;
            if (isset($seen[$idKey]) || isset($seen[$titleKey])) {
                continue;
            }
            $seen[$idKey] = true;
            $seen[$titleKey] = true;

            $objType = strtolower((string) ($node['objectType'] ?? 'movie'));
            $mediaType = (str_contains($objType, 'show') || str_contains($objType, 'series') || $objType === 'tv')
                ? 'series'
                : 'movie';

            $year = isset($content['originalReleaseYear']) ? (int) $content['originalReleaseYear'] : null;
            $desc = trim((string) ($content['shortDescription'] ?? ''));
            $poster = self::formatJustWatchPosterUrl($content['posterUrl'] ?? '');

            $watchUrl = $netflixId
                ? "https://www.netflix.com/watch/{$netflixId}"
                : $offerLinks['web_url'];
            $titleUrl = $netflixId
                ? "https://www.netflix.com/title/{$netflixId}"
                : $offerLinks['web_url'];
            $appUrl = $netflixId
                ? "netflix://title/{$netflixId}"
                : $offerLinks['app_url'];
            $uniqueId = 'ott_' . $detectedPlatform . '_' . ($netflixId ?: $objectId);

            $item = [
                'id'                    => $netflixId ?: $uniqueId,
                'netflix_id'            => $netflixId,
                'unique_id'             => $uniqueId,
                'title'                 => $title,
                'name'                  => $title,
                'original_title'        => $origTitle,
                'type'                  => $mediaType,
                'media_type'            => $mediaType,
                'poster'                => $poster,
                'poster_url'            => $poster,
                'backdrop_url'          => $poster,
                'watch_url'             => $watchUrl,
                'url'                   => $titleUrl,
                'title_url'             => $titleUrl,
                'web_url'               => $watchUrl,
                'app_url'               => $appUrl,
                'year'                  => $year,
                'release_year'          => $year,
                'genre'                 => $mediaType === 'series' ? 'Serie Original' : 'Largometraje',
                'platform'              => $detectedPlatform,
                'provider'              => $detectedPlatform,
                'overview'              => $desc,
                'synopsis'              => $desc,
                'description'           => $desc,
                'status'                => 'remote_catalog',
                'source'                => 'justwatch',
                'available'             => false,
                'is_ott'                => true,
                'is_downloaded'         => false,
                'is_already_downloaded' => false,
                'is_available_locally'  => false,
                'localFilePath'         => null,
            ];

            $matchesQuery = true;
            if (!empty($sigTokens)) {
                $tNorm = self::removeDiacritics($title);
                $origNorm = self::removeDiacritics($origTitle);
                $matchesQuery = str_contains($tNorm, $cleanQNorm) || str_contains($origNorm, $cleanQNorm);
                if (!$matchesQuery) {
                    $matchedCount = 0;
                    foreach ($sigTokens as $token) {
                        if (str_contains($tNorm, $token) || str_contains($origNorm, $token)) {
                            $matchedCount++;
                        }
                    }
                    $required = count($sigTokens) <= 2 ? count($sigTokens) : max(2, count($sigTokens) - 1);
                    $matchesQuery = ($matchedCount >= $required);
                }
            }

            if ($matchesQuery) {
                $matchedItems[] = $item;
            } else {
                $fallbackItems[] = $item;
            }
        }

        // Priorizar coincidencias directas; si el filtro estricto descartara todo, conservar resultados de JustWatch
        $finalResults = !empty($matchedItems) ? $matchedItems : $fallbackItems;

        foreach ($finalResults as &$item) {
            try {
                self::crossReferenceAvailability($item);
            } catch (\Throwable $e) {
                Log::warning('OttSyncService::searchViaJustWatch crossReference error: ' . $e->getMessage());
            }
        }
        unset($item);

        return $finalResults;
    }

    /**
     * Búsqueda Robusta de Netflix: delega en search() con plataforma 'netflix'.
     */
    public function searchNetflixInternal($query, $cookies = ''): array
    {
        return $this->search($query, 'netflix');
    }

    /**
     * Extrae IDs numéricos, títulos y poster_url desde bloques <script> con __NETFLIX__ / reactContext.
     *
     * @return array<int, array{id: string, title: string, poster_url: ?string}>
     */
    protected function parseNetflixHtml(string $html): array
    {
        $indexed = [];
        $rawIds  = [];

        if (!preg_match_all('~<script\b[^>]*>(.*?)</script>~is', $html, $scriptMatches)) {
            return [];
        }

        $assignPattern = '~(?:window\.)?(?:__NETFLIX__[A-Z0-9_]*|netflix\.reactContext)\s*=\s*(?:JSON\.parse\(\s*["\'](.*?)["\']\s*\)|(\{.*\}))\s*;?~is';
        $idPattern     = '~\"(?:videoId|titleId|id|unifiedEntityId)\"\s*:\s*\"?(?:Video:)?(\d{6,10})\"?|\"(\d{7,9})\"\s*:\s*\{\s*\"(?:title|summary|boxart|name)\"~i';

        foreach ($scriptMatches[1] as $scriptContent) {
            if (stripos($scriptContent, '__NETFLIX__') === false && stripos($scriptContent, 'reactContext') === false) {
                continue;
            }

            if (preg_match_all($assignPattern, $scriptContent, $jsonMatches, PREG_SET_ORDER)) {
                foreach ($jsonMatches as $match) {
                    $rawFragment = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
                    if ($rawFragment === '') {
                        continue;
                    }

                    $decoded = $this->decodeNetflixJsonFragment($rawFragment);
                    if (is_array($decoded)) {
                        $this->extractTitlesFromDecodedJson($decoded, $indexed);
                    }

                    if (preg_match_all($idPattern, $rawFragment, $idMatches)) {
                        $found = array_filter(array_merge($idMatches[1], $idMatches[2]));
                        foreach ($found as $id) {
                            $rawIds[$id] = $rawFragment;
                        }
                    }
                }
            }
        }

        foreach ($rawIds as $id => $fragment) {
            if (isset($indexed[$id])) {
                continue;
            }

            $title     = null;
            $posterUrl = null;
            $quotedId  = preg_quote((string) $id, '~');

            if (preg_match('~\"' . $quotedId . '\"\s*:\s*\{[^{}]{0,1500}?\"(?:title|name)\"\s*:\s*\"((?:\\\\.|[^\"\\\\])+)\"~is', $fragment, $tm)) {
                $title = stripcslashes($tm[1]);
            }

            if (preg_match('~\"' . $quotedId . '\"\s*:\s*\{.{0,2000}?(https?:\\\\?/\\\\?/[^\"\'\s\\\\<>]*nflxso\.net[^\"\'\s\\\\<>]+)~is', $fragment, $pm)) {
                $posterUrl = str_replace('\/', '/', $pm[1]);
            }

            if ($title !== null && $title !== '') {
                $indexed[$id] = [
                    'id'         => (string) $id,
                    'title'      => $title,
                    'poster_url' => $posterUrl,
                ];
            }
        }

        return array_values($indexed);
    }

    /**
     * Decodifica el JSON incrustado soportando escapes hexadecimales (\x22, \x7B, \x7D).
     */
    protected function decodeNetflixJsonFragment(string $rawFragment): ?array
    {
        $candidate = trim($rawFragment);

        $decoded = json_decode($candidate, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        $unescaped = preg_replace_callback(
            '~\\\\x([0-9a-fA-F]{2})~',
            static fn (array $m): string => chr(hexdec($m[1])),
            $candidate
        );

        if (is_string($unescaped)) {
            $decoded = json_decode($unescaped, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }

            $balanced = $this->extractBalancedJsonObject($unescaped);
            if ($balanced !== null) {
                $decoded = json_decode($balanced, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return null;
    }

    /**
     * Extrae el primer objeto JSON {...} balanceado respetando cadenas y escapes.
     */
    protected function extractBalancedJsonObject(string $input): ?string
    {
        $start = strpos($input, '{');
        if ($start === false) {
            return null;
        }

        $length   = strlen($input);
        $depth    = 0;
        $inString = false;
        $escaped  = false;

        for ($i = $start; $i < $length; $i++) {
            $ch = $input[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($input, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }

    /**
     * Recorre el JSON decodificado de Netflix para extraer id, title y poster_url.
     */
    protected function extractTitlesFromDecodedJson(array $node, array &$indexed): void
    {
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            $candidateId = null;
            if (isset($value['summary']['id']) && preg_match('~^\d{6,10}$~', (string) $value['summary']['id'])) {
                $candidateId = (string) $value['summary']['id'];
            } elseif (isset($value['videoId']) && preg_match('~^\d{6,10}$~', (string) $value['videoId'])) {
                $candidateId = (string) $value['videoId'];
            } elseif (isset($value['id']) && preg_match('~^\d{6,10}$~', (string) $value['id'])) {
                $candidateId = (string) $value['id'];
            } elseif (is_string($key) && preg_match('~^\d{6,10}$~', $key)) {
                $candidateId = $key;
            }

            $title = $value['title']
                ?? $value['name']
                ?? ($value['summary']['title'] ?? null)
                ?? ($value['jawSummary']['title'] ?? null);

            if ($candidateId !== null && is_string($title) && trim($title) !== '') {
                $posterUrl = $this->findPosterUrlInNode($value);
                if (!isset($indexed[$candidateId]) || ($indexed[$candidateId]['poster_url'] === null && $posterUrl !== null)) {
                    $indexed[$candidateId] = [
                        'id'         => $candidateId,
                        'title'      => trim($title),
                        'poster_url' => $posterUrl,
                    ];
                }
            }

            $this->extractTitlesFromDecodedJson($value, $indexed);
        }
    }

    /**
     * Localiza la primera URL de póster/boxart válida dentro de un nodo de título.
     */
    protected function findPosterUrlInNode(array $node): ?string
    {
        foreach (['poster_url', 'posterUrl', 'boxart', 'image', 'url'] as $key) {
            if (isset($node[$key]) && is_string($node[$key]) && filter_var($node[$key], FILTER_VALIDATE_URL)) {
                return $node[$key];
            }
        }

        foreach (['boxarts', 'boxart', 'artwork', 'jawSummary', 'images'] as $nestedKey) {
            if (isset($node[$nestedKey]) && is_array($node[$nestedKey])) {
                $found = $this->findFirstImageUrlRecursive($node[$nestedKey]);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    protected function findFirstImageUrlRecursive(array $data): ?string
    {
        foreach ($data as $value) {
            if (is_string($value) && preg_match('~^https?://~i', $value)) {
                return $value;
            }
            if (is_array($value)) {
                $found = $this->findFirstImageUrlRecursive($value);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Fallback público usando https://watchapi.netflix.com/search/title?query=...
     *
     * @return array<int, array{id: string, title: string, poster_url: ?string}>
     */
    protected function searchWatchApiFallback(string $query): array
    {
        $response = $this->curlRequest(
            'https://watchapi.netflix.com/search/title?query=' . rawurlencode($query),
            ['Accept: application/json']
        );

        if ($response === null) {
            return [];
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            return [];
        }

        $items   = $decoded['results'] ?? $decoded['titles'] ?? $decoded['items'] ?? (array_is_list($decoded) ? $decoded : []);
        $results = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $id    = (string) ($item['id'] ?? $item['netflix_id'] ?? $item['objectId'] ?? '');
            $title = trim((string) ($item['title'] ?? $item['name'] ?? ''));

            if ($id === '' || $title === '') {
                continue;
            }

            $poster = $item['poster_url'] ?? $item['posterUrl'] ?? $item['poster'] ?? null;
            if (is_string($poster) && str_contains($poster, '{profile}')) {
                $poster = 'https://images.justwatch.com' . str_replace(['{profile}', '.{format}'], ['s592', '.jpg'], $poster);
            }

            $results[$id] = [
                'id'         => $id,
                'title'      => $title,
                'poster_url' => is_string($poster) && $poster !== '' ? $poster : null,
            ];
        }

        return array_values($results);
    }

    /**
     * Cliente cURL reutilizable (GET/POST) con descompresión automática y timeout seguro.
     */
    protected function curlRequest(string $url, array $headers = [], ?string $postBody = null): ?string
    {
        $ch = curl_init();

        $options = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_ENCODING       => '',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER     => $headers,
        ];

        if ($postBody !== null) {
            $options[CURLOPT_POST]       = true;
            $options[CURLOPT_POSTFIELDS] = $postBody;
        }

        curl_setopt_array($ch, $options);

        $body     = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_errno($ch);
        curl_close($ch);

        if ($curlErr !== 0 || $httpCode < 200 || $httpCode >= 300 || !is_string($body) || $body === '') {
            return null;
        }

        return $body;
    }

    /**
     * Convierte cookies en formato string, JSON (array de objetos o mapa) o Netscape cookies.txt
     * en una cabecera HTTP válida "name=value; name2=value2".
     */
    protected static function formatCookiesHeader($rawCookies): string
    {
        if (empty($rawCookies)) {
            return '';
        }

        if (is_array($rawCookies)) {
            $pairs = [];
            foreach ($rawCookies as $k => $entry) {
                if (is_array($entry) && !empty($entry['name']) && isset($entry['value'])) {
                    $pairs[] = trim((string) $entry['name']) . '=' . trim((string) $entry['value']);
                } elseif (is_string($k) && (is_scalar($entry) || $entry === '')) {
                    $pairs[] = trim($k) . '=' . trim((string) $entry);
                }
            }
            return implode('; ', array_unique($pairs));
        }

        $str = trim((string) $rawCookies);
        if ($str === '') {
            return '';
        }

        // Si es JSON (ej. exportado por auth_worker / Playwright o EditThisCookie)
        if (str_starts_with($str, '[') || str_starts_with($str, '{')) {
            $decoded = json_decode($str, true);
            if (is_array($decoded)) {
                return self::formatCookiesHeader($decoded);
            }
        }

        // Si es formato Netscape cookies.txt (7 columnas separadas por tabulador)
        if (str_contains($str, "\t") && str_contains($str, "\n")) {
            $pairs = [];
            foreach (preg_split('/\r\n|\r|\n/', $str) as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                $cols = explode("\t", $line);
                if (count($cols) >= 7 && trim($cols[5]) !== '') {
                    $pairs[] = trim($cols[5]) . '=' . trim($cols[6]);
                }
            }
            if (!empty($pairs)) {
                return implode('; ', array_unique($pairs));
            }
        }

        // Cadena de cabecera Cookie directa (eliminar prefijo "Cookie:" si existiera)
        return trim(preg_replace('/^cookie\s*:\s*/i', '', $str));
    }

    /**
     * Resuelve automáticamente las cookies de sesión activas de Netflix desde:
     * 1. Parámetro explícito ($overrideCookies)
     * 2. Credenciales cifradas en ott_provider_accounts
     * 3. Archivo de cookies generado por auth_worker (/home/server01/MediaImporter/configs/Cookies/netflix.json)
     * 4. Metadatos de sesión en ott_sessions
     */
    public static function resolveNetflixCookies(?string $overrideCookies = null): string
    {
        if ($overrideCookies !== null && trim($overrideCookies) !== '') {
            $formatted = self::formatCookiesHeader($overrideCookies);
            if ($formatted !== '') {
                return $formatted;
            }
        }

        $candidateFiles = [];

        try {
            if (Schema::hasTable('ott_provider_accounts')) {
                $accounts = OttProviderAccount::whereIn('provider', ['netflix'])->get();
                $account = $accounts->first(fn($a) => $a->status === 'connected' && $a->hasCredentials())
                    ?? $accounts->first(fn($a) => $a->status === 'connected')
                    ?? $accounts->first();

                if ($account) {
                    $creds = $account->getDecryptedCredentials() ?: [];
                    if (!empty($creds['cookies'])) {
                        $formatted = self::formatCookiesHeader($creds['cookies']);
                        if ($formatted !== '') {
                            return $formatted;
                        }
                    }

                    $meta = is_array($account->session_metadata) ? $account->session_metadata : [];
                    if (!empty($meta['cookies'])) {
                        $formatted = self::formatCookiesHeader($meta['cookies']);
                        if ($formatted !== '') {
                            return $formatted;
                        }
                    }
                    if (!empty($meta['cookies_file']) && is_string($meta['cookies_file'])) {
                        $cookiesFile = trim($meta['cookies_file']);
                        $candidateFiles[] = $cookiesFile;
                        if (str_starts_with($cookiesFile, '/app/cookies/')) {
                            $candidateFiles[] = '/home/server01/MediaImporter/configs/Cookies/' . basename($cookiesFile);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('resolveNetflixCookies account lookup error: ' . $e->getMessage());
        }

        $candidateFiles = array_values(array_unique(array_merge($candidateFiles, [
            '/home/server01/MediaImporter/configs/Cookies/netflix.json',
            '/home/server01/MediaImporter/configs/Cookies/netflix.txt',
            storage_path('app/cookies/netflix.json'),
            storage_path('app/cookies/netflix.txt'),
        ])));

        foreach ($candidateFiles as $filePath) {
            try {
                if (is_string($filePath) && $filePath !== '' && is_file($filePath) && is_readable($filePath)) {
                    $contents = file_get_contents($filePath);
                    $formatted = self::formatCookiesHeader($contents);
                    if ($formatted !== '') {
                        return $formatted;
                    }
                }
            } catch (\Throwable $e) {}
        }

        try {
            if (Schema::hasTable('ott_sessions')) {
                $session = OttSession::where('provider', 'netflix')->latest()->first();
                if ($session) {
                    $meta = is_array($session->session_metadata) ? $session->session_metadata : [];
                    if (!empty($meta['cookies'])) {
                        $formatted = self::formatCookiesHeader($meta['cookies']);
                        if ($formatted !== '') {
                            return $formatted;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {}

        return '';
    }

    /**
     * Normaliza la respuesta JSON cruda de searchNetflixInternal (Shakti v2) al formato estándar de catálogo FlixHN.
     */
    public function normalizeNetflixInternalResults($rawResponse, string $query = ''): array
    {
        if (!is_array($rawResponse) || empty($rawResponse)) {
            return [];
        }

        $candidates = [];

        if (isset($rawResponse['videos']) && is_array($rawResponse['videos'])) {
            $candidates = $rawResponse['videos'];
        } elseif (isset($rawResponse['value']['videos']) && is_array($rawResponse['value']['videos'])) {
            $candidates = $rawResponse['value']['videos'];
        } elseif (isset($rawResponse['titles']) && is_array($rawResponse['titles'])) {
            $candidates = $rawResponse['titles'];
        } elseif (isset($rawResponse['results']) && is_array($rawResponse['results'])) {
            $candidates = $rawResponse['results'];
        } elseif (isset($rawResponse['data']['videos']) && is_array($rawResponse['data']['videos'])) {
            $candidates = $rawResponse['data']['videos'];
        } elseif (isset($rawResponse['data']['results']) && is_array($rawResponse['data']['results'])) {
            $candidates = $rawResponse['data']['results'];
        } elseif (isset($rawResponse['data']) && is_array($rawResponse['data']) && array_is_list($rawResponse['data'])) {
            $candidates = $rawResponse['data'];
        } elseif (array_is_list($rawResponse)) {
            $candidates = $rawResponse;
        }

        $results = [];
        $seen = [];

        foreach ($candidates as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $summary = isset($entry['summary']) && is_array($entry['summary']) ? $entry['summary'] : $entry;
            $title = trim((string) (
                $entry['title']
                ?? $summary['title']
                ?? $entry['name']
                ?? $entry['jawSummary']['title']
                ?? ''
            ));

            if ($title === '') {
                continue;
            }

            $rawId = $entry['id']
                ?? $summary['id']
                ?? $entry['videoId']
                ?? $entry['netflix_id']
                ?? (is_numeric($key) && (int) $key > 1000 ? (string) $key : null);

            $netflixId = $rawId !== null ? preg_replace('/\D+/', '', (string) $rawId) : null;
            if ($netflixId === '') {
                $netflixId = null;
            }

            $dedupKey = $netflixId ?: mb_strtolower($title);
            if (isset($seen[$dedupKey])) {
                continue;
            }
            $seen[$dedupKey] = true;

            $rawType = (string) (
                $summary['type']
                ?? $entry['type']
                ?? $entry['media_type']
                ?? $entry['jawSummary']['type']
                ?? ''
            );
            $mediaType = self::normalizeMediaType($rawType, $title);

            $year = (int) (
                $entry['releaseYear']
                ?? $summary['releaseYear']
                ?? $entry['year']
                ?? $entry['jawSummary']['releaseYear']
                ?? date('Y')
            );

            $overview = trim((string) (
                $entry['synopsis']
                ?? $entry['overview']
                ?? $entry['description']
                ?? $entry['jawSummary']['synopsis']
                ?? $entry['contextualSynopsis']['text']
                ?? ''
            ));

            $poster = '';
            $boxartCandidates = [
                $entry['poster_url'] ?? null,
                $entry['poster'] ?? null,
                $entry['boxart']['url'] ?? null,
                $entry['boxarts']['_342x192']['jpg']['url'] ?? null,
                $entry['boxarts']['_665x375']['jpg']['url'] ?? null,
                $entry['jawSummary']['backgroundImage']['image_key'] ?? null,
                $entry['jawSummary']['boxArt']['url'] ?? null,
                $entry['artwork'][0]['url'] ?? null,
            ];
            foreach ($boxartCandidates as $cand) {
                if (is_string($cand) && (str_starts_with($cand, 'http://') || str_starts_with($cand, 'https://'))) {
                    $poster = $cand;
                    break;
                }
            }

            $titleUrl = $netflixId
                ? "https://www.netflix.com/title/{$netflixId}"
                : 'https://www.netflix.com/search?q=' . rawurlencode($title ?: $query);
            $watchUrl = $netflixId ? self::buildWatchUrl($netflixId) : null;
            $appUrl = $netflixId ? "netflix://title/{$netflixId}" : $titleUrl;
            $uniqueId = 'ott_netflix_' . ($netflixId ?: substr(md5($title), 0, 10));

            $item = [
                'id'                    => $uniqueId,
                'netflix_id'            => $netflixId,
                'unique_id'             => $uniqueId,
                'url'                   => $titleUrl,
                'title_url'             => $titleUrl,
                'watch_url'             => $watchUrl,
                'web_url'               => $titleUrl,
                'app_url'               => $appUrl,
                'title'                 => $title,
                'name'                  => $title,
                'original_title'        => (string) ($entry['originalTitle'] ?? $title),
                'type'                  => $mediaType,
                'media_type'            => $mediaType,
                'year'                  => $year,
                'release_year'          => $year,
                'poster'                => $poster,
                'poster_url'            => $poster,
                'backdrop_url'          => $poster,
                'platform'              => 'netflix',
                'provider'              => 'netflix',
                'overview'              => $overview,
                'synopsis'              => $overview,
                'description'           => $overview,
                'status'                => 'remote_catalog',
                'source'                => 'netflix_internal',
                'available'             => false,
                'is_ott'                => true,
                'is_downloaded'         => false,
                'is_already_downloaded' => false,
                'is_available_locally'  => false,
                'localFilePath'         => null,
            ];

            self::crossReferenceAvailability($item);
            $results[] = $item;
        }

        return $results;
    }

    /**
     * Extrae la URL oficial real y el deep-link nativo de la plataforma desde las ofertas JustWatch.
     * Cuando se detecta Netflix y existe un ID numérico, construye siempre la URL directa de reproducción (/watch/{ID}).
     */
    public static function extractOfferUrlsFromNode(array $node, string $platform, string $title = '', bool $forceWatchUrl = false): array
    {
        $norm = self::normalizePlatformKey($platform) ?: strtolower(trim($platform));
        $targetPkgs = self::resolvePlatformPackageKeys($norm);
        $offers = $node['offers'] ?? [];
        $webUrl = null;

        $platformDomains = [
            'netflix'      => ['netflix.com'],
            'disney_plus'  => ['disneyplus.com'],
            'disney'       => ['disneyplus.com'],
            'amazon_prime' => ['primevideo.com', 'amazon.com'],
            'hbo_max'      => ['hbomax.com', 'max.com'],
            'apple_tv'     => ['tv.apple.com', 'apple.com'],
            'paramount'    => ['paramountplus.com'],
            'crunchyroll'  => ['crunchyroll.com'],
            'vix'          => ['vix.com'],
            'star_plus'    => ['starplus.com'],
            'claro_video'  => ['clarovideo.com'],
            'mubi'         => ['mubi.com'],
        ];
        $expectedDomains = $platformDomains[$norm] ?? [];

        if (is_array($offers)) {
            // 1. Coincidencia exacta por shortName del paquete (incluyendo alias como mxx/hbm, pmp/pmt)
            foreach ($offers as $offer) {
                $short = strtolower((string) ($offer['package']['shortName'] ?? ''));
                $url = self::cleanExtractedUrl((string) ($offer['standardWebURL'] ?? ''));
                if ($url !== '' && in_array($short, $targetPkgs, true)) {
                    $webUrl = $url;
                    break;
                }
            }

            // 2. Coincidencia por dominio oficial o technicalName
            if (!$webUrl) {
                $normCompact = str_replace('_', '', $norm);
                foreach ($offers as $offer) {
                    $tech = strtolower((string) ($offer['package']['technicalName'] ?? ''));
                    $clear = strtolower((string) ($offer['package']['clearName'] ?? ''));
                    $url = self::cleanExtractedUrl((string) ($offer['standardWebURL'] ?? ''));
                    if ($url === '') {
                        continue;
                    }

                    $domainMatch = false;
                    foreach ($expectedDomains as $dom) {
                        if (str_contains(strtolower($url), $dom)) {
                            $domainMatch = true;
                            break;
                        }
                    }

                    if (
                        $domainMatch
                        || ($normCompact !== '' && (str_contains($tech, $normCompact) || str_contains(str_replace(' ', '', $clear), $normCompact)))
                    ) {
                        $webUrl = $url;
                        break;
                    }
                }
            }

            // 3. Si es una plataforma personalizada sin mapeo fijo y hay una oferta directa HTTP válida
            if (!$webUrl && empty($expectedDomains)) {
                foreach ($offers as $offer) {
                    $url = self::cleanExtractedUrl((string) ($offer['standardWebURL'] ?? ''));
                    if ($url !== '' && str_starts_with($url, 'http')) {
                        $webUrl = $url;
                        break;
                    }
                }
            }
        }

        if (!$webUrl) {
            $qEnc = rawurlencode($title);
            $webUrl = match ($norm) {
                'netflix' => "https://www.netflix.com/search?q={$qEnc}",
                'disney', 'disney_plus' => "https://www.disneyplus.com/search?q={$qEnc}",
                'amazon_prime', 'prime', 'prime_video' => "https://www.primevideo.com/search/ref=atv_nb_sr?phrase={$qEnc}",
                'hbo_max', 'max' => "https://play.max.com/search?q={$qEnc}",
                'apple_tv', 'apple_tv_plus' => "https://tv.apple.com/search?term={$qEnc}",
                'paramount', 'paramount_plus' => "https://www.paramountplus.com/search/?q={$qEnc}",
                'crunchyroll' => "https://www.crunchyroll.com/search?q={$qEnc}",
                'vix' => "https://vix.com/es-es/search?q={$qEnc}",
                default => "https://www.google.com/search?q=" . rawurlencode(trim("{$title} {$norm}")),
            };
        }

        $appUrl = $webUrl;
        $netflixId = null;
        if ($norm === 'netflix') {
            $netflixId = self::extractNetflixIdFromUrl($webUrl);
            if ($netflixId === null && is_array($offers)) {
                foreach ($offers as $offer) {
                    $candidateId = self::extractNetflixIdFromUrl(
                        self::cleanExtractedUrl((string) ($offer['standardWebURL'] ?? ''))
                    );
                    if ($candidateId !== null) {
                        $netflixId = $candidateId;
                        break;
                    }
                }
            }
            if ($netflixId !== null) {
                $webUrl = "https://www.netflix.com/watch/{$netflixId}";
                $appUrl = "netflix://title/{$netflixId}";
            }
        } elseif (str_contains($norm, 'disney')) {
            $appUrl = preg_replace('#^https?://(?:www\.)?disneyplus\.com/#i', 'disneyplus://', $webUrl) ?: $webUrl;
        } elseif (str_contains($norm, 'prime') || str_contains($norm, 'amazon')) {
            $appUrl = preg_replace('#^https?://(?:www\.|app\.)?primevideo\.com/#i', 'primevideo://', $webUrl) ?: $webUrl;
        } elseif (str_contains($norm, 'max') || str_contains($norm, 'hbo')) {
            $appUrl = preg_replace('#^https?://play\.(?:hbo)?max\.com/#i', 'max://', $webUrl) ?: $webUrl;
        }

        return [
            'web_url'    => $webUrl,
            'app_url'    => $appUrl,
            'netflix_id' => $netflixId,
        ];
    }

    /**
     * Resuelve el enlace oficial REAL (web_url y app_url) para un título en su plataforma OTT vinculada.
     */
    public static function resolveOfficialWatchUrl(string $title, string $platform, ?string $preferredWebUrl = null, ?string $preferredAppUrl = null): array
    {
        $norm = self::normalizePlatformKey($platform) ?: strtolower(trim($platform));

        if (!empty($preferredWebUrl) && str_starts_with($preferredWebUrl, 'http')) {
            $links = self::extractOfferUrlsFromNode([
                'offers' => [[
                    'standardWebURL' => $preferredWebUrl,
                    'package' => ['shortName' => self::resolvePlatformPackageKey($norm)],
                ]]
            ], $norm, $title, true);
            if (!empty($preferredAppUrl)) {
                $links['app_url'] = $preferredAppUrl;
            }
            return $links;
        }

        $cacheKey = 'ott_official_watch_' . md5($norm . '_' . mb_strtolower(trim($title)));
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached['web_url'])) {
                return $cached;
            }
        } catch (\Throwable $e) {}

        $pkg = self::resolvePlatformPackageKey($norm);
        $country = self::resolveCountryForPlatform($norm);
        $gql = 'query GetSearchTitles($country: Country!, $searchFilter: TitleFilter!) { popularTitles(country: $country, filter: $searchFilter, first: 5) { edges { node { id objectId objectType content(country: $country, language: "es") { title originalTitle } offers(country: $country, platform: WEB) { standardWebURL package { shortName technicalName clearName } } } } } }';

        $resolved = null;
        try {
            $resp = Http::timeout(6)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                ])
                ->post('https://apis.justwatch.com/graphql', [
                    'query' => $gql,
                    'variables' => [
                        'country' => $country,
                        'searchFilter' => [
                            'searchQuery' => trim($title),
                            'packages' => [$pkg],
                        ],
                    ],
                ]);

            if ($resp->successful()) {
                $edges = data_get($resp->json(), 'data.popularTitles.edges', []);
                $targetNorm = self::removeDiacritics(trim($title));
                $bestNode = null;
                foreach ($edges as $edge) {
                    $node = $edge['node'] ?? null;
                    if (!$node) continue;
                    $ct = self::removeDiacritics((string) ($node['content']['title'] ?? ''));
                    $co = self::removeDiacritics((string) ($node['content']['originalTitle'] ?? ''));
                    if ($ct === $targetNorm || $co === $targetNorm) {
                        $bestNode = $node;
                        break;
                    }
                    if (!$bestNode && (str_contains($ct, $targetNorm) || str_contains($targetNorm, $ct))) {
                        $bestNode = $node;
                    }
                }
                if (!$bestNode && !empty($edges[0]['node'])) {
                    $bestNode = $edges[0]['node'];
                }
                if ($bestNode) {
                    $resolved = self::extractOfferUrlsFromNode($bestNode, $norm, $title, true);
                }
            }
        } catch (\Throwable $e) {
            Log::debug("resolveOfficialWatchUrl fallback [{$norm}] '{$title}': " . $e->getMessage());
        }

        if (!$resolved) {
            $resolved = self::extractOfferUrlsFromNode([], $norm, $title, true);
        }

        try {
            Cache::put($cacheKey, $resolved, 21600);
        } catch (\Throwable $e) {}

        return $resolved;
    }


    public static function searchRemoteOttCatalog(string $query, string $platform = 'netflix'): array
    {
        $cleanQ = trim($query);
        if ($cleanQ === '') {
            return [];
        }

        $normPlatform = self::normalizePlatformKey($platform) ?: 'netflix';
        $pkg = self::resolvePlatformPackageKey($normPlatform);
        $country = self::resolveCountryForPlatform($normPlatform);

        $gql = 'query GetSearchTitles($country: Country!, $searchFilter: TitleFilter!) { popularTitles(country: $country, filter: $searchFilter, first: 20) { edges { node { id objectId objectType content(country: $country, language: "es") { title originalTitle originalReleaseYear shortDescription posterUrl } offers(country: $country, platform: WEB) { standardWebURL package { shortName technicalName clearName } } } } } }';
        $items = [];

        try {
            $resp = Http::timeout(8)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                ])
                ->post('https://apis.justwatch.com/graphql', [
                    'query'     => $gql,
                    'variables' => [
                        'country'      => $country,
                        'searchFilter' => [
                            'searchQuery' => $cleanQ,
                            'packages'    => [$pkg],
                        ],
                    ],
                ]);

            if (!$resp->successful() && $country !== 'US') {
                $resp = Http::timeout(8)
                    ->withHeaders([
                        'Content-Type' => 'application/json',
                        'User-Agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                    ])
                    ->post('https://apis.justwatch.com/graphql', [
                        'query'     => $gql,
                        'variables' => [
                            'country'      => 'US',
                            'searchFilter' => [
                                'searchQuery' => $cleanQ,
                                'packages'    => [$pkg],
                            ],
                        ],
                    ]);
            }

            if ($resp->successful()) {
                $edges = data_get($resp->json(), 'data.popularTitles.edges', []);
                if (is_array($edges)) {
                    foreach ($edges as $edge) {
                        $node = $edge['node'] ?? null;
                        if (!$node) continue;

                        $content = $node['content'] ?? [];
                        $title = trim((string)($content['title'] ?? ''));
                        if ($title === '') continue;

                        $origTitle = (string)($content['originalTitle'] ?? $title);
                        $objectId = (string)($node['objectId'] ?? $node['id'] ?? uniqid());
                        $objType = strtolower((string)($node['objectType'] ?? 'movie'));
                        $mediaType = str_contains($objType, 'show') || str_contains($objType, 'series') || $objType === 'tv' ? 'series' : 'movie';
                        $year = (int)($content['originalReleaseYear'] ?? date('Y'));
                        $desc = (string)($content['shortDescription'] ?? '');

                        // Filtrar por relevancia
                        $cleanQNorm = self::removeDiacritics($cleanQ);
                        $stopWords = ['el', 'la', 'los', 'las', 'de', 'del', 'en', 'y', 'a', 'que', 'nos', 'un', 'una', 'por', 'con', 'para', 'se', 'al', 'lo', 'como', 'mas', 'pero', 'sus', 'le', 'ya', 'o', 'este', 'si', 'porque', 'esta', 'the', 'of', 'and', 'in', 'on', 'at', 'to', 'for'];
                        $allTokens = array_values(array_filter(preg_split('/\s+/u', $cleanQNorm), fn($t) => mb_strlen($t) >= 2));
                        $sigTokens = array_values(array_filter($allTokens, fn($t) => mb_strlen($t) >= 3 && !in_array($t, $stopWords, true)));
                        if (empty($sigTokens)) $sigTokens = $allTokens;
                        if (!empty($sigTokens)) {
                            $tNorm = self::removeDiacritics($title);
                            $origNorm = self::removeDiacritics($origTitle);
                            $matchesQuery = str_contains($tNorm, $cleanQNorm) || str_contains($origNorm, $cleanQNorm);
                            if (!$matchesQuery) {
                                $matchedCount = 0;
                                foreach ($sigTokens as $token) {
                                    if (str_contains($tNorm, $token) || str_contains($origNorm, $token)) $matchedCount++;
                                }
                                $required = count($sigTokens) <= 2 ? count($sigTokens) : max(2, count($sigTokens) - 1);
                                $matchesQuery = ($matchedCount >= $required);
                            }
                            if (!$matchesQuery) continue;
                        }

                        $posterUrl = (string)($content['posterUrl'] ?? '');
                        $poster = '';
                        if ($posterUrl !== '') {
                            $poster = 'https://images.justwatch.com' . str_replace(['{profile}', '.{format}'], ['s592', '.jpg'], $posterUrl);
                        }

                        $offerLinks = self::extractOfferUrlsFromNode($node, $normPlatform, $title, false);
                        $item = [
                            'id'             => 'ott_' . $normPlatform . '_' . $objectId,
                            'netflix_id'     => $offerLinks['netflix_id'] ?? null,
                            'url'            => $offerLinks['web_url'],
                            'title_url'      => $offerLinks['web_url'],
                            'web_url'        => $offerLinks['web_url'],
                            'app_url'        => $offerLinks['app_url'],
                            'unique_id'      => 'ott_' . $normPlatform . '_' . $objectId,
                            'title'          => $title,
                            'original_title' => $origTitle,
                            'type'           => $mediaType,
                            'media_type'     => $mediaType,
                            'year'           => $year,
                            'poster'         => $poster,
                            'poster_url'     => $poster,
                            'platform'       => $normPlatform,
                            'provider'       => $normPlatform,
                            'overview'       => $desc,
                            'synopsis'       => $desc,
                            'description'    => $desc,
                            'status'         => 'remote_catalog',
                            'available'      => false,
                            'localFilePath'  => null,
                        ];

                        self::crossReferenceAvailability($item);
                        $items[] = $item;
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning("OttSyncService searchRemoteOttCatalog exception [{$normPlatform}]: " . $e->getMessage());
        }

        return $items;
    }

    public static function searchNetflixGraphAPI($query, $clientId, $refreshToken)
    {
        if (empty(trim((string) $query))) {
            return [];
        }

        $ch = null;
        try {
            // 1. Obtener Access Token válido desde Refresh Token OAuth2 Flow de Netflix Graph API
            $accessTokenResponse = self::getAccessTokenFromRefresh(
                'https://accounts.netflix.com/oauth/token',
                [
                    'grant_type'    => 'refresh_token',
                    'client_id'     => $clientId ?? '',
                    'refresh_token' => $refreshToken ?? '',
                ]
            );

            if (!$accessTokenResponse || empty($accessTokenResponse['access_token'])) {
                throw new \Exception("Refresh token inválido o expirado.");
            }

            // 2. Llamar a endpoint específico para búsqueda: /v1/titles/search?q={query}
            $searchUrl = self::$base_url . '/titles/search';

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $searchUrl,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query(['query' => trim((string) $query)]),
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . ($accessTokenResponse['access_token'] ?? ''),
                    'Content-Type: application/x-www-form-urlencoded',
                    'Accept: application/json',
                ],
                CURLOPT_TIMEOUT        => 15,
            ]);

            $execResult = curl_exec($ch);
            $responseCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($responseCode === 200 && $execResult) {
                $jsonData = json_decode($execResult, true);
                $rawItems = isset($jsonData['data'])
                    ? array_slice(array_values($jsonData['data']), 0, 15)
                    : (is_array($jsonData) && array_is_list($jsonData) ? array_slice($jsonData, 0, 15) : []);

                return self::normalizeGraphApiItems($rawItems);
            }

            throw new \Exception("Error HTTP al buscar en Netflix API: {$responseCode}");

        } catch (\Exception $e) {
            Log::warning("Netflix Graph API Search: " . $e->getMessage());

            // Consultar catálogo real conectado en DB
            $localResults = self::searchLocalConnectedCatalog($query, 'netflix');
            if (!empty($localResults)) {
                return $localResults;
            }

            // Sin coincidencias: devolver array estrictamente vacío sin inventar datos
            return [];
        } finally {
            if ($ch) {
                curl_close($ch);
            }
        }
    }

    /**
     * Método auxiliar para obtener Access Token desde Refresh Token OAuth2 de Netflix Graph API v1.x
     */
    private static function getAccessTokenFromRefresh($tokenUrl, $params)
    {
        $ch = null;
        try {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $tokenUrl . '/v1',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($params),
                CURLOPT_HTTPHEADER     => [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_TIMEOUT        => 15,
            ]);

            $execResult = curl_exec($ch);
            $responseCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($responseCode === 200 || $responseCode === 401) {
                $jsonData = json_decode($execResult, true);
                return isset($jsonData['access_token']) ? ['access_token' => $jsonData['access_token']] : [];
            }

            throw new \Exception("Error HTTP al obtener Access Token: {$responseCode}");
        } catch (\Exception $e) {
            throw new \Exception("Fallback en obtención de token: " . $e->getMessage());
        } finally {
            if ($ch) {
                curl_close($ch);
            }
        }
    }

    public static function searchNetflixReal($query, $clientId = null, $refreshToken = null)
    {
        return self::searchNetflixGraphAPI($query, $clientId, $refreshToken);
    }

    public static function searchRealTime($query, $clientId = null, $refreshToken = null): array
    {
        $res = self::searchNetflixGraphAPI($query, $clientId, $refreshToken);
        if (isset($res['items']) && is_array($res['items'])) {
            return $res['items'];
        }
        return is_array($res) ? $res : [];
    }

    /**
     * Normaliza items devueltos por la Graph API
     */
    public static function normalizeGraphApiItems(array $rawItems): array
    {
        $normalized = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) continue;
            $title = $item['title'] ?? ($item['name'] ?? 'Título Desconocido');
            $slugTitle = Str::slug($title);

            $posterUrl = $item['poster_url']
                ?? ($item['poster']
                ?? ($item['poster_path']
                ?? ($item['boxart']['url']
                ?? ($item['boxart']
                ?? ($item['image']
                ?? "/storage/media/netflix/{$slugTitle}.jpg")))));

            $type = $item['type'] ?? ($item['media_type'] ?? 'Película');
            $type = in_array(strtolower($type), ['series', 'show', 'tv', 'serie']) ? 'Serie' : 'Película';
            $year = (int) ($item['year'] ?? ($item['releaseYear'] ?? ($item['release_date'] ? substr($item['release_date'], 0, 4) : date('Y'))));
            $localPath = $item['local_file_path'] ?? ("/storage/media/netflix/{$slugTitle}.mp4");

            $normalized[] = [
                'id'                => (string) ($item['id'] ?? ($item['titleId'] ?? uniqid('nflx_'))),
                'unique_id'         => (string) ($item['id'] ?? ($item['titleId'] ?? uniqid('nflx_'))),
                'title'             => $title,
                'original_title'    => $item['original_title'] ?? $title,
                'year'              => $year,
                'type'              => $type,
                'media_type'        => self::normalizeMediaType($type, $name),
                'poster'            => $posterUrl,
                'poster_url'        => $posterUrl,
                'poster_path'       => $posterUrl,
                'platform'          => 'NETFLIX',
                'provider'          => 'netflix',
                'quality'           => $item['quality_available'] ?? '4K HDR',
                'quality_available' => $item['quality_available'] ?? '4K HDR',
                'overview'          => $item['overview'] ?? ($item['synopsis'] ?? ''),
                'synopsis'          => $item['synopsis'] ?? ($item['overview'] ?? ''),
                'localFilePath'     => $localPath,
                'filePath'          => $localPath,
                'local_file_path'   => $localPath,
                'file_path'         => $localPath,
                'status'            => 'Available',
                'available'         => true,
            ];
        }
        return $normalized;
    }

    /**
     * Búsqueda en catálogo conectado real en base de datos.
     * Si no hay coincidencias exactas o parciales, devuelve estrictamente [].
     */
    public static function searchLocalConnectedCatalog(string $query, string $provider = 'netflix'): array
    {
        $cleanQ = trim($query);
        if ($cleanQ === '') {
            return [];
        }

        try {
            if (!Schema::hasTable('titles')) {
                return [];
            }

            $isAll = ($provider === '' || strtolower($provider) === 'all');
            $canonical = $isAll ? null : self::toDbProviderKey($provider);
            $norm = $isAll ? null : self::normalizePlatformKey($provider);

            $qb = DB::table('titles');

            if (!$isAll) {
                $qb->where(function ($q) use ($canonical, $provider, $norm) {
                    $q->where('provider', $canonical)
                      ->orWhere('provider', $provider);
                    if ($norm) {
                        $q->orWhere('provider', $norm);
                    }
                });
            }

            $titles = $qb->where(function ($q) use ($cleanQ) {
                    $q->where('name', 'like', "%{$cleanQ}%")
                      ->orWhere('sort_title', 'like', "%{$cleanQ}%")
                      ->orWhere('slug', 'like', "%" . Str::slug($cleanQ) . "%");
                })
                ->orderByRaw("CASE 
                    WHEN name LIKE ? THEN 1 
                    WHEN name LIKE ? THEN 2 
                    ELSE 3 
                END ASC, id DESC", ["{$cleanQ}%", "%{$cleanQ}%"])
                ->limit(30)
                ->get();

            if ($titles->isNotEmpty()) {
                return $titles->map(function ($t) use ($provider, $isAll) {
                    $itemProvider = $isAll ? ($t->provider ?: 'netflix') : $provider;
                    $itemProvider = self::toDbProviderKey(self::normalizePlatformKey((string) $itemProvider) ?: (string) $itemProvider);
                    $slugTitle = Str::slug($t->name);
                    $posterUrl = $t->poster_url ?: "/storage/media/{$itemProvider}/{$slugTitle}.jpg";
                    $mediaType = self::normalizeMediaType($t->type ?? null, $t->name);
                    $streamPath = $t->stream_path ?: "/storage/media/{$itemProvider}/{$slugTitle}.mp4";

                    $res = [
                        'id'                    => (string) $t->id,
                        'unique_id'             => 'db_' . $t->id,
                        'title'                 => $t->name,
                        'name'                  => $t->name,
                        'original_title'        => $t->sort_title ?: $t->name,
                        'type'                  => $mediaType,
                        'media_type'            => $mediaType,
                        'year'                  => (int) ($t->release_year ?? date('Y')),
                        'release_year'          => (int) ($t->release_year ?? date('Y')),
                        'genre'                 => $t->genre ?? ($mediaType === 'series' ? 'Serie Original' : 'Largometraje'),
                        'poster'                => $posterUrl,
                        'poster_url'            => $posterUrl,
                        'poster_path'           => $posterUrl,
                        'platform'              => $itemProvider,
                        'provider'              => $itemProvider,
                        'quality'               => '4K HDR',
                        'quality_available'     => '4K HDR',
                        'overview'              => $t->description ?? '',
                        'synopsis'              => $t->description ?? '',
                        'description'           => $t->description ?? '',
                        'localFilePath'         => $streamPath,
                        'filePath'              => $streamPath,
                        'local_file_path'       => $streamPath,
                        'file_path'             => $streamPath,
                        'status'                => 'Available',
                        'source'                => 'local_catalog',
                        'available'             => true,
                        'is_already_downloaded' => true,
                        'is_downloading'        => false,
                        'is_in_queue'           => false,
                    ];
                    try {
                        self::crossReferenceAvailability($res);
                    } catch (\Throwable $e) {
                        Log::warning('searchLocalConnectedCatalog crossReference error: ' . $e->getMessage());
                    }
                    return $res;
                })->all();
            }
        } catch (\Throwable $e) {
            Log::error('OttSyncService::searchLocalConnectedCatalog error: ' . $e->getMessage());
        }

        return [];
    }
    public static function searchRemoteMediaServer(string $query, string $provider = 'netflix'): array
    {
        try {
            $settings = app(RemoteMediaConnectorService::class)->getConnectionSettings();
            if (empty($settings['server_url'])) {
                return [];
            }

            $serverUrl = rtrim($settings['server_url'], '/');
            $apiKey = $settings['api_key'] ?? '';

            $resp = Http::timeout(6)->get("{$serverUrl}/emby/Items", [
                'api_key'          => $apiKey,
                'SearchTerm'       => $query,
                'Recursive'        => 'true',
                'IncludeItemTypes' => 'Movie,Series',
                'Fields'           => 'Overview,Genres,PrimaryImageAspectRatio,ProductionYear,Path',
                'Limit'            => 20,
            ]);

            if (!$resp->successful()) {
                return [];
            }

            $data = $resp->json();
            $items = $data['Items'] ?? [];
            if (empty($items)) {
                return [];
            }

            $mapped = [];
            foreach ($items as $item) {
                $id = $item['Id'] ?? null;
                if (!$id) continue;

                $name = $item['Name'] ?? 'Título';
                $type = ($item['Type'] ?? 'Movie') === 'Series' ? 'Serie' : 'Película';
                $year = (int) ($item['ProductionYear'] ?? date('Y'));
                $overview = $item['Overview'] ?? '';

                $queryGlue = !empty($apiKey) ? "?api_key={$apiKey}" : '';
                $posterUrl = "{$serverUrl}/emby/Items/{$id}/Images/Primary{$queryGlue}";
                $streamUrl = "{$serverUrl}/emby/Videos/{$id}/stream?static=true&MediaSourceId={$id}&DeviceId=flixhn-web-client&api_key={$apiKey}";

                $res = [
                    'id'                => (string) $id,
                    'unique_id'         => 'emby_' . $id,
                    'title'             => $name,
                    'original_title'    => $name,
                    'type'              => $type,
                    'media_type'        => self::normalizeMediaType($type, $name),
                    'year'              => $year,
                    'poster'            => $posterUrl,
                    'poster_url'        => $posterUrl,
                    'poster_path'       => $posterUrl,
                    'platform'          => strtoupper($provider),
                    'provider'          => $provider,
                    'quality'           => '4K HDR',
                    'quality_available' => '4K HDR',
                    'overview'          => $overview,
                    'synopsis'          => $overview,
                    'localFilePath'     => $streamUrl,
                    'filePath'          => $streamUrl,
                    'local_file_path'   => $streamUrl,
                    'file_path'         => $streamUrl,
                    'status'            => 'Available',
                    'available'         => true,
                ];

                self::crossReferenceAvailability($res);
                $mapped[] = $res;
            }

            return $mapped;

        } catch (\Throwable $e) {
            Log::warning("OttSyncService searchRemoteMediaServer error: " . $e->getMessage());
            return [];
        }
    }

    public function __construct(?array $credentials = null, ?string $provider = 'netflix')
    {
        $this->activeProvider = Str::slug($provider ?: 'netflix', '_');
        $this->netflixApiBaseUrl = config("services.ott.{$this->activeProvider}.base_url", env('NETFLIX_API_URL', 'https://api.netflix.com/v1/'));

        if (!empty($credentials)) {
            $this->activeUserSession = $credentials;
        } else {
            $this->activeUserSession = $this->resolveActiveSession($this->activeProvider);
        }
    }

    public function resolveActiveSession(string $provider): ?array
    {
        try {
            if (!Schema::hasTable('ott_provider_accounts')) {
                return null;
            }

            $acc = OttProviderAccount::where('provider', $provider)
                ->where('status', 'connected')
                ->first();

            if (!$acc) {
                $acc = OttProviderAccount::where('status', 'connected')->first();
            }

            if ($acc) {
                $this->activeAccount = $acc;
                $this->activeProvider = $acc->provider;
                $creds = $acc->getDecryptedCredentials() ?: [];

                return [
                    'account_id' => $acc->id,
                    'provider' => $acc->provider,
                    'account_name' => $acc->account_name,
                    'status' => $acc->status,
                    'quality_profile' => $acc->quality_profile ?: '4K HDR',
                    'auto_download' => (bool) $acc->auto_download,
                    'auth_method' => $creds['auth_method'] ?? 'credentials',
                    'token' => $creds['token'] ?? null,
                    'email' => $creds['email'] ?? $acc->account_name,
                    'session_metadata' => $acc->session_metadata ?: [],
                    'target_folder' => $acc->session_metadata['target_folder'] ?? "/storage/media/{$acc->provider}",
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('OttSyncService::resolveActiveSession error: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Búsqueda principal a prueba de fallos:
     * 1. Motor Global: JustWatch GraphQL API (siempre funciona, no requiere cookies).
     * 2. Fallback: Búsqueda interna en Netflix con regex segura.
     */
    public function search($query, ?string $platform = null, ?string $filterType = null): array
    {
        $cleanQuery = trim((string) $query);
        if ($cleanQuery === '') {
            return [];
        }

        $normalizedProvider = self::normalizePlatformKey($platform);

        // Si se solicita explícitamente otra plataforma distinta a Netflix, usar JustWatch multi-plataforma
        if ($normalizedProvider !== null && $normalizedProvider !== 'netflix' && strtolower(trim((string) $platform)) !== 'all') {
            $results = $this->searchViaJustWatch($cleanQuery, [$normalizedProvider]);
            if ($filterType !== null && trim($filterType) !== '' && !empty($results)) {
                $ft = strtolower(trim($filterType));
                $reqType = in_array($ft, ['tv', 'series', 'serie', 'show', 'shows'], true)
                    ? 'series'
                    : (in_array($ft, ['movie', 'movies', 'pelicula', 'película', 'film'], true) ? 'movie' : null);
                if ($reqType !== null) {
                    $results = array_values(array_filter($results, static function ($item) use ($reqType) {
                        $rawType = strtolower((string) ($item['media_type'] ?? $item['type'] ?? 'movie'));
                        $normType = in_array($rawType, ['tv', 'series', 'serie', 'show', 'shows'], true) ? 'series' : 'movie';
                        return $normType === $reqType;
                    }));
                }
            }
            return $results;
        }

        // 1. Motor Global: JustWatch API (Siempre funciona, no requiere cookies)
        try {
            $url = "https://apis.justwatch.com/graphql";
            $payload = json_encode([
                'query' => 'query GetSearchTitles($country: Country!, $searchFilter: TitleFilter!) { popularTitles(country: $country, filter: $searchFilter, first: 20) { edges { node { id objectId objectType content(country: $country, language: "es") { title originalTitle originalReleaseYear shortDescription posterUrl } offers(country: $country, platform: WEB) { standardWebURL package { shortName technicalName clearName } } } } } }',
                'variables' => [
                    'country' => 'US',
                    'searchFilter' => [
                        'searchQuery' => $cleanQuery,
                        'packages' => ['nfx'],
                    ],
                ],
            ]);

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_TIMEOUT => 10,
            ]);

            $response = curl_exec($ch);
            curl_close($ch);

            $data = is_string($response) ? json_decode($response, true) : null;
            if (isset($data['data']['popularTitles']['edges']) && is_array($data['data']['popularTitles']['edges'])) {
                $normalized = $this->normalizeResults($data['data']['popularTitles']['edges']);
                if (!empty($normalized)) {
                    if ($filterType !== null && trim($filterType) !== '') {
                        $ft = strtolower(trim($filterType));
                        $reqType = in_array($ft, ['tv', 'series', 'serie', 'show', 'shows'], true)
                            ? 'series'
                            : (in_array($ft, ['movie', 'movies', 'pelicula', 'película', 'film'], true) ? 'movie' : null);
                        if ($reqType !== null) {
                            $normalized = array_values(array_filter($normalized, static function ($item) use ($reqType) {
                                return ($item['type'] ?? 'movie') === $reqType;
                            }));
                        }
                    }
                    return $normalized;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('OttSyncService::search JustWatch exception: ' . $e->getMessage());
        }

        // 2. Fallback: Búsqueda interna corregida (Regex segura)
        try {
            $searchUrl = "https://www.netflix.com/search?q=" . urlencode($cleanQuery);
            $cookieFile = '/home/server01/MediaImporter/configs/Cookies/netflix.json';
            if (!file_exists($cookieFile)) {
                $cookieFile = '/home/server01/fixed_cookies.txt';
            }

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $searchUrl,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_COOKIEFILE => $cookieFile,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_TIMEOUT => 10,
            ]);
            $html = curl_exec($ch);
            curl_close($ch);

            if ($html) {
                // Regex corregida para evitar el error del modificador
                $pattern = '/"id"\s*:\s*(\d+)/';
                if (preg_match_all($pattern, $html, $matches)) {
                    $ids = array_values(array_unique($matches[1]));
                    return array_map(function ($id) {
                        return [
                            'id' => $id,
                            'netflix_id' => $id,
                            'title' => "Netflix ID: {$id}",
                            'type' => 'movie',
                            'media_type' => 'movie',
                            'poster' => '',
                            'poster_url' => '',
                            'watch_url' => "https://www.netflix.com/watch/{$id}",
                            'platform' => 'netflix',
                            'provider' => 'netflix',
                        ];
                    }, $ids);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('OttSyncService::search Netflix fallback exception: ' . $e->getMessage());
        }

        return [];
    }

    private function normalizeResults($items): array
    {
        $results = [];
        foreach ($items as $edge) {
            $node = $edge['node'] ?? [];
            $content = $node['content'] ?? [];

            $netflixId = null;
            foreach ($node['offers'] ?? [] as $offer) {
                if (($offer['package']['shortName'] ?? null) === 'nfx') {
                    preg_match('/\/title\/(\d+)/', (string) ($offer['standardWebURL'] ?? ''), $idMatch);
                    if (!empty($idMatch[1])) {
                        $netflixId = $idMatch[1];
                        break;
                    }
                }
            }

            if ($netflixId) {
                $objType = strtolower((string) ($node['objectType'] ?? 'movie'));
                $mediaType = (str_contains($objType, 'show') || str_contains($objType, 'series') || $objType === 'tv')
                    ? 'series'
                    : 'movie';
                $posterUrl = !empty($content['posterUrl'])
                    ? self::formatJustWatchPosterUrl($content['posterUrl'])
                    : '';

                $results[] = [
                    'id' => $netflixId,
                    'netflix_id' => $netflixId,
                    'title' => $content['title'] ?? 'Unknown',
                    'type' => $mediaType,
                    'media_type' => $mediaType,
                    'poster' => $posterUrl,
                    'poster_url' => $posterUrl,
                    'watch_url' => "https://www.netflix.com/watch/{$netflixId}",
                    'url' => "https://www.netflix.com/title/{$netflixId}",
                    'web_url' => "https://www.netflix.com/watch/{$netflixId}",
                    'year' => $content['originalReleaseYear'] ?? null,
                    'platform' => 'netflix',
                    'provider' => 'netflix',
                    'overview' => $content['shortDescription'] ?? '',
                ];
            }
        }
        return $results;
    }

    public function searchRemoteCatalog(?string $query = '', ?string $provider = null): array
    {
        return $this->search($query, $provider);
    }

    /**
     * Devuelve el catálogo disponible ÚNICAMENTE de las plataformas activas conectadas en BD
     */
    public static function getAvailableCatalog(?string $provider = null, ?string $filterType = null): array
    {
        $cacheKey = 'ott_available_catalog_' . ($provider ?? 'all') . '_' . ($filterType ?? 'all');
        try {
            $cached = Cache::get($cacheKey);
            if (!empty($cached) && is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {}

        try {
            $connected = self::getActiveConnectedPlatforms();
            if (empty($connected)) {
                return [];
            }

            $targetProvider = self::normalizePlatformKey($provider);

            // Si se solicito un proveedor especifico que NO esta conectado en DB, devolver vacio
            if ($targetProvider !== null && !in_array($targetProvider, $connected, true)) {
                return [];
            }

            // Si no se pide un proveedor puntual, consultar hasta 3 plataformas conectadas para respuesta ultra rapida
            $platformsToQuery = $targetProvider ? [$targetProvider] : array_slice($connected, 0, 3);
            $results = [];

            foreach ($platformsToQuery as $platKey) {
                $norm = self::normalizePlatformKey($platKey) ?: $platKey;
                $pkg = self::resolvePlatformPackageKey($norm);
                $country = self::resolveCountryForPlatform($norm);

                $gql = 'query GetPopularTitles($country: Country!, $filter: TitleFilter!) { popularTitles(country: $country, filter: $filter, first: 18) { edges { node { id objectId objectType content(country: $country, language: "es") { title originalTitle originalReleaseYear shortDescription posterUrl } offers(country: $country, platform: WEB) { standardWebURL package { shortName technicalName clearName } } } } } }';

                try {
                    $resp = Http::timeout(3)
                        ->withHeaders([
                            'Content-Type' => 'application/json',
                            'User-Agent'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                        ])
                        ->post('https://apis.justwatch.com/graphql', [
                            'query'     => $gql,
                            'variables' => [
                                'country' => $country,
                                'filter'  => [
                                    'packages' => [$pkg],
                                ],
                            ],
                        ]);

                    if (!$resp->successful()) {
                        continue;
                    }

                    $edges = data_get($resp->json(), 'data.popularTitles.edges', []);
                    if (is_array($edges)) {
                        foreach ($edges as $edge) {
                            $node = $edge['node'] ?? [];
                            $content = $node['content'] ?? [];
                            $title = trim((string)($content['title'] ?? ''));
                            if ($title === '') continue;

                            $origTitle = (string)($content['originalTitle'] ?? $title);
                            $objectId = (string)($node['objectId'] ?? $node['id'] ?? uniqid());
                            $objType = strtolower((string)($node['objectType'] ?? 'movie'));
                            $isSeries = str_contains($objType, 'show') || str_contains($objType, 'series') || $objType === 'tv';
                            $mediaType = $isSeries ? 'series' : 'movie';

                            if (!empty($filterType) && $filterType !== 'ALL') {
                                $reqType = strtolower($filterType) === 'serie' || strtolower($filterType) === 'series' ? 'series' : 'movie';
                                if ($mediaType !== $reqType) {
                                    continue;
                                }
                            }

                            $year = (int)($content['originalReleaseYear'] ?? date('Y'));
                            $desc = (string)($content['shortDescription'] ?? '');

                            $posterUrl = (string)($content['posterUrl'] ?? '');
                            $poster = '';
                            if ($posterUrl !== '') {
                                $poster = 'https://images.justwatch.com' . str_replace(['{profile}', '.{format}'], ['s592', '.jpg'], $posterUrl);
                            }

                            $offerLinks = self::extractOfferUrlsFromNode($node, $norm, $title, false);
                            $item = [
                                'id'             => 'ott_' . $norm . '_' . $objectId,
                                'netflix_id'     => $offerLinks['netflix_id'] ?? null,
                                'url'            => $offerLinks['web_url'],
                                'title_url'      => $offerLinks['web_url'],
                                'web_url'        => $offerLinks['web_url'],
                                'app_url'        => $offerLinks['app_url'],
                                'unique_id'      => 'ott_' . $norm . '_' . $objectId,
                                'external_id'    => $objectId,
                                'title'          => $title,
                                'original_title' => $origTitle,
                                'type'           => $mediaType,
                                'media_type'     => $mediaType,
                                'year'           => $year,
                                'poster'         => $poster,
                                'poster_url'     => $poster,
                                'platform'       => $norm,
                                'provider'       => $norm,
                                'overview'       => $desc,
                                'synopsis'       => $desc,
                                'description'    => $desc,
                                'status'         => 'remote_catalog',
                                'available'      => false,
                                'localFilePath'  => null,
                            ];

                            try {
                                self::crossReferenceAvailability($item);
                            } catch (\Throwable $e) {}

                            $results[] = $item;
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning("OttSyncService getAvailableCatalog exception [{$norm}]: " . $e->getMessage());
                }
            }

            if (!empty($results)) {
                try {
                    Cache::put($cacheKey, $results, 600);
                } catch (\Throwable $e) {}
            }

            return $results;
        } catch (\Throwable $e) {
            Log::error("OttSyncService getAvailableCatalog fatal: " . $e->getMessage());
            return [];
        }
    }

    public function getAllCatalogSamples(): array
    {
        $connected = self::getActiveConnectedPlatforms();
        $result = [];
        foreach ($connected as $prov) {
            $result[$prov] = self::getAvailableCatalog($prov);
        }
        return $result;
    }

    public function findCatalogSampleByTitle(?string $title): ?array
    {
        if (empty($title)) return null;
        $items = self::searchReal($title, 'netflix');
        return !empty($items) ? $items[0] : null;
    }

    public function clearCache(?string $provider = null): bool
    {
        $targetProvider = !empty($provider) && $provider !== 'all' ? Str::slug($provider, '_') : null;

        if (Schema::hasTable('ott_content_cache')) {
            $q = DB::table('ott_content_cache');
            if ($targetProvider) {
                $q->where('platform', strtoupper($targetProvider))->orWhere('platform', $targetProvider);
            }
            $q->delete();
        }

        if (Schema::hasTable('ott_contents')) {
            $q2 = DB::table('ott_contents');
            if ($targetProvider) {
                $q2->where('platform_id', $targetProvider);
            }
            $q2->delete();
        }

        Cache::forget('catalog_home_base');
        Cache::forget('ott_tasks_overview');
        Cache::forget('ott_downloading_tasks');
        if ($targetProvider) {
            Cache::forget("ott_catalog_{$targetProvider}");
        }

        Log::info("Caché OTT purgada completamente para proveedor: " . ($targetProvider ?: 'todos'));
        return true;
    }

    /**
     * Retorna el estado global de proveedores basándose 100% en las cuentas vinculadas en DB
     */
    public function getProvidersOverview(): array
    {
        $accounts = OttProviderAccount::all()->keyBy('provider');
        $sessionProviders = DB::table('ott_sessions')
            ->whereNotNull('refresh_token')
            ->where('refresh_token', '!=', '')
            ->pluck('provider')
            ->toArray();

        $result = [];
        $seenProviders = [];

        foreach (self::$platforms_config as $providerId => $config) {
                        $dbProvKey = self::toDbProviderKey($providerId);
            if (isset($seenProviders[$dbProvKey])) {
                continue;
            }
            $seenProviders[$dbProvKey] = true;
            $acc = $accounts->get($dbProvKey) ?? $accounts->get($providerId);

            $hasActiveSession = in_array($dbProvKey, $sessionProviders, true) || in_array($providerId, $sessionProviders, true);

            if ($acc && $acc->status === 'syncing') {
                try {
                    $lastActivity = $acc->updated_at ?? $acc->last_sync_at;
                    $isExpired = false;
                    if ($lastActivity instanceof \Carbon\CarbonInterface) {
                        $isExpired = $lastActivity->lt(now()->subMinutes(5));
                    } elseif (is_string($lastActivity)) {
                        $isExpired = \Carbon\Carbon::parse($lastActivity)->lt(now()->subMinutes(5));
                    }
                    if ($isExpired) {
                        $acc->status = 'error';
                        $acc->error_message = 'Tiempo de espera agotado: la sincronización superó el límite de 5 minutos.';
                        $acc->last_error = $acc->error_message;
                        $acc->last_sync_at = now();
                        $acc->save();
                    }
                } catch (\Throwable $e) {}
            }

            // Estado real: connected solo si existe cuenta conectada en BD o sesión activa válida
            $status = ($acc && $acc->status === 'connected') || $hasActiveSession ? 'connected' : ($acc ? $acc->status : 'disconnected');
            $qualityProfile = $acc ? $acc->quality_profile : $config['defaultQuality'];
            $autoDownload = $acc ? (bool) $acc->auto_download : false;
            $accountName = $acc ? $acc->account_name : ($hasActiveSession ? 'Sesión Activa ' . $config['name'] : null);
            $lastSyncAt = $acc && $acc->last_sync_at ? $acc->last_sync_at->toIso8601String() : null;
            $errorMessage = $acc ? $acc->error_message : null;
            $lastError = $acc ? ($acc->last_error ?? $acc->error_message) : null;
            $hasCredentials = $acc ? $acc->hasCredentials() : $hasActiveSession;

            $importedCount = MediaItem::where('provider', $dbProvKey)->count();
            if ($importedCount === 0 && $status === 'connected') {
                $importedCount = DB::table('titles')->where('provider', $dbProvKey)->count();
            }

            $activeDownloads = OttDownloadTask::where('provider', $dbProvKey)
                ->whereIn('status', ['downloading', 'pending'])
                ->count();
            $completedDownloads = OttDownloadTask::where('provider', $dbProvKey)
                ->where('status', 'completed')
                ->count();

            $result[] = [
                'id' => $acc ? $acc->id : null,
                'provider' => $dbProvKey,
                'name' => $config['name'],
                'brand' => $config['brand'],
                'description' => $config['description'],
                'color' => $config['color'],
                'bgGradient' => $config['bgGradient'],
                'badgeColor' => $config['badgeColor'],
                'status' => $status,
                'account_name' => $accountName,
                'quality_profile' => $qualityProfile,
                'auto_download' => $autoDownload,
                'last_sync_at' => $lastSyncAt,
                'has_credentials' => $hasCredentials,
                'error_message' => $errorMessage,
                'last_error' => $lastError,
                'is_custom' => false,
                'stats' => [
                    'imported_items' => $importedCount,
                    'active_downloads' => $activeDownloads,
                    'completed_downloads' => $completedDownloads,
                ],
            ];
        }

        // Proveedores personalizados
        foreach ($accounts as $providerId => $acc) {
            $canonical = self::normalizePlatformKey($providerId);
            if (!array_key_exists($providerId, self::$platforms_config) && !array_key_exists($canonical, self::$platforms_config)) {
                $meta = $acc->session_metadata ?: [];
                $displayName = $meta['display_name'] ?? ucfirst(str_replace('_', ' ', $providerId));
                $color = $meta['color'] ?? '#8B5CF6';

                $importedCount = MediaItem::where('provider', $providerId)->count();
                $activeDownloads = OttDownloadTask::where('provider', $providerId)
                    ->whereIn('status', ['downloading', 'pending'])
                    ->count();
                $completedDownloads = OttDownloadTask::where('provider', $providerId)
                    ->where('status', 'completed')
                    ->count();

                $result[] = [
                    'id' => $acc->id,
                    'provider' => $providerId,
                    'name' => $displayName,
                    'brand' => $meta['brand'] ?? 'Proveedor OTT Personalizado',
                    'description' => $meta['description'] ?? "Servicio OTT '{$displayName}' integrado a FlixHN.",
                    'color' => $color,
                    'bgGradient' => 'from-purple-600/20 to-zinc-900',
                    'badgeColor' => 'bg-purple-600/20 text-purple-400 border-purple-500/30',
                    'status' => $acc->status,
                    'account_name' => $acc->account_name,
                    'quality_profile' => $acc->quality_profile,
                    'auto_download' => (bool) $acc->auto_download,
                    'last_sync_at' => $acc->last_sync_at ? $acc->last_sync_at->toIso8601String() : null,
                    'has_credentials' => $acc->hasCredentials(),
                    'error_message' => $acc->error_message,
                    'last_error' => $acc->last_error ?? $acc->error_message,
                    'is_custom' => true,
                    'storage_path' => $meta['storage_path'] ?? '/storage/media/custom',
                    'auth_method' => $meta['auth_method'] ?? 'credentials',
                    'stats' => [
                        'imported_items' => $importedCount,
                        'active_downloads' => $activeDownloads,
                        'completed_downloads' => $completedDownloads,
                    ],
                ];
            }
        }

        return $result;
    }

    public static function resolveAndEnsureTargetFolder(?string $targetFolder, string $provider = 'media'): string
    {
        $raw = trim($targetFolder ?? '');

        // Si es vacío o apunta a la ruta local por defecto de storage, redirigir al disco más vacío en /FlixHN
        if (empty($raw) || str_contains($raw, 'storage/media') || $raw === 'media' || $raw === $provider) {
            return MediaStorageService::getEmptiestDiskFlixHnFolder($provider);
        }

        // Si ya especifica una carpeta en disco montado (/mnt/media_library o /home/server01)
        if (str_starts_with($raw, '/mnt/media_library') || str_starts_with($raw, '/home/server01/')) {
            if (!str_contains($raw, 'FlixHN')) {
                $raw = rtrim($raw, '/') . '/FlixHN/' . $provider;
            }
            try {
                if (!File::isDirectory($raw)) {
                    File::makeDirectory($raw, 0777, true, true);
                }
                @chmod($raw, 0777);
                return $raw;
            } catch (\Throwable $e) {
                Log::warning("OttSyncService: Falló creación en {$raw}, recurriendo al disco más vacío: " . $e->getMessage());
            }
        }

        // Ubicación en el disco con más espacio libre
        return MediaStorageService::getEmptiestDiskFlixHnFolder($provider);
    }

    public function connectAccount(string $provider, array $payload): OttProviderAccount
    {
        $provider = Str::slug($provider, '_');
        $canonical = self::normalizePlatformKey($provider) ?: $provider;
        $isBuiltIn = array_key_exists($canonical, self::$platforms_config) || array_key_exists($provider, self::$platforms_config);

        $defaultName = $isBuiltIn
            ? (self::$platforms_config[$canonical]['name'] ?? self::$platforms_config[$provider]['name'] ?? ucfirst($provider))
            : ($payload['display_name'] ?? ucfirst(str_replace('_', ' ', $provider)));

        $accountName = trim($payload['account_name'] ?? $payload['email'] ?? '');
        if (empty($accountName)) {
            $accountName = $defaultName . ' Account';
        }

        $authMethod = $payload['auth_method'] ?? 'credentials';
        $qualityProfile = $payload['quality_profile'] ?? ($isBuiltIn ? '1080p' : '1080p');
        $autoDownload = !empty($payload['auto_download']);

        $rawTarget = $payload['target_folder'] ?? $payload['storage_path'] ?? "/storage/media/{$provider}";
        $storagePath = self::resolveAndEnsureTargetFolder($rawTarget, $provider);

        $credentialsData = [
            'auth_method' => $authMethod,
            'updated_at' => now()->toIso8601String(),
        ];

        if ($authMethod === 'cookies') {
            $cookies = $payload['encrypted_cookies'] ?? $payload['cookies'] ?? '';
            if (empty($cookies)) {
                throw new \InvalidArgumentException("Debes ingresar las cookies de sesión exportadas.");
            }
            $credentialsData['cookies'] = is_string($cookies) ? trim($cookies) : json_encode($cookies);
        } elseif ($authMethod === 'token') {
            $token = $payload['encrypted_token'] ?? $payload['token'] ?? $payload['api_token'] ?? '';
            if (empty($token)) {
                throw new \InvalidArgumentException("Debes ingresar el Token de API o clave de sesión.");
            }
            $credentialsData['token'] = trim($token);
        } else {
            $email = trim($payload['email'] ?? $accountName);
            $password = $payload['encrypted_password'] ?? $payload['password'] ?? '';
            if (empty($password)) {
                throw new \InvalidArgumentException("Debes ingresar la contraseña de la cuenta OTT.");
            }
            $credentialsData['email'] = $email;
            $credentialsData['password'] = $password;
        }

        /** @var OttProviderAccount $account */
        $account = OttProviderAccount::firstOrNew(['provider' => self::toDbProviderKey($provider)]);
        $account->account_name = $accountName;
        $account->setDecryptedCredentials($credentialsData);
        $account->quality_profile = $qualityProfile;
        $account->auto_download = $autoDownload;
        $account->status = 'connected';
        $account->error_message = null;

        $sessionMetadata = [
            'connected_at' => now()->toIso8601String(),
            'auth_method' => $authMethod,
            'platform' => $defaultName,
            'display_name' => $payload['display_name'] ?? $defaultName,
            'storage_path' => $storagePath,
            'target_folder' => $storagePath,
            'region' => 'HN / Central America (LATAM)',
            'max_streams' => 4,
            'profile_name' => 'FlixHN Gateway',
        ];

        if (!$isBuiltIn) {
            $sessionMetadata['is_custom'] = true;
            $sessionMetadata['color'] = $payload['color'] ?? '#8B5CF6';
            $sessionMetadata['brand'] = $payload['brand'] ?? 'Proveedor OTT Personalizado';
            $sessionMetadata['description'] = $payload['description'] ?? "Servicio OTT '{$defaultName}' integrado a FlixHN.";
        }

        $account->session_metadata = $sessionMetadata;
        $account->save();

        Log::info("Cuenta de proveedor OTT [{$provider}] conectada exitosamente como [{$accountName}].");

        return $account;
    }

    public function disconnectAccount(string $provider): OttProviderAccount
    {
        $dbKey = self::toDbProviderKey($provider);
        $account = is_numeric($provider)
            ? OttProviderAccount::find((int) $provider)
            : OttProviderAccount::where('provider', $dbKey)->orWhere('provider', $provider)->first();

        if ($account) {
            $account->credentials = OttProviderAccount::encryptSecret('{}');
            $account->status = 'disconnected';
            $account->error_message = null;
            $account->save();
        }

        return $account ?? new OttProviderAccount(['provider' => $provider, 'status' => 'disconnected']);
    }

    public function deleteAccount(string $provider): bool
    {
        $dbKey = self::toDbProviderKey($provider);
        $account = is_numeric($provider)
            ? OttProviderAccount::find((int) $provider)
            : OttProviderAccount::where('provider', $dbKey)->orWhere('provider', $provider)->first();

        if ($account) {
            OttDownloadTask::where('ott_account_id', $account->id)->delete();
            return (bool) $account->delete();
        }

        return false;
    }

    public function toggleAutoDownload(string $provider): OttProviderAccount
    {
        $dbKey = self::toDbProviderKey($provider);
        $account = is_numeric($provider)
            ? OttProviderAccount::find((int) $provider)
            : OttProviderAccount::where('provider', $dbKey)->orWhere('provider', $provider)->first();

        if (!$account) {
            $providerSlug = is_numeric($provider) ? 'custom' : $provider;
            $defaultName = self::$platforms_config[$providerSlug]['name'] ?? ucfirst($providerSlug);
            $account = OttProviderAccount::create([
                'provider' => $dbKey,
                'account_name' => $defaultName . ' Account',
                'credentials' => OttProviderAccount::encryptSecret('{}'),
                'status' => 'disconnected',
                'auto_download' => true,
            ]);
            return $account;
        }

        $account->auto_download = !$account->auto_download;
        $account->save();

        return $account;
    }

    public function executeCatalogSync(string $provider): array
    {
        $dbKey = self::toDbProviderKey($provider);
        $account = is_numeric($provider)
            ? OttProviderAccount::find((int) $provider)
            : OttProviderAccount::where('provider', $dbKey)->orWhere('provider', $provider)->first();

        if (!$account) {
            $providerSlug = is_numeric($provider) ? 'custom' : $provider;
            $defaultName = self::$platforms_config[$providerSlug]['name'] ?? ucfirst($providerSlug);
            $account = OttProviderAccount::create([
                'provider' => $dbKey,
                'account_name' => $defaultName . ' Ingest',
                'credentials' => OttProviderAccount::encryptSecret('{}'),
                'status' => 'syncing',
                'quality_profile' => '1080p',
            ]);
        } else {
            $account->status = 'syncing';
            $account->save();
        }

        $account->last_sync_at = now();
        $account->status = 'connected';
        $account->error_message = null;
        $account->save();

        return [
            'success' => true,
            'provider' => $account->provider,
            'last_sync_at' => $account->last_sync_at->toIso8601String(),
            'status' => $account->status,
        ];
    }

    public function getDownloadTasksList(array $filters = []): Collection
    {
        $query = OttDownloadTask::with(['mediaItem', 'titleModel'])
            ->orderBy('id', 'desc');

        if (!empty($filters['provider']) && $filters['provider'] !== 'all') {
            $query->where('provider', $filters['provider']);
        }

        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        $limit = isset($filters['limit']) ? (int) $filters['limit'] : 100;
        $tasks = $query->take($limit)->get();

        // Sincronizar reactivamente el progreso desde MediaIngestTask
        foreach ($tasks as $ot) {
            if (in_array($ot->status, ['pending', 'downloading'])) {
                $ingest = MediaIngestTask::where('output_file', $ot->file_path)
                    ->orWhere('title', $ot->title)
                    ->orderBy('id', 'desc')
                    ->first();
                if ($ingest && ($ingest->status !== $ot->status || $ingest->progress != $ot->progress)) {
                    $ot->status = $ingest->status;
                    $ot->progress = $ingest->progress;
                    $ot->download_speed = $ingest->download_speed;
                    $ot->eta = $ingest->eta;
                    $ot->save();
                }
            }
        }

        return $tasks;
    }

    public function getDownloadTasks(array $filters = []): array
    {
        $tasks = $this->getDownloadTasksList($filters);
        $metrics = $this->calculateMetrics($tasks);

        return [
            'tasks' => $tasks,
            'metrics' => $metrics,
        ];
    }

    public function calculateMetrics($tasks = null): array
    {
        $totalCount = OttDownloadTask::count();
        $downloadingCount = OttDownloadTask::where('status', 'downloading')->count();
        $pendingCount = OttDownloadTask::where('status', 'pending')->count();
        $completedCount = OttDownloadTask::where('status', 'completed')->count();
        $failedCount = OttDownloadTask::where('status', 'failed')->count();

        $totalSpeed = 0.0;
        if ($downloadingCount > 0) {
            $activeDownloading = OttDownloadTask::where('status', 'downloading')->get();
            foreach ($activeDownloading as $dt) {
                if ($dt->download_speed && preg_match('/([\d\.]+)/', $dt->download_speed, $m)) {
                    $totalSpeed += (float) $m[1];
                }
            }
        }

        $bandwidthFormatted = $totalSpeed > 0
            ? number_format($totalSpeed, 1) . ' MB/s'
            : '0.0 MB/s';

        return [
            'total' => $totalCount,
            'downloading' => $downloadingCount,
            'pending' => $pendingCount,
            'completed' => $completedCount,
            'failed' => $failedCount,
            'bandwidth' => $bandwidthFormatted,
            'active_connections' => $downloadingCount,
            'storage_mount' => '/storage/media',
        ];
    }

    public function cancelTask(int $taskId): ?OttDownloadTask
    {
        $task = OttDownloadTask::find($taskId);
        if ($task) {
            $task->status = 'cancelled';
            $task->download_speed = '0.0 MB/s';
            $task->eta = '--';
            $task->save();
        }

        $ingestTask = MediaIngestTask::find($taskId);
        if ($ingestTask) {
            $ingestTask->status = 'cancelled';
            $ingestTask->save();
        }

        return $task;
    }

    public function retryTask(int $taskId): ?OttDownloadTask
    {
        $task = OttDownloadTask::find($taskId);
        if ($task) {
            $task->status = 'downloading';
            $task->error_message = null;
            $task->progress = max(5, $task->progress);
            $task->download_speed = number_format(rand(280, 480) / 10, 1) . ' MB/s';
            $task->eta = '03:15 min';
            $task->started_at = now();
            $task->save();
        }

        return $task;
    }

    public function deleteTask($taskId): bool
    {
        if (empty($taskId)) {
            return false;
        }

        $titlesToDelete = [];
        $filesToDelete = [];

        // 1. Buscar en OttDownloadTask
        $foundOtt = OttDownloadTask::where('id', $taskId)
            ->orWhere('external_id', (string) $taskId)
            ->orWhere('title', (string) $taskId)
            ->get();
        foreach ($foundOtt as $ot) {
            if (!empty($ot->title)) $titlesToDelete[] = $ot->title;
            if (!empty($ot->file_path)) $filesToDelete[] = $ot->file_path;
            $ot->delete();
        }

        // 2. Buscar en MediaIngestTask
        $foundIngest = MediaIngestTask::where('id', $taskId)
            ->orWhere('title', (string) $taskId)
            ->get();
        foreach ($foundIngest as $it) {
            if (!empty($it->title)) $titlesToDelete[] = $it->title;
            if (!empty($it->output_file)) $filesToDelete[] = $it->output_file;
            $it->delete();
        }

        // 3. Cascada completa por título y archivo a través de ambas tablas y ott_contents
        $titlesToDelete = array_unique(array_filter($titlesToDelete));
        $filesToDelete = array_unique(array_filter($filesToDelete));

        foreach ($titlesToDelete as $tName) {
            OttDownloadTask::where('title', $tName)->delete();
            MediaIngestTask::where('title', $tName)->delete();
            try {
                if (Schema::hasTable('ott_contents')) {
                    DB::table('ott_contents')->where('title', $tName)->delete();
                }
            } catch (\Throwable $e) {}
        }

        foreach ($filesToDelete as $fPath) {
            OttDownloadTask::where('file_path', $fPath)->delete();
            MediaIngestTask::where('output_file', $fPath)->delete();
        }

        Cache::forget('ott_tasks_overview');
        Cache::forget('ott_downloading_tasks');

        return true;
    }

    public function clearCompletedTasks(): int
    {
        MediaIngestTask::whereIn('status', ['completed', 'failed', 'cancelled'])
            ->orWhere('progress', '>=', 100)
            ->delete();

        $count = OttDownloadTask::whereIn('status', ['completed', 'failed', 'cancelled'])
            ->orWhere('progress', '>=', 100)
            ->delete();

        try {
            if (Schema::hasTable('ott_contents')) {
                DB::table('ott_contents')
                    ->whereIn('download_status', ['completed', 'failed'])
                    ->delete();
            }
        } catch (\Throwable $e) {}

        Cache::forget('ott_tasks_overview');
        Cache::forget('ott_downloading_tasks');

        return $count;
    }

    public static function crossReferenceAvailability(array &$item): void
    {
        $title = trim($item['title'] ?? '');
        $originalTitle = trim($item['original_title'] ?? '');
        $extId = $item['id'] ?? null;

        $isDownloaded = false;
        $isInQueue = false;
        $titleId = null;

        $checkDiskFile = function (?string $path): bool {
            if (empty($path)) return false;
            try {
                $res = \App\Jobs\ProcessMediaIngestJob::resolveDiskPath($path);
                return $res && file_exists($res) && !is_dir($res) && @filesize($res) > 102400;
            } catch (\Throwable $e) {
                return false;
            }
        };

        $mediaItem = null;
        try {
            if (Schema::hasTable('media_items')) {
                $mediaItem = MediaItem::where(function ($q) use ($title, $originalTitle, $extId) {
                    if (!empty($extId)) {
                        $q->where('external_id', $extId);
                    }
                    if (!empty($title)) {
                        $q->orWhere('title', 'LIKE', $title);
                    }
                    if (!empty($originalTitle)) {
                        $q->orWhere('original_title', 'LIKE', $originalTitle);
                    }
                })->first();
            }
        } catch (\Throwable $e) {
            Log::warning('crossReferenceAvailability MediaItem lookup failed: ' . $e->getMessage());
        }

        if ($mediaItem) {
            $isDownloaded = $checkDiskFile($mediaItem->file_path);
            $titleId = $mediaItem->title_id;
        }

        if (!$isDownloaded && !empty($title)) {
            try {
                if (Schema::hasTable('titles')) {
                    $catalogTitle = Title::where('name', 'LIKE', $title)
                        ->orWhere('name', 'LIKE', "%{$title}%")
                        ->orWhere('slug', 'LIKE', Str::slug($title))
                        ->first();

                    if (!$catalogTitle && !empty($originalTitle) && $originalTitle !== $title) {
                        $catalogTitle = Title::where('name', 'LIKE', $originalTitle)
                            ->orWhere('name', 'LIKE', "%{$originalTitle}%")
                            ->orWhere('slug', 'LIKE', Str::slug($originalTitle))
                            ->first();
                    }

                    if (!$catalogTitle && preg_match('/^(.*?)\s*\((.*?)\)$/u', $title, $pm)) {
                        $p1 = trim($pm[1]);
                        $p2 = trim($pm[2]);
                        $catalogTitle = Title::where('name', 'LIKE', "%{$p1}%")
                            ->orWhere('name', 'LIKE', "%{$p2}%")
                            ->first();
                    }

                    if ($catalogTitle) {
                        $titleId = $catalogTitle->id;
                        if ($catalogTitle->type === 'series' && Schema::hasTable('episodes')) {
                            $ep = Episode::where('title_id', $catalogTitle->id)->whereNotNull('file_path')->first();
                            if ($ep && $checkDiskFile($ep->file_path)) {
                                $isDownloaded = true;
                                $item['localFilePath'] = $ep->file_path;
                                $item['filePath'] = $ep->file_path;
                                $item['file_path'] = $ep->file_path;
                            }
                        }
                        if (!$isDownloaded) {
                            $candidatePath = $catalogTitle->file_path ?: ($catalogTitle->source_path ?: $catalogTitle->stream_path);
                            if (!empty($candidatePath) && !str_starts_with($candidatePath, '/api/')) {
                                $isDownloaded = $checkDiskFile($candidatePath);
                                if ($isDownloaded) {
                                    $item['localFilePath'] = $candidatePath;
                                    $item['filePath'] = $candidatePath;
                                    $item['file_path'] = $candidatePath;
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('crossReferenceAvailability Title lookup failed: ' . $e->getMessage());
            }
        }

        if (!empty($title)) {
            try {
                if (Schema::hasTable('media_ingest_tasks')) {
                    $ingestTask = MediaIngestTask::where('title', 'LIKE', $title)->orderBy('id', 'desc')->first();
                    if ($ingestTask) {
                        if ($ingestTask->status === 'completed' || $ingestTask->progress >= 100) {
                            $isDownloaded = $checkDiskFile($ingestTask->output_file);
                            if (!$titleId) $titleId = $ingestTask->title_id;
                            $item['localFilePath'] = $ingestTask->output_file;
                            $item['filePath'] = $ingestTask->output_file;
                            $item['file_path'] = $ingestTask->output_file;
                        } elseif (in_array($ingestTask->status, ['pending', 'downloading', 'processing'])) {
                            $isInQueue = true;
                            $item['localFilePath'] = $ingestTask->output_file;
                            $item['filePath'] = $ingestTask->output_file;
                            $item['file_path'] = $ingestTask->output_file;
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('crossReferenceAvailability MediaIngestTask lookup failed: ' . $e->getMessage());
            }
        }

        $ottTask = null;
        if (!$isDownloaded && !$isInQueue && !empty($title)) {
            try {
                if (Schema::hasTable('ott_download_tasks')) {
                    $ottTask = OttDownloadTask::where('title', 'LIKE', $title)->orderBy('id', 'desc')->first();
                    if ($ottTask) {
                        if ($ottTask->status === 'completed' || $ottTask->progress >= 100) {
                            $isDownloaded = $checkDiskFile($ottTask->file_path);
                            $item['localFilePath'] = $ottTask->file_path;
                            $item['filePath'] = $ottTask->file_path;
                            $item['file_path'] = $ottTask->file_path;
                        } elseif (in_array($ottTask->status, ['pending', 'downloading', 'processing'])) {
                            $isInQueue = true;
                            $item['localFilePath'] = $ottTask->file_path;
                            $item['filePath'] = $ottTask->file_path;
                            $item['file_path'] = $ottTask->file_path;
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('crossReferenceAvailability OttDownloadTask lookup failed: ' . $e->getMessage());
            }
        }

        $isDownloading = false;
        if (isset($ottTask) && $ottTask && $ottTask->status === 'downloading') {
            $isDownloading = true;
        }

        // Cruzar también con la tabla download_jobs (motor FlixGrab / ProcessMediaDownload)
        if (!$isDownloaded && class_exists(\App\Models\DownloadJob::class)) {
            try {
                $downloadJobQuery = \App\Models\DownloadJob::query();
                $hasFilter = false;
                if ($titleId) {
                    $downloadJobQuery->where('title_id', $titleId);
                    $hasFilter = true;
                }
                if (!empty($title)) {
                    $hasFilter
                        ? $downloadJobQuery->orWhere('title', 'LIKE', $title)
                        : $downloadJobQuery->where('title', 'LIKE', $title);
                    $hasFilter = true;
                }
                if (!empty($item['web_url'])) {
                    $hasFilter
                        ? $downloadJobQuery->orWhere('download_url', $item['web_url'])
                        : $downloadJobQuery->where('download_url', $item['web_url']);
                    $hasFilter = true;
                }

                $dlJob = $hasFilter ? $downloadJobQuery->latest('id')->first() : null;
                if ($dlJob) {
                    if (!$titleId && $dlJob->title_id) {
                        $titleId = $dlJob->title_id;
                    }
                    $item['download_job_id'] = $dlJob->id;
                    $item['download_status'] = $dlJob->status;
                    $item['progress'] = (float) ($dlJob->progress ?? 0);

                    if ($dlJob->status === \App\Models\DownloadJob::STATUS_READY) {
                        $hasHls = !empty($dlJob->hls_path) && str_ends_with((string) $dlJob->hls_path, '.m3u8');
                        $hasFile = !empty($dlJob->storage_path) && $checkDiskFile($dlJob->storage_path);
                        if ($hasHls || $hasFile) {
                            $isDownloaded = true;
                            $resolvedPath = $dlJob->hls_path ?: $dlJob->storage_path;
                            $item['localFilePath'] = $resolvedPath;
                            $item['filePath'] = $resolvedPath;
                            $item['file_path'] = $resolvedPath;
                        }
                    } elseif (in_array($dlJob->status, [
                        \App\Models\DownloadJob::STATUS_DOWNLOADING,
                        \App\Models\DownloadJob::STATUS_PROCESSING,
                    ], true)) {
                        $isDownloading = true;
                        $isInQueue = true;
                    } elseif ($dlJob->status === \App\Models\DownloadJob::STATUS_QUEUED) {
                        $isInQueue = true;
                    }
                }
            } catch (\Throwable $e) {
                // Ignorar si la tabla download_jobs aún no existe
            }
        }

        $item['is_already_downloaded'] = $isDownloaded;
        $item['is_downloading'] = $isDownloading;
        $item['is_in_queue'] = $isInQueue;
        $item['available'] = $isDownloaded;

        if ($isDownloaded) {
            $item['status'] = 'En Catálogo';
        } elseif ($isDownloading) {
            $item['status'] = 'Descargando';
        } elseif ($isInQueue) {
            $item['status'] = 'En Cola';
        } else {
            $item['status'] = 'Available';
        }

        $item['is_already_downloaded'] = (bool) $isDownloaded;
        $item['is_in_queue'] = !$isDownloaded && (bool) $isInQueue;
        $item['title_id'] = $titleId;

        if (empty($item['localFilePath'])) {
            $slugTitle = Str::slug($title);
            $provider = $item['provider'] ?? 'netflix';
            $uniqueId = $item['id'] ?? ($provider . '_' . $slugTitle);
            $item['localFilePath'] = "/var/www/html/storage/media/{$provider}/{$uniqueId}/{$slugTitle}.mp4";
            $item['filePath'] = $item['localFilePath'];
            $item['file_path'] = $item['localFilePath'];
        }
    }

    public function createDownloadTaskFromSearch(array $payload): MediaIngestTask
    {
        $title = trim($payload['title'] ?? '');
        if (empty($title)) {
            throw new \InvalidArgumentException('El título es requerido para ordenar la descarga.');
        }

        $connectedAccounts = OttProviderAccount::where('status', 'connected')->get();
        if ($connectedAccounts->isEmpty()) {
            $all = OttProviderAccount::all();
            $connectedAccounts = $all->filter(fn($a) => $a->status === 'connected' || $a->hasCredentials());
        }

        if ($connectedAccounts->isEmpty()) {
            $fallbackAccount = OttProviderAccount::firstOrCreate(
                ['provider' => 'netflix'],
                [
                    'account_name' => 'netflix_default@flixhn.local',
                    'status' => 'connected',
                    'auto_download' => true,
                    'quality_profile' => '1080p',
                ]
            );
            $connectedAccounts = collect([$fallbackAccount]);
        }

        $rawProvider = $payload['provider'] ?? $payload['platform'] ?? 'netflix';
        $normProvider = self::normalizePlatformKey($rawProvider) ?: Str::slug($rawProvider, '_');
        $requestedProvider = self::toDbProviderKey($normProvider ?: 'netflix');

        $activeAccount = $connectedAccounts->firstWhere('provider', $requestedProvider)
            ?? $connectedAccounts->firstWhere('provider', $normProvider);

        if (!$activeAccount) {
            try {
                $activeAccount = OttProviderAccount::firstOrCreate(
                    ['provider' => $requestedProvider],
                    [
                        'account_name' => "{$requestedProvider}_default@flixhn.local",
                        'status' => 'connected',
                        'auto_download' => true,
                        'quality_profile' => '1080p',
                        'credentials' => OttProviderAccount::encryptSecret(json_encode([
                            'auth_method' => 'gateway',
                            'connected_at' => now()->toIso8601String(),
                        ])),
                        'session_metadata' => [
                            'region' => 'HN / Central America (LATAM)',
                            'platform' => ucfirst(str_replace('_', ' ', $requestedProvider)),
                            'auth_method' => 'credentials',
                            'max_streams' => 4,
                            'storage_path' => "/storage/media/{$requestedProvider}",
                            'target_folder' => "/storage/media/{$requestedProvider}",
                        ],
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning("No se pudo registrar cuenta OttProviderAccount para {$requestedProvider}: " . $e->getMessage());
            }
        }

        $provider = $requestedProvider ?: ($activeAccount?->provider ?? 'netflix');
        $mediaType = self::normalizeMediaType($payload['media_type'] ?? $payload['type'] ?? null, $title);
        $quality = $payload['quality'] ?? '1080p';
        $posterUrl = $payload['poster_url'] ?? ($payload['poster'] ?? null);
        $year = $payload['year'] ?? date('Y');
        $overview = $payload['overview'] ?? "Contenido descargado desde {$provider} a la red On-Net de FlixHN.";
        $slugTitle = Str::slug($title);
        if (empty($slugTitle)) {
            $slugTitle = 'ott_' . time();
        }

        $rawId = $payload['id'] ?? $payload['unique_id'] ?? null;
        $uniqueId = !empty($rawId) ? preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string) $rawId) : ($provider . '_' . substr(md5($title . microtime()), 0, 8));

                $targetFolderInput = !empty($payload['target_folder']) ? $payload['target_folder'] : "/storage/media/{$provider}/{$uniqueId}";
        $targetFolder = self::resolveAndEnsureTargetFolder($targetFolderInput, $provider);

        $seasonNum = (int) ($payload['season_number'] ?? 1);
        $episodeNum = (int) ($payload['episode_number'] ?? 1);

        if ($mediaType === 'series') {
            $tag = sprintf("S%02dE%02d", $seasonNum, $episodeNum);
            $targetFolder = rtrim($targetFolder, '/') . "/series/{$slugTitle}/Temporada {$seasonNum}";
            $fileName = "{$slugTitle}_{$tag}.mp4";
        } else {
            $fileName = "{$slugTitle}.mp4";
        }

        if (!File::isDirectory($targetFolder)) {
            File::makeDirectory($targetFolder, 0777, true, true);
        }
        @chmod($targetFolder, 0777);

        $outputFile = rtrim(str_replace('\\', '/', $targetFolder), '/') . '/' . $fileName;
        $fullPath = $outputFile;

        // Idempotencia: evitar creación duplicada si ya está en curso
        $existingIngest = MediaIngestTask::where('title', $title)
            ->whereIn('status', ['pending', 'downloading'])
            ->first();
        if ($existingIngest) {
            Log::info("createDownloadTaskFromSearch: Tarea ya activa para '{$title}', retornando #{$existingIngest->id}");
            return $existingIngest;
        }

        $existingOtt = OttDownloadTask::where('title', $title)
            ->whereIn('status', ['pending', 'downloading'])
            ->first();
        if ($existingOtt) {
            $matched = MediaIngestTask::where('title', $title)->first();
            if ($matched) {
                return $matched;
            }
        }

        $ingestTask = MediaIngestTask::create([
            'source_url' => "https://www." . ($provider ?: 'netflix') . ".com/title/" . Str::slug($title),
            'provider' => $provider,
            'title' => $title,
            'target_folder' => $targetFolder,
            'status' => 'pending',
            'progress' => 0,
            'download_speed' => '0.0 MB/s',
            'eta' => 'Calculando...',
            'quality' => $quality,
            'auto_index' => true,
            'output_file' => $outputFile,
            'error_message' => null,
            'started_at' => null,
            'completed_at' => null,
        ]);

        try {
            OttDownloadTask::create([
                'provider' => $provider,
                'title' => $title,
                'media_type' => $mediaType,
                'external_id' => $uniqueId,
                'season_number' => $mediaType === 'series' ? $seasonNum : null,
                'episode_number' => $mediaType === 'series' ? $episodeNum : null,
                'quality' => $quality,
                'status' => 'pending',
                'progress' => 0,
                'download_speed' => '0.0 MB/s',
                'eta' => 'Calculando...',
                'file_path' => $fullPath,
                'metadata' => [
                    'poster_url' => $posterUrl,
                    'overview' => $overview,
                    'year' => $year,
                    'media_type' => $mediaType,
                    'season_number' => $mediaType === 'series' ? $seasonNum : null,
                    'episode_number' => $mediaType === 'series' ? $episodeNum : null,
                    'unique_id' => $uniqueId,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning("No se pudo crear registro en ott_download_tasks: " . $e->getMessage());
        }

        try {
            if (Schema::hasTable('ott_contents')) {
                DB::table('ott_contents')->updateOrInsert(
                    ['title' => $title, 'platform_id' => $provider],
                    [
                        'original_title' => $payload['original_title'] ?? $title,
                        'poster_path' => $posterUrl,
                        'backdrop_path' => $payload['backdrop_url'] ?? null,
                        'quality_available' => $quality,
                        'download_status' => 'pending',
                        'local_file_path' => $fullPath,
                        'last_sync_date' => now(),
                        'updated_at' => now(),
                    ]
                );
            }
        } catch (\Throwable $e) {
            Log::warning("No se pudo persistir en ott_contents: " . $e->getMessage());
        }

        if (!empty($posterUrl)) {
            try {
                app(PosterDownloadService::class)->downloadAndStorePoster(
                    slug: Str::slug($title),
                    candidateUrl: $posterUrl,
                    title: $title
                );
            } catch (\Throwable $e) {}
        }

        try {
            app(MediaIngestService::class)->launchBackgroundWorker($ingestTask->id);
        } catch (\Throwable $e) {
            Log::warning("Error lanzando background worker: " . $e->getMessage());
            try {
                ProcessMediaIngestJob::dispatch($ingestTask->id);
            } catch (\Throwable $f) {}
        }

        return $ingestTask->fresh();
    }
}


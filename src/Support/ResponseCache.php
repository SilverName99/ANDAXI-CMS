<?php

declare(strict_types=1);

namespace App\Support;

final class ResponseCache
{
    /** Cache-Control-ul paginilor HTML din cache cu politica „revalidate” (VT-C2; vertij PAGE_CACHE_CONTROL). */
    private const CACHE_CONTROL_REVALIDARE = 'no-cache, must-revalidate';
    /**
     * Revizuirea WP-39/40: paginile regulilor extinse (WP-40) nu sunt niciodată publice în browser sau în CDN, oricare ar fi
     * page_cache_browser_policy (înghețată „max_age” pe unele site-uri): antetul coșului, al contului și scripturile de analiză
     * (după consimțământ) diferă de la un vizitator la altul, deci browserul revalidează mereu (ETag), iar un CDN nu le ține.
     */
    private const CACHE_CONTROL_EXTINS = 'private, no-cache, must-revalidate';
    /**
     * Parametrii adresei care pot face o pagină ținută în cache (paginarea, sortarea, filtrele cunoscute). Orice alt parametru
     * (fbclid, utm_*, gclid, o căutare, gunoi) ocolește cache-ul: altfel fiecare adresă inventată ar fi o intrare nouă.
     */
    public const PARAMETRI_PERMISI = ['page', 'pagina', 'blog_page', 'sort', 'category', 'categorie', 'brand', 'marca', 'tag', 'eticheta'];
    /** Câte pagini ține cache-ul cel mult; peste, la o curățenie, pleacă cele expirate, apoi cele mai vechi. */
    public const MAX_INTRARI = 5000;
    /** O dată la câte salvări în cache rulează curățenia (o trecere prin fișierele .json). */
    private const CURATENIE_LA = 100;
    /**
     * Câmpurile care trebuie să fie ale cererii de acum, nu ale celei care a salvat pagina: momentul deschiderii formularului
     * de recenzie (ReviewGuard: „trimis prea repede”). La servirea din cache valoarea se pune la ora de acum.
     */
    private const CAMPURI_LA_CERERE = '/(<input type="hidden" name="review_opened_at" value=")\d+(")/';

    /**
     * @return list<string>
     */
    public static function defaultExcludedPatterns(): array
    {
        return [
            '/admin*',
            '/api/*',
            '/checkout*',
            '/contul-meu*',
            '/cos*',
            '/auth/*',
            '/login*',
            '/register*',
            '/webhook/*',
            '/health',
        ];
    }

    /**
     * @return array{served:bool, buffering:bool, cache_file:string, meta_file:string, ttl_seconds:int, path:string, query:string}
     */
    public static function beginRequest(string $method, string $requestUri, array $settings): array
    {
        $disabled = [
            'served' => false,
            'buffering' => false,
            'cache_file' => '',
            'meta_file' => '',
            'ttl_seconds' => 0,
            'path' => '',
            'query' => '',
        ];

        if (strtoupper(trim($method)) !== 'GET') {
            return $disabled;
        }
        // N6 (docs/SECURITATE.md, „Adresele din care parse_url nu scoate o cale”): cheia e calea și query-ul adresei citite de
        // parse_url, iar pagina se randează din adresă și din $_GET, pe care serverul web îl face din QUERY_STRING. Cache-ul se
        // citește și se scrie doar când spun același lucru: adresa e exact calea și query-ul ei (adresaCuCheie; altfel o adresă
        // fără cale ar primi cheia primei pagini) și query-ul ei e cel al serverului (queryCaServerul; altfel, SEC-1,
        // „/magazin/#?sort=…” rescrisă de stratul SEO ar pune sub cheia lui sort=… pagina randată fără el).
        if (!self::adresaCuCheie($requestUri) || !self::queryCaServerul($requestUri, (string) ($_SERVER['QUERY_STRING'] ?? ''))) {
            return $disabled;
        }

        $path = self::normalizePathFromUri($requestUri);
        if ($path === '' || self::isPathExcluded($path, $settings)) {
            return $disabled;
        }
        if (self::hasUnsafeSessionContext()) {
            return $disabled;
        }
        if (self::requestForcesNoCache()) {
            return $disabled;
        }
        // N4 (revizuirea de securitate din 18 noiembrie 2026, docs/SECURITATE.md, „Gazda cererii”): o cerere pe altă gazdă
        // decât a site-ului (un antet Host scris de altcineva, adresa tehnică a găzduirii) nu citește și nu scrie cache-ul,
        // iar gazda intră în cheie: o pagină făcută pentru o gazdă nu se dă niciodată pe alta.
        $gazda = self::gazdaCerere();
        if (!self::gazdaCunoscuta($gazda, (string) Env::get('APP_URL', ''), (string) Env::get('SEO_GAZDE_ALIAS', ''))) {
            return $disabled;
        }

        $rule = self::resolveRuleForPath($path, $settings);
        if (!is_array($rule)) {
            return $disabled;
        }

        $queryRaw = parse_url($requestUri, PHP_URL_QUERY);
        if (!self::parametriPermisi(is_string($queryRaw) ? $queryRaw : '')) {
            return $disabled;
        }
        $query = self::canonicalizeQueryString(is_string($queryRaw) ? $queryRaw : '');
        $extins = ($rule['extins'] ?? false) === true;
        // Consimțământul intră în cheie: paginile diferă prin scripturile de
        // urmărire, iar o variantă „cu Analytics" nu are voie să ajungă la un
        // vizitator care a refuzat.
        // Amprenta pluginurilor intră și ea: o pagină randată sub alte stări (de
        // exemplu cu „Adaugă în coș” chiar când magazinul trecea în „se oprește”)
        // nu se mai servește după schimbare, chiar dacă s-a salvat după golire.
        // Campania activă (pluginul campanii) intră și ea, doar când există: bannerul și insignele sunt în pagină, deci o pagină
        // randată înainte de începutul campaniei sau cu bannerul de dinainte de o salvare nu se mai servește. Fără campanie
        // activă, cheia e exact cea de dinainte. La fel sertarul lateral în modul „Cadouri pe praguri” (pluginul sertar_oferte):
        // cadourile în perioadă acum, ca un cadou care începe sau se termină fără nicio salvare din admin să nu rămână (sau să nu
        // lipsească) din paginile ținute; în orice alt caz partea lui e goală.
        $cacheKey = sha1($gazda . '|' . $path . '|' . $query . '|' . CookieConsent::cheieCache() . '|' . Plugins::amprenta() . Campanii::cheieCache()
            . SertarOferte::cheieCache($settings));
        $cacheDir = self::cacheDirectory();
        $cacheFile = $cacheDir . '/' . $cacheKey . '.html';
        $metaFile = $cacheDir . '/' . $cacheKey . '.json';
        $ttlSeconds = max(60, (int) ($rule['ttl_seconds'] ?? 1800));
        // Cu disponibilitatea citită din ERP, o pagină ținută în cache o
        // jumătate de oră ar minți despre stoc — un produs epuizat ar apărea
        // în continuare la vânzare. Scurtăm la fereastra folosită oricum de
        // ErpStock, ca cele două să nu se contrazică.
        if ((string) ($settings['erp_stock_enabled'] ?? '0') === '1'
            && (string) ($settings['erp_enabled'] ?? '0') === '1') {
            $ttlSeconds = min($ttlSeconds, 60);
        }

        $meta = self::readMeta($metaFile);
        if (is_array($meta) && is_file($cacheFile)) {
            $expiresAt = (int) ($meta['expires_at'] ?? 0);
            if ($expiresAt > time()) {
                $etag = trim((string) ($meta['etag'] ?? ''));
                $lastModifiedTs = (int) ($meta['last_modified_ts'] ?? 0);
                $cacheControl = $extins ? self::CACHE_CONTROL_EXTINS : self::cacheControlCitit($settings, $meta, $ttlSeconds);

                // Din vertij (VT-C1, 1fbd151/6d50d39/fd766f6): fișierul se citește o singură dată și se
                // verifică: hash-ul conținutului trebuie să fie ETag-ul salvat (sha1). Un fișier trunchiat
                // sau stricat are alt hash, deci nu se servește și nu primește 304; pagina se face din nou.
                $body = @file_get_contents($cacheFile);
                $bodyIntact = is_string($body) && $body !== ''
                    && ($etag !== ''
                        ? ('"' . sha1($body) . '"' === $etag)
                        : str_contains($body, '</html>'));

                // 304 doar dacă fișierul din cache e intact: un browser care a ținut minte o versiune
                // trunchiată primește astfel pagina bună.
                if ($bodyIntact && self::matchesNotModified($etag, $lastModifiedTs)) {
                    if ($etag !== '') {
                        header('ETag: ' . $etag);
                    }
                    if ($lastModifiedTs > 0) {
                        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModifiedTs) . ' GMT');
                    }
                    header('Cache-Control: ' . $cacheControl);
                    if ($extins) {
                        header('Vary: Cookie');
                    }
                    header('X-Page-Cache: HIT-304');
                    http_response_code(304);
                    return [
                        'served' => true,
                        'buffering' => false,
                        'cache_file' => '',
                        'meta_file' => '',
                        'ttl_seconds' => 0,
                        'path' => $path,
                        'query' => $query,
                    ];
                }

                if ($bodyIntact) {
                    $status = (int) ($meta['status_code'] ?? 200);
                    if ($status < 100 || $status > 599) {
                        $status = 200;
                    }
                    http_response_code($status);
                    header('Content-Type: text/html; charset=utf-8');
                    if ($etag !== '') {
                        header('ETag: ' . $etag);
                    }
                    if ($lastModifiedTs > 0) {
                        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModifiedTs) . ' GMT');
                    }
                    header('Cache-Control: ' . $cacheControl);
                    if ($extins) {
                        header('Vary: Cookie');
                    }
                    header('X-Page-Cache: HIT');
                    echo self::campuriLaCerere($body);
                    return [
                        'served' => true,
                        'buffering' => false,
                        'cache_file' => '',
                        'meta_file' => '',
                        'ttl_seconds' => 0,
                        'path' => $path,
                        'query' => $query,
                    ];
                }
            } else {
                self::deleteFile($cacheFile);
                self::deleteFile($metaFile);
            }
        }

        ob_start();

        return [
            'served' => false,
            'buffering' => true,
            'cache_file' => $cacheFile,
            'meta_file' => $metaFile,
            'ttl_seconds' => $ttlSeconds,
            'path' => $path,
            'query' => $query,
            'cache_control' => $extins ? self::CACHE_CONTROL_EXTINS : self::cacheControlNou($settings, $ttlSeconds),
            'extins' => $extins,
        ];
    }

    /**
     * Cache-Control-ul unei pagini HTML puse acum în cache (VT-C2, setarea page_cache_browser_policy):
     * - „revalidate” (implicit, ca la vertij, 7c1ae16): browserul păstrează pagina, dar o revalidează la fiecare
     *   cerere (ETag / Last-Modified); serverul răspunde repede 304 cât timp pagina e aceeași, iar după o
     *   golire a cache-ului vizitatorul vede imediat pagina nouă;
     * - „max_age” (înghețat pe site-urile vechi care o aveau): browserul o ține până la o zi fără să întrebe (comportamentul vechi).
     */
    public static function cacheControlNou(array $settings, int $ttlSeconds): string
    {
        if (self::politicaBrowser($settings) === 'max_age') {
            return 'public, max-age=' . max(0, min(max(60, $ttlSeconds), 86400));
        }
        return self::CACHE_CONTROL_REVALIDARE;
    }

    /** La fel, pentru o pagină servită din cache: „max_age” păstrează exact ce s-a scris la salvare (ca până acum). */
    private static function cacheControlCitit(array $settings, array $meta, int $ttlSeconds): string
    {
        if (self::politicaBrowser($settings) === 'max_age') {
            return (string) ($meta['cache_control'] ?? ('public, max-age=' . min($ttlSeconds, 86400)));
        }
        return self::CACHE_CONTROL_REVALIDARE;
    }

    public static function politicaBrowser(array $settings): string
    {
        return trim((string) ($settings['page_cache_browser_policy'] ?? 'revalidate')) === 'max_age' ? 'max_age' : 'revalidate';
    }

    /**
     * @param array{served:bool, buffering:bool, cache_file:string, meta_file:string, ttl_seconds:int, path:string, query:string} $context
     */
    public static function finishRequest(array $context): void
    {
        if (($context['buffering'] ?? false) !== true) {
            return;
        }

        $body = ob_get_clean();
        if (!is_string($body)) {
            return;
        }

        $statusCode = http_response_code();
        $headers = headers_list();
        $shouldCache = self::isResponseCacheable($statusCode, $headers, $body, ($context['extins'] ?? false) === true);
        if ($shouldCache) {
            $ttlSeconds = max(60, (int) ($context['ttl_seconds'] ?? 1800));
            $etag = '"' . sha1($body) . '"';
            $lastModifiedTs = time();
            $lastModifiedHttp = gmdate('D, d M Y H:i:s', $lastModifiedTs) . ' GMT';
            $cacheControl = (string) ($context['cache_control'] ?? ('public, max-age=' . max(0, min($ttlSeconds, 86400))));
            header('Content-Type: text/html; charset=utf-8');
            header('ETag: ' . $etag, true);
            header('Last-Modified: ' . $lastModifiedHttp, true);
            header('Cache-Control: ' . $cacheControl, true);
            if (($context['extins'] ?? false) === true) {
                header('Vary: Cookie', true);
            }
            header('X-Page-Cache: MISS', true);

            self::ensureCacheDirectory();
            $cacheFile = (string) ($context['cache_file'] ?? '');
            $metaFile = (string) ($context['meta_file'] ?? '');
            if ($cacheFile !== '' && $metaFile !== '') {
                self::atomicWrite($cacheFile, $body);
                $meta = [
                    'path' => (string) ($context['path'] ?? ''),
                    'query' => (string) ($context['query'] ?? ''),
                    'status_code' => 200,
                    'created_at' => $lastModifiedTs,
                    'expires_at' => $lastModifiedTs + $ttlSeconds,
                    'last_modified_ts' => $lastModifiedTs,
                    'etag' => $etag,
                    'cache_control' => $cacheControl,
                ];
                self::atomicWrite($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
                if (random_int(1, self::CURATENIE_LA) === 1) {
                    self::curata();
                }
            }
        } else {
            header('X-Page-Cache: BYPASS', true);
        }

        echo $body;
    }

    public static function purgePageCache(?string $pathPattern = null): int
    {
        // Adresele sitemap-urilor (Sitemap::grupuri) urmează conținutul la fel ca paginile.
        Sitemap::golesteCache();
        // La fel textele căutării site-ului capturat (BlogCapturat\Cautare, pista B4).
        \App\Support\BlogCapturat\Cautare::golesteCache();
        $dir = self::cacheDirectory();
        if (!is_dir($dir)) {
            return 0;
        }

        $normalizedPattern = $pathPattern !== null ? self::normalizePathPattern($pathPattern) : '';
        $purged = 0;

        $metaFiles = glob($dir . '/*.json') ?: [];
        foreach ($metaFiles as $metaFile) {
            if (!is_string($metaFile) || !is_file($metaFile)) {
                continue;
            }
            $cacheFile = substr($metaFile, 0, -5) . '.html';
            if ($normalizedPattern !== '') {
                $meta = self::readMeta($metaFile);
                $metaPath = self::normalizePathPattern((string) ($meta['path'] ?? ''));
                if ($metaPath === '' || !self::matchesPattern($metaPath, $normalizedPattern)) {
                    continue;
                }
            }
            if (self::deleteFile($metaFile)) {
                $purged++;
            }
            self::deleteFile($cacheFile);
        }

        if ($normalizedPattern === '') {
            foreach (glob($dir . '/*.html') ?: [] as $htmlFile) {
                if (!is_string($htmlFile) || !is_file($htmlFile)) {
                    continue;
                }
                self::deleteFile($htmlFile);
            }
        }

        return $purged;
    }

    /**
     * @return array{entries:int, fresh:int, expired:int}
     */
    public static function pageCacheStats(): array
    {
        $dir = self::cacheDirectory();
        if (!is_dir($dir)) {
            return ['entries' => 0, 'fresh' => 0, 'expired' => 0];
        }
        $entries = 0;
        $fresh = 0;
        $expired = 0;
        $now = time();
        foreach (glob($dir . '/*.json') ?: [] as $metaFile) {
            if (!is_string($metaFile) || !is_file($metaFile)) {
                continue;
            }
            $meta = self::readMeta($metaFile);
            if (!is_array($meta)) {
                continue;
            }
            $entries++;
            $expiresAt = (int) ($meta['expires_at'] ?? 0);
            if ($expiresAt > $now) {
                $fresh++;
            } else {
                $expired++;
            }
        }
        return ['entries' => $entries, 'fresh' => $fresh, 'expired' => $expired];
    }

    /**
     * @return list<array{path_pattern:string, ttl_seconds:int}>
     */
    public static function parseRules(string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            return [];
        }
        return self::normalizeRules($decoded);
    }

    /**
     * @param array<int, mixed> $rawRules
     * @return list<array{path_pattern:string, ttl_seconds:int}>
     */
    public static function normalizeRules(array $rawRules): array
    {
        $normalized = [];
        $seen = [];
        foreach ($rawRules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $pathPattern = self::normalizePathPattern((string) ($rule['path_pattern'] ?? $rule['path'] ?? ''));
            if ($pathPattern === '') {
                continue;
            }
            $ttlSeconds = self::normalizeTtlSeconds($rule['ttl_seconds'] ?? $rule['ttl'] ?? 1800);
            $signature = $pathPattern . '|' . $ttlSeconds;
            if (isset($seen[$signature])) {
                continue;
            }
            $seen[$signature] = true;
            $normalized[] = [
                'path_pattern' => $pathPattern,
                'ttl_seconds' => $ttlSeconds,
            ];
        }
        return $normalized;
    }

    public static function normalizePathPattern(string $raw): string
    {
        $candidate = trim($raw);
        if ($candidate === '') {
            return '';
        }
        if (preg_match('/^https?:\/\//i', $candidate) === 1) {
            $parsed = parse_url($candidate, PHP_URL_PATH);
            $candidate = is_string($parsed) ? $parsed : '';
        }
        $candidate = trim($candidate);
        if ($candidate === '') {
            return '';
        }
        if (!str_starts_with($candidate, '/')) {
            $candidate = '/' . ltrim($candidate, '/');
        }
        $candidate = preg_replace('/#.*$/', '', $candidate) ?? $candidate;
        $candidate = preg_replace('/\?.*$/', '', $candidate) ?? $candidate;
        if ($candidate !== '/' && !str_contains($candidate, '*')) {
            $candidate = rtrim($candidate, '/');
        }
        if ($candidate === '') {
            $candidate = '/';
        }
        if (strlen($candidate) > 255) {
            $candidate = substr($candidate, 0, 255);
        }
        return $candidate;
    }

    public static function normalizeTtlSeconds(mixed $raw, int $default = 1800): int
    {
        $value = (int) $raw;
        if ($value <= 0) {
            $value = $default;
        }
        return max(60, min(604800, $value));
    }

    public static function normalizeCustomExclusions(string $raw): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $normalized = [];
        $seen = [];
        foreach ($lines as $line) {
            $pattern = self::normalizePathPattern((string) $line);
            if ($pattern === '' || in_array($pattern, self::defaultExcludedPatterns(), true)) {
                continue;
            }
            if (isset($seen[$pattern])) {
                continue;
            }
            $seen[$pattern] = true;
            $normalized[] = $pattern;
        }
        return implode("\n", $normalized);
    }

    public static function cacheDirectory(): string
    {
        return Paths::stocare('cache/pages');
    }

    public static function assetCacheDirectory(): string
    {
        return Paths::stocare('cache/assets');
    }

    public static function purgeAssetCache(): int
    {
        return self::purgeDirectoryFiles(self::assetCacheDirectory());
    }

    public static function applyAssetCacheHeaders(array $settings, string $requestUri): void
    {
        $path = self::normalizePathFromUri($requestUri);
        if (!str_starts_with($path, '/assets/') && !str_starts_with($path, '/uploads/')) {
            return;
        }
        if ((string) ($settings['cache_assets_enabled'] ?? '0') !== '1') {
            return;
        }

        $isUploads = str_starts_with($path, '/uploads/');
        $ttlKey = $isUploads ? 'cache_uploads_ttl_seconds' : 'cache_assets_ttl_seconds';
        $defaultTtl = $isUploads ? 604800 : 86400;
        $ttlSeconds = self::normalizeTtlSeconds($settings[$ttlKey] ?? $settings['cache_assets_ttl_seconds'] ?? $defaultTtl, $defaultTtl);
        $versioningMode = self::normalizeAssetVersioningMode(
            (string) ($settings['cache_assets_versioning_mode'] ?? ($settings['cache_assets_versioning'] ?? ''))
        );
        $cacheControl = 'public, max-age=' . $ttlSeconds;
        if ($versioningMode !== 'none') {
            $cacheControl .= ', immutable';
        }

        header('Cache-Control: ' . $cacheControl, true);
        header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $ttlSeconds) . ' GMT', true);
        if ((string) ($settings['cache_assets_etag_enabled'] ?? '1') === '0') {
            header_remove('ETag');
        }
    }

    public static function assetVersionToken(array $settings): string
    {
        $mode = self::normalizeAssetVersioningMode((string) ($settings['cache_assets_versioning_mode'] ?? ''));
        if ($mode === 'none' && (string) ($settings['cache_assets_versioning'] ?? '0') === '1') {
            $mode = 'query';
        }
        if ($mode === 'none') {
            return '';
        }

        $token = trim((string) ($settings['cache_assets_version_token'] ?? ''));
        if ($token !== '') {
            return preg_replace('/[^a-zA-Z0-9_-]/', '', $token) ?? '';
        }

        return '';
    }

    public static function generateAssetVersionToken(): string
    {
        try {
            return bin2hex(random_bytes(6));
        } catch (\Throwable) {
            return substr(sha1((string) microtime(true)), 0, 12);
        }
    }

    public static function normalizeAssetVersioningMode(string $raw): string
    {
        $mode = strtolower(trim($raw));
        if (in_array($mode, ['query', 'hash'], true)) {
            return $mode;
        }
        if (in_array($mode, ['1', 'on', 'yes', 'true'], true)) {
            return 'query';
        }
        return 'none';
    }

    /**
     * WP-40 (B6): paginile publice ținute în cache și fără regulile din admin, cu comutatorul `cache_pagini_extins`
     * (implicit pornit; înghețat la „0” pe site-ul înghețat): prima pagină, magazinul (și pagina catalogului), produsele,
     * categoriile, mărcile, etichetele. 10 minute (cu ERP-ul de stoc, 60 de secunde, ca orice regulă); doar pentru cine
     * n-are coș, cont sau un mesaj în sesiune (hasUnsafeSessionContext), golite la orice schimbare de conținut.
     */
    public const REGULI_EXTINSE = ['/', '/magazin', '/produs/*', '/categorie/*', '/marca/*', '/eticheta/*'];
    public const TTL_EXTINS = 600;

    private static function resolveRuleForPath(string $path, array $settings): ?array
    {
        if ((string) ($settings['cache_pages_enabled'] ?? '0') === '1') {
            $rules = self::parseRules((string) ($settings['cache_pages_rules_json'] ?? '[]'));
            foreach ($rules as $rule) {
                $pattern = (string) ($rule['path_pattern'] ?? '');
                if ($pattern === '') {
                    continue;
                }
                if (self::matchesPattern($path, $pattern)) {
                    return $rule;
                }
            }
        }
        if ((string) ($settings['cache_pagini_extins'] ?? '1') === '1') {
            $extinse = self::REGULI_EXTINSE;
            $catalog = Catalog::url($settings);
            if ($catalog !== '/magazin') {
                $extinse[] = $catalog;
            }
            foreach ($extinse as $pattern) {
                if (self::matchesPattern($path, $pattern)) {
                    return ['path_pattern' => $pattern, 'ttl_seconds' => self::TTL_EXTINS, 'extins' => true];
                }
            }
        }
        return null;
    }

    private static function isPathExcluded(string $path, array $settings): bool
    {
        $patterns = self::defaultExcludedPatterns();
        $custom = preg_split('/\r\n|\r|\n/', (string) ($settings['cache_exclusions_custom'] ?? '')) ?: [];
        foreach ($custom as $line) {
            $normalized = self::normalizePathPattern((string) $line);
            if ($normalized !== '') {
                $patterns[] = $normalized;
            }
        }
        foreach ($patterns as $pattern) {
            if (self::matchesPattern($path, $pattern)) {
                return true;
            }
        }
        return false;
    }

    private static function matchesPattern(string $path, string $pattern): bool
    {
        $safePath = self::normalizePathPattern($path);
        $safePattern = self::normalizePathPattern($pattern);
        if ($safePath === '' || $safePattern === '') {
            return false;
        }
        if (!str_contains($safePattern, '*')) {
            return $safePath === $safePattern;
        }
        $regex = '#^' . str_replace('\*', '.*', preg_quote($safePattern, '#')) . '$#';
        return preg_match($regex, $safePath) === 1;
    }

    /**
     * N6 (docs/SECURITATE.md, „Adresele din care parse_url nu scoate o cale”): adresa cererii poate avea o pagină în cache? Cheia
     * e calea și query-ul citite de parse_url, deci doar o adresă care e exact ele, scrisă cum o scriu linkurile site-ului: calea,
     * de la „/”, apoi „?query”. Nu: o adresă refuzată de parse_url („/x:1/?s=…”: un „:cifre” urmat de „/” pare un port; calea și
     * query-ul ieșeau „/” și gol, iar `$_GET` rămânea al cererii), una fără cale („//x?s=…”), una cu o gazdă fără schemă
     * („//cos/”: gazda „cos” și calea „/”, adică cheia primei pagini, deși restul codului vede calea „//cos/”) și, din SEC-1/SEC-2,
     * una din care parse_url taie sau schimbă ceva: un fragment („/magazin#?sort=…”: parse_url taie „#…”, un server care păstrează
     * „#” în query dă sort=… în `$_GET`), octeții de control (parse_url îi face „_”: „/?blog\x01page=2” ar fi avut cheia lui
     * blog_page) și forma absolută („http://gazda/cale”: codul care citește adresa întreagă, de exemplu linkul „Înapoi” din
     * bannerul unei campanii, ar fi pus în pagina din cache altceva decât pentru „/cale”). Browserul nu le trimite niciodată;
     * pagina lor se randează ca înainte, doar fără cache.
     */
    public static function adresaCuCheie(string $requestUri): bool
    {
        $parti = parse_url($requestUri);
        if (!is_array($parti) || !is_string($parti['path'] ?? null) || !str_starts_with($parti['path'], '/')) {
            return false;
        }
        return $parti['path'] . (isset($parti['query']) ? '?' . $parti['query'] : '') === $requestUri;
    }

    /**
     * SEC-1/SEC-2 (docs/SECURITATE.md, N6): query-ul adresei, cel din cheie, e cel din care serverul web a făcut `$_GET`
     * (QUERY_STRING)? Aceiași parametri cu aceleași valori, în orice ordine și scriere (canonicalizeQueryString), ca la oricare
     * două linkuri spre aceeași pagină. Nu, de exemplu, după ce stratul SEO a rescris adresa „/magazin/#?sort=x” la „/magazin” pe un
     * server care taie query-ul doar la primul „?” (`$_GET` cu sort=x), ori pentru „/?blog\x01page=2” (cheia lui blog_page, dar
     * `$_GET` fără blog_page). Pentru o cerere obișnuită cele două sunt același text.
     */
    public static function queryCaServerul(string $requestUri, string $queryServer): bool
    {
        $query = parse_url($requestUri, PHP_URL_QUERY);
        return self::canonicalizeQueryString(is_string($query) ? $query : '') === self::canonicalizeQueryString($queryServer);
    }

    private static function normalizePathFromUri(string $requestUri): string
    {
        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path)) {
            // N6: nicio cale citită (adresaCuCheie), deci nicio cheie; niciodată „/”, cheia primei pagini.
            return '';
        }
        if (trim($path) === '') {
            return '/';
        }
        $path = rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }
        return self::normalizePathPattern($path);
    }

    /**
     * Un POST la această adresă poate schimba conținutul paginilor publice (orice POST din admin, afară de logare/ieșire și
     * de cererea unui plugin, care pleacă doar la CRM: `/admin/pluginuri/cere`)?
     */
    public static function schimbaContinut(string $cale): bool
    {
        $cale = '/' . trim(strtolower($cale), '/');
        return ($cale === '/admin' || str_starts_with($cale, '/admin/'))
            && !in_array($cale, ['/admin/login', '/admin/logout', '/admin/cauta', '/admin/pluginuri/cere'], true);
    }

    /**
     * Adresa are doar parametri care pot face o pagină din cache (PARAMETRI_PERMISI, cu valori simple)? Și, din SEC-1
     * (docs/SECURITATE.md, N6), fiecare pereche „cheie=valoare” din adresă e unul dintre ei, cu cheia scrisă cum o citește PHP:
     * altfel parse_str ar lăsa deoparte o parte din adresă (o cheie repetată, din care rămâne ultima valoare; o pereche fără cheie,
     * „=…”; o cheie scrisă codat, tăiată la un octet nul sau cu „.” schimbat în „_”), iar codul care pune adresa întreagă în pagină
     * (linkul „Înapoi” din bannerul unei campanii) ar fi pus în pagina din cache un text pe care cheia ei nu-l are. Linkurile
     * site-ului (http_build_query din `$_GET`) au mereu forma asta; în rest adresa poate diferi doar prin ordinea perechilor și
     * prin felul în care sunt codate aceleași valori.
     */
    public static function parametriPermisi(string $query): bool
    {
        if (trim($query) === '') {
            return true;
        }
        $params = [];
        parse_str($query, $params);
        foreach ($params as $cheie => $valoare) {
            if (!in_array((string) $cheie, self::PARAMETRI_PERMISI, true) || !is_string($valoare) || strlen($valoare) > 200) {
                return false;
            }
        }
        $perechi = array_values(array_filter(explode('&', $query), static fn (string $pereche): bool => $pereche !== ''));
        if (count($perechi) !== count($params)) {
            return false;
        }
        foreach ($perechi as $pereche) {
            if (!array_key_exists(explode('=', $pereche, 2)[0], $params)) {
                return false;
            }
        }
        return true;
    }

    /** Corpul unei pagini servite din cache, cu câmpurile cererii de acum (CAMPURI_LA_CERERE). */
    public static function campuriLaCerere(string $body): string
    {
        return (string) preg_replace(self::CAMPURI_LA_CERERE, '${1}' . time() . '${2}', $body);
    }

    /**
     * Curățenia cache-ului de pagini: intrările expirate (și fișierele fără pereche) pleacă; dacă rămân peste MAX_INTRARI,
     * pleacă cele mai vechi. Întoarce câte intrări au plecat.
     */
    public static function curata(?int $maxIntrari = null): int
    {
        $dir = self::cacheDirectory();
        if (!is_dir($dir)) {
            return 0;
        }
        $maxIntrari ??= self::MAX_INTRARI;
        $acum = time();
        $sterse = 0;
        $vii = [];
        foreach (glob($dir . '/*.json') ?: [] as $metaFile) {
            $cacheFile = substr($metaFile, 0, -5) . '.html';
            $meta = self::readMeta($metaFile);
            if (!is_array($meta) || (int) ($meta['expires_at'] ?? 0) <= $acum || !is_file($cacheFile)) {
                self::deleteFile($metaFile);
                self::deleteFile($cacheFile);
                $sterse++;
                continue;
            }
            $vii[$metaFile] = (int) ($meta['created_at'] ?? 0);
        }
        if (count($vii) > $maxIntrari) {
            asort($vii);
            foreach (array_slice(array_keys($vii), 0, count($vii) - $maxIntrari) as $metaFile) {
                self::deleteFile($metaFile);
                self::deleteFile(substr($metaFile, 0, -5) . '.html');
                $sterse++;
            }
        }
        return $sterse;
    }

    private static function canonicalizeQueryString(string $query): string
    {
        if (trim($query) === '') {
            return '';
        }
        $params = [];
        parse_str($query, $params);
        if (!is_array($params) || $params === []) {
            return '';
        }
        self::ksortRecursive($params);
        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function ksortRecursive(array &$value): void
    {
        ksort($value);
        foreach ($value as &$item) {
            if (is_array($item)) {
                self::ksortRecursive($item);
            }
        }
        unset($item);
    }

    /** Gazda cererii, cum intră în cheie: litere mici, portul păstrat, fără punctul final. */
    public static function gazdaCerere(): string
    {
        $gazda = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')));
        return rtrim($gazda, '.');
    }

    /**
     * Gazda e a site-ului? Numele ei (fără port) e cel din APP_URL, varianta lui cu sau fără www sau una din
     * SEO_GAZDE_ALIAS (aceleași gazde pe care SeoRedirects le mută pe cea canonică). Fără APP_URL (o instalare
     * neconfigurată) orice gazdă e primită: cheia o păstrează oricum separat. Serverul de dezvoltare (APP_URL
     * http://127.0.0.1:<port>) primește 127.0.0.1 pe orice port.
     */
    public static function gazdaCunoscuta(string $gazda, string $appUrl, string $aliasuri = ''): bool
    {
        $site = strtolower(rtrim((string) (parse_url(trim($appUrl), PHP_URL_HOST) ?? ''), '.'));
        if ($site === '') {
            return true;
        }
        $nume = strtolower(rtrim((string) preg_replace('/:\d+$/', '', trim($gazda)), '.'));
        if ($nume === '') {
            return false;
        }
        $cunoscute = [$site, str_starts_with($site, 'www.') ? substr($site, 4) : 'www.' . $site];
        foreach (explode(',', $aliasuri) as $alias) {
            $alias = strtolower(rtrim(trim($alias), '.'));
            if ($alias !== '') {
                $cunoscute[] = $alias;
            }
        }
        return in_array($nume, $cunoscute, true);
    }

    private static function hasUnsafeSessionContext(): bool
    {
        if ((int) ($_SESSION['admin_id'] ?? 0) > 0) {
            return true;
        }
        if ((int) ($_SESSION['customer_user_id'] ?? 0) > 0) {
            return true;
        }
        if (!empty($_SESSION['flash']) || !empty($_SESSION['checkout_form'])) {
            return true;
        }
        $cartItems = (array) ($_SESSION['cart']['items'] ?? []);
        $itemsCount = 0;
        foreach ($cartItems as $qty) {
            $itemsCount += max(0, (int) $qty);
            if ($itemsCount > 0) {
                return true;
            }
        }
        return false;
    }

    private static function requestForcesNoCache(): bool
    {
        $cacheControl = strtolower(trim((string) ($_SERVER['HTTP_CACHE_CONTROL'] ?? '')));
        $pragma = strtolower(trim((string) ($_SERVER['HTTP_PRAGMA'] ?? '')));
        if (str_contains($cacheControl, 'no-cache') || str_contains($cacheControl, 'no-store')) {
            return true;
        }
        if (str_contains($pragma, 'no-cache')) {
            return true;
        }
        return false;
    }

    /**
     * $tipImplicitHtml (WP-40, B6, doar regulile extinse): o pagină fără antetul Content-Type scris de cod (cele randate
     * prin View) primește tipul implicit al PHP (default_mimetype, text/html), deci e HTML; regulile din admin rămân ca
     * înainte (doar cu antetul scris).
     */
    private static function isResponseCacheable(int $statusCode, array $headers, string $body, bool $tipImplicitHtml = false): bool
    {
        if ($statusCode !== 200) {
            return false;
        }
        if (trim($body) === '') {
            return false;
        }
        $hasHtmlContentType = false;
        foreach ($headers as $header) {
            $lower = strtolower((string) $header);
            if (str_starts_with($lower, 'content-type:')) {
                $hasHtmlContentType = str_contains($lower, 'text/html');
            }
            if (str_starts_with($lower, 'location:') || str_starts_with($lower, 'set-cookie:')) {
                return false;
            }
            if (str_starts_with($lower, 'cache-control:') && (str_contains($lower, 'no-store') || str_contains($lower, 'private'))) {
                return false;
            }
        }
        if (!$hasHtmlContentType && $tipImplicitHtml && !self::areAntet($headers, 'content-type:')
            && strtolower((string) ini_get('default_mimetype')) === 'text/html') {
            $hasHtmlContentType = true;
        }
        // Din vertij (VT-C1, 4ac772b): o pagină HTML fără </html> e incompletă (de exemplu randarea oprită de o
        // eroare fatală) și nu se ține niciodată în cache, altfel s-ar servi trunchiată tuturor.
        if ($hasHtmlContentType && !str_contains($body, '</html>')) {
            return false;
        }
        return $hasHtmlContentType;
    }

    /** @param list<string> $headers */
    private static function areAntet(array $headers, string $prefix): bool
    {
        foreach ($headers as $header) {
            if (str_starts_with(strtolower((string) $header), $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function matchesNotModified(string $etag, int $lastModifiedTs): bool
    {
        $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        if ($etag !== '' && $ifNoneMatch !== '' && $ifNoneMatch === $etag) {
            return true;
        }

        $ifModifiedSince = trim((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
        if ($lastModifiedTs > 0 && $ifModifiedSince !== '') {
            $ifModifiedTs = strtotime($ifModifiedSince);
            if ($ifModifiedTs !== false && $ifModifiedTs >= $lastModifiedTs) {
                return true;
            }
        }
        return false;
    }

    private static function ensureCacheDirectory(): void
    {
        $dir = self::cacheDirectory();
        if (is_dir($dir)) {
            return;
        }
        @mkdir($dir, 0775, true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function readMeta(string $metaFile): array
    {
        if (!is_file($metaFile)) {
            return [];
        }
        $raw = @file_get_contents($metaFile);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function atomicWrite(string $targetFile, string $contents): void
    {
        $dir = dirname($targetFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        // Din vertij (VT-C1, 6d50d39): un nume temporar unic pe scriere, ca două cereri simultane pentru aceeași
        // pagină să nu scrie în același fișier (flock e doar consultativ și nu oprește trunchierea la deschidere);
        // fișierul se mută la locul lui doar dacă s-a scris tot conținutul, altfel se șterge.
        try {
            $unic = getmypid() . '-' . bin2hex(random_bytes(6));
        } catch (\Throwable) {
            $unic = getmypid() . '-' . uniqid('', true);
        }
        $tmp = $targetFile . '.' . $unic . '.tmp';
        $scris = @file_put_contents($tmp, $contents);
        if ($scris === false || $scris !== strlen($contents)) {
            @unlink($tmp);
            return;
        }
        if (!@rename($tmp, $targetFile)) {
            @unlink($tmp);
        }
    }

    private static function deleteFile(string $file): bool
    {
        if (!is_file($file)) {
            return false;
        }
        return @unlink($file);
    }

    private static function purgeDirectoryFiles(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        $deleted = 0;
        foreach (glob($dir . '/*') ?: [] as $entry) {
            if (!is_string($entry) || !is_file($entry)) {
                continue;
            }
            if (self::deleteFile($entry)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}


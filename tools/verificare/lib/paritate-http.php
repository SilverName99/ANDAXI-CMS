<?php

declare(strict_types=1);

/**
 * Comparația HTTP și SEO a site-ului vechi (WordPress) cu site-ul nou (N1, pista N; docs/MAGAZIN-WC.md, „N. Comparația site vechi
 * – site nou”; docs/VERIFICARE.md, „Comparația HTTP a unei mutări WordPress”): partea lui tools/verificare/paritate-http.php.
 *
 * **Lista adreselor** vine din captura verificată a site-ului vechi (scripts/captureaza-wordpress.php: dosarul și sha256-ul lui
 * raport-captura.json, deschise cu DosarCapturi::deschideVerificat, deci orice octet schimbat oprește tot) și/sau din `adrese.json`
 * al exportului (pista M, deploy/gazda-veche/exporta.php: lista capturii plus produsele, categoriile de produse și paginile WooCommerce,
 * în forma pe care o primește și `captureaza-wordpress.php --lista=`: `{"format": "andaxi-adrese/1", "adrese": [{"fel": …, "cale": "/…",
 * "tip": …, "wp_id": …}]}`, felurile din ListaAdrese::FELURI). Felul `oembed` nu se compară (e o adresă `/wp-json/`). Fiecare
 * adresă trece întâi prin AdreseSigure (lib/adrese-sigure.php): una refuzată nu se cere de pe niciun site, doar se numără, cu felul
 * refuzului.
 *
 * **Site-ul vechi** se citește din captură; doar adresele care lipsesc din ea („golurile”: produsele, categoriile, paginile
 * WooCommerce) se cer de pe site-ul live: doar GET, fără cookie-uri, fără să urmeze redirecționările, cel mult o cerere pe secundă
 * (pauza nu se poate micșora) și un buget (`--buget`, implicit 200): la buget atins, adresele rămase sunt „necerute (buget)” și
 * rezultatul e PARȚIAL. Nicio altă gazdă, niciun fișier al paginii (foile, scripturile, pozele, trackerele): doar documentul.
 * **Site-ul nou** (copia de verificare, oglinda locală sau, după comutare, domeniul însuși) se cere la fel, cu pauza `--pauza-nou`
 * (cel puțin 1 s pe un site care nu e pe calculatorul tău) și, pe copia de verificare, cu parola porții din
 * VERIFICARE_POARTA_PAROLA (doar pe https).
 *
 * **Ce se compară**, pe fiecare adresă (CAMPURI): codul, `Location` (un singur salt, neurmat), `Cache-Control` (directivele
 * sortate), numele cookie-urilor puse, felul răspunsului, titlul, descrierea, robots (meta și X-Robots-Tag), canonical, og:*,
 * JSON-LD (tipurile și amprenta conținutului), H1 și amprenta textului vizibil (fără script, style, noscript, template). Adresele
 * ambelor gazde (și cu `www.`) devin `{GAZDA}`, ca un site pornit pe conținutul celuilalt să se compare la fel. O diferență
 * declarată în configurație (`http.declarate`: calea, câmpul, motivul) e „declarată”, nu „diferă”.
 *
 * **Ce scrie** (dosarul `--iesire`, în afara repo-ului, 0700, fișierele 0600): `paritate-http.json` (fiecare adresă cu valorile
 * ambelor site-uri și starea fiecărui câmp), `paritate-http.txt` (textul de pe ecran) și `dovezi-p2-http.json`, dovezile P2-http
 * în forma pe care o primește tools/dev/paritate-wp/raport.cjs `--dovezi=` (`{"dovezi": [{id, sonda, stare, dovada}]}`), după
 * `http.dovezi` din configurație (implicit una singură, `{"id": "*", "sonda": "P2-http"}`: toate adresele, toate câmpurile).
 *
 * Configurația e secțiunea `http` a lui `site-uri/<site>/privat/paritate.json` (forma ei: site-uri/ateliere/paritate.exemplu.json):
 * `pagini_wc` (paginile contului, coșului și finalizării comenzii ale site-ului, ale căror sub-pagini nu se cer), `fara` (căi
 * sărite), `declarate`, `dovezi`. O cheie necunoscută oprește rularea (cod 2).
 *
 * Sintaxa e PHP 8.3 (php_min); punctul de intrare verifică versiunea cu sintaxă PHP 7.0.
 */

namespace Unelte\Verificare;

use App\Support\ImportWordPress\Captura\Cereri;
use App\Support\ImportWordPress\Captura\DosarCapturi;
use App\Support\ImportWordPress\Captura\EroareCaptura;
use DOMDocument;
use DOMXPath;
use RuntimeException;

require_once __DIR__ . '/adrese-sigure.php';

// Clasele capturii (DosarCapturi, Cereri) din src/, fără bootstrap.php (care alege jurnalul PHP al unui site): doar autoloader-ul.
spl_autoload_register(static function (string $clasa): void {
    if (str_starts_with($clasa, 'App\\')) {
        $fisier = dirname(__DIR__, 3) . '/src/' . str_replace('\\', '/', substr($clasa, 4)) . '.php';
        if (is_file($fisier)) {
            require_once $fisier;
        }
    }
});

final class RefuzParitateHttp extends RuntimeException
{
}

final class ParitateHttp
{
    public const FORMAT = 'paritate-http/1';

    /** Formatul lui adrese.json al exportului (deploy/gazda-veche/exporta.php). */
    public const FORMAT_ADRESE = 'andaxi-adrese/1';
    /** Câmpurile comparate, în ordine. */
    public const CAMPURI = ['cod', 'location', 'cache_control', 'cookie', 'tip', 'titlu', 'descriere', 'robots', 'canonical', 'og', 'jsonld', 'h1', 'text'];
    /** Pauza dintre două cereri spre site-ul vechi (secunde): cel mult o cerere pe secundă, fără opțiune care s-o micșoreze. */
    public const PAUZA_VECHI = 1.0;
    public const BUGET_IMPLICIT = 200;
    public const BUGET_MAXIM = 2000;
    public const MAX_ADRESE = 5000;
    public const MARIME_MAXIMA = 16777216;
    /** UA-ul răspunsului de referință al capturii (Chrome Windows): același pe ambele site-uri. */
    public const UA = 'chrome-win';
    public const ACCEPT = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
    public const CHEI_CONFIG = ['pagini_wc', 'fara', 'declarate', 'dovezi', '_despre'];
    /** Câte rânduri diferite se arată pe ecran pe fiecare câmp. */
    public const MAXIM_PE_CAMP = 40;

    private \CurlHandle $curl;
    /** @var list<string> */
    private array $text = [];
    private int $cereriVechi = 0;
    private float $ultimaVechi = 0.0;
    private float $ultimaNou = 0.0;

    /**
     * @param array<string, mixed> $config secțiunea `http`
     * @param list<array{fel: string, cale: string}> $adrese
     */
    private function __construct(
        private string $vechi,
        private string $nou,
        private ?DosarCapturi $captura,
        private array $adrese,
        private array $config,
        private string $iesire,
        private int $buget,
        private float $pauzaNou,
        private ?string $poarta,
        private ?string $parola,
        private int $maxim,
    ) {
        $curl = curl_init();
        if (!$curl instanceof \CurlHandle) {
            throw new RefuzParitateHttp('curl nu pornește');
        }
        $this->curl = $curl;
    }

    // ───────────────────────────────────────────────────────────
    // Linia de comandă
    // ───────────────────────────────────────────────────────────

    /** @param list<string> $argv */
    public static function ruleaza(array $argv): int
    {
        try {
            $opt = [];
            foreach (array_slice($argv, 1) as $argument) {
                if (preg_match('/^--(vechi|nou|captura|sha-captura|adrese|config|iesire|buget|pauza-nou|poarta|max)=(.*)$/s', $argument, $m) === 1) {
                    if (isset($opt[$m[1]])) {
                        throw new RefuzParitateHttp('--' . $m[1] . ' dat de două ori');
                    }
                    $opt[$m[1]] = $m[2];
                } else {
                    throw new RefuzParitateHttp('argument necunoscut (vezi capul fișierului)' . (preg_match('/^--[a-z-]{1,30}/', $argument, $m) === 1 ? ': ' . $m[0] : '')
                        . '; parola porții se dă doar în VERIFICARE_POARTA_PAROLA, niciodată în linia de comandă');
                }
            }
            $p = self::pregateste($opt);
        } catch (RefuzParitateHttp $e) {
            fwrite(STDERR, 'REFUZAT: ' . $e->getMessage() . ". Nu am cerut nimic.\n");
            return 2;
        }
        try {
            return $p->compara();
        } catch (RuntimeException $e) {
            echo 'OPRIT: ', $e->getMessage(), ". N-am scris niciun raport.\n";
            return 1;
        }
    }

    /** schema://gazda[:port] a unei adrese date, fără cale, sau excepția. @return array{0: string, 1: bool} adresa și dacă e locală */
    private static function adresaSite(string $valoare, string $optiune): array
    {
        $valoare = rtrim($valoare, '/');
        $p = parse_url($valoare);
        if ($valoare === '' || !is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || ($p['host'] ?? '') === ''
            || isset($p['user']) || isset($p['pass']) || (isset($p['path']) && $p['path'] !== '') || isset($p['query']) || isset($p['fragment'])) {
            throw new RefuzParitateHttp('--' . $optiune . ' trebuie să fie adresa unui site, fără cale (de exemplu --' . $optiune . '=https://exemplu.ro)');
        }
        $local = self::eLocala((string) $p['host']);
        if (!$local && strtolower((string) $p['scheme']) !== 'https') {
            throw new RefuzParitateHttp('--' . $optiune . ': un site care nu e pe calculatorul tău se cere doar pe https');
        }
        return [strtolower((string) $p['scheme']) . '://' . strtolower((string) $p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : ''), $local];
    }

    public static function eLocala(string $gazda): bool
    {
        return in_array(strtolower(trim($gazda, '[]')), ['127.0.0.1', 'localhost', '::1'], true);
    }

    /** @param array<string, string> $opt */
    private static function pregateste(array $opt): self
    {
        [$vechi] = self::adresaSite((string) ($opt['vechi'] ?? ''), 'vechi');
        [$nou, $nouLocal] = self::adresaSite((string) ($opt['nou'] ?? ''), 'nou');
        if (self::faraWww((string) parse_url($vechi, PHP_URL_HOST)) . ':' . (int) parse_url($vechi, PHP_URL_PORT)
            === self::faraWww((string) parse_url($nou, PHP_URL_HOST)) . ':' . (int) parse_url($nou, PHP_URL_PORT)) {
            // După comutare domeniul e al site-ului nou: site-ul vechi e doar captura (golurile ei rămân necomparate, nimic cerut drept „vechi”).
            if (($opt['buget'] ?? null) !== '0') {
                throw new RefuzParitateHttp('--vechi și --nou sunt același site (după comutare): site-ul vechi e atunci doar captura, deci --buget=0 '
                    . '(golurile capturii rămân necomparate; le-ai comparat înainte de comutare)');
            }
        }
        $iesire = (string) ($opt['iesire'] ?? '');
        if (trim($iesire) === '') {
            throw new RefuzParitateHttp('lipsește --iesire=<dosar> (în afara repo-ului, de exemplu ~/paritate/http-<data>)');
        }
        $iesire = self::caleReala($iesire);
        $repo = (string) realpath(dirname(__DIR__, 3));
        if ($repo !== '' && ($iesire === $repo || str_starts_with($iesire, $repo . '/'))) {
            throw new RefuzParitateHttp('--iesire e în repo (' . $iesire . '): rapoartele au adresele și textele unui site real, deci stau în afara lui');
        }
        if (file_exists($iesire) && (!is_dir($iesire) || (array_diff((array) scandir($iesire), ['.', '..']) !== []))) {
            throw new RefuzParitateHttp('--iesire=' . $iesire . ' există și nu e un dosar gol: dă unul nou');
        }
        if (!is_dir(dirname($iesire)) || !is_writable(dirname($iesire))) {
            throw new RefuzParitateHttp('dosarul în care se face --iesire nu există sau nu se poate scrie în el');
        }
        $buget = (string) ($opt['buget'] ?? (string) self::BUGET_IMPLICIT);
        if (preg_match('/^[0-9]{1,5}$/', $buget) !== 1 || (int) $buget > self::BUGET_MAXIM) {
            throw new RefuzParitateHttp('--buget e numărul cererilor spre site-ul vechi (0 … ' . self::BUGET_MAXIM . ')');
        }
        $maxim = (string) ($opt['max'] ?? '3000');
        if (preg_match('/^[1-9][0-9]{0,4}$/', $maxim) !== 1 || (int) $maxim > self::MAX_ADRESE) {
            throw new RefuzParitateHttp('--max e numărul adreselor comparate (1 … ' . self::MAX_ADRESE . ')');
        }
        $pauzaNou = (string) ($opt['pauza-nou'] ?? '1');
        if (preg_match('/^[0-9]{1,2}(\.[0-9]{1,3})?$/', $pauzaNou) !== 1) {
            throw new RefuzParitateHttp('--pauza-nou e în secunde (de exemplu --pauza-nou=1)');
        }
        if (!$nouLocal && (float) $pauzaNou < 1.0) {
            throw new RefuzParitateHttp('pe un site care nu e pe calculatorul tău pauza e cel puțin 1 secundă între cereri (--pauza-nou=1)');
        }
        $poarta = null;
        $parola = null;
        if (isset($opt['poarta'])) {
            $poarta = (string) $opt['poarta'];
            if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $poarta) !== 1) {
                throw new RefuzParitateHttp('--poarta e utilizatorul porții copiei de verificare (de exemplu --poarta=verificare)');
            }
            $parola = (string) getenv('VERIFICARE_POARTA_PAROLA');
            if ($parola === '') {
                throw new RefuzParitateHttp('cu --poarta, parola porții se dă în VERIFICARE_POARTA_PAROLA (read -rs VERIFICARE_POARTA_PAROLA; export VERIFICARE_POARTA_PAROLA)');
            }
        }
        $config = self::citesteConfig(isset($opt['config']) ? (string) $opt['config'] : null);
        if (!isset($opt['captura']) && !isset($opt['adrese'])) {
            throw new RefuzParitateHttp('dă lista adreselor: --captura=<dosar> --sha-captura=<sha256> (captura verificată) și/sau --adrese=<adrese.json> (exportul)');
        }
        $captura = null;
        $adrese = [];
        if (isset($opt['captura']) !== isset($opt['sha-captura'])) {
            throw new RefuzParitateHttp('--captura cere --sha-captura=<sha256 al raport-captura.json> (tipărit la finalul capturii), și invers');
        }
        if (isset($opt['captura'])) {
            try {
                $captura = DosarCapturi::deschideVerificat((string) $opt['captura'], (string) $opt['sha-captura'], $vechi);
            } catch (EroareCaptura $e) {
                throw new RefuzParitateHttp('captura: ' . $e->getMessage());
            }
            $index = json_decode((string) file_get_contents(rtrim((string) realpath((string) $opt['captura']), '/') . '/index.json'), true);
            $raport = json_decode((string) file_get_contents(rtrim((string) realpath((string) $opt['captura']), '/') . '/raport-captura.json'), true);
            $textIndex = (string) file_get_contents(rtrim((string) realpath((string) $opt['captura']), '/') . '/index.json');
            if (!is_array($raport) || !hash_equals((string) ($raport['sha256_fisiere']['index.json'] ?? ''), hash('sha256', $textIndex))) {
                throw new RefuzParitateHttp('captura: index.json s-a schimbat după verificare');
            }
            foreach ((array) ($index['adrese'] ?? []) as $a) {
                if (is_array($a) && is_string($a['fel'] ?? null) && is_string($a['cale'] ?? null) && str_starts_with($a['cale'], '/')) {
                    $adrese[] = ['fel' => $a['fel'], 'cale' => $a['cale'], 'din' => 'captura'];
                }
            }
        }
        if (isset($opt['adrese'])) {
            foreach (self::citesteAdrese((string) $opt['adrese'], $adrese) as $a) {
                $adrese[] = $a;
            }
        }
        if (!function_exists('curl_init') || !class_exists(DOMDocument::class)) {
            throw new RefuzParitateHttp('lipsesc extensiile PHP curl sau dom');
        }
        return new self($vechi, $nou, $captura, $adrese, $config, $iesire, (int) $buget, (float) $pauzaNou, $poarta, $parola, (int) $maxim);
    }

    /** Calea reală (și pentru una care încă nu există: strămoșul existent cu realpath-ul lui). */
    private static function caleReala(string $cale): string
    {
        $cale = str_starts_with($cale, '/') ? $cale : getcwd() . '/' . $cale;
        $rest = [];
        $cur = rtrim($cale, '/');
        while ($cur !== '' && $cur !== '/' && !file_exists($cur)) {
            array_unshift($rest, basename($cur));
            $cur = dirname($cur);
        }
        $baza = (string) realpath($cur === '' ? '/' : $cur);
        if (in_array('..', $rest, true) || in_array('.', $rest, true)) {
            throw new RefuzParitateHttp('--iesire cu „.” sau „..” printr-un dosar care nu există');
        }
        return rtrim($baza, '/') . ($rest !== [] ? '/' . implode('/', $rest) : '');
    }

    /**
     * Secțiunea `http` a configurației (privat/paritate.json), validată: o cheie sau o formă necunoscută oprește.
     *
     * @return array{pagini_wc: list<string>, fara: list<string>, declarate: list<array{cale: string, camp: string, motiv: string}>,
     *               dovezi: list<array{id: string, sonda: string, feluri: ?list<string>, cai: ?list<string>, campuri: ?list<string>}>}
     */
    public static function citesteConfig(?string $fisier): array
    {
        $http = [];
        if ($fisier !== null) {
            $date = is_file($fisier) && is_readable($fisier) ? json_decode((string) file_get_contents($fisier), true) : null;
            if (!is_array($date)) {
                throw new RefuzParitateHttp('--config=' . basename($fisier) . ' nu e un fișier JSON (privat/paritate.json al site-ului)');
            }
            $http = $date['http'] ?? [];
            if (!is_array($http) || ($http !== [] && array_is_list($http))) {
                throw new RefuzParitateHttp('configurația: „http” trebuie să fie un obiect');
            }
        }
        foreach (array_keys($http) as $cheie) {
            if (!in_array($cheie, self::CHEI_CONFIG, true)) {
                throw new RefuzParitateHttp('configurația: cheie necunoscută http.' . $cheie . ' (doar ' . implode(', ', array_slice(self::CHEI_CONFIG, 0, 4)) . ')');
            }
        }
        $cai = static function (mixed $l, string $ce): array {
            if (!is_array($l) || !array_is_list($l)) {
                throw new RefuzParitateHttp('configurația: http.' . $ce . ' trebuie să fie o listă de căi');
            }
            foreach ($l as $c) {
                if (!is_string($c) || ($c !== '*' && !str_starts_with($c, '/'))) {
                    throw new RefuzParitateHttp('configurația: http.' . $ce . ' are o valoare care nu e o cale („/…” sau „*”)');
                }
            }
            return array_values($l);
        };
        $rez = ['pagini_wc' => $cai($http['pagini_wc'] ?? [], 'pagini_wc'), 'fara' => $cai($http['fara'] ?? [], 'fara'), 'declarate' => [], 'dovezi' => []];
        foreach ((array) ($http['declarate'] ?? []) as $i => $d) {
            if (!is_array($d) || array_diff(array_keys($d), ['cale', 'camp', 'motiv']) !== [] || !is_string($d['cale'] ?? null) || !is_string($d['camp'] ?? null)
                || !is_string($d['motiv'] ?? null) || trim($d['motiv']) === '' || !in_array($d['camp'], array_merge(self::CAMPURI, ['*']), true)) {
                throw new RefuzParitateHttp('configurația: http.declarate[' . $i . '] e {"cale": "/…" sau "*", "camp": unul din ' . implode(', ', self::CAMPURI)
                    . ', "motiv": "…"}');
            }
            $rez['declarate'][] = ['cale' => $d['cale'], 'camp' => $d['camp'], 'motiv' => $d['motiv']];
        }
        $dovezi = $http['dovezi'] ?? [['id' => '*', 'sonda' => 'P2-http']];
        if (!is_array($dovezi) || !array_is_list($dovezi) || $dovezi === []) {
            throw new RefuzParitateHttp('configurația: http.dovezi e o listă nevidă');
        }
        foreach ($dovezi as $i => $d) {
            if (!is_array($d) || array_diff(array_keys($d), ['id', 'sonda', 'feluri', 'cai', 'campuri']) !== [] || !is_string($d['id'] ?? null)
                || preg_match('/^(\*|[A-Z0-9][A-Z0-9-]{1,60})$/', $d['id']) !== 1 || !is_string($d['sonda'] ?? null)
                || preg_match('/^P2-http(\([^()]{1,80}\))?$/u', $d['sonda']) !== 1) {
                throw new RefuzParitateHttp('configurația: http.dovezi[' . $i . '] e {"id": "<ID>" sau "*", "sonda": "P2-http" sau "P2-http(<calificativ>)", '
                    . '"feluri": […], "cai": […], "campuri": […]}');
            }
            foreach (['feluri', 'cai', 'campuri'] as $k) {
                if (isset($d[$k]) && (!is_array($d[$k]) || !array_is_list($d[$k]) || $d[$k] === [] || array_filter($d[$k], 'is_string') !== $d[$k])) {
                    throw new RefuzParitateHttp('configurația: http.dovezi[' . $i . '].' . $k . ' e o listă nevidă de texte');
                }
            }
            if (isset($d['campuri']) && array_diff($d['campuri'], self::CAMPURI) !== []) {
                throw new RefuzParitateHttp('configurația: http.dovezi[' . $i . '].campuri: doar ' . implode(', ', self::CAMPURI));
            }
            $rez['dovezi'][] = ['id' => $d['id'], 'sonda' => $d['sonda'], 'feluri' => $d['feluri'] ?? null, 'cai' => $d['cai'] ?? null, 'campuri' => $d['campuri'] ?? null];
        }
        return $rez;
    }

    /**
     * `adrese.json` al exportului (deploy/gazda-veche/exporta.php): `{"format": "andaxi-adrese/1", "url": …, "adrese": [{"fel": "<fel>",
     * "cale": "/…", "tip": …, "wp_id": …}, …]}`, forma listei capturii (ListaAdrese::dinFisier, deci aceleași feluri,
     * ListaAdrese::FELURI: un produs e `postare` cu `tip` „product”, o categorie de produse `arhiva` cu „product_cat”, paginile
     * WooCommerce `pagina` cu „woocommerce:cart” …; `tip` și `wp_id` nu contează aici, dovezile pe produse se aleg după cale). Un
     * fel pe care captura nu-l primește e refuzat: același fișier merge și la `captureaza-wordpress.php --lista=`. `{aleator}` în
     * cale: calea capturii cu același fel și aceeași formă, dacă e una, altfel o valoare aleatoare (aceeași pe ambele site-uri).
     *
     * @param list<array{fel: string, cale: string}> $dinCaptura
     * @return list<array{fel: string, cale: string, din: string}>
     */
    public static function citesteAdrese(string $fisier, array $dinCaptura = []): array
    {
        $date = is_file($fisier) && is_readable($fisier) ? json_decode((string) file_get_contents($fisier), true) : null;
        if (!is_array($date) || !is_array($date['adrese'] ?? null) || !array_is_list($date['adrese'])) {
            throw new RefuzParitateHttp('--adrese=' . basename($fisier) . ' nu e de forma {"adrese": [{"fel": …, "cale": "/…"}]}');
        }
        if (array_key_exists('format', $date) && $date['format'] !== self::FORMAT_ADRESE) {
            throw new RefuzParitateHttp('--adrese=' . basename($fisier) . ': formatul ' . (is_string($date['format']) ? '„' . mb_substr($date['format'], 0, 40) . '”' : '?')
                . ', nu ' . self::FORMAT_ADRESE . ' (al exportatorului)');
        }
        $feluri = \App\Support\ImportWordPress\Captura\ListaAdrese::FELURI;
        $rez = [];
        foreach ($date['adrese'] as $n => $a) {
            if (!is_array($a) || !in_array($a['fel'] ?? null, $feluri, true) || !is_string($a['cale'] ?? null)
                || !str_starts_with($a['cale'], '/') || str_starts_with($a['cale'], '//') || strlen($a['cale']) > 2000) {
                throw new RefuzParitateHttp('--adrese: rândul ' . $n . ' nu e {"fel": ' . implode('|', $feluri) . ', "cale": "/…"} (felurile capturii)');
            }
            $cale = $a['cale'];
            if (str_contains($cale, '{aleator}')) {
                $tipar = '#^' . str_replace('\{aleator\}', '[0-9a-z]{4,40}', preg_quote($cale, '#')) . '$#';
                $gasita = null;
                foreach ($dinCaptura as $c) {
                    if ($c['fel'] === $a['fel'] && preg_match($tipar, $c['cale']) === 1) {
                        $gasita = $c['cale'];
                        break;
                    }
                }
                $cale = $gasita ?? str_replace('{aleator}', bin2hex(random_bytes(5)), $cale);
            }
            $rez[] = ['fel' => $a['fel'], 'cale' => $cale, 'din' => 'adrese'];
        }
        return $rez;
    }

    // ───────────────────────────────────────────────────────────
    // Comparația
    // ───────────────────────────────────────────────────────────

    private function compara(): int
    {
        $inceput = microtime(true);
        $this->spune('Comparația HTTP site vechi – site nou (N1): vechi ' . $this->vechi . ' (' . ($this->captura !== null ? 'din captura verificată; golurile ' : '')
            . 'GET de pe live, cel mult o cerere pe secundă, bugetul ' . $this->buget . '), nou ' . $this->nou . ($this->poarta !== null ? ' (cu parola porții)' : '')
            . '; fără cookie-uri, fără redirecționări urmate, doar documentele');
        // Inventarul: fiecare cale o dată (felul primei surse), fără oembed (o adresă /wp-json/), fără căile sărite din configurație.
        $lista = [];
        $refuzate = [];
        $sarite = 0;
        foreach ($this->adrese as $a) {
            $cale = self::faraFragment($a['cale']);
            if (isset($lista[$cale]) || isset($refuzate[$cale]) || $a['fel'] === 'oembed') {
                continue;
            }
            if (self::sePotriveste($cale, $this->config['fara'])) {
                $sarite++;
                continue;
            }
            $motiv = AdreseSigure::refuz($cale, $this->config['pagini_wc']);
            if ($motiv !== null) {
                $refuzate[$cale] = AdreseSigure::fel($motiv);
                continue;
            }
            $lista[$cale] = $a;
        }
        $deComparat = array_slice($lista, 0, $this->maxim, true);
        $randuri = [];
        $golBuget = 0;
        $dinCaptura = 0;
        $deLaLive = 0;
        foreach ($deComparat as $cale => $a) {
            $v = $this->captura?->raspuns($this->vechi . $cale);
            $sursa = 'captura';
            if ($v !== null) {
                $rv = ['cod' => $v->status, 'antete' => $v->antete, 'corp' => $v->corp, 'eroare' => ''];
                $dinCaptura++;
            } elseif ($this->cereriVechi >= $this->buget) {
                $rv = null;
                $sursa = 'necerut (buget)';
                $golBuget++;
            } else {
                $rv = $this->cere($this->vechi, $cale, true);
                $sursa = 'live';
                $deLaLive++;
                if (in_array($rv['cod'], [429, 503], true)) {
                    // Site-ul vechi cere să-l lăsăm în pace: nicio altă cerere spre el în rularea asta (restul golurilor „necerute”).
                    $this->spune('site-ul vechi a răspuns ' . $rv['cod'] . ' la ' . $cale . ': nu-i mai cer nimic în rularea asta');
                    $this->buget = $this->cereriVechi;
                }
            }
            $rn = $this->cere($this->nou, $cale, false);
            $randuri[] = $this->rand($cale, (string) $a['fel'], $sursa, $rv, $rn);
        }
        $raport = $this->raport($randuri, $refuzate, $sarite, count($lista) - count($deComparat), $dinCaptura, $deLaLive, $golBuget, $inceput);
        return $this->scrie($raport);
    }

    /**
     * Un GET (fără cookie, fără redirecționări urmate, doar adresa dată), cu pauza site-ului. Pe site-ul vechi: o gazdă, pauza de cel
     * puțin o secundă, numărat în buget; o adresă pe care AdreseSigure o refuză nu pleacă (a doua pază, după inventar).
     *
     * @return array{cod: int, antete: list<array{0: string, 1: string}>, corp: string, eroare: string}
     */
    private function cere(string $baza, string $cale, bool $vechi): array
    {
        $motiv = AdreseSigure::refuz($cale, $this->config['pagini_wc']);
        if ($motiv !== null) {
            throw new RuntimeException('adresă refuzată ajunsă la cerere: ' . $motiv);
        }
        $pauza = $vechi ? self::PAUZA_VECHI : $this->pauzaNou;
        $ultima = $vechi ? $this->ultimaVechi : $this->ultimaNou;
        $asteapta = $ultima + $pauza - microtime(true);
        if ($ultima > 0 && $asteapta > 0) {
            usleep((int) ceil($asteapta * 1000000));
        }
        if ($vechi) {
            $this->cereriVechi++;
            $this->ultimaVechi = microtime(true);
        } else {
            $this->ultimaNou = microtime(true);
        }
        $corp = '';
        $prea = false;
        $antete = [];
        $optiuni = [
            CURLOPT_URL => $baza . $cale,
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_USERAGENT => Cereri::UA[self::UA],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => ['Accept: ' . self::ACCEPT, 'Accept-Language: ro-RO,ro;q=0.9,en-US;q=0.8,en;q=0.7'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($c, string $linie) use (&$antete): int {
                if (preg_match('#^HTTP/\S+\s+\d{3}#', $linie) === 1) {
                    $antete = [];
                } elseif (str_contains($linie, ':')) {
                    [$n, $v] = explode(':', $linie, 2);
                    $antete[] = [strtolower(trim($n)), trim($v)];
                }
                return strlen($linie);
            },
            CURLOPT_WRITEFUNCTION => static function ($c, string $bucata) use (&$corp, &$prea): int {
                if (strlen($corp) + strlen($bucata) > self::MARIME_MAXIMA) {
                    $prea = true;
                    return 0;
                }
                $corp .= $bucata;
                return strlen($bucata);
            },
        ];
        if (!$vechi && $this->poarta !== null) {
            $optiuni[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $optiuni[CURLOPT_USERPWD] = $this->poarta . ':' . (string) $this->parola;
        }
        curl_reset($this->curl);
        curl_setopt_array($this->curl, $optiuni);
        $ok = curl_exec($this->curl);
        $cod = (int) curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        if ($ok === false && !$prea) {
            return ['cod' => 0, 'antete' => [], 'corp' => '', 'eroare' => 'eroare de rețea ' . curl_errno($this->curl)];
        }
        if (!$vechi && $cod === 401 && $this->poarta !== null) {
            throw new RuntimeException('poarta site-ului nou a răspuns 401: parola porții nu e bună');
        }
        return ['cod' => $cod, 'antete' => $antete, 'corp' => $corp, 'eroare' => $prea ? 'răspuns peste ' . self::MARIME_MAXIMA . ' octeți' : ''];
    }

    /**
     * Rândul unei adrese: valorile ambelor site-uri și starea fiecărui câmp (`la fel`, `diferă`, `declarat`).
     *
     * @param ?array{cod: int, antete: list<array{0: string, 1: string}>, corp: string, eroare: string} $rv
     * @param array{cod: int, antete: list<array{0: string, 1: string}>, corp: string, eroare: string} $rn
     * @return array<string, mixed>
     */
    private function rand(string $cale, string $fel, string $sursa, ?array $rv, array $rn): array
    {
        $gazde = $this->gazde();
        $v = $rv !== null ? self::campuri($rv, $gazde) : null;
        $n = self::campuri($rn, $gazde);
        $stari = [];
        $eroare = $rv === null ? $sursa : ($rv['eroare'] !== '' ? 'vechi: ' . $rv['eroare'] : ($rn['eroare'] !== '' ? 'nou: ' . $rn['eroare'] : ''));
        foreach (self::CAMPURI as $camp) {
            if ($v === null) {
                $stari[$camp] = 'necomparat';
                continue;
            }
            if ($v[$camp] === $n[$camp]) {
                $stari[$camp] = 'la fel';
                continue;
            }
            $declarat = $this->declarat($cale, $camp);
            $stari[$camp] = $declarat !== null ? 'declarat' : 'diferă';
        }
        return ['cale' => $cale, 'fel' => $fel, 'vechi_din' => $sursa, 'eroare' => $eroare, 'vechi' => $v, 'nou' => $n, 'stari' => $stari];
    }

    /** @return list<string> gazdele ambelor site-uri (fără port: și cu el), pentru `{GAZDA}` */
    private function gazde(): array
    {
        $l = [];
        foreach ([$this->vechi, $this->nou] as $u) {
            $g = strtolower((string) parse_url($u, PHP_URL_HOST));
            $port = parse_url($u, PHP_URL_PORT);
            $l[] = $g . ($port !== null ? ':' . $port : '');
        }
        return array_values(array_unique($l));
    }

    private function declarat(string $cale, string $camp): ?string
    {
        foreach ($this->config['declarate'] as $d) {
            if (($d['camp'] === '*' || $d['camp'] === $camp) && self::sePotriveste($cale, [$d['cale']])) {
                return $d['motiv'];
            }
        }
        return null;
    }

    /** Calea se potrivește cu una din tipare (`*` = orice; `*` la sfârșit = prefix; altfel exact)? @param list<string> $tipare */
    public static function sePotriveste(string $cale, array $tipare): bool
    {
        foreach ($tipare as $t) {
            if ($t === '*' || $t === $cale || (str_ends_with($t, '*') && str_starts_with($cale, substr($t, 0, -1)))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Câmpurile comparate ale unui răspuns (fără rețea; le folosesc și testele).
     *
     * @param array{cod: int, antete: list<array{0: string, 1: string}>, corp: string, eroare?: string} $r
     * @param list<string> $gazde
     * @return array<string, string>
     */
    public static function campuri(array $r, array $gazde): array
    {
        $antet = static function (string $nume) use ($r): array {
            $l = [];
            foreach ($r['antete'] as [$n, $v]) {
                if ($n === $nume) {
                    $l[] = $v;
                }
            }
            return $l;
        };
        $cc = [];
        foreach ($antet('cache-control') as $v) {
            foreach (explode(',', strtolower($v)) as $d) {
                $d = (string) preg_replace('/\s+/', '', $d);
                if ($d !== '') {
                    $cc[] = $d;
                }
            }
        }
        sort($cc);
        $cookie = [];
        foreach ($antet('set-cookie') as $v) {
            $nume = trim(explode('=', $v, 2)[0]);
            // Cookie-urile WordPress cu sufixul hash-ului site-ului (wordpress_test_cookie, wp_woocommerce_session_<hash>) după nume.
            $cookie[] = (string) preg_replace('/_[0-9a-f]{32}$/', '_{HASH}', $nume);
        }
        $cookie = array_values(array_unique($cookie));
        sort($cookie);
        $tip = strtolower(trim(explode(';', (string) ($antet('content-type')[0] ?? ''))[0]));
        $location = (string) ($antet('location')[0] ?? '');
        $rez = [
            'cod' => (string) $r['cod'],
            'location' => $location !== '' ? self::adresa($location, $gazde) : '-',
            'cache_control' => $cc !== [] ? implode(', ', array_unique($cc)) : '-',
            'cookie' => $cookie !== [] ? implode(', ', $cookie) : '-',
            'tip' => $tip !== '' ? $tip : '-',
            'titlu' => '-', 'descriere' => '-', 'robots' => '-', 'canonical' => '-', 'og' => '-', 'jsonld' => '-', 'h1' => '-', 'text' => '-',
        ];
        $xRobots = strtolower(implode(', ', $antet('x-robots-tag')));
        if (!str_contains($tip, 'html') || trim($r['corp']) === '') {
            $rez['robots'] = $xRobots !== '' ? 'x: ' . $xRobots : '-';
            $rez['text'] = $r['corp'] !== '' ? substr(sha1(self::inlocuiesteGazde($r['corp'], $gazde)), 0, 12) : '-';
            return $rez;
        }
        $dom = new DOMDocument();
        $vechi = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $r['corp'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($vechi);
        $x = new DOMXPath($dom);
        $curat = static fn (string $t): string => trim((string) preg_replace('/\s+/u', ' ', $t));
        $mic = 'translate(%s, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")';
        $titlu = $x->query('//title')->item(0);
        $rez['titlu'] = $titlu !== null && $curat((string) $titlu->textContent) !== '' ? mb_substr($curat((string) $titlu->textContent), 0, 300) : '-';
        $meta = static function (string $atribut, string $valoare) use ($x, $mic, $curat): array {
            $l = [];
            foreach ($x->query('//meta[' . sprintf($mic, '@' . $atribut) . '="' . $valoare . '"]') ?: [] as $nod) {
                $l[] = $curat((string) $nod->getAttribute('content'));
            }
            return $l;
        };
        $d = $meta('name', 'description');
        $rez['descriere'] = $d !== [] ? mb_substr(implode(' | ', $d), 0, 400) : '-';
        $robots = array_map('strtolower', $meta('name', 'robots'));
        $rez['robots'] = ($robots !== [] ? implode(' | ', $robots) : '-') . ($xRobots !== '' ? ' ; x: ' . $xRobots : '');
        foreach ($x->query('//link[@href]') ?: [] as $nod) {
            if (str_contains(' ' . strtolower($curat((string) $nod->getAttribute('rel'))) . ' ', ' canonical ')) {
                $rez['canonical'] = self::adresa((string) $nod->getAttribute('href'), $gazde);
                break;
            }
        }
        $og = [];
        foreach ($x->query('//meta[starts-with(' . sprintf($mic, '@property') . ', "og:")]') ?: [] as $nod) {
            $valoare = $curat((string) $nod->getAttribute('content'));
            $og[] = strtolower((string) $nod->getAttribute('property')) . '=' . (preg_match('#^(https?:)?//#i', $valoare) === 1 ? self::adresa($valoare, $gazde) : $valoare);
        }
        sort($og);
        $rez['og'] = $og !== [] ? implode(' ; ', $og) : '-';
        $tipuri = [];
        $continut = [];
        $gresit = false;
        foreach ($x->query('//script[' . sprintf($mic, '@type') . '="application/ld+json"]') ?: [] as $nod) {
            $date = json_decode(trim((string) $nod->textContent), true);
            if (!is_array($date)) {
                $gresit = true;
                continue;
            }
            self::tipuri($date, $tipuri);
            $continut[] = self::jsonCanonic($date, $gazde);
        }
        $tipuri = array_values(array_unique($tipuri));
        sort($tipuri);
        $rez['jsonld'] = $continut === [] && !$gresit ? '-' : implode(',', $tipuri) . ' #' . substr(sha1(implode("\n", $continut)), 0, 12) . ($gresit ? ' (JSON-LD de necitit)' : '');
        $h1 = [];
        foreach ($x->query('//h1') ?: [] as $nod) {
            $h1[] = $curat((string) $nod->textContent);
        }
        $rez['h1'] = $h1 !== [] ? mb_substr(implode(' | ', $h1), 0, 300) : '-';
        foreach (['script', 'style', 'noscript', 'template'] as $eticheta) {
            foreach (iterator_to_array($dom->getElementsByTagName($eticheta)) as $nod) {
                $nod->parentNode?->removeChild($nod);
            }
        }
        $corp = $dom->getElementsByTagName('body')->item(0);
        $text = $corp !== null ? $curat((string) $corp->textContent) : '';
        $rez['text'] = $text !== '' ? substr(sha1(self::inlocuiesteGazde($text, $gazde)), 0, 12) : '-';
        return $rez;
    }

    /** @param list<string> $tipuri */
    private static function tipuri(mixed $date, array &$tipuri): void
    {
        if (!is_array($date)) {
            return;
        }
        foreach ($date as $cheie => $valoare) {
            if ($cheie === '@type') {
                foreach ((array) $valoare as $t) {
                    if (is_string($t) && preg_match('/^[A-Za-z0-9:\/._-]{1,80}$/', $t) === 1) {
                        $tipuri[] = $t;
                    }
                }
            } elseif (is_array($valoare)) {
                self::tipuri($valoare, $tipuri);
            }
        }
    }

    /** JSON-ul cu cheile sortate și gazdele site-urilor `{GAZDA}`. @param list<string> $gazde */
    private static function jsonCanonic(mixed $date, array $gazde): string
    {
        $sorteaza = static function (mixed $v) use (&$sorteaza): mixed {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v, SORT_STRING);
            }
            return array_map($sorteaza, $v);
        };
        return self::inlocuiesteGazde((string) json_encode($sorteaza($date), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $gazde);
    }

    /** Adresele absolute ale gazdelor site-urilor (http, https, //, cu sau fără www., și în JSON cu „\/”) devin `{GAZDA}`. @param list<string> $gazde */
    public static function inlocuiesteGazde(string $text, array $gazde): string
    {
        foreach ($gazde as $g) {
            $g = self::faraWww($g);
            $text = (string) preg_replace('#(?:https?:)?(?://|\\\\/\\\\/)(?:www\.)?' . preg_quote($g, '#') . '(?![a-z0-9.-])#i', '{GAZDA}', $text);
        }
        return $text;
    }

    /** O adresă: relativă sau pe gazdele site-urilor → `{GAZDA}/cale`; alta, întreagă. @param list<string> $gazde */
    public static function adresa(string $adresa, array $gazde): string
    {
        $adresa = trim(html_entity_decode($adresa, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($adresa === '') {
            return '-';
        }
        if (str_starts_with($adresa, '/') && !str_starts_with($adresa, '//')) {
            return '{GAZDA}' . $adresa;
        }
        $p = parse_url(str_starts_with($adresa, '//') ? 'https:' . $adresa : $adresa);
        $g = is_array($p) ? strtolower((string) ($p['host'] ?? '')) . (isset($p['port']) ? ':' . (int) $p['port'] : '') : '';
        foreach ($gazde as $gs) {
            if ($g !== '' && self::faraWww($g) === self::faraWww($gs)) {
                return '{GAZDA}' . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
            }
        }
        return $adresa;
    }

    private static function faraWww(string $gazda): string
    {
        return str_starts_with($gazda, 'www.') ? substr($gazda, 4) : $gazda;
    }

    private static function faraFragment(string $cale): string
    {
        return explode('#', $cale, 2)[0];
    }

    // ───────────────────────────────────────────────────────────
    // Raportul și dovezile
    // ───────────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $randuri
     * @param array<string, string> $refuzate
     * @return array<string, mixed>
     */
    private function raport(array $randuri, array $refuzate, int $sarite, int $pesteMax, int $dinCaptura, int $deLaLive, int $golBuget, float $inceput): array
    {
        $numar = ['la fel' => 0, 'diferă' => 0, 'declarat' => 0, 'necomparat' => 0];
        $peCamp = [];
        $erori = [];
        foreach ($randuri as $r) {
            foreach ($r['stari'] as $camp => $stare) {
                $numar[$stare]++;
                if ($stare === 'diferă' || $stare === 'declarat') {
                    $peCamp[$camp][$stare][] = $r;
                }
            }
            if ($r['eroare'] !== '') {
                $erori[] = $r['cale'] . ': ' . $r['eroare'];
            }
        }
        $feluriRefuz = [];
        foreach ($refuzate as $fel) {
            $feluriRefuz[$fel] = ($feluriRefuz[$fel] ?? 0) + 1;
        }
        ksort($feluriRefuz);
        $rezultat = $golBuget > 0 || $pesteMax > 0 ? 'PARȚIAL' : ($numar['diferă'] === 0 && $erori === [] ? 'LA FEL' : 'DIFERĂ');
        $dovezi = [];
        foreach ($this->config['dovezi'] as $d) {
            $alese = array_values(array_filter($randuri, static fn (array $r): bool => ($d['feluri'] === null || in_array($r['fel'], $d['feluri'], true))
                && ($d['cai'] === null || self::sePotriveste($r['cale'], $d['cai']))));
            $campuri = $d['campuri'] ?? self::CAMPURI;
            $dif = 0;
            $decl = 0;
            $err = 0;
            foreach ($alese as $r) {
                $err += $r['eroare'] !== '' ? 1 : 0;
                foreach ($campuri as $c) {
                    $dif += $r['stari'][$c] === 'diferă' ? 1 : 0;
                    $decl += $r['stari'][$c] === 'declarat' ? 1 : 0;
                }
            }
            $trecut = $alese !== [] && $dif === 0 && $err === 0 && $golBuget === 0 && $pesteMax === 0;
            $dovezi[] = ['id' => $d['id'], 'sonda' => $d['sonda'], 'stare' => $trecut ? 'trecut' : 'picat',
                'dovada' => 'paritate-http: ' . count($alese) . ' adrese × ' . count($campuri) . ' câmpuri, ' . $dif . ' diferențe, ' . $decl . ' declarate, ' . $err
                    . ' erori' . ($alese === [] ? ' (nicio adresă aleasă: fără dovadă)' : '') . ($golBuget > 0 ? ', ' . $golBuget . ' adrese necerute (buget)' : '')
                    . ($pesteMax > 0 ? ', ' . $pesteMax . ' peste --max' : '') . '; rezultatul ' . $rezultat];
        }
        return [
            'format' => self::FORMAT,
            'ora' => gmdate('Y-m-d\TH:i:s\Z'),
            'vechi' => $this->vechi,
            'nou' => $this->nou,
            'captura' => $this->captura !== null,
            'rezultat' => $rezultat,
            'sumar' => ['adrese' => count($randuri), 'din_captura' => $dinCaptura, 'de_pe_live' => $deLaLive, 'cereri_vechi' => $this->cereriVechi,
                'necerute_buget' => $golBuget, 'peste_max' => $pesteMax, 'refuzate' => count($refuzate), 'sarite_config' => $sarite, 'campuri' => $numar,
                'erori' => count($erori), 'durata_s' => (int) round(microtime(true) - $inceput)],
            'refuzate_pe_fel' => $feluriRefuz,
            'pe_camp' => array_map(static fn (array $x): array => array_map('count', $x), $peCamp),
            'erori' => $erori,
            'randuri' => $randuri,
            'dovezi' => $dovezi,
            '_pe_camp' => $peCamp,
        ];
    }

    /** @param array<string, mixed> $raport */
    private function scrie(array $raport): int
    {
        $s = $raport['sumar'];
        $this->spune('adrese comparate: ' . $s['adrese'] . ' (vechi: ' . $s['din_captura'] . ' din captură, ' . $s['de_pe_live'] . ' de pe live; ' . $s['cereri_vechi']
            . ' cereri spre site-ul vechi din bugetul de ' . $this->buget . ')' . ($s['necerute_buget'] > 0 ? '; ' . $s['necerute_buget'] . ' necerute (bugetul s-a terminat)' : '')
            . ($s['peste_max'] > 0 ? '; ' . $s['peste_max'] . ' peste --max=' . $this->maxim : ''));
        $this->spune('nu le cer niciodată (pe niciun site): ' . $s['refuzate'] . ($raport['refuzate_pe_fel'] !== [] ? ' (' . implode(', ', array_map(static fn (string $f, int $n): string
            => $f . ' ' . $n, array_keys($raport['refuzate_pe_fel']), $raport['refuzate_pe_fel'])) . ')' : '') . '; sărite din configurație: ' . $s['sarite_config']);
        $this->spune('câmpuri: la fel ' . $s['campuri']['la fel'] . ', diferă ' . $s['campuri']['diferă'] . ', declarate ' . $s['campuri']['declarat'] . ', necomparate '
            . $s['campuri']['necomparat']);
        foreach (self::CAMPURI as $camp) {
            foreach (['diferă', 'declarat'] as $stare) {
                $l = $raport['_pe_camp'][$camp][$stare] ?? [];
                if ($l === []) {
                    continue;
                }
                $this->spune('  ' . $camp . ' ' . $stare . ': ' . count($l));
                foreach (array_slice($l, 0, self::MAXIM_PE_CAMP) as $r) {
                    $this->spune('    ' . $r['cale'] . ' (' . self::scurt((string) $r['vechi'][$camp]) . ' → ' . self::scurt((string) $r['nou'][$camp]) . ')'
                        . ($stare === 'declarat' ? ' — ' . self::scurt((string) $this->declarat($r['cale'], $camp)) : ''));
                }
                if (count($l) > self::MAXIM_PE_CAMP) {
                    $this->spune('    … încă ' . (count($l) - self::MAXIM_PE_CAMP));
                }
            }
        }
        foreach (array_slice($raport['erori'], 0, self::MAXIM_PE_CAMP) as $e) {
            $this->spune('  eroare: ' . $e);
        }
        foreach ($raport['dovezi'] as $d) {
            $this->spune('dovada ' . $d['sonda'] . ' (' . $d['id'] . '): ' . $d['stare'] . ' — ' . $d['dovada']);
        }
        $this->spune('durata: ' . $s['durata_s'] . ' s');
        $this->spune('REZULTAT: ' . $raport['rezultat']);
        unset($raport['_pe_camp']);
        $umask = umask(0077);
        try {
            if (!is_dir($this->iesire) && !@mkdir($this->iesire, 0700, true)) {
                throw new RuntimeException('nu pot face dosarul ' . $this->iesire);
            }
            @chmod($this->iesire, 0700);
            $json = (string) json_encode($raport, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            $dovezi = ['_despre' => 'Dovezile P2-http ale comparației HTTP site vechi – site nou (tools/verificare/paritate-http.php), pentru '
                . 'tools/dev/paritate-wp/raport.cjs --dovezi=', 'format' => self::FORMAT, 'sha256_raport' => hash('sha256', $json), 'rezultat' => $raport['rezultat'],
                'dovezi' => $raport['dovezi']];
            foreach (['paritate-http.json' => $json,
                'dovezi-p2-http.json' => json_encode($dovezi, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
                'paritate-http.txt' => implode("\n", $this->text) . "\n"] as $nume => $text) {
                if (@file_put_contents($this->iesire . '/' . $nume, $text) !== strlen((string) $text)) {
                    throw new RuntimeException('nu pot scrie ' . $nume);
                }
                @chmod($this->iesire . '/' . $nume, 0600);
            }
        } finally {
            umask($umask);
        }
        echo 'Scris în ', $this->iesire, ': paritate-http.json, paritate-http.txt, dovezi-p2-http.json (pentru raport.cjs --dovezi=)', "\n";
        return $raport['rezultat'] === 'LA FEL' ? 0 : 1;
    }

    private function spune(string $text): void
    {
        echo $text, "\n";
        $this->text[] = $text;
    }

    private static function scurt(string $valoare): string
    {
        $valoare = (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $valoare);
        return mb_strlen($valoare) > 100 ? mb_substr($valoare, 0, 97) . '…' : $valoare;
    }
}

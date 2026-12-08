<?php

declare(strict_types=1);

/**
 * Testul de fum al coșului și al finalizării comenzii pe SITE-UL NOU (N4, pista N; docs/MAGAZIN-WC.md, „N. Comparația site vechi
 * – site nou”): partea lui tools/verificare/fum-magazin.php. Ca un cumpărător, prin HTTP, cu un borcan de cookie-uri al lui:
 *
 *  1. paza: `/_andaxi/ping` trebuie să răspundă ca un site al codului comun (JSON cu `ok` și `schema`; WordPress-ul vechi nu-l
 *     are), iar site-ul trebuie să fie pe calculatorul tău (oglinda locală din exportul anonimizat) sau o copie de verificare
 *     (bannerul ei în prima pagină, `id="verificare-banner"`; plățile doar de test, emailurile doar spre proprietar, cronurile
 *     oprite: gărzile copiei, docs/VERIFICARE.md). Altfel se oprește după aceste două cereri: site-ul live nu se atinge niciodată,
 *     nici înainte de comutare (WordPress), nici după (o comandă adevărată);
 *  2. pagina produsului (`--produs`): formularul de adăugare (`form.cart`, cu ziua aleasă dacă produsul are date) trimis o dată;
 *  3. coșul plutitor (`/api/wc/cos-plutitor`: cel puțin un produs) și pagina coșului (`--cos`);
 *  4. finalizarea comenzii (`--checkout`): pagina cu jetonul ei; o cheie Stripe `pk_live_` oprește totul (doar modul de test);
 *  5. cu `--plaseaza`: comanda plasată cu date inventate (adresa `--email`, implicit una @exemplu.ro), apoi pagina de plată sau de
 *     comandă primită (200; Stripe doar `pk_test_`), și coșul golit.
 *
 * Cod de ieșire: 0 totul a trecut; 1 un pas a picat (sau paza a oprit testul după prima cerere); 2 refuzat (argumentele), nimic cerut.
 * Sintaxa e PHP 8.3 (php_min); punctul de intrare verifică versiunea cu sintaxă PHP 7.0.
 */

namespace Unelte\Verificare;

final class RefuzFum extends \RuntimeException
{
}

final class FumMagazin
{
    public const UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 ANDAXI-fum-magazin/1.0';
    /** Datele inventate ale cumpărătorului de probă. */
    public const FACTURARE = ['billing_first_name' => 'Proba', 'billing_last_name' => 'Fum', 'billing_company' => '', 'billing_country' => 'RO',
        'billing_address_1' => 'Strada Exemplului 1', 'billing_address_2' => '', 'billing_city' => 'Cluj-Napoca', 'billing_state' => 'CJ', 'billing_postcode' => '400001',
        'billing_phone' => '0700 000 000', 'order_comments' => 'Comandă de probă (fum-magazin.php): se poate șterge.', 'terms' => '1'];

    private \CurlHandle $curl;
    private float $ultima = 0.0;
    private int $cereri = 0;
    /** @var list<string> */
    private array $rezultate = [];
    private bool $esec = false;

    /** @param array<string, string|bool> $o */
    private function __construct(private string $url, private bool $local, private array $o, private ?string $parola)
    {
        $c = curl_init();
        if (!$c instanceof \CurlHandle) {
            throw new RefuzFum('curl nu pornește');
        }
        $this->curl = $c;
    }

    /** @param list<string> $argv */
    public static function ruleaza(array $argv): int
    {
        try {
            $o = ['produs' => null, 'checkout' => '/checkout/', 'cos' => '/cos/', 'email' => 'fum-magazin@exemplu.ro', 'pauza' => null, 'poarta' => null, 'url' => null,
                'plaseaza' => false];
            foreach (array_slice($argv, 1) as $a) {
                if (preg_match('/^--(url|poarta|produs|checkout|cos|email|pauza)=(.+)$/s', $a, $m) === 1) {
                    $o[$m[1]] = $m[2];
                } elseif ($a === '--plaseaza') {
                    $o['plaseaza'] = true;
                } else {
                    throw new RefuzFum('argument necunoscut' . (preg_match('/^--[a-z-]{1,30}/', $a, $m) === 1 ? ': ' . $m[0] : '') . ' (vezi capul fișierului; parola porții '
                        . 'doar în VERIFICARE_POARTA_PAROLA)');
                }
            }
            $p = parse_url(rtrim((string) $o['url'], '/'));
            if (!is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || ($p['host'] ?? '') === '' || isset($p['path'])
                || isset($p['query']) || isset($p['user'])) {
                throw new RefuzFum('--url e adresa site-ului nou (copia de verificare sau oglinda locală), fără cale');
            }
            $local = in_array(strtolower(trim((string) $p['host'], '[]')), ['127.0.0.1', 'localhost', '::1'], true);
            if (!$local && strtolower((string) $p['scheme']) !== 'https') {
                throw new RefuzFum('--url: un site care nu e pe calculatorul tău se cere doar pe https');
            }
            foreach (['produs', 'checkout', 'cos'] as $k) {
                if (!is_string($o[$k]) || preg_match('#^/[^?\#\s]*$#', $o[$k]) !== 1) {
                    throw new RefuzFum('--' . $k . '=/<calea paginii>/ ' . ($k === 'produs' ? '(obligatoriu: un produs simplu, de exemplu /product/<slug>/)' : ''));
                }
            }
            if (preg_match('/^[^@\s]+@exemplu\.(ro|test)$|^[^@\s]+@[A-Za-z0-9.-]+\.invalid$/', (string) $o['email']) !== 1) {
                // Pe copia de verificare emailurile pleacă oricum doar spre proprietar; adresa cumpărătorului rămâne inventată.
                throw new RefuzFum('--email: o adresă inventată (…@exemplu.ro sau …@…invalid)');
            }
            $pauza = $o['pauza'] ?? ($local ? '0' : '1');
            if (preg_match('/^[0-9]{1,2}(\.[0-9]{1,3})?$/', (string) $pauza) !== 1 || (!$local && (float) $pauza < 1.0)) {
                throw new RefuzFum('--pauza e în secunde, cel puțin 1 pe un site care nu e pe calculatorul tău');
            }
            $o['pauza'] = (string) $pauza;
            $parola = null;
            if ($o['poarta'] !== null) {
                $parola = (string) getenv('VERIFICARE_POARTA_PAROLA');
                if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', (string) $o['poarta']) !== 1 || $parola === '') {
                    throw new RefuzFum('--poarta=<utilizator> cere parola porții în VERIFICARE_POARTA_PAROLA');
                }
            }
            $f = new self(rtrim((string) $o['url'], '/'), $local, $o, $parola);
        } catch (RefuzFum $e) {
            fwrite(STDERR, 'REFUZAT: ' . $e->getMessage() . ". Nu am cerut nimic.\n");
            return 2;
        }
        return $f->fum();
    }

    /** @return array{cod: int, location: string, tip: string, corp: string} */
    private function cere(string $metoda, string $cale, array $date = []): array
    {
        $asteapta = $this->ultima + (float) $this->o['pauza'] - microtime(true);
        if ($this->ultima > 0 && $asteapta > 0) {
            usleep((int) ceil($asteapta * 1000000));
        }
        $this->ultima = microtime(true);
        $this->cereri++;
        $antete = [];
        $opt = [CURLOPT_URL => $this->url . $cale, CURLOPT_FOLLOWLOCATION => false, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_ENCODING => '', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => self::UA, CURLOPT_COOKIEFILE => '',
            CURLOPT_HTTPHEADER => $metoda === 'POST' ? ['Origin: ' . $this->url, 'Accept: text/html,*/*'] : ['Accept: text/html,application/json,*/*'],
            CURLOPT_HEADERFUNCTION => static function ($c, string $l) use (&$antete): int {
                if (preg_match('#^HTTP/\S+\s+\d{3}#', $l) === 1) {
                    $antete = [];
                } elseif (str_contains($l, ':')) {
                    [$n, $v] = explode(':', $l, 2);
                    $antete[strtolower(trim($n))] = trim($v);
                }
                return strlen($l);
            }];
        if ($metoda === 'POST') {
            $opt[CURLOPT_POST] = true;
            $opt[CURLOPT_POSTFIELDS] = http_build_query($date);
        } else {
            $opt[CURLOPT_HTTPGET] = true;
        }
        if ($this->parola !== null) {
            $opt[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $opt[CURLOPT_USERPWD] = (string) $this->o['poarta'] . ':' . $this->parola;
        }
        curl_setopt_array($this->curl, $opt);
        $corp = curl_exec($this->curl);
        return ['cod' => (int) curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), 'location' => (string) ($antete['location'] ?? ''),
            'tip' => strtolower((string) ($antete['content-type'] ?? '')), 'corp' => is_string($corp) ? $corp : ''];
    }

    private function pas(bool $ok, string $text): bool
    {
        $this->rezultate[] = ($ok ? 'DA    ' : 'NU    ') . $text;
        echo ($ok ? 'DA    ' : 'NU    '), $text, "\n";
        $this->esec = $this->esec || !$ok;
        return $ok;
    }

    private function gata(): int
    {
        echo 'cereri: ', $this->cereri, "\n";
        echo $this->esec ? "REZULTAT: PICĂ\n" : "REZULTAT: TRECE\n";
        return $this->esec ? 1 : 0;
    }

    private function fum(): int
    {
        echo 'Testul de fum al magazinului (N4) pe ', $this->url, ($this->parola !== null ? ' (cu parola porții)' : ''), "\n";
        // 1. Paza: site-ul codului comun, local sau o copie de verificare.
        $ping = $this->cere('GET', '/_andaxi/ping');
        $j = json_decode($ping['corp'], true);
        if (!$this->pas($ping['cod'] === 200 && is_array($j) && ($j['ok'] ?? null) === true && array_key_exists('schema', $j),
            'paza: /_andaxi/ping răspunde ca un site al codului comun (nu WordPress-ul vechi)')) {
            return $this->gata();
        }
        $acasa = $this->cere('GET', '/');
        $copie = str_contains($acasa['corp'], 'id="verificare-banner"');
        if (!$this->pas($this->local || $copie, 'paza: ' . ($this->local ? 'oglinda locală (' . parse_url($this->url, PHP_URL_HOST) . ')' : ($copie ? 'copia de verificare (bannerul ei)'
            : 'NU e nici pe calculatorul tău, nici o copie de verificare: site-ul live nu se atinge')))) {
            return $this->gata();
        }
        // 2. Produsul, adăugat în coș din formularul paginii lui.
        $produs = $this->cere('GET', (string) $this->o['produs']);
        $form = $produs['cod'] === 200 ? self::formularCos($produs['corp']) : null;
        if (!$this->pas($form !== null, 'pagina produsului ' . $this->o['produs'] . ': ' . $produs['cod'] . ($form !== null ? ', formularul de adăugare (' . implode(', ', array_keys($form)) . ')'
            : ', fără formularul de adăugare în coș (form.cart cu add-to-cart)'))) {
            return $this->gata();
        }
        $adauga = $this->cere('POST', (string) $this->o['produs'], $form);
        $this->pas(in_array($adauga['cod'], [200, 302, 303], true), 'adăugarea în coș: ' . $adauga['cod'] . ($adauga['location'] !== '' ? ' → ' . self::cale($adauga['location']) : ''));
        // 3. Coșul plutitor și pagina coșului.
        $plutitor = $this->cere('GET', '/api/wc/cos-plutitor');
        $nr = (int) ((json_decode($plutitor['corp'], true)['data']['count'] ?? 0));
        $this->pas($plutitor['cod'] === 200 && $nr >= 1, 'coșul plutitor (/api/wc/cos-plutitor): ' . $nr . ' produse');
        $cos = $this->cere('GET', (string) $this->o['cos']);
        $this->pas($cos['cod'] === 200 && !str_contains($cos['corp'], 'pk_live_'), 'pagina coșului ' . $this->o['cos'] . ': ' . $cos['cod']);
        // 4. Finalizarea comenzii, doar în modul de test al Stripe.
        $ck = $this->cere('GET', (string) $this->o['checkout']);
        $jeton = preg_match('/name="_jeton" value="([a-f0-9]{6,64})"/', $ck['corp'], $m) === 1 ? $m[1] : '';
        if (!$this->pas(!str_contains($ck['corp'], 'pk_live_'), 'Stripe: nicio cheie live (pk_live_) pe finalizare')) {
            return $this->gata();
        }
        if (!$this->pas($ck['cod'] === 200 && $jeton !== '', 'finalizarea comenzii ' . $this->o['checkout'] . ': ' . $ck['cod'] . ($jeton !== '' ? ', cu jetonul formularului' : ', fără jeton'))) {
            return $this->gata();
        }
        if (!$this->o['plaseaza']) {
            echo "INFO  fără --plaseaza: comanda nu se plasează (coșul rămâne în sesiunea testului)\n";
            return $this->gata();
        }
        // 5. Comanda, cu date inventate, apoi pagina de plată sau de comandă primită.
        $plasare = $this->cere('POST', '/api/wc/checkout', ['actiune' => 'comanda', '_jeton' => $jeton, 'billing_email' => (string) $this->o['email']] + self::FACTURARE);
        $dupa = self::cale($plasare['location']);
        if (!$this->pas($plasare['cod'] === 302 && preg_match('#/(order-pay|order-received)/\d+/#', $dupa) === 1, 'comanda plasată: ' . $plasare['cod'] . ' → ' . ($dupa ?: '-'))) {
            return $this->gata();
        }
        $plata = $this->cere('GET', $dupa);
        $stripe = str_contains($plata['corp'], 'pk_test_') || str_contains($plata['corp'], 'pk_live_');
        $this->pas($plata['cod'] === 200 && !str_contains($plata['corp'], 'pk_live_'), (str_contains($dupa, 'order-pay') ? 'pagina plății' : 'comanda primită') . ': ' . $plata['cod']
            . ($stripe ? (str_contains($plata['corp'], 'pk_live_') ? ', Stripe LIVE' : ', Stripe în modul de test') : ''));
        $golit = $this->cere('GET', '/api/wc/cos-plutitor');
        $this->pas((int) ((json_decode($golit['corp'], true)['data']['count'] ?? -1)) === 0, 'coșul golit după plasare');
        return $this->gata();
    }

    /** Calea (cu interogarea) unei adrese de redirecționare. */
    private static function cale(string $location): string
    {
        $p = parse_url($location);
        return is_array($p) ? (string) ($p['path'] ?? '') . (isset($p['query']) ? '?' . $p['query'] : '') : '';
    }

    /**
     * Câmpurile formularului de adăugare în coș (`form.cart`): ascunse, `add-to-cart` (al butonului sau ascuns), cantitatea 1 și,
     * dacă există, prima zi din `selected_date`. Null fără formular.
     *
     * @return array<string, string>|null
     */
    public static function formularCos(string $html): ?array
    {
        $d = new \DOMDocument();
        $v = libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($v);
        $x = new \DOMXPath($d);
        $form = $x->query('//form[contains(concat(" ", normalize-space(@class), " "), " cart ")]')->item(0);
        if (!$form instanceof \DOMElement) {
            return null;
        }
        $c = [];
        foreach ($x->query('.//input[@name]', $form) ?: [] as $i) {
            if ($i instanceof \DOMElement && in_array(strtolower($i->getAttribute('type')), ['hidden', 'number', 'text', ''], true)) {
                $c[$i->getAttribute('name')] = $i->getAttribute('value');
            }
        }
        foreach ($x->query('.//button[@name="add-to-cart"]', $form) ?: [] as $b) {
            if ($b instanceof \DOMElement) {
                $c['add-to-cart'] = $b->getAttribute('value');
            }
        }
        $zi = $x->query('.//select[@name="selected_date"]/option[@value!=""]', $form)->item(0);
        if ($zi instanceof \DOMElement) {
            $c['selected_date'] = $zi->getAttribute('value');
        }
        if (($c['add-to-cart'] ?? '') === '' || preg_match('/^\d{1,12}$/', $c['add-to-cart']) !== 1) {
            return null;
        }
        $c['quantity'] = '1';
        return $c;
    }
}

<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\Captura;

use App\Support\ImportWordPress\Adrese;
use App\Support\ImportWordPress\Inventar;

/**
 * Lista adreselor capturii (pasul 4a; DECIZIE §2.3 #1, C2 §4a). Fiecare adresă are un fel:
 *  - `pagina`: paginile WordPress publicate (fără parolă), prima la `/`, fără cele scoase de pachet (`pagini.<slug>.importa: false`);
 *  - `postare`: celelalte postări publicate ale tipurilor publice știute de inventar: articolele și proiectele Divi (`project`),
 *    fără cele scoase de pachet (`articole.<slug>.importa: false`); pe un site WooCommerce produsele publicate (`product`, la
 *    `/product/<slug>/`: documentele `produs` ale importului, PlanCapturat::RE_PRODUS), pe un site cu MailPoet pagina MailPoet
 *    (`mailpoet_page`) cu cele două cadre ale ei: P, pagina simplă (`/?mailpoet_page=<slug>`), și R, administrarea în
 *    previzualizare (`…&mailpoet_router&endpoint=subscription&action=manage&data=<{"preview":1}>`, CADRU_R);
 *  - `arhiva`: arhivele lor: a articolelor (`/` când prima pagină e lista articolelor), categoriile cu articole, autorii,
 *    lunile și anii cu articole, arhiva proiectelor (`/project/`), fiecare și cu pagina 2 când are mai multe postări decât
 *    încap pe o pagină (`posts_per_page`); pe un site WooCommerce și categoriile produselor cu produse publicate
 *    (`/product-category/<slug>/`, fără pagina 2: lista lor o face randatorul `wc:magazin_lista`);
 *  - `cautare`: căutarea fără rezultate (`/?s=<aleator>`), cu rezultate (`/?s=<un cuvânt dintr-un titlu>`) și pagina ei 2 când
 *    rezultatele nu încap pe una;
 *  - `404`: o adresă inexistentă, aleatoare la fiecare captură (`/<aleator>-inexistent/`);
 *  - `embed`: cardul `/<pagină>/embed/` al fiecărei pagini rămase (`/embed/` pentru prima pagină): devine pagină capturată;
 *  - `oembed`: `/wp-json/oembed/1.0/embed?url=<adresa paginii>` pentru fiecare pagină rămasă: răspuns înghețat;
 *  - `raspuns`: fișierele speciale (robots.txt, sitemap-urile cu XSL-ul lor, sitemap.rss, feed-urile): răspunsuri înghețate;
 *  - `scoasa`: fiecare postare scoasă de pachet, ca o vede live acum (oracolul „captura minus paginile scoase”, 9a);
 *  - `redirectionare`: adresele vechi pe care inventarul le știe (`_wp_old_slug`): live le redirecționează (301, neurmat).
 * Ce inventarul nu poate pune în listă e spus în avertismenteInventar(): tipurile de postări necunoscute, paginile atașamentelor,
 * produsele unei baze cu etichete. Pagina de finalizare a comenzii WooCommerce (`woocommerce_checkout_page_id`) are `spre` = adresa
 * coșului: fără coș (captura nu adaugă nimic în coș), WooCommerce o trimite acolo cu 302; captura notează redirecționarea așteptată,
 * iar importul n-o scrie (o face pista L). Un site fără WooCommerce și fără MailPoet are aceeași listă ca înainte.
 *
 * Pe server lista vine din inventarul WordPress (dinInventar, baza doar citită). Când captura se face din mediul nostru
 * (DECIZIE §2.3 #2: serverul nu-și poate cere propriul domeniu), lista vine dintr-un fișier JSON (dinFisier), scris din
 * inventar, în afara repo-ului: `{"adrese": [{"fel": "pagina", "cale": "/camere/"}, …]}` (`{aleator}` în cale devine o
 * valoare aleatoare; la `oembed`, calea e a paginii), sau în forma `adrese.json` a exportatorului (`{"format": "andaxi-adrese/1",
 * "url": …, "adrese": [{"fel", "cale", "tip", "wp_id"}]}`: un `url` al altui site e refuzat). Cu discul WordPress la îndemână
 * (`--wp` și `--lista` împreună, pentruCaptura): adresele din fișier, verificate față de inventar (ATENȚIE pentru o adresă pe care
 * inventarul n-o știe și pentru documentele inventarului care lipsesc din fișier), cu redirecționarea așteptată a checkout-ului.
 */
final class ListaAdrese
{
    public const FELURI = ['pagina', 'postare', 'arhiva', 'cautare', '404', 'embed', 'oembed', 'raspuns', 'scoasa', 'redirectionare'];

    /** Felurile care sunt documente HTML ale site-ului nou (servite de cadru ca pagini capturate): comparate pe 6 UA × 2, cu resursele lor. */
    public const HTML = ['pagina', 'postare', 'arhiva', 'cautare', '404', 'embed'];

    /** Felurile normalizate ca documente HTML la comparație (și paginile scoase, fără resursele lor). */
    public const DOCUMENTE = ['pagina', 'postare', 'arhiva', 'cautare', '404', 'embed', 'scoasa'];

    /** Răspunsurile înghețate cerute de pe orice site (sub-sitemap-urile și XSL-ul le găsește captura în sitemap.xml). */
    public const RASPUNSURI = ['/robots.txt', '/sitemap.xml', '/sitemap.rss', '/feed/', '/comments/feed/'];

    /** Formatul `adrese.json` al exportatorului (deploy/gazda-veche/exporta.php; ca ParitateHttp::FORMAT_ADRESE). */
    public const FORMAT = 'andaxi-adrese/1';

    /**
     * Cadrul R al paginii MailPoet (pista E, docs/DEPLOY.md, „Newsletter-ul MailPoet la import”): administrarea abonamentului în
     * previzualizare, cu datele demo ale lui MailPoet (`data` = base64 din `{"preview":1}`), după `/?mailpoet_page=<slug>`.
     */
    public const CADRU_R = '&mailpoet_router&endpoint=subscription&action=manage&data=eyJwcmV2aWV3IjoxfQ';

    /**
     * @param array<string, mixed> $reguli regulile pachetului (import-wordpress.json)
     * @return list<array{fel: string, cale: string, url: string, wp_id?: int, spre?: string}>
     */
    public static function dinInventar(Inventar $i, array $reguli, string $url, ?string $aleator = null): array
    {
        $baza = rtrim($url !== '' ? $url : (string) $i->site['url'], '/');
        $aleator ??= bin2hex(random_bytes(5));
        $slash = $i->slashFinal();
        $pePagina = max(1, (int) ($i->site['articole_pe_pagina'] ?? 10));
        $prima = $i->site['arata_pe_prima'] === 'page' ? (int) $i->site['prima_pagina'] : 0;
        $scoasa = static function (string $grup, string $slug) use ($reguli): bool {
            return is_array($reguli[$grup][$slug] ?? null) && ($reguli[$grup][$slug]['importa'] ?? true) === false;
        };
        $harta = [];
        foreach ($i->harta as $h) {
            $harta[$h['tip'] . ':' . $h['wp_id']] = $h['cale'];
        }
        $adrese = [];
        $pagini = [];
        $scoase = [];
        $redirectionari = [];
        foreach ($i->pagini as $id => $p) {
            if ($p['stare'] !== 'publish' || ($p['parola'] ?? false)) {
                continue;
            }
            $cale = $id === $prima ? '/' : (string) ($p['cale_wp'] ?? $p['cale']);
            if ($scoasa('pagini', (string) $p['slug'])) {
                $scoase[] = ['fel' => 'scoasa', 'cale' => $cale, 'wp_id' => (int) $id];
                continue;
            }
            $pagini[] = ['id' => (int) $id, 'cale' => $cale, 'ordine' => $id === $prima ? -1 : (int) $id];
            foreach ((array) ($p['sluguri_vechi'] ?? []) as $vechi) {
                $parinte = rtrim(dirname(rtrim((string) ($p['cale_wp'] ?? $p['cale']), '/')), '/');
                $redirectionari[] = ['fel' => 'redirectionare', 'cale' => ($parinte === '' || $parinte === '.' ? '' : $parinte) . '/' . Adrese::segmentWordPress((string) $vechi)
                    . ($slash ? '/' : ''), 'wp_id' => (int) $id];
            }
        }
        usort($pagini, static fn (array $a, array $b): int => $a['ordine'] <=> $b['ordine']);
        $checkout = self::checkout($i);
        foreach ($pagini as $p) {
            $adrese[] = ['fel' => 'pagina', 'cale' => $p['cale'], 'wp_id' => $p['id']]
                + ($checkout !== null && $checkout['id'] === $p['id'] ? ['spre' => $checkout['spre']] : []);
        }
        // Articolele și proiectele publicate, la adresa lor din harta WordPress (HartaWp).
        $articole = [];
        foreach ($i->articole as $id => $a) {
            if ($a['stare'] !== 'publish' || ($a['parola'] ?? false)) {
                continue;
            }
            $cale = (string) ($harta['post:' . $id] ?? $a['cale_wp'] ?? $a['cale']);
            if ($scoasa('articole', (string) $a['slug'])) {
                $scoase[] = ['fel' => 'scoasa', 'cale' => $cale, 'wp_id' => (int) $id];
                continue;
            }
            $articole[] = $a;
            $adrese[] = ['fel' => 'postare', 'cale' => $cale, 'wp_id' => (int) $id];
            foreach ((array) ($a['sluguri_vechi'] ?? []) as $vechi) {
                $redirectionari[] = ['fel' => 'redirectionare', 'cale' => Inventar::caleArticol(['slug' => (string) $vechi] + $a, (string) $i->site['permalinkuri'], true),
                    'wp_id' => (int) $id];
            }
        }
        $proiecte = array_filter($i->proiecte['proiecte'], static fn (array $p): bool => $p['stare'] === 'publish');
        foreach ($proiecte as $id => $p) {
            if (isset($harta['project:' . $id])) {
                $adrese[] = ['fel' => 'postare', 'cale' => (string) $harta['project:' . $id], 'wp_id' => (int) $id];
            }
        }
        // Produsele WooCommerce publicate (documentele `produs`, pista G) și cadrele P și R ale paginii MailPoet (pista E), doar când
        // site-ul le are (Inventar::$magazin, Inventar::$paginiMailPoet: goale fără pluginuri).
        foreach ($i->magazin['produse'] as $id => $p) {
            if (($cale = $i->caleProdus($p)) !== null) {
                $adrese[] = ['fel' => 'postare', 'cale' => $cale, 'wp_id' => (int) $id];
            }
        }
        foreach ($i->paginiMailPoet as $id => $p) {
            $adrese[] = ['fel' => 'postare', 'cale' => '/?mailpoet_page=' . $p['slug'], 'wp_id' => (int) $id];
            $adrese[] = ['fel' => 'postare', 'cale' => '/?mailpoet_page=' . $p['slug'] . self::CADRU_R, 'wp_id' => (int) $id];
        }
        // Arhivele (cu pagina 2 când nu încap pe una).
        $arhiva = static function (string $cale, int $numar) use (&$adrese, $pePagina, $slash): void {
            $adrese[] = ['fel' => 'arhiva', 'cale' => $cale];
            if ($numar > $pePagina) {
                $adrese[] = ['fel' => 'arhiva', 'cale' => rtrim($cale, '/') . '/page/2' . ($slash ? '/' : '')];
            }
        };
        if ($articole !== []) {
            if ($i->site['arata_pe_prima'] !== 'page') {
                $arhiva('/', count($articole));
            } elseif (($pa = (int) ($i->site['pagina_articole'] ?? 0)) > 0 && count($articole) > $pePagina && isset($harta['page:' . $pa])) {
                $adrese[] = ['fel' => 'arhiva', 'cale' => rtrim((string) $harta['page:' . $pa], '/') . '/page/2' . ($slash ? '/' : '')];
            }
            $luni = [];
            $ani = [];
            foreach ($articole as $a) {
                $t = strtotime((string) $a['data']) ?: 0;
                $luni[date('Y/m', $t)] = ($luni[date('Y/m', $t)] ?? 0) + 1;
                $ani[date('Y', $t)] = ($ani[date('Y', $t)] ?? 0) + 1;
            }
            foreach ($ani as $an => $n) {
                $arhiva('/' . $an . ($slash ? '/' : ''), $n);
            }
            foreach ($luni as $luna => $n) {
                $arhiva('/' . $luna . ($slash ? '/' : ''), $n);
            }
        }
        foreach ($i->categorii as $id => $c) {
            if ((int) ($c['numar'] ?? 0) > 0 && isset($harta['category:' . $id])) {
                $arhiva((string) $harta['category:' . $id], (int) $c['numar']);
            }
        }
        foreach ($i->autori as $id => $u) {
            if (isset($harta['author:' . $id])) {
                $arhiva((string) $harta['author:' . $id], count($articole));
            }
        }
        if ($proiecte !== []) {
            $arhiva('/project' . ($slash ? '/' : ''), count($proiecte));
        }
        // Categoriile produselor cu produse publicate (cu ale subcategoriilor), fără pagina 2: lista lor e regiunea `wc:magazin_lista`.
        foreach ($i->magazin['categorii'] as $id => $c) {
            if ((int) $c['numar'] > 0 && ($cale = $i->caleCategorieProdus((int) $id)) !== null) {
                $adrese[] = ['fel' => 'arhiva', 'cale' => $cale, 'wp_id' => (int) $id];
            }
        }
        // Căutarea: fără rezultate, cu rezultate (un cuvânt dintr-un titlu publicat) și pagina ei 2.
        $adrese[] = ['fel' => 'cautare', 'cale' => '/?s={aleator}'];
        $titluri = array_merge(array_column($articole, 'titlu'), array_map(static fn (array $p): string => (string) $i->pagini[$p['id']]['titlu'], $pagini));
        $cuvant = null;
        foreach ($titluri as $t) {
            if (preg_match('/\p{L}{4,}/u', (string) $t, $m) === 1) {
                $cuvant = mb_strtolower($m[0], 'UTF-8');
                break;
            }
        }
        if ($cuvant !== null) {
            $adrese[] = ['fel' => 'cautare', 'cale' => '/?s=' . rawurlencode($cuvant)];
            $gasite = 0;
            foreach (array_merge($articole, array_map(static fn (array $p): array => $i->pagini[$p['id']], $pagini)) as $x) {
                $gasite += mb_stripos((string) $x['titlu'] . ' ' . (string) ($x['continut'] ?? ''), $cuvant, 0, 'UTF-8') !== false ? 1 : 0;
            }
            if ($gasite > $pePagina) {
                $adrese[] = ['fel' => 'cautare', 'cale' => '/page/2/?s=' . rawurlencode($cuvant)];
            }
        }
        $adrese[] = ['fel' => '404', 'cale' => '/{aleator}-inexistent/'];
        foreach ($pagini as $p) {
            $adrese[] = ['fel' => 'embed', 'cale' => rtrim($p['cale'], '/') . '/embed/', 'wp_id' => $p['id']];
        }
        foreach ($pagini as $p) {
            $adrese[] = ['fel' => 'oembed', 'cale' => $p['cale'], 'wp_id' => $p['id']];
        }
        foreach (self::RASPUNSURI as $cale) {
            $adrese[] = ['fel' => 'raspuns', 'cale' => $cale];
        }
        foreach (array_merge($scoase, $redirectionari) as $x) {
            $adrese[] = $x;
        }
        return self::completeaza($adrese, $baza, $aleator);
    }

    /**
     * Ce nu poate intra în lista din inventar, de spus în plan (ATENȚIE): tipurile de postări pe care inventarul nu le știe
     * (deci adresele lor publice nu sunt capturate) și paginile atașamentelor (le tratează stratul de adrese, pasul 2).
     *
     * @return list<string>
     */
    public static function avertismenteInventar(Inventar $i): array
    {
        $rez = [];
        foreach ($i->altele as $cheie => $n) {
            if (str_starts_with((string) $cheie, 'tip:') && (int) $n > 0 && $cheie !== 'tip:project') {
                $rez[] = 'tipul de postări „' . substr((string) $cheie, 4) . '” (' . $n . ') nu e știut de inventar: adresele lui publice nu sunt în lista capturii';
            }
        }
        if (($i->site['pagini_atasamente'] ?? false) && $i->atasamente !== []) {
            $rez[] = 'paginile atașamentelor (' . count($i->atasamente) . ') nu sunt în lista capturii: le tratează stratul de adrese (pasul 2)';
        }
        $produse = count($i->magazin['produse']);
        if ($produse > 0 && $i->caleProdus(['slug' => 'x']) === null) {
            $rez[] = 'produsele WooCommerce (' . $produse . ') nu sunt în lista capturii: baza adreselor lor („' . $i->magazin['baza_produse'] . '”) are o etichetă '
                . 'WordPress pe care lista n-o calculează (dă lista adreselor cu --lista=, de exemplu adrese.json al exportatorului)';
        }
        // Site-ul nou (magazin_wc) are adresele fixe ale magazinului: produsul la /product/<slug>/ (ruta lui și PlanCapturat::RE_PRODUS,
        // documentul `produs`) și categoria la /product-category/…/ (lista ei, RandareProdus); sub altă bază, paginile capturate ar fi
        // documente simple (fără coș, cu toate produsele în lista categoriei).
        $alteBaze = [];
        if ($produse > 0 && $i->magazin['baza_produse'] !== 'product') {
            $alteBaze[] = 'a produselor („' . $i->magazin['baza_produse'] . '”, nu „product”)';
        }
        if ($i->magazin['baza_categorii'] !== 'product-category' && array_filter($i->magazin['categorii'], static fn (array $c): bool => (int) $c['numar'] > 0) !== []) {
            $alteBaze[] = 'a categoriilor („' . $i->magazin['baza_categorii'] . '”, nu „product-category”)';
        }
        if ($alteBaze !== []) {
            $rez[] = 'baza adreselor WooCommerce ' . implode(' și ', $alteBaze) . ' nu e a site-ului nou: magazinul (magazin_wc) servește produsele doar la '
                . '/product/<slug>/ și categoriile la /product-category/…/, deci importul ar lua aceste pagini ca documente simple (fără coș, lista '
                . 'categoriei fără filtru): adresele magazinului cer o decizie înaintea mutării (docs/MAGAZIN-WC.md, „G”)';
        }
        // Fiecare bază goală în woocommerce_permalinks e implicitul ei tradus în limba site-ului (wc_get_permalink_structure ia bazele
        // nesalvate una câte una), chiar când cealaltă e salvată; lista ia implicitul netradus.
        $implicite = [];
        if ($produse > 0 && !$i->magazin['baze_salvate']['produse'] && $i->caleProdus(['slug' => 'x']) !== null) {
            $implicite[] = '/' . $i->magazin['baza_produse'] . '/';
        }
        if (!$i->magazin['baze_salvate']['categorii'] && array_filter($i->magazin['categorii'], static fn (array $c): bool => (int) $c['numar'] > 0) !== []) {
            $implicite[] = '/' . $i->magazin['baza_categorii'] . '/';
        }
        if ($implicite !== [] && !in_array(strtolower(substr((string) $i->site['limba'], 0, 2)), ['', 'en'], true)) {
            $rez[] = (count($implicite) > 1 ? 'bazele adreselor WooCommerce nu sunt salvate' : 'baza ' . $implicite[0] . ' a adreselor WooCommerce nu e salvată')
                . ' (woocommerce_permalinks): lista ia ' . implode(' și ', $implicite) . ', ' . (count($implicite) > 1 ? 'implicitele netraduse' : 'implicitul netradus')
                . ', dar pe un site în ' . $i->site['limba'] . ' WooCommerce ' . (count($implicite) > 1 ? 'le' : 'o') . ' poate traduce: '
                . 'verifică adresa unui produs și a unei categorii pe site (altfel --lista=)';
        }
        $checkout = self::checkout($i);
        if ((int) ($i->magazin['pagini']['checkout'] ?? 0) > 0 && $checkout === null) {
            $rez[] = 'pagina de finalizare a comenzii WooCommerce (woocommerce_checkout_page_id) sau a coșului nu e o pagină publicată: captura nu '
                . 'așteaptă redirecționarea ei la coș';
        }
        return $rez;
    }

    /**
     * Pagina de finalizare a comenzii WooCommerce (`woocommerce_checkout_page_id`) și adresa coșului (`woocommerce_cart_page_id`), la
     * care WooCommerce o trimite cu 302 când coșul e gol; null fără WooCommerce sau fără ambele pagini publicate.
     *
     * @return array{id: int, cale: string, spre: string}|null
     */
    public static function checkout(Inventar $i): ?array
    {
        $id = (int) ($i->magazin['pagini']['checkout'] ?? 0);
        $cos = (int) ($i->magazin['pagini']['cos'] ?? 0);
        if ($id <= 0 || $cos <= 0 || $id === $cos) {
            return null;
        }
        foreach ([$id, $cos] as $x) {
            if (($i->pagini[$x]['stare'] ?? '') !== 'publish' || ($i->pagini[$x]['parola'] ?? false)) {
                return null;
            }
        }
        $cale = $i->calePagina($id);
        $spre = $i->calePagina($cos);
        return $cale !== null && $spre !== null ? ['id' => $id, 'cale' => $cale, 'spre' => $spre] : null;
    }

    /**
     * Lista capturii (scripts/captureaza-wordpress.php): din inventar (`--wp`), din fișier (`--lista`), sau din fișier verificat față
     * de inventar (amândouă): adresele sunt cele din fișier, iar inventarul dă redirecționarea așteptată a checkout-ului (`spre`) și
     * avertismentele: ale inventarului (avertismenteInventar), adresele din fișier pe care inventarul nu le știe (capturate cum sunt
     * date) și documentele inventarului care lipsesc din fișier (nu se capturează).
     *
     * @param array<string, mixed> $reguli
     * @return array{0: list<array{fel: string, cale: string, url: string, wp_id?: int, spre?: string}>, 1: list<string>}
     */
    public static function pentruCaptura(?Inventar $i, ?string $fisier, array $reguli, string $url, ?string $aleator = null): array
    {
        $aleator ??= bin2hex(random_bytes(5));
        if ($fisier === null) {
            if ($i === null) {
                throw new EroareCaptura('folosire', 'lista adreselor cere inventarul WordPress (--wp) sau un fișier (--lista)');
            }
            return [self::dinInventar($i, $reguli, $url, $aleator), self::avertismenteInventar($i)];
        }
        $dinFisier = self::dinFisier($fisier, $url, $aleator);
        if ($i === null) {
            return [$dinFisier, []];
        }
        $avertismente = self::avertismenteInventar($i);
        $dinInventar = self::dinInventar($i, $reguli, $url, $aleator);
        // Cheia unei adrese: adresa cerută, cu calea decodată (`%C8%99` și `%c8%99` sunt aceeași pagină); căutarea și 404-ul au o parte
        // aleatoare, deci nu se compară.
        $cheie = static function (string $u): string {
            $p = parse_url($u);
            return rawurldecode((string) ($p['path'] ?? '/')) . (isset($p['query']) ? '?' . rawurldecode((string) $p['query']) : '');
        };
        $stiute = [];
        foreach ($dinInventar as $a) {
            $stiute[$cheie($a['url'])] = $a;
        }
        foreach ($i->harta as $h) {
            $stiute[$cheie(rtrim($url, '/') . (string) $h['cale'])] ??= ['fel' => 'harta', 'cale' => (string) $h['cale']];
        }
        $checkout = self::checkout($i);
        $necunoscute = [];
        $dinLista = [];
        foreach ($dinFisier as $k => $a) {
            $c = $cheie($a['url']);
            $dinLista[$c] = true;
            if ($checkout !== null && $a['fel'] === 'pagina' && $c === $cheie(rtrim($url, '/') . $checkout['cale'])) {
                $dinFisier[$k]['spre'] = $checkout['spre'];
            }
            if (!in_array($a['fel'], ['cautare', '404', 'raspuns'], true) && !isset($stiute[$c])) {
                $necunoscute[] = $a['cale'];
            }
        }
        if ($necunoscute !== []) {
            $avertismente[] = count($necunoscute) . ' adrese din ' . basename($fisier) . ' nu sunt știute de inventarul WordPress (se capturează cum sunt date): '
                . implode(', ', array_slice($necunoscute, 0, 5)) . (count($necunoscute) > 5 ? ', …' : '');
        }
        $lipsa = [];
        foreach ($dinInventar as $a) {
            if (!in_array($a['fel'], ['cautare', '404'], true) && !isset($dinLista[$cheie($a['url'])])) {
                $lipsa[$a['fel']][] = $a['cale'];
            }
        }
        if ($lipsa !== []) {
            $avertismente[] = array_sum(array_map('count', $lipsa)) . ' documente știute de inventar lipsesc din ' . basename($fisier) . ' și nu se capturează ('
                . implode(', ', array_map(static fn (string $f, array $c): string => $f . ' ' . count($c), array_keys($lipsa), $lipsa)) . '): '
                . implode(', ', array_slice(array_merge(...array_values($lipsa)), 0, 5)) . (array_sum(array_map('count', $lipsa)) > 5 ? ', …' : '');
        }
        return [$dinFisier, $avertismente];
    }

    /**
     * Lista dintr-un fișier: `{"adrese": [{"fel", "cale"}]}` sau `adrese.json` al exportatorului (`"format": "andaxi-adrese/1"`, cu
     * `url`-ul site-ului: căile lui sunt ale acelui site, deci un `url` cu altă gazdă sau alt port decât `$url` e refuzat).
     *
     * @return list<array{fel: string, cale: string, url: string}>
     */
    public static function dinFisier(string $fisier, string $url, ?string $aleator = null): array
    {
        $date = json_decode((string) @file_get_contents($fisier), true);
        if (!is_array($date) || !is_array($date['adrese'] ?? null)) {
            throw new EroareCaptura('folosire', 'lista adreselor ' . $fisier . ' nu e de forma {"adrese": [{"fel": …, "cale": …}]}');
        }
        if (array_key_exists('format', $date) && $date['format'] !== self::FORMAT) {
            throw new EroareCaptura('folosire', 'lista adreselor ' . $fisier . ': formatul ' . (is_string($date['format']) ? '„' . mb_substr($date['format'], 0, 40) . '”' : '?')
                . ', nu ' . self::FORMAT . ' (al exportatorului) sau fără format');
        }
        if (array_key_exists('url', $date)) {
            $gazda = static function (mixed $u): ?string {
                $p = is_string($u) ? parse_url($u) : false;
                return is_array($p) && isset($p['host']) ? strtolower((string) $p['host']) . ':' . (int) ($p['port'] ?? 0) : null;
            };
            if ($gazda($date['url']) === null || $gazda($date['url']) !== $gazda($url)) {
                throw new EroareCaptura('folosire', 'lista adreselor ' . $fisier . ' e a altui site (' . (is_string($date['url']) ? mb_substr($date['url'], 0, 80) : '?')
                    . '), nu a lui ' . $url . ': căile ei nu sunt ale site-ului capturat');
            }
        }
        $adrese = [];
        foreach ($date['adrese'] as $n => $a) {
            if (!is_array($a) || !in_array($a['fel'] ?? null, self::FELURI, true) || !is_string($a['cale'] ?? null) || !str_starts_with($a['cale'], '/')
                || str_starts_with($a['cale'], '//')) {
                throw new EroareCaptura('folosire', 'lista adreselor, rândul ' . $n . ': {"fel": ' . implode('|', self::FELURI) . ', "cale": "/…"}');
            }
            $adrese[] = ['fel' => $a['fel'], 'cale' => $a['cale']];
        }
        return self::completeaza($adrese, rtrim($url, '/'), $aleator);
    }

    /**
     * @param list<array{fel: string, cale: string, url: string}> $adrese
     * @param list<string> $feluri
     * @return list<array{fel: string, cale: string, url: string}>
     */
    public static function filtreaza(array $adrese, array $feluri): array
    {
        return array_values(array_filter($adrese, static fn (array $a): bool => in_array($a['fel'], $feluri, true)));
    }

    /**
     * @param list<array<string, mixed>> $adrese
     * @return list<array{fel: string, cale: string, url: string}>
     */
    private static function completeaza(array $adrese, string $baza, ?string $aleator): array
    {
        if (preg_match('#^https?://[^/?\#]+$#i', $baza) !== 1) {
            throw new EroareCaptura('folosire', 'adresa site-ului trebuie să fie de forma https://<gazdă>: ' . $baza);
        }
        $aleator ??= bin2hex(random_bytes(5));
        $rez = [];
        $vazute = [];
        foreach ($adrese as $a) {
            $cale = str_replace('{aleator}', $aleator, (string) $a['cale']);
            $url = $a['fel'] === 'oembed'
                ? $baza . '/wp-json/oembed/1.0/embed?url=' . rawurlencode($baza . $cale)
                : $baza . $cale;
            if (isset($vazute[$url])) {
                continue;
            }
            $vazute[$url] = true;
            $rez[] = ['fel' => (string) $a['fel'], 'cale' => $cale, 'url' => $url] + (isset($a['wp_id']) ? ['wp_id' => (int) $a['wp_id']] : [])
                + (isset($a['spre']) ? ['spre' => (string) $a['spre']] : []);
        }
        return $rez;
    }
}

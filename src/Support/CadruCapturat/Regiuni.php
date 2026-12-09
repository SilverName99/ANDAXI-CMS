<?php

declare(strict_types=1);

namespace App\Support\CadruCapturat;

use App\Support\HtmlCapturat\SchemaDivi4;
use App\Support\ImportWordPress\Captura\Normalizare;
use App\Support\Paths;

/**
 * Regiunile dinamice ale documentelor capturate (pista A a mutării unui site WooCommerce; docs/MAGAZIN-WC.md, docs/DEPLOY.md,
 * „Regiunile dinamice”): un nod marcat al documentului capturat al cărui interior (sau valoarea unui atribut) îl randează codul
 * nostru, în markupul site-ului, ca foaia capturată să-l stilizeze. Un singur mecanism pentru coș, checkout, cont, listele de
 * articole, calendar.
 *
 *  - **Regulile** stau în pachet (`import-wordpress.json` → `regiuni`, valideazaReguli): documentul, selectorul (gramatica închisă
 *    SchemaDivi4::selectorSigur), randatorul (lista închisă CATALOG), modul (`interior` sau `atribut`, cu atributul din
 *    SchemaDivi4::REGIUNI_ATRIBUTE). Tot acolo, locurile jetoanelor `{{ax:clase_body}}` (clasele corpului) și `{{ax:titlu}}`.
 *  - **Importul** (Divi4Taiere) pune în locul regiunii jetonul `{{ax:regiune:<id>:<n>}}`, printr-o editare Html5\Editare (contextul
 *    arborelui verificat), iar octeții capturați rămân în `regiuni_capturate` (nucleu/0072), cu starea pe care o arată captura.
 *  - **Dovada** (dovada(), la import și în G-regiuni): randatorul, cu starea capturii, dă exact octeții capturați după normalizarea
 *    declarată (Captura\Normalizare plus normalizările randatorului, alese din lista închisă NORMALIZARI); altfel NU, cu primul octet
 *    diferit. Un randator încă neconstruit (pista lui nu e gata) nu are dovadă: importul unui document cu regiunea lui e NU.
 *  - **Randarea** (CadruCapturat): la o cerere, jetonul primește ieșirea randatorului (randeaza()), pusă în pagină fără să mai treacă
 *    prin jetoane; la P1, la previzualizare și la verificarea salvării, octeții capturați (nimic nu se randează din date).
 *  - **Cache-ul** (CATALOG → `cache`): `pagina` (documentul poate sta în cache; randatorul nu citește sesiunea) sau `sesiune`
 *    (documentul cu o asemenea regiune pleacă `Cache-Control: no-store, private`, deci nu intră în cache-ul de pagini).
 *
 * Randatorii de probă ai uneltelor (`proba:*`, inregistreazaProba) există doar cu constanta ANDAXI_DEV_REGIUNI_PROBA, pe care o
 * definesc doar uneltele de dezvoltare (tools/dev/lib/router-regiuni.php, tools/dev/test-regiuni.php); pe un server ea nu există.
 */
final class Regiuni
{
    /**
     * Randatorii știuți (lista închisă): id → `cache` (`pagina` | `sesiune`), `moduri` (`interior`, `atribut`), `atribute` (pentru
     * modul `atribut`), pista care îl construiește și clasa lui (`clasa`, o implementare Randator, în spațiul de nume al pistei,
     * docs/MAGAZIN-WC.md). Un id care nu e aici e refuzat la validare și la import. Un randator e „construit” când clasa lui există
     * (și implementează Randator): pista lui adaugă doar clasa (și dovada ei în poarta ei), fără să schimbe lista; până atunci un
     * document cu regiunea lui nu se poate importa (dovada e NU). O clasă poate servi mai multe id-uri (ContextRegiune::regiune) și
     * ambele moduri ale unui id (ContextRegiune::mod).
     *
     * @var array<string, array{cache: string, moduri: list<string>, atribute?: list<string>, pista: string, clasa: class-string}>
     */
    public const CATALOG = [
        // Produsul și magazinul (pista G): formularul de adăugare în coș (cu data, pista K), JSON-LD-ul produsului, lista magazinului.
        'wc:adauga_in_cos' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'G', 'clasa' => \App\Support\MagazinWc\RandareProdus::class],
        'wc:jsonld_produs' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'G', 'clasa' => \App\Support\MagazinWc\RandareProdus::class],
        'wc:magazin_lista' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'G', 'clasa' => \App\Support\MagazinWc\RandareProdus::class],
        // Coșul (pista G). Modulele produselor și totalurilor își schimbă și clasa când coșul e gol (`et_pb_wc_cart_empty`): regiunea
        // lor are și modul `atribut`, pe `class`, lângă interior (specificația markupului WooCommerce, starea coșului gol).
        'wc:cos_notificari' => ['cache' => 'sesiune', 'moduri' => ['interior'], 'pista' => 'G', 'clasa' => \App\Support\MagazinWc\RandareCos::class],
        'wc:cos_produse' => ['cache' => 'sesiune', 'moduri' => ['interior', 'atribut'], 'atribute' => ['class'], 'pista' => 'G',
            'clasa' => \App\Support\MagazinWc\RandareCos::class],
        'wc:cos_totaluri' => ['cache' => 'sesiune', 'moduri' => ['interior', 'atribut'], 'atribute' => ['class'], 'pista' => 'G',
            'clasa' => \App\Support\MagazinWc\RandareCos::class],
        'wc:cos_gol' => ['cache' => 'sesiune', 'moduri' => ['interior'], 'pista' => 'G', 'clasa' => \App\Support\MagazinWc\RandareCos::class],
        // Contul (pista L): conținutul paginii capturate a contului devine pagina cerută (finalizarea comenzii, comanda primită, plata
        // unei comenzi, intrarea în cont, contul), în forma paginilor CMS-ului, între antetul și subsolul capturate (RandareCont).
        'wc:cont' => ['cache' => 'sesiune', 'moduri' => ['interior'], 'pista' => 'L', 'clasa' => \App\Support\MagazinWc\RandareCont::class],
        // Calendarul evenimentelor (pista K): evenimentele în `data-events`, categoriile filtrului.
        'wcpc:evenimente' => ['cache' => 'pagina', 'moduri' => ['atribut'], 'atribute' => ['data-events'], 'pista' => 'K',
            'clasa' => \App\Support\DateEvenimente\RandareCalendar::class],
        'wcpc:categorii' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'K', 'clasa' => \App\Support\DateEvenimente\RandareCalendar::class],
        // Pagina abonamentului MailPoet (pista E): gestionarea abonării, confirmarea, dezabonarea (după tokenul din adresă).
        'mailpoet:pagina' => ['cache' => 'sesiune', 'moduri' => ['interior'], 'pista' => 'E', 'clasa' => \App\Support\MailPoetCompat\RandarePagina::class],
        // Articolele, listele de articole și căutarea (pista B).
        'articol:titlu' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'B', 'clasa' => \App\Support\BlogCapturat\RandareArticol::class],
        'articol:imagine' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'B', 'clasa' => \App\Support\BlogCapturat\RandareArticol::class],
        'articol:meta' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'B', 'clasa' => \App\Support\BlogCapturat\RandareArticol::class],
        'articol:continut' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'B', 'clasa' => \App\Support\BlogCapturat\RandareArticol::class],
        'blog:lista' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'B', 'clasa' => \App\Support\BlogCapturat\RandareLista::class],
        // Legăturile categoriilor de deasupra listelor (un script al temei le cerea din /wp-json/, care nu mai există).
        'blog:categorii' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'B', 'clasa' => \App\Support\BlogCapturat\RandareLista::class],
        // Numele categoriei pe arhiva ei (un modul de text al temei; regula e privată, după tema site-ului).
        'categorie:nume' => ['cache' => 'pagina', 'moduri' => ['interior'], 'pista' => 'B', 'clasa' => \App\Support\BlogCapturat\RandareLista::class],
        // Rezultatele căutării: pe cerere, niciodată în cache (ca CautareCapturata).
        'cautare:rezultate' => ['cache' => 'sesiune', 'moduri' => ['interior'], 'pista' => 'B', 'clasa' => \App\Support\BlogCapturat\RandareCautare::class],
    ];

    /** Jetoanele documentului pe care le pot pune regulile (`{{ax:clase_body}}`, `{{ax:titlu}}`). */
    public const JETOANE = ['clase_body', 'titlu'];

    /** Modurile unei regiuni. */
    public const MODURI = ['interior', 'atribut'];

    /**
     * Documentele-șablon (paginile capturate cu `tip` = `sablon_*`): articolul, categoria, căutarea (pista B) și comanda primită (rezervat
     * de pista A; pista L nu-l folosește: comanda primită e o pagină nouă în cadrul contului, RandareCont).
     */
    public const SABLOANE = ['sablon:articol', 'sablon:categorie', 'sablon:cautare', 'sablon:comanda'];

    /** Cheile unei reguli. */
    public const CHEI_REGULA = ['document', 'selector', 'regiune', 'mod', 'atribut', 'jeton'];

    /** Cel mult atâtea reguli într-un pachet. */
    public const MAX_REGULI = 200;

    /** Forma id-ului unui randator (`<familie>:<nume>`) și a jetonului unei regiuni (`regiune:<id>:<n>`). */
    public const RE_ID = '/^[a-z]{2,12}:[a-z_]{2,40}$/D';
    public const RE_JETON = '/^regiune:([a-z]{2,12}:[a-z_]{2,40}):(\d{1,3})$/D';

    /** Randatorii de probă ai uneltelor de dezvoltare. @var array<string, array{cache: string, moduri: list<string>, atribute: list<string>, randator: Randator}> */
    private static array $proba = [];

    private static bool $probaIncarcata = false;

    // ───────────────────────────────────────────────────────────
    // Catalogul
    // ───────────────────────────────────────────────────────────

    /** Declarația unui randator (CATALOG sau, în unelte, o probă), sau null. @return array{cache: string, moduri: list<string>, atribute: list<string>, pista: string}|null */
    public static function declaratie(string $id): ?array
    {
        if (isset(self::CATALOG[$id])) {
            $d = self::CATALOG[$id];
            return ['cache' => $d['cache'], 'moduri' => $d['moduri'], 'atribute' => $d['atribute'] ?? [], 'pista' => $d['pista']];
        }
        self::incarcaProba();
        if (isset(self::$proba[$id])) {
            return ['cache' => self::$proba[$id]['cache'], 'moduri' => self::$proba[$id]['moduri'], 'atribute' => self::$proba[$id]['atribute'], 'pista' => 'proba'];
        }
        return null;
    }

    /**
     * Randatorul construit al unui id, sau null (necunoscut ori încă neconstruit: clasa lui din CATALOG nu există încă sau nu
     * implementează Randator).
     */
    public static function randator(string $id): ?Randator
    {
        if (isset(self::CATALOG[$id])) {
            $clasa = self::CATALOG[$id]['clasa'];
            return class_exists($clasa) && is_subclass_of($clasa, Randator::class) ? new $clasa() : null;
        }
        self::incarcaProba();
        return isset(self::$proba[$id]) ? self::$proba[$id]['randator'] : null;
    }

    /** `pagina` sau `sesiune` (un id necunoscut: `sesiune`, ca la îndoială documentul să nu intre în cache). */
    public static function cache(string $id): string
    {
        return self::declaratie($id)['cache'] ?? 'sesiune';
    }

    /**
     * Un randator de probă, pentru uneltele de dezvoltare (G-regiuni): doar cu constanta ANDAXI_DEV_REGIUNI_PROBA (definită doar de
     * tools/dev), doar în linia de comandă sau în serverul `php -S`, doar cu un id `proba:*`.
     *
     * @param list<string> $moduri
     * @param list<string> $atribute
     */
    public static function inregistreazaProba(string $id, string $cache, array $moduri, array $atribute, Randator $r): void
    {
        if (!defined('ANDAXI_DEV_REGIUNI_PROBA') || !in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !str_starts_with($id, 'proba:')
            || preg_match(self::RE_ID, $id) !== 1 || !in_array($cache, ['pagina', 'sesiune'], true)) {
            throw new \LogicException('un randator de probă se înregistrează doar din uneltele de dezvoltare, cu un id proba:*');
        }
        self::$proba[$id] = ['cache' => $cache, 'moduri' => $moduri, 'atribute' => $atribute, 'randator' => $r];
    }

    /** Fișierul randatorilor de probă (constanta uneltelor), încărcat o dată, doar de sub tools/dev/. */
    private static function incarcaProba(): void
    {
        if (self::$probaIncarcata || !defined('ANDAXI_DEV_REGIUNI_PROBA')) {
            return;
        }
        self::$probaIncarcata = true;
        $fisier = realpath((string) constant('ANDAXI_DEV_REGIUNI_PROBA'));
        $unelte = realpath(Paths::radacina() . '/tools/dev');
        if (in_array(PHP_SAPI, ['cli', 'cli-server'], true) && $fisier !== false && $unelte !== false && str_starts_with($fisier, $unelte . '/')) {
            require_once $fisier;
        }
    }

    // ───────────────────────────────────────────────────────────
    // Regulile pachetului
    // ───────────────────────────────────────────────────────────

    /**
     * Problemele regulilor `regiuni` (gol = bune): o listă de cel mult MAX_REGULI obiecte, fiecare cu doar CHEI_REGULA:
     *  - `{"document", "selector", "regiune", "mod"?: "interior" | "atribut", "atribut"?}`: o regiune; randatorul din CATALOG, modul
     *    printre modurile lui, atributul (doar la `atribut`) printre atributele lui și în SchemaDivi4::REGIUNI_ATRIBUTE;
     *  - `{"document", "jeton": "clase_body"}`: clasele corpului; `{"document", "selector", "jeton": "titlu"}`: titlul (interiorul unui
     *    element doar cu text).
     * `document`: calea unui document capturat („/…/”), „404”, „produs:*” (toate paginile de produs capturate), „articol:*” (toate
     * articolele importate, pista B), „categorie:*” (toate arhivele capturate ale categoriilor articolelor, `/category/…/`, pista B)
     * sau un șablon
     * (SABLOANE). `selector`: gramatica închisă SchemaDivi4::selectorSigur (taguri, #id, .clasă, spații și „>”). Aceeași regulă de
     * două ori e o greșeală.
     *
     * @return list<string>
     */
    public static function valideazaReguli(mixed $reguli): array
    {
        if (!is_array($reguli) || ($reguli !== [] && !array_is_list($reguli))) {
            return ['regiuni: o listă de reguli {"document", "selector", "regiune", "mod"} sau {"document", "jeton"}'];
        }
        if (count($reguli) > self::MAX_REGULI) {
            return ['regiuni: cel mult ' . self::MAX_REGULI . ' reguli'];
        }
        $p = [];
        $vazute = [];
        foreach ($reguli as $i => $r) {
            $et = 'regiuni[' . $i . ']';
            if (!is_array($r) || ($r !== [] && array_is_list($r))) {
                $p[] = $et . ': un obiect';
                continue;
            }
            foreach (array_keys($r) as $k) {
                if (!in_array((string) $k, self::CHEI_REGULA, true)) {
                    $p[] = $et . ': cheie necunoscută „' . mb_substr((string) $k, 0, 40) . '” (sunt: ' . implode(', ', self::CHEI_REGULA) . ')';
                }
            }
            $doc = $r['document'] ?? null;
            if (!is_string($doc) || !self::documentValid($doc)) {
                $p[] = $et . ': document = calea unui document („/…/”), „404”, „produs:*”, „articol:*”, „categorie:*” sau ' . implode(', ', self::SABLOANE);
            }
            $selector = $r['selector'] ?? null;
            if (array_key_exists('selector', $r) && (!is_string($selector) || !SchemaDivi4::selectorSigur($selector))) {
                $p[] = $et . ': selector nepermis (doar taguri, #id, .clasă, spații și „>”; cel mult ' . SchemaDivi4::STRUCTURA_MAX_LUNGIME . ' de octeți)'
                    . (is_string($selector) ? ': „' . mb_substr($selector, 0, 60) . '”' : '');
            }
            if (array_key_exists('jeton', $r)) {
                $jeton = $r['jeton'];
                if (!in_array($jeton, self::JETOANE, true)) {
                    $p[] = $et . ': jeton = ' . implode(' sau ', self::JETOANE);
                } elseif (array_key_exists('regiune', $r) || array_key_exists('mod', $r) || array_key_exists('atribut', $r)) {
                    $p[] = $et . ': o regulă a unui jeton nu are regiune, mod sau atribut';
                } elseif ($jeton === 'clase_body' && array_key_exists('selector', $r)) {
                    $p[] = $et . ': jetonul clase_body e pe <body>, fără selector';
                } elseif ($jeton === 'titlu' && !array_key_exists('selector', $r)) {
                    $p[] = $et . ': jetonul titlu cere selectorul elementului';
                }
                $cheie = (string) json_encode([$doc, $jeton, $jeton === 'titlu' ? $selector : null]);
            } else {
                $id = $r['regiune'] ?? null;
                $decl = is_string($id) ? self::declaratie($id) : null;
                $mod = $r['mod'] ?? 'interior';
                if (!is_string($id) || preg_match(self::RE_ID, $id) !== 1 || $decl === null) {
                    $p[] = $et . ': randatorul „' . (is_string($id) ? mb_substr($id, 0, 60) : gettype($id)) . '” nu e în lista închisă (Regiuni::CATALOG)';
                }
                if (!array_key_exists('selector', $r)) {
                    $p[] = $et . ': o regiune cere selectorul elementului ei';
                }
                if (!in_array($mod, self::MODURI, true)) {
                    $p[] = $et . ': mod = interior sau atribut';
                } elseif ($decl !== null && !in_array($mod, $decl['moduri'], true)) {
                    $p[] = $et . ': randatorul „' . $id . '” nu are modul „' . $mod . '” (are: ' . implode(', ', $decl['moduri']) . ')';
                }
                $atribut = $r['atribut'] ?? null;
                if ($mod === 'atribut') {
                    if (!is_string($atribut) || !in_array($atribut, SchemaDivi4::REGIUNI_ATRIBUTE, true)
                        || ($decl !== null && !in_array($atribut, $decl['atribute'], true))) {
                        $p[] = $et . ': atributul unei regiuni e unul din ' . implode(', ', SchemaDivi4::REGIUNI_ATRIBUTE) . ', al randatorului ei';
                    }
                } elseif (array_key_exists('atribut', $r)) {
                    $p[] = $et . ': atribut doar cu "mod": "atribut"';
                }
                // Același element poate avea o regiune pe interior și una pe un atribut (coșul: interiorul și clasa modulului).
                $cheie = (string) json_encode([$doc, $selector, $id, $mod, $mod === 'atribut' ? $atribut : null]);
            }
            if (isset($vazute[$cheie])) {
                $p[] = $et . ': aceeași regulă de două ori (regiuni[' . $vazute[$cheie] . '])';
            }
            $vazute[$cheie] ??= $i;
        }
        return $p;
    }

    /**
     * O pagină următoare a unei liste (`<bază>page/<n>/`, n ≥ 2, ca paginarea WordPress): `[bază, n]`, altfel null.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function paginaListei(string $cale): ?array
    {
        if (preg_match('#^(/(?:[^?\#]*/)?)page/([1-9][0-9]{0,5})/$#D', $cale, $m) !== 1 || (int) $m[2] < 2) {
            return null;
        }
        return [$m[1], (int) $m[2]];
    }

    /** Calea arhivei unei categorii de articole WordPress (`/category/<slug>/`, și a unei subcategorii, cu paginile ei `page/<n>/`). */
    public static function caleCategorie(string $cale): bool
    {
        return preg_match('#^/category/(?:[^/?\#]+/)+$#', rawurldecode($cale)) === 1;
    }

    /** O valoare `document` din gramatica regulilor. */
    public static function documentValid(string $doc): bool
    {
        if ($doc === '404' || $doc === 'produs:*' || $doc === 'articol:*' || $doc === 'categorie:*' || in_array($doc, self::SABLOANE, true)) {
            return true;
        }
        return str_starts_with($doc, '/') && !str_starts_with($doc, '//') && strlen($doc) <= 300 && preg_match('/[\s\\\\\x00-\x1F]/', $doc) !== 1
            && !str_contains('/' . rawurldecode($doc) . '/', '/../');
    }

    /**
     * Regulile care se aplică unui document: cele cu documentul lui (calea, comparată decodată), „404”, „produs:*” (tip `produs`),
     * „articol:*” (tip `articol`), „categorie:*” (o arhivă a unei categorii) sau șablonul lui (tip `sablon_articol`, `sablon_categorie`, `sablon_cautare`, `sablon_comanda`).
     *
     * @param list<array<string, mixed>> $reguli validate
     * @return list<array<string, mixed>>
     */
    public static function pentruDocument(array $reguli, string $tip, ?string $cale): array
    {
        $rez = [];
        foreach ($reguli as $r) {
            $doc = (string) ($r['document'] ?? '');
            $da = match (true) {
                $doc === '404' => $tip === '404',
                $doc === 'produs:*' => $tip === 'produs',
                $doc === 'articol:*' => $tip === 'articol',
                $doc === 'categorie:*' => $tip === 'arhiva' && $cale !== null && self::caleCategorie($cale),
                str_starts_with($doc, 'sablon:') => $tip === 'sablon_' . substr($doc, strlen('sablon:')),
                // O regulă a unei liste de articole (`blog:*`) pe calea ei se aplică și paginilor ei următoare capturate (`<cale>page/<n>/`,
                // documente `arhiva`); celelalte reguli, doar documentului de la calea lor.
                default => $cale !== null && in_array($tip, ['pagina', 'arhiva', 'produs', 'articol'], true) && (rawurldecode($doc) === rawurldecode($cale)
                    || ($tip === 'arhiva' && str_starts_with((string) ($r['regiune'] ?? ''), 'blog:') && ($pl = self::paginaListei($cale)) !== null
                        && rawurldecode($doc) === rawurldecode($pl[0]))),
            };
            if ($da) {
                $rez[] = $r;
            }
        }
        return $rez;
    }

    // ───────────────────────────────────────────────────────────
    // Randarea și dovada
    // ───────────────────────────────────────────────────────────

    /**
     * Ieșirea randatorului unei regiuni, la o cerere. Un randator necunoscut sau încă neconstruit e o EroareJeton (cadrul răspunde 500,
     * nicio pagină pe jumătate).
     *
     * Un randator `pagina` nu vede sesiunea (contractul Randator, aplicat aici, nu doar cerut; SEC-A3): cât randează, `$_SESSION` e un
     * tablou gol, desprins de sesiune (modulul sesiunii își păstrează datele, deci nici o închidere a ei nu le pierde), apoi se leagă la
     * loc întocmai (și lipsa lui). Ce ar citi direct din `$_SESSION` e deci nimic, iar o scriere în el, ca și o sesiune pornită sau
     * închisă de el, e o EroareJeton (500): documentul lui poate sta în cache-ul de pagini, unde nimic de-al unui vizitator nu are voie
     * să ajungă.
     *
     * @throws EroareJeton
     */
    public static function randeaza(string $id, ContextRegiune $ctx): string
    {
        $r = self::randator($id);
        if ($r === null) {
            throw new EroareJeton('regiunea „' . $id . '” n-are un randator construit');
        }
        if (self::cache($id) !== 'pagina') {
            return $r->randeaza($ctx);
        }
        $stareInainte = session_status();
        $existaSesiunea = array_key_exists('_SESSION', $GLOBALS);
        if ($existaSesiunea) {
            $legatura = &$_SESSION; // aceeași referință pe care o ține modulul sesiunii, când sesiunea e pornită
        }
        unset($_SESSION);
        $_SESSION = [];
        try {
            $iesire = $r->randeaza($ctx);
            $scris = $_SESSION !== [];
            $schimbata = session_status() !== $stareInainte;
        } finally {
            unset($_SESSION);
            if ($existaSesiunea) {
                $_SESSION = &$legatura;
            }
        }
        if ($scris || $schimbata) {
            throw new EroareJeton('regiunea „' . $id . '” are cache „pagina”, dar ' . ($schimbata ? 'a pornit sau a închis sesiunea' : 'a scris în sesiune'));
        }
        return $iesire;
    }

    /**
     * Normalizările dovezii (lista închisă, §13 din specificația markupului WooCommerce): ce diferă între două randări ale aceleiași
     * stări, sau ce există doar pe live. Un randator își alege doar dintre ele (Randator::normalizari); orice altceva e NU.
     *  - `quantity_uniqid`: id-urile `quantity_<13 hexa>` (uniqid) din `for=` și `id=`, ca `quantity_X`;
     *  - `nonce:<nume>`: nonce-ul WordPress (10 hexa) al câmpului `<nume>` (valoarea unui `<input name="<nume>">`, parametrul `<nume>=`
     *    al unei adrese), ca `{{nonce}}`; niciodată un hexa oarecare (cheile coșului și sumele sunt tot hexa);
     *  - `cheie_cos`: cheile rândurilor coșului WooCommerce (32 hexa) din `cart[…]`, `data-cart-item-key`, `remove_item=`, `undo_item=`
     *    și `fcwc-qty-…`, ca `{{cheie}}`;
     *  - `recaptcha`: blocul reCAPTCHA al formularului de logare (câmpul `g-recaptcha-response` și scripturile lui), scos (decizia D1);
     *  - `atribuire_comanda`: `<wc-order-attribution-inputs></wc-order-attribution-inputs>`, scos (atribuirea comenzii nu se portează);
     *  - `gestionare_mailpoet`: diferența declarată VC-MP-03 a formularului de administrare MailPoet
     *    (`<form class="mailpoet-manage-subscription" method="post" action="…" novalidate>`), doar în cele două forme întregi ale ei:
     *    a lui MailPoet (acțiunea `/wp-admin/admin-post.php`, adresa proprie făcută relativă de Captura\Normalizare, fără `_ax`) și a
     *    noastră (acțiunea = adresa de administrare a paginii, `…mailpoet_router&amp;endpoint=subscription&amp;action=manage&amp;data=…`,
     *    și câmpul `<input type="hidden" name="_ax" value="<10 hexa>" />` imediat după câmpul `token`): acțiunea devine
     *    `{{actiune_gestionare}}`, iar câmpul `_ax` se scoate. Câmpurile ascunse dintre ele rămân octet cu octet; o formă amestecată
     *    (acțiunea MailPoet cu `_ax`, a noastră fără), altă acțiune, alt atribut al formularului sau alt câmp rămân neatinse (NU).
     */
    public const NORMALIZARI = ['quantity_uniqid', 'nonce:*', 'cheie_cos', 'recaptcha', 'atribuire_comanda', 'gestionare_mailpoet'];

    /** Formularul de administrare MailPoet (normalizarea `gestionare_mailpoet`): începutul, acțiunea, câmpurile ascunse până la `token`, `_ax`. */
    private const GESTIONARE_MAILPOET = '#(?<inceput><form class="mailpoet-manage-subscription" method="post" action=")'
        . '(?<actiune>/wp-admin/admin-post\.php|/[^"?\#\s<>]*\?(?:[^"\#\s<>]*&amp;)?mailpoet_router&amp;endpoint=subscription&amp;action=manage&amp;data=[A-Za-z0-9+/]*)'
        . '(?<campuri>" novalidate>(?:\n  <input type="hidden" name="[^"<>]*" value="[^"<>]*" ?/>)*?\n  <input type="hidden" name="token" value="[^"<>]*" />)'
        . '(?<ax>\n  <input type="hidden" name="_ax" value="[0-9a-f]{10}" />)?#';

    /** Normalizările declarate, valide? null = da; altfel motivul. @param mixed $normalizari */
    public static function normalizariGresite(mixed $normalizari): ?string
    {
        if (!is_array($normalizari) || !array_is_list($normalizari)) {
            return 'normalizările nu sunt o listă';
        }
        foreach ($normalizari as $n) {
            if (!is_string($n) || (!in_array($n, self::NORMALIZARI, true) && preg_match('/^nonce:[A-Za-z0-9_-]{1,64}$/D', $n) !== 1) || $n === 'nonce:*') {
                return 'normalizarea „' . (is_string($n) ? mb_substr($n, 0, 60) : gettype($n)) . '” nu e în lista închisă (' . implode(', ', self::NORMALIZARI) . ')';
            }
        }
        return null;
    }

    /** Aplică normalizările (deja validate) pe un text. @param list<string> $normalizari */
    public static function normalizeaza(array $normalizari, string $html): string
    {
        foreach ($normalizari as $n) {
            if ($n === 'quantity_uniqid') {
                $html = (string) preg_replace('/\bquantity_[0-9a-f]{13}\b/', 'quantity_X', $html);
            } elseif ($n === 'cheie_cos') {
                $html = (string) preg_replace('/(cart\[|data-cart-item-key="|[?&;]remove_item=|[?&;]undo_item=|fcwc-qty-)[0-9a-f]{32}/', '${1}{{cheie}}', $html);
            } elseif ($n === 'recaptcha') {
                $html = (string) preg_replace('/<input type="hidden" name="g-recaptcha-response"[^<>]*>\s*(?:<script\b[^>]*>.*?<\/script>\s*)*/s', '', $html);
            } elseif ($n === 'atribuire_comanda') {
                $html = str_replace('<wc-order-attribution-inputs></wc-order-attribution-inputs>', '', $html);
            } elseif ($n === 'gestionare_mailpoet') {
                // Doar perechile întregi: acțiunea MailPoet fără `_ax` sau acțiunea noastră cu `_ax`; o formă amestecată rămâne cum e.
                $html = (string) preg_replace_callback(self::GESTIONARE_MAILPOET, static fn (array $m): string
                    => ($m['actiune'] === '/wp-admin/admin-post.php') === (($m['ax'] ?? '') === '')
                        ? $m['inceput'] . '{{actiune_gestionare}}' . $m['campuri'] : $m[0], $html);
            } elseif (str_starts_with($n, 'nonce:')) {
                $q = preg_quote(substr($n, 6), '/');
                $html = (string) preg_replace('/(<input\b[^<>]*\bname="' . $q . '"[^<>]*\bvalue=")[0-9a-f]{10}"/', '${1}{{nonce}}"', $html);
                $html = (string) preg_replace('/(<input\b[^<>]*\bvalue=")[0-9a-f]{10}("[^<>]*\bname="' . $q . '")/', '${1}{{nonce}}${2}', $html);
                $html = (string) preg_replace('/((?:[?&]|&amp;|&#038;)' . $q . '=)[0-9a-f]{10}\b/', '${1}{{nonce}}', $html);
            }
        }
        return $html;
    }

    /**
     * Dovada unei regiuni (la import și în teste): randatorul, cu starea capturii, dă octeții capturați după normalizarea declarată
     * (Captura\Normalizare, apoi normalizările randatorului din NORMALIZARI, pe ambele părți). null = dovedită; altfel motivul (NU), cu
     * primul octet diferit. `$iesire` primește ieșirea randatorului (o singură randare: clasele corpului și titlul cerute de ea
     * rămân în contextul comun al documentului, ScriereCapturata::dovadaRegiuni).
     */
    public static function dovada(string $id, string $capturat, ContextRegiune $ctx, Normalizare $norm, ?string &$iesire = null): ?string
    {
        $r = self::randator($id);
        if ($r === null) {
            return self::declaratie($id) === null ? 'randatorul „' . $id . '” nu e în lista închisă'
                : 'randatorul „' . $id . '” nu e încă construit (pista ' . (self::declaratie($id)['pista'] ?? '?') . '): regiunea nu se poate dovedi';
        }
        $normalizari = $r->normalizari();
        if (($gresit = self::normalizariGresite($normalizari)) !== null) {
            return 'randatorul „' . $id . '”: ' . $gresit;
        }
        try {
            $iesire = self::randeaza($id, $ctx);
        } catch (\Throwable $e) {
            return 'randatorul „' . $id . '” a aruncat ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200);
        }
        $a = self::normalizeaza($normalizari, $norm->document($capturat));
        $b = self::normalizeaza($normalizari, $norm->document($iesire));
        $dif = Normalizare::primaDiferenta($a, $b);
        if ($dif === null) {
            return null;
        }
        return 'ieșirea randatorului „' . $id . '” diferă de captură, prima diferență la octetul ' . $dif['octet'] . ' (captura: „' . $dif['a']
            . '”; randat: „' . $dif['b'] . '”)';
    }

    /**
     * O ieșire pentru modul `atribut` se poate pune între ghilimelele atributului? (fără ghilimele, fără `<` și `>`, fiecare `&` o
     * referință de caracter).
     */
    public static function valoareAtributSigura(string $v): bool
    {
        return preg_match('/["\'<>]/', $v) !== 1 && preg_match('/&(?![A-Za-z][A-Za-z0-9]{1,31};|#[0-9]{1,7};|#[xX][0-9A-Fa-f]{1,6};)/', $v) !== 1;
    }

    // ───────────────────────────────────────────────────────────
    // Scăparea datelor (pentru randatori)
    // ───────────────────────────────────────────────────────────
    //
    // Ieșirea unui randator nu mai trece prin jetoane (CadruCapturat::randeaza o pune între bucățile deja rezolvate), deci un `{`
    // din date nu trebuie scăpat: rămâne text, iar octeții pot fi exact ai site-ului capturat. Randatorul care trebuie să dea exact
    // octeții WordPress își alege forma (de exemplu esc_attr nu codează din nou entitățile).

    /** Text în HTML (ca esc_html, cu `'` ca `&#039;`; entitățile din text se codează din nou). */
    public static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
    }

    /**
     * Date în interiorul unui `<script type="application/ld+json">` (singurul element cu text brut în care poate sta o regiune,
     * SEC-A5): JSON cu `<`, `>`, `&`, `'` și `"` din șiruri codate (`\u003C`…), deci niciun `</script>` și niciun `<!--` din date nu
     * închide elementul. Cadrul refuză oricum (500) o ieșire cu `<` într-un `<script>` (CadruCapturat::randeaza).
     */
    public static function jsonScript(mixed $date): string
    {
        return (string) json_encode($date, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Valoarea unui atribut între ghilimele (ca esc_attr). */
    public static function attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
    }

    /** Un JSON de pus într-un atribut între ghilimele (ca esc_attr(wp_json_encode(…)): fără flaguri, ca wp_json_encode). */
    public static function jsonAttr(mixed $valoare, int $flaguri = 0): string
    {
        return self::attr((string) json_encode($valoare, $flaguri | JSON_THROW_ON_ERROR));
    }

    /**
     * Un JSON de pus într-un atribut între ghilimele, exact ca `esc_attr( wp_json_encode( … ) )` al WordPress (pista K, `data-events`
     * al calendarului): `esc_attr` nu codează din nou o referință de caracter deja în text (`&#038;`, `&#8211;` din titlurile trecute
     * prin wptexturize rămân așa), doar un `&` liber devine `&amp;`; ghilimelele devin `&quot;`, apostroful `&#039;`, `<` și `>` ca
     * `&lt;` și `&gt;`. JSON-ul e cel implicit (`\/`, `\uXXXX`), ca wp_json_encode fără flaguri. Ieșirea trece de valoareAtributSigura.
     */
    public static function jsonAttrWp(mixed $valoare): string
    {
        return htmlspecialchars((string) json_encode($valoare, JSON_THROW_ON_ERROR), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8', false);
    }
}

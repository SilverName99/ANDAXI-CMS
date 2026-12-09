<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress;

use App\Support\HtmlCapturat;
use App\Support\HtmlCapturat\ContextCapturat;
use App\Support\ImportWordPress\Continut\Divi4Taiere;
use App\Support\ImportWordPress\Continut\RezultatDialect;
use App\Support\ImportWordPress\Continut\Taiere;
use App\Support\Slug;

/**
 * Ce ar face importul, fără să scrie nimic: paginile (adresa veche, calea nouă, conținutul convertit, SEO-ul), ce nu se
 * importă și de ce, redirecționările, setările, meniul, fișierele de copiat; plus problemele (NU: importul nu pornește)
 * și avertismentele (ATENȚIE: doar spuse). Același plan îl arată `--plan` și îl aplică `--aplica` (Importator).
 *
 * Regulile pachetului (`import-wordpress.json`, ImportWordPress::REGULI) spun pentru fiecare pagină dacă se importă,
 * cu ce slug și unde duce adresa ei veche dacă nu se importă.
 */
final class Plan
{
    /** @var list<array<string, mixed>> */
    public array $pagini = [];
    /** @var list<array<string, mixed>> */
    public array $neimportate = [];
    /**
     * Articolele blogului (pista B, doar pe drumul capturat): ce intră în `blog_posts` (titlul, slug-ul, rezumatul, data, categoriile,
     * etichetele, poza principală, SEO-ul) și documentul capturat al paginii lor (`articol:<wp_id>`), al cărui conținut (interiorul
     * regiunii `articol:continut`) e conținutul articolului, editabil apoi în panou (ScriereBlog).
     *
     * @var list<array<string, mixed>>
     */
    public array $articole = [];

    /**
     * Setările listelor de articole (pista B2; BlogCapturat\Liste: `pe_pagina`, `rezumat`), deduse din listele capturate; [] fără
     * liste în import.
     *
     * @var array<string, int>
     */
    public array $blogListe = [];

    /**
     * Forma fluxului RSS al blogului (pista B3; BlogCapturat\Flux, setarea `blog_flux`), din fluxul capturat, dovedită; null fără flux
     * capturat (setarea rămâne cum e).
     *
     * @var array<string, mixed>|null
     */
    public ?array $blogFlux = null;

    /** Sitemap-urile vii ale blogului (pista B5, BlogCapturat\Harta; setarea `blog_harta`), dovedite din captură, sau null. */
    public ?array $blogHarta = null;

    /** Fluxul capturat (octeții lui), pentru dovada de la scriere (Importator); null fără flux dovedit. */
    public ?string $blogFluxCapturat = null;
    /** Importul acesta aduce blogul (pista B: drumul capturat, fără --fara-articole): articolele dispărute din WordPress se scot din publicare. */
    public bool $blogImportat = false;
    /** @var list<array{din: string, spre: ?string, cod: int, nota: string, prefix: bool}> */
    public array $redirecturi = [];
    /** @var array<string, string> */
    public array $setari = [];
    /** @var list<array<string, mixed>> elementele meniului principal, cu copiii lor */
    public array $meniu = [];
    /** @var array<string, string> antetul, meniul și subsolul (setările design_*), dacă le face convertorul */
    public array $design = [];
    /** @var array<int, array<string, mixed>> atașamentele site-ului (Inventar::$atasamente), pentru Galerie */
    public array $atasamente = [];
    /** @var array<string, mixed> Media::lista */
    public array $media = ['fisiere' => [], 'lipsa' => [], 'sarite' => [], 'octeti' => 0];
    /** @var list<string> */
    public array $probleme = [];
    /** @var list<string> */
    public array $avertismente = [];
    /** @var list<string> */
    public array $info = [];
    /** @var list<array{wp_id: int, tip: string, slug_wp: string, cale: string, stare: string, ordine: int, fisier: string}> harta WordPress (HartaWp) */
    public array $hartaWp = [];
    /** Drumul capturat (Context::capturat): antetul, meniul și subsolul nu se scriu în setările design_*. */
    public bool $capturat = false;
    /**
     * Partea capturată (drumul capturat, pasul 5a): documentele tăiate (paginile, 404-ul, cardurile embed, arhivele), fragmentele,
     * răspunsurile înghețate, formularele, galeriile. O scrie ScriereCapturata, în tranzacția importului; null pe drumul necapturat.
     */
    public ?PlanCapturat $capturata = null;
    /** Partea `newsletter` a unui site cu MailPoet (pista E: MailPoet\PlanMailPoet), sau null (fără MailPoet sau cu --fara-newsletter). */
    public ?MailPoet\PlanMailPoet $newsletter = null;
    /** Partea `magazin` a unui site cu WooCommerce (pista D: WooCommerce\PlanWooCommerce), sau null (fără WooCommerce sau cu --fara-magazin). */
    public ?WooCommerce\PlanWooCommerce $magazin = null;
    /**
     * Rândurile editate de om de la importul de dinainte (corectura 1.9, Amprente::conflicte): la --aplica refuzate fără
     * --suprascrie. Le pune scripts/importa-wordpress.php, din baza site-ului.
     *
     * @var list<array{fel: string, cheie: string, motiv: string}>
     */
    public array $conflicte = [];

    /**
     * Resturile tehnice WordPress: 410, ca Google să le uite (corectura 1.4). Nu și arborii copiați (`/wp-content/`,
     * `/wp-includes/`): fișierele lor le servește serverul web înaintea PHP-ului (deploy/stub/.htaccess), iar unul care
     * lipsește răspunde 404, ca pe site-ul live.
     */
    public const RESTURI_WORDPRESS = [
        ['/wp-admin/', 'panoul vechi de administrare WordPress', true],
        ['/wp-json/', 'API-ul WordPress', true],
        ['/wp-login.php', 'logarea WordPress', false],
        ['/xmlrpc.php', 'XML-RPC WordPress', false],
        ['/readme.html', 'fișierul readme al WordPress', false],
    ];

    /** Arborii copiați în docroot-ul nou (fișierele lor nu primesc niciodată 410). */
    public const ARBORI_COPIATI = ['/wp-content/', '/wp-includes/'];

    /**
     * Lista albă a endpointurilor compatibile (corectura 1.4): adrese WordPress pe care paginile capturate le cer și pe
     * care le servește codul nostru, deci nu primesc 410. După pluginul activ pe site; CF7 vine la pasul 17.
     *
     * @var array<string, list<array{metoda: string, cale: string, actiune?: string}>>
     */
    public const COMPATIBILE = [
        'divi-gallery-extended' => [['metoda' => 'POST', 'cale' => '/wp-admin/admin-ajax.php', 'actiune' => 'dge_get_images']],
        'complianz-gdpr' => [['metoda' => 'GET', 'cale' => '/wp-json/complianz/v1/manage_consent_html']],
        'complianz-gdpr-premium' => [['metoda' => 'GET', 'cale' => '/wp-json/complianz/v1/manage_consent_html']],
    ];

    /** Endpointurile WordPress ale drumului capturat (pasul 9a): oEmbed, servit din răspunsurile înghețate. */
    public const COMPATIBILE_CAPTURAT = [['metoda' => 'GET', 'cale' => '/wp-json/oembed/1.0/embed']];

    /**
     * @param array{fara?: list<string>, planificate?: list<string>} $optiuni fara: părțile pe care proprietarul a ales să nu le importe (magazin,
     *        newsletter, articole); planificate: părțile pe care le planifică alt planificator (ImportWordPress::planifica: `newsletter`, cu
     *        MailPoet\PlanMailPoet), deci fără NU-ul „nu e făcut încă” de aici
     */
    public static function fa(Inventar $i, Context $ctx, array $optiuni = []): self
    {
        $p = new self();
        $p->atasamente = $i->atasamente;
        $p->hartaWp = $i->harta;
        $p->capturat = $ctx->capturat();
        $fara = array_values(array_unique((array) ($optiuni['fara'] ?? [])));
        $p->verificaSite($i, $ctx, $fara, array_values(array_unique((array) ($optiuni['planificate'] ?? []))));
        $p->planificaPagini($i, $ctx);
        $p->planificaArticole($i, $ctx, $fara);
        $p->planificaResturi($i, $ctx);
        $p->convertestePagini($i, $ctx);
        $p->planificaMeniu($i, $ctx);
        if ($ctx->capturat()) {
            // Corectura 1.6: antetul și subsolul sunt fragmente capturate; meniul WordPress rămâne doar ca date (slotul de meniu).
            $p->info[] = 'drumul capturat: antetul, meniul și subsolul vin din captură (fragmentele, pasul 5); meniul WordPress rămâne doar ca date';
        } else {
            $p->planificaDesign($ctx);
        }
        $p->planificaSetari($i, $ctx);
        $p->media = Media::lista($i, $ctx->dosarUploads, $ctx->fisierePomenite());
        $p->verificaMedia($i);
        return $p;
    }

    /**
     * @param list<string> $fara
     * @param list<string> $planificate
     */
    private function verificaSite(Inventar $i, Context $ctx, array $fara, array $planificate = []): void
    {
        $this->info[] = 'site-ul WordPress: „' . $i->site['nume'] . '” la ' . $i->site['url'] . ' (WordPress ' . ($i->site['versiune_wp'] ?: '?')
            . ', tema ' . ($i->site['tema']['stylesheet'] ?: '?') . ')';
        if (!str_contains((string) $i->site['permalinkuri'], '%postname%') && $i->site['permalinkuri'] !== '') {
            $this->avertismente[] = 'structura permalinkurilor e ' . $i->site['permalinkuri'] . ': adresele articolelor se calculează după ea';
        } elseif ($i->site['permalinkuri'] === '') {
            $this->probleme[] = 'site-ul folosește adresele simple (?page_id=…): fără permalinkuri, adresele vechi nu se pot păstra (Setări → Legături permanente în WordPress)';
        }
        foreach ($i->pluginuri as $plugin) {
            $stiut = Inventar::PLUGINURI[$plugin] ?? null;
            if ($stiut === null) {
                $this->avertismente[] = 'pluginul „' . $plugin . '” nu e știut de import: ce face el pe site nu trece singur (de verificat de mână)';
            } else {
                $this->info[] = 'pluginul „' . $plugin . '” (' . $stiut['ce'] . '): ' . $stiut['cum'];
            }
        }
        $parti = [
            'magazin' => ['produse' => 'produse', 'comenzi' => 'comenzi', 'cupoane' => 'cupoane'],
            'newsletter' => ['abonati_newsletter' => 'abonați la newsletter'],
        ];
        foreach ($parti as $parte => $chei) {
            if (in_array($parte, $planificate, true)) {
                continue; // planificată de altcineva (MailPoet\PlanMailPoet, WooCommerce\PlanWooCommerce), cu NU-urile ei
            }
            $ce = [];
            foreach ($chei as $k => $nume) {
                if ((int) ($i->altele[$k] ?? 0) > 0) {
                    $ce[] = $i->altele[$k] . ' ' . $nume;
                }
            }
            if ($ce === []) {
                continue;
            }
            if (in_array($parte, $fara, true)) {
                $this->avertismente[] = 'NU se importă (ai ales --fara-' . $parte . '): ' . implode(', ', $ce);
            } else {
                $this->probleme[] = 'site-ul are ' . implode(', ', $ce) . ', iar importul lor (' . $parte . ') nu e făcut încă pentru acest fel de site (docs/MAGAZIN-WC.md); '
                    . 'fără ele adoptarea doar cu --fara-' . $parte;
            }
        }
        foreach ($i->altele as $k => $n) {
            if (str_starts_with($k, 'tip:')) {
                $this->avertismente[] = 'tipul de conținut „' . substr($k, 4) . '” (' . $n . ') nu se importă';
            }
        }
        if ((int) ($i->altele['comentarii'] ?? 0) > 0) {
            $this->avertismente[] = $i->altele['comentarii'] . ' comentarii aprobate nu se importă (codul comun n-are comentarii)';
        }
    }

    private function planificaPagini(Inventar $i, Context $ctx): void
    {
        $sluguri = [];
        foreach ($i->pagini as $id => $pg) {
            $regula = $ctx->regulaPagina((string) $pg['slug']);
            $prima = $i->site['arata_pe_prima'] === 'page' && (int) $i->site['prima_pagina'] === $id;
            $caleVeche = $prima ? '/' : (string) $pg['cale'];
            if (!in_array($pg['stare'], ['publish', 'private'], true)) {
                $this->neimportate[] = ['wp_id' => $id, 'titlu' => $pg['titlu'], 'cale' => $pg['cale'], 'motiv' => 'stare „' . $pg['stare'] . '” (nepublicată)', 'spre' => null];
                continue;
            }
            if ($ctx->capturat() && ($pg['stare'] === 'private' || $pg['parola'])) {
                // Drumul capturat ia doar ce vede un vizitator (pasul 4a: paginile publicate): o pagină privată sau cu parolă n-are
                // captură, deci nu se importă (altfel ar opri tot importul cu un NU pentru o pagină pe care n-o vede nimeni).
                $this->neimportate[] = ['wp_id' => $id, 'titlu' => $pg['titlu'], 'cale' => $caleVeche, 'motiv' => 'pagină ' . ($pg['parola'] ? 'cu parolă' : 'privată')
                    . ' în WordPress: drumul capturat ia doar paginile publice', 'spre' => null];
                $this->avertismente[] = 'pagina „' . $pg['titlu'] . '” e ' . ($pg['parola'] ? 'cu parolă' : 'privată') . ' în WordPress: pe drumul capturat nu se importă (n-are captură)';
                continue;
            }
            if (($regula['importa'] ?? true) === false) {
                $spre = isset($regula['spre']) && is_string($regula['spre']) ? (string) $regula['spre'] : null;
                $cod = (int) ($regula['cod'] ?? ($spre !== null ? 301 : 0));
                $this->neimportate[] = ['wp_id' => $id, 'titlu' => $pg['titlu'], 'cale' => $caleVeche, 'motiv' => (string) ($regula['motiv'] ?? 'regula pachetului'),
                    'spre' => $spre];
                if ($pg['stare'] === 'publish' && $caleVeche !== '/' && ($spre !== null || $cod === 410)) {
                    $this->redirecturi[] = ['din' => rtrim($caleVeche, '/'), 'spre' => $spre, 'cod' => $spre !== null ? 301 : 410,
                        'nota' => 'WordPress: pagina „' . $pg['titlu'] . '” (' . ($regula['motiv'] ?? 'neimportată') . ')', 'prefix' => false];
                }
                if ($spre !== null) {
                    $ctx->adrese->adaugaPostare($id, $pg['cale'], $spre);
                }
                continue;
            }
            // Corectura 1.3: slug-ul paginii e post_name-ul WordPress, păstrat exact: decodat în `pages.slug` (pentru rutare),
            // în forma percent-encoded în adrese (calea WordPress). Slug::make doar pentru regulile „slug” ale pachetului.
            if ($prima) {
                $slug = '';
                $caleNoua = '/';
            } elseif (isset($regula['slug']) && is_string($regula['slug'])) {
                $segmente = array_map(static fn (string $s): string => Slug::make($s, 'pagina'), explode('/', trim((string) $regula['slug'], '/')));
                $slug = implode('/', $segmente);
                $caleNoua = Adrese::caleWordPress($segmente, $i->slashFinal());
            } else {
                $slug = trim((string) $pg['cale'], '/');
                $caleNoua = (string) ($pg['cale_wp'] ?? Adrese::caleWordPress(explode('/', $slug), $i->slashFinal()));
            }
            if (isset($sluguri[$slug])) {
                $this->probleme[] = 'două pagini ar avea aceeași adresă /' . $slug . ': „' . $sluguri[$slug] . '” și „' . $pg['titlu'] . '” (o regulă „slug” în import-wordpress.json)';
                continue;
            }
            $sluguri[$slug] = $pg['titlu'];
            $ctx->adrese->adaugaPostare($id, $pg['cale'], $caleNoua);
            $publicata = $pg['stare'] === 'publish' && !$pg['parola'] && ($regula['publicata'] ?? true) !== false;
            if ($pg['stare'] === 'private' || $pg['parola']) {
                $this->avertismente[] = 'pagina „' . $pg['titlu'] . '” e ' . ($pg['parola'] ? 'cu parolă' : 'privată') . ' în WordPress: se importă nepublicată';
            }
            $this->pagini[] = ['wp_id' => $id, 'titlu' => $pg['titlu'], 'cale_veche' => $caleVeche, 'slug' => $slug, 'cale' => $caleNoua, 'publicata' => $publicata,
                'constructor' => $pg['constructor'], 'prima' => $prima];
            // Adresa veche diferă de cea nouă altfel decât prin „/” final (diacritice, majuscule, o regulă „slug”): 301.
            if (!$prima && Adrese::cheie($caleVeche) !== Adrese::cheie($caleNoua) && $pg['stare'] === 'publish') {
                $this->redirecturi[] = ['din' => rtrim($caleVeche, '/'), 'spre' => $caleNoua, 'cod' => 301, 'nota' => 'WordPress: adresa veche a paginii „' . $pg['titlu'] . '”',
                    'prefix' => false];
            }
            if ($prima && $pg['slug'] !== '') {
                // WordPress trimitea /<slug-ul primei pagini>/ la /; pe codul comun la fel.
                $this->redirecturi[] = ['din' => '/' . rawurldecode((string) $pg['slug']), 'spre' => '/', 'cod' => 301,
                    'nota' => 'WordPress: prima pagină („' . $pg['titlu'] . '”) avea și adresa ei', 'prefix' => false];
                $ctx->adrese->adaugaCale('/' . rawurldecode((string) $pg['slug']) . '/', '/');
            }
            if ($prima) {
                $ctx->adrese->adaugaCale('/', '/');
            }
            foreach ($pg['sluguri_vechi'] as $vechi) {
                $din = '/' . trim(dirname(trim((string) $pg['cale'], '/')) !== '.' ? dirname(trim((string) $pg['cale'], '/')) . '/' . rawurldecode($vechi) : rawurldecode($vechi), '/');
                if (Adrese::cheie($din) !== Adrese::cheie($caleNoua)) {
                    $this->redirecturi[] = ['din' => $din, 'spre' => $caleNoua, 'cod' => 301, 'nota' => 'WordPress: slug vechi al paginii „' . $pg['titlu'] . '”', 'prefix' => false];
                }
            }
        }
        if ($i->site['arata_pe_prima'] !== 'page' || !isset($i->pagini[(int) $i->site['prima_pagina']])) {
            $this->avertismente[] = 'prima pagină a site-ului WordPress e lista articolelor, nu o pagină: pe codul comun / va fi pagina de start a nucleului';
        }
    }

    /** @param list<string> $fara */
    private function planificaArticole(Inventar $i, Context $ctx, array $fara): void
    {
        $regulaArticole = is_array($ctx->reguli['articole'] ?? null) ? $ctx->reguli['articole'] : [];
        $publicate = array_filter($i->articole, static fn (array $a): bool => $a['stare'] === 'publish');
        $reale = array_filter($publicate, static fn (array $a): bool => !self::articolExemplu($a));
        // Pista B: pe drumul capturat blogul se importă (articolele publicate, cu paginile lor capturate); pe celălalt drum, încă nu.
        $importaBlog = $ctx->capturat() && !in_array('articole', $fara, true) && !isset($regulaArticole['spre']);
        $this->blogImportat = $importaBlog;
        $cuParola = 0;
        foreach ($publicate as $id => $a) {
            $exemplu = self::articolExemplu($a);
            if ($importaBlog && !$exemplu && (bool) ($a['parola'] ?? false)) {
                // Un articol cu parolă n-are o pagină capturată (captura le sare); nu se importă, ca paginile cu parolă.
                $cuParola++;
                $this->neimportate[] = ['wp_id' => $id, 'titlu' => $a['titlu'], 'cale' => $a['cale'], 'motiv' => 'articol cu parolă', 'spre' => null];
                $this->redirecturi[] = ['din' => rtrim((string) $a['cale'], '/'), 'spre' => null, 'cod' => 410, 'nota' => 'WordPress: articolul cu parolă „'
                    . $a['titlu'] . '”', 'prefix' => false];
                continue;
            }
            if ($importaBlog && !$exemplu) {
                $rand = $this->randArticol($i, (int) $id, $a);
                $et = 'articolul „' . $a['titlu'] . '”';
                $p = parse_url((string) $rand['cale']);
                if (($col = \App\Support\RaspunsuriInghetate::coliziune(rtrim((string) ($p['path'] ?? '/'), '/') ?: '/', '')) !== null) {
                    $this->probleme[] = $et . ': adresa lui (' . $rand['cale'] . ') e a unei rute a CMS-ului (' . $col . '), deci pagina lui n-ar fi servită';
                }
                foreach ([['titlul', mb_strlen((string) $rand['titlu']), 255], ['slug-ul', mb_strlen((string) $rand['slug']), 255],
                    ['adresa pozei principale', mb_strlen((string) ($rand['poza'] ?? '')), 255]] as [$ce, $lung, $max]) {
                    if ($lung > $max) {
                        $this->probleme[] = $et . ': ' . $ce . ' are ' . $lung . ' de caractere (blogul ține cel mult ' . $max . ')';
                    }
                }
                foreach (array_merge((array) $rand['categorii'], (array) $rand['etichete']) as $t) {
                    if (mb_strlen((string) $t['nume']) > 120 || mb_strlen((string) $t['slug']) > 150) {
                        $this->probleme[] = $et . ': categoria sau eticheta „' . mb_substr((string) $t['nume'], 0, 60) . '” e prea lungă pentru blog (numele cel mult 120 '
                            . 'de caractere, slug-ul 150)';
                    }
                }
                foreach ((array) $rand['sluguri_vechi'] as $vechi) {
                    // WordPress trimitea adresa cu un slug vechi (`_wp_old_slug`) la articol; aici la fel, 301.
                    $din = '/' . trim(rawurldecode((string) $vechi), '/');
                    if (Adrese::cheie($din) !== Adrese::cheie((string) $rand['cale'])) {
                        $this->redirecturi[] = ['din' => $din, 'spre' => (string) $rand['cale'], 'cod' => 301, 'nota' => 'WordPress: slug vechi al articolului „'
                            . $a['titlu'] . '”', 'prefix' => false];
                    }
                }
                $this->articole[] = $rand;
                continue;
            }
            $spre = is_string($regulaArticole['spre'] ?? null) ? (string) $regulaArticole['spre'] : null;
            $this->neimportate[] = ['wp_id' => $id, 'titlu' => $a['titlu'], 'cale' => $a['cale'],
                'motiv' => $exemplu ? 'articolul de exemplu al WordPress' : 'articol (blogul nu se importă încă)', 'spre' => $exemplu ? null : $spre];
            $this->redirecturi[] = ['din' => rtrim((string) $a['cale'], '/'), 'spre' => $exemplu ? null : $spre, 'cod' => ($exemplu || $spre === null) ? 410 : 301,
                'nota' => 'WordPress: ' . ($exemplu ? 'articolul de exemplu' : 'articolul') . ' „' . $a['titlu'] . '”', 'prefix' => false];
        }
        if ($reale !== [] && !$importaBlog && !in_array('articole', $fara, true) && !isset($regulaArticole['spre'])) {
            $this->probleme[] = count($reale) . ' articole publicate, iar importul blogului se face doar pe drumul capturat; fără ele adoptarea doar '
                . 'cu --fara-articole (adresele lor primesc 410) sau cu „articole.spre” în import-wordpress.json';
        }
        if ($importaBlog) {
            $altele = count(array_filter($i->articole, static fn (array $a): bool => !in_array($a['stare'], ['publish', 'trash', 'auto-draft', 'inherit'], true)));
            if ($altele + $cuParola > 0) {
                $this->info[] = ($altele + $cuParola) . ' articole nepublicate sau cu parolă (ciorne, private, programate, protejate) nu se importă: n-au o pagină '
                    . 'capturată';
            }
        }
        if ($reale === [] || in_array('articole', $fara, true) || isset($regulaArticole['spre'])) {
            // Fără blog pe site: categoriile, etichetele și fluxurile articolelor dispar și ele.
            foreach ([['/category/', 'categoriile articolelor WordPress'], ['/tag/', 'etichetele articolelor WordPress']] as [$prefix, $nota]) {
                $this->redirecturi[] = ['din' => $prefix, 'spre' => null, 'cod' => 410, 'nota' => 'WordPress: ' . $nota, 'prefix' => true];
            }
        }
    }

    /**
     * Rândul planului pentru un articol publicat (pista B): datele lui din WordPress; conținutul și documentul le pune tăierea
     * paginii lui capturate (convertestePagini).
     *
     * @param array<string, mixed> $a Inventar->articole[$id]
     * @return array<string, mixed>
     */
    private function randArticol(Inventar $i, int $id, array $a): array
    {
        $termeni = static function (array $ids, array $toti): array {
            $rez = [];
            foreach ($ids as $tid) {
                if (isset($toti[$tid])) {
                    $rez[] = ['slug' => rawurldecode((string) $toti[$tid]['slug']), 'nume' => (string) $toti[$tid]['nume']];
                }
            }
            return $rez;
        };
        $poza = null;
        $at = (int) ($a['poza'] ?? 0) > 0 ? ($i->atasamente[(int) $a['poza']] ?? null) : null;
        if (is_array($at) && (string) $at['fisier'] !== '') {
            $poza = Adrese::media((string) $at['fisier']);
        }
        // Categoria principală e prima, fără „Uncategorized” lângă altele (ca la produsele WooCommerce, pista D): ea merge la sfârșit.
        $categorii = $termeni($i->termeniArticole[$id]['categorii'] ?? [], $i->categorii);
        usort($categorii, static fn (array $x, array $y): int => (int) ($x['slug'] === 'uncategorized') <=> (int) ($y['slug'] === 'uncategorized'));
        // Autorul (pista B2: „de <autor>” în listele de articole, adresa arhivei lui): slug-ul și numele arătat pe site.
        $autor = $i->autori[(int) ($a['autor'] ?? 0)] ?? null;
        return ['wp_id' => $id, 'titlu' => (string) $a['titlu'], 'slug' => rawurldecode((string) $a['slug']), 'cale' => (string) ($a['cale_wp'] ?? $a['cale']),
            'autor' => is_array($autor) && (string) $autor['slug'] !== '' ? ['slug' => rawurldecode((string) $autor['slug']), 'nume' => (string) ($autor['nume'] ?? '')] : null,
            'rezumat' => (string) $a['rezumat'], 'data' => (string) $a['data'], 'modificat' => (string) $a['modificat'],
            'categorii' => $categorii, 'etichete' => $termeni($i->termeniArticole[$id]['etichete'] ?? [], $i->etichete),
            'poza' => $poza, 'continut' => null, 'document' => null, 'seo' => [],
            'sluguri_vechi' => array_values(array_map('strval', (array) ($a['sluguri_vechi'] ?? [])))];
    }

    /**
     * Listele de articole capturate (pista B2): documentele cu regiunea `blog:lista` (pagina blogului, arhivele categoriilor, pagina
     * următoare a unei liste, șablonul categoriei). Din octeții lor capturați, setările listelor (BlogCapturat\Liste): câte articole are
     * o pagină (o listă cu legătura către pagina următoare are exact atâtea, toate la fel, altfel NU; fără ea, cel puțin atâtea, implicit
     * 10, ca modulul Divi) și lungimea rezumatului făcut din text (dintre lungimile care refac toate rezumatele capturate ale articolelor
     * fără rezumat scris de mână: 270, implicitul modulului, dacă e printre ele, altfel cea mai mică rotundă, altfel cea mai mică; niciuna:
     * NU). Apoi 301 de la arhiva fiecărui autor (`/author/<slug>/`, pe care captura n-o are) la lista blogului.
     */
    private function planificaListe(): void
    {
        $liste = [];
        foreach ($this->capturata?->documente ?? [] as $cheie => $d) {
            if (($d['tip'] ?? '') === 'sablon_cautare') {
                continue; // rezultatele căutării (pista B4) au paginarea căutării
            }
            foreach ($d['taiere']->regiuni as $r) {
                if ($r['regiune'] === 'blog:lista' && ($r['mod'] ?? 'interior') === 'interior') {
                    $liste[(string) ($d['cale'] ?? ($d['valori_import']['cale'] ?? $cheie))] = (string) $r['octeti'];
                }
            }
        }
        if ($liste === []) {
            return;
        }
        ksort($liste, SORT_STRING);
        // O listă are pagini următoare doar la /blog/ și la categorii (rutele lor): alta ar trimite „Intrări Mai Vechi” la 404.
        foreach (array_keys($liste) as $cale) {
            $cale = (string) $cale;
            $baza = \App\Support\CadruCapturat\Regiuni::paginaListei($cale)[0] ?? $cale;
            if (str_starts_with($cale, '/') && $baza !== '/blog/' && !\App\Support\CadruCapturat\Regiuni::caleCategorie($baza)) {
                $this->probleme[] = $cale . ': o listă de articole (blog:lista) e servită doar la /blog/ și la categorii (/category/…), unde paginile ei '
                    . 'următoare au rută';
            }
        }
        $exacte = [];
        $maxim = 0;
        foreach ($liste as $cale => $o) {
            $n = preg_match_all('/<article id="post-\d+"/', $o);
            $maxim = max($maxim, (int) $n);
            if (preg_match('/<div class="alignleft"><a\b/', $o) === 1) {
                $exacte[(int) $n][] = (string) $cale;
            }
        }
        if (count($exacte) > 1) {
            $this->probleme[] = 'listele de articole capturate au alt număr de articole pe pagină (' . implode('; ', array_map(static fn (int $n, array $c): string => $n . ': '
                . implode(', ', $c), array_keys($exacte), $exacte)) . '): blogul are o singură setare';
        }
        $pePagina = $exacte !== [] ? (int) array_key_first($exacte) : max(\App\Support\BlogCapturat\Liste::IMPLICITE['pe_pagina'], $maxim);
        $dupaWp = [];
        foreach ($this->articole as $a) {
            if (is_string($a['continut'] ?? null)) {
                $dupaWp[(int) $a['wp_id']] = $a;
            }
        }
        $posibile = null;
        $fara = [];
        $vazute = [];
        foreach ($liste as $cale => $o) {
            preg_match_all('#<article id="post-(\d+)".*?<div class="post-content-inner[^"]*">(.*?)</div></div>#s', $o, $mm, PREG_SET_ORDER);
            foreach ($mm as $x) {
                $a = $dupaWp[(int) $x[1]] ?? null;
                if ($a === null || trim((string) $a['rezumat']) !== '') {
                    continue;
                }
                // Același articol cu același rezumat în mai multe liste: o singură căutare.
                $cheie = (int) $x[1] . "\0" . $x[2];
                if (isset($vazute[$cheie])) {
                    continue;
                }
                $vazute[$cheie] = true;
                $set = self::lungimiRezumat((string) $a['continut'], $x[2]);
                if ($set === []) {
                    $fara[] = $a['titlu'] . ' (' . $cale . ')';
                }
                $posibile = $posibile === null ? $set : array_intersect_key($posibile, $set);
            }
        }
        $rezumat = \App\Support\BlogCapturat\Liste::IMPLICITE['rezumat'];
        if ($posibile !== null && $posibile === []) {
            $this->probleme[] = 'rezumatele articolelor din listele capturate nu se pot reface din textul lor cu aceeași lungime'
                . ($fara !== [] ? ' (' . implode(', ', array_slice($fara, 0, 3)) . (count($fara) > 3 ? ', …' : '') . ')' : '');
        } elseif ($posibile !== null) {
            $l = array_keys($posibile);
            sort($l);
            $rotunde = array_values(array_filter($l, static fn (int $x): bool => $x % 10 === 0));
            $rezumat = in_array($rezumat, $l, true) ? $rezumat : ($rotunde[0] ?? $l[0]);
        }
        // `id_baza`: id-urile din markup ale articolelor scrise în panou vin după cel mai mare id WordPress importat.
        $this->blogListe = ['pe_pagina' => $pePagina, 'rezumat' => $rezumat, 'id_baza' => max(array_map(static fn (array $a): int => (int) $a['wp_id'],
            $this->articole) ?: [0])] + $this->blogListe;
        $this->info[] = 'listele blogului: ' . $pePagina . ' articole pe pagină, rezumatul din text de ' . $rezumat . ' de caractere (din ' . count($liste)
            . ' liste capturate)';
        // Arhivele autorilor: la lista blogului (pagina ei capturată, nu o categorie și nu o pagină următoare).
        $blog = null;
        foreach (array_keys($liste) as $cale) {
            $cale = (string) $cale;
            if (str_starts_with($cale, '/') && !\App\Support\CadruCapturat\Regiuni::caleCategorie($cale) && \App\Support\CadruCapturat\Regiuni::paginaListei($cale) === null) {
                $blog ??= $cale;
            }
        }
        if ($blog === null) {
            return;
        }
        // Ținta arhivelor autorilor adăugați în panou după import (pista B5, ArticoleNoi::arhivaAutorului).
        $this->blogListe['cale_blog'] = $blog;
        $autori = [];
        foreach ($this->articole as $a) {
            if (is_array($a['autor'] ?? null) && $a['document'] !== null) {
                $autori['/author/' . trim((string) $a['autor']['slug'], '/')] = true;
            }
        }
        foreach (array_keys($autori) as $din) {
            $this->redirecturi[] = ['din' => (string) $din, 'spre' => $blog, 'cod' => 301, 'nota' => 'WordPress: arhiva autorului (lista blogului)', 'prefix' => false];
        }
    }

    /**
     * Căutarea (pista B4): din șablonul ei capturat (documentul `sablon:cautare`, regiunea `cautare:rezultate`), setările ei
     * (`blog_capturat` → `cautare_pe_pagina`, `cautare_rezumat`, `cautare_mai_mult`): câte rezultate are o pagină (cu legătura spre
     * pagina următoare, exact câte are; altfel cel puțin, implicit 10), lungimea rezumatului din textul articolelor găsite (ca la liste)
     * și textul legăturii „citește mai mult”. Șablonul trebuie să fie o căutare cu rezultate (altfel NU: forma unui rezultat lipsește).
     */
    private function planificaCautare(): void
    {
        $doc = $this->capturata?->documente['sablon:cautare'] ?? null;
        if ($doc === null) {
            return;
        }
        $o = null;
        foreach ($doc['taiere']->regiuni as $r) {
            if ($r['regiune'] === 'cautare:rezultate' && ($r['mod'] ?? 'interior') === 'interior') {
                $o = (string) $r['octeti'];
            }
        }
        if ($o === null) {
            return;
        }
        $n = (int) preg_match_all('/<article id="post-\d+"/', $o);
        if ($n === 0) {
            $this->probleme[] = 'captura: șablonul căutării (sabloane.cautare) e o căutare fără rezultate: alege un termen care găsește ceva';
            return;
        }
        $pe = preg_match('/<div class="alignleft"><a\b/', $o) === 1 ? $n : max(10, $n);
        if (preg_match('/<div class="alignleft"><a\b/', $o) !== 1) {
            $this->info[] = 'căutarea: șablonul are o singură pagină de rezultate (' . $n . '), deci câte rezultate are o pagină e ghicit: ' . $pe
                . ' (alege o căutare cu mai multe pagini ca să fie sigur)';
        }
        $dupaWp = [];
        foreach ($this->articole as $a) {
            if (is_string($a['continut'] ?? null)) {
                $dupaWp[(int) $a['wp_id']] = $a;
            }
        }
        $posibile = null;
        preg_match_all('#<article id="post-(\d+)" class="[^"]*\btype-post\b.*?<div class="post-content-inner[^"]*">(.*?)</div>(?:<a [^>]*class="more-link">[^<]*</a>)?</div>#s',
            $o, $mm, PREG_SET_ORDER);
        foreach ($mm as $x) {
            $a = $dupaWp[(int) $x[1]] ?? null;
            if ($a === null || trim((string) $a['rezumat']) !== '') {
                continue;
            }
            $set = self::lungimiRezumat((string) $a['continut'], $x[2]);
            $posibile = $posibile === null ? $set : array_intersect_key($posibile, $set);
        }
        $rezumat = \App\Support\BlogCapturat\Liste::IMPLICITE['rezumat'];
        if ($posibile === []) {
            $this->probleme[] = 'captura: rezumatele articolelor din șablonul căutării nu se pot reface din textul lor cu aceeași lungime';
        } elseif ($posibile !== null) {
            $l = array_keys($posibile);
            sort($l);
            $rotunde = array_values(array_filter($l, static fn (int $x): bool => $x % 10 === 0));
            $rezumat = in_array($rezumat, $l, true) ? $rezumat : ($rotunde[0] ?? $l[0]);
        }
        $this->blogListe += ['pe_pagina' => \App\Support\BlogCapturat\Liste::IMPLICITE['pe_pagina'], 'rezumat' => \App\Support\BlogCapturat\Liste::IMPLICITE['rezumat']];
        $this->blogListe['cautare_pe_pagina'] = $pe;
        $this->blogListe['cautare_rezumat'] = $rezumat;
        if (preg_match('#class="more-link">([^<]{1,100})</a>#', $o, $m) === 1) {
            $this->blogListe['cautare_mai_mult'] = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $this->info[] = 'căutarea: ' . $pe . ' rezultate pe pagină, rezumatul din text de ' . $rezumat . ' de caractere';
    }

    /**
     * Fluxul RSS al blogului (pista B3): forma lui din fluxul capturat (`/feed/`, BlogCapturat\Flux::dinCaptura) și dovada ei: fluxul
     * refăcut din articolele importate (cele mai noi, cât are fluxul) trebuie să fie octet cu octet cel capturat, altfel NU. Dovedit,
     * fluxul înghețat al capturii nu se mai scrie (îl dă Flux, viu). Fără flux capturat: o atenționare (/feed/ rămâne fără flux).
     */
    /**
     * Documentul-șablon al articolelor (pista B5; BlogCapturat\ArticoleNoi): pagina capturată a articolului din `sabloane.articol`,
     * tăiată ca `sablon_articol` cu SEO-ul lui și valorile jetoanelor `articol.*` (id-ul, adresa, autorul, adresa site-ului și sufixul
     * titlului SEO: ce urmează după titlul articolului, de pildă „ | <site>”, pus după titlul unui articol scris în panou fără titlu SEO).
     *
     * @param array<string, mixed> $reguli
     */
    private function sablonArticol(RezultatDialect $rd, Inventar $i, array $reguli, string $cale, int|string $k, string $anCaptura,
        \App\Support\ImportWordPress\Captura\DosarCapturi $dosar): void
    {
        $ar = $this->articole[$k];
        $titlu = (string) $ar['titlu'];
        $titluSeo = (string) ($ar['seo']['titlu'] ?? '');
        $sufix = '';
        if ($titluSeo !== '' && str_starts_with($titluSeo, $titlu)) {
            $sufix = substr($titluSeo, strlen($titlu));
        } else {
            $this->avertismente[] = 'șablonul articolelor: titlul SEO al articolului-șablon nu începe cu titlul lui, deci un articol scris în panou fără '
                . 'titlu SEO îl are doar pe al lui';
        }
        $site = rtrim((string) $dosar->url, '/');
        $ctxS = ['tip' => 'sablon_articol', 'regiuni' => PlanCapturat::regiuniDocument($reguli, 'sablon_articol', $cale),
            'articol' => ['id' => (int) $ar['wp_id'], 'url' => $site . $cale, 'site' => $site, 'sufix_titlu' => $sufix, 'titlu' => $titlu,
                'autor' => is_array($ar['autor'] ?? null) ? (string) ($ar['autor']['nume'] ?? '') : '']]
            + PlanCapturat::contextArticol($i, $cale, $ar['seo'] ?? null, $anCaptura, $reguli, $this->capturata->stareCaptura($dosar, $cale));
        try {
            $t = Divi4Taiere::taie($rd, $ctxS);
        } catch (\Throwable $e) {
            $t = Taiere::refuz(['eroare neașteptată la tăiere (' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200) . ')']);
        }
        // Capul SEO pe jetoane (titlul, canonicalul), altfel fiecare articol din panou ar avea titlul, descrierea și canonicalul
        // articolului-șablon; un robots propriu al șablonului (noindex) ar trece la toate.
        if ($t->probleme === [] && ($t->seo !== 'jetoane' || !isset($t->valori['seo.titlu'], $t->valori['seo.canonical']))) {
            $this->capturata->probleme[] = 'șablonul articolelor (' . $cale . '): capul lui SEO nu se poate pune pe jetoane (' . ($t->seoMotiv ?? 'fără titlu sau canonical')
                . '): articolele scrise în panou ar avea SEO-ul articolului-șablon; alege alt articol în sabloane.articol';
            return;
        }
        if ($t->probleme === [] && isset($t->valori['seo.robots'])) {
            $this->capturata->probleme[] = 'șablonul articolelor (' . $cale . ') are robots propriu („' . $t->valori['seo.robots'] . '”): alege un articol fără el';
            return;
        }
        // Fără regiunile titlului, conținutului și pozei, un articol din panou ar arăta titlul, textul sau poza articolului-șablon.
        $regiuniSablon = array_column($t->regiuni, 'regiune');
        foreach (['articol:titlu', 'articol:continut', 'articol:imagine'] as $nevoie) {
            if ($t->probleme === [] && !in_array($nevoie, $regiuniSablon, true)) {
                $this->capturata->probleme[] = 'șablonul articolelor (' . $cale . ') n-are regiunea ' . $nevoie . ' (regula „sablon:articol” din import-wordpress.json)';
                return;
            }
        }
        $r = $dosar->dupaCale($cale);
        $this->capturata->adaugaDocument('sablon:articol', 'sablon_articol', $t, ['titlu' => 'șablonul articolelor (' . $cale . ')', 'cale' => null,
            'status' => 200, 'sha_captura' => $r?->sha256() ?? '', 'antete' => $r !== null ? PlanCapturat::antete($r->antete, $dosar->url) : [],
            'valori_import' => ['cale' => $cale]]);
    }

    /**
     * Id-urile WordPress ale categoriilor importate (slug → id: `category-<id>` pe arhiva unei categorii fără arhivă capturată,
     * pista B5) și baza id-urilor celor noi din panou (după cel mai mare id WordPress).
     */
    private function categoriiWp(Inventar $i): void
    {
        $harta = [];
        foreach ($i->categorii as $tid => $c) {
            $harta[rawurldecode((string) ($c['slug'] ?? ''))] = (int) $tid;
        }
        $this->blogListe['categorii_wp'] = $harta;
        $this->blogListe['id_baza_categorii'] = $harta !== [] ? max($harta) : 0;
    }

    /**
     * Sitemap-urile articolelor și ale categoriilor (pista B5; BlogCapturat\Harta): din cele capturate (`/post-sitemap.xml`,
     * `/category-sitemap.xml`), forma lor (începutul, finalul, fiecare adresă, modelul unei adrese noi); dovada: sitemap-ul refăcut din
     * articolele și categoriile importate (fiecare adresă capturată a unui articol sau a unei categorii din import, și invers) e octet
     * cu octet cel capturat; atunci cel înghețat nu se mai scrie. Altfel rămâne înghețat (articolele noi nu apar în el), cu o atenționare.
     */
    private function planificaHarta(string $site): void
    {
        $site = rtrim($site, '/');
        $articole = [];
        $categorii = [];
        $cai = \App\Support\BlogCapturat\RandareLista::caiCategorii(array_values(array_filter(array_map(static fn (array $d): string => (string) ($d['cale'] ?? ''),
            $this->capturata->documente), static fn (string $c): bool => $c !== '')));
        // O categorie are pagină cu arhiva ei capturată sau cu șablonul categoriilor; un articol noindex nu e în sitemap.
        $sablonCat = isset($this->capturata->documente['sablon:categorie']);
        foreach ($this->articole as $a) {
            if (($a['document'] ?? null) === null || str_contains((string) ($a['seo']['robots'] ?? ''), 'noindex')) {
                continue;
            }
            $articole[$site . (string) $a['cale']] = true;
            foreach ((array) $a['categorii'] as $c) {
                $slug = (string) $c['slug'];
                if (isset($cai[$slug]) || $sablonCat) {
                    $categorii[$site . ($cai[$slug] ?? \App\Support\BlogCapturat\CategoriiNoi::cale($slug))] = true;
                }
            }
        }
        $harta = ['site' => $site];
        foreach (\App\Support\BlogCapturat\Harta::CAI as $fel => $cale) {
            $gasit = null;
            foreach ($this->capturata->raspunsuri as $k => $r) {
                if ($r['metoda'] === 'GET' && $r['cale'] === $cale && $r['query'] === '' && (int) $r['status'] === 200) {
                    $gasit = $k;
                }
            }
            if ($gasit === null) {
                continue;
            }
            $corp = (string) $this->capturata->raspunsuri[$gasit]['corp'];
            $f = \App\Support\BlogCapturat\Harta::dinCaptura($corp);
            $asteptate = $fel === 'articole' ? $articole : $categorii;
            if ($f === null || array_diff_key($f['adrese'], $asteptate) !== [] || array_diff_key($asteptate, $f['adrese']) !== []) {
                $this->avertismente[] = 'sitemap-ul ' . $cale . ': adresele lui nu sunt exact ale ' . ($fel === 'articole' ? 'articolelor' : 'categoriilor')
                    . ' importate, deci rămâne cel capturat (înghețat): ' . ($fel === 'articole' ? 'articolele scrise în panou nu apar în el' : 'categoriile noi nu apar în el');
                continue;
            }
            $intrari = [];
            foreach (array_keys($f['adrese']) as $loc) {
                $intrari[] = ['loc' => (string) $loc, 'lastmod' => (string) ($f['date'][$loc] ?? ''), 'nou' => false];
            }
            if (\App\Support\BlogCapturat\Harta::xml($f, $intrari) !== $corp) {
                $this->avertismente[] = 'sitemap-ul ' . $cale . ' nu se reface din bucățile lui: rămâne cel capturat (înghețat)';
                continue;
            }
            $harta[$fel] = $f + ['antete' => (array) $this->capturata->raspunsuri[$gasit]['antete']];
            unset($this->capturata->raspunsuri[$gasit]);
            $this->capturata->raspunsuri = array_values($this->capturata->raspunsuri);
            $this->info[] = 'sitemap-ul ' . $cale . ': ' . count($f['adrese']) . ' adrese, refăcut identic; de acum se face din panou';
        }
        $this->blogHarta = count($harta) > 1 ? $harta : null;
    }

    private function planificaFlux(string $site): void
    {
        $gasit = null;
        foreach ($this->capturata->raspunsuri as $k => $r) {
            if ($r['metoda'] === 'GET' && $r['cale'] === '/feed/' && $r['query'] === '' && (int) $r['status'] === 200) {
                $gasit = $k;
            }
        }
        if ($gasit === null) {
            $this->avertismente[] = 'fluxul RSS (/feed/) nu e în captură: blogul nou n-are flux până nu e capturat';
            return;
        }
        $corp = (string) $this->capturata->raspunsuri[$gasit]['corp'];
        $articole = [];
        foreach ($this->articole as $a) {
            if (!is_string($a['continut'] ?? null) || ($a['document'] ?? null) === null) {
                continue;
            }
            $titlu = null;
            foreach ($this->capturata->documente[(string) $a['document']]['taiere']->regiuni ?? [] as $rg) {
                if ($rg['regiune'] === 'articol:titlu' && (int) $rg['n'] === 0) {
                    $titlu = (string) $rg['octeti'];
                    break;
                }
            }
            $dupaNume = static function (array $termeni): array {
                $n = array_map(static fn (array $t): string => (string) $t['nume'], $termeni);
                usort($n, static fn (string $x, string $y): int => [\App\Support\CautareCapturata::pliaza($x), $x] <=> [\App\Support\CautareCapturata::pliaza($y), $y]);
                return $n;
            };
            $articole[] = ['url' => (string) $a['cale'], 'slug' => (string) $a['slug'],
                'titlu' => \App\Support\BlogCapturat\Flux::titlu($titlu ?? \App\Support\BlogCapturat\Articole::titlu((string) $a['titlu'])),
                'autor' => is_array($a['autor'] ?? null) ? (string) $a['autor']['nume'] : null, 'gmt' => \App\Support\BlogCapturat\Flux::gmt((string) $a['data']),
                'termeni' => array_merge($dupaNume((array) $a['categorii']), $dupaNume((array) $a['etichete'])), 'id' => (int) $a['wp_id'],
                'rezumat' => (string) $a['rezumat'], 'continut' => (string) $a['continut'], 'data' => (string) $a['data']];
        }
        usort($articole, static fn (array $x, array $y): int => [$y['data'], $y['id']] <=> [$x['data'], $x['id']]);
        $f = \App\Support\BlogCapturat\Flux::dinCaptura($corp, (array) $this->capturata->raspunsuri[$gasit]['antete'], $site, count($articole));
        foreach ($f['probleme'] as $p) {
            $this->probleme[] = 'fluxul RSS: ' . $p;
        }
        if ($f['setari'] === null) {
            return;
        }
        // `lastBuildDate` e data celei mai noi modificări din WordPress (nu e în panou): la dovadă, cea capturată.
        $xml = \App\Support\BlogCapturat\Flux::xml($f['setari'], array_slice($articole, 0, (int) $f['setari']['pe_flux']), $site,
            \App\Support\BlogCapturat\Flux::dataCladire($corp));
        if ($xml !== $corp) {
            $p = 0;
            $n = min(strlen($xml), strlen($corp));
            while ($p < $n && $xml[$p] === $corp[$p]) {
                $p++;
            }
            $this->probleme[] = 'fluxul RSS refăcut din articolele importate diferă de cel capturat la octetul ' . $p . ' (capturat: „'
                . mb_substr(substr($corp, max(0, $p - 40), 120), 0, 120) . '”; refăcut: „' . mb_substr(substr($xml, max(0, $p - 40), 120), 0, 120) . '”)';
            return;
        }
        $this->blogFlux = $f['setari'];
        $this->blogFluxCapturat = $corp;
        unset($this->capturata->raspunsuri[$gasit]);
        $this->capturata->raspunsuri = array_values($this->capturata->raspunsuri);
        $this->info[] = 'fluxul RSS al blogului (/feed/): refăcut din articole, identic cu cel capturat (' . min(count($articole), (int) $f['setari']['pe_flux'])
            . ' articole); de acum se face din panou';
    }

    /**
     * Lungimile (1–2000 de caractere) cu care `truncate_post` dă din HTML-ul unui articol rezumatul capturat (`<p>…</p>\n`). Textul
     * se taie o dată la 2001 de caractere (o lungime mai mare nu-l mai taie), deci fiecare încercare e scurtă.
     *
     * @return array<int, true>
     */
    private static function lungimiRezumat(string $html, string $capturat): array
    {
        $text = \App\Support\BlogCapturat\RandareLista::text($html);
        $octeti = strlen($html);
        $prefix = mb_substr($text, 0, 2001, 'UTF-8');
        $lungime = mb_strlen($prefix, 'UTF-8');
        $set = [];
        for ($l = 1; $l <= 2000; $l++) {
            $t = $l < $lungime ? mb_substr($prefix, 0, $l, 'UTF-8') : $prefix;
            if ('<p>' . \App\Support\BlogCapturat\RandareLista::scurteaza($t, $octeti, $l) . "</p>\n" === $capturat) {
                $set[$l] = true;
            }
        }
        return $set;
    }

    /** Un articol pus de WordPress la instalare („Hello world!” / „Salut lume!”), nu scris de om. */
    public static function articolExemplu(array $a): bool
    {
        return in_array((string) $a['slug'], ['hello-world', 'salut-lume'], true)
            && (str_contains((string) $a['continut'], 'Welcome to WordPress') || str_contains((string) $a['continut'], 'Bine ai venit în WordPress')
                || str_contains((string) $a['continut'], 'Bun venit în WordPress'));
    }

    /**
     * Endpointurile compatibile ale site-ului (COMPATIBILE, după pluginurile active).
     *
     * @return list<array{metoda: string, cale: string, actiune?: string}>
     */
    public static function compatibile(Inventar $i, bool $capturat = false): array
    {
        $rez = [];
        // Pasul 9a: pe drumul capturat, oEmbed-ul paginilor rămase îl servesc răspunsurile înghețate (nu 410).
        foreach ($capturat ? self::COMPATIBILE_CAPTURAT : [] as $e) {
            $rez[$e['metoda'] . ' ' . $e['cale'] . ' ' . ($e['actiune'] ?? '')] = $e;
        }
        foreach ($i->pluginuri as $plugin) {
            foreach (self::COMPATIBILE[$plugin] ?? [] as $e) {
                $rez[$e['metoda'] . ' ' . $e['cale'] . ' ' . ($e['actiune'] ?? '')] = $e;
            }
        }
        ksort($rez);
        return array_values($rez);
    }

    private function planificaResturi(Inventar $i, Context $ctx): void
    {
        $compatibile = self::compatibile($i, $ctx->capturat());
        foreach (self::RESTURI_WORDPRESS as [$din, $nota, $prefix]) {
            // Harta adreselor vechi lucrează doar pe GET/HEAD: un endpoint compatibil cerut prin POST nu e atins de ea. Unul
            // cerut prin GET sub această adresă ar primi 410, deci regula nu se scrie în hartă.
            $acoperite = array_values(array_filter($compatibile, static fn (array $e): bool => $e['metoda'] === 'GET'
                && ($prefix ? str_starts_with($e['cale'], $din) : $e['cale'] === $din)));
            if ($acoperite !== []) {
                $this->avertismente[] = '410 pe ' . $din . ($prefix ? '…' : '') . ' nu se scrie în harta adreselor: sub el e un endpoint compatibil ('
                    . implode(', ', array_map(static fn (array $e): string => $e['metoda'] . ' ' . $e['cale'], $acoperite)) . '); 410-ul îl dă stratul '
                    . 'adreselor WordPress (wp-compat.json: resturi_410, cu lista albă „compatibile”)';
                continue;
            }
            $this->redirecturi[] = ['din' => $din, 'spre' => null, 'cod' => 410, 'nota' => 'rest tehnic WordPress (' . $nota . ')', 'prefix' => $prefix];
        }
        foreach ($compatibile as $e) {
            $this->info[] = 'endpoint compatibil (fără 410): ' . $e['metoda'] . ' ' . $e['cale'] . (isset($e['actiune']) ? ' (acțiunea ' . $e['actiune'] . ')' : '');
        }
        $this->info[] = 'fișierele din ' . implode(' și ', self::ARBORI_COPIATI) . ' le servește serverul web din copii; unul care lipsește răspunde 404, ca pe site-ul live';
        foreach ((array) ($ctx->reguli['redirecturi'] ?? []) as $r) {
            if (is_array($r) && is_string($r[0] ?? null)) {
                $this->redirecturi[] = ['din' => (string) $r[0], 'spre' => is_string($r[1] ?? null) ? (string) $r[1] : null, 'cod' => (int) ($r[2] ?? 301),
                    'nota' => (string) ($r[3] ?? 'import-wordpress.json'), 'prefix' => (bool) ($r[4] ?? false)];
            }
        }
    }

    private function convertestePagini(Inventar $i, Context $ctx): void
    {
        if ($ctx->capturat()) {
            // Corectura 1.15: pe drumul capturat convertorul vine din dialect (pasul 5), pe captura de la pasul 4.
            $convertorDialect = $ctx->convertorDialect();
            if ($convertorDialect === null) {
                $this->probleme[] = 'drumul capturat (dialectul „' . $ctx->dialect() . '”): lipsește convertorul dialectului (Continut\\Divi4, pasul 5a); importul nu pornește';
            }
            // Contextul politicii: manifestul capturii (foile permise în <noscript>), dacă dialectul îl dă (recenzia m7).
            $ctxPolitica = $convertorDialect !== null && method_exists($convertorDialect, 'contextPolitica')
                ? $convertorDialect->contextPolitica() : new ContextCapturat();
            // Pasul 5a: captura pe care lucrează dialectul (fără ea, NU-ul vine de la dialect), anul ei și modulul cu anul din subsol.
            $dosar = $convertorDialect !== null && method_exists($convertorDialect, 'captura') ? $convertorDialect->captura() : null;
            $this->capturata = new PlanCapturat();
            $anCaptura = $dosar !== null ? PlanCapturat::anCaptura($dosar) : date('Y');
            $this->sariCheckout($i, $dosar);
            $paginiCapturate = [];
            foreach ($this->pagini as $k => $pg) {
                $this->pagini[$k]['seo'] = $this->seoPagina($i, $ctx, $pg);
                if ($convertorDialect === null) {
                    $this->pagini[$k] += ['html' => '', 'css' => '', 'js' => '', 'convertor' => null];
                    continue;
                }
                // Orice eroare neașteptată a dialectului sau a politicii e NU pe pagină, nu o eroare fatală a planului (recenzia m1).
                try {
                    $c = $convertorDialect->converteste($i->pagini[$pg['wp_id']], $ctx);
                } catch (\Throwable $e) {
                    $c = ['html' => '', 'css' => '', 'js' => '', 'probleme' => ['eroare neașteptată în dialect (' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200) . ')'],
                        'avertismente' => []];
                }
                foreach ($c['probleme'] as $pr) {
                    $this->probleme[] = 'pagina „' . $pg['titlu'] . '”: ' . $pr;
                }
                foreach ($c['avertismente'] as $av) {
                    $this->avertismente[] = 'pagina „' . $pg['titlu'] . '”: ' . $av;
                }
                $this->pagini[$k] += ['html' => $c['html'], 'css' => $c['css'], 'js' => $c['js'], 'convertor' => $convertorDialect->nume()];
                // Pasul 3: politica listei albe pe HTML-ul transformat de dialect (de neîncredere). Ce nu e explicit permis =
                // NU pe pagină, cu motivul. Dialectul (Divi4, 5a) a scos scripturile, a mutat configurațiile în ax-date și a
                // transformat handlerele, deci aici doar se verifică; un refuz oprește importul paginii. (Fără captură, html-ul
                // e gol și NU-ul vine de la dialect.)
                $acceptat = $c['probleme'] === [];
                if (is_string($c['html']) && $c['html'] !== '') {
                    try {
                        foreach (HtmlCapturat::verifica($c['html'], $ctxPolitica, 'import') as $problema) {
                            $this->probleme[] = 'pagina „' . $pg['titlu'] . '” (HtmlCapturat): ' . $problema->linie();
                            $acceptat = false;
                        }
                    } catch (\Throwable $e) {
                        $this->probleme[] = 'pagina „' . $pg['titlu'] . '” (HtmlCapturat): eroare neașteptată (' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200) . ')';
                        $acceptat = false;
                    }
                }
                // Pasul 5a: T al dialectului se taie în cele cinci bucăți, cu fragmentele și jetoanele (Divi4Taiere). În
                // `pages.html_content` intră doar bucata conținutului; restul documentului merge în tabelele capturii
                // (ScriereCapturata), deci documentul întreg nu ajunge niciodată în pagină.
                $this->pagini[$k]['html'] = '';
                $sursa = $i->pagini[$pg['wp_id']];
                $cale = $pg['prima'] ? '/' : (string) ($sursa['cale_wp'] ?? $sursa['cale'] ?? '');
                $cheie = 'pagina:' . $pg['wp_id'];
                $paginiCapturate[$cale] = $cheie; // și când pagina e NU: captura ei nu e o arhivă
                $this->capturata->documenteVazute[] = $cale;
                $rd = $c['dialect'] ?? null;
                if (!$rd instanceof RezultatDialect) {
                    if ($acceptat) {
                        $this->probleme[] = 'pagina „' . $pg['titlu'] . '”: convertorul „' . $convertorDialect->nume() . '” n-a dat documentul transformat (T), deci nu se poate tăia (pasul 5a)';
                    }
                    continue;
                }
                if (!$acceptat) {
                    continue;
                }
                try {
                    $t = Divi4Taiere::taie($rd, PlanCapturat::contextPagina($i, $sursa, $cale, $this->pagini[$k]['seo'], $anCaptura, $ctx->reguli,
                        $this->capturata->stareCaptura($dosar, $cale)));
                    if ($t->probleme === []) {
                        foreach (HtmlCapturat::verifica($t->html, $ctxPolitica, 'import') as $problema) {
                            $this->probleme[] = 'pagina „' . $pg['titlu'] . '” (HtmlCapturat, după pasul 5a): ' . $problema->linie();
                            $acceptat = false;
                        }
                    }
                } catch (\Throwable $e) {
                    $t = Taiere::refuz(['eroare neașteptată la tăiere (' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200) . ')']);
                }
                $r = $dosar?->dupaCale($cale);
                $this->capturata->adaugaDocument($cheie, 'pagina', $t, ['titlu' => 'pagina „' . $pg['titlu'] . '”', 'wp_id' => (int) $pg['wp_id'], 'status' => 200,
                    'sha_captura' => $r?->sha256() ?? '', 'antete' => $r !== null && $dosar !== null ? PlanCapturat::antete($r->antete, $dosar->url) : [],
                    'valori_import' => ['cale' => $cale, 'data_wp' => PlanCapturat::dataWp((string) ($sursa['data'] ?? ''))], 'corpus' => PlanCapturat::corpus($sursa),
                    'wp_modificat' => PlanCapturat::dataWp((string) ($sursa['modificat'] ?? ''))]);
                if ($t->probleme === [] && $acceptat) {
                    $this->pagini[$k]['html'] = $t->continut;
                    $this->pagini[$k]['document'] = $cheie;
                }
            }
            // Pista B: paginile articolelor importate, tăiate ca documente `articol`; conținutul articolului e interiorul regiunii
            // `articol:continut` (fără ea articolul n-ar putea fi editat, deci NU).
            $sablonArticol = null;
            foreach ($this->articole as $k => $ar) {
                $sursa = $i->articole[(int) $ar['wp_id']];
                $et = 'articolul „' . $ar['titlu'] . '”';
                $this->articole[$k]['seo'] = $this->seoPagina($i, $ctx, ['wp_id' => $ar['wp_id'], 'titlu' => $ar['titlu'], 'cale' => (string) $ar['cale'],
                    'cale_veche' => (string) $ar['cale']]);
                $cale = (string) $ar['cale'];
                $cheie = 'articol:' . $ar['wp_id'];
                if (isset($paginiCapturate[$cale])) {
                    $this->probleme[] = $et . ': adresa lui (' . $cale . ') e și a unei pagini importate';
                    continue;
                }
                $paginiCapturate[$cale] = $cheie;
                $this->capturata->documenteVazute[] = $cale;
                if ($convertorDialect === null) {
                    continue;
                }
                try {
                    $c = $convertorDialect->converteste($sursa, $ctx);
                } catch (\Throwable $e) {
                    $c = ['html' => '', 'probleme' => ['eroare neașteptată în dialect (' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200) . ')'], 'avertismente' => []];
                }
                foreach ($c['probleme'] as $pr) {
                    $this->probleme[] = $et . ': ' . $pr;
                }
                foreach ($c['avertismente'] as $av) {
                    $this->avertismente[] = $et . ': ' . $av;
                }
                $rd = $c['dialect'] ?? null;
                if ($c['probleme'] !== [] || !$rd instanceof RezultatDialect) {
                    if ($c['probleme'] === []) {
                        $this->probleme[] = $et . ': convertorul n-a dat documentul transformat (T), deci nu se poate tăia';
                    }
                    continue;
                }
                $acceptat = true;
                try {
                    foreach (HtmlCapturat::verifica((string) $c['html'], $ctxPolitica, 'import') as $problema) {
                        $this->probleme[] = $et . ' (HtmlCapturat): ' . $problema->linie();
                        $acceptat = false;
                    }
                    $t = Divi4Taiere::taie($rd, PlanCapturat::contextArticol($i, $cale, $this->articole[$k]['seo'], $anCaptura, $ctx->reguli,
                        $this->capturata->stareCaptura($dosar, $cale)));
                    if ($t->probleme === []) {
                        foreach (HtmlCapturat::verifica($t->html, $ctxPolitica, 'import') as $problema) {
                            $this->probleme[] = $et . ' (HtmlCapturat, după pasul 5a): ' . $problema->linie();
                            $acceptat = false;
                        }
                    }
                } catch (\Throwable $e) {
                    $t = Taiere::refuz(['eroare neașteptată la tăiere (' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200) . ')']);
                }
                if (!$acceptat) {
                    continue;
                }
                // Pista B5: articolul a cărui pagină e șablonul articolelor (`sabloane.articol`) dă și documentul `sablon:articol`, tăiat
                // după captură (mai jos) cu SEO-ul și valorile lui.
                if ($t->probleme === [] && $cale === ($ctx->reguli['sabloane']['articol'] ?? null)) {
                    $sablonArticol = [$rd, $k, $cale];
                }
                $r = $dosar?->dupaCale($cale);
                $this->capturata->adaugaDocument($cheie, 'articol', $t, ['titlu' => $et, 'wp_id' => (int) $ar['wp_id'], 'status' => 200, 'cale' => $cale,
                    'sha_captura' => $r?->sha256() ?? '', 'antete' => $r !== null && $dosar !== null ? PlanCapturat::antete($r->antete, $dosar->url) : [],
                    'valori_import' => ['cale' => $cale, 'wp_id' => (int) $ar['wp_id'], 'imagine' => (string) ($ar['poza'] ?? '')],
                    'corpus' => PlanCapturat::corpus($sursa), 'wp_modificat' => PlanCapturat::dataWp((string) ($sursa['modificat'] ?? ''))]);
                if ($t->probleme !== []) {
                    continue;
                }
                $continut = null;
                foreach ($t->regiuni as $rg) {
                    if ($rg['regiune'] === 'articol:continut' && ($rg['mod'] ?? 'interior') === 'interior') {
                        $continut = (string) $rg['octeti'];
                    }
                }
                if ($continut === null) {
                    $this->probleme[] = $et . ': pagina lui n-are regiunea articol:continut (regula „articol:*” din import-wordpress.json), deci '
                        . 'conținutul lui nu s-ar putea edita';
                    continue;
                }
                $this->articole[$k]['continut'] = $continut;
                $this->articole[$k]['document'] = $cheie;
            }
            $this->capturata->articoleCapturate = $this->articole !== [];
            foreach ($this->capturata->probleme as $pr) {
                $this->probleme[] = $pr;
            }
            foreach ($this->capturata->avertismente as $av) {
                $this->avertismente[] = $av;
            }
            if ($dosar !== null) {
                // 404-ul, cardurile embed ale paginilor importate, arhivele și răspunsurile înghețate; apoi fragmentele (pe octeți),
                // meniurile, formularele și galeriile.
                $pb = count($this->capturata->probleme);
                $av = count($this->capturata->avertismente);
                $this->capturata->dinCaptura($dosar, $ctx->reguli, $paginiCapturate, array_map(static fn (array $n): string => (string) $n['cale'], $this->neimportate),
                    PlanCapturat::anDinamic($i, $anCaptura));
                // Șablonul articolelor (pista B5), în locul celui tăiat de dinCaptura fără valorile articolului.
                if (is_string($ctx->reguli['sabloane']['articol'] ?? null)) {
                    if ($sablonArticol === null) {
                        $this->capturata->probleme[] = 'import-wordpress.json → sabloane.articol: adresa „' . $ctx->reguli['sabloane']['articol']
                            . '” nu e a unui articol importat (șablonul articolelor scrise în panou e pagina unui articol)';
                    } else {
                        $this->sablonArticol($sablonArticol[0], $i, $ctx->reguli, $sablonArticol[2], $sablonArticol[1], $anCaptura, $dosar);
                    }
                }
                $this->capturata->grupeaza($i);
                foreach (array_slice($this->capturata->probleme, $pb) as $pr) {
                    $this->probleme[] = 'captura: ' . $pr;
                }
                foreach (array_slice($this->capturata->avertismente, $av) as $x) {
                    $this->avertismente[] = 'captura: ' . $x;
                }
                foreach ($this->capturata->info as $x) {
                    $this->info[] = $x;
                }
            }
            // Căutarea (B4) și fără blog: găsește și paginile și produsele.
            $this->planificaCautare();
            if ($this->blogImportat) {
                $this->planificaListe();
                $this->categoriiWp($i);
                if ($dosar !== null) {
                    $this->planificaHarta((string) $dosar->url);
                    $this->planificaFlux((string) $dosar->url);
                }
            } else {
                // Listele de articole capturate (regiunea blog:lista) se fac din articolele importate: fără ele, NU.
                foreach ($this->capturata->documente as $cheie => $d) {
                    if (in_array('blog:lista', array_column($d['taiere']->regiuni, 'regiune'), true)) {
                        $this->probleme[] = 'captura: ' . (string) ($d['cale'] ?? ($d['valori_import']['cale'] ?? $cheie)) . ': lista de articole (blog:lista) se face '
                            . 'din articolele importate, iar blogul nu se importă (fără --fara-articole, sau fără regulile listelor în import-wordpress.json)';
                    }
                }
            }
            return;
        }
        foreach ($this->pagini as $k => $pg) {
            $sursa = $i->pagini[$pg['wp_id']];
            $convertor = $ctx->convertor((string) $pg['constructor']);
            if ($convertor === null) {
                $this->probleme[] = 'pagina „' . $pg['titlu'] . '” (' . $pg['cale_veche'] . ') e făcută cu constructorul „' . $pg['constructor']
                    . '”, pentru care importul n-are încă un convertor';
                $this->pagini[$k] += ['html' => '', 'css' => '', 'js' => '', 'convertor' => null];
                continue;
            }
            $c = $convertor->converteste($sursa, $ctx);
            foreach ($c['probleme'] as $pr) {
                $this->probleme[] = 'pagina „' . $pg['titlu'] . '”: ' . $pr;
            }
            foreach ($c['avertismente'] as $av) {
                $this->avertismente[] = 'pagina „' . $pg['titlu'] . '”: ' . $av;
            }
            $this->pagini[$k] += ['html' => $c['html'], 'css' => $c['css'], 'js' => $c['js'], 'convertor' => $convertor->nume()];
            $this->pagini[$k]['seo'] = $this->seoPagina($i, $ctx, $pg);
        }
    }

    /**
     * Pagina de finalizare a comenzii WooCommerce (`woocommerce_checkout_page_id`; pista L, docs/MAGAZIN-WC.md, „L”): fără coș WooCommerce
     * o trimite la coș (302), iar captura n-are voie să pună ceva în coș, deci are doar redirecționarea (notată de ea ca așteptată). Cu
     * wp-compat.json → magazin_wc, pagina o face pista L (`GET /checkout`, în cadrul paginii contului, fără nimic din captura ei), deci
     * importul n-o scrie: un 302 la pagina coșului e cel așteptat, nu un NU („statusul 302”). Pagina trece la cele neimportate, ca
     * redirecționarea ei capturată și cardul ei embed să nu se înghețe peste ruta pistei L. Orice alt răspuns rămâne ca la orice pagină.
     */
    private function sariCheckout(Inventar $i, ?Captura\DosarCapturi $dosar): void
    {
        $checkout = Captura\ListaAdrese::checkout($i);
        if ($checkout === null || $dosar === null || !\App\Support\WpCompat::magazinWc()) {
            return;
        }
        foreach ($this->pagini as $k => $pg) {
            if ((int) $pg['wp_id'] !== $checkout['id']) {
                continue;
            }
            $r = $dosar->dupaCale($checkout['cale']);
            if ($r === null || $r->status !== 302 || !Captura\Captura::locatiePe((string) $r->antet('location'), $dosar->url, $checkout['spre'])) {
                return;
            }
            unset($this->pagini[$k]);
            $this->pagini = array_values($this->pagini);
            $this->neimportate[] = ['wp_id' => $checkout['id'], 'titlu' => $pg['titlu'], 'cale' => $checkout['cale'],
                'motiv' => 'finalizarea comenzii WooCommerce: o face pista L (GET /checkout); captura, fără coș, are 302 la ' . $checkout['spre'] . ' (așteptat)',
                'spre' => null];
            $this->info[] = 'pagina „' . $pg['titlu'] . '” (' . $checkout['cale'] . ') e finalizarea comenzii WooCommerce: fără coș WooCommerce o trimite la coș '
                . '(302 la ' . $checkout['spre'] . ' în captură, așteptat), iar pe site-ul nou o face pista L; nu se importă';
            return;
        }
    }

    /** @return array{titlu: string, descriere: string, robots: string, imagine: string, canonical: string} */
    private function seoPagina(Inventar $i, Context $ctx, array $pg): array
    {
        $s = $i->seo[$pg['wp_id']] ?? ['titlu' => '', 'descriere' => '', 'canonical' => '', 'robots' => '', 'imagine' => '', 'probleme' => []];
        foreach ((array) ($s['probleme'] ?? []) as $pr) {
            $this->avertismente[] = 'SEO-ul paginii „' . $pg['titlu'] . '”: ' . $pr;
        }
        $imagine = (string) $s['imagine'];
        if (str_starts_with($imagine, 'uploads:')) {
            $ctx->fisier(substr($imagine, 8));
            $imagine = Adrese::media(substr($imagine, 8));
        } elseif ($imagine !== '') {
            $rel = $ctx->adrese->fisierUploads($imagine);
            if ($rel !== null) {
                $ctx->fisier($rel);
            }
            $imagine = $ctx->adrese->rescrie($imagine);
        }
        if ($ctx->capturat()) {
            // Corectura 1.5: pe drumul capturat head-ul vine din captură; seo_pages primește valorile AIOSEO exacte (și
            // canonicalul, cum îl scrie AIOSEO: cel pus de om, altfel adresa absolută a paginii), pentru panoul SEO și jetoane.
            $canonical = trim((string) $s['canonical']);
            if ($canonical === '') {
                $canonical = rtrim((string) $i->site['url'], '/') . (string) $pg['cale'];
            }
            $imagine = (string) $s['imagine'];
            if (str_starts_with($imagine, 'uploads:')) {
                $ctx->fisier(substr($imagine, 8));
                $imagine = rtrim((string) $i->site['url'], '/') . Adrese::media(substr($imagine, 8));
            }
            return ['titlu' => mb_substr((string) $s['titlu'], 0, 255), 'descriere' => (string) $s['descriere'], 'robots' => (string) $s['robots'],
                'imagine' => mb_substr($imagine, 0, 255), 'canonical' => mb_substr($canonical, 0, 255)];
        }
        // Un canonical spre aceeași pagină nu se păstrează (codul comun îl face singur); unul spre altă pagină, rescris.
        $canonical = trim((string) $s['canonical']);
        if ($canonical !== '') {
            $nou = $ctx->adrese->rescrie($canonical);
            $canonical = Adrese::cheie($nou) === Adrese::cheie($pg['cale']) || Adrese::cheie($canonical) === Adrese::cheie($pg['cale_veche']) ? '' : $nou;
        }
        return ['titlu' => mb_substr((string) $s['titlu'], 0, 255), 'descriere' => (string) $s['descriere'], 'robots' => (string) $s['robots'],
            'imagine' => mb_substr($imagine, 0, 255), 'canonical' => mb_substr($canonical, 0, 255)];
    }

    private function planificaMeniu(Inventar $i, Context $ctx): void
    {
        if ($i->meniuri === []) {
            $this->avertismente[] = 'site-ul n-are meniuri WordPress: meniul site-ului nou rămâne cel implicit (de scris în Design site)';
            return;
        }
        // Meniul principal: cel din locația „primary-menu” / „primary” / „main”, altfel cel cu cele mai multe elemente.
        $ales = null;
        foreach (['primary-menu', 'primary', 'main', 'main-menu', 'header-menu', 'menu-1'] as $loc) {
            foreach ($i->meniuri as $m) {
                if ($ales === null && in_array($loc, $m['locatii'], true)) {
                    $ales = $m;
                }
            }
        }
        if ($ales === null) {
            $meniuri = $i->meniuri;
            usort($meniuri, static fn (array $a, array $b): int => count($b['elemente']) <=> count($a['elemente']));
            $ales = $meniuri[0];
        }
        $this->info[] = 'meniul principal: „' . $ales['nume'] . '” (' . count($ales['elemente']) . ' elemente)';
        $noduri = [];
        foreach ($ales['elemente'] as $e) {
            $url = $this->urlElement($i, $ctx, $e);
            if ($url === null) {
                $this->avertismente[] = 'elementul de meniu „' . $e['titlu'] . '” duce la ceva neimportat (' . $e['obiect'] . ' ' . $e['obiect_id'] . '): scos din meniu';
                continue;
            }
            $titlu = $e['titlu'] !== '' ? $e['titlu'] : (string) ($i->pagini[$e['obiect_id']]['titlu'] ?? $url);
            $noduri[$e['id']] = ['id' => $e['id'], 'titlu' => $titlu, 'url' => $url, 'tinta' => $e['tinta'], 'parinte' => $e['parinte'], 'copii' => []];
        }
        $arbore = [];
        foreach ($noduri as $id => $n) {
            if ($n['parinte'] > 0 && isset($noduri[$n['parinte']])) {
                $noduri[$n['parinte']]['copii'][] = &$noduri[$id];
            } else {
                $arbore[] = &$noduri[$id];
            }
        }
        $this->meniu = json_decode((string) json_encode($arbore), true) ?: [];
    }

    private function urlElement(Inventar $i, Context $ctx, array $e): ?string
    {
        if ($e['tip'] === 'post_type') {
            return $ctx->adrese->postare((int) $e['obiect_id']);
        }
        if ($e['tip'] === 'custom') {
            return $ctx->adrese->rescrie((string) $e['url']);
        }
        return null;
    }

    private function planificaDesign(Context $ctx): void
    {
        foreach ($ctx->convertoare() as $c) {
            foreach ($c->design($ctx) as $k => $v) {
                $this->design[$k] ??= $v;
            }
        }
        if ($this->design === []) {
            $this->avertismente[] = 'antetul și subsolul nu vin din WordPress: rămân cele ale temei și ale setărilor Design site (meniul vine din WordPress)';
        }
    }

    private function planificaSetari(Inventar $i, Context $ctx): void
    {
        $s = ['store_name' => (string) $i->site['nume']];
        $poza = static function (int $id) use ($i, $ctx): string {
            $a = $i->atasamente[$id] ?? null;
            if ($a === null || $a['fisier'] === '') {
                return '';
            }
            $ctx->fisier($a['fisier']);
            return Adrese::media($a['fisier']);
        };
        if ((int) $i->site['iconita'] > 0 && ($fav = $poza((int) $i->site['iconita'])) !== '') {
            $s['store_favicon_url'] = $fav;
        }
        $logo = (int) $i->site['logo_atasament'] > 0 ? $poza((int) $i->site['logo_atasament']) : '';
        if ($logo === '' && (string) $i->site['logo_url'] !== '') {
            $rel = $ctx->adrese->fisierUploads((string) $i->site['logo_url']);
            if ($rel !== null) {
                $ctx->fisier($rel);
                $logo = Adrese::media($rel);
            }
        }
        if ($logo !== '') {
            $s['store_logo_url'] = $logo;
            $s['email_logo_url'] = $logo;
        }
        $confidentialitate = (int) $i->site['pagina_confidentialitate'];
        if ($confidentialitate > 0 && ($cale = $ctx->adrese->postare($confidentialitate)) !== null) {
            $s['cookie_banner_policy_url'] = $cale;
        }
        foreach ($i->urmarire as $k => $v) {
            if ($v === '') {
                continue;
            }
            $s[$k] = $v;
            // Corectura 1.7: pe drumul capturat doar ID-urile (GA, GTM, Clarity), fără fanioanele de pornire: nucleul nu pune
            // niciun tracker în pagini; trackerele pornesc doar după acordul vizitatorului (pasul 9).
            if ($ctx->capturat()) {
                continue;
            }
            if ($k === 'google_analytics_id') {
                $s['google_analytics_enabled'] = '1';
            } elseif ($k === 'microsoft_clarity_project_id') {
                $s['microsoft_clarity_enabled'] = '1';
            }
        }
        if ($ctx->capturat()) {
            // Bannerul de consimțământ e cel capturat (al site-ului); bannerul nucleului e oprit.
            $s['cookie_banner_enabled'] = '0';
        }
        foreach ((array) ($ctx->reguli['setari'] ?? []) as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z0-9_]{2,120}$/', $k) === 1 && is_scalar($v)) {
                $s[$k] = (string) $v;
            }
        }
        $this->setari = $s;
    }

    private function verificaMedia(Inventar $i): void
    {
        $lipsaPoze = [];
        foreach ($this->media['lipsa'] as $rel) {
            $a = $i->atasamentDupaFisier($rel);
            if ($a === null || $a['fisier'] === $rel) {
                $lipsaPoze[] = $rel;
            }
        }
        if ($lipsaPoze !== []) {
            $this->avertismente[] = count($lipsaPoze) . ' fișiere pomenite (atașamente sau din conținut) lipsesc din wp-content/uploads: '
                . implode(', ', array_slice($lipsaPoze, 0, 5)) . (count($lipsaPoze) > 5 ? ', …' : '');
        }
        $marimiLipsa = count($this->media['lipsa']) - count($lipsaPoze);
        if ($marimiLipsa > 0) {
            $this->info[] = $marimiLipsa . ' mărimi ale pozelor (făcute de WordPress) nu mai sunt pe disc; se folosesc celelalte';
        }
        if ($this->media['sarite'] !== []) {
            $this->info[] = count($this->media['sarite']) . ' fișiere sărite (' . implode(', ', array_slice($this->media['sarite'], 0, 3)) . (count($this->media['sarite']) > 3 ? ', …' : '') . ')';
        }
    }

    /** Planul ca date simple (raportul JSON), fără conținutul paginilor (doar mărimea lui). @return array<string, mixed> */
    public function raport(): array
    {
        $pagini = array_map(static function (array $p): array {
            $p['html'] = strlen((string) ($p['html'] ?? '')) . ' octeți';
            $p['css'] = strlen((string) ($p['css'] ?? '')) . ' octeți';
            $p['js'] = strlen((string) ($p['js'] ?? '')) . ' octeți';
            return $p;
        }, $this->pagini);
        return ['pagini' => $pagini, 'neimportate' => $this->neimportate, 'redirecturi' => $this->redirecturi, 'setari' => $this->setari,
            'harta_wp' => count($this->hartaWp) . ' rânduri', 'conflicte' => $this->conflicte,
            'meniu' => $this->meniu, 'design' => array_map(static fn (string $v): string => strlen($v) . ' octeți', $this->design),
            'media' => ['fisiere' => count($this->media['fisiere']), 'octeti' => $this->media['octeti'], 'lipsa' => $this->media['lipsa'], 'sarite' => $this->media['sarite']],
            'probleme' => $this->probleme, 'avertismente' => $this->avertismente, 'info' => $this->info, 'capturat' => $this->capturata?->raport(),
            'newsletter' => $this->newsletter?->raport(), 'magazin' => $this->magazin?->raport()];
    }
}

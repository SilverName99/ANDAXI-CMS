<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Pluginul `sertar_oferte` (cerut de proprietar pe 2 dec 2026; docs/PLUGINURI.md, „Sertar lateral „Oferte””): sertarul de pe
 * marginea din stânga a site-ului, ca plugin separat, cu setările lui (Produse → „Sertar oferte”).
 *
 *  - **Oferte** (implicit): produsele cu preț redus (prețul vechi tăiat) și, cu pluginul `oferte_bbd` pornit, loturile BBD
 *    (`BbdSidebarOffers::load`, același conținut și aceeași formă ca sertarul de până acum).
 *  - **Cadouri pe praguri** (doar cu pluginul `cadouri_checkout` pornit): cadourile active cu stoc, pe praguri („Peste 200 lei”),
 *    cu cât mai are de adăugat clientul pentru fiecare prag, după coșul lui, și linkul spre coș.
 *
 * Cu pluginul pornit, setările lui câștigă: bifa veche din Setări magazin (`store_bbd_sidebar_enabled`) nu mai contează. Fără
 * plugin (`configurare` = null), sertarul rămâne exact cel de până acum, al pluginului `oferte_bbd`. Cu setările implicite
 * (niciuna scrisă), sertarul e octet cu octet cel de până acum: titlul „Produse cu preț redus”, butonul „Oferte”, 10 produse.
 * Setările stau în `settings` (`sertar_oferte_*`); gol = implicit.
 */
final class SertarOferte
{
    public const PLUGIN = 'sertar_oferte';

    public const MODURI = ['oferte' => 'Oferte', 'cadouri' => 'Cadouri pe praguri'];
    public const TITLU_IMPLICIT = ['oferte' => 'Produse cu preț redus', 'cadouri' => 'Cadouri la comandă'];
    public const BUTON_IMPLICIT = ['oferte' => 'Oferte', 'cadouri' => 'Cadouri'];
    public const MAX_IMPLICIT = 10;
    public const MAX_PRODUSE = 24;
    public const MAX_TITLU = 80;
    public const MAX_BUTON = 20;
    public const MAX_TEXT = 80;
    /** Înălțimea sertarului deschis, în procente din înălțimea ecranului (0 = cea de până acum). */
    public const INALTIME_MIN = 30;
    public const INALTIME_MAX = 100;

    /**
     * Textele sertarului în modul „Cadouri pe praguri”, editabile din admin (gol = textul implicit). `{suma}` se înlocuiește cu
     * suma (scăpată), de exemplu „250 lei”.
     */
    /**
     * Culorile sertarului, alese din admin (gol = culoarea de până acum): cheia => [eticheta, culoarea implicită].
     */
    public const CULORI = [
        'buton' => ['Butonul de pe margine', '#16a34a'],
        'buton_text' => ['Textul butonului de pe margine', '#ffffff'],
        'cos' => ['Butonul „Vezi coșul”', '#2b8a57'],
        'cos_text' => ['Textul butonului „Vezi coșul”', '#ffffff'],
    ];

    public const TEXTE_CADOURI = [
        'prag' => ['Pragul unui cadou', 'Peste {suma}'],
        'prag_zero' => ['Cadourile fără prag', 'La orice comandă'],
        'lipsa' => ['Cât mai are de adăugat clientul', 'Mai adaugă {suma}'],
        'deblocat' => ['Pragul atins', 'Deblocat: îl alegi în coș'],
        'fara_descriere' => ['Sub cadourile fără descriere', 'Cadou la comandă'],
        'cos' => ['Butonul de jos', 'Vezi coșul'],
    ];

    /** Pluginul poate arăta sertarul (pornit; „se oprește” = nimic nou, deci nici sertarul lui). */
    public static function activ(): bool
    {
        return Plugins::permiteInceput(self::PLUGIN);
    }

    /** Modul „Cadouri pe praguri” se poate folosi (pluginul cadouri_checkout pornit)? */
    public static function cadouriDisponibile(): bool
    {
        return CadouriCheckout::activ();
    }

    /**
     * Setările scrise (normalizate), pentru admin: activ, modul, titlul și butonul scrise (gol = implicit), numărul maxim.
     *
     * @param array<string, mixed> $setari Settings::all
     * @return array{activ: bool, mod: string, titlu: string, buton: string, max: int, inaltime_desktop: int, inaltime_telefon: int,
     *     texte: array<string, string>, culori: array<string, string>}
     */
    public static function setari(array $setari): array
    {
        $mod = trim((string) ($setari['sertar_oferte_mod'] ?? ''));
        $max = trim((string) ($setari['sertar_oferte_max'] ?? ''));
        $texte = [];
        foreach (self::TEXTE_CADOURI as $cheie => $_) {
            $texte[$cheie] = CadouriCheckout::text($setari['sertar_oferte_text_' . $cheie] ?? '', self::MAX_TEXT);
        }
        return [
            'activ' => trim((string) ($setari['sertar_oferte_activ'] ?? '')) !== '0',
            'mod' => isset(self::MODURI[$mod]) ? $mod : 'oferte',
            'titlu' => CadouriCheckout::text($setari['sertar_oferte_titlu'] ?? '', self::MAX_TITLU),
            'buton' => CadouriCheckout::text($setari['sertar_oferte_buton'] ?? '', self::MAX_BUTON),
            'max' => ctype_digit($max) ? max(1, min(self::MAX_PRODUSE, (int) $max)) : self::MAX_IMPLICIT,
            'inaltime_desktop' => self::inaltime($setari['sertar_oferte_inaltime_desktop'] ?? ''),
            'inaltime_telefon' => self::inaltime($setari['sertar_oferte_inaltime_telefon'] ?? ''),
            'texte' => $texte,
            'culori' => self::culori($setari),
        ];
    }

    /**
     * Ce arată sertarul pe pagina de acum. null = pluginul nu e pornit: sertarul rămâne cel de până acum (al pluginului
     * oferte_bbd, cu bifa din Setări magazin). Altfel `afiseaza` (oprit din setări, sau modul cadourilor fără pluginul lor =
     * fără sertar), modul și textele de afișat (cu cele implicite ale modului).
     *
     * @param array<string, mixed> $setari Settings::all
     * @return array{afiseaza: bool, mod: string, titlu: string, buton: string, max: int, inaltime_desktop: int, inaltime_telefon: int,
     *     texte: array<string, string>, culori: array<string, string>}|null
     */
    public static function configurare(array $setari): ?array
    {
        if (!self::activ()) {
            return null;
        }
        $s = self::setari($setari);
        $afiseaza = $s['activ'] && ($s['mod'] !== 'cadouri' || self::cadouriDisponibile());
        return [
            'afiseaza' => $afiseaza,
            'mod' => $s['mod'],
            'titlu' => $s['titlu'] !== '' ? $s['titlu'] : self::TITLU_IMPLICIT[$s['mod']],
            'buton' => $s['buton'] !== '' ? $s['buton'] : self::BUTON_IMPLICIT[$s['mod']],
            'max' => $s['max'],
            'inaltime_desktop' => $s['inaltime_desktop'],
            'inaltime_telefon' => $s['inaltime_telefon'],
            'texte' => self::texte($s['texte']),
            'culori' => $s['culori'],
        ];
    }

    /** Înălțimea scrisă (procente din ecran, INALTIME_MIN–INALTIME_MAX); orice altceva (și gol) = 0, cea de până acum. */
    public static function inaltime(mixed $valoare): int
    {
        $text = trim(is_scalar($valoare) ? (string) $valoare : '');
        if (!ctype_digit($text)) {
            return 0;
        }
        return max(self::INALTIME_MIN, min(self::INALTIME_MAX, (int) $text));
    }

    /**
     * Textele de afișat: cele scrise, altfel cele implicite.
     *
     * @param array<string, string> $scrise
     * @return array<string, string>
     */
    public static function texte(array $scrise): array
    {
        $out = [];
        foreach (self::TEXTE_CADOURI as $cheie => [, $implicit]) {
            $t = trim((string) ($scrise[$cheie] ?? ''));
            $out[$cheie] = $t !== '' ? $t : $implicit;
        }
        return $out;
    }

    /** Un text cu `{suma}` înlocuit (textul și suma sunt scăpate de cine îl afișează: aici rezultatul e text simplu). */
    public static function cuSuma(string $text, string $suma): string
    {
        return str_replace('{suma}', $suma, $text);
    }

    /**
     * CSS-ul care face lista sertarului derulabilă și pe calculator: panoul e o coloană cât sertarul (max-height moștenit), iar
     * lista ia cât rămâne și se derulează (înainte, rândul grilei creștea cât conținutul și restul era tăiat, fără derulare).
     */
    public static function cssBaza(): string
    {
        return '.bv-bbd-sidebar__panel{display:flex;flex-direction:column;max-height:inherit;min-height:0;}'
            . '.bv-bbd-sidebar__panel>.bv-bbd-sidebar__list{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain;}';
    }

    /** O culoare scrisă ca #rrggbb sau #rgb (normalizată la #rrggbb, litere mici); orice altceva = ''. */
    public static function culoare(mixed $valoare): string
    {
        $text = strtolower(trim(is_scalar($valoare) ? (string) $valoare : ''));
        if (preg_match('/^#[0-9a-f]{6}$/', $text) === 1) {
            return $text;
        }
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $text, $m) === 1) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }
        return '';
    }

    /**
     * Culorile scrise (gol = cea de până acum).
     *
     * @param array<string, mixed> $setari Settings::all
     * @return array<string, string>
     */
    public static function culori(array $setari): array
    {
        $out = [];
        foreach (self::CULORI as $cheie => $_) {
            $out[$cheie] = self::culoare($setari['sertar_oferte_culoare_' . $cheie] ?? '');
        }
        return $out;
    }

    /**
     * CSS-ul culorilor alese (doar cele scrise; fără niciuna, '' și sertarul are culorile de până acum). Culorile sunt doar
     * #rrggbb (SertarOferte::culoare), deci nu pot ieși din regula CSS.
     */
    public static function cssCulori(array $conf): string
    {
        $c = [];
        foreach (self::CULORI as $cheie => $_) {
            $c[$cheie] = self::culoare($conf['culori'][$cheie] ?? '');
        }
        $css = '';
        if ($c['buton'] !== '' || $c['buton_text'] !== '') {
            $css .= '.bv-bbd-sidebar .bv-bbd-sidebar__handle{'
                . ($c['buton'] !== '' ? 'background:' . $c['buton'] . ' !important;' : '')
                . ($c['buton_text'] !== '' ? 'color:' . $c['buton_text'] . ' !important;' : '') . '}';
        }
        if ($c['cos'] !== '' || $c['cos_text'] !== '') {
            $css .= '.bv-bbd-sidebar .bv-sertar-cadouri__cos a{'
                . ($c['cos'] !== '' ? 'background:' . $c['cos'] . ';' : '')
                . ($c['cos_text'] !== '' ? 'color:' . $c['cos_text'] . ';' : '') . '}';
            if ($c['cos'] !== '') {
                $css .= '.bv-bbd-sidebar .bv-sertar-cadouri__cos a:focus-visible{outline-color:' . $c['cos'] . ';}';
            }
        }
        return $css;
    }

    /**
     * CSS-ul înălțimii alese (doar cu pluginul pornit și o înălțime scrisă; altfel '' și sertarul e cel de până acum). Pe calculator
     * sertarul deschis are înălțimea aleasă, pe telefon la fel; lista din el se derulează.
     */
    public static function cssInaltime(array $conf): string
    {
        $d = (int) ($conf['inaltime_desktop'] ?? 0);
        $t = (int) ($conf['inaltime_telefon'] ?? 0);
        if ($d <= 0 && $t <= 0) {
            return '';
        }
        $css = '';
        if ($d > 0) {
            $css .= '@media (min-width:769px){.bv-bbd-sidebar{height:' . $d . 'vh;height:' . $d . 'dvh;max-height:' . $d . 'vh;max-height:' . $d . 'dvh;}}';
        }
        if ($t > 0) {
            $css .= '@media (max-width:768px){.bv-bbd-sidebar{height:' . $t . 'vh;height:' . $t . 'dvh;max-height:' . $t . 'vh;max-height:' . $t . 'dvh;}'
                . '.bv-bbd-sidebar__list{max-height:none;}}';
        }
        return $css;
    }

    /**
     * Ofertele sertarului: produsele cu preț redus și, cu pluginul oferte_bbd pornit, loturile BBD.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function oferte(?PDO $db, int $max): array
    {
        return BbdSidebarOffers::load($db, $max, Plugins::permiteInceput('oferte_bbd'));
    }

    /**
     * Cadourile pe praguri, pentru coșul de acum: pragurile crescător, fiecare cu cadourile lui (active, în perioadă, cu stoc;
     * cel mult $max cadouri în total), cu cât mai lipsește (0 = deblocat). [] = niciun cadou de arătat (fără sertar).
     *
     * @param array<string, mixed> $setari Settings::all
     * @return list<array{prag: float, lipsa: float, cadouri: list<array<string, mixed>>}>
     */
    public static function praguri(?PDO $db, array $setari, int $max): array
    {
        if (!$db instanceof PDO || !CadouriCheckout::disponibil($db)) {
            return [];
        }
        $linii = [];
        $baza = 0.0;
        if (Cart::countItems() > 0) {
            try {
                $sumar = CheckoutCalculator::buildSummary($db, $setari);
                $linii = is_array($sumar['lines'] ?? null) ? $sumar['lines'] : [];
                $baza = CadouriCheckout::bazaPrag($sumar);
            } catch (Throwable) {
                $linii = [];
                $baza = 0.0;
            }
        }
        $cadouri = CadouriCheckout::cuStoc($db, CadouriCheckout::deArata($db), $linii);
        usort($cadouri, static fn (array $a, array $b): int => [(float) $a['prag'], (int) $a['ordine'], (int) $a['id']]
            <=> [(float) $b['prag'], (int) $b['ordine'], (int) $b['id']]);
        $praguri = [];
        foreach (array_slice($cadouri, 0, max(1, $max)) as $c) {
            $cheie = number_format((float) $c['prag'], 2, '.', '');
            if (!isset($praguri[$cheie])) {
                $prag = (float) $c['prag'];
                $praguri[$cheie] = ['prag' => $prag, 'lipsa' => CadouriCheckout::deblocat($baza, $prag) ? 0.0 : round(max(0.0, $prag - $baza), 2),
                    'cadouri' => []];
            }
            $praguri[$cheie]['cadouri'][] = $c;
        }
        return array_values($praguri);
    }

    /**
     * Partea din cheia cache-ului paginilor (ResponseCache): goală când sertarul nu arată cadourile pe praguri (cheia rămâne exact
     * cea de dinainte), altfel cadourile active în perioadă acum (id-urile). Paginile ținute sunt doar ale vizitatorilor fără coș
     * (pragurile întregi), iar o salvare din admin golește oricum cache-ul; rămânea doar trecerea timpului: un cadou care începe sau se
     * termină (`valabil_de` / `valabil_pana`) ar fi lipsit sau ar fi rămas în sertar până la expirarea paginii.
     *
     * @param array<string, mixed> $setari Settings::all
     */
    public static function cheieCache(array $setari): string
    {
        $conf = self::configurare($setari);
        if ($conf === null || !$conf['afiseaza'] || $conf['mod'] !== 'cadouri') {
            return '';
        }
        $config = require __DIR__ . '/../../config/app.php';
        $db = Database::connection((array) ($config['db'] ?? []));
        if (!$db instanceof PDO) {
            return '';
        }
        return '|sertar-cadouri:' . implode(',', array_map(static fn (array $c): int => (int) $c['id'], CadouriCheckout::deArata($db)));
    }

    /** O sumă scurtă pentru sertar: „200 lei”, „199,90 lei”. */
    public static function leiScurt(float $suma): string
    {
        return abs($suma - round($suma)) < 0.005 ? number_format($suma, 0, ',', '.') . ' lei' : CadouriCheckout::lei($suma);
    }
}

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
     * @return array{activ: bool, mod: string, titlu: string, buton: string, max: int}
     */
    public static function setari(array $setari): array
    {
        $mod = trim((string) ($setari['sertar_oferte_mod'] ?? ''));
        $max = trim((string) ($setari['sertar_oferte_max'] ?? ''));
        return [
            'activ' => trim((string) ($setari['sertar_oferte_activ'] ?? '')) !== '0',
            'mod' => isset(self::MODURI[$mod]) ? $mod : 'oferte',
            'titlu' => CadouriCheckout::text($setari['sertar_oferte_titlu'] ?? '', self::MAX_TITLU),
            'buton' => CadouriCheckout::text($setari['sertar_oferte_buton'] ?? '', self::MAX_BUTON),
            'max' => ctype_digit($max) ? max(1, min(self::MAX_PRODUSE, (int) $max)) : self::MAX_IMPLICIT,
        ];
    }

    /**
     * Ce arată sertarul pe pagina de acum. null = pluginul nu e pornit: sertarul rămâne cel de până acum (al pluginului
     * oferte_bbd, cu bifa din Setări magazin). Altfel `afiseaza` (oprit din setări, sau modul cadourilor fără pluginul lor =
     * fără sertar), modul și textele de afișat (cu cele implicite ale modului).
     *
     * @param array<string, mixed> $setari Settings::all
     * @return array{afiseaza: bool, mod: string, titlu: string, buton: string, max: int}|null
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
        ];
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

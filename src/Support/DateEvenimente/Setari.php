<?php

declare(strict_types=1);

namespace App\Support\DateEvenimente;

use App\Support\Settings;
use PDO;
use Throwable;

/**
 * Setarea pluginului „Date pentru evenimente” (`settings` → `date_evenimente`, JSON; docs/PLUGINURI.md):
 *
 *  - `etichete`: cheile datelor arătate ale unei linii din coș, din comandă și din emailuri (data, ora, nota); implicit cele ale
 *    pluginului WooCommerce de pe site-urile mutate („Selected Date”, „Selected Time”, „Date Note”), ca liniile comenzilor vechi și
 *    cele noi să arate la fel; se schimbă din „Evenimente” → „Setări”;
 *  - `texte`: eticheta listei de pe pagina produsului și primul ei rând, textele ferestrei calendarului (le scrie importul din
 *    setările pluginului WooCommerce, `wcpc_settings`);
 *  - `categorii_wp`: id-ul categoriei de pe site → id-ul termenului WordPress (scris de import): filtrul calendarului și
 *    `category_ids` din `data-events` folosesc id-urile WordPress, ca în pagina capturată.
 *
 * Un JSON scris de mână e adus în forma lui (curata): texte scurte, fără `<` și `>`, o etichetă care nu începe cu „_” (cheile cu
 * „_” sunt ascunse clientului).
 */
final class Setari
{
    public const CHEIE = 'date_evenimente';

    public const IMPLICITE = [
        'etichete' => ['data' => 'Selected Date', 'ora' => 'Selected Time', 'nota' => 'Date Note'],
        'texte' => [
            'lista_eticheta' => 'Selectează data',
            'lista_gol' => 'Alege o dată…',
            'buton' => 'Vezi evenimentul',
            'alege_produs' => 'Evenimente',
            'alege_indiciu' => 'Alege evenimentul:',
            'eticheta_data' => 'Data',
            'eticheta_ora' => 'Program',
            'eticheta_pret' => 'Preț',
        ],
        'categorii_wp' => [],
    ];

    /** Lungimea maximă a unui text. */
    private const MAX = 120;

    private static ?array $cache = null;

    /** @return array{etichete: array<string, string>, texte: array<string, string>, categorii_wp: array<int, int>} */
    public static function toate(?PDO $db): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $s = self::IMPLICITE;
        if ($db instanceof PDO) {
            try {
                $j = json_decode((string) (Settings::all($db)[self::CHEIE] ?? ''), true);
                if (is_array($j)) {
                    $s = self::curata($j);
                }
            } catch (Throwable) {
            }
        }
        return self::$cache = $s;
    }

    /** Eticheta unei date arătate (`data`, `ora`, `nota`). */
    public static function eticheta(?PDO $db, string $cheie): string
    {
        return (string) (self::toate($db)['etichete'][$cheie] ?? self::IMPLICITE['etichete'][$cheie] ?? $cheie);
    }

    /** Un text (`lista_eticheta`, `lista_gol`, `buton`…). */
    public static function text(?PDO $db, string $cheie): string
    {
        return (string) (self::toate($db)['texte'][$cheie] ?? self::IMPLICITE['texte'][$cheie] ?? '');
    }

    /**
     * Id-ul unei categorii a site-ului în calendar: al termenului WordPress din care a venit (importul), altfel id-ul ei de pe site
     * plus un milion (o categorie făcută pe site după mutare nu se poate întâlni cu un id WordPress mic).
     */
    public static function idCategorie(?PDO $db, int $idSite): int
    {
        return self::toate($db)['categorii_wp'][$idSite] ?? 1000000 + $idSite;
    }

    /** Scrie setarea (adusă în formă). @param array<string, mixed> $s */
    public static function salveaza(PDO $db, array $s): void
    {
        $c = self::curata($s);
        $json = (string) json_encode(['etichete' => $c['etichete'], 'texte' => $c['texte'], 'categorii_wp' => (object) array_map('intval', $c['categorii_wp'])],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Settings::save($db, [self::CHEIE => $json]);
        self::$cache = null;
    }

    /** Uită setarea citită. */
    public static function reseteaza(): void
    {
        self::$cache = null;
    }

    /**
     * @param array<string, mixed> $s
     * @return array{etichete: array<string, string>, texte: array<string, string>, categorii_wp: array<int, int>}
     */
    public static function curata(array $s): array
    {
        $r = self::IMPLICITE;
        foreach (['etichete', 'texte'] as $grup) {
            $in = is_array($s[$grup] ?? null) ? $s[$grup] : [];
            foreach (self::IMPLICITE[$grup] as $k => $implicit) {
                $v = is_string($in[$k] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $in[$k])) : '';
                $bun = $v !== '' && mb_strlen($v) <= self::MAX && preg_match('/[<>]/', $v) !== 1 && ($grup !== 'etichete' || !str_starts_with($v, '_'));
                $r[$grup][$k] = $bun ? $v : $implicit;
            }
        }
        $harta = [];
        foreach (is_array($s['categorii_wp'] ?? null) ? $s['categorii_wp'] : [] as $site => $wp) {
            if (preg_match('/^\d{1,10}$/D', (string) $site) === 1 && (is_int($wp) || (is_string($wp) && preg_match('/^\d{1,19}$/D', $wp) === 1)) && (int) $wp > 0) {
                $harta[(int) $site] = (int) $wp;
            }
        }
        $r['categorii_wp'] = $harta;
        return $r;
    }
}

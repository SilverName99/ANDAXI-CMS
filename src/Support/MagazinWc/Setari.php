<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\Settings;
use PDO;
use Throwable;

/**
 * Setările magazinului în forma WooCommerce (pista G; docs/MAGAZIN-WC.md, „G. Magazinul, partea 1”): formatul prețului, mărimea
 * miniaturilor, adresele paginilor magazinului, coșului și checkout-ului (și ale termenilor și confidențialității, pista L),
 * redirecționarea după adăugare. Le scrie importul
 * WordPress din opțiunile WooCommerce (ScriereWooCommerce, setarea `magazin_wc`, JSON); un site fără ele are valorile
 * implicite ale WooCommerce. Citite o dată pe cerere.
 */
final class Setari
{
    /** Cheia din `settings` (JSON). */
    public const CHEIE = 'magazin_wc';

    /** Valorile implicite ale unei instalări WooCommerce (cu leul și adresele românești ale paginilor). */
    public const IMPLICITE = [
        'zecimale' => 2,
        'sep_zecimale' => '.',
        'sep_mii' => ',',
        // `left`, `right`, `left_space`, `right_space` (woocommerce_currency_pos)
        'pozitie' => 'left',
        'simbol' => 'lei',
        'miniatura_latime' => 300,
        // `1:1`, `custom` (cu miniatura_raport, implicit 4:3, ca WooCommerce), `uncropped`
        'miniatura_decupare' => '1:1',
        'miniatura_raport' => [4, 3],
        'pagina_magazin' => '/',
        'pagina_cos' => '/cos/',
        'pagina_checkout' => '/checkout/',
        'pagina_cont' => '/my-account/',
        // Paginile termenilor și a politicii de confidențialitate (linkurile din finalizarea comenzii, pista L); goale fără ele.
        'pagina_termeni' => '',
        'pagina_confidentialitate' => '',
        'redirect_dupa_adaugare' => false,
        'cupoane' => true,
    ];

    private static ?array $cache = null;

    /** @return array<string, mixed> */
    public static function toate(?PDO $db): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $s = self::IMPLICITE;
        if ($db instanceof PDO) {
            try {
                $setari = Settings::all($db);
                $j = json_decode((string) ($setari['magazin_wc'] ?? ''), true);
                if (is_array($j)) {
                    $s = self::curata($j + $s);
                }
            } catch (Throwable) {
            }
        }
        return self::$cache = $s;
    }

    /** O valoare. */
    public static function get(?PDO $db, string $cheie): mixed
    {
        return self::toate($db)[$cheie] ?? self::IMPLICITE[$cheie] ?? null;
    }

    /** Uită setările citite (testele, după o schimbare în bază). */
    public static function reseteaza(): void
    {
        self::$cache = null;
    }

    /**
     * Valorile citite din JSON, aduse în forma lor (un JSON scris de mână nu poate pune altceva): numere, separatori de un caracter
     * scurt, poziția din listă, adresele locale (`/…/`).
     *
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    public static function curata(array $s): array
    {
        $r = self::IMPLICITE;
        $r['zecimale'] = max(0, min(4, (int) ($s['zecimale'] ?? 2)));
        foreach (['sep_zecimale', 'sep_mii'] as $k) {
            $v = (string) ($s[$k] ?? self::IMPLICITE[$k]);
            $r[$k] = mb_strlen($v) <= 3 && !preg_match('/[<>&"\']/', $v) ? $v : self::IMPLICITE[$k];
        }
        $r['pozitie'] = in_array($s['pozitie'] ?? '', ['left', 'right', 'left_space', 'right_space'], true) ? $s['pozitie'] : 'left';
        $simbol = (string) ($s['simbol'] ?? 'lei');
        $r['simbol'] = mb_strlen($simbol) <= 10 && !preg_match('/[<>]/', $simbol) ? $simbol : 'lei';
        $r['miniatura_latime'] = max(16, min(2000, (int) ($s['miniatura_latime'] ?? 300)));
        $r['miniatura_decupare'] = in_array($s['miniatura_decupare'] ?? '', ['1:1', 'custom', 'uncropped'], true) ? $s['miniatura_decupare'] : '1:1';
        $raport = is_array($s['miniatura_raport'] ?? null) ? array_values($s['miniatura_raport']) : self::IMPLICITE['miniatura_raport'];
        $r['miniatura_raport'] = [max(1, (int) ($raport[0] ?? 1)), max(1, (int) ($raport[1] ?? 1))];
        foreach (['pagina_magazin', 'pagina_cos', 'pagina_checkout', 'pagina_cont'] as $k) {
            $v = (string) ($s[$k] ?? self::IMPLICITE[$k]);
            // O cale locală, fără segmente „.” sau „..”.
            $r[$k] = preg_match('#^/(?:[A-Za-z0-9._~%-]+/)*$#', $v) === 1 && preg_match('#/\.\.?/#', $v) !== 1 ? $v : self::IMPLICITE[$k];
        }
        foreach (['pagina_termeni', 'pagina_confidentialitate'] as $k) {
            $v = (string) ($s[$k] ?? '');
            $r[$k] = $v === '/' || (preg_match('#^/(?:[A-Za-z0-9._~%-]+/)+$#', $v) === 1 && preg_match('#/\.\.?/#', $v) !== 1) ? $v : '';
        }
        $r['redirect_dupa_adaugare'] = (bool) ($s['redirect_dupa_adaugare'] ?? false);
        $r['cupoane'] = (bool) ($s['cupoane'] ?? true);
        return $r;
    }
}

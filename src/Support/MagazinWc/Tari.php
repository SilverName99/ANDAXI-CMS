<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\WordPressDumpReader;

/**
 * Țările și județele formularului de facturare (pista L; docs/MAGAZIN-WC.md, „L. Checkout-ul și contul”): țara se alege din lista
 * ISO 3166-1 (numele în română din ICU, cu extensia intl, altfel câteva nume scrise aici și codul pentru rest), județul României
 * din lista WooCommerce (WordPressDumpReader::JUDETE), iar al altei țări se scrie de mână. În comandă rămâne ca la importul
 * comenzilor WooCommerce (pista D): numele județului pentru România, „<regiune>, <cod țară>” pentru altă țară.
 */
final class Tari
{
    /** Codurile ISO 3166-1 alpha-2 (fără cele rezervate). */
    public const CODURI = [
        'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ', 'BA', 'BB', 'BD', 'BE', 'BF', 'BG', 'BH',
        'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BV', 'BW', 'BY', 'BZ', 'CA', 'CC', 'CD', 'CF', 'CG', 'CH', 'CI', 'CK', 'CL',
        'CM', 'CN', 'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ', 'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ', 'EC', 'EE', 'EG', 'EH', 'ER', 'ES', 'ET',
        'FI', 'FJ', 'FK', 'FM', 'FO', 'FR', 'GA', 'GB', 'GD', 'GE', 'GF', 'GG', 'GH', 'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GS', 'GT', 'GU',
        'GW', 'GY', 'HK', 'HM', 'HN', 'HR', 'HT', 'HU', 'ID', 'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT', 'JE', 'JM', 'JO', 'JP', 'KE',
        'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY', 'KZ', 'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY', 'MA', 'MC',
        'MD', 'ME', 'MF', 'MG', 'MH', 'MK', 'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ', 'NA', 'NC',
        'NE', 'NF', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ', 'OM', 'PA', 'PE', 'PF', 'PG', 'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS', 'PT',
        'PW', 'PY', 'QA', 'RE', 'RO', 'RS', 'RU', 'RW', 'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI', 'SJ', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR',
        'SS', 'ST', 'SV', 'SX', 'SY', 'SZ', 'TC', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO', 'TR', 'TT', 'TV', 'TW', 'TZ', 'UA',
        'UG', 'UM', 'US', 'UY', 'UZ', 'VA', 'VC', 'VE', 'VG', 'VI', 'VN', 'VU', 'WF', 'WS', 'YE', 'YT', 'ZA', 'ZM', 'ZW',
    ];

    /** Numele în română ale țărilor apropiate, când extensia intl lipsește (restul apar cu codul). */
    private const NUME_FARA_INTL = [
        'RO' => 'România', 'MD' => 'Republica Moldova', 'AT' => 'Austria', 'BE' => 'Belgia', 'BG' => 'Bulgaria', 'CA' => 'Canada', 'CH' => 'Elveția',
        'CY' => 'Cipru', 'CZ' => 'Cehia', 'DE' => 'Germania', 'DK' => 'Danemarca', 'ES' => 'Spania', 'FI' => 'Finlanda', 'FR' => 'Franța',
        'GB' => 'Regatul Unit', 'GR' => 'Grecia', 'HU' => 'Ungaria', 'IE' => 'Irlanda', 'IL' => 'Israel', 'IT' => 'Italia', 'NL' => 'Țările de Jos',
        'NO' => 'Norvegia', 'PL' => 'Polonia', 'PT' => 'Portugalia', 'SE' => 'Suedia', 'UA' => 'Ucraina', 'US' => 'Statele Unite ale Americii',
    ];

    /** @var array<string, string>|null */
    private static ?array $lista = null;

    /**
     * Țările formularului (codul => numele), România întâi, apoi restul în ordinea numelui.
     *
     * @return array<string, string>
     */
    public static function lista(): array
    {
        if (self::$lista !== null) {
            return self::$lista;
        }
        $nume = [];
        foreach (self::CODURI as $cod) {
            $nume[$cod] = self::nume($cod);
        }
        $ro = ['RO' => $nume['RO']];
        unset($nume['RO']);
        if (class_exists(\Collator::class)) {
            $c = new \Collator('ro_RO');
            uasort($nume, static fn (string $a, string $b): int => (int) $c->compare($a, $b));
        } else {
            asort($nume, SORT_STRING | SORT_FLAG_CASE);
        }
        return self::$lista = $ro + $nume;
    }

    /** Numele unei țări (codul ISO), în română. */
    public static function nume(string $cod): string
    {
        $cod = strtoupper($cod);
        if (class_exists(\Locale::class)) {
            $n = \Locale::getDisplayRegion('-' . $cod, 'ro');
            if (is_string($n) && $n !== '' && $n !== $cod) {
                return $n;
            }
        }
        return self::NUME_FARA_INTL[$cod] ?? $cod;
    }

    public static function exista(string $cod): bool
    {
        return in_array(strtoupper($cod), self::CODURI, true);
    }

    /** Județele României (codul WooCommerce => numele). @return array<string, string> */
    public static function judete(): array
    {
        return WordPressDumpReader::JUDETE;
    }

    /**
     * Județul cum se scrie în comandă (ca la importul comenzilor WooCommerce): numele județului pentru România (din cod), altfel
     * „<regiune>, <cod țară>” (sau doar codul țării, fără regiune).
     */
    public static function judetComanda(string $tara, string $judet): string
    {
        $tara = strtoupper(trim($tara));
        if ($tara === '' || $tara === 'RO') {
            return self::judete()[strtoupper(trim($judet))] ?? trim($judet);
        }
        return trim($judet) !== '' ? trim($judet) . ', ' . $tara : $tara;
    }

    /**
     * Țara și județul (codul) dintr-un județ scris în comandă sau în adresa contului (invers lui judetComanda): „Cluj” → [RO, CJ],
     * „Bavaria, DE” → [DE, Bavaria].
     *
     * @return array{0: string, 1: string}
     */
    public static function dinJudet(string $scris): array
    {
        $scris = trim($scris);
        if (preg_match('/^(.*?),\s*([A-Z]{2})$/u', $scris, $m) === 1 && $m[2] !== 'RO' && self::exista($m[2])) {
            return [$m[2], trim($m[1])];
        }
        // Doar codul unei țări (fără regiune): județele se scriu cu numele lor, deci un cod de două litere e al țării (și când e și codul
        // unui județ, ca GR, AR, BR).
        if (preg_match('/^[A-Z]{2}$/', $scris) === 1 && $scris !== 'RO' && self::exista($scris)) {
            return [$scris, ''];
        }
        $cod = array_search(mb_strtolower($scris), array_map('mb_strtolower', self::judete()), true);
        return ['RO', is_string($cod) ? $cod : ''];
    }
}

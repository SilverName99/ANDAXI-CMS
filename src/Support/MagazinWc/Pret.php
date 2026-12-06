<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use PDO;

/**
 * Prețurile și textele în forma WooCommerce (pista G): `wc_price` (markupul sumei, cu formatul magazinului din Setari) și titlul
 * unui produs ca în notificările WooCommerce (`get_the_title`, cu wptexturize pe liniuțe, puncte de suspensie și apostrof).
 */
final class Pret
{
    /** Markupul unei sume, ca `wc_price()` (aceeași poziție a simbolului, aceiași separatori și zecimale ca magazinul). */
    public static function html(?PDO $db, float $suma): string
    {
        $s = Setari::toate($db);
        $negativ = $suma < 0;
        $numar = number_format(abs($suma), (int) $s['zecimale'], (string) $s['sep_zecimale'], (string) $s['sep_mii']);
        $simbol = '<span class="woocommerce-Price-currencySymbol" translate="no" dir="auto">' . htmlspecialchars((string) $s['simbol'], ENT_QUOTES, 'UTF-8') . '</span>';
        $numarHtml = htmlspecialchars($numar, ENT_QUOTES, 'UTF-8');
        $format = match ($s['pozitie']) {
            'right' => $numarHtml . $simbol,
            'left_space' => $simbol . '&nbsp;' . $numarHtml,
            'right_space' => $numarHtml . '&nbsp;' . $simbol,
            default => $simbol . $numarHtml,
        };
        return '<span class="woocommerce-Price-amount amount"><bdi>' . ($negativ ? '-' : '') . $format . '</bdi></span>';
    }

    /** Suma ca text simplu (fără markup), ca în JSON-LD și în coșul plutitor: „999” cu zecimalele magazinului, punct zecimal. */
    public static function simplu(?PDO $db, float $suma): string
    {
        $z = (int) Setari::get($db, 'zecimale');
        $t = number_format($suma, $z, '.', '');
        return $t;
    }

    /**
     * Titlul unui produs ca `get_the_title()` (scăpat, cu wptexturize pe ce apare în titluri: „ - ” → „ &#8211; ”, „--” → „&#8212;”,
     * „...” → „&#8230;”, apostroful → „&#8217;”), ca în notificarea adăugării în coș.
     */
    public static function titlu(string $nume): string
    {
        $t = htmlspecialchars($nume, ENT_NOQUOTES, 'UTF-8');
        $t = str_replace('&amp;', '&#038;', $t);
        $t = str_replace(['...', ' -- ', ' - ', '--'], ['&#8230;', ' &#8212; ', ' &#8211; ', '&#8212;'], $t);
        $t = (string) preg_replace("/(?<=\\w)'(?=\\w)/u", '&#8217;', $t);
        return $t;
    }

    /** Un text pentru un atribut sau un nod text, scăpat ca `esc_attr`/`esc_html`. */
    public static function e(string $t): string
    {
        return htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

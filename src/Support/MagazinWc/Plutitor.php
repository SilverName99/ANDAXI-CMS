<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use PDO;

/**
 * Coșul plutitor (pista G): datele pe care scriptul lui (`wc/v1/cos-plutitor.js`) le pune în panoul din colțul paginii, în forma
 * pluginului de coș plutitor al site-ului capturat (`fcwc-*`): numărul de bucăți, subtotalul, totalul și conținutul panoului
 * (rândurile cu poza, numele, prețul, „Elimină”, subtotalul rândului; rezumatul cu cupoanele; „Coșul tău” și „Checkout”), cu
 * textele răspunsului `get_cart_floating` capturat. Paginile capturate au panoul gol (stau în cache); scriptul îl construiește din
 * aceste date, element cu element (runtime-ul compat nu construiește HTML din text), deci aici sunt doar date, nu markup.
 *
 * Un preț e `{inainte, simbol, dupa}`: textul dinaintea simbolului (numărul și spațiul fix, după poziția monedei), simbolul și
 * textul de după, ca `wc_price` fără `<bdi>` și fără `translate` (forma răspunsului capturat).
 */
final class Plutitor
{
    /** Textele panoului (ale răspunsului capturat al pluginului). */
    public const TEXTE = ['gol' => 'Coșul tău este gol.', 'cantitate' => 'Quantity', 'elimina' => 'Elimină', 'elimina_eticheta' => 'Remove item',
        'subtotal' => 'Subtotal', 'cupon' => 'Cupon:', 'total' => 'Total', 'cos' => 'Coșul tău', 'checkout' => 'Checkout'];

    /**
     * @param array<string, mixed> $cos Cos::din (rândurile, cupoanele)
     * @param list<string>|null $scoase mesajele rândurilor și cupoanelor scoase din coș la citire (și al stocului)
     * @return array{count: int, subtotal: array<string, string>, total: array<string, string>, panou: array<string, mixed>}
     */
    public static function date(PDO $db, array &$cos, ?array &$scoase = null): array
    {
        $l = Cos::linii($db, $cos);
        $t = Cos::totaluri($db, $cos, $l['linii']);
        $scoase = array_merge($l['scoase'], $t['scoase']);
        return ['count' => Cos::numar($cos), 'subtotal' => self::pret($db, $t['subtotal']), 'total' => self::pret($db, $t['total']),
            'panou' => self::panou($db, $l['linii'], $t)];
    }

    /**
     * Conținutul panoului (`.fcwc-panel-content`), ca date.
     *
     * @param list<array<string, mixed>> $linii
     * @param array<string, mixed> $t Cos::totaluri
     * @return array<string, mixed>
     */
    public static function panou(?PDO $db, array $linii, array $t): array
    {
        $s = Setari::toate($db);
        $randuri = [];
        foreach ($linii as $l) {
            $p = $l['produs'];
            $m = Produse::miniatura($db, $p);
            $randuri[] = ['cheie' => (string) $l['cheie'], 'nume' => (string) $p['name'], 'adresa' => Produse::adresa($p),
                'imagine' => $m === null ? null : ['src' => $m['url'], 'latime' => $m['latime'], 'inaltime' => $m['inaltime']],
                'pret' => self::pret($db, (float) $l['pret']), 'subtotal' => self::pret($db, (float) $l['subtotal'])];
        }
        $cupoane = [];
        foreach ((array) ($t['cupoane'] ?? []) as $c) {
            $cupoane[] = ['cod' => (string) $c['cod'], 'suma' => self::pret($db, (float) $c['suma'])];
        }
        return ['randuri' => $randuri, 'cupoane' => $cupoane, 'subtotal' => self::pret($db, (float) ($t['subtotal'] ?? 0)),
            'total' => self::pret($db, (float) ($t['total'] ?? 0)), 'cos' => (string) $s['pagina_cos'], 'checkout' => (string) $s['pagina_checkout'],
            'texte' => self::TEXTE];
    }

    /**
     * Un preț în părțile lui (`wc_price` al setărilor site-ului): textul dinaintea simbolului, simbolul, textul de după.
     *
     * @return array{inainte: string, simbol: string, dupa: string}
     */
    public static function pret(?PDO $db, float $suma): array
    {
        $s = Setari::toate($db);
        // Semnul stă înaintea întregului preț (și a simbolului din stânga), ca în wc_price.
        $semn = $suma < 0 ? '-' : '';
        $numar = number_format(abs($suma), (int) $s['zecimale'], (string) $s['sep_zecimale'], (string) $s['sep_mii']);
        $nbsp = "\u{00A0}";
        return match ($s['pozitie']) {
            'right' => ['inainte' => $semn . $numar, 'simbol' => (string) $s['simbol'], 'dupa' => ''],
            'right_space' => ['inainte' => $semn . $numar . $nbsp, 'simbol' => (string) $s['simbol'], 'dupa' => ''],
            'left_space' => ['inainte' => $semn, 'simbol' => (string) $s['simbol'], 'dupa' => $nbsp . $numar],
            default => ['inainte' => $semn, 'simbol' => (string) $s['simbol'], 'dupa' => $numar],
        };
    }
}

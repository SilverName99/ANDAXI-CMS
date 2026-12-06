<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

/**
 * Notificările WooCommerce (pista G): mesajele de după o acțiune (produsul adăugat, coșul actualizat, cuponul aplicat, o eroare),
 * ținute în coș (Cos, `notificari`) până la următoarea pagină a coșului și randate în markupul WooCommerce (`wc_print_notices`:
 * `woocommerce-message`, `woocommerce-error`, `woocommerce-info`, în `woocommerce-notices-wrapper`). Textul unei notificări e
 * HTML scris de cod (cu numele produselor scăpate), nu date ale vizitatorului.
 */
final class Notificari
{
    public const TIPURI = ['success', 'error', 'notice'];
    private const MAX = 10;

    /** @return list<array{tip: string, html: string}> */
    public static function curata(mixed $n): array
    {
        $r = [];
        foreach (is_array($n) ? $n : [] as $x) {
            if (is_array($x) && in_array($x['tip'] ?? '', self::TIPURI, true) && is_string($x['html'] ?? null) && count($r) < self::MAX) {
                $r[] = ['tip' => $x['tip'], 'html' => $x['html']];
            }
        }
        return $r;
    }

    /** Pune o notificare în coadă (una identică deja în coadă nu se mai pune, ca wc_add_notice cu același mesaj). */
    public static function adauga(array &$cos, string $tip, string $html): void
    {
        if (in_array(['tip' => $tip, 'html' => $html], $cos['notificari'], true)) {
            return;
        }
        if (in_array($tip, self::TIPURI, true) && count($cos['notificari']) < self::MAX) {
            $cos['notificari'][] = ['tip' => $tip, 'html' => $html];
        }
    }

    /**
     * Markupul notificărilor (ca `wc_print_notices()` în `woocommerce-notices-wrapper`): un wrapper gol fără notificări, altfel
     * erorile, apoi succesele, apoi informările, fiecare fel în șablonul lui.
     *
     * @param list<array{tip: string, html: string}> $notificari
     */
    public static function html(array $notificari): string
    {
        if ($notificari === []) {
            return '<div class="woocommerce-notices-wrapper"></div>';
        }
        return '<div class="woocommerce-notices-wrapper">' . self::doar($notificari) . '</div>';
    }

    /** Doar notificările (fără wrapper), ca `wc_print_notices( true )`. @param list<array{tip: string, html: string}> $notificari */
    public static function doar(array $notificari): string
    {
        $o = '';
        $pe = static fn (string $tip): array => array_values(array_filter($notificari, static fn (array $n): bool => $n['tip'] === $tip));
        if (($erori = $pe('error')) !== []) {
            $o .= "\n\t<ul class=\"woocommerce-error\" role=\"alert\">\n";
            foreach ($erori as $n) {
                $o .= "\t\t\t<li>\n\t\t\t" . $n['html'] . "\t\t</li>\n";
            }
            $o .= "\t</ul>\n";
        }
        foreach ($pe('success') as $n) {
            $o .= "\n\t<div class=\"woocommerce-message\" role=\"alert\">\n\t\t" . $n['html'] . "\t</div>\n";
        }
        foreach ($pe('notice') as $n) {
            $o .= "\n\t<div class=\"woocommerce-info\" role=\"status\">\n\t\t" . $n['html'] . "\t</div>\n";
        }
        return $o;
    }
}

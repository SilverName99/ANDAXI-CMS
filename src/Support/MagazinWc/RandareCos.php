<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\CadruCapturat\ContextRegiune;
use App\Support\CadruCapturat\Randator;
use PDO;

/**
 * Regiunile paginii coșului (pista G; docs/MAGAZIN-WC.md, „G. Magazinul, partea 1”), în markupul modulelor Divi ale coșului
 * WooCommerce, ca în captură (coșul gol și coșul cu un produs):
 *
 *  - `wc:cos_notificari`: notificările (`woocommerce-notices-wrapper`) și, la coșul gol, mesajul coșului gol cu „Înapoi la magazin”;
 *  - `wc:cos_produse`: formularul coșului (rândurile, cantitățile, cuponul, „Actualizează coșul”); gol la coșul gol, iar clasa
 *    modulului primește atunci `et_pb_wc_cart_empty` (modul `atribut`, pe `class`);
 *  - `wc:cos_totaluri`: totalurile (subtotalul, cupoanele, totalul, „Continuă cu finalizarea comenzii”); la fel, gol și cu clasa;
 *  - `wc:cos_gol`: doar mesajul coșului gol (pentru un document care îl are separat).
 *
 * Datele: la o cerere, vederea coșului pregătită de controller (MagazinWcController::cos: rândurile, totalurile și notificările,
 * scoase o dată din sesiune), altfel coșul din sesiune (doar citit); la dovadă, starea capturii (`cos`: rândurile cu id-ul
 * WooCommerce și cantitatea; `notificari`). Spațiile din jurul interiorului (cele ale modulului Divi) sunt cele capturate.
 */
final class RandareCos implements Randator
{
    /** Vederea coșului pentru cererea curentă (pusă de controller înaintea randării). @var array<string, mixed>|null */
    private static ?array $vedere = null;

    /** @param array{linii: list<array<string, mixed>>, totaluri: array<string, mixed>, notificari: list<array{tip: string, html: string}>} $vedere */
    public static function pregateste(?array $vedere): void
    {
        self::$vedere = $vedere;
    }

    public function randeaza(ContextRegiune $ctx): string
    {
        $db = $ctx->db;
        $v = $this->vedere($ctx);
        $gol = $v['linii'] === [];
        if ($ctx->mod() === 'atribut') {
            return self::clasa($ctx->capturat(), $ctx->regiune(), $gol);
        }
        [$inainte, $dupa] = self::margini($ctx->capturat());
        $s = Setari::toate($db);
        $continut = match ($ctx->regiune()) {
            'wc:cos_notificari' => Notificari::html($v['notificari']) . ($gol ? self::gol($s) : ''),
            'wc:cos_gol' => $gol ? self::gol($s) : '',
            'wc:cos_produse' => $gol ? '' : self::produse($db, $v['linii'], $s, $v['jeton'] ?? ''),
            'wc:cos_totaluri' => $gol ? '' : self::totaluri($db, $v['totaluri'], $s),
            default => '',
        };
        return $inainte . $continut . $dupa;
    }

    public function normalizari(): array
    {
        return ['quantity_uniqid', 'nonce:woocommerce-cart-nonce', 'nonce:_wpnonce', 'cheie_cos'];
    }

    /**
     * Vederea coșului: pregătită de controller, sau din starea capturii (dovada), sau citită din sesiune.
     *
     * @return array{linii: list<array<string, mixed>>, totaluri: array<string, mixed>, notificari: list<array{tip: string, html: string}>, jeton?: string}
     */
    private function vedere(ContextRegiune $ctx): array
    {
        if (!$ctx->laDovada() && self::$vedere !== null) {
            return self::$vedere;
        }
        $db = $ctx->db;
        if ($ctx->laDovada()) {
            $stare = (array) $ctx->stare();
            $cos = ['randuri' => [], 'eliminate' => [], 'cupoane' => array_values(array_filter((array) ($stare['cupoane'] ?? []), 'is_string')),
                'notificari' => Notificari::curata($stare['notificari'] ?? [])];
            foreach ((array) ($stare['cos'] ?? []) as $r) {
                if (is_array($r) && (int) ($r['id'] ?? 0) > 0) {
                    $date = is_array($r['date'] ?? null) ? $r['date'] : [];
                    $cos['randuri'][Cos::cheie((int) $r['id'], $date)] = ['id' => (int) $r['id'], 'cant' => max(1, (int) ($r['cant'] ?? 1)), 'date' => $date];
                }
            }
        } else {
            $cos = Cos::din($ctx->sesiune());
        }
        if (!$db instanceof PDO) {
            return ['linii' => [], 'totaluri' => [], 'notificari' => []];
        }
        // La dovadă, rândurile capturii au doar datele arătate (fără id-ul datei, pista K): data nu se verifică din nou.
        $l = Cos::linii($db, $cos, null, !$ctx->laDovada());
        $t = Cos::totaluri($db, $cos, $l['linii']);
        return ['linii' => $l['linii'], 'totaluri' => $t, 'notificari' => $cos['notificari'], 'jeton' => Jeton::wp('woocommerce-cart')];
    }

    /** Spațiile capturate din jurul interiorului (ale modulului Divi): ce e înaintea primului caracter și după ultimul rând. @return array{0: string, 1: string} */
    public static function margini(string $capturat): array
    {
        $dupa = preg_match('/\n[\t ]*$/', $capturat, $m) === 1 ? $m[0] : '';
        $rest = substr($capturat, 0, strlen($capturat) - strlen($dupa));
        $inainte = preg_match('/^\s*/', $rest, $m2) === 1 ? $m2[0] : '';
        if ($inainte === $rest) {
            // Un interior gol: totul e spațiu; rândul de după e al închiderii modulului.
            return [$rest, $dupa];
        }
        // Un interior plin: doar spațiile până la primul rând nou rămân ale modulului (restul sunt ale conținutului).
        $poz = strpos($inainte, "\n", 1);
        return [$poz === false ? $inainte : substr($inainte, 0, $poz), $dupa];
    }

    /**
     * Clasa unui modul al coșului: cu `et_pb_wc_cart_empty` la coșul gol (pusă unde o pune Divi: la produse înaintea lui
     * `et_pb_row_layout_…`, la totaluri după `woocommerce-cart`), fără ea la coșul plin.
     */
    public static function clasa(string $capturat, string $regiune, bool $gol): string
    {
        $clase = preg_split('/ /', $capturat) ?: [];
        $are = in_array('et_pb_wc_cart_empty', $clase, true);
        if ($gol === $are) {
            return $capturat;
        }
        if (!$gol) {
            $i = array_search('et_pb_wc_cart_empty', $clase, true);
            array_splice($clase, (int) $i, 1);
            return implode(' ', $clase);
        }
        $poz = count($clase);
        foreach ($clase as $i => $c) {
            if ($regiune === 'wc:cos_produse' && str_starts_with($c, 'et_pb_row_layout_')) {
                $poz = $i;
                break;
            }
            if ($regiune === 'wc:cos_totaluri' && $c === 'woocommerce-cart') {
                $poz = $i + 1;
                break;
            }
        }
        array_splice($clase, $poz, 0, ['et_pb_wc_cart_empty']);
        return implode(' ', $clase);
    }

    /** Mesajul coșului gol și „Înapoi la magazin” (`cart/cart-empty.php`, cu `wc_empty_cart_message`). @param array<string, mixed> $s */
    public static function gol(array $s): string
    {
        return '<div class="woocommerce-notices-wrapper wc-empty-cart-message">' . "\n\t" . '<div class="cart-empty woocommerce-info" role="status">' . "\n\t\t"
            . 'Coșul tău este în prezent gol.' . "\t</div>\n</div>\t" . '<p class="return-to-shop">' . "\n\t\t" . '<a class="button wc-backward" href="'
            . Pret::e((string) $s['pagina_magazin']) . '">' . "\n\t\t\t" . 'Înapoi la magazin' . "\t\t</a>\n\t</p>\n";
    }

    /**
     * Formularul coșului (`cart/cart.php` în modulul Divi al produselor coșului).
     *
     * @param list<array<string, mixed>> $linii
     * @param array<string, mixed> $s
     */
    public static function produse(?PDO $db, array $linii, array $s, string $jeton): string
    {
        $cos = Pret::e((string) $s['pagina_cos']);
        $o = "\n<form class=\"woocommerce-cart-form\" action=\"" . $cos . "\" method=\"post\">\n\t\n\t"
            . "<table class=\"shop_table shop_table_responsive cart woocommerce-cart-form__contents\" cellspacing=\"0\">\n\t\t<thead>\n\t\t\t<tr>\n"
            . "\t\t\t\t<th scope=\"col\" class=\"product-remove\"><span class=\"screen-reader-text\">Înlătură produsul</span></th>\n"
            . "\t\t\t\t<th scope=\"col\" class=\"product-thumbnail\"><span class=\"screen-reader-text\">Imagine miniatură</span></th>\n"
            . "\t\t\t\t<th scope=\"col\" class=\"product-name\">produs</th>\n\t\t\t\t<th scope=\"col\" class=\"product-price\">Preț</th>\n"
            . "\t\t\t\t<th scope=\"col\" class=\"product-quantity\">Cantitate</th>\n\t\t\t\t<th scope=\"col\" class=\"product-subtotal\">Sub-total</th>\n"
            . "\t\t\t</tr>\n\t\t</thead>\n\t\t<tbody>\n\t\t\t";
        $prima = true;
        foreach ($linii as $l) {
            $p = $l['produs'];
            $nume = Pret::e((string) $p['name']);
            $url = Pret::e(Produse::adresa($p));
            $max = Produse::maxim($p);
            $o .= "\n\t\t\t\t\t\t\t\t<tr class=\"woocommerce-cart-form__cart-item cart_item\">\n\n"
                . "\t\t\t\t\t\t<td class=\"product-remove\">\n\t\t\t\t\t\t\t<a role=\"button\" href=\"" . $cos . '?remove_item=' . $l['cheie'] . '&#038;_wpnonce=' . $jeton
                . '" class="remove" aria-label="Înlătură ' . $nume . ' din coș" data-product_id="' . (int) $p['wc_id'] . '" data-product_sku="' . Pret::e((string) ($p['sku'] ?? ''))
                . "\">&times;</a>\t\t\t\t\t\t</td>\n\n"
                . "\t\t\t\t\t\t<td class=\"product-thumbnail\">\n\t\t\t\t\t\t<a href=\"" . $url . '">' . self::imagine($db, $p, $prima) . "</a>\t\t\t\t\t\t</td>\n\n"
                . "\t\t\t\t\t\t<td role=\"rowheader\" class=\"product-name\" data-title=\"produs\">\n\t\t\t\t\t\t<a href=\"" . $url . '">' . $nume . '</a>' . self::dateRand($l['date'])
                . "\t\t\t\t\t\t</td>\n\n"
                . "\t\t\t\t\t\t<td class=\"product-price\" data-title=\"Preț\">\n\t\t\t\t\t\t\t" . Pret::html($db, (float) $l['pret']) . "\t\t\t\t\t\t</td>\n\n"
                . "\t\t\t\t\t\t<td class=\"product-quantity\" data-title=\"Cantitate\">\n\t\t\t\t\t\t\t<div class=\"quantity\">\n"
                . "\t\t\t\t<label class=\"screen-reader-text\" for=\"" . ($idCant = 'quantity_' . self::uniqid()) . '">Cantitate ' . $nume . "</label>\n"
                . "\t\t<input\n\t\t\ttype=\"number\"\n\t\t\tid=\"" . $idCant . "\"\n\t\t\tclass=\"input-text qty text\"\n\t\t\tstep=\"1\"\n\t\t\tmin=\"0\"\n"
                . "\t\t\tmax=\"" . ($max !== null ? $max : '') . "\"\n\t\t\tname=\"cart[" . $l['cheie'] . "][qty]\"\n\t\t\tvalue=\"" . (int) $l['cant'] . "\"\n"
                . "\t\t\ttitle=\"Qty\"\n\t\t\tsize=\"4\"\n\t\t\tplaceholder=\"\"\n\t\t\tinputmode=\"numeric\"\n\t\t/>\n\t\t\t\t\t</div>\n\t\t\t\t\t\t\t</td>\n\n"
                . "\t\t\t\t\t\t<td class=\"product-subtotal\" data-title=\"Sub-total\">\n\t\t\t\t\t\t\t" . Pret::html($db, (float) $l['subtotal'])
                . "\t\t\t\t\t\t</td>\n\t\t\t\t\t</tr>\n\t\t\t\t\t";
            $prima = false;
        }
        $o .= "\n\t\t\t\n\t\t\t<tr>\n\t\t\t\t<td colspan=\"6\" class=\"actions\">\n\n";
        if ($s['cupoane']) {
            $o .= "\t\t\t\t\t\t\t\t\t\t\t<div class=\"coupon\">\n\t\t\t\t\t\t\t<label for=\"coupon_code\" class=\"screen-reader-text\">Cupon:</label> "
                . '<input type="text" name="coupon_code" class="input-text" id="coupon_code" value="" placeholder="Cod cupon" /> '
                . '<button type="submit" class="button" name="apply_coupon" value="Aplică cuponul">Aplică cuponul</button>' . "\n\t\t\t\t\t\t\t\t\t\t\t\t\t</div>\n";
        }
        $o .= "\t\t\t\t\t\n\t\t\t\t\t<button type=\"submit\" class=\"button\" name=\"update_cart\" value=\"Actualizează coșul\">Actualizează coșul</button>\n\n\t\t\t\t\t\n"
            . "\t\t\t\t\t<input type=\"hidden\" id=\"woocommerce-cart-nonce\" name=\"woocommerce-cart-nonce\" value=\"" . $jeton . '" />'
            . '<input type="hidden" name="_wp_http_referer" value="' . $cos . "\" />\t\t\t\t</td>\n\t\t\t</tr>\n\n\t\t\t\t\t</tbody>\n\t</table>\n\t</form>\n\n\n"
            . "<div class=\"cart-collaterals\">\n\t</div>\n\n";
        return $o;
    }

    /**
     * Totalurile coșului (`cart/cart-totals.php` în modulul Divi al totalurilor).
     *
     * @param array<string, mixed> $t Cos::totaluri
     * @param array<string, mixed> $s
     */
    public static function totaluri(?PDO $db, array $t, array $s): string
    {
        $cupoane = '';
        foreach ((array) ($t['cupoane'] ?? []) as $c) {
            $cod = (string) $c['cod'];
            $eticheta = 'Cupon: ' . Pret::e($cod);
            $cupoane .= "\n\t\t\t<tr class=\"cart-discount coupon-" . Pret::e(self::sanitizeTitle($cod)) . "\">\n\t\t\t\t<th>" . $eticheta . "</th>\n"
                . "\t\t\t\t<td data-title=\"" . $eticheta . '">' . '-' . Pret::html($db, (float) $c['suma']) . ' <a href="' . Pret::e((string) $s['pagina_cos'])
                . '?remove_coupon=' . rawurlencode($cod) . '" class="woocommerce-remove-coupon" data-coupon="' . Pret::e($cod) . '">[Înlătură]</a>' . "</td>\n\t\t\t</tr>\n\t\t";
        }
        return "<div class=\"cart_totals \">\n\n\t\n\t<h2>Total coș</h2>\n\n\t<table cellspacing=\"0\" class=\"shop_table shop_table_responsive\">\n\n"
            . "\t\t<tr class=\"cart-subtotal\">\n\t\t\t<th>Sub-total</th>\n\t\t\t<td data-title=\"Sub-total\">" . Pret::html($db, (float) ($t['subtotal'] ?? 0)) . "</td>\n\t\t</tr>\n\n"
            . "\t\t" . $cupoane . "\n\t\t\n\t\t\n\t\t\n\t\t\n\t\t<tr class=\"order-total\">\n\t\t\t<th>Total</th>\n"
            . "\t\t\t<td data-title=\"Total\"><strong>" . Pret::html($db, (float) ($t['total'] ?? 0)) . "</strong> </td>\n\t\t</tr>\n\n\t\t\n\t</table>\n\n"
            . "\t<div class=\"wc-proceed-to-checkout\">\n\t\t\n<a href=\"" . Pret::e((string) $s['pagina_checkout']) . "\" class=\"checkout-button button alt wc-forward\">\n"
            . "\tContinuă cu finalizarea comenzii</a>\n\t</div>\n\n\t\n</div>\n";
    }

    /** Datele unui rând sub nume (`cart/cart-item-data.php`): data aleasă a unui atelier (pista K). @param list<array{0: string, 1: string}> $date */
    public static function dateRand(array $date): string
    {
        if ($date === []) {
            return '';
        }
        $o = '<dl class="variation">';
        foreach ($date as [$cheie, $valoare]) {
            $clasa = (string) preg_replace('/[^A-Za-z0-9_-]/', '', 'variation-' . $cheie);
            $o .= "\n\t\t\t<dt class=\"" . $clasa . '">' . Pret::e($cheie) . ":</dt>\n\t\t<dd class=\"" . $clasa . '"><p>' . nl2br(Pret::e($valoare), false) . "</p>\n</dd>";
        }
        return $o . "\n\t</dl>\n";
    }

    /** Imaginea miniaturii (`get_image( 'woocommerce_thumbnail' )`): prima a paginii cu fetchpriority, celelalte leneșe. */
    public static function imagine(?PDO $db, array $p, bool $prima): string
    {
        $m = Produse::miniatura($db, $p);
        $nume = Pret::e((string) $p['name']);
        if ($m === null) {
            $l = (int) Setari::get($db, 'miniatura_latime');
            return '<img ' . ($prima ? 'fetchpriority="high"' : 'loading="lazy"') . ' decoding="async" width="' . $l . '" height="' . $l
                . '" src="/wp-content/uploads/woocommerce-placeholder-' . $l . 'x' . $l . '.png" class="woocommerce-placeholder wp-post-image" alt="Substituent" />';
        }
        return '<img ' . ($prima ? 'fetchpriority="high"' : 'loading="lazy"') . ' decoding="async" width="' . $m['latime'] . '" height="' . $m['inaltime'] . '" src="'
            . Pret::e($m['url']) . '" class="attachment-woocommerce_thumbnail size-woocommerce_thumbnail" alt="' . $nume . '" />';
    }

    /** `sanitize_title` pentru clasa unui cupon (litere mici, fără diacritice, liniuțe). */
    public static function sanitizeTitle(string $t): string
    {
        $t = class_exists(\Normalizer::class) ? (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($t, \Normalizer::FORM_D)) : $t;
        $t = strtolower($t);
        $t = (string) preg_replace('/[^a-z0-9_\-\s]/', '', $t);
        return trim((string) preg_replace('/[\s-]+/', '-', $t), '-');
    }

    /** Un id `quantity_<13 hexa>`, ca `uniqid()` al WooCommerce (normalizat la dovadă). */
    public static function uniqid(): string
    {
        return substr(bin2hex(random_bytes(7)), 0, 13);
    }
}

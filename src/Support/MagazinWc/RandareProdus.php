<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\CadruCapturat\ContextRegiune;
use App\Support\CadruCapturat\Randator;
use App\Support\DateEvenimente\Alegere;
use PDO;

/**
 * Regiunile paginilor produselor și ale listelor de produse (pista G; docs/MAGAZIN-WC.md, „G. Magazinul, partea 1”), toate cu cache
 * `pagina` (nu citesc sesiunea: paginile stau în cache, coșul îl arată coșul plutitor):
 *
 *  - `wc:adauga_in_cos`: formularul de adăugare în coș al produsului paginii (`single-product/add-to-cart/simple.php` în modulul Divi),
 *    cu textul butonului capturat (al site-ului); un produs epuizat are mesajul stocului, unul care nu se poate cumpăra, nimic; un
 *    produs-eveniment cu date viitoare are deasupra lista lor (pista K, DateEvenimente\Alegere::lista; cea din `?selected_date=`
 *    aleasă; ziua de azi din ContextRegiune::azi, la dovadă ziua capturii);
 *  - `wc:jsonld_produs`: datele structurate ale produsului (JSON-LD-ul WooCommerce), cu oferta (prețul, disponibilitatea, valabilitatea)
 *    după produsul de acum; restul (descrierea, poza, vânzătorul) rămâne cel capturat;
 *  - `wc:magazin_lista`: lista produselor (modulul Divi „Shop” sau arhiva unei categorii): numărul rezultatelor, sortarea
 *    (`?orderby=`) și produsele, în markupul buclei WooCommerce; ce e în jurul listei rămâne cel capturat.
 *
 * Produsul paginii vine din calea documentului (`/product/<slug>/`). La dovadă, valabilitatea ofertei e cea capturată (data ei e anul
 * următor, deci se schimbă în ianuarie).
 */
final class RandareProdus implements Randator
{
    public const ORDONARI = ['menu_order' => 'Sortare implicită', 'popularity' => 'Sortează după popularitatea vânzărilor', 'rating' => 'Sortează după evaluarea medie',
        'date' => 'Sortează după cele mai recente', 'price' => 'Sortează după preț: de la mic la mare', 'price-desc' => 'Sortează după preț: de la mare la mic'];

    public function randeaza(ContextRegiune $ctx): string
    {
        $db = $ctx->db;
        if (!$db instanceof PDO) {
            return $ctx->capturat();
        }
        return match ($ctx->regiune()) {
            'wc:adauga_in_cos' => $this->formular($db, $ctx),
            'wc:jsonld_produs' => $this->jsonLd($db, $ctx),
            'wc:magazin_lista' => $this->lista($db, $ctx),
            default => $ctx->capturat(),
        };
    }

    public function normalizari(): array
    {
        return ['quantity_uniqid'];
    }

    /** Produsul paginii, din calea ei (`/product/<slug>/`). @return array<string, mixed>|null */
    public static function produsPagina(PDO $db, string $cale): ?array
    {
        if (preg_match('#^/product/([^/?]+)/?$#', $cale, $m) !== 1) {
            return null;
        }
        return Produse::dupaSlug($db, rawurldecode($m[1]));
    }

    private function formular(PDO $db, ContextRegiune $ctx): string
    {
        [$inainte, $dupa] = RandareCos::margini($ctx->capturat());
        $p = self::produsPagina($db, $ctx->cale);
        if ($p === null || !Produse::cumparabil($p)) {
            return $inainte . $dupa;
        }
        if (!Produse::peStoc($p)) {
            return $inainte . "\n" . '<p class="stock out-of-stock">Stoc epuizat</p>' . "\n" . $dupa;
        }
        $text = preg_match('#class="single_add_to_cart_button[^"]*">([^<]*)</button>#', $ctx->capturat(), $m) === 1 ? $m[1] : 'Adaugă în coș';
        $id = 'quantity_' . RandareCos::uniqid();
        $nume = Pret::e((string) $p['name']);
        $max = Produse::maxim($p);
        $lista = Alegere::activ($db) ? Alegere::lista($db, $p, $ctx->get, $ctx->azi()) : '';
        return $inainte . "\n\t\n\t<form class=\"cart\" action=\"" . Pret::e(Produse::adresa($p)) . "\" method=\"post\" enctype='multipart/form-data'>\n\t\t\n"
            . $lista . "\t\t<div class=\"quantity\">\n\t\t<label class=\"screen-reader-text\" for=\"" . $id . '">Cantitate ' . $nume . "</label>\n"
            . "\t<input\n\t\ttype=\"number\"\n\t\t\t\tid=\"" . $id . "\"\n\t\tclass=\"input-text qty text\"\n\t\tname=\"quantity\"\n\t\tvalue=\"1\"\n"
            . "\t\taria-label=\"Cantitate de produse\"\n\t\t\t\tmin=\"1\"\n" . ($max !== null ? "\t\t\t\t\t\t\tmax=\"" . $max . "\"\n\t\t\t\t\t\t\t\t\t\t" : "\t\t\t\t\t\t\t")
            . "step=\"1\"\n\t\t\tplaceholder=\"\"\n\t\t\tinputmode=\"numeric\"\n\t\t\tautocomplete=\"off\"\n\t\t\t/>\n\t</div>\n\n"
            . "\t\t<button type=\"submit\" name=\"add-to-cart\" value=\"" . (int) $p['wc_id'] . '" class="single_add_to_cart_button button alt">' . $text . "</button>\n\n"
            . "\t\t\t</form>\n\n\t\n" . $dupa;
    }

    private function jsonLd(PDO $db, ContextRegiune $ctx): string
    {
        $capturat = $ctx->capturat();
        $date = json_decode($capturat, true);
        $p = self::produsPagina($db, $ctx->cale);
        if (!is_array($date) || ($date['@type'] ?? '') !== 'Product' || $p === null || !is_array($date['offers'][0] ?? null)) {
            return $capturat;
        }
        $pret = Pret::simplu($db, Produse::pret($p));
        $o = $date['offers'][0];
        $o['price'] = $pret;
        $o['availability'] = Produse::peStoc($p) ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';
        if (!$ctx->laDovada()) {
            $o['priceValidUntil'] = (date('Y') + 1) . '-12-31';
        }
        if (is_array($o['priceSpecification'][0] ?? null)) {
            $o['priceSpecification'][0]['price'] = $pret;
            if (!$ctx->laDovada() && isset($o['priceSpecification'][0]['validThrough'])) {
                $o['priceSpecification'][0]['validThrough'] = $o['priceValidUntil'];
            }
        }
        $date['offers'][0] = $o;
        return (string) json_encode($date, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
    }

    private function lista(PDO $db, ContextRegiune $ctx): string
    {
        $c = $ctx->capturat();
        $start = strpos($c, '<div class="woocommerce-notices-wrapper">');
        $ul = strpos($c, '<ul class="products');
        if ($start === false || $ul === false || ($sfarsitUl = strpos($c, "</ul>\n", $ul)) === false) {
            return $c;
        }
        $coloane = preg_match('/<ul class="products columns-(\d+)"/', $c, $m) === 1 ? max(1, (int) $m[1]) : 3;
        $categorie = preg_match('#^/product-category/(?:[^/]+/)*([^/]+)/?$#', $ctx->cale, $mc) === 1 ? rawurldecode($mc[1]) : null;
        $ordonare = is_string($ctx->get['orderby'] ?? null) && isset(self::ORDONARI[$ctx->get['orderby']]) ? (string) $ctx->get['orderby'] : 'menu_order';
        $produse = self::produseLista($db, $categorie, $ordonare);
        $n = count($produse);
        $o = '<div class="woocommerce-notices-wrapper"></div><p class="woocommerce-result-count" role="status" aria-relevant="all" >' . "\n\t"
            . ($n === 1 ? 'Afișez singurul rezultat' : 'Afișez toate cele ' . $n . ' rezultate') . "</p>\n"
            . "<form class=\"woocommerce-ordering\" method=\"get\">\n\t\t<select\n\t\tname=\"orderby\"\n\t\tclass=\"orderby\"\n\t\t\t\t\taria-label=\"Comandă magazin\"\n\t\t\t>\n";
        foreach (self::ORDONARI as $v => $eticheta) {
            $o .= "\t\t\t\t\t<option value=\"" . $v . '" ' . ($v === $ordonare ? " selected='selected'" : '') . '>' . $eticheta . "</option>\n";
        }
        $o .= "\t\t\t</select>\n\t<input type=\"hidden\" name=\"paged\" value=\"1\" />\n\t</form>\n<ul class=\"products columns-" . $coloane . "\">\n";
        foreach ($produse as $i => $p) {
            $o .= self::elementLista($db, $p, $i, $coloane);
        }
        $o .= "</ul>\n";
        return substr($c, 0, $start) . $o . substr($c, $sfarsitUl + strlen("</ul>\n"));
    }

    /**
     * Produsele listei: active, vizibile în catalog, cu pagina lor WooCommerce (`wc_id`), din categoria arhivei (dacă e una), în
     * ordinea aleasă (implicit ca WooCommerce: ordinea din meniu, apoi numele).
     *
     * @return list<array<string, mixed>>
     */
    public static function produseLista(PDO $db, ?string $categorie, string $ordonare): array
    {
        $sql = 'SELECT p.* FROM products p WHERE p.is_active = 1 AND p.hidden_in_catalog = 0 AND p.wc_id IS NOT NULL AND p.deleted_at IS NULL';
        $param = [];
        if ($categorie !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM product_category_links l JOIN product_categories c ON c.id = l.category_id WHERE l.product_id = p.id AND c.slug = ?)';
            $param[] = $categorie;
        }
        $q = $db->prepare($sql);
        $q->execute($param);
        $produse = $q->fetchAll(PDO::FETCH_ASSOC);
        $vanzari = [];
        if ($ordonare === 'popularity') {
            foreach ($db->query("SELECT product_id, SUM(quantity) AS n FROM order_items WHERE product_id IS NOT NULL GROUP BY product_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $vanzari[(int) $r['product_id']] = (int) $r['n'];
            }
        }
        $implicit = static fn (array $a, array $b): int => [(int) $a['sort_position'], mb_strtolower((string) $a['name'])] <=> [(int) $b['sort_position'], mb_strtolower((string) $b['name'])];
        usort($produse, match ($ordonare) {
            'price' => static fn (array $a, array $b): int => [Produse::pret($a), $a['id']] <=> [Produse::pret($b), $b['id']],
            'price-desc' => static fn (array $a, array $b): int => [Produse::pret($b), $b['id']] <=> [Produse::pret($a), $a['id']],
            'date' => static fn (array $a, array $b): int => [(string) $b['created_at'], (int) $b['id']] <=> [(string) $a['created_at'], (int) $a['id']],
            'popularity' => static fn (array $a, array $b): int => [$vanzari[(int) $b['id']] ?? 0, (int) $b['id']] <=> [$vanzari[(int) $a['id']] ?? 0, (int) $a['id']],
            default => $implicit,
        });
        return array_values($produse);
    }

    /** Un produs al listei (`content-product.php` cu bucla Divi: poza în `et_shop_image`, titlul, prețul). */
    public static function elementLista(PDO $db, array $p, int $i, int $coloane): string
    {
        $loc = $i % $coloane === 0 ? 'first' : ($i % $coloane === $coloane - 1 ? 'last' : '');
        $redus = Produse::redus($p);
        $clase = array_merge(['product', 'type-product', 'post-' . (int) $p['wc_id'], 'status-publish', $loc, Produse::peStoc($p) ? 'instock' : 'outofstock'],
            array_map(static fn (string $s): string => 'product_cat-' . $s, self::categorii($db, (int) $p['id'])));
        $m = Produse::miniatura($db, $p);
        if ($m !== null) {
            $clase[] = 'has-post-thumbnail';
        }
        if ($redus) {
            $clase[] = 'sale';
        }
        if ((int) $p['wc_descarcabil'] === 1) {
            $clase[] = 'downloadable';
        }
        if ((int) $p['wc_virtual'] === 1) {
            $clase[] = 'virtual';
        } else {
            $clase[] = 'shipping-taxable';
        }
        if (Produse::cumparabil($p)) {
            $clase[] = 'purchasable';
        }
        $clase[] = 'product-type-simple';
        $nume = (string) $p['name'];
        $img = RandareCos::imagine($db, $p, $i === 0);
        $pret = Produse::pret($p);
        // wc_format_sale_price: prețurile textului ascuns sunt wc_price fără taguri (cu separatorii și simbolul site-ului).
        $pretHtml = $redus ? '<del aria-hidden="true">' . Pret::html($db, (float) $p['price']) . '</del> <span class="screen-reader-text">Prețul inițial a fost: '
            . strip_tags(Pret::html($db, (float) $p['price'])) . '.</span><ins aria-hidden="true">' . Pret::html($db, $pret)
            . '</ins><span class="screen-reader-text">Prețul curent este: ' . strip_tags(Pret::html($db, $pret)) . '.</span>' : Pret::html($db, $pret);
        return '<li class="' . Pret::e(implode(' ', array_values(array_filter($clase, static fn (string $c): bool => $c !== '')))) . "\">\n\t"
            . '<a href="' . Pret::e(Produse::adresa($p)) . '" class="woocommerce-LoopProduct-link woocommerce-loop-product__link">'
            . ($redus ? '<span class="onsale">Reducere!</span>' : '') . '<span class="et_shop_image">' . $img . '<span class="et_overlay"></span></span>'
            . '<h2 class="woocommerce-loop-product__title">' . Pret::titlu($nume) . "</h2>\n\t" . '<span class="price">' . $pretHtml . "</span>\n</a></li>\n";
    }

    /** Slug-urile categoriilor unui produs (ale legăturilor lui, în ordinea lor). @return list<string> */
    private static function categorii(PDO $db, int $produs): array
    {
        $q = $db->prepare('SELECT c.slug FROM product_category_links l JOIN product_categories c ON c.id = l.category_id WHERE l.product_id = ? ORDER BY l.id');
        $q->execute([$produs]);
        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    }
}

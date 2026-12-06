<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use App\Support\CadruCapturat\ContextRegiune;
use App\Support\CadruCapturat\Randator;
use App\Support\CautareCapturata;
use App\Support\MagazinWc\Produse;
use App\Support\WpCompat;
use PDO;

/**
 * Regiunea `cautare:rezultate` (pista B4; docs/MAGAZIN-WC.md, „B. Blogul”): interiorul grilei modulului de căutare din documentul-
 * șablon al căutării capturate, cu rezultatele paginii cerute (Cautare: paginile, articolele, produsele) în markup-ul modulului Divi
 * al căutării: rândul de meta cu categoriile (ale articolului; ale produsului; nimic la o pagină), rezumatul de `cautare_rezumat`
 * caractere (la un produs: descrierea scurtă, dacă o are; la o pagină doar pentru membri, pentru cine nu e membru: niciunul), legătura
 * „citește mai mult”, clasele fiecărui fel (`et_pb_no_thumb` fără poză), paginarea căutării (`/page/<n>/?s=<termen>&#038;et_blog`)
 * și, de la pagina 2, clasele corpului `paged paged-<n> search-paged-<n>`. Fără rezultate: mesajul temei, iar corpul primește
 * `search-no-results` în locul lui `search-results`. Termenul vine din `?s=` (la dovadă, din adresa capturată a șablonului), pagina din `/page/<n>/`. Cache
 * `sesiune`: niciodată în cache (ca orice căutare).
 */
final class RandareCautare implements Randator
{
    public function randeaza(ContextRegiune $ctx): string
    {
        $db = $ctx->db;
        if (!$db instanceof PDO) {
            return $ctx->capturat();
        }
        [$termen, $n] = self::cerere($ctx);
        if ($ctx->laDovada()) {
            Cautare::reseteaza();
        }
        $s = Liste::setari($db);
        $pe = (int) ($s['cautare_pe_pagina'] ?? 10);
        $toate = Cautare::rezultate($db, $termen, $ctx->laDovada());
        $felie = array_slice($toate, ($n - 1) * $pe, $pe);
        if ($felie === []) {
            $ctx->scoateClasaBody('search-results');
            $ctx->adaugaClasaBody('search-no-results');
            return RandareLista::GOALA;
        }
        // Paginile următoare: clasele lui body_class() (`paged` după `search-results`, `paged-<n> search-paged-<n>` înaintea temei).
        if ($n > 1) {
            $ctx->adaugaClasaBodyLa('paged', 'search-results');
            $ctx->adaugaClasaBodyLa('paged-' . $n, null, 'wp-theme-');
            $ctx->adaugaClasaBodyLa('search-paged-' . $n, 'paged-' . $n);
        }
        $bucati = self::elemente($db, $felie, RandareLista::modul($ctx->capturat()), RandareLista::lenes($ctx->capturat()), (int) ($s['cautare_rezumat'] ?? 270),
            is_string($s['cautare_mai_mult'] ?? null) ? (string) $s['cautare_mai_mult'] : null);
        $q = urlencode($termen);
        return RandareLista::cadru($bucati, $n, max(1, (int) ceil(count($toate) / $pe)),
            static fn (int $p): string => ($p > 1 ? '/page/' . $p . '/' : '/') . '?s=' . $q . '&et_blog');
    }

    public function normalizari(): array
    {
        return [];
    }

    /**
     * Termenul și pagina cererii: `?s=` (la dovadă, din adresa capturată, `/?s=…`) și `/page/<n>/`.
     *
     * @return array{0: string, 1: int}
     */
    public static function cerere(ContextRegiune $ctx): array
    {
        $s = $ctx->get['s'] ?? null;
        $cale = (string) (parse_url($ctx->cale, PHP_URL_PATH) ?? '/');
        if (!is_string($s)) {
            parse_str((string) (parse_url($ctx->cale, PHP_URL_QUERY) ?? ''), $q);
            $s = is_string($q['s'] ?? null) ? $q['s'] : '';
        }
        $n = preg_match('#^/page/([1-9][0-9]{0,5})/?$#D', $cale, $m) === 1 ? (int) $m[1] : 1;
        return [CautareCapturata::curata($s), $n];
    }

    /**
     * Rezultatele paginii, randate.
     *
     * @param list<array{fel: string, id: int, data: string}> $felie
     * @return list<string>
     */
    private static function elemente(PDO $db, array $felie, int $modul, bool $lenes, int $lungime, ?string $maiMult): array
    {
        $ids = ['post' => [], 'page' => [], 'product' => []];
        foreach ($felie as $r) {
            $ids[$r['fel']][] = $r['id'];
        }
        $articole = [];
        if ($ids['post'] !== []) {
            $q = $db->prepare('SELECT * FROM blog_posts WHERE id IN (' . implode(',', array_fill(0, count($ids['post']), '?')) . ')');
            $q->execute($ids['post']);
            foreach (Liste::completeaza($db, $q->fetchAll(PDO::FETCH_ASSOC)) as $a) {
                $articole[(int) $a['id']] = $a;
            }
        }
        $pagini = [];
        if ($ids['page'] !== []) {
            $q = $db->prepare('SELECT p.id, p.title, p.slug, p.html_content, pc.wp_id, pc.corpus_cautare, pc.editat_la'
                . (\App\Support\AccesMembri::areColoana($db, 'pages') ? ', p.requires_active_account' : '') . " FROM pages p
                LEFT JOIN pagini_capturate pc ON pc.page_id = p.id AND pc.tip = 'pagina' WHERE p.id IN (" . implode(',', array_fill(0, count($ids['page']), '?')) . ')');
            $q->execute($ids['page']);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $pagini[(int) $p['id']] = $p;
            }
        }
        $produse = [];
        $categoriiProdus = [];
        if ($ids['product'] !== []) {
            $semne = implode(',', array_fill(0, count($ids['product']), '?'));
            $q = $db->prepare('SELECT * FROM products WHERE id IN (' . $semne . ')');
            $q->execute($ids['product']);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $produse[(int) $p['id']] = $p;
            }
            $q = $db->prepare('SELECT l.product_id, c.name, c.slug FROM product_category_links l JOIN product_categories c ON c.id = l.category_id
                WHERE l.product_id IN (' . $semne . ') ORDER BY c.name, c.id');
            $q->execute($ids['product']);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $categoriiProdus[(int) $c['product_id']][] = $c;
            }
        }
        $caiCategorii = RandareLista::caiCategorii(null, $db);
        $membru = !\App\Support\AccesMembri::membriPeSite() || \App\Support\AccesMembri::membruActiv($db);
        $nrProdus = 0;
        // Id-ul din markup al unui produs scris în panou: după cele importate (ca articolele: nu se poate potrivi cu al altuia).
        $maxWc = 0;
        if ($ids['product'] !== []) {
            try {
                $maxWc = (int) $db->query('SELECT COALESCE(MAX(wc_id), 0) FROM products')->fetchColumn();
            } catch (\Throwable) {
            }
        }
        $bucati = [];
        foreach (array_values($felie) as $i => $r) {
            if ($r['fel'] === 'post' && isset($articole[$r['id']])) {
                $x = self::articol($articole[$r['id']], $caiCategorii, $lungime);
            } elseif ($r['fel'] === 'page' && isset($pagini[$r['id']])) {
                $x = self::pagina($pagini[$r['id']], $lungime, $membru);
            } elseif ($r['fel'] === 'product' && isset($produse[$r['id']])) {
                $x = self::produs($produse[$r['id']], $categoriiProdus[$r['id']] ?? [], ++$nrProdus, $lungime, $maxWc);
            } else {
                continue;
            }
            $bucati[] = RandareLista::element($x, $modul, $i, $lenes, $maiMult);
        }
        return $bucati;
    }

    /** @param array<string, mixed> $a @param array<string, string> $caiCategorii @return array<string, mixed> */
    private static function articol(array $a, array $caiCategorii, int $lungime): array
    {
        $poza = RandareLista::poza((string) ($a['featured_image_url'] ?? ''));
        $clase = 'post type-post status-publish format-standard' . ($poza !== null ? ' has-post-thumbnail' : '') . ' hentry';
        foreach ((array) $a['categorii'] as $s) {
            $clase .= ' ' . RandareLista::clasa('category-', (string) $s);
        }
        foreach ((array) $a['etichete'] as $s) {
            $clase .= ' ' . RandareLista::clasa('tag-', (string) $s);
        }
        $meta = [];
        foreach ((array) $a['categorii'] as $k => $slug) {
            $cale = $caiCategorii[(string) $slug] ?? '/category/' . rawurlencode((string) $slug) . '/';
            $meta[] = '<a href="' . RandareLista::h($cale) . '" rel="tag">' . htmlspecialchars((string) ($a['categorii_nume'][$k] ?? $slug), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
        }
        return ['id' => (int) $a['id_afisat'], 'url' => (string) $a['cale'], 'titlu' => Liste::titlu($a), 'poza' => $poza, 'clase' => $clase, 'meta' => implode(', ', $meta),
            'rezumat' => RandareLista::rezumat($a, $lungime)];
    }

    /**
     * O pagină: fără meta, rezumatul din textul ei (WordPress, cât n-a fost schimbată); una doar pentru membri, la cine nu e membru,
     * fără rezumat.
     *
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function pagina(array $p, int $lungime, bool $membru): array
    {
        $c = ($p['editat_la'] ?? null) === null ? json_decode((string) ($p['corpus_cautare'] ?? ''), true) : null;
        $text = \App\Support\AccesMembri::restrictionat($p) && !$membru ? '' : (is_array($c) ? (string) ($c['continut'] ?? '') : (string) $p['html_content']);
        return ['id' => (int) ($p['wp_id'] ?? 0) ?: (int) $p['id'], 'url' => WpCompat::adresaPagina((string) $p['slug']), 'titlu' => Articole::titlu((string) $p['title']),
            'poza' => null, 'clase' => 'page type-page status-publish hentry', 'meta' => '', 'rezumat' => Cautare::rezumatText($text, $lungime)];
    }

    /**
     * Un produs, cu clasele WooCommerce ale buclei (`wc_get_product_class`): categoriile, `first`/`last` după locul lui între produsele
     * paginii (4 pe rând), stocul, reducerea, descărcabil, virtual, cumpărabil, tipul.
     *
     * @param array<string, mixed> $p
     * @param list<array<string, mixed>> $categorii
     * @return array<string, mixed>
     */
    private static function produs(array $p, array $categorii, int $loc, int $lungime, int $maxWc): array
    {
        $poza = RandareLista::poza((string) ($p['image_url'] ?? ''));
        $clase = 'product type-product status-publish' . ($poza !== null ? ' has-post-thumbnail' : '');
        foreach ($categorii as $c) {
            $clase .= ' ' . RandareLista::clasa('product_cat-', (string) $c['slug']);
        }
        $clase .= ($loc - 1) % 4 === 0 ? ' first' : ($loc % 4 === 0 ? ' last' : '');
        $clase .= Produse::peStoc($p) ? ' instock' : ' outofstock';
        $clase .= (Produse::redus($p) ? ' sale' : '') . ((int) ($p['wc_descarcabil'] ?? 0) === 1 ? ' downloadable' : '') . ((int) ($p['wc_virtual'] ?? 0) === 1 ? ' virtual' : '')
            . (Produse::cumparabil($p) ? ' purchasable' : '') . ' product-type-' . RandareLista::clasa('', (string) (($p['wc_tip'] ?? '') !== '' ? $p['wc_tip'] : 'simple'));
        $meta = array_map(static fn (array $c): string => '<a href="/product-category/' . RandareLista::h(rawurlencode((string) $c['slug'])) . '/" rel="tag">'
            . htmlspecialchars((string) $c['name'], ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>', $categorii);
        // Rezumatul: descrierea scurtă (rezumatul scris al produsului, `the_excerpt()` al modulului), altfel din descriere.
        $scurta = RandareLista::text((string) ($p['short_description'] ?? ''));
        return ['id' => (int) ($p['wc_id'] ?? 0) ?: $maxWc + (int) $p['id'], 'url' => Produse::adresa($p), 'titlu' => Articole::titlu((string) $p['name']),
            'poza' => $poza, 'clase' => $clase, 'meta' => implode(', ', $meta),
            'rezumat' => $scurta !== '' ? '<p>' . $scurta . "</p>\n" : Cautare::rezumatText((string) ($p['description'] ?? ''), $lungime)];
    }
}

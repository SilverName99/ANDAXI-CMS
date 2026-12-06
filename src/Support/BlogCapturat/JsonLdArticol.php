<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

/**
 * Datele structurate (JSON-LD-ul AIOSEO, `script.aioseo-schema`) ale unui articol scris în panou, din cele ale articolului-șablon
 * capturat (pista B5; docs/MAGAZIN-WC.md, „B5. Articolele noi”): graful șablonului cu valorile altui articol (adresa, titlul SEO,
 * titlul, descrierea, poza, datele, categoriile, autorul), restul (site-ul, editorul) neatins, codat ca `wp_json_encode` (`\/`,
 * `\uXXXX`). Nodurile schimbate: `BlogPosting`, `BreadcrumbList` (Acasă, prima categorie după nume, articolul), autorul (`Person`
 * cu `#author`), `WebPage`. Un șablon pe care valori() + pentru() nu-l refac octet cu octet nu se folosește (null).
 */
final class JsonLdArticol
{
    /**
     * Valorile articolului din graful lui, sau null dacă graful nu are forma cunoscută (un `BlogPosting`, un `WebPage`, un
     * `BreadcrumbList` cu Acasă la început și articolul la sfârșit).
     *
     * @return array{url: string, nume: string, titlu: string, descriere: ?string, imagine: ?array{url: string, latime: int, inaltime: int, legenda: ?string},
     *     publicat: string, modificat: string, categorii: list<array{nume: string, url: string}>, sectiune: ?string, autor: array{url: string, nume: string}}|null
     */
    public static function valori(string $json): ?array
    {
        $g = self::graf($json);
        if ($g === null) {
            return null;
        }
        [$bp, $bc, $wp, $au] = [$g['noduri']['BlogPosting'], $g['noduri']['BreadcrumbList'], $g['noduri']['WebPage'], $g['noduri']['autor']];
        $articol = $g['graf'][$bp];
        $pagina = $g['graf'][$wp];
        $url = (string) ($pagina['url'] ?? '');
        $elemente = (array) ($g['graf'][$bc]['itemListElement'] ?? []);
        $categorii = [];
        foreach (array_slice($elemente, 1, -1) as $e) {
            $categorii[] = ['nume' => (string) ($e['name'] ?? ''), 'url' => (string) ($e['item'] ?? '')];
        }
        $img = is_array($articol['image'] ?? null) ? $articol['image'] : null;
        $autor = $au !== null ? $g['graf'][$au] : null;
        return [
            'url' => $url,
            'nume' => (string) ($articol['name'] ?? ''),
            'titlu' => (string) ($articol['headline'] ?? ''),
            'descriere' => isset($pagina['description']) ? (string) $pagina['description'] : null,
            'imagine' => $img !== null ? ['url' => (string) ($img['url'] ?? ''), 'latime' => (int) ($img['width'] ?? 0), 'inaltime' => (int) ($img['height'] ?? 0),
                'legenda' => isset($img['caption']) ? (string) $img['caption'] : null] : null,
            'publicat' => (string) ($articol['datePublished'] ?? ''),
            'modificat' => (string) ($articol['dateModified'] ?? ''),
            'categorii' => $categorii,
            'sectiune' => isset($articol['articleSection']) ? (string) $articol['articleSection'] : null,
            'autor' => ['url' => (string) ($autor['url'] ?? ''), 'nume' => (string) ($autor['name'] ?? '')],
        ];
    }

    /**
     * Graful șablonului cu valorile altui articol (`categorii`: doar prima intră în firul de navigare, ca AIOSEO fără categorie
     * principală; `sectiune`: numele tuturor, despărțite de „, ”), codat ca în captură; null dacă șablonul n-are forma cunoscută.
     *
     * @param array<string, mixed> $v forma lui valori()
     */
    public static function pentru(string $json, array $v): ?string
    {
        $g = self::graf($json);
        if ($g === null) {
            return null;
        }
        $graf = $g['graf'];
        $url = (string) $v['url'];
        $vechi = (string) ($graf[$g['noduri']['WebPage']]['url'] ?? '');
        $autor = (array) $v['autor'];
        $idAutor = (string) $autor['url'] . '#author';
        // Articolul.
        $a = &$graf[$g['noduri']['BlogPosting']];
        $a['@id'] = $url . '#blogposting';
        $a['name'] = (string) $v['nume'];
        $a['headline'] = (string) $v['titlu'];
        if (isset($a['author'])) {
            $a['author'] = ['@id' => $idAutor];
        }
        self::poza($a, $v['imagine'] ?? null, null);
        self::seteaza($a, 'datePublished', (string) $v['publicat']);
        self::seteaza($a, 'dateModified', (string) $v['modificat']);
        foreach (['mainEntityOfPage', 'isPartOf'] as $k) {
            if (isset($a[$k])) {
                $a[$k] = ['@id' => $url . '#webpage'];
            }
        }
        if (($v['sectiune'] ?? null) !== null && $v['sectiune'] !== '') {
            $a['articleSection'] = (string) $v['sectiune'];
        } else {
            unset($a['articleSection']);
        }
        unset($a);
        // Firul de navigare: Acasă, prima categorie, articolul.
        $b = &$graf[$g['noduri']['BreadcrumbList']];
        $b['@id'] = $url . '#breadcrumblist';
        $acasa = $b['itemListElement'][0];
        $lista = [['id' => (string) $acasa['@id'], 'nume' => (string) $acasa['name'], 'item' => (string) ($acasa['item'] ?? '')]];
        $cat = ((array) ($v['categorii'] ?? []))[0] ?? null;
        if (is_array($cat)) {
            $lista[] = ['id' => (string) $cat['url'] . '#listItem', 'nume' => (string) $cat['nume'], 'item' => (string) $cat['url']];
        }
        $lista[] = ['id' => $url . '#listItem', 'nume' => (string) $v['titlu'], 'item' => null];
        $elemente = [];
        foreach ($lista as $i => $e) {
            $x = ['@type' => 'ListItem', '@id' => $e['id'], 'position' => $i + 1, 'name' => $e['nume']];
            if ($e['item'] !== null) {
                $x['item'] = $e['item'];
            }
            if (isset($lista[$i + 1])) {
                $x['nextItem'] = ['@type' => 'ListItem', '@id' => $lista[$i + 1]['id'], 'name' => $lista[$i + 1]['nume']];
            }
            if ($i > 0) {
                $x['previousItem'] = ['@type' => 'ListItem', '@id' => $lista[$i - 1]['id'], 'name' => $lista[$i - 1]['nume']];
            }
            $elemente[] = $x;
        }
        $b['itemListElement'] = $elemente;
        unset($b);
        // Autorul: același (adresa lui) își păstrează nodul, cu poza legată de articolul nou; altul, fără poză (avatarul WordPress
        // vine din adresa de email).
        if ($g['noduri']['autor'] !== null) {
            $p = &$graf[$g['noduri']['autor']];
            if ((string) ($p['url'] ?? '') === (string) $autor['url']) {
                if (is_array($p['image'] ?? null) && isset($p['image']['@id']) && $vechi !== '' && str_starts_with((string) $p['image']['@id'], $vechi)) {
                    $p['image']['@id'] = $url . substr((string) $p['image']['@id'], strlen($vechi));
                }
            } elseif ((string) $autor['url'] !== '') {
                $p = ['@type' => 'Person', '@id' => $idAutor, 'url' => (string) $autor['url'], 'name' => (string) $autor['nume']];
            }
            unset($p);
        }
        // Pagina.
        $w = &$graf[$g['noduri']['WebPage']];
        $w['@id'] = $url . '#webpage';
        $w['url'] = $url;
        $w['name'] = (string) $v['nume'];
        if (($v['descriere'] ?? null) !== null && $v['descriere'] !== '') {
            self::seteaza($w, 'description', (string) $v['descriere'], 'name');
        } else {
            unset($w['description']);
        }
        if (isset($w['breadcrumb'])) {
            $w['breadcrumb'] = ['@id' => $url . '#breadcrumblist'];
        }
        foreach (['author', 'creator'] as $k) {
            if (isset($w[$k])) {
                $w[$k] = ['@id' => $idAutor];
            }
        }
        self::poza($w, $v['imagine'] ?? null, $url . '#mainImage');
        if (($v['imagine'] ?? null) !== null) {
            self::seteaza($w, 'primaryImageOfPage', ['@id' => $url . '#mainImage'], 'image');
        } else {
            unset($w['primaryImageOfPage']);
        }
        self::seteaza($w, 'datePublished', (string) $v['publicat']);
        self::seteaza($w, 'dateModified', (string) $v['modificat']);
        unset($w);
        // Orice alt `@id` legat de adresa articolului-șablon (`#articleImage` al pozei…) ține de articolul nou.
        if ($vechi !== '' && $vechi !== $url) {
            array_walk_recursive($graf, static function (mixed &$x, mixed $k) use ($vechi, $url): void {
                if ($k === '@id' && is_string($x) && str_starts_with($x, $vechi)) {
                    $x = $url . substr($x, strlen($vechi));
                }
            });
        }
        $decodat = $g['radacina'];
        $decodat['@graph'] = $graf;
        $s = json_encode($decodat);
        return is_string($s) ? $s : null;
    }

    /**
     * Graful decodat și pozițiile nodurilor lui (câte unul din fiecare fel), sau null.
     *
     * @return array{radacina: array<string, mixed>, graf: list<array<string, mixed>>, noduri: array{BlogPosting: int, BreadcrumbList: int, WebPage: int, autor: ?int}}|null
     */
    private static function graf(string $json): ?array
    {
        $r = json_decode($json, true);
        if (!is_array($r) || !is_array($r['@graph'] ?? null) || !array_is_list($r['@graph'])) {
            return null;
        }
        $noduri = ['BlogPosting' => null, 'BreadcrumbList' => null, 'WebPage' => null, 'autor' => null];
        foreach ($r['@graph'] as $i => $n) {
            if (!is_array($n)) {
                return null;
            }
            $tip = $n['@type'] ?? null;
            if (in_array($tip, ['BlogPosting', 'BreadcrumbList', 'WebPage'], true)) {
                if ($noduri[$tip] !== null) {
                    return null;
                }
                $noduri[$tip] = $i;
            } elseif ($tip === 'Person' && str_ends_with((string) ($n['@id'] ?? ''), '#author')) {
                if ($noduri['autor'] !== null) {
                    return null;
                }
                $noduri['autor'] = $i;
            }
        }
        if ($noduri['BlogPosting'] === null || $noduri['BreadcrumbList'] === null || $noduri['WebPage'] === null) {
            return null;
        }
        $elemente = $r['@graph'][$noduri['BreadcrumbList']]['itemListElement'] ?? null;
        if (!is_array($elemente) || !array_is_list($elemente) || count($elemente) < 2 || !is_array($elemente[0]) || !isset($elemente[0]['@id'], $elemente[0]['name'])) {
            return null;
        }
        return ['radacina' => $r, 'graf' => $r['@graph'], 'noduri' => $noduri];
    }

    /**
     * Poza principală a unui nod (`image`), în ordinea cheilor din șablon; fără poză, cheia pleacă.
     *
     * @param array<string, mixed> $nod
     * @param array{url: string, latime: int, inaltime: int, legenda?: ?string}|null $poza
     */
    private static function poza(array &$nod, ?array $poza, ?string $id): void
    {
        if ($poza === null) {
            unset($nod['image']);
            return;
        }
        $vechi = is_array($nod['image'] ?? null) ? $nod['image'] : ['@type' => 'ImageObject', 'url' => '', 'width' => 0, 'height' => 0] + ($id !== null ? ['@id' => ''] : []);
        $legenda = isset($poza['legenda']) && $poza['legenda'] !== '' ? (string) $poza['legenda'] : null;
        $nou = [];
        foreach (array_keys($vechi) as $k) {
            if ($k === 'caption' && $legenda === null) {
                continue;
            }
            $nou[$k] = match ($k) {
                'url' => (string) $poza['url'],
                'width' => (int) $poza['latime'],
                'height' => (int) $poza['inaltime'],
                '@id' => $id ?? $vechi['@id'],
                'caption' => $legenda,
                default => $vechi[$k],
            };
        }
        if ($legenda !== null && !isset($nou['caption'])) {
            $nou['caption'] = $legenda;
        }
        if ($id !== null && !isset($nou['@id'])) {
            $nou['@id'] = $id;
        }
        self::seteaza($nod, 'image', $nou);
    }

    /**
     * O cheie a unui nod: pe locul ei, dacă o are; altfel după `$dupa` (sau la sfârșit).
     *
     * @param array<string, mixed> $nod
     */
    private static function seteaza(array &$nod, string $cheie, mixed $valoare, ?string $dupa = null): void
    {
        if (array_key_exists($cheie, $nod) || $dupa === null || !array_key_exists($dupa, $nod)) {
            $nod[$cheie] = $valoare;
            return;
        }
        $nou = [];
        foreach ($nod as $k => $x) {
            $nou[$k] = $x;
            if ($k === $dupa) {
                $nou[$cheie] = $valoare;
            }
        }
        $nod = $nou;
    }
}

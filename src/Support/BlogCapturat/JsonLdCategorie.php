<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

/**
 * Datele structurate (JSON-LD-ul AIOSEO) ale arhivei unei categorii fără pagină capturată (una nouă din panou sau una necapturată),
 * din cele ale arhivei-șablon (pista B5; docs/MAGAZIN-WC.md, „B5. Categoriile noi”): `BreadcrumbList` (Acasă, categoria) și
 * `CollectionPage` (adresa, titlul SEO, descrierea, dacă e) cu valorile categoriei, restul grafului neatins, codat ca
 * `wp_json_encode`. Un șablon pe care valori() + pentru() nu-l refac octet cu octet nu se folosește (null).
 */
final class JsonLdCategorie
{
    /**
     * Valorile categoriei din graful arhivei ei, sau null (forma necunoscută: fără `CollectionPage`, ori un fir de navigare care nu e
     * Acasă → categoria).
     *
     * @return array{url: string, nume: string, titlu: string, descriere: ?string}|null
     */
    public static function valori(string $json): ?array
    {
        $g = self::graf($json);
        if ($g === null) {
            return null;
        }
        $pagina = $g['graf'][$g['pagina']];
        $elemente = $g['graf'][$g['fir']]['itemListElement'];
        return ['url' => (string) ($pagina['url'] ?? ''), 'nume' => (string) ($elemente[1]['name'] ?? ''), 'titlu' => (string) ($pagina['name'] ?? ''),
            'descriere' => isset($pagina['description']) ? (string) $pagina['description'] : null];
    }

    /**
     * Graful șablonului cu valorile altei categorii (`url`: adresa absolută a arhivei, `nume`: numele categoriei, `titlu`: titlul SEO,
     * `descriere`: a SEO-ului, dacă e), codat ca în captură; null dacă șablonul n-are forma cunoscută.
     *
     * @param array{url: string, nume: string, titlu: string, descriere?: ?string} $v
     */
    public static function pentru(string $json, array $v): ?string
    {
        $g = self::graf($json);
        if ($g === null) {
            return null;
        }
        $graf = $g['graf'];
        $url = (string) $v['url'];
        $b = &$graf[$g['fir']];
        $b['@id'] = $url . '#breadcrumblist';
        $acasa = $b['itemListElement'][0];
        $acasa['nextItem'] = ['@type' => 'ListItem', '@id' => $url . '#listItem', 'name' => (string) $v['nume']];
        $cat = $b['itemListElement'][1];
        $cat['@id'] = $url . '#listItem';
        $cat['name'] = (string) $v['nume'];
        $b['itemListElement'] = [$acasa, $cat];
        unset($b);
        $p = &$graf[$g['pagina']];
        $p['@id'] = $url . '#collectionpage';
        $p['url'] = $url;
        $p['name'] = (string) $v['titlu'];
        if (($v['descriere'] ?? null) !== null && $v['descriere'] !== '') {
            if (array_key_exists('description', $p)) {
                $p['description'] = (string) $v['descriere'];
            } else {
                $nou = [];
                foreach ($p as $k => $x) {
                    $nou[$k] = $x;
                    if ($k === 'name') {
                        $nou['description'] = (string) $v['descriere'];
                    }
                }
                $p = $nou;
            }
        } else {
            unset($p['description']);
        }
        if (isset($p['breadcrumb'])) {
            $p['breadcrumb'] = ['@id' => $url . '#breadcrumblist'];
        }
        unset($p);
        $r = $g['radacina'];
        $r['@graph'] = $graf;
        $s = json_encode($r);
        return is_string($s) ? $s : null;
    }

    /**
     * @return array{radacina: array<string, mixed>, graf: list<array<string, mixed>>, fir: int, pagina: int}|null
     */
    private static function graf(string $json): ?array
    {
        $r = json_decode($json, true);
        if (!is_array($r) || !is_array($r['@graph'] ?? null) || !array_is_list($r['@graph'])) {
            return null;
        }
        $fir = null;
        $pagina = null;
        foreach ($r['@graph'] as $i => $n) {
            if (!is_array($n)) {
                return null;
            }
            $tip = $n['@type'] ?? null;
            if ($tip === 'BreadcrumbList') {
                if ($fir !== null) {
                    return null;
                }
                $fir = $i;
            } elseif ($tip === 'CollectionPage') {
                if ($pagina !== null) {
                    return null;
                }
                $pagina = $i;
            }
        }
        if ($fir === null || $pagina === null) {
            return null;
        }
        $e = $r['@graph'][$fir]['itemListElement'] ?? null;
        // Acasă → categoria (o subcategorie, cu părintele între ele, nu e forma cunoscută).
        if (!is_array($e) || !array_is_list($e) || count($e) !== 2 || !is_array($e[0]) || !is_array($e[1]) || isset($e[1]['nextItem'])
            || !isset($e[0]['nextItem'], $e[1]['previousItem'])) {
            return null;
        }
        return ['radacina' => $r, 'graf' => $r['@graph'], 'fir' => $fir, 'pagina' => $pagina];
    }
}

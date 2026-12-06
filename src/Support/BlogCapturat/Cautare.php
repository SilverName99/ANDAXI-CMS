<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use App\Support\AccesMembri;
use App\Support\CadruCapturat;
use App\Support\CautareCapturata;
use App\Support\ImportWordPress\Amprente;
use App\Support\MagazinWc\Mod;
use App\Support\Paths;
use App\Support\Plugins;
use PDO;
use Throwable;

/**
 * Căutarea site-ului mutat de pe WordPress, cu șablonul ei capturat (pista B4; docs/MAGAZIN-WC.md, „B4. Căutarea”): paginile,
 * articolele și produsele găsite, în ordinea WordPress (`WP_Query` cu `s`: parse_search, parse_search_order): fiecare termen
 * (CautareCapturata::termeni) în titlu, rezumat sau conținut, fără deosebire de litere mari și de diacritice, `-termen` exclus; cu
 * mai multe cuvinte în cerere (numărate înainte de scoaterea celor de legătură), ordinea după potrivire (titlul cu toată fraza, cu
 * toți termenii, cu unul, rezumatul cu fraza, conținutul cu fraza; fără frază când cererea are un `-termen`), cu unul singur, cele
 * cu termenul în titlu întâi; apoi cele mai noi (data WordPress: a articolului, a paginii, din importul ei, a produsului).
 *
 * Textul în care se caută e cel din WordPress (cu shortcodurile lui: `corpus_cautare` al documentului, scris de import) cât pagina sau
 * articolul n-a fost schimbat în panou, altfel textul de acum. Doar ce e publicat și vizibil: paginile capturate publicate (nu ale
 * unui plugin oprit), articolele publicate cu data trecută, produsele active, vizibile în catalog (doar cu magazinul WooCommerce). O
 * pagină sau un articol doar pentru membri: cu pluginul `membri` oprit nu apare; pentru cine nu e membru activ se găsește doar după
 * titlu (articolul: și după rezumatul scris de mână), ca blogul CMS-ului. Textele (pliate) stau TTL_CACHE secunde în
 * storage/cache/cautare/, golite odată cu cache-ul de pagini (ResponseCache::purgePageCache, la orice schimbare din panou).
 */
final class Cautare
{
    /** Cât stau textele pliate ale paginilor, articolelor și produselor în cache (ca sitemap-ul). */
    public const TTL_CACHE = 900;

    /**
     * Rezultatele, în ordine: `fel` (`post`, `page`, `product`), `id` (rândul din panou) și `data`. `$doarImportate` (dovada
     * importului, ca listele): doar articolele și produsele venite din WordPress (unul scris între timp în panou nu e în captură).
     *
     * @return list<array{fel: string, id: int, data: string}>
     */
    public static function rezultate(PDO $db, string $termen, bool $doarImportate = false): array
    {
        // O singură căutare pe cerere (CautareCapturata numără paginile, RandareCautare randează una).
        $cheie = spl_object_id($db) . "\0" . ($doarImportate ? '1' : '0') . "\0" . $termen;
        return self::$memo[$cheie] ??= self::cauta($db, $termen, $doarImportate);
    }

    /** @var array<string, list<array{fel: string, id: int, data: string}>> */
    private static array $memo = [];

    /** Uită căutările făcute (dovada importului, testele: datele s-au schimbat). */
    public static function reseteaza(): void
    {
        self::$memo = [];
    }

    /** @return list<array{fel: string, id: int, data: string}> */
    private static function cauta(PDO $db, string $termen, bool $doarImportate): array
    {
        $plus = [];
        $minus = [];
        foreach (CautareCapturata::termeni($termen) as $t) {
            if (str_starts_with($t, '-')) {
                $minus[] = CautareCapturata::pliaza(substr($t, 1));
            } else {
                $plus[] = CautareCapturata::pliaza($t);
            }
        }
        $multe = CautareCapturata::numarBrut($termen) > 1;
        // Fraza întreagă (`LIKE '%<s>%'`), doar fără un termen exclus în cerere.
        $fraza = preg_match('/(?:\s|^)-/u', $termen) === 1 ? null : CautareCapturata::pliaza($termen);
        $n = count($plus);
        $membru = !AccesMembri::membriPeSite() || AccesMembri::membruActiv($db);
        $gasite = [];
        foreach (self::candidati($db, $doarImportate) as $c) {
            [$pt, $pr, $pc] = [$c['t'], $c['r'], $c['c']];
            if ($c['m'] && !$membru) {
                [$pr, $pc] = [$c['f'] === 'post' ? $pr : '', ''];
            }
            foreach ($plus as $t) {
                if (!str_contains($pt, $t) && !str_contains($pr, $t) && !str_contains($pc, $t)) {
                    continue 2;
                }
            }
            foreach ($minus as $t) {
                if ($t !== '' && (str_contains($pt, $t) || str_contains($pr, $t) || str_contains($pc, $t))) {
                    continue 2;
                }
            }
            if ($multe) {
                $inTitlu = array_map(static fn (string $t): bool => str_contains($pt, $t), $plus);
                $rang = match (true) {
                    $fraza !== null && str_contains($pt, $fraza) => 1,
                    $n >= 1 && $n < 7 && !in_array(false, $inTitlu, true) => 2,
                    $n > 1 && $n < 7 && in_array(true, $inTitlu, true) => 3,
                    $fraza !== null && str_contains($pr, $fraza) => 4,
                    $fraza !== null && str_contains($pc, $fraza) => 5,
                    default => 6,
                };
            } else {
                // Un singur termen: titlul care îl are, apoi restul (`post_title LIKE … DESC`).
                $rang = $plus === [] || str_contains($pt, $plus[0]) ? 1 : 2;
            }
            $gasite[] = ['rang' => $rang, 'fel' => $c['f'], 'id' => $c['id'], 'data' => $c['d'], 'ordine' => $c['o']];
        }
        usort($gasite, static fn (array $a, array $b): int => [$a['rang'], $b['data'], $b['ordine']] <=> [$b['rang'], $a['data'], $a['ordine']]);
        return array_map(static fn (array $g): array => ['fel' => $g['fel'], 'id' => $g['id'], 'data' => $g['data']], $gasite);
    }

    /**
     * Tot ce se poate găsi, cu textele pliate (`t` titlul, `r` rezumatul, `c` conținutul), `d` data, `o` o ordine stabilă (id-ul
     * WordPress, altfel al panoului), `m` doar pentru membri. Din cache, afară de dovadă.
     *
     * @return list<array{f: string, id: int, t: string, r: string, c: string, d: string, o: int, m: bool}>
     */
    private static function candidati(PDO $db, bool $doarImportate): array
    {
        $fisier = null;
        if (!$doarImportate) {
            $fisier = self::dosarCache() . '/candidati-' . substr(sha1(self::bazaCurenta($db) . '|' . Plugins::amprenta() . '|' . (Mod::activ() ? 'wc' : '')), 0, 16) . '.json';
            $citit = is_file($fisier) && (int) @filemtime($fisier) > time() - self::TTL_CACHE ? json_decode((string) @file_get_contents($fisier), true) : null;
            if (is_array($citit)) {
                return $citit;
            }
        }
        $rez = [];
        $p = static fn (string $s): string => CautareCapturata::pliaza($s);
        $membri = AccesMembri::membriPeSite();
        // Paginile (documentele capturate ale paginilor publicate, nu ale unui plugin oprit).
        try {
            $coloana = AccesMembri::areColoana($db, 'pages');
            $q = $db->query('SELECT pc.wp_id, pc.corpus_cautare, pc.editat_la, pc.valori_import, p.id, p.slug, p.title, p.html_content, p.created_at'
                . ($coloana ? ', p.requires_active_account' : '') . " FROM pagini_capturate pc
                JOIN pages p ON p.id = pc.page_id WHERE pc.tip = 'pagina' AND p.is_published = 1 AND p.deleted_at IS NULL AND p.slug <> '404'");
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $restrictionat = AccesMembri::restrictionat($r);
                if ($restrictionat && !$membri) {
                    continue;
                }
                $proprietar = Plugins::proprietarPagina((string) $r['slug']);
                if ($proprietar !== null && !Plugins::vizibil($proprietar)) {
                    continue;
                }
                $c = $r['editat_la'] === null ? json_decode((string) $r['corpus_cautare'], true) : null;
                $vi = json_decode((string) $r['valori_import'], true);
                $rez[] = ['f' => 'page', 'id' => (int) $r['id'], 't' => $p(is_array($c) ? (string) ($c['titlu'] ?? '') : (string) $r['title']),
                    'r' => $p(is_array($c) ? (string) ($c['rezumat'] ?? '') : ''),
                    'c' => $p(is_array($c) ? (string) ($c['continut'] ?? '') : html_entity_decode(strip_tags((string) $r['html_content']), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                    'd' => is_array($vi) && is_string($vi['data_wp'] ?? null) ? (string) $vi['data_wp'] : (string) $r['created_at'], 'o' => (int) ($r['wp_id'] ?? 0),
                    'm' => $restrictionat];
            }
        } catch (Throwable) {
        }
        // Articolele (cu textul WordPress cât articolul n-a fost schimbat în panou: amprenta importului, făcută din rândul citit aici și
        // din termenii lui, citiți toți odată).
        if (Plugins::vizibil('blog')) {
            try {
                $q = $db->query('SELECT p.* FROM blog_posts p WHERE p.is_published = 1 AND p.deleted_at IS NULL AND p.published_at <= NOW()'
                    . ($doarImportate || ArticoleNoi::sablon($db) === null ? ' AND p.wp_post_id IS NOT NULL' : '')
                    . (AccesMembri::areColoana($db, 'blog_posts') && !$membri ? ' AND p.requires_active_account = 0' : ''));
                $articole = $q->fetchAll(PDO::FETCH_ASSOC);
                $termeni = ['categorii' => [], 'etichete' => []];
                foreach (['categorii' => ['blog_post_categories', 'blog_categories', 'category_id'], 'etichete' => ['blog_post_tags', 'blog_tags', 'tag_id']] as $k => [$leg, $t, $col]) {
                    foreach ($db->query('SELECT l.post_id, t.slug FROM ' . $leg . ' l JOIN ' . $t . ' t ON t.id = l.' . $col . ' ORDER BY l.post_id, t.slug')
                        ->fetchAll(PDO::FETCH_ASSOC) as $x) {
                        $termeni[$k][(int) $x['post_id']][] = (string) $x['slug'];
                    }
                }
                $corpus = [];
                foreach ($db->query("SELECT cheie, corpus_cautare FROM pagini_capturate WHERE tip = 'articol'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $corpus[(string) $r['cheie']] = (string) $r['corpus_cautare'];
                }
                $amprente = Amprente::toate($db);
                foreach ($articole as $r) {
                    $id = (int) $r['id'];
                    $c = null;
                    $cheie = 'articol:' . (int) ($r['wp_post_id'] ?? 0);
                    if (isset($corpus[$cheie])) {
                        $rand = $r + ['categorii' => implode(',', $termeni['categorii'][$id] ?? []), 'etichete' => implode(',', $termeni['etichete'][$id] ?? [])];
                        if (($amprente['articol:' . $id] ?? null) === Amprente::hashArticol($rand)) {
                            $c = json_decode($corpus[$cheie], true);
                        }
                    }
                    $rez[] = ['f' => 'post', 'id' => $id, 't' => $p(is_array($c) ? (string) ($c['titlu'] ?? '') : (string) $r['title']),
                        'r' => $p(is_array($c) ? (string) ($c['rezumat'] ?? '') : (string) ($r['excerpt'] ?? '')),
                        'c' => $p(is_array($c) ? (string) ($c['continut'] ?? '') : html_entity_decode(strip_tags((string) $r['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                        'd' => (string) $r['published_at'], 'o' => (int) ($r['wp_post_id'] ?? 0) ?: $id, 'm' => AccesMembri::restrictionat($r)];
                }
            } catch (Throwable) {
            }
        }
        // Produsele (active, vizibile în catalog, doar cu magazinul WooCommerce: adresa lor e /product/<slug>/).
        if (Mod::activ()) {
            try {
                $q = $db->query('SELECT id, wc_id, name, short_description, description, created_at FROM products WHERE is_active = 1 AND deleted_at IS NULL'
                    . ' AND COALESCE(hidden_in_catalog, 0) = 0' . ($doarImportate ? ' AND wc_id IS NOT NULL' : ''));
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $rez[] = ['f' => 'product', 'id' => (int) $r['id'], 't' => $p((string) $r['name']), 'r' => $p((string) ($r['short_description'] ?? '')),
                        'c' => $p((string) ($r['description'] ?? '')), 'd' => (string) $r['created_at'], 'o' => (int) ($r['wc_id'] ?? 0) ?: (int) $r['id'], 'm' => false];
                }
            } catch (Throwable) {
            }
        }
        if ($fisier !== null) {
            $json = json_encode($rez, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_string($json) && (is_dir(dirname($fisier)) || @mkdir(dirname($fisier), 0775, true))) {
                $temporar = $fisier . '.' . getmypid() . '.tmp';
                if (@file_put_contents($temporar, $json) === strlen($json)) {
                    @rename($temporar, $fisier);
                }
                @unlink($temporar);
            }
        }
        return $rez;
    }

    /** Numele bazei de acum (cheia cache-ului: un proces cu altă bază, testele, nu citește textele alteia). */
    private static function bazaCurenta(PDO $db): string
    {
        try {
            return (string) $db->query('SELECT DATABASE()')->fetchColumn();
        } catch (Throwable) {
            return '';
        }
    }

    public static function dosarCache(): string
    {
        return Paths::stocare('cache/cautare');
    }

    /** Golește textele ținute (ResponseCache::purgePageCache, la orice schimbare de conținut). */
    public static function golesteCache(): void
    {
        foreach (glob(self::dosarCache() . '/*.json') ?: [] as $fisier) {
            @unlink($fisier);
        }
    }

    /**
     * Rezumatul unei pagini sau al unui produs ca modulul Divi (`truncate_post` cu shortcodurile scoase, apoi `wpautop`): fără
     * blocurile `caption`, `et_pb_post_nav`, `audio`, `embed` (cu tot cu conținut), fără scripturi, stiluri și etichete, fără blocurile
     * `et_pb_code`, `et_pb_fullwidth_code`, `et_pb_social_media_follow_network` și fără orice `[…]` (et_strip_shortcodes); gol: nimic.
     */
    public static function rezumatText(string $continut, int $lungime): string
    {
        $t = (string) preg_replace(['@\[caption[^\]]*?\].*?\[/caption]@si', '@\[et_pb_post_nav[^\]]*?\].*?\[/et_pb_post_nav]@si', '@\[audio[^\]]*?\].*?\[/audio]@si',
            '@\[embed[^\]]*?\].*?\[/embed]@si'], '', $continut);
        $t = trim(strip_tags((string) preg_replace('@<(script|style)[^>]*?>.*?</\1>@si', '', $t)));
        foreach (['et_pb_code', 'et_pb_fullwidth_code', 'et_pb_social_media_follow_network'] as $s) {
            $t = (string) preg_replace('/(\[' . $s . '[^\]]*\][^\[]*\[\/' . $s . '\]|\[' . $s . '[^\]]*\])/', '', $t);
        }
        $t = (string) preg_replace('/\[(.*?)\]/s', '', $t);
        $text = RandareLista::text($t);
        if ($text === '') {
            return '';
        }
        return '<p>' . RandareLista::scurteaza($text, strlen($t), $lungime) . "</p>\n";
    }

    /** Documentul-șablon al căutării (pista B4), sau null. @return array<string, mixed>|null */
    public static function sablon(PDO $db): ?array
    {
        $doc = CadruCapturat::document($db, cheie: 'sablon:cautare');
        return $doc !== null && ($doc['tip'] ?? '') === 'sablon_cautare' ? $doc : null;
    }
}

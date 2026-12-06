<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use App\Support\AccesMembri;
use App\Support\AppUrl;
use App\Support\CspSite;
use App\Support\Plugins;
use App\Support\Settings;
use App\Support\Tema;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Fluxul RSS al blogului unui site mutat pe cadrul capturat (pista B3; docs/MAGAZIN-WC.md, „B. Blogul”): `/feed/`, făcut din
 * articolele din panou în forma fluxului WordPress capturat (RSS 2.0 al WordPress, cu ce adăugau pluginurile site-ului: parametrii
 * `utm_*` ai legăturilor, paragraful de după conținut al AIOSEO).
 *
 * Forma vine din fluxul capturat, la import (dinCaptura(), setarea `blog_flux`): capul canalului (până la primul articol, cu data
 * `lastBuildDate` scoasă), finalul, separatorul articolelor, dacă legăturile au parametrii `utm_*`, paragraful de după conținut
 * (cu legătura articolului și a site-ului ca locuri) și câte articole are fluxul. Importul dovedește forma: fluxul refăcut din
 * articolele importate trebuie să fie octet cu octet cel capturat (Plan::planificaFlux), altfel NU.
 *
 * Un articol: titlul (cel al listelor, Liste::titlu), legătura, `<comments>` și `wfw:commentRss` ca WordPress, autorul, data
 * (GMT), categoriile și etichetele (după nume), `guid` (`/?p=<id>`), rezumatul (cel scris de mână, altfel primele 55 de cuvinte ale
 * textului, cu „[…]”, ca `wp_trim_excerpt`) și conținutul (HTML-ul articolului, cu adresele proprii absolute). Articolele doar
 * pentru membri nu intră (fluxul e public, cu tot textul).
 */
final class Flux
{
    /** Cheia din `settings` (JSON). */
    public const CHEIE = 'blog_flux';

    /** Cuvintele rezumatului (`excerpt_length` al WordPress). */
    public const CUVINTE = 55;

    /**
     * Setările fluxului, sau null (fără flux importat).
     *
     * @return array<string, mixed>|null
     */
    public static function setari(?PDO $db): ?array
    {
        if (!$db instanceof PDO) {
            return null;
        }
        try {
            $j = json_decode((string) (Settings::all($db)[self::CHEIE] ?? ''), true);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($j)) {
            return null;
        }
        foreach (['site', 'cap_inainte', 'cap_dupa', 'intre', 'final', 'subsol'] as $k) {
            if (!is_string($j[$k] ?? null)) {
                return null;
            }
        }
        if (!is_int($j['pe_flux'] ?? null) || $j['pe_flux'] < 1 || $j['pe_flux'] > 100 || !is_array($j['antete'] ?? null)) {
            return null;
        }
        return $j;
    }

    /**
     * Forma fluxului capturat: setările, sau problemele (o formă necunoscută).
     *
     * @param list<array{0: string, 1: string}> $antete antetele capturate (lista albă a importului)
     * @param int $totalArticole câte articole publicate are blogul importat (pentru numărul de articole al fluxului)
     * @return array{setari: ?array<string, mixed>, probleme: list<string>}
     */
    public static function dinCaptura(string $corp, array $antete, string $site, int $totalArticole): array
    {
        $site = rtrim($site, '/');
        $prim = strpos($corp, '<item>');
        $ultim = strrpos($corp, '</item>');
        if ($prim === false || $ultim === false || !str_contains($corp, '<rss') || !str_contains($corp, '<channel>')) {
            return ['setari' => null, 'probleme' => ['fluxul capturat (/feed/) nu e un RSS cu articole']];
        }
        $cap = substr($corp, 0, $prim);
        if (preg_match('#(<lastBuildDate>)([^<]*)(</lastBuildDate>)#', $cap, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return ['setari' => null, 'probleme' => ['fluxul capturat n-are lastBuildDate']];
        }
        $itemi = [];
        preg_match_all('#<item>.*?</item>#s', $corp, $mm, PREG_OFFSET_CAPTURE);
        foreach ($mm[0] as [$x]) {
            $itemi[] = $x;
        }
        $intre = count($mm[0]) > 1 ? substr($corp, $mm[0][0][1] + strlen($mm[0][0][0]), $mm[0][1][1] - $mm[0][0][1] - strlen($mm[0][0][0])) : "\n\t";
        // Paragraful de după rezumat și conținut (AIOSEO), din primul articol: legătura articolului și a site-ului devin locuri.
        $subsol = '';
        if (preg_match('#<link>([^<]*)</link>#', $itemi[0], $l) === 1 && preg_match('#<title>(.*?)</title>#s', $itemi[0], $t) === 1
            && preg_match('#<content:encoded><!\[CDATA\[(.*?)\]\]></content:encoded>#s', $itemi[0], $c) === 1) {
            $url = (string) preg_replace('/\?utm_source=.*$/s', '', $l[1]);
            $legatura = '<a href="' . $url . '">' . $t[1] . '</a>';
            if (preg_match('#<p>[^<]*' . preg_quote($legatura, '#') . '.*?</p>$#s', $c[1], $s) === 1) {
                $subsol = str_replace([$legatura, $site], ['%link%', '%site%'], $s[0]);
            }
        }
        $setari = [
            'site' => $site,
            'cap_inainte' => str_replace($site, '%site%', substr($cap, 0, $m[2][1])),
            'cap_dupa' => str_replace($site, '%site%', substr($cap, $m[2][1] + strlen($m[2][0]))),
            'intre' => $intre,
            'final' => str_replace($site, '%site%', substr($corp, $ultim + strlen('</item>'))),
            'utm' => str_contains($itemi[0], '?utm_source=rss&#038;utm_medium=rss&#038;utm_campaign='),
            'subsol' => $subsol,
            // Câte articole are fluxul (posts_per_rss): cel capturat are exact atâtea când blogul are mai multe; altfel cel puțin.
            'pe_flux' => count($itemi) < $totalArticole ? count($itemi) : max(10, count($itemi)),
            'antete' => array_values(array_filter($antete, static fn (array $a): bool => in_array(strtolower($a[0]), ['content-type', 'x-robots-tag'], true))),
        ];
        return ['setari' => $setari, 'probleme' => []];
    }

    /**
     * Fluxul întreg (pur: din setări și articole). `$site`: adresa site-ului (fără „/” final), cu care se fac adresele absolute;
     * `$dataCladire`: valoarea lui `lastBuildDate` (la dovadă, cea capturată); altfel cea mai nouă modificare a articolelor
     * (`get_feed_build_date`), iar fără articole ora de acum.
     *
     * @param array<string, mixed> $s setari()
     * @param list<array<string, mixed>> $articole cele mai noi întâi, în forma articol()
     */
    public static function xml(array $s, array $articole, string $site, ?string $dataCladire = null): string
    {
        $site = rtrim($site, '/');
        if ($dataCladire === null) {
            $data = '';
            foreach ($articole as $a) {
                $data = max($data, (string) ($a['modificat'] ?? ''), (string) $a['gmt']);
            }
            $dataCladire = self::dataRss($data !== '' ? $data : gmdate('Y-m-d H:i:s'));
        }
        $itemi = array_map(static fn (array $a): string => self::item($s, $a, $site), $articole);
        $loc = ['%site%' => $site];
        return strtr((string) $s['cap_inainte'], $loc) . $dataCladire . strtr((string) $s['cap_dupa'], $loc) . implode((string) $s['intre'], $itemi)
            . strtr((string) $s['final'], $loc);
    }

    /** Valoarea lui `lastBuildDate` dintr-un flux, sau null. */
    public static function dataCladire(string $corp): ?string
    {
        return preg_match('#<lastBuildDate>([^<]*)</lastBuildDate>#', $corp, $m) === 1 ? $m[1] : null;
    }

    /**
     * Dovada importului (ScriereBlog, după scrierea articolelor): fluxul refăcut din ce s-a scris în bază (doar articolele venite din
     * WordPress, cu adresa site-ului capturat și data capturată) e octet cu octet cel capturat. Întoarce null sau diferența.
     *
     * @param array<string, mixed> $s
     */
    public static function dovada(PDO $db, array $s, string $capturat): ?string
    {
        $xml = self::xml($s, self::articole($db, (int) $s['pe_flux'], true), (string) $s['site'], self::dataCladire($capturat));
        if ($xml === $capturat) {
            return null;
        }
        $p = 0;
        $n = min(strlen($xml), strlen($capturat));
        while ($p < $n && $xml[$p] === $capturat[$p]) {
            $p++;
        }
        return 'la octetul ' . $p . ' (capturat: „' . mb_scrub(substr($capturat, max(0, $p - 40), 120)) . '”; refăcut: „' . mb_scrub(substr($xml, max(0, $p - 40), 120)) . '”)';
    }

    /**
     * Un articol al fluxului, în forma șablonului `feed-rss2.php` al WordPress. `guid` rămâne cu adresa site-ului capturat (cititoarele
     * de fluxuri recunosc articolele după el), restul are adresa site-ului nou.
     *
     * @param array<string, mixed> $s
     * @param array{url: string, slug: string, titlu: string, autor: ?string, gmt: string, termeni: list<string>, id: int, rezumat: string, continut: string} $a
     */
    public static function item(array $s, array $a, string $site): string
    {
        $url = $site . $a['url'];
        $legatura = $url . (($s['utm'] ?? false) === true ? '?utm_source=rss&#038;utm_medium=rss&#038;utm_campaign=' . self::campanie($a['slug']) : '');
        $subsol = (string) $s['subsol'] !== '' ? strtr((string) $s['subsol'], ['%link%' => '<a href="' . $url . '">' . $a['titlu'] . '</a>', '%site%' => $site]) : '';
        $termeni = '';
        foreach (array_values(array_unique(array_map('strval', $a['termeni']))) as $t) {
            $termeni .= "\t\t<category><![CDATA[" . self::cdata($t) . "]]></category>\n";
        }
        $rezumat = trim($a['rezumat']) !== '' ? $a['rezumat'] : self::rezumat($a['continut']);
        $continut = self::absolut(trim($a['continut']), $site);
        $guid = rtrim((string) ($s['site'] ?? $site), '/') . '/?p=' . (int) $a['id'];
        return "<item>\n\t\t<title>" . $a['titlu'] . "</title>\n\t\t<link>" . $legatura . "</link>\n\t\t\t\t\t<comments>" . $url . "#respond</comments>\n\t\t\n"
            . "\t\t<dc:creator><![CDATA[" . self::cdata((string) ($a['autor'] ?? '')) . "]]></dc:creator>\n\t\t<pubDate>" . self::dataRss($a['gmt']) . "</pubDate>\n\t\t"
            . $termeni . "\t\t<guid isPermaLink=\"false\">" . htmlspecialchars($guid, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</guid>\n\n\t\t\t\t\t<description><![CDATA[<p>"
            . self::cdata($rezumat) . "</p>\n" . self::cdata($subsol) . "]]></description>\n\t\t\t\t\t\t\t\t\t\t<content:encoded><![CDATA[" . self::cdata($continut . $subsol)
            . "]]></content:encoded>\n\t\t\t\t\t\n\t\t\t\t\t<wfw:commentRss>" . $url . "feed/</wfw:commentRss>\n\t\t\t<slash:comments>0</slash:comments>\n\t\t\n\t\t\n\t\t\t</item>";
    }

    /** Parametrul `utm_campaign` al MonsterInsights: `urlencode(post_name)`, cu post_name în forma WordPress (procente cu litere mici). */
    private static function campanie(string $slug): string
    {
        return urlencode((string) preg_replace_callback('/%[0-9A-F]{2}/', static fn (array $m): string => strtolower($m[0]), rawurlencode($slug)));
    }

    /** Rezumatul ca `wp_trim_excerpt`: textul fără etichete, primele 55 de cuvinte, cu „ [&#8230;]” dacă sunt mai multe. */
    public static function rezumat(string $html): string
    {
        $t = trim(strip_tags((string) preg_replace('@<(script|style)[^>]*?>.*?</\1>@si', '', $html)));
        $cuvinte = preg_split('/[\n\r\t ]+/', $t, self::CUVINTE + 1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($cuvinte) > self::CUVINTE) {
            array_pop($cuvinte);
            return implode(' ', $cuvinte) . ' [&#8230;]';
        }
        return implode(' ', $cuvinte);
    }

    /** Atributele cu o adresă (întreagă) și cele cu o listă de adrese (`srcset`). */
    private const ATRIBUTE_ADRESA = ['href', 'src', 'poster', 'action', 'cite', 'formaction', 'background', 'data'];

    private const ATRIBUTE_LISTA = ['srcset', 'imagesrcset', 'data-srcset'];

    /**
     * Adresele proprii relative ale HTML-ului (cum le-a lăsat importul) din nou absolute, ca în fluxul WordPress: doar în taguri (textul,
     * și un exemplu de cod scăpat, rămâne neatins), în atributele cu o adresă (`href`, `src`, … și `data-*`), în fiecare adresă a unui
     * `srcset` și în `url(…)` din `style`. O adresă care începe cu `//` sau `/\` nu e proprie.
     */
    public static function absolut(string $html, string $site): string
    {
        $prefix = static fn (string $v): string => preg_match('#^/(?![/\\\\])#', $v) === 1 ? $site . $v : $v;
        return (string) preg_replace_callback('/<[A-Za-z][^<>]*>/', static function (array $tag) use ($prefix, $site): string {
            return (string) preg_replace_callback('/(\s)([A-Za-z_:][-A-Za-z0-9_:.]*)(\s*=\s*)(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/',
                static function (array $m) use ($prefix, $site): string {
                    $nume = strtolower((string) $m[2]);
                    [$ghil, $v] = $m[4] !== null ? ['"', (string) $m[4]] : ($m[5] !== null ? ["'", (string) $m[5]] : ['', (string) $m[6]]);
                    if (in_array($nume, self::ATRIBUTE_LISTA, true)) {
                        $v = implode(',', array_map(static fn (string $p): string => (string) preg_replace_callback('#^(\s*)(/(?![/\\\\]).*)$#s',
                            static fn (array $x): string => $x[1] . $site . $x[2], $p), explode(',', $v)));
                    } elseif (in_array($nume, self::ATRIBUTE_ADRESA, true) || (str_starts_with($nume, 'data-') && $v !== '' && $v[0] === '/')) {
                        $v = $prefix($v);
                    } elseif ($nume === 'style') {
                        $v = (string) preg_replace_callback('#url\(\s*(&quot;|["\']?)(/(?![/\\\\]))#i', static fn (array $x): string => 'url(' . $x[1] . $site . $x[2], $v);
                    } else {
                        return $m[0];
                    }
                    return $m[1] . $m[2] . $m[3] . $ghil . $v . $ghil;
                }, $tag[0], -1, $nr, PREG_UNMATCHED_AS_NULL);
        }, $html);
    }

    /** O dată GMT (`Y-m-d H:i:s`) în forma RSS (`D, d M Y H:i:s +0000`). */
    public static function dataRss(string $gmt): string
    {
        $t = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $gmt, new DateTimeZone('UTC'));
        return $t === false ? '' : $t->format('D, d M Y H:i:s') . ' +0000';
    }

    /** Ora site-ului (`published_at`) în GMT; '' pentru o dată goală sau greșită. */
    public static function gmt(string $local): string
    {
        if (trim($local) === '') {
            return '';
        }
        try {
            return (new DateTimeImmutable($local, new DateTimeZone(date_default_timezone_get())))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return '';
        }
    }

    /** Un text într-o secțiune CDATA: fără caracterele pe care XML nu le primește, iar „]]>” n-o poate închide. */
    private static function cdata(string $s): string
    {
        return str_replace(']]>', ']]]]><![CDATA[>', self::faraControl($s));
    }

    /** Fără octeții UTF-8 greșiți și fără caracterele de control interzise în XML. */
    private static function faraControl(string $s): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', mb_scrub($s, 'UTF-8'));
    }

    /**
     * Articolele fluxului din panou: cele mai noi `$cate` publicate (fără cele doar pentru membri), în forma lui item(); `$doarImportate`:
     * doar cele venite din WordPress (dovada importului). O eroare a bazei nu se ascunde (cine cheamă nu dă un flux gol).
     *
     * @return list<array<string, mixed>>
     */
    public static function articole(PDO $db, int $cate, bool $doarImportate = false): array
    {
        if (!Plugins::vizibil('blog')) {
            return [];
        }
        $q = $db->prepare('SELECT p.* FROM blog_posts p WHERE p.is_published = 1 AND p.deleted_at IS NULL AND p.published_at <= NOW()'
            . (AccesMembri::areColoana($db, 'blog_posts') ? ' AND p.requires_active_account = 0' : '')
            . ($doarImportate || ArticoleNoi::sablon($db) === null ? ' AND p.wp_post_id IS NOT NULL' : '')
            . ' ORDER BY p.published_at DESC, p.id DESC LIMIT ' . max(1, $cate));
        $q->execute();
        $rez = [];
        foreach (Liste::completeaza($db, $q->fetchAll(PDO::FETCH_ASSOC)) as $r) {
            $rez[] = ['url' => (string) $r['cale'], 'slug' => (string) $r['slug'], 'titlu' => self::titlu(Liste::titlu($r)),
                'autor' => is_array($r['autor'] ?? null) ? (string) $r['autor']['nume'] : null, 'gmt' => self::gmt((string) $r['published_at']),
                'modificat' => self::gmt((string) ($r['updated_at'] ?? '')),
                'termeni' => array_merge((array) ($r['categorii_nume'] ?? []), (array) ($r['etichete_nume'] ?? [])), 'id' => (int) $r['id_afisat'],
                'rezumat' => (string) ($r['excerpt'] ?? ''), 'continut' => (string) $r['content']];
        }
        return $rez;
    }

    /** Titlul din flux (`the_title_rss`: titlul texturizat, fără etichete, cu ghilimelele scăpate, fără să strice entitățile). */
    public static function titlu(string $titluHtml): string
    {
        return self::entitatiXml(htmlspecialchars(self::faraControl(strip_tags($titluHtml)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false));
    }

    /**
     * Entitățile unui text din XML, ca `ent2ncr`: cele cu nume (în afară de `&amp; &lt; &gt; &quot; &apos;`) devin numerice, una
     * necunoscută sau un număr care nu e un caracter XML își scapă „&”.
     */
    public static function entitatiXml(string $s): string
    {
        return (string) preg_replace_callback('/&(#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|[A-Za-z][A-Za-z0-9]{0,31});/', static function (array $m): string {
            $e = $m[1];
            if ($e[0] === '#') {
                $c = ($e[1] === 'x' || $e[1] === 'X') ? hexdec(substr($e, 2)) : (int) substr($e, 1);
                $bun = $c === 0x9 || $c === 0xA || $c === 0xD || ($c >= 0x20 && $c <= 0xD7FF) || ($c >= 0xE000 && $c <= 0xFFFD) || ($c >= 0x10000 && $c <= 0x10FFFF);
                return $bun ? $m[0] : '&amp;' . substr($m[0], 1);
            }
            if (in_array($e, ['amp', 'lt', 'gt', 'quot', 'apos'], true)) {
                return $m[0];
            }
            $d = html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($d === $m[0]) {
                return '&amp;' . substr($m[0], 1);
            }
            return implode('', array_map(static fn (string $ch): string => '&#' . mb_ord($ch, 'UTF-8') . ';', mb_str_split($d, 1, 'UTF-8')));
        }, $s);
    }

    /**
     * `GET /feed/` (și `/feed/rss2/`) pe cadrul capturat, cu fluxul importat și blogul pe site: fluxul din panou; `/feed` → 301 la
     * `/feed/`. Întoarce dacă a răspuns.
     */
    public static function intercepteaza(?PDO $db, string $metoda, string $uri): bool
    {
        $metoda = strtoupper($metoda);
        if (!$db instanceof PDO || !in_array($metoda, ['GET', 'HEAD'], true) || Tema::cadru() !== 'capturat') {
            return false;
        }
        $cale = \App\Http\Router::caleCerere($uri);
        if (!in_array($cale, ['/feed', '/feed/', '/feed/rss2/'], true)) {
            return false;
        }
        $s = self::setari($db);
        if ($s === null || !Plugins::vizibil('blog')) {
            return false;
        }
        // Niciun cookie, nicio sesiune (ca RaspunsuriInghetate): fluxul e același pentru toți.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        header_remove('Set-Cookie');
        if ($cale === '/feed') {
            header('Location: /feed/', true, 301);
            return true;
        }
        try {
            $xml = self::xml($s, self::articole($db, (int) $s['pe_flux']), AppUrl::base());
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: fluxul blogului: ' . get_class($e) . ': ' . $e->getMessage());
            return false;
        }
        CspSite::trimite($uri, true);
        http_response_code(200);
        $tip = false;
        foreach ((array) $s['antete'] as $a) {
            if (!is_array($a) || count($a) !== 2 || !is_string($a[0]) || !is_string($a[1]) || preg_match('/[\r\n\0]/', $a[1]) === 1) {
                continue;
            }
            $n = strtolower($a[0]);
            if ($n === 'content-type' && !$tip && preg_match('#^(application/(rss\+)?xml|text/xml)\b#i', $a[1]) === 1) {
                header('Content-Type: ' . $a[1]);
                $tip = true;
            } elseif ($n === 'x-robots-tag') {
                header('X-Robots-Tag: ' . $a[1], false);
            }
        }
        if (!$tip) {
            header('Content-Type: application/rss+xml; charset=UTF-8');
        }
        if ($metoda === 'GET') {
            echo $xml;
        }
        return true;
    }
}

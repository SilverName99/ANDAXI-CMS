<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use App\Support\CspSite;
use App\Support\ImportWordPress\Amprente;
use App\Support\Plugins;
use App\Support\Settings;
use App\Support\Tema;
use PDO;
use Throwable;

/**
 * Sitemap-urile articolelor și ale categoriilor blogului (AIOSEO: `/post-sitemap.xml`, `/category-sitemap.xml`) pe un site mutat pe
 * cadrul capturat (pista B5; docs/MAGAZIN-WC.md, „B5. Sitemap-urile blogului”), vii: forma lor vine din sitemap-urile capturate (la
 * import, dinCaptura(), setarea `blog_harta`): începutul (până la prima adresă), finalul și fiecare adresă capturată, întocmai, plus
 * modelul unei adrese (prima capturată, cu adresa și data ca locuri, fără pozele ei).
 *
 * Un articol importat, neschimbat în panou și la aceeași adresă, își păstrează adresa capturată întocmai (cu pozele ei, data
 * modificării WordPress); unul schimbat sau scris în panou (cu pagină: șablonul articolelor) primește modelul, cu adresa lui și data
 * ultimei modificări (GMT). Un articol scos din publicare sau doar pentru membri nu e în sitemap. Ordinea: cea mai nouă modificare
 * întâi, dacă așa era captura, altfel ordinea capturii, cu cele noi înainte. Categoriile: cele capturate întocmai, cele noi (cu
 * pagină și cel puțin un articol) după model, cu data celui mai nou articol al lor. Indexul (`/sitemap.xml`) rămâne cel înghețat.
 */
final class Harta
{
    /** Cheia din `settings` (JSON). */
    public const CHEIE = 'blog_harta';

    /** Felurile și adresele lor. */
    public const CAI = ['articole' => '/post-sitemap.xml', 'categorii' => '/category-sitemap.xml'];

    /** O adresă a sitemap-ului, cu spațiul de dinaintea ei și sfârșitul de rând de după. */
    private const RE_ADRESA = '#[ \t]*<url>.*?</url>[ \t]*\r?\n?#s';

    /**
     * Forma unui sitemap capturat: `cap`, `final`, `adrese` (adresa absolută → octeții ei), `date` (adresa → `lastmod`), `model`
     * (cu `%loc%` și `%lastmod%`) și `ordine` (`noi` dacă adresele erau după data modificării, cea mai nouă întâi, altfel `captura`);
     * null dacă nu e un `<urlset>` cu adrese.
     *
     * @return array{cap: string, final: string, adrese: array<string, string>, date: array<string, string>, model: string, ordine: string, cdata: bool}|null
     */
    public static function dinCaptura(string $xml): ?array
    {
        if (!str_contains($xml, '<urlset') || preg_match_all(self::RE_ADRESA, $xml, $m, PREG_OFFSET_CAPTURE) < 1) {
            return null;
        }
        $adrese = [];
        $date = [];
        foreach ($m[0] as [$bucata]) {
            $loc = self::camp((string) $bucata, 'loc');
            if ($loc === null || isset($adrese[$loc])) {
                return null;
            }
            $adrese[$loc] = (string) $bucata;
            $date[$loc] = (string) (self::camp((string) $bucata, 'lastmod') ?? '');
        }
        $prima = (string) $m[0][0][0];
        $ultima = $m[0][count($m[0]) - 1];
        // Modelul: prima adresă fără pozele ei, cu adresa și data ca locuri.
        $model = (string) preg_replace('#[ \t]*<image:image>.*?</image:image>[ \t]*\r?\n?#s', '', $prima);
        $model = (string) preg_replace('#(<loc>(?:<!\[CDATA\[)?).*?((?:\]\]>)?</loc>)#s', '${1}%loc%${2}', $model, 1);
        $model = (string) preg_replace('#(<lastmod>(?:<!\[CDATA\[)?).*?((?:\]\]>)?</lastmod>)#s', '${1}%lastmod%${2}', $model, 1);
        if (!str_contains($model, '%loc%')) {
            return null;
        }
        $sortate = $date;
        arsort($sortate, SORT_STRING);
        return ['cap' => substr($xml, 0, (int) $m[0][0][1]), 'final' => substr($xml, (int) $ultima[1] + strlen((string) $ultima[0])), 'adrese' => $adrese,
            'date' => $date, 'model' => $model, 'ordine' => array_keys($sortate) === array_keys($date) ? 'noi' : 'captura',
            'cdata' => str_contains($prima, '<loc><![CDATA[')];
    }

    /** Setările sitemap-urilor, sau null. @return array<string, mixed>|null */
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
        return is_array($j) && is_string($j['site'] ?? null) ? $j : null;
    }

    /**
     * Sitemap-ul unui fel (`articole`, `categorii`) din panou, în forma capturată.
     *
     * @param array<string, mixed> $f forma lui (dinCaptura())
     * @param list<array{loc: string, lastmod: string, nou: bool}> $intrari în ordinea de afișat (nou: după model)
     */
    public static function xml(array $f, array $intrari): string
    {
        $corp = '';
        foreach ($intrari as $x) {
            $v = ($f['cdata'] ?? true) === true ? [self::cdata($x['loc']), self::cdata($x['lastmod'])]
                : [htmlspecialchars($x['loc'], ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8'), htmlspecialchars($x['lastmod'], ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8')];
            $corp .= $x['nou'] || !isset($f['adrese'][$x['loc']]) ? strtr((string) $f['model'], ['%loc%' => $v[0], '%lastmod%' => $v[1]]) : (string) $f['adrese'][$x['loc']];
        }
        return (string) $f['cap'] . $corp . (string) $f['final'];
    }

    /**
     * Adresele articolelor (publicate, cu pagină, nu doar pentru membri), în ordinea sitemap-ului: un articol importat neschimbat
     * (amprenta importului) la adresa capturată, întocmai; celelalte după model.
     *
     * @param array<string, mixed> $f
     * @return list<array{loc: string, lastmod: string, nou: bool}>
     */
    public static function articole(PDO $db, array $f, string $site): array
    {
        $randuri = $db->query('SELECT p.* FROM blog_posts p WHERE ' . self::conditieArticol($db) . ' ORDER BY p.published_at DESC, p.id DESC')->fetchAll(PDO::FETCH_ASSOC);
        $amprente = Amprente::toate($db);
        // Termenii tuturor articolelor, odată (amprenta importului: un articol neschimbat își păstrează adresa capturată întocmai).
        $termeni = ['categorii' => [], 'etichete' => []];
        foreach (['categorii' => ['blog_post_categories', 'blog_categories', 'category_id'], 'etichete' => ['blog_post_tags', 'blog_tags', 'tag_id']] as $k => [$leg, $t, $col]) {
            foreach ($db->query('SELECT l.post_id, t.slug FROM ' . $leg . ' l JOIN ' . $t . ' t ON t.id = l.' . $col . ' ORDER BY l.post_id, t.slug')->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $termeni[$k][(int) $x['post_id']][] = (string) $x['slug'];
            }
        }
        $rez = [];
        foreach (Liste::completeaza($db, $randuri) as $r) {
            $loc = $site . (string) $r['cale'];
            $id = (int) $r['id'];
            // (Termenii ca la amprentă, slug-urile despărțite de virgulă, în locul listelor puse de Liste::completeaza.)
            $neschimbat = isset($f['adrese'][$loc]) && (int) ($r['wp_post_id'] ?? 0) > 0 && ($amprente['articol:' . $id] ?? null) === Amprente::hashArticol(
                ['categorii' => implode(',', $termeni['categorii'][$id] ?? []), 'etichete' => implode(',', $termeni['etichete'][$id] ?? [])] + $r);
            $data = (string) (($r['updated_at'] ?? '') !== '' && (string) $r['updated_at'] > (string) $r['published_at'] ? $r['updated_at'] : $r['published_at']);
            $rez[] = ['loc' => $loc, 'lastmod' => $neschimbat ? (string) ($f['date'][$loc] ?? '') : ArticoleNoi::isoGmt($data), 'nou' => !$neschimbat];
        }
        return self::ordoneaza($f, $rez);
    }

    /**
     * Adresele categoriilor active cu cel puțin un articol publicat și cu pagină (capturată, sau șablonul categoriilor): cele
     * capturate întocmai, celelalte după model, cu data celui mai nou articol al lor.
     *
     * @param array<string, mixed> $f
     * @return list<array{loc: string, lastmod: string, nou: bool}>
     */
    public static function categorii(PDO $db, array $f, string $site): array
    {
        $cai = RandareLista::caiCategorii(null, $db);
        $sablon = CategoriiNoi::sablon($db) !== null;
        $q = $db->query('SELECT c.id, c.slug, MAX(p.published_at) AS ultim FROM blog_categories c JOIN blog_post_categories l ON l.category_id = c.id
            JOIN blog_posts p ON p.id = l.post_id AND ' . self::conditieArticol($db) . ' WHERE c.is_active = 1 GROUP BY c.id, c.slug');
        $rez = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cale = $cai[(string) $c['slug']] ?? null;
            if ($cale === null && !$sablon) {
                continue;
            }
            $loc = $site . ($cale ?? CategoriiNoi::cale((string) $c['slug']));
            // Data capturată rămâne cât categoria n-are articole mai noi (atunci adresa ei se face după model, cu data lor).
            $ultim = ArticoleNoi::isoGmt((string) $c['ultim']);
            $capturat = isset($f['adrese'][$loc]) && strcmp($ultim, (string) ($f['date'][$loc] ?? '')) <= 0;
            $rez[] = ['loc' => $loc, 'lastmod' => $capturat ? (string) ($f['date'][$loc] ?? '') : $ultim, 'nou' => !$capturat];
        }
        return self::ordoneaza($f, $rez);
    }

    /**
     * Un articol al sitemap-ului (alias `p`): publicat, cu data trecută, cu pagină (unul scris în panou doar cu șablonul articolelor),
     * nu doar pentru membri, nu `noindex` în SEO-ul lui (`page_ref` comparat numeric cu id-ul: un CAST la text ar lua colația conexiunii,
     * alta decât a coloanei, și cererea ar cădea).
     */
    private static function conditieArticol(PDO $db): string
    {
        return 'p.is_published = 1 AND p.deleted_at IS NULL AND p.published_at <= NOW()'
            . (\App\Support\AccesMembri::areColoana($db, 'blog_posts') ? ' AND p.requires_active_account = 0' : '')
            . (ArticoleNoi::sablon($db) === null ? ' AND p.wp_post_id IS NOT NULL' : '')
            . " AND NOT EXISTS (SELECT 1 FROM seo_pages s WHERE s.page_type = 'blog_post' AND s.page_ref = p.id AND s.robots LIKE '%noindex%')";
    }

    /**
     * @param array<string, mixed> $f
     * @param list<array{loc: string, lastmod: string, nou: bool}> $rez
     * @return list<array{loc: string, lastmod: string, nou: bool}>
     */
    private static function ordoneaza(array $f, array $rez): array
    {
        if (($f['ordine'] ?? '') === 'noi') {
            usort($rez, static fn (array $a, array $b): int => strcmp($b['lastmod'], $a['lastmod']));
            return $rez;
        }
        $pozitie = array_flip(array_keys((array) ($f['adrese'] ?? [])));
        usort($rez, static fn (array $a, array $b): int => [isset($pozitie[$a['loc']]) ? 1 : 0, $pozitie[$a['loc']] ?? 0]
            <=> [isset($pozitie[$b['loc']]) ? 1 : 0, $pozitie[$b['loc']] ?? 0]);
        return $rez;
    }

    /** Răspunde la sitemap-ul articolelor sau al categoriilor, dacă importul l-a făcut viu. Întoarce dacă a răspuns. */
    public static function intercepteaza(?PDO $db, string $metoda, string $uri): bool
    {
        $metoda = strtoupper($metoda);
        if (!$db instanceof PDO || !in_array($metoda, ['GET', 'HEAD'], true) || Tema::cadru() !== 'capturat') {
            return false;
        }
        $cale = \App\Http\Router::caleCerere($uri);
        $fel = array_search($cale, self::CAI, true);
        if (!is_string($fel)) {
            return false;
        }
        $s = self::setari($db);
        $f = is_array($s[$fel] ?? null) ? $s[$fel] : null;
        if ($s === null || $f === null || !Plugins::vizibil('blog')) {
            return false;
        }
        try {
            $site = rtrim((string) $s['site'], '/');
            $xml = self::xml($f, $fel === 'articole' ? self::articole($db, $f, $site) : self::categorii($db, $f, $site));
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: sitemap-ul blogului: ' . get_class($e) . ': ' . $e->getMessage());
            return false;
        }
        // Niciun cookie, nicio sesiune (ca RaspunsuriInghetate).
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        header_remove('Set-Cookie');
        CspSite::trimite($uri, true);
        http_response_code(200);
        $tip = false;
        foreach ((array) ($f['antete'] ?? []) as $a) {
            if (!is_array($a) || count($a) !== 2 || !is_string($a[0]) || !is_string($a[1]) || preg_match('/[\r\n\0]/', $a[1]) === 1) {
                continue;
            }
            $n = strtolower($a[0]);
            if ($n === 'content-type' && !$tip && preg_match('#^(application|text)/xml\b#i', $a[1]) === 1) {
                header('Content-Type: ' . $a[1]);
                $tip = true;
            } elseif ($n === 'x-robots-tag') {
                header('X-Robots-Tag: ' . $a[1], false);
            }
        }
        if (!$tip) {
            header('Content-Type: text/xml; charset=UTF-8');
        }
        if ($metoda === 'GET') {
            echo $xml;
        }
        return true;
    }

    /** Valoarea unui câmp al unei adrese (`<loc>`, `<lastmod>`), cu sau fără CDATA, sau null. */
    private static function camp(string $bucata, string $nume): ?string
    {
        if (preg_match('#<' . $nume . '>(?:<!\[CDATA\[(.*?)\]\]>|([^<]*))</' . $nume . '>#s', $bucata, $m) !== 1) {
            return null;
        }
        return ($m[1] ?? '') !== '' ? $m[1] : html_entity_decode((string) ($m[2] ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** Un text în CDATA (modelul AIOSEO): fără caracterele interzise în XML, iar „]]>” n-o poate închide. */
    private static function cdata(string $s): string
    {
        return str_replace(']]>', ']]]]><![CDATA[>', (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', mb_scrub($s, 'UTF-8')));
    }
}

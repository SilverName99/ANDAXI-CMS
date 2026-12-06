<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use App\Support\AccesMembri;
use App\Support\CadruCapturat\ContextRegiune;
use App\Support\CadruCapturat\Randator;
use App\Support\Paths;
use PDO;

/**
 * Regiunile listelor de articole (pista B; docs/MAGAZIN-WC.md, „B. Blogul”), din articolele din panou (Liste), cu cache `pagina`:
 *
 *  - `blog:lista`: interiorul containerului modulului de blog Divi (grila): articolele paginii cerute, în markup-ul modulului (poza
 *    de 400×250, titlul, „de <autor> | <dată>”, rezumatul), și paginarea („« Intrări Mai Vechi”, „Următoarele Intrări »”); o listă
 *    goală, mesajul „Niciun Rezultat” al temei. Lista e a blogului sau a categoriei din calea cererii (Liste::dinCale), pagina din
 *    `<bază>page/<n>/`. Numărul modulului (`et_pb_blog_item_<m>_<i>`) și încărcarea pozelor (după prima, `loading="lazy"` în lista
 *    din conținutul unei pagini, nimic într-un șablon al temei) sunt cele din octeții capturați;
 *  - `blog:categorii`: legăturile categoriilor de deasupra listei (`<a href="/category/<slug>/">Nume</a>`, după nume, fără
 *    „Uncategorized”), pe care un script al temei le cerea din `/wp-json/`, care nu mai există; la dovadă, octeții capturați (starea
 *    de dinaintea scriptului).
 *
 * Toate valorile din panou ies scăpate; titlul și rezumatul sunt HTML-ul articolului (ca în WordPress).
 */
final class RandareLista implements Randator
{
    /** Începutul conținutului containerului, înaintea articolelor. */
    public const INCEPUT = "\n\t\t\t\t\t\t<div class=\"et_pb_salvattore_content\" data-columns>\n\t\t\t";

    /** Între două articole. */
    public const INTRE = "\n\t\t\t\t\n\t\t\t";

    /** Lista goală (mesajul temei, ca în căutarea capturată fără rezultate). */
    public const GOALA = "\n\t\t\t\t\t\t<div class=\"entry\">\n\t<h2 class=\"not-found-title\">Niciun Rezultat</h2>\n\t<p>Pagina căutată nu a fost găsită."
        . " Încercați o căutare mai profundă sau folosiți navigarea de deasupra pentru localizarea postării.</p>\n</div>\n\n\t\t\t\t\t";

    /** Lunile scurte ale datei (`M` din „M j, Y”, în traducerea românească a WordPress). */
    public const LUNI = [1 => 'ian.', 'feb.', 'mart.', 'apr.', 'mai', 'iun.', 'iul.', 'aug.', 'sept.', 'oct.', 'nov.', 'dec.'];

    public function randeaza(ContextRegiune $ctx): string
    {
        $db = $ctx->db;
        if (!$db instanceof PDO) {
            return $ctx->capturat();
        }
        if ($ctx->regiune() === 'blog:categorii') {
            return $ctx->laDovada() ? $ctx->capturat() : self::categorii($db);
        }
        // Numele categoriei arhivei (pista B5; ca single_cat_title, scăpat).
        if ($ctx->regiune() === 'categorie:nume') {
            $c = $ctx->laDovada() ? null : Liste::dinCale($db, $ctx->cale)['categorie'];
            if ($c === null || Articole::formaSimpla((string) $c['name']) === Articole::formaSimpla(strip_tags($ctx->capturat()))) {
                return $ctx->capturat();
            }
            return Articole::titlu((string) $c['name']);
        }
        $l = Liste::dinCale($db, $ctx->cale);
        $cat = $l['fel'] === 'categorie' ? ($l['categorie'] === null ? -1 : (int) $l['categorie']['id']) : null;
        // La dovadă (importul), doar articolele venite din WordPress: un articol scris între timp în panou nu e în lista capturată.
        $doarImportate = $ctx->laDovada();
        $articole = $cat === -1 ? [] : Liste::articole($db, $cat, $l['pagina'], $doarImportate);
        $baza = rtrim($l['baza'], '/') . '/';
        return self::lista($db, $articole, [
            'modul' => self::modul($ctx->capturat()),
            'lenes' => self::lenes($ctx->capturat()),
            'pagina' => $l['pagina'],
            'pagini' => $cat === -1 ? 1 : Liste::pagini($db, $cat, $doarImportate),
            'adresa' => static fn (int $n): string => $baza . ($n > 1 ? 'page/' . $n . '/' : '') . '?et_blog',
            'rezumat' => Liste::setari($db)['rezumat'],
        ]);
    }

    public function normalizari(): array
    {
        return [];
    }

    /**
     * Conținutul containerului listei: articolele, apoi paginarea (o listă goală: doar mesajul temei).
     *
     * @param list<array<string, mixed>> $articole Liste::articole
     * @param array{modul: int, lenes: bool, pagina: int, pagini: int, adresa: callable(int): string, rezumat: int} $o
     */
    public static function lista(PDO $db, array $articole, array $o): string
    {
        $bucati = [];
        foreach (array_values($articole) as $i => $a) {
            $bucati[] = self::articol($db, $a, (int) $o['modul'], $i, (bool) $o['lenes'], (int) $o['rezumat']);
        }
        return self::cadru($bucati, (int) $o['pagina'], (int) $o['pagini'], $o['adresa']);
    }

    /**
     * Conținutul containerului grilei din articolele gata randate (element()): ele, apoi paginarea; nimic: mesajul temei.
     * `$adresa(n)` dă adresa paginii n (scăpată aici ca `esc_url`: „&” ca `&#038;`).
     *
     * @param list<string> $bucati
     * @param callable(int): string $adresa
     */
    public static function cadru(array $bucati, int $n, int $pagini, callable $adresa): string
    {
        if ($bucati === []) {
            return self::GOALA;
        }
        $url = static fn (string $u): string => str_replace('&amp;', '&#038;', self::h($u));
        $mai = $n < $pagini ? '<a href="' . $url($adresa($n + 1)) . '" >&laquo; Intrări Mai Vechi</a>' : '';
        $noi = $n > 1 ? '<a href="' . $url($adresa($n - 1)) . '" >Următoarele Intrări &raquo;</a>' : '';
        return self::INCEPUT . implode(self::INTRE, $bucati) . "\n\t\t\t\t</div><div><div class=\"pagination clearfix\">\n\t<div class=\"alignleft\">" . $mai
            . "</div>\n\t<div class=\"alignright\">" . $noi . "</div>\n</div></div>";
    }

    /** @param array<string, mixed> $a */
    private static function articol(PDO $db, array $a, int $modul, int $i, bool $lenes, int $lungime): string
    {
        $poza = self::poza((string) ($a['featured_image_url'] ?? ''));
        $clase = 'post type-post status-publish format-standard' . ($poza !== null ? ' has-post-thumbnail' : '') . ' hentry';
        foreach ((array) $a['categorii'] as $s) {
            $clase .= ' ' . self::clasa('category-', (string) $s);
        }
        foreach ((array) $a['etichete'] as $s) {
            $clase .= ' ' . self::clasa('tag-', (string) $s);
        }
        $meta = '';
        if (is_array($a['autor'] ?? null)) {
            $nume = (string) $a['autor']['nume'];
            $meta = 'de <span class="author vcard"><a href="/author/' . self::h(rawurlencode((string) $a['autor']['slug'])) . '/" title="Postări de '
                . self::h($nume) . '" rel="author">' . htmlspecialchars($nume, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a></span> | ';
        }
        $meta .= '<span class="published">' . self::data((string) $a['published_at']) . '</span>';
        return self::element(['id' => (int) $a['id_afisat'], 'url' => (string) $a['cale'], 'titlu' => Liste::titlu($a), 'poza' => $poza, 'clase' => $clase,
            'meta' => $meta, 'rezumat' => self::rezumat($a, $lungime)], $modul, $i, $lenes, null);
    }

    /**
     * Un articol al grilei modulului de blog Divi (`et_pb_post`), pentru orice fel de rezultat (articol, pagină, produs): id-ul,
     * adresa, titlul (HTML-ul lui), poza (`[original, 400×250]` sau null: atunci `et_pb_no_thumb`), clasele felului (`post type-post …`),
     * rândul de meta (HTML), rezumatul (`<p>…</p>\n`) și, în căutare, legătura „citește mai mult” (`$maiMult`, textul ei).
     *
     * @param array{id: int, url: string, titlu: string, poza: ?array{0: string, 1: string}, clase: string, meta: string, rezumat: string} $x
     */
    public static function element(array $x, int $modul, int $i, bool $lenes, ?string $maiMult): string
    {
        $url = self::h($x['url']);
        $poza = $x['poza'];
        $clase = 'et_pb_post clearfix' . ($poza === null ? ' et_pb_no_thumb' : '') . ' et_pb_blog_item_' . $modul . '_' . $i . ' post-' . (int) $x['id'] . ' ' . $x['clase'];
        $h = '<article id="post-' . (int) $x['id'] . '" class="' . self::h(trim((string) preg_replace('/ +/', ' ', $clase))) . "\">\n\n\t\t\t\t";
        if ($poza !== null) {
            $incarcare = $i === 0 ? 'fetchpriority="high" ' : ($lenes ? 'loading="lazy" ' : '');
            $h .= '<div class="et_pb_image_container"><a href="' . $url . '" class="entry-featured-image-url"><img ' . $incarcare . 'decoding="async" src="'
                . self::h($poza[1]) . '" alt="' . htmlspecialchars($x['titlu'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false) . '" class="" srcset="' . self::h($poza[0])
                . ' 479w, ' . self::h($poza[1]) . ' 480w " sizes="(max-width:479px) 479px, 100vw "  width="400" height="250" /></a></div>';
        }
        $h .= "\n\t\t\t\t\t\t\t\t\t\t\t\t\t\t<h2 class=\"entry-title\">\n\t\t\t\t\t\t\t\t\t\t\t\t\t<a href=\"" . $url . '">' . $x['titlu'] . "</a>\n\t\t\t\t\t\t\t\t\t\t\t</h2>\n\t\t\t\t\n\t\t\t\t\t";
        return $h . '<p class="post-meta">' . $x['meta'] . '</p><div class="post-content"><div class="post-content-inner et_multi_view_hidden">' . $x['rezumat'] . '</div>'
            . ($maiMult !== null ? '<a href="' . $url . '" class="more-link">' . htmlspecialchars($maiMult, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>' : '')
            . "</div>\t\t\t\n\t\t\t</article>";
    }

    /**
     * Rezumatul: cel scris de mână (scăpat, fără să strice entitățile lui), altfel ca `truncate_post` al temei: textul fără etichete
     * și fără spațiile în plus, tăiat la `$lungime` caractere, fără ultimul cuvânt (poate tăiat), cu „...”, dacă HTML-ul are mai mult
     * de `$lungime` octeți. Un articol doar pentru membri nu are rezumat din textul lui.
     *
     * @param array<string, mixed> $a
     */
    public static function rezumat(array $a, int $lungime): string
    {
        $manual = trim((string) ($a['excerpt'] ?? ''));
        if ($manual !== '') {
            return '<p>' . htmlspecialchars($manual, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false) . "</p>\n";
        }
        if (AccesMembri::restrictionat($a)) {
            return "<p></p>\n";
        }
        return '<p>' . self::taie((string) ($a['content'] ?? ''), $lungime) . "</p>\n";
    }

    /** `truncate_post($lungime)` al temei Divi pe HTML-ul articolului (fără `<p>`). */
    public static function taie(string $html, int $lungime): string
    {
        return self::scurteaza(self::text($html), strlen($html), $lungime);
    }

    /** Textul HTML-ului, ca `et_wp_trim_words`: fără scripturi, stiluri și etichete, cu spațiile strânse (entitățile rămân). */
    public static function text(string $html): string
    {
        $t = strip_tags((string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $html));
        return trim((string) preg_replace('/[\n\r\t ]+/', ' ', $t), ' ');
    }

    /** Textul (text()) tăiat la `$lungime` caractere; „...” în locul ultimului cuvânt dacă HTML-ul are mai mult de `$lungime` octeți. */
    public static function scurteaza(string $t, int $octetiHtml, int $lungime): string
    {
        $puncte = $octetiHtml > $lungime;
        if (mb_strlen($t, 'UTF-8') > $lungime) {
            $t = mb_substr($t, 0, $lungime, 'UTF-8');
        }
        $t = rtrim($t);
        if ($puncte) {
            $cuvinte = explode(' ', $t);
            array_pop($cuvinte);
            $t = implode(' ', $cuvinte) . '...';
        }
        return $t;
    }

    /** Data ca „M j, Y” în românește (`aug. 18, 2026`). */
    public static function data(string $data): string
    {
        $t = strtotime($data);
        if ($t === false) {
            return '';
        }
        return self::LUNI[(int) date('n', $t)] . ' ' . date('j, Y', $t);
    }

    /**
     * Poza principală a articolului: `[originalul, mărimea de 400×250]`, mărimea din fișierul `-400x250` de lângă original (dacă
     * există pe disc, ca decuparea făcută de WordPress; a unei poze mari, `-scaled`, din numele ei fără `-scaled`), altfel
     * originalul; null fără poză.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function poza(string $url): ?array
    {
        if ($url === '') {
            return null;
        }
        // Mărimea se face din numele încărcat, nu din copia micșorată a unei poze mari (`-scaled`, WordPress 5.3+).
        $varianta = (string) preg_replace('/(?:-scaled)?(\.[A-Za-z0-9]{2,5})$/', '-400x250$1', $url);
        $cale = rawurldecode($varianta);
        if ($varianta !== $url && str_starts_with($cale, '/') && !str_contains($cale, '..') && !str_contains($cale, "\0") && is_file(Paths::public(ltrim($cale, '/')))) {
            return [$url, $varianta];
        }
        return [$url, $url];
    }

    /**
     * Legăturile categoriilor (cele active, după nume, fără cea numită „Uncategorized”, ca scriptul temei), lipite. Adresa e a arhivei
     * capturate a categoriei (a unei subcategorii: `/category/<părinte>/<copil>/`), altfel `/category/<slug>/`.
     */
    public static function categorii(PDO $db): string
    {
        try {
            $randuri = $db->query('SELECT name, slug FROM blog_categories WHERE is_active = 1 ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC);
            $arhive = $db->query("SELECT cale FROM pagini_capturate WHERE tip = 'arhiva' AND cale LIKE '/category/%' ORDER BY cale")->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable) {
            return '';
        }
        $cai = self::caiCategorii($arhive);
        $h = '';
        foreach ($randuri as $r) {
            if (mb_strtolower((string) $r['name'], 'UTF-8') === 'uncategorized') {
                continue;
            }
            $cale = $cai[(string) $r['slug']] ?? '/category/' . rawurlencode((string) $r['slug']) . '/';
            $h .= '<a href="' . self::h($cale) . '">' . htmlspecialchars((string) $r['name'], ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
        }
        return $h;
    }

    /**
     * Adresa arhivei capturate a fiecărei categorii, după slug (ultimul segment). @param list<mixed>|null $arhive căile, sau null (din bază)
     * @return array<string, string>
     */
    public static function caiCategorii(?array $arhive = null, ?PDO $db = null): array
    {
        if ($arhive === null) {
            try {
                $arhive = $db instanceof PDO ? $db->query("SELECT cale FROM pagini_capturate WHERE tip = 'arhiva' AND cale LIKE '/category/%' ORDER BY cale")
                    ->fetchAll(PDO::FETCH_COLUMN) : [];
            } catch (\Throwable) {
                $arhive = [];
            }
        }
        $cai = [];
        foreach ($arhive as $c) {
            $c = (string) $c;
            if (\App\Support\CadruCapturat\Regiuni::caleCategorie($c) && \App\Support\CadruCapturat\Regiuni::paginaListei($c) === null) {
                $parti = explode('/', trim(rawurldecode($c), '/'));
                $cai[(string) end($parti)] ??= $c;
            }
        }
        return $cai;
    }

    /** Numărul modulului din octeții capturați (`et_pb_blog_item_<m>_`), implicit 0. */
    public static function modul(string $capturat): int
    {
        return preg_match('/\bet_pb_blog_item_(\d{1,4})_\d/', $capturat, $m) === 1 ? (int) $m[1] : 0;
    }

    /** Pozele de după prima au `loading="lazy"` în lista capturată (lista din conținutul unei pagini)? */
    public static function lenes(string $capturat): bool
    {
        return str_contains($capturat, '<img loading="lazy" decoding="async"');
    }

    /** O clasă a unui termen, ca `sanitize_html_class` (fără caracterele din afara lui `A-Za-z0-9_-`, cu octeții codați scoși). */
    public static function clasa(string $prefix, string $slug): string
    {
        $c = (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) preg_replace('/%[a-fA-F0-9]{2}/', '', $prefix . $slug));
        return $c === rtrim($prefix, '-') . '-' ? '' : $c;
    }

    public static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

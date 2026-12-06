<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use App\Support\CadruCapturat;
use App\Support\Paths;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Articolele scrise în panou pe un site mutat pe cadrul capturat (pista B5; docs/MAGAZIN-WC.md, „B5. Articolele noi”): pagina lor e
 * documentul-șablon al articolelor (`sablon:articol`, pagina capturată a unui articol importat), la adresa `/<slug>/` (forma
 * permalinkurilor WordPress `/%postname%/`), cu regiunile `articol:*` din articol și capul pe jetoanele `articol.*` și `seo.*`:
 * titlul SEO (cel scris, altfel titlul cu sufixul capturat, „ | <site>”), descrierea (cea scrisă, altfel rezumatul, altfel primele
 * 55 de cuvinte ale textului, ca AIOSEO), canonicalul (adresa), datele (`article:published_time`/`modified_time`, în GMT), autorul,
 * id-ul (`postid-<n>`, după cele importate) și datele structurate (JsonLdArticol); legăturile fără sens în CMS (fluxul comentariilor,
 * oEmbed, shortlink) nu apar.
 */
final class ArticoleNoi
{
    /** Documentul-șablon al articolelor, sau null. @return array<string, mixed>|null */
    public static function sablon(PDO $db): ?array
    {
        $cheie = spl_object_id($db);
        if (!array_key_exists($cheie, self::$sablon)) {
            $doc = CadruCapturat::document($db, cheie: 'sablon:articol');
            $vi = $doc !== null ? json_decode((string) ($doc['valori_import'] ?? ''), true) : null;
            // Doar tăiat cu valorile articolului lui (jetoanele `articol.*`, Plan::sablonArticol) și cu capul SEO pe jetoane: altfel
            // capul ar fi al articolului capturat.
            self::$sablon[$cheie] = $doc !== null && ($doc['tip'] ?? '') === 'sablon_articol' && ($doc['seo'] ?? '') === 'jetoane'
                && is_array($vi) && is_array($vi['articol'] ?? null) && is_string($vi['articol']['site'] ?? null) ? $doc : null;
        }
        return self::$sablon[$cheie];
    }

    /** @var array<int, array<string, mixed>|null> */
    private static array $sablon = [];

    /** Uită șablonul citit (importul, testele). */
    public static function reseteaza(): void
    {
        self::$sablon = [];
    }

    /**
     * Articolul publicat scris în panou (fără pagină capturată) de la calea `/<slug>/`, sau null.
     *
     * @return array<string, mixed>|null
     */
    public static function dupaCale(PDO $db, string $cale): ?array
    {
        if (preg_match('#^/([^/?\#]{1,600})/$#D', $cale, $m) !== 1) {
            return null;
        }
        $slug = rawurldecode($m[1]);
        try {
            $q = $db->prepare("SELECT p.* FROM blog_posts p WHERE p.slug = ? AND p.is_published = 1 AND p.deleted_at IS NULL AND p.published_at <= NOW()
                AND (COALESCE(p.wp_post_id, 0) = 0 OR NOT EXISTS (SELECT 1 FROM pagini_capturate pc WHERE pc.tip = 'articol' AND pc.cheie = CONCAT('articol:', p.wp_post_id)))
                ORDER BY p.id LIMIT 1");
            $q->execute([$slug]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }
        // Colația bazei nu deosebește literele mari și diacriticele: adresa e a articolului doar scrisă întocmai.
        return is_array($r) && (string) $r['slug'] === $slug ? $r : null;
    }

    /** Blogul e al unui site mutat pe cadrul capturat (articolele la `/<slug>/`: un articol importat sau șablonul articolelor)? */
    public static function blogCapturat(PDO $db): bool
    {
        if (\App\Support\Tema::cadru() !== 'capturat') {
            return false;
        }
        try {
            return (bool) $db->query("SELECT 1 FROM pagini_capturate WHERE tip IN ('articol', 'sablon_articol') LIMIT 1")->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Un articol nou scris în panou: dacă adresa lui (`/<slug>/`) e a unei pagini sau a altui document capturat (care se arată în locul
     * lui), ori dacă blogul n-are șablonul articolelor (articolul n-are pagină), mesajul pentru admin; altfel ''.
     */
    public static function avertismentAdresa(PDO $db, int $id): string
    {
        try {
            $q = $db->prepare('SELECT slug, wp_post_id FROM blog_posts WHERE id = ?');
            $q->execute([$id]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return '';
        }
        if (!is_array($r) || (int) ($r['wp_post_id'] ?? 0) > 0) {
            return '';
        }
        if (self::sablon($db) === null) {
            return ' Atenție: site-ul n-are încă șablonul articolelor (din importul WordPress), deci articolul nu are pagină și nu apare în blog.';
        }
        $cale = self::cale((string) $r['slug']);
        return self::adresaLibera($db, $cale, null) ? '' : ' Atenție: adresa ' . $cale . ' e și a unei pagini, care se arată în locul articolului; alege alt slug.';
    }

    /**
     * Ținta arhivei unui autor al blogului (`/author/<slug>/`, autorul activ în panou): lista blogului (setarea `cale_blog`), sau null.
     */
    public static function arhivaAutorului(PDO $db, string $cale): ?string
    {
        if (preg_match('#^/author/([^/]{1,190})/?$#D', $cale, $m) !== 1 || !\App\Support\Plugins::vizibil('blog')) {
            return null;
        }
        $tinta = Liste::setari($db)['cale_blog'] ?? null;
        if (!is_string($tinta)) {
            return null;
        }
        try {
            $q = $db->prepare('SELECT slug FROM blog_authors WHERE slug = ? AND is_active = 1 LIMIT 1');
            $q->execute([rawurldecode($m[1])]);
            $s = $q->fetchColumn();
        } catch (Throwable) {
            return null;
        }
        return $s !== false && (string) $s === rawurldecode($m[1]) ? $tinta : null;
    }

    /** Adresa unui articol scris în panou (`/<slug>/`, codată ca WordPress). */
    public static function cale(string $slug): string
    {
        return '/' . rawurlencode($slug) . '/';
    }

    /**
     * Slug-ul unui articol schimbat în panou (AdminController, după salvare): adresa lui se mută, iar cea veche primește 301 spre ea
     * (Redirectionari). Un articol importat își mută documentul capturat (ultimul segment al căii lui, deci și o formă de permalink
     * cu dată), cu canonicalul lui SEO dacă era adresa veche; unul scris în panou trece de la `/<slug vechi>/` la `/<slug nou>/`. O
     * adresă nouă care e deja a unei pagini sau a altui document capturat: articolul importat rămâne la adresa veche (mesajul o
     * spune), iar unul scris în panou ar fi ascuns de pagină (tot mesajul). Întoarce mesajul pentru admin ('' fără nimic de spus).
     */
    public static function laSchimbareaSlugului(PDO $db, int $id, string $slugVechi, string $autor = ''): string
    {
        try {
            $q = $db->prepare('SELECT id, slug, wp_post_id FROM blog_posts WHERE id = ?');
            $q->execute([$id]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return '';
        }
        if (!is_array($r) || $slugVechi === '' || (string) $r['slug'] === $slugVechi) {
            return '';
        }
        $slugNou = (string) $r['slug'];
        $wp = (int) ($r['wp_post_id'] ?? 0);
        $doc = $wp > 0 ? CadruCapturat::document($db, cheie: 'articol:' . $wp) : null;
        if ($doc !== null && ($doc['tip'] ?? '') === 'articol') {
            $vechi = (string) $doc['cale'];
            // Ultimul segment al căii trebuie să fie slug-ul vechi (permalinkurile `/%postname%/`, cu sau fără dată în față).
            if (preg_match('#/([^/]+)/$#D', $vechi, $ms) !== 1 || rawurldecode($ms[1]) !== $slugVechi) {
                return ' Adresa articolului (' . $vechi . ') nu se termină cu slug-ul lui, deci n-a fost mutată: rămâne ' . $vechi . '.';
            }
            $nou = substr($vechi, 0, -strlen($ms[1]) - 1) . rawurlencode($slugNou) . '/';
            if (!self::adresaLibera($db, $nou, (string) $doc['cheie'])) {
                return ' Adresa nouă (' . $nou . ') e deja a altei pagini: articolul a rămas la ' . $vechi . '.';
            }
            try {
                $db->prepare('UPDATE pagini_capturate SET cale = ?, cale_hash = ? WHERE id = ?')->execute([$nou, hash('sha256', $nou), (int) $doc['id']]);
                // Canonicalul importat era adresa absolută veche: acum e cea nouă (altul, scris de om, rămâne).
                $q = $db->prepare("SELECT canonical_url FROM seo_pages WHERE page_type = 'blog_post' AND page_ref = ?");
                $q->execute([(string) $id]);
                $canonical = (string) ($q->fetchColumn() ?: '');
                if (preg_match('#^(https?://[^/?\#]+)(/.*)$#Di', $canonical, $m) === 1 && $m[2] === $vechi) {
                    $db->prepare("UPDATE seo_pages SET canonical_url = ? WHERE page_type = 'blog_post' AND page_ref = ?")->execute([$m[1] . $nou, (string) $id]);
                }
            } catch (Throwable) {
                return ' Adresa articolului n-a putut fi mutată: a rămas ' . $vechi . '.';
            }
        } else {
            // Un articol fără pagină (nepublicat, ori fără șablonul articolelor) n-are o adresă de mutat.
            try {
                $q = $db->prepare('SELECT is_published, deleted_at FROM blog_posts WHERE id = ?');
                $q->execute([$id]);
                $st = $q->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable) {
                $st = false;
            }
            if (!is_array($st) || (int) $st['is_published'] !== 1 || $st['deleted_at'] !== null || self::sablon($db) === null) {
                return '';
            }
            $vechi = self::cale($slugVechi);
            $nou = self::cale($slugNou);
        }
        if ($autor === '') {
            try {
                $q = $db->prepare('SELECT email FROM admins WHERE id = ? LIMIT 1');
                $q->execute([(int) \App\Support\Auth::id()]);
                $autor = (string) ($q->fetchColumn() ?: '');
            } catch (Throwable) {
            }
        }
        $rez = \App\Support\Redirectionari::laSchimbareaAdresei($db, $vechi, $nou, $autor);
        $mesaj = $rez['mesaj'] !== '' ? ' ' . rtrim((string) $rez['mesaj'], '.') . '.' : '';
        if ($doc === null && !self::adresaLibera($db, $nou, null)) {
            $mesaj .= ' Atenție: adresa ' . $nou . ' e și a unei pagini, care se arată în locul articolului; alege alt slug.';
        }
        return $mesaj;
    }

    /**
     * Calea e liberă pentru un articol: nu e a altui document capturat (în afară de `$cheieProprie`) și nici a unei pagini publicate.
     */
    public static function adresaLibera(PDO $db, string $cale, ?string $cheieProprie): bool
    {
        try {
            $q = $db->prepare('SELECT cheie FROM pagini_capturate WHERE cale_hash = ?');
            $q->execute([hash('sha256', $cale)]);
            $c = $q->fetchColumn();
            if ($c !== false && (string) $c !== (string) $cheieProprie) {
                return false;
            }
            if (preg_match('#^/([^/]+)/$#D', $cale, $m) === 1) {
                $q = $db->prepare('SELECT slug FROM pages WHERE slug = ? AND deleted_at IS NULL');
                $q->execute([rawurldecode($m[1])]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $s) {
                    if (mb_strtolower((string) $s) === mb_strtolower(rawurldecode($m[1]))) {
                        return false;
                    }
                }
            }
        } catch (Throwable) {
            return false;
        }
        return true;
    }

    /**
     * Valorile cererii pentru documentul-șablon randat pentru un articol din panou: `articol` (jetoanele `articol.*`) și `seo`.
     *
     * @param array<string, mixed> $doc documentul-șablon
     * @param array<string, mixed> $articol rândul din `blog_posts`
     * @return array{articol: array<string, string>, seo: array<string, string>}
     */
    public static function cerere(PDO $db, array $doc, array $articol): array
    {
        $vi = json_decode((string) ($doc['valori_import'] ?? ''), true);
        $cap = is_array($vi) && is_array($vi['articol'] ?? null) ? $vi['articol'] : [];
        $a = Liste::completeaza($db, [$articol])[0];
        $site = rtrim((string) ($cap['site'] ?? ''), '/');
        $url = $site . (string) $a['cale'];
        $titlu = trim((string) $a['title']);
        $seo = CadruCapturat::seoArticol($db, (int) $a['id']);
        $seo['titlu'] ??= $titlu . (string) ($cap['sufix_titlu'] ?? '');
        $seo['descriere'] ??= self::descriere($a);
        $seo['canonical'] ??= $url;
        // Poza SEO (Open Graph, Twitter, cât șablonul o are pe jeton): a articolului, nu a articolului-șablon.
        $poza = self::poza($site, (string) ($a['featured_image_url'] ?? ''));
        $seo['imagine'] ??= $poza !== null ? $poza['url'] : '';
        $autor = is_array($a['autor'] ?? null) ? $a['autor'] : null;
        $numeAutor = $autor !== null ? (string) $autor['nume'] : '';
        $urlAutor = $autor !== null ? $site . '/author/' . rawurlencode((string) $autor['slug']) . '/' : '';
        $publicat = (string) $a['published_at'];
        $modificat = (string) (($a['updated_at'] ?? '') !== '' && (string) $a['updated_at'] > $publicat ? $a['updated_at'] : $publicat);
        $categorii = [];
        $cai = RandareLista::caiCategorii(null, $db);
        foreach ((array) $a['categorii'] as $k => $slug) {
            $categorii[] = ['nume' => (string) ($a['categorii_nume'][$k] ?? $slug), 'url' => $site . ($cai[(string) $slug] ?? '/category/' . rawurlencode((string) $slug) . '/')];
        }
        $json = null;
        if (is_string($cap['jsonld'] ?? null) && $cap['jsonld'] !== '' && ($cap['jsonld_dovedit'] ?? false) === true) {
            $json = JsonLdArticol::pentru((string) $cap['jsonld'], [
                'url' => $url, 'nume' => (string) $seo['titlu'], 'titlu' => $titlu, 'descriere' => (string) $seo['descriere'],
                'imagine' => $poza,
                'publicat' => self::iso($publicat), 'modificat' => self::iso($modificat),
                'categorii' => $categorii, 'sectiune' => $categorii !== [] ? implode(', ', array_column($categorii, 'nume')) : null,
                'autor' => ['url' => $urlAutor, 'nume' => $numeAutor],
            ]);
        }
        return [
            'articol' => [
                'id' => (string) $a['id_afisat'],
                'publicat' => self::isoGmt($publicat),
                'modificat' => self::isoGmt($modificat),
                'autor' => $numeAutor,
                // Un „<” din date n-ar mai putea închide sau schimba elementul <script> (wp_json_encode scapă doar „/”).
                // `{{` (un „{{ax:” din titlu sau din text) nu poate rămâne: ar fi citit ca jeton.
                'jsonld' => str_replace(['<', '{{'], ['\u003C', '{\u007B'], $json ?? '{"@context":"https:\/\/schema.org","@graph":[]}'),
            ],
            'seo' => array_map('strval', $seo),
        ];
    }

    /** Descrierea implicită (AIOSEO `#post_excerpt`): rezumatul scris, altfel primele 55 de cuvinte ale textului. @param array<string, mixed> $a */
    public static function descriere(array $a): string
    {
        $rezumat = trim((string) ($a['excerpt'] ?? ''));
        $text = $rezumat !== '' ? $rezumat : html_entity_decode(strip_tags((string) ($a['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $cuvinte = preg_split('/[\s\x{00A0}]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return implode(' ', array_slice($cuvinte, 0, 55));
    }

    /** Data locală a site-ului ca ISO 8601 cu decalajul ei (`2026-08-18T17:27:13+03:00`). */
    public static function iso(string $local): string
    {
        try {
            return (new DateTimeImmutable($local, new DateTimeZone(date_default_timezone_get())))->format('Y-m-d\TH:i:sP');
        } catch (Throwable) {
            return '';
        }
    }

    /** Data locală a site-ului în GMT, ca `article:published_time` (`2026-08-18T14:27:13+00:00`). */
    public static function isoGmt(string $local): string
    {
        $g = Flux::gmt($local);
        return $g !== '' ? str_replace(' ', 'T', $g) . '+00:00' : '';
    }

    /**
     * Poza principală pentru datele structurate: adresa absolută și mărimea fișierului (din `public/`), sau null.
     *
     * @return array{url: string, latime: int, inaltime: int, legenda: null}|null
     */
    private static function poza(string $site, string $url): ?array
    {
        if ($url === '') {
            return null;
        }
        $cale = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $abs = preg_match('#^https?://#i', $url) === 1 ? $url : $site . $url;
        $latime = 0;
        $inaltime = 0;
        $dec = rawurldecode($cale);
        if (str_starts_with($dec, '/') && !str_contains($dec, '..') && !str_contains($dec, "\0")) {
            $f = Paths::public(ltrim($dec, '/'));
            if (is_file($f) && ($d = @getimagesize($f)) !== false) {
                [$latime, $inaltime] = [(int) $d[0], (int) $d[1]];
            }
        }
        return $latime > 0 ? ['url' => $abs, 'latime' => $latime, 'inaltime' => $inaltime, 'legenda' => null] : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use App\Support\AccesMembri;
use App\Support\CadruCapturat\Regiuni;
use App\Support\Plugins;
use App\Support\Settings;
use PDO;
use Throwable;

/**
 * Listele de articole ale blogului unui site mutat pe cadrul capturat (pista B; docs/MAGAZIN-WC.md, „B. Blogul”): lista blogului
 * (pagina capturată a blogului, toate articolele) și lista unei categorii (arhiva ei capturată, `/category/<slug>/`), fiecare pe
 * pagini (`<bază>page/<n>/`), cu articolele publicate (publicat, nu în coș, cu data publicării trecută), cele mai noi întâi, ca
 * WordPress. Un articol doar pentru membri apare cât pluginul membri e pe site (titlul și rezumatul scris de mână, niciodată un
 * rezumat din textul lui: lista e aceeași pentru toți vizitatorii, deci poate sta în cache); fără plugin, nu apare (pagina lui e 404).
 *
 * Setările listelor (`settings` → `blog_capturat`, JSON, scrise de import din lista capturată): câte articole are o pagină
 * (`pe_pagina`) și lungimea rezumatului făcut din text (`rezumat`, în caractere, ca modulul Divi).
 */
final class Liste
{
    /** Cheia din `settings` (JSON). */
    public const CHEIE = 'blog_capturat';

    /** Valorile implicite ale modulului de blog Divi (10 articole pe pagină, rezumatul de 270 de caractere). */
    public const IMPLICITE = ['pe_pagina' => 10, 'rezumat' => 270];

    private static ?array $setari = null;

    /** @return array{pe_pagina: int, rezumat: int, id_baza?: int, cautare_pe_pagina?: int, cautare_rezumat?: int, cautare_mai_mult?: string} */
    public static function setari(?PDO $db): array
    {
        if (self::$setari !== null) {
            return self::$setari;
        }
        $s = self::IMPLICITE;
        if ($db instanceof PDO) {
            try {
                $j = json_decode((string) (Settings::all($db)[self::CHEIE] ?? ''), true);
                if (is_array($j)) {
                    foreach (['pe_pagina' => [1, 100], 'rezumat' => [1, 5000], 'id_baza' => [0, PHP_INT_MAX], 'cautare_pe_pagina' => [1, 100],
                        'cautare_rezumat' => [1, 5000]] as $k => [$min, $max]) {
                        if (is_int($j[$k] ?? null) && $j[$k] >= $min && $j[$k] <= $max) {
                            $s[$k] = $j[$k];
                        }
                    }
                    // Id-urile WordPress ale categoriilor importate (`category-<id>` pe arhiva lor) și baza celor noi (pista B5).
                    if (is_int($j['id_baza_categorii'] ?? null) && $j['id_baza_categorii'] >= 0) {
                        $s['id_baza_categorii'] = $j['id_baza_categorii'];
                    }
                    if (is_array($j['categorii_wp'] ?? null)) {
                        $s['categorii_wp'] = [];
                        foreach ($j['categorii_wp'] as $k => $v) {
                            if (is_int($v)) {
                                $s['categorii_wp'][(string) $k] = $v;
                            }
                        }
                    }
                    // Adresa listei blogului (pista B5: ținta arhivelor autorilor adăugați în panou).
                    if (is_string($j['cale_blog'] ?? null) && preg_match('#^/(?![/\\\\])[^\s?\#\\\\]{0,200}$#D', $j['cale_blog']) === 1) {
                        $s['cale_blog'] = $j['cale_blog'];
                    }
                    // Textul legăturii „citește mai mult” a căutării (pista B4), din captură.
                    if (is_string($j['cautare_mai_mult'] ?? null) && $j['cautare_mai_mult'] !== '' && mb_strlen($j['cautare_mai_mult']) <= 100) {
                        $s['cautare_mai_mult'] = $j['cautare_mai_mult'];
                    }
                }
            } catch (Throwable) {
            }
        }
        return self::$setari = $s;
    }

    /** Uită setările citite (testele, importul). */
    public static function reseteaza(): void
    {
        self::$setari = null;
    }

    /**
     * Lista unei căi: a blogului sau a unei categorii (`/category/…/<slug>/`, categoria după slug, activă), cu pagina ei (din
     * `<bază>page/<n>/`, altfel 1). `categorie` e null pentru blog și pentru o categorie care nu (mai) există.
     *
     * @return array{fel: string, baza: string, pagina: int, categorie: ?array<string, mixed>}
     */
    public static function dinCale(PDO $db, string $cale): array
    {
        $pl = Regiuni::paginaListei($cale);
        $baza = $pl[0] ?? $cale;
        $n = $pl[1] ?? 1;
        if (!Regiuni::caleCategorie($baza)) {
            return ['fel' => 'blog', 'baza' => $baza, 'pagina' => $n, 'categorie' => null];
        }
        $parti = explode('/', trim(rawurldecode($baza), '/'));
        $slug = (string) end($parti);
        $cat = null;
        try {
            $q = $db->prepare('SELECT id, name, slug FROM blog_categories WHERE slug = ? AND is_active = 1 LIMIT 1');
            $q->execute([$slug]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            $cat = is_array($r) ? $r : null;
        } catch (Throwable) {
        }
        return ['fel' => 'categorie', 'baza' => $baza, 'pagina' => $n, 'categorie' => $cat];
    }

    /**
     * Documentul capturat al unei liste (cu regiunea `blog:lista`) se mai servește? Doar cu blogul pe site și, pentru arhiva unei
     * categorii, cât categoria există (activă); orice alt document, da.
     *
     * @param array<string, mixed> $doc rândul din `pagini_capturate`
     */
    public static function documentViu(PDO $db, array $doc): bool
    {
        try {
            $q = $db->prepare("SELECT 1 FROM regiuni_capturate WHERE document = ? AND regiune = 'blog:lista' LIMIT 1");
            $q->execute([(string) ($doc['cheie'] ?? '')]);
            if ($q->fetchColumn() === false) {
                return true;
            }
        } catch (Throwable) {
            return true;
        }
        if (!Plugins::vizibil('blog')) {
            return false;
        }
        $cale = (string) ($doc['cale'] ?? '');
        return !Regiuni::caleCategorie($cale) || self::dinCale($db, $cale)['categorie'] !== null;
    }

    /** Câte pagini are lista (cel puțin 1, și una goală). `$doarImportate`: doar articolele venite din WordPress (dovada importului). */
    public static function pagini(PDO $db, ?int $categorie, bool $doarImportate = false): int
    {
        return max(1, (int) ceil(self::numar($db, $categorie, $doarImportate) / self::setari($db)['pe_pagina']));
    }

    /** Câte articole publicate are lista (a blogului: null; a unei categorii: id-ul ei). */
    public static function numar(PDO $db, ?int $categorie, bool $doarImportate = false): int
    {
        [$unde, $param] = self::conditii($db, $categorie, $doarImportate);
        if ($unde === null) {
            return 0;
        }
        try {
            $q = $db->prepare('SELECT COUNT(*) FROM blog_posts p WHERE ' . $unde);
            $q->execute($param);
            return (int) $q->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Articolele paginii `$pagina` a listei, cele mai noi întâi, fiecare cu `autor` (numele și slug-ul, sau null), `categorii` și
     * `etichete` (slug-urile, după nume, ca WordPress; numele în `categorii_nume`, `etichete_nume`), `cale` (adresa paginii lui),
     * `titlu_capturat` (titlul din pagina lui capturată, sau null) și `id_afisat` (id-ul din markup).
     *
     * @return list<array<string, mixed>>
     */
    public static function articole(PDO $db, ?int $categorie, int $pagina, bool $doarImportate = false): array
    {
        $pe = self::setari($db)['pe_pagina'];
        return self::completeaza($db, self::randuri($db, $categorie, ($pagina - 1) * $pe, $pe, $doarImportate));
    }

    /**
     * Rândurile din `blog_posts` (filtrate de conditii()), de la `$deLa`, cel mult `$cate`.
     *
     * @return list<array<string, mixed>>
     */
    private static function randuri(PDO $db, ?int $categorie, int $deLa, int $cate, bool $doarImportate = false): array
    {
        [$unde, $param] = self::conditii($db, $categorie, $doarImportate);
        if ($unde === null || $deLa < 0 || $cate < 1) {
            return [];
        }
        try {
            $q = $db->prepare('SELECT p.* FROM blog_posts p WHERE ' . $unde . ' ORDER BY p.published_at DESC, p.id DESC LIMIT ' . $cate . ' OFFSET ' . $deLa);
            $q->execute($param);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Condițiile unui articol publicat al listei, sau null (blogul oprit: nicio listă).
     *
     * @return array{0: ?string, 1: list<int>}
     */
    private static function conditii(PDO $db, ?int $categorie, bool $doarImportate = false): array
    {
        if (!Plugins::vizibil('blog')) {
            return [null, []];
        }
        // Un articol scris în panou are pagină doar prin șablonul articolelor (pista B5); fără el nu intră în liste.
        $unde = 'p.is_published = 1 AND p.deleted_at IS NULL AND p.published_at <= NOW()'
            . ($doarImportate || ArticoleNoi::sablon($db) === null ? ' AND p.wp_post_id IS NOT NULL' : '');
        if (AccesMembri::areColoana($db, 'blog_posts') && !AccesMembri::membriPeSite()) {
            $unde .= ' AND p.requires_active_account = 0';
        }
        $param = [];
        if ($categorie !== null) {
            $unde .= ' AND p.id IN (SELECT l.post_id FROM blog_post_categories l WHERE l.category_id = ?)';
            $param[] = $categorie;
        }
        return [$unde, $param];
    }

    /**
     * Rândurile, cu autorul, termenii, adresa și titlul capturat ale fiecăruia (câte o cerere pentru toate).
     *
     * @param list<array<string, mixed>> $randuri
     * @return list<array<string, mixed>>
     */
    public static function completeaza(PDO $db, array $randuri): array
    {
        if ($randuri === []) {
            return [];
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $randuri);
        $semne = implode(',', array_fill(0, count($ids), '?'));
        $termeni = ['categorii' => [], 'etichete' => []];
        $nume = ['categorii' => [], 'etichete' => []];
        foreach (['categorii' => ['blog_post_categories', 'blog_categories', 'category_id'], 'etichete' => ['blog_post_tags', 'blog_tags', 'tag_id']] as $k => [$leg, $t, $col]) {
            try {
                $q = $db->prepare('SELECT l.post_id, t.slug, t.name FROM ' . $leg . ' l JOIN ' . $t . ' t ON t.id = l.' . $col . ' WHERE l.post_id IN (' . $semne
                    . ') ORDER BY t.name, t.id');
                $q->execute($ids);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $termeni[$k][(int) $r['post_id']][] = (string) $r['slug'];
                    $nume[$k][(int) $r['post_id']][] = (string) $r['name'];
                }
            } catch (Throwable) {
            }
        }
        $autori = [];
        $idAutori = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['author_id'] ?? 0), $randuri))));
        if ($idAutori !== []) {
            try {
                $q = $db->prepare('SELECT id, name, slug FROM blog_authors WHERE is_active = 1 AND id IN (' . implode(',', array_fill(0, count($idAutori), '?')) . ')');
                $q->execute($idAutori);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $autori[(int) $r['id']] = ['nume' => (string) $r['name'], 'slug' => (string) $r['slug']];
                }
            } catch (Throwable) {
            }
        }
        // Adresa și titlul capturat ale articolelor importate (documentul `articol:<id WordPress>` și regiunea lui `articol:titlu`).
        $chei = [];
        foreach ($randuri as $r) {
            if ((int) ($r['wp_post_id'] ?? 0) > 0) {
                $chei[] = 'articol:' . (int) $r['wp_post_id'];
            }
        }
        $cai = [];
        $titluri = [];
        if ($chei !== []) {
            $semneC = implode(',', array_fill(0, count($chei), '?'));
            try {
                $q = $db->prepare("SELECT cheie, cale FROM pagini_capturate WHERE tip = 'articol' AND cheie IN (" . $semneC . ')');
                $q->execute($chei);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $cai[(string) $r['cheie']] = (string) $r['cale'];
                }
                $q = $db->prepare("SELECT document, octeti FROM regiuni_capturate WHERE regiune = 'articol:titlu' AND n = 0 AND document IN (" . $semneC . ')');
                $q->execute($chei);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $titluri[(string) $r['document']] = (string) $r['octeti'];
                }
            } catch (Throwable) {
            }
        }
        // Id-ul din markup (`post-<id>`, și `guid`-ul din flux): al articolului WordPress; unul scris în panou primește unul după cele
        // importate (`id_baza`, scris de import: același cât timp nu se importă din nou), deci nu se poate potrivi cu al altuia.
        $maxWp = self::setari($db)['id_baza'] ?? null;
        if ($maxWp === null) {
            try {
                $maxWp = (int) $db->query('SELECT COALESCE(MAX(wp_post_id), 0) FROM blog_posts')->fetchColumn();
            } catch (Throwable) {
                $maxWp = 0;
            }
        }
        $rez = [];
        foreach ($randuri as $r) {
            $id = (int) $r['id'];
            $r['id_afisat'] = (int) ($r['wp_post_id'] ?? 0) > 0 ? (int) $r['wp_post_id'] : $maxWp + $id;
            $cheie = 'articol:' . (int) ($r['wp_post_id'] ?? 0);
            $r['autor'] = $autori[(int) ($r['author_id'] ?? 0)] ?? null;
            $r['categorii'] = $termeni['categorii'][$id] ?? [];
            $r['etichete'] = $termeni['etichete'][$id] ?? [];
            $r['categorii_nume'] = $nume['categorii'][$id] ?? [];
            $r['etichete_nume'] = $nume['etichete'][$id] ?? [];
            $r['cale'] = ($cai[$cheie] ?? '') !== '' ? $cai[$cheie] : '/' . rawurlencode((string) $r['slug']) . '/';
            $r['titlu_capturat'] = $titluri[$cheie] ?? null;
            $rez[] = $r;
        }
        return $rez;
    }

    /**
     * Titlul unui articol în listă, ca `the_title()`: cel din pagina lui capturată, cât titlul din panou e același (Articole::formaSimpla),
     * altfel Articole::titlu.
     *
     * @param array<string, mixed> $a un rând din articole()
     */
    public static function titlu(array $a): string
    {
        $capturat = $a['titlu_capturat'] ?? null;
        if (is_string($capturat) && $capturat !== '' && Articole::formaSimpla((string) $a['title']) === Articole::formaSimpla(strip_tags($capturat))) {
            return $capturat;
        }
        return Articole::titlu((string) $a['title']);
    }
}

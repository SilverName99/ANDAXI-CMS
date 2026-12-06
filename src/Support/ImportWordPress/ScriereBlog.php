<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress;

use PDO;

/**
 * Scrierea blogului importat (pista B; docs/MAGAZIN-WC.md, „B. Blogul”), în tranzacția importului, înaintea documentelor capturate
 * (dovada regiunilor `articol:*` citește articolele scrise aici): articolele publicate în `blog_posts` (după `wp_post_id`: un
 * reimport nu dublează nimic), categoriile și etichetele lor (după slug), autorii lor (`blog_authors`, după slug: numele arătat în
 * liste; unul existent rămâne cum e), legăturile, setările listelor (`settings` → `blog_capturat`, pista B2), rândul SEO al fiecăruia (`seo_pages`,
 * `blog_post`) și amprentele lor (Amprente: un articol sau un SEO editat în panou după import e un conflict, refuzat fără
 * `--suprascrie`).
 *
 * Conținutul articolului e interiorul regiunii `articol:continut` din pagina lui capturată (HTML-ul pe care îl arăta WordPress),
 * titlul e cel din WordPress (decodat), data publicării ora site-ului.
 */
final class ScriereBlog
{
    /**
     * @param list<array<string, mixed>> $articole Plan->articole (doar cele cu documentul tăiat)
     * @param array<string, int> $liste Plan->blogListe (setările listelor; [] = neschimbate)
     * @param array<string, mixed>|null $flux Plan->blogFlux (forma fluxului RSS; null = fără flux din panou)
     * @return array{articole: int, articole_noi: int, categorii: int, etichete: int, autori: int, seo: int, scoase_din_publicare: int}
     */
    public static function aplica(PDO $db, array $articole, bool $blogImportat = true, array $liste = [], ?array $flux = null, ?array $harta = null): array
    {
        // Dovada regiunilor de după (RandareArticol, RandareLista) citește articolele și setările de acum, nu pe cele ținute de o citire
        // de dinainte.
        \App\Support\BlogCapturat\Articole::reseteaza();
        \App\Support\BlogCapturat\Liste::reseteaza();
        \App\Support\BlogCapturat\ArticoleNoi::reseteaza();
        $rez = ['articole' => 0, 'articole_noi' => 0, 'categorii' => 0, 'etichete' => 0, 'autori' => 0, 'seo' => 0, 'scoase_din_publicare' => 0];
        if ($liste !== []) {
            $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
                ->execute([\App\Support\BlogCapturat\Liste::CHEIE, (string) json_encode($liste, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
        // Forma fluxului RSS (dovedită de Importator după documente); fără ea, niciun flux din panou (cel capturat rămâne înghețat).
        if ($flux !== null) {
            $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
                ->execute([\App\Support\BlogCapturat\Flux::CHEIE, (string) json_encode($flux, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        } else {
            self::fara($db);
        }
        // Sitemap-urile vii ale blogului (pista B5, Harta), dovedite la plan; fără ele, cele capturate rămân înghețate.
        if ($harta !== null) {
            $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
                ->execute([\App\Support\BlogCapturat\Harta::CHEIE, (string) json_encode($harta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        } else {
            $db->prepare('DELETE FROM settings WHERE `key` = ?')->execute([\App\Support\BlogCapturat\Harta::CHEIE]);
        }
        // Un slug al planului deja al unui articol care nu vine din acest articol WordPress (scris în panou, sau din alt import): NU,
        // înainte de orice scriere (cheia unică a bazei, colația ei).
        $ocupat = $db->prepare('SELECT id, wp_post_id FROM blog_posts WHERE slug = ? LIMIT 1');
        $coliziuni = [];
        foreach ($articole as $a) {
            $ocupat->execute([(string) $a['slug']]);
            $r = $ocupat->fetch(PDO::FETCH_ASSOC);
            if (is_array($r) && (int) ($r['wp_post_id'] ?? 0) !== (int) $a['wp_id']) {
                $coliziuni[] = '„' . $a['slug'] . '” (articolul ' . (int) $r['id'] . ' al site-ului)';
            }
        }
        if ($coliziuni !== []) {
            throw new EroareImport('slug-uri de articole deja folosite de articole care nu vin din acest WordPress: ' . implode(', ', array_slice($coliziuni, 0, 5))
                . (count($coliziuni) > 5 ? ', …' : '') . '; nu import nimic (schimbă slug-ul articolului din panou)');
        }
        $categorii = [];
        $etichete = [];
        foreach ($articole as $a) {
            foreach ((array) $a['categorii'] as $c) {
                $categorii[(string) $c['slug']] ??= (string) $c['nume'];
            }
            foreach ((array) $a['etichete'] as $e) {
                $etichete[(string) $e['slug']] ??= (string) $e['nume'];
            }
        }
        $idCategorie = self::termeni($db, 'blog_categories', $categorii, $rez['categorii']);
        $idEticheta = self::termeni($db, 'blog_tags', $etichete, $rez['etichete']);
        $idAutor = self::autori($db, $articole, $rez['autori']);

        $cauta = $db->prepare('SELECT id FROM blog_posts WHERE wp_post_id = ? ORDER BY id LIMIT 1');
        $coloane = ['title', 'slug', 'excerpt', 'category', 'category_id', 'content', 'reading_minutes', 'published_at', 'is_published', 'featured_image_url',
            'wp_post_id', 'deleted_at', 'author_id'];
        foreach ($articole as $a) {
            if (($a['document'] ?? null) === null || !is_string($a['continut'] ?? null)) {
                continue;
            }
            $prima = (array) ($a['categorii'][0] ?? []);
            $catId = $prima !== [] ? ($idCategorie[(string) $prima['slug']] ?? null) : null;
            $valori = ['title' => (string) $a['titlu'], 'slug' => (string) $a['slug'], 'excerpt' => trim((string) $a['rezumat']) !== '' ? (string) $a['rezumat'] : null,
                'category' => $prima !== [] ? (string) $prima['nume'] : null, 'category_id' => $catId, 'content' => (string) $a['continut'],
                'reading_minutes' => self::minute((string) $a['continut']), 'published_at' => (string) $a['data'], 'is_published' => 1,
                'featured_image_url' => ($a['poza'] ?? '') !== '' ? (string) $a['poza'] : null, 'wp_post_id' => (int) $a['wp_id'], 'deleted_at' => null,
                'author_id' => is_array($a['autor'] ?? null) ? ($idAutor[(string) $a['autor']['slug']] ?? null) : null];
            $cauta->execute([(int) $a['wp_id']]);
            $id = (int) $cauta->fetchColumn();
            if ($id > 0) {
                $set = implode(', ', array_map(static fn (string $c): string => '`' . $c . '` = :' . $c, $coloane));
                $db->prepare('UPDATE blog_posts SET ' . $set . ' WHERE id = :id')->execute($valori + ['id' => $id]);
            } else {
                $db->prepare('INSERT INTO blog_posts (`' . implode('`, `', $coloane) . '`) VALUES (:' . implode(', :', $coloane) . ')')->execute($valori);
                $id = (int) $db->lastInsertId();
                $rez['articole_noi']++;
            }
            $rez['articole']++;
            $db->prepare('DELETE FROM blog_post_categories WHERE post_id = ?')->execute([$id]);
            foreach ((array) $a['categorii'] as $c) {
                if (isset($idCategorie[(string) $c['slug']])) {
                    $db->prepare('INSERT IGNORE INTO blog_post_categories (post_id, category_id) VALUES (?, ?)')->execute([$id, $idCategorie[(string) $c['slug']]]);
                }
            }
            $db->prepare('DELETE FROM blog_post_tags WHERE post_id = ?')->execute([$id]);
            foreach ((array) $a['etichete'] as $e) {
                if (isset($idEticheta[(string) $e['slug']])) {
                    $db->prepare('INSERT IGNORE INTO blog_post_tags (post_id, tag_id) VALUES (?, ?)')->execute([$id, $idEticheta[(string) $e['slug']]]);
                }
            }
            Amprente::scrie($db, 'articol', (string) $id, Amprente::hashArticol(self::rand($db, $id)), (int) $a['wp_id']);
            if (self::scrieSeo($db, $id, (array) ($a['seo'] ?? []), (int) $a['wp_id'])) {
                $rez['seo']++;
            }
        }
        // Articolele importate înainte care nu mai sunt publicate în WordPress (la gunoi, ciorne, șterse): scoase din publicare, cât
        // n-au fost editate în panou (Amprente); unul editat rămâne cum l-a lăsat omul.
        if ($blogImportat) {
            $inPlan = array_map(static fn (array $a): int => (int) $a['wp_id'], $articole);
            $amprente = Amprente::toate($db);
            foreach ($db->query('SELECT id, wp_post_id FROM blog_posts WHERE wp_post_id IS NOT NULL AND is_published = 1 AND deleted_at IS NULL')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (in_array((int) $r['wp_post_id'], $inPlan, true)) {
                    continue;
                }
                $stiut = $amprente['articol:' . (int) $r['id']] ?? null;
                if ($stiut === null || $stiut !== Amprente::hashArticol(self::rand($db, (int) $r['id']))) {
                    continue;
                }
                $db->prepare('UPDATE blog_posts SET is_published = 0 WHERE id = ?')->execute([(int) $r['id']]);
                Amprente::scrie($db, 'articol', (string) (int) $r['id'], Amprente::hashArticol(self::rand($db, (int) $r['id'])), (int) $r['wp_post_id']);
                $rez['scoase_din_publicare']++;
            }
        }
        return $rez;
    }

    /**
     * Un import fără blog: fără fluxul RSS din panou (setarea lui se șterge); setările căutării (pista B4, `$liste`: doar ele, fără
     * blog), dacă șablonul ei e în import.
     *
     * @param array<string, int|string> $liste
     */
    public static function fara(PDO $db, array $liste = []): void
    {
        $db->prepare('DELETE FROM settings WHERE `key` = ?')->execute([\App\Support\BlogCapturat\Flux::CHEIE]);
        $db->prepare('DELETE FROM settings WHERE `key` = ?')->execute([\App\Support\BlogCapturat\Harta::CHEIE]);
        if ($liste !== []) {
            \App\Support\BlogCapturat\Liste::reseteaza();
            $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
                ->execute([\App\Support\BlogCapturat\Liste::CHEIE, (string) json_encode($liste, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
    }

    /** Rândul unui articol, cu coloanele amprentei și slug-urile categoriilor și etichetelor lui (sortate). @return array<string, mixed> */
    public static function rand(PDO $db, int $id): array
    {
        $q = $db->prepare('SELECT id, title, slug, excerpt, content, published_at, is_published, featured_image_url, category, category_id, author_id, deleted_at '
            . 'FROM blog_posts WHERE id = ?');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)) {
            return [];
        }
        foreach (['categorii' => ['blog_post_categories', 'blog_categories', 'category_id'], 'etichete' => ['blog_post_tags', 'blog_tags', 'tag_id']] as $k => [$leg, $t, $col]) {
            $s = $db->prepare('SELECT t.slug FROM ' . $leg . ' l JOIN ' . $t . ' t ON t.id = l.' . $col . ' WHERE l.post_id = ? ORDER BY t.slug');
            $s->execute([$id]);
            $r[$k] = implode(',', array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN)));
        }
        return $r;
    }

    /**
     * Categoriile sau etichetele, după slug (cele existente se refolosesc; un nume deja al altui slug primește slug-ul în paranteză,
     * numele fiind unic în tabel). @param array<string, string> $termeni slug → nume @return array<string, int> slug → id
     */
    private static function termeni(PDO $db, string $tabel, array $termeni, int &$noi): array
    {
        $rez = [];
        $dupaSlug = $db->prepare('SELECT id FROM ' . $tabel . ' WHERE slug = ? LIMIT 1');
        $dupaNume = $db->prepare('SELECT id FROM ' . $tabel . ' WHERE name = ? LIMIT 1');
        foreach ($termeni as $slug => $nume) {
            $dupaSlug->execute([$slug]);
            $id = (int) $dupaSlug->fetchColumn();
            if ($id <= 0) {
                $dupaNume->execute([$nume]);
                $folosit = $dupaNume->fetchColumn() !== false;
                $db->prepare('INSERT INTO ' . $tabel . ' (name, slug) VALUES (?, ?)')->execute([$folosit ? $nume . ' (' . $slug . ')' : $nume, $slug]);
                $id = (int) $db->lastInsertId();
                $noi++;
            }
            $rez[(string) $slug] = $id;
        }
        return $rez;
    }

    /**
     * Autorii articolelor, după slug (`user_nicename`): unul existent se refolosește neschimbat (numele lui poate fi editat în panou),
     * unul nou se adaugă cu numele lui din WordPress. @param list<array<string, mixed>> $articole @return array<string, int> slug → id
     */
    private static function autori(PDO $db, array $articole, int &$noi): array
    {
        $rez = [];
        $cauta = $db->prepare('SELECT id FROM blog_authors WHERE slug = ? LIMIT 1');
        foreach ($articole as $a) {
            $autor = $a['autor'] ?? null;
            if (!is_array($autor) || (string) $autor['slug'] === '' || isset($rez[(string) $autor['slug']])) {
                continue;
            }
            $slug = (string) $autor['slug'];
            $cauta->execute([$slug]);
            $id = (int) $cauta->fetchColumn();
            if ($id <= 0) {
                $nume = trim((string) $autor['nume']) !== '' ? (string) $autor['nume'] : $slug;
                $db->prepare('INSERT INTO blog_authors (name, slug) VALUES (?, ?)')->execute([mb_substr($nume, 0, 190), mb_substr($slug, 0, 190)]);
                $id = (int) $db->lastInsertId();
                $noi++;
            }
            $rez[$slug] = $id;
        }
        return $rez;
    }

    /** Minutele de citit (200 de cuvinte pe minut, cel puțin 1), ca blogul CMS-ului. */
    private static function minute(string $html): int
    {
        $cuvinte = preg_split('/\s+/u', trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return max(1, (int) ceil(count($cuvinte) / 200));
    }

    /** Rândul SEO al articolului (`seo_pages`, `blog_post`), din AIOSEO; gol: rândul importului se șterge. */
    private static function scrieSeo(PDO $db, int $id, array $seo, int $wpId): bool
    {
        $valori = ['title' => (string) ($seo['titlu'] ?? '') ?: null, 'description' => (string) ($seo['descriere'] ?? '') ?: null,
            'canonical' => (string) ($seo['canonical'] ?? '') ?: null, 'image' => (string) ($seo['imagine'] ?? '') ?: null,
            'robots' => (string) ($seo['robots'] ?? '') ?: null];
        if (array_filter($valori) === []) {
            $db->prepare("DELETE FROM seo_pages WHERE page_type = 'blog_post' AND page_ref = ?")->execute([(string) $id]);
            Amprente::sterge($db, 'seo_articol', (string) $id);
            return false;
        }
        $db->prepare("INSERT INTO seo_pages (page_type, page_ref, title, description, canonical_url, image_url, robots)
            VALUES ('blog_post', :ref, :title, :description, :canonical, :image, :robots)
            ON DUPLICATE KEY UPDATE title = VALUES(title), description = VALUES(description), canonical_url = VALUES(canonical_url),
                image_url = VALUES(image_url), robots = VALUES(robots)")->execute($valori + ['ref' => (string) $id]);
        $q = $db->prepare('SELECT ' . implode(', ', Amprente::COLOANE_SEO) . " FROM seo_pages WHERE page_type = 'blog_post' AND page_ref = ?");
        $q->execute([(string) $id]);
        Amprente::scrie($db, 'seo_articol', (string) $id, Amprente::hashSeo((array) $q->fetch(PDO::FETCH_ASSOC)), $wpId);
        return true;
    }
}

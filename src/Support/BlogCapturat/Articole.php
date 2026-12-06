<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use PDO;
use Throwable;

/**
 * Articolele blogului unui site mutat pe cadrul capturat (pista B; docs/MAGAZIN-WC.md, „B. Blogul”): articolul unui document
 * `articol:<id WordPress>` (pagina capturată a unui articol importat), doar cât e publicat (publicat, nu în coș, cu data publicării
 * trecută). Un articol scos din publicare în panou nu mai are pagină (404), ca în WordPress.
 */
final class Articole
{
    /** @var array<int, array<string, mixed>|null> */
    private static array $dupaWp = [];

    /** Articolul publicat al unui document `articol:<wp_id>`, sau null. @return array<string, mixed>|null */
    public static function dinDocument(PDO $db, string $cheie): ?array
    {
        if (preg_match('/^articol:(\d{1,19})$/D', $cheie, $m) !== 1) {
            return null;
        }
        return self::dupaWp($db, (int) $m[1]);
    }

    /** Articolul publicat cu id-ul WordPress dat, sau null. @return array<string, mixed>|null */
    public static function dupaWp(PDO $db, int $wpId): ?array
    {
        if ($wpId <= 0) {
            return null;
        }
        if (!array_key_exists($wpId, self::$dupaWp)) {
            try {
                $q = $db->prepare('SELECT * FROM blog_posts WHERE wp_post_id = ? AND is_published = 1 AND deleted_at IS NULL AND published_at <= NOW() '
                    . 'ORDER BY id LIMIT 1');
                $q->execute([$wpId]);
                $r = $q->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable) {
                $r = false;
            }
            self::$dupaWp[$wpId] = is_array($r) ? $r : null;
        }
        return self::$dupaWp[$wpId];
    }

    /** Uită articolele citite (testele, după o schimbare în bază). */
    public static function reseteaza(): void
    {
        self::$dupaWp = [];
    }

    /**
     * Titlul ca `get_the_title` (filtrul `wptexturize`, după scăpare), pentru un titlu schimbat în panou: „&” → `&#038;`, „---” și
     * „ -- ” → `&#8212;`, „--” și „ - ” → `&#8211;`, „...” → `&#8230;`, apostroful dintre litere → `&#8217;`. Un titlu neschimbat față
     * de cel capturat păstrează octeții capturați (RandareArticol), deci regulile mai rare ale wptexturize (ghilimelele, „x” dintre
     * cifre, „(tm)”) nu pot strica o pagină importată.
     */
    public static function titlu(string $titlu): string
    {
        $t = htmlspecialchars($titlu, ENT_NOQUOTES, 'UTF-8');
        $t = str_replace('&amp;', '&#038;', $t);
        $t = str_replace(['...', '---', ' -- ', '--', ' - '], ['&#8230;', '&#8212;', ' &#8212; ', '&#8211;', ' &#8211; '], $t);
        return (string) preg_replace("/(?<=\\w)'(?=\\w)/u", '&#8217;', $t);
    }

    /**
     * Forma de comparat a unui titlu: entitățile decodate și semnele tipografice ale wptexturize aduse la forma lor simplă („–” și
     * „—” → „-”, „…” → „...”, ghilimelele și apostroful curbe → drepte, „×” → „x”, „™” → „(tm)”), spațiile strânse. Un titlu din panou
     * cu aceeași formă ca titlul capturat nu s-a schimbat.
     */
    public static function formaSimpla(string $titlu): string
    {
        $t = html_entity_decode($titlu, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = str_replace(['—', '–', '…', '‘', '’', '“', '”', '„', '″', '′', '×', '™'], ['-', '-', '...', "'", "'", '"', '"', '"', '"', "'", 'x', '(tm)'], $t);
        $t = (string) preg_replace('/-{2,}/', '-', $t);
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }
}

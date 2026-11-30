<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Blocul „Articole blog” al builderului de newsletter (30 nov 2026): ultimele N articole publicate ale blogului, alese
 * când pleacă emailul, opțional dintr-o categorie. La o campanie, fiecare lot al trimiterii le alege din nou, dar doar dintre
 * articolele publicate până la începutul trimiterii (`$panaLa` = newsletter_campaigns.sent_at): o campanie întinsă pe mai
 * multe zile de limita zilnică a SMTP-ului trimite tuturor abonaților aceleași articole (un articol scos din publicare între
 * timp iese totuși din bloc). Builderul, previzualizarea și automatizările aleg dintre cele publicate până acum. Aici stau,
 * într-un singur loc, alegerea articolelor și cardurile lor în HTML de email (tabele, stiluri pe elemente, coloane
 * „spongioase” care trec una sub alta pe telefon, tabel pentru Outlook). Cardurile au clasa `nl-art-col`: pe telefon iau
 * toată lățimea (regula din capul emailului, pusă de NewsletterService doar când emailul are acest bloc), nu 200–300 px.
 *
 * Setările blocului: `numar` (1–6), `categorie_id` (0 = toate), `pe_rand` (1 = listă: poza în stânga, textul în dreapta;
 * 2 sau 3 = carduri), `arata_imagine`, `arata_rezumat`, `arata_data`, `button_label` (gol = fără link „Citește”), `title`
 * (titlul secțiunii, opțional) și culorile.
 *
 * Ce intră: articolele publicate (`is_published` = 1, data publicării trecută, neșterse), fără cele doar pentru membri
 * (newsletterul îl primesc toți abonații, iar linkul ar duce la un rezumat), cele mai noi întâi. Un articol spre care
 * emailul are deja un link (de exemplu articolul recomandat de deasupra, din butonul lui) nu se repetă în bloc.
 * Fără pluginul blog pe site blocul nu apare (linkurile ar duce la 404). Rezumatul: `excerpt`, altfel începutul
 * textului, tăiat la cuvânt. Poza: coperta articolului (nu SVG: Gmail nu le arată); fără copertă, cardul începe cu titlul.
 */
final class ArticoleEmail
{
    /** Câte articole recente primește builderul pentru pânză (alegerea se face acolo, ca aici). */
    public const RECENTE_BUILDER = 40;

    /** Și câte din fiecare categorie (cel mult 6 în bloc, plus cele spre care emailul are deja un link). */
    public const RECENTE_PE_CATEGORIE = 12;

    /**
     * Setările blocului, curățate (aceleași reguli la salvare și la trimitere).
     *
     * @param array<string, mixed> $bloc
     * @return array{numar: int, categorie_id: int, pe_rand: int, arata_imagine: int, arata_rezumat: int, arata_data: int}
     */
    public static function setari(array $bloc): array
    {
        return [
            'numar' => max(1, min(6, (int) ($bloc['numar'] ?? 3))),
            'categorie_id' => max(0, (int) ($bloc['categorie_id'] ?? 0)),
            'pe_rand' => in_array((int) ($bloc['pe_rand'] ?? 2), [1, 2, 3], true) ? (int) ($bloc['pe_rand'] ?? 2) : 2,
            'arata_imagine' => (int) ($bloc['arata_imagine'] ?? 1) === 1 ? 1 : 0,
            'arata_rezumat' => (int) ($bloc['arata_rezumat'] ?? 1) === 1 ? 1 : 0,
            'arata_data' => (int) ($bloc['arata_data'] ?? 0) === 1 ? 1 : 0,
        ];
    }

    /**
     * Slug-urile articolelor de pe site spre care duce o adresă din textul dat: `/blog/<slug>` relativă (la începutul
     * adresei, nu în mijlocul altei căi, ca `/uploads/blog/…`) sau completă, cu gazda site-ului (`$gazdaSite`, fără `www.`
     * și fără port). Un link spre blogul altui site nu contează.
     *
     * @return list<string>
     */
    public static function sluguriDinText(string $text, string $gazdaSite = ''): array
    {
        if (!str_contains($text, '/blog/')) {
            return [];
        }
        $gazda = static fn (string $g): string => (string) preg_replace('/^www\./', '', strtolower((string) preg_replace('/:\d+$/', '', $g)));
        $gazdaSite = $gazda($gazdaSite);
        preg_match_all('#(?:(?:https?:)?//([^/\s"\'<>\\\\]+)|(?<![A-Za-z0-9._~%:/\-]))/blog/([^/?\#"\'\s<>&)\\\\]+)#iu', $text, $m, PREG_SET_ORDER);
        $sluguri = [];
        foreach ($m as $potrivire) {
            if (($potrivire[1] ?? '') !== '' && ($gazdaSite === '' || $gazda($potrivire[1]) !== $gazdaSite)) {
                continue;
            }
            $slug = rawurldecode($potrivire[2]);
            if ($slug !== '' && !in_array($slug, ['categorie', 'eticheta'], true) && !in_array($slug, $sluguri, true)) {
                $sluguri[] = $slug;
            }
        }
        return $sluguri;
    }

    /**
     * Articolele blocului, gata de desenat: [{id, title, url, image_url, excerpt, date}], fără cele din `$fara` (slug-uri).
     *
     * @param array<string, mixed> $bloc
     * @param list<string> $fara
     * @return list<array{id: int, title: string, url: string, image_url: string, excerpt: string, date: string}>
     */
    public static function rezolva(?PDO $db, array $bloc, array $fara = [], ?string $panaLa = null): array
    {
        if (!$db instanceof PDO || !Plugins::vizibil('blog')) {
            return [];
        }
        $s = self::setari($bloc);
        $toate = self::recente($db, $s['numar'] + count($fara), $s['categorie_id'], $panaLa);
        $alese = [];
        foreach ($toate as $articol) {
            if (in_array($articol['slug'], $fara, true)) {
                continue;
            }
            unset($articol['slug'], $articol['categorii']);
            $alese[] = $articol;
            if (count($alese) >= $s['numar']) {
                break;
            }
        }
        return $alese;
    }

    /**
     * Cele mai noi articole publicate (pentru bloc și pentru pânza builderului), cu categoriile lor. Cu `$panaLa` (o dată
     * „AAAA-LL-ZZ HH:MM:SS”, ora bazei, ca NOW()), doar cele publicate până atunci; altă formă e ignorată.
     *
     * @return list<array{id: int, slug: string, title: string, url: string, image_url: string, excerpt: string, date: string, categorii: list<int>}>
     */
    public static function recente(PDO $db, int $cate, int $categorie = 0, ?string $panaLa = null): array
    {
        $cate = max(1, min(self::RECENTE_BUILDER, $cate));
        try {
            $unde = "p.deleted_at IS NULL AND p.is_published = 1 AND p.published_at <= NOW() AND TRIM(p.title) <> '' AND TRIM(p.slug) <> ''" . AccesMembri::conditieSql($db, 'p', 'blog_posts', true);
            $param = [];
            if ($panaLa !== null && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $panaLa) === 1) {
                $unde .= ' AND p.published_at <= :reper';
                $param['reper'] = $panaLa;
            }
            if ($categorie > 0) {
                $unde .= ' AND (p.category_id = :cat OR EXISTS (SELECT 1 FROM blog_post_categories bpc WHERE bpc.post_id = p.id AND bpc.category_id = :cat2))';
                $param += ['cat' => $categorie, 'cat2' => $categorie];
            }
            $stmt = $db->prepare('SELECT p.id, p.title, p.slug, p.excerpt, p.content, p.featured_image_url, p.published_at, p.category_id
                FROM blog_posts p WHERE ' . $unde . ' ORDER BY p.published_at DESC, p.id DESC LIMIT ' . $cate);
            $stmt->execute($param);
            $randuri = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
        $legaturi = [];
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $randuri);
        if ($ids !== []) {
            try {
                $q = $db->query('SELECT post_id, category_id FROM blog_post_categories WHERE post_id IN (' . implode(',', $ids) . ')');
                foreach ($q !== false ? ($q->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $l) {
                    $legaturi[(int) $l['post_id']][] = (int) $l['category_id'];
                }
            } catch (Throwable) {
                $legaturi = [];
            }
        }
        $articole = [];
        foreach ($randuri as $r) {
            $titlu = trim((string) ($r['title'] ?? ''));
            $slug = trim((string) ($r['slug'] ?? ''));
            if ($titlu === '' || $slug === '') {
                continue;
            }
            $poza = trim((string) ($r['featured_image_url'] ?? ''));
            $categorii = $legaturi[(int) $r['id']] ?? [];
            if ((int) ($r['category_id'] ?? 0) > 0 && !in_array((int) $r['category_id'], $categorii, true)) {
                $categorii[] = (int) $r['category_id'];
            }
            $articole[] = [
                'id' => (int) $r['id'],
                'slug' => $slug,
                'title' => $titlu,
                'url' => '/blog/' . rawurlencode($slug),
                'image_url' => ProduseEmail::pozaBuna($poza) ? $poza : '',
                'excerpt' => self::rezumat((string) ($r['excerpt'] ?? ''), (string) ($r['content'] ?? '')),
                'date' => substr((string) ($r['published_at'] ?? ''), 0, 10),
                'categorii' => $categorii,
            ];
        }
        return $articole;
    }

    /**
     * Pentru pânza builderului: cele mai noi articole din fiecare categorie dată (cheia `c<id>`), ca o categorie cu articole
     * mai vechi decât cele mai noi 40 ale blogului să arate pe pânză ce pleacă.
     *
     * @param list<array{id: int, name: string}> $categorii
     * @return array<string, list<array<string, mixed>>>
     */
    public static function recentePeCategorie(PDO $db, array $categorii): array
    {
        $rezultat = [];
        foreach (array_slice($categorii, 0, 60) as $categorie) {
            $id = (int) ($categorie['id'] ?? 0);
            if ($id > 0) {
                $rezultat['c' . $id] = self::recente($db, self::RECENTE_PE_CATEGORIE, $id);
            }
        }
        return $rezultat;
    }

    /** @return list<array{id: int, name: string}> categoriile active ale blogului, pentru panoul blocului */
    public static function categorii(PDO $db): array
    {
        try {
            $q = $db->query('SELECT id, name FROM blog_categories WHERE is_active = 1 ORDER BY sort_order ASC, name ASC');
            return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
                $q !== false ? ($q->fetchAll(PDO::FETCH_ASSOC) ?: []) : []);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Rezumatul scris al articolului, altfel începutul textului (fără etichete), cel mult 160 de caractere, tăiat la cuvânt.
     * Textul trece prin PlainText (ca rezumatele din listele blogului): sfârșitul unui paragraf e un spațiu (altfel „…primul
     * paragraf.Al doilea…”), `&nbsp;` e spațiu, iar entitățile decodate nu devin etichete (rezumatul ajunge și într-un bloc
     * Text al șablonului de blog); textul scripturilor și al stilurilor din articol nu intră.
     */
    public static function rezumat(string $rezumat, string $continut): string
    {
        $curat = static fn (string $html): string => PlainText::fromHtmlNoTags(
            (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', ' ', $html)
        );
        // Un rezumat doar cu etichete sau spații (`<p>&nbsp;</p>`, din importuri) e gol: atunci începutul textului.
        $text = $curat($rezumat);
        if ($text === '') {
            $text = $curat($continut);
        }
        if (mb_strlen($text) <= 160) {
            return $text;
        }
        $text = mb_substr($text, 0, 160);
        $spatiu = mb_strrpos($text, ' ');
        if ($spatiu !== false && $spatiu > 100) {
            $text = mb_substr($text, 0, $spatiu);
        }
        return rtrim($text, " ,;:-–—") . '…';
    }

    /** „2026-11-30” → „30 noiembrie 2026”. */
    public static function dataRo(string $data): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $data, $m) !== 1) {
            return '';
        }
        $luni = ['ianuarie', 'februarie', 'martie', 'aprilie', 'mai', 'iunie', 'iulie', 'august', 'septembrie', 'octombrie', 'noiembrie', 'decembrie'];
        $luna = (int) $m[2];
        return $luna >= 1 && $luna <= 12 ? (int) $m[3] . ' ' . $luni[$luna - 1] . ' ' . $m[1] : '';
    }

    /**
     * Blocul cu articolele lui, în HTML de email. Fără articole, nimic (blocul nu lasă un loc gol în email).
     *
     * @param array<string, mixed> $bloc
     * @param list<array<string, mixed>> $articole
     */
    public static function html(array $bloc, array $articole, string $bazaUrl = ''): string
    {
        if ($articole === []) {
            return '';
        }
        $s = self::setari($bloc);
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $culoare = static function (mixed $v, string $implicit): string {
            $v = trim((string) $v);
            return preg_match('/^#[0-9a-fA-F]{3,8}$/', $v) === 1 ? $v : $implicit;
        };
        $absolut = static function (string $url) use ($bazaUrl): string {
            $url = trim($url);
            if ($url === '' || preg_match('#^https?://#i', $url) === 1) {
                return $url;
            }
            if (str_starts_with($url, '//')) {
                return 'https:' . $url;
            }
            if ($bazaUrl === '') {
                return $url;
            }
            return rtrim($bazaUrl, '/') . '/' . ltrim($url, '/');
        };
        $fundalCard = $culoare($bloc['card_background'] ?? '', '#ffffff');
        $culoareTitlu = $culoare($bloc['text_color'] ?? '', '#1f2937');
        $culoareText = $culoare($bloc['excerpt_color'] ?? '', '#4b5563');
        $culoareLink = $culoare($bloc['button_color'] ?? '', '#2d7d5f');
        $eticheta = trim((string) ($bloc['button_label'] ?? 'Citește articolul'));
        $font = 'font-family:Arial,Helvetica,sans-serif;';

        $parti = static function (array $a, bool $mic) use ($s, $e, $culoareTitlu, $culoareText, $culoareLink, $eticheta, $absolut, $font): string {
            $adresa = $absolut((string) ($a['url'] ?? ''));
            $h = '';
            if ($s['arata_data'] === 1 && ($data = self::dataRo((string) ($a['date'] ?? ''))) !== '') {
                $h .= '<div style="' . $font . 'font-size:12px;line-height:1.4;color:#6b7280;margin:0 0 6px;">' . $e($data) . '</div>';
            }
            $h .= '<div style="' . $font . 'font-size:' . ($mic ? 16 : 18) . 'px;font-weight:700;line-height:1.35;margin:0;">'
                . '<a href="' . $e($adresa) . '" target="_blank" style="color:' . $culoareTitlu . ';text-decoration:none;">' . $e((string) ($a['title'] ?? '')) . '</a></div>';
            $rezumat = trim((string) ($a['excerpt'] ?? ''));
            if ($s['arata_rezumat'] === 1 && $rezumat !== '') {
                $h .= '<div style="' . $font . 'font-size:14px;line-height:1.55;color:' . $culoareText . ';margin:8px 0 0;">' . $e($rezumat) . '</div>';
            }
            if ($eticheta !== '') {
                $h .= '<div style="' . $font . 'font-size:14px;font-weight:700;line-height:1.4;margin:12px 0 0;">'
                    . '<a href="' . $e($adresa) . '" target="_blank" style="color:' . $culoareLink . ';text-decoration:none;">' . $e($eticheta) . ' &rarr;</a></div>';
            }
            return $h;
        };
        $poza = static function (array $a, int $latime, int $raza) use ($s, $e, $absolut): string {
            $url = trim((string) ($a['image_url'] ?? ''));
            if ($s['arata_imagine'] !== 1 || $url === '' || !ProduseEmail::pozaBuna($url)) {
                return '';
            }
            return '<a href="' . $e($absolut((string) ($a['url'] ?? ''))) . '" target="_blank" style="text-decoration:none;border:none;">'
                . '<img src="' . $e($absolut($url)) . '" alt="' . $e((string) ($a['title'] ?? '')) . '" width="' . $latime . '"'
                . ' style="display:block;width:100%;max-width:' . $latime . 'px;height:auto;border:0;border-radius:' . $raza . 'px;"></a>';
        };

        $celule = '';
        if ($s['pe_rand'] === 1) {
            // Lista: poza (220 px) în stânga, textul în dreapta; pe telefon poza deasupra.
            foreach (array_values($articole) as $k => $a) {
                $img = $poza($a, 220, 8);
                $celule .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;background:'
                    . $fundalCard . ';border-radius:10px;' . ($k > 0 ? 'margin-top:12px;' : '') . '"><tr><td style="padding:12px;font-size:0;text-align:left;">'
                    . ($img !== ''
                        ? '<!--[if mso]><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td width="236" valign="top"><![endif]-->'
                        . '<div class="nl-col-div" style="display:inline-block;vertical-align:top;width:100%;max-width:236px;">'
                        . '<div style="padding:0 16px 8px 0;">' . $img . '</div></div>'
                        . '<!--[if mso]></td><td valign="top"><![endif]-->'
                        : '')
                    . '<div class="nl-col-div" style="display:inline-block;vertical-align:top;width:100%;max-width:' . ($img !== '' ? 340 : 576) . 'px;">'
                    . '<div style="padding:2px 4px 4px;text-align:left;">' . $parti($a, false) . '</div></div>'
                    . ($img !== '' ? '<!--[if mso]></td></tr></table><![endif]-->' : '')
                    . '</td></tr></table>';
            }
            return $celule;
        }
        $perRand = $s['pe_rand'];
        $latimeMax = (int) floor(600 / $perRand);
        foreach (array_values($articole) as $k => $a) {
            $celule .= ($k % $perRand === 0 && $k > 0 ? '<!--[if mso]></tr><tr><![endif]-->' : '')
                . '<!--[if mso]><td width="' . (int) floor(100 / $perRand) . '%" valign="top"><![endif]-->'
                . '<div class="nl-col-div nl-art-col" style="display:inline-block;vertical-align:top;width:100%;max-width:' . $latimeMax . 'px;text-align:left;">'
                . '<div style="padding:8px;">'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;background:' . $fundalCard . ';border-radius:10px;">'
                . (($img = $poza($a, $latimeMax - 16, 10)) !== '' ? '<tr><td style="padding:0;">' . $img . '</td></tr>' : '')
                . '<tr><td style="padding:14px 16px 16px;text-align:left;">' . $parti($a, $perRand === 3) . '</td></tr></table>'
                . '</div></div>'
                . '<!--[if mso]></td><![endif]-->';
        }
        return '<!--[if mso]><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;"><tr><![endif]-->'
            . $celule
            . '<!--[if mso]></tr></table><![endif]-->';
    }
}

<?php

declare(strict_types=1);

namespace App\Support\DateEvenimente;

use App\Support\CadruCapturat\ContextRegiune;
use App\Support\CadruCapturat\Randator;
use App\Support\CadruCapturat\Regiuni;
use App\Support\MagazinWc\Pret;
use App\Support\MagazinWc\Produse;
use PDO;

/**
 * Regiunile calendarului evenimentelor (pista K; docs/MAGAZIN-WC.md, „K. Datele evenimentelor”), cu cache `pagina` (nu citesc
 * sesiunea), în forma pluginului WooCommerce al calendarului de pe site-ul capturat:
 *
 *  - `wcpc:evenimente` (modul `atribut`, pe `data-events` al lui `div.wc-products-calendar`): JSON-ul evenimentelor, octet cu octet
 *    ca al pluginului, pe care îl citește `wcpc/v1/calendar.js`:
 *      - câte un obiect pe fiecare dată activă a fiecărui produs activ cu pagină WooCommerce (`wc_id`), produsele de la cel mai nou
 *        (`created_at`, apoi `wc_id`), datele unui produs în ordinea lor; și cele trecute (calendarul le arată pe toate; doar cele
 *        viitoare se pot cumpăra);
 *      - cheile în ordinea pluginului: `title` (ca `get_the_title`, Pret::titlu: `&#038;`, `&#8211;` rămân referințe), `start`,
 *        `allDay`, `url`, `extendedProps` (`product_id` = id-ul WooCommerce, `product_url`, `image_url` = miniatura WooCommerce,
 *        `date`, `date_label`, `time_label`, `schedule_label`, `price_label` = prețul de acum ca `wc_price` fără taguri, cu spațiul
 *        neîntrerupt, `all_day`, `is_multi_day`, `end_date`, `start_time`, `end_time`, `note`, `excerpt` (gol), `category_ids` = id-urile
 *        termenilor WordPress, Setari::idCategorie, `add_to_cart_url` = calea paginii cu `?add-to-cart=<id>&selected_date=<zi>`) și,
 *        doar la mai multe zile, `end`;
 *      - o zi: `start` = ziua, `allDay` true; mai multe zile: `start`/`end` cu orele („Y-m-dTHH:MM:00”), `allDay` false (fără ore:
 *        zilele, `end` = ziua de după, `allDay` true; formă nedovedită pe o captură, nicio dată reală nu o are);
 *      - JSON-ul implicit (`\/`, `\uXXXX`) scăpat ca `esc_attr` (Regiuni::jsonAttrWp);
 *  - `wcpc:categorii` (interiorul lui `select.wcpc-category-filter`): „toate categoriile” (textul capturat) și categoriile produselor
 *    din calendar, după nume, cu id-urile termenilor WordPress, în spațiile șablonului pluginului.
 *
 * Adresele sunt relative (`/product/<slug>/?selected_date=…`): la dovadă, normalizarea capturii face la fel adresele proprii.
 * Cu pluginul oprit, calendarul e gol (`[]`, doar „toate categoriile”); la dovadă contează doar tabelul (licența importului nu
 * schimbă octeții).
 */
final class RandareCalendar implements Randator
{
    public function randeaza(ContextRegiune $ctx): string
    {
        $db = $ctx->db;
        $pornit = $db instanceof PDO && ($ctx->laDovada() ? DateEvenimente::schema($db) : DateEvenimente::disponibil($db));
        return match ($ctx->regiune()) {
            'wcpc:evenimente' => Regiuni::jsonAttrWp($pornit ? self::evenimente($db, $ctx->cale) : []),
            'wcpc:categorii' => self::categorii($pornit ? $db : null, $ctx->capturat()),
            default => $ctx->capturat(),
        };
    }

    public function normalizari(): array
    {
        return [];
    }

    /**
     * Produsele din calendar: active, nesterse, cu pagina lor WooCommerce, cu măcar o dată activă; de la cel mai nou.
     *
     * @return list<array<string, mixed>>
     */
    public static function produse(PDO $db): array
    {
        return $db->query('SELECT p.* FROM products p WHERE p.is_active = 1 AND p.deleted_at IS NULL AND p.wc_id IS NOT NULL
            AND EXISTS (SELECT 1 FROM produse_date d WHERE d.product_id = p.id AND d.activ = 1)
            ORDER BY p.created_at DESC, p.wc_id DESC, p.id DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Evenimentele calendarului (`data-events`, înainte de codare).
     *
     * @return list<array<string, mixed>>
     */
    public static function evenimente(PDO $db, string $calePagina): array
    {
        $rez = [];
        foreach (self::produse($db) as $p) {
            $titlu = Pret::titlu((string) $p['name']);
            $m = Produse::miniatura($db, $p);
            $pret = html_entity_decode(strip_tags(Pret::html($db, Produse::pret($p))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $categorii = array_map(static fn (array $c): int => Setari::idCategorie($db, (int) $c['id']), self::categoriiProdus($db, (int) $p['id']));
            foreach (Date::aleProdusului($db, (int) $p['id'], true) as $d) {
                $zi = (string) $d['data_inceput'];
                $multi = Date::maiMulteZile($d);
                $ore = Date::areOre($d);
                $oi = Date::ora($d['ora_inceput']);
                $os = Date::ora($d['ora_sfarsit']);
                $url = Produse::adresa($p) . '?selected_date=' . $zi;
                $e = ['title' => $titlu];
                if ($multi && $ore) {
                    $e['start'] = $zi . 'T' . $oi . ':00';
                    $e['allDay'] = false;
                } else {
                    $e['start'] = $zi;
                    $e['allDay'] = true;
                }
                $e['url'] = $url;
                $e['extendedProps'] = [
                    'product_id' => (int) $p['wc_id'],
                    'product_url' => $url,
                    'image_url' => $m['url'] ?? '',
                    'date' => $zi,
                    'date_label' => Date::etichetaZile($d),
                    'time_label' => Date::etichetaOre($d),
                    'schedule_label' => Date::etichetaProgram($d),
                    'price_label' => $pret,
                    'all_day' => (int) $d['toata_ziua'] === 1,
                    'is_multi_day' => $multi,
                    'end_date' => Date::sfarsit($d),
                    'start_time' => $ore ? $oi : '',
                    'end_time' => $ore ? $os : '',
                    'note' => (string) ($d['nota'] ?? ''),
                    'excerpt' => '',
                    'category_ids' => $categorii,
                    'add_to_cart_url' => $calePagina . '?add-to-cart=' . (int) $p['wc_id'] . '&selected_date=' . $zi,
                ];
                if ($multi) {
                    $e['end'] = $ore ? Date::sfarsit($d) . 'T' . ($os !== '' ? $os : '23:59') . ':00'
                        : (new \DateTimeImmutable(Date::sfarsit($d)))->modify('+1 day')->format('Y-m-d');
                }
                $rez[] = $e;
            }
        }
        return $rez;
    }

    /**
     * Interiorul filtrului: „toate categoriile” (textul capturat) și categoriile produselor din calendar, după nume (ca `get_terms`),
     * în spațiile șablonului pluginului.
     */
    public static function categorii(?PDO $db, string $capturat): string
    {
        $toate = preg_match('#<option value="">([^<]*)</option>#', $capturat, $m) === 1 ? $m[1] : 'All categories';
        $o = "\n\t\t\t\t\t<option value=\"\">" . $toate . "</option>\n\t\t\t\t\t";
        if ($db instanceof PDO) {
            $vazute = [];
            foreach (self::produse($db) as $p) {
                foreach (self::categoriiProdus($db, (int) $p['id']) as $c) {
                    $vazute[(int) $c['id']] = (string) $c['name'];
                }
            }
            uasort($vazute, static fn (string $a, string $b): int => strcmp(mb_strtolower($a), mb_strtolower($b)));
            foreach ($vazute as $id => $nume) {
                $o .= "\t\t\t\t\t\t<option value=\"" . Setari::idCategorie($db, (int) $id) . "\">\n\t\t\t\t\t\t\t"
                    . htmlspecialchars($nume, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8', false) . "\t\t\t\t\t\t</option>\n\t\t\t\t\t";
            }
        }
        return $o . "\t\t\t\t";
    }

    /** Categoriile unui produs (ale legăturilor lui), după nume. @return list<array{id: int|string, name: string}> */
    private static function categoriiProdus(PDO $db, int $produs): array
    {
        $q = $db->prepare('SELECT c.id, c.name FROM product_category_links l JOIN product_categories c ON c.id = l.category_id WHERE l.product_id = ?
            ORDER BY c.name, c.id');
        $q->execute([$produs]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}

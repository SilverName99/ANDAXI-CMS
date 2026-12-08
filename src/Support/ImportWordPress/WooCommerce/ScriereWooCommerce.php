<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\WooCommerce;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Scrierea părții `magazin` a importului WordPress (pista D; docs/MAGAZIN-WC.md, „D. Datele magazinului”): planul
 * (PlanWooCommerce) în tabelele CMS-ului, în tranzacția importului (Importator), fără să deschidă una a ei.
 *
 * Reimportul (o repetiție înainte de comutare, cu WooCommerce încă magazinul adevărat) nu dublează nimic: fiecare rând se găsește
 * după cheia lui WooCommerce (`products.wc_id`, `users.wp_user_id`, `orders.wc_id`, `order_items.wc_item_id`,
 * `order_notes.wc_comment_id`, `coupons.wc_id`, `metode_plata_salvate.wc_token_id`, `permisiuni_descarcare.wc_permission_id`,
 * `jurnal_descarcari.wc_log_id`) și se rescrie din WooCommerce (prețurile, stocul, stările, datele conturilor). Rămân ale site-ului
 * nou doar adresele unui cont care are deja adrese și parola unui cont care s-a logat (hash-ul trecut pe bcrypt). Ce a dispărut între
 * timp din WooCommerce (dus la gunoi sau șters): produsele și cupoanele devin inactive, cardurile salvate și permisiunile de
 * descărcare se șterg. Categoriile se potrivesc după slug, apoi după nume (numele e unic pe site).
 *
 * Coloanele TIMESTAMP (`created_at`, `updated_at` ale produselor, conturilor, comenzilor, liniilor și cupoanelor) primesc momentul
 * prin FROM_UNIXTIME, deci același oricare ar fi ora de vară a datei și fusul sesiunii; cele DATETIME, ora site-ului. Contorul
 * numerelor de comandă (`order_number_next`) trece de cel mai mare număr importat, ca o comandă nouă să nu ia un număr vechi.
 *
 * Legăturile: produsul unei linii, al unui cupon sau al unei permisiuni (după `wc_id`; un produs șters din WooCommerce = linie fără
 * produs, ca la orice produs șters), contul unei comenzi, al unui card sau al unei permisiuni (după `wp_user_id`; fără cont = comandă
 * de oaspete), comanda unei permisiuni (fără comanda ei importată, permisiunea nu se scrie: se numără).
 */
final class ScriereWooCommerce
{
    /** @return array<string, int> */
    public static function aplica(PDO $db, PlanWooCommerce $p): array
    {
        $rez = ['produse' => 0, 'produse_noi' => 0, 'categorii' => 0, 'fisiere' => 0, 'conturi' => 0, 'conturi_noi' => 0, 'adrese' => 0, 'carduri' => 0,
            'comenzi' => 0, 'comenzi_noi' => 0, 'linii' => 0, 'note' => 0, 'cupoane' => 0, 'permisiuni' => 0, 'permisiuni_sarite' => 0, 'descarcari' => 0,
            'carduri_sarite' => 0];

        // ── Afișarea magazinului (pista G: formatul prețului, paginile), setarea `magazin_wc` ──
        if ($p->afisare !== []) {
            $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
                ->execute([\App\Support\MagazinWc\Setari::CHEIE, (string) json_encode($p->afisare, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }

        // ── Setările site-ului nou scrise doar dacă lipsesc (pista I: descărcările, destinatarii emailului „Comandă nouă”) ──
        $setareNoua = $db->prepare('INSERT IGNORE INTO settings (`key`, `value`) VALUES (?, ?)');
        foreach ($p->setariNoi as $cheie => $valoare) {
            $setareNoua->execute([$cheie, $valoare]);
        }

        // ── Categoriile (după slug) ──
        $categorie = [];
        $cauta = $db->prepare('SELECT id FROM product_categories WHERE slug = ? LIMIT 1');
        $cautaNume = $db->prepare('SELECT id FROM product_categories WHERE name = ? LIMIT 1');
        $adaugaCategorie = $db->prepare('INSERT INTO product_categories (name, slug, created_at) VALUES (?, ?, NOW())');
        foreach ($p->categorii as $c) {
            $cauta->execute([$c['slug']]);
            $id = $cauta->fetchColumn();
            if ($id === false) {
                // O categorie a site-ului cu același nume (altă adresă): numele e unic pe site, deci e aceeași categorie.
                $cautaNume->execute([$c['nume']]);
                $id = $cautaNume->fetchColumn();
            }
            if ($id === false) {
                $adaugaCategorie->execute([$c['nume'], $c['slug']]);
                $id = $db->lastInsertId();
                $rez['categorii']++;
            }
            $categorie[$c['wc_id']] = (int) $id;
        }

        // ── Produsele ──
        $coloane = ['name', 'slug', 'description', 'short_description', 'price', 'sale_price', 'sale_price_periods_json', 'sku', 'stock', 'out_of_stock', 'vat_percent',
            'vat_included', 'weight_grams', 'image_url', 'gallery_images_json', 'is_active', 'hidden_in_catalog', 'sort_position', 'wc_tip', 'wc_virtual', 'wc_descarcabil',
            'descarcari_limita', 'descarcari_zile'];
        $produs = self::cheie($db, 'products', 'wc_id');
        $numeCategorie = [];
        foreach ($p->categorii as $c) {
            $numeCategorie[$c['wc_id']] = $c['nume'];
        }
        $leagaCategorie = $db->prepare('INSERT IGNORE INTO product_category_links (product_id, category_id) VALUES (?, ?)');
        foreach ($p->produse as $pr) {
            $valori = array_intersect_key($pr, array_flip($coloane));
            $prima = $pr['categorii'][0] ?? null;
            $valori['category_id'] = $prima !== null ? ($categorie[$prima] ?? null) : null;
            $valori['category'] = $prima !== null ? ($numeCategorie[$prima] ?? null) : null;
            [$id, $nou] = self::scrie($db, 'products', 'wc_id', $pr['wc_id'], $valori + ['created_at' => $pr['created_at']], $produs, ['created_at']);
            $rez['produse']++;
            $rez['produse_noi'] += $nou ? 1 : 0;
            $db->prepare('DELETE FROM product_category_links WHERE product_id = ?')->execute([$id]);
            foreach ($pr['categorii'] as $wcCat) {
                if (isset($categorie[$wcCat])) {
                    $leagaCategorie->execute([$id, $categorie[$wcCat]]);
                }
            }
        }
        $rez['produse_inactive'] = self::dezactiveaza($db, 'products', array_column($p->produse, 'wc_id'));
        $fisier = $db->prepare('INSERT INTO produse_fisiere (product_id, wc_download_id, nume, cale, ordine, created_at) VALUES (?, ?, ?, ?, ?, COALESCE(?, NOW()))
            ON DUPLICATE KEY UPDATE nume = VALUES(nume), cale = VALUES(cale), ordine = VALUES(ordine)');
        $existent = $db->prepare('SELECT fisier, marime FROM produse_fisiere WHERE product_id = ? AND wc_download_id = ?');
        $privat = $db->prepare('UPDATE produse_fisiere SET fisier = ?, marime = ? WHERE product_id = ? AND wc_download_id = ?');
        $rez['fisiere_private'] = 0;
        foreach ($p->fisiere as $f) {
            if (isset($produs[$f['wc_produs']])) {
                $fisier->execute([$produs[$f['wc_produs']], $f['wc_download_id'], $f['nume'], $f['cale'], $f['ordine'], $f['created_at']]);
                $rez['fisiere']++;
                // Pista I: un fișier din dosarul protejat al WooCommerce, copiat (o dată; la un reimport, doar dacă s-a schimbat) în
                // dosarul privat al site-ului (Descarcari\Fisiere).
                if (isset($f['sursa'])) {
                    $existent->execute([$produs[$f['wc_produs']], $f['wc_download_id']]);
                    $e = $existent->fetch(PDO::FETCH_ASSOC) ?: [];
                    $marime = (int) @filesize((string) $f['sursa']);
                    $laZi = (string) ($e['fisier'] ?? '') !== '' && (int) ($e['marime'] ?? -1) === $marime
                        && \App\Support\Descarcari\Fisiere::cale(['fisier' => $e['fisier']]) !== null;
                    if (!$laZi) {
                        $rel = \App\Support\Descarcari\Fisiere::puneInDosar((string) $f['sursa'], basename((string) $f['sursa']), true);
                        $privat->execute([$rel, $marime, $produs[$f['wc_produs']], $f['wc_download_id']]);
                        if ((string) ($e['fisier'] ?? '') !== '') {
                            \App\Support\Descarcari\Fisiere::stergeDeLaDisc($db, (string) $e['fisier']);
                        }
                    }
                    $rez['fisiere_private']++;
                }
            }
        }

        // ── Datele produselor-eveniment (pista K) și setarea `date_evenimente` (textele calendarului, harta categoriilor) ──
        $rez += self::scrieDate($db, $p, $produs, $categorie);

        // ── Conturile ──
        $cont = self::cheie($db, 'users', 'wp_user_id');
        $areAdrese = $db->prepare('SELECT COUNT(*) FROM user_addresses WHERE user_id = ?');
        $adresa = $db->prepare('INSERT INTO user_addresses (user_id, label, full_name, phone, address_line1, address_line2, city, county, postcode, is_default)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $hashCurent = $db->prepare('SELECT password_hash FROM users WHERE id = ?');
        foreach ($p->conturi as $c) {
            $valori = array_intersect_key($c, array_flip(['wp_login', 'email', 'first_name', 'last_name', 'phone', 'stripe_customer_id']));
            $existent = $cont[$c['wp_user_id']] ?? null;
            $hash = $c['password_hash'] ?? null;
            if ($existent !== null) {
                // Un cont deja logat pe site-ul nou are parola trecută pe bcrypt (CustomerAuth): rămâne a lui.
                $hashCurent->execute([$existent]);
                $actual = (string) $hashCurent->fetchColumn();
                if ($hash !== null && ($actual === '' || $actual === $hash || str_starts_with($actual, '$P$') || str_starts_with($actual, '$H$')
                    || str_starts_with($actual, '$wp$'))) {
                    $valori['password_hash'] = $hash;
                }
            } else {
                $valori['password_hash'] = $hash ?? password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
                $valori['created_at'] = $c['created_at'] ?? date('Y-m-d H:i:s');
            }
            [$id, $nou] = self::scrie($db, 'users', 'wp_user_id', $c['wp_user_id'], $valori, $cont, ['created_at']);
            $rez['conturi']++;
            $rez['conturi_noi'] += $nou ? 1 : 0;
            $areAdrese->execute([$id]);
            if ((int) $areAdrese->fetchColumn() === 0) {
                foreach ($c['adrese'] as $a) {
                    $adresa->execute([$id, $a['label'], $a['full_name'], $a['phone'], $a['address_line1'], $a['address_line2'], $a['city'], $a['county'], $a['postcode'],
                        $a['is_default']]);
                    $rez['adrese']++;
                }
            }
        }
        $card = $db->prepare('INSERT INTO metode_plata_salvate (user_id, procesator, token, tip, marca, ultimele4, expira_luna, expira_an, implicita, created_at, wc_token_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), procesator = VALUES(procesator), token = VALUES(token), tip = VALUES(tip), marca = VALUES(marca),
                ultimele4 = VALUES(ultimele4), expira_luna = VALUES(expira_luna), expira_an = VALUES(expira_an), implicita = VALUES(implicita)');
        $rez['carduri_sterse'] = self::stergeDisparute($db, 'metode_plata_salvate', 'wc_token_id', array_column($p->carduri, 'wc_token_id'));
        foreach ($p->carduri as $c) {
            if (!isset($cont[$c['wp_user_id']])) {
                $rez['carduri_sarite']++;
                continue;
            }
            $card->execute([$cont[$c['wp_user_id']], $c['procesator'], $c['token'], $c['tip'], $c['marca'], $c['ultimele4'], $c['expira_luna'], $c['expira_an'],
                $c['implicita'], $c['wc_token_id']]);
            $rez['carduri']++;
        }

        // ── Comenzile ──
        $comanda = self::cheie($db, 'orders', 'wc_id');
        $linie = self::cheie($db, 'order_items', 'wc_item_id');
        $stergeMeta = $db->prepare('DELETE FROM order_item_meta WHERE order_item_id = ?');
        $meta = $db->prepare('INSERT INTO order_item_meta (order_item_id, cheie, valoare) VALUES (?, ?, ?)');
        $nota = $db->prepare('INSERT INTO order_notes (order_id, nota, pentru_client, autor, created_at, wc_comment_id) VALUES (?, ?, ?, ?, COALESCE(?, NOW()), ?)
            ON DUPLICATE KEY UPDATE order_id = VALUES(order_id), nota = VALUES(nota), pentru_client = VALUES(pentru_client), autor = VALUES(autor)');
        foreach ($p->comenzi as $c) {
            $valori = array_diff_key($c, array_flip(['wc_id', 'wp_client', 'linii', 'note']));
            $valori['user_id'] = $c['wp_client'] > 0 ? ($cont[$c['wp_client']] ?? null) : null;
            [$id, $nou] = self::scrie($db, 'orders', 'wc_id', $c['wc_id'], $valori, $comanda, ['created_at', 'updated_at']);
            $rez['comenzi']++;
            $rez['comenzi_noi'] += $nou ? 1 : 0;
            foreach ($c['linii'] as $l) {
                $valoriLinie = ['order_id' => $id, 'product_id' => $l['wc_produs'] > 0 ? ($produs[$l['wc_produs']] ?? null) : null, 'product_name' => $l['product_name'],
                    'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'line_total' => $l['line_total'], 'created_at' => $c['created_at']];
                [$idLinie] = self::scrie($db, 'order_items', 'wc_item_id', $l['wc_item_id'], $valoriLinie, $linie, ['created_at']);
                $rez['linii']++;
                $stergeMeta->execute([$idLinie]);
                foreach ($l['meta'] as $m) {
                    $meta->execute([$idLinie, $m['cheie'], $m['valoare']]);
                }
            }
            foreach ($c['note'] as $n) {
                $nota->execute([$id, $n['nota'], $n['pentru_client'], $n['autor'], $n['created_at'], $n['wc_comment_id']]);
                $rez['note']++;
            }
        }

        // Contorul numerelor de comandă (OrderNumber, `order_number_next`): peste cel mai mare număr importat, ca o comandă nouă să nu
        // nimerească un număr al WooCommerce (numerele lui sunt id-uri rare, cu goluri).
        $maxim = 0;
        foreach ($p->comenzi as $c) {
            if (preg_match('/^\d{1,9}$/', (string) $c['order_number']) === 1) {
                $maxim = max($maxim, (int) $c['order_number']);
            }
        }
        if ($maxim > 0) {
            $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('order_number_next', ?)
                ON DUPLICATE KEY UPDATE `value` = IF(CAST(REPLACE(REPLACE(REPLACE(`value`, ' ', ''), '.', ''), ',', '') AS UNSIGNED) > ?, `value`, VALUES(`value`))")
                ->execute([(string) ($maxim + 1), $maxim]);
            $rez['numar_urmator'] = (int) $db->query("SELECT `value` FROM settings WHERE `key` = 'order_number_next'")->fetchColumn();
        }

        // ── Cupoanele ──
        $cupon = self::cheie($db, 'coupons', 'wc_id');
        // Doar folosirile importate (fără comandă a site-ului nou): cele ale comenzilor de aici rămân.
        $stergeFolosiri = $db->prepare('DELETE FROM cupoane_folosiri WHERE coupon_id = ? AND order_id IS NULL');
        $folosire = $db->prepare('INSERT INTO cupoane_folosiri (coupon_id, user_id, email_hash, order_id, created_at) VALUES (?, ?, ?, NULL, NOW())');
        $peSite = static fn (array $iduri, array $harta): array => array_values(array_unique(array_filter(array_map(static fn (int $x): ?int => $harta[$x] ?? null, $iduri))));
        foreach ($p->cupoane as $c) {
            $produse = $peSite($c['wc_produse'], $produs);
            $categorii = $peSite($c['wc_categorii'], $categorie);
            $valori = array_intersect_key($c, array_flip(['code', 'name', 'type', 'value', 'is_active', 'ends_at', 'max_uses_total', 'wc_tip', 'wc_descriere', 'wc_minim',
                'wc_maxim', 'wc_individual', 'wc_exclude_reduse', 'wc_emailuri_json', 'wc_limita_per_client', 'wc_limita_articole', 'wc_utilizari', 'wc_transport_gratuit']));
            $valori['product_ids_json'] = $produse !== [] ? json_encode($produse) : null;
            $valori['apply_only_selected_products'] = $produse !== [] ? 1 : 0;
            $valori['category_ids_json'] = $categorii !== [] ? json_encode($categorii) : null;
            $valori['wc_exclude_produse_json'] = ($x = $peSite($c['wc_exclude_produse'], $produs)) !== [] ? json_encode($x) : null;
            $valori['wc_exclude_categorii_json'] = ($x = $peSite($c['wc_exclude_categorii'], $categorie)) !== [] ? json_encode($x) : null;
            [$id] = self::scrie($db, 'coupons', 'wc_id', $c['wc_id'], $valori + ['created_at' => $c['created_at']], $cupon, ['created_at']);
            $rez['cupoane']++;
            $stergeFolosiri->execute([$id]);
            foreach ($c['folosiri'] as $f) {
                $folosire->execute([$id, $f['wp_user_id'] > 0 ? ($cont[$f['wp_user_id']] ?? null) : null, $f['email_hash']]);
            }
        }

        $rez['cupoane_inactive'] = self::dezactiveaza($db, 'coupons', array_column($p->cupoane, 'wc_id'));

        // ── Descărcările ──
        $rez['permisiuni_sterse'] = self::stergeDisparute($db, 'permisiuni_descarcare', 'wc_permission_id', array_column($p->permisiuni, 'wc_permission_id'));
        $permisiune = $db->prepare('INSERT INTO permisiuni_descarcare (product_id, wc_download_id, order_id, user_id, email, descarcari_ramase, acces_de_la, acces_pana,
                descarcari_facute, wc_permission_id) VALUES (?, ?, ?, ?, ?, ?, COALESCE(?, NOW()), ?, ?, ?)
            ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), wc_download_id = VALUES(wc_download_id), order_id = VALUES(order_id), user_id = VALUES(user_id),
                email = VALUES(email), descarcari_ramase = VALUES(descarcari_ramase), acces_de_la = VALUES(acces_de_la), acces_pana = VALUES(acces_pana),
                descarcari_facute = VALUES(descarcari_facute)');
        foreach ($p->permisiuni as $x) {
            if (!isset($produs[$x['wc_produs']], $comanda[$x['wc_comanda']])) {
                $rez['permisiuni_sarite']++;
                continue;
            }
            $permisiune->execute([$produs[$x['wc_produs']], $x['wc_download_id'], $comanda[$x['wc_comanda']], $x['wp_user_id'] > 0 ? ($cont[$x['wp_user_id']] ?? null) : null,
                $x['email'], $x['descarcari_ramase'], $x['acces_de_la'], $x['acces_pana'], $x['descarcari_facute'], $x['wc_permission_id']]);
            $rez['permisiuni']++;
        }
        $permisiuni = self::cheie($db, 'permisiuni_descarcare', 'wc_permission_id');
        $jurnal = $db->prepare('INSERT IGNORE INTO jurnal_descarcari (permisiune_id, user_id, created_at, wc_log_id) VALUES (?, ?, ?, ?)');
        foreach ($p->jurnal as $j) {
            if (isset($permisiuni[$j['wc_permisiune']]) && $j['created_at'] !== null) {
                $jurnal->execute([$permisiuni[$j['wc_permisiune']], $j['wp_user_id'] > 0 ? ($cont[$j['wp_user_id']] ?? null) : null, $j['created_at'], $j['wc_log_id']]);
                $rez['descarcari'] += $jurnal->rowCount();
            }
        }
        return $rez;
    }

    /**
     * Datele produselor-eveniment (pista K, `produse_date`), după cheia lor WooCommerce (produsul + ziua de început, `wc_cheie`):
     * una nouă se adaugă, una existentă primește din WooCommerce zilele, orele, nota și ordinea (ascunderea ei din panoul site-ului
     * nou rămâne); o dată importată care nu mai e în WooCommerce se ascunde (comenzile o păstrează). Datele făcute în panou (fără
     * `wc_cheie`) nu se ating. Setarea `date_evenimente`: harta categoriilor (id-ul de pe site → termenul WordPress, pentru filtrul
     * calendarului) și textele pluginului calendarului; etichetele datelor rămân ale site-ului.
     *
     * @param array<int, int> $produs wc_id → id-ul produsului
     * @param array<int, int> $categorie id-ul termenului WordPress → id-ul categoriei
     * @return array{date: int, date_noi: int, date_ascunse: int}
     */
    private static function scrieDate(PDO $db, PlanWooCommerce $p, array $produs, array $categorie): array
    {
        $rez = ['date' => 0, 'date_noi' => 0, 'date_ascunse' => 0];
        $acum = date('Y-m-d H:i:s');
        $ins = $db->prepare('INSERT INTO produse_date (product_id, data_inceput, data_sfarsit, ora_inceput, ora_sfarsit, toata_ziua, nota, ordine, activ, wc_cheie,
                created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
            ON DUPLICATE KEY UPDATE data_inceput = VALUES(data_inceput), data_sfarsit = VALUES(data_sfarsit), ora_inceput = VALUES(ora_inceput),
                ora_sfarsit = VALUES(ora_sfarsit), toata_ziua = VALUES(toata_ziua), nota = VALUES(nota), ordine = VALUES(ordine), updated_at = VALUES(updated_at)');
        $inPlan = [];
        foreach ($p->date as $d) {
            if (!isset($produs[$d['wc_produs']])) {
                continue;
            }
            $pid = $produs[$d['wc_produs']];
            $ins->execute([$pid, $d['data_inceput'], $d['data_sfarsit'], $d['ora_inceput'], $d['ora_sfarsit'], $d['toata_ziua'], $d['nota'], $d['ordine'],
                $d['wc_cheie'], $acum, $acum]);
            $rez['date']++;
            $rez['date_noi'] += $ins->rowCount() === 1 ? 1 : 0;
            $inPlan[$pid][] = $d['wc_cheie'];
        }
        // Ce a dispărut din WooCommerce, pe produsele importate: ascunsă (nu ștearsă: o comandă poate fi a ei).
        foreach ($produs as $pid) {
            $chei = $inPlan[$pid] ?? [];
            $sql = 'UPDATE produse_date SET activ = 0, updated_at = ? WHERE product_id = ? AND wc_cheie IS NOT NULL AND activ = 1';
            $valori = [$acum, $pid];
            if ($chei !== []) {
                $sql .= ' AND wc_cheie NOT IN (' . implode(',', array_fill(0, count($chei), '?')) . ')';
                array_push($valori, ...$chei);
            }
            $u = $db->prepare($sql);
            $u->execute($valori);
            $rez['date_ascunse'] += $u->rowCount();
        }
        if ($p->date !== [] || $p->texteEvenimente !== null) {
            $s = \App\Support\DateEvenimente\Setari::curata((array) json_decode((string) ($db->query("SELECT `value` FROM settings WHERE `key` = '"
                . \App\Support\DateEvenimente\Setari::CHEIE . "'")->fetchColumn() ?: '[]'), true));
            foreach ($categorie as $wp => $site) {
                $s['categorii_wp'][(int) $site] = (int) $wp;
            }
            foreach ((array) $p->texteEvenimente as $k => $v) {
                $s['texte'][$k] = $v;
            }
            $c = \App\Support\DateEvenimente\Setari::curata($s);
            $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
                ->execute([\App\Support\DateEvenimente\Setari::CHEIE, (string) json_encode(['etichete' => $c['etichete'], 'texte' => $c['texte'],
                    'categorii_wp' => (object) $c['categorii_wp']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            \App\Support\DateEvenimente\Setari::reseteaza();
        }
        return $rez;
    }

    /**
     * Ce lipsește bazei site-ului din migrările pistei D (catalog/0073, magazin/0074, descarcari/0075, conturi_clienti/0076,
     * cupoane/0080) și a pistei K (date_evenimente/0079), cu comanda; null dacă are tot. Planul o spune, aplicarea se oprește la ea (nimic scris).
     */
    public static function lipsa(PDO $db): ?string
    {
        $cerute = ['products' => 'wc_id', 'orders' => 'wc_order_key', 'order_items' => 'wc_item_id', 'users' => 'wp_user_id', 'coupons' => 'wc_emailuri_json',
            'order_item_meta' => 'cheie', 'order_notes' => 'wc_comment_id', 'produse_fisiere' => 'wc_download_id', 'permisiuni_descarcare' => 'wc_permission_id',
            'jurnal_descarcari' => 'wc_log_id', 'metode_plata_salvate' => 'wc_token_id', 'cupoane_folosiri' => 'email_hash', 'produse_date' => 'wc_cheie'];
        $lipsa = [];
        foreach ($cerute as $tabel => $coloana) {
            try {
                $db->query('SELECT ' . $coloana . ' FROM ' . $tabel . ' LIMIT 0');
            } catch (Throwable) {
                $lipsa[] = $tabel . '.' . $coloana;
            }
        }
        return $lipsa === [] ? null : 'baza site-ului n-are coloanele și tabelele magazinului WooCommerce (' . implode(', ', $lipsa) . '; migrările catalog/0073, '
            . 'magazin/0074, descarcari/0075, conturi_clienti/0076, date_evenimente/0079, cupoane/0080): php scripts/migreaza.php --aplica';
    }

    /** Rândurile importate (cu cheia WooCommerce) care nu mai sunt în plan devin inactive; întoarce câte au fost schimbate. @param list<int> $inPlan */
    private static function dezactiveaza(PDO $db, string $tabel, array $inPlan): int
    {
        $sql = 'UPDATE ' . $tabel . ' SET is_active = 0 WHERE wc_id IS NOT NULL AND is_active <> 0';
        if ($inPlan !== []) {
            $sql .= ' AND wc_id NOT IN (' . implode(',', array_map('intval', $inPlan)) . ')';
        }
        return $db->exec($sql) ?: 0;
    }

    /** Rândurile importate (cu cheia WooCommerce) care nu mai sunt în plan se șterg; întoarce câte. @param list<int> $inPlan */
    private static function stergeDisparute(PDO $db, string $tabel, string $cheie, array $inPlan): int
    {
        $sql = 'DELETE FROM ' . $tabel . ' WHERE ' . $cheie . ' IS NOT NULL';
        if ($inPlan !== []) {
            $sql .= ' AND ' . $cheie . ' NOT IN (' . implode(',', array_map('intval', $inPlan)) . ')';
        }
        return $db->exec($sql) ?: 0;
    }

    /** O dată în ora site-ului („Y-m-d H:i:s”) ca moment Unix, pentru coloanele TIMESTAMP (FROM_UNIXTIME); null pentru gol. */
    private static function unix(mixed $local): ?int
    {
        $v = trim((string) $local);
        if ($v === '' || str_starts_with($v, '0000-00-00')) {
            return null;
        }
        try {
            return (new DateTimeImmutable($v, new DateTimeZone('Europe/Bucharest')))->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Harta cheie WooCommerce → id-ul rândului din tabel, pentru rândurile deja importate.
     *
     * @return array<int, int>
     */
    private static function cheie(PDO $db, string $tabel, string $coloana): array
    {
        $rez = [];
        foreach ($db->query('SELECT id, ' . $coloana . ' AS k FROM ' . $tabel . ' WHERE ' . $coloana . ' IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rez[(int) $r['k']] = (int) $r['id'];
        }
        return $rez;
    }

    /**
     * Inserează sau actualizează rândul cu cheia WooCommerce dată; ține harta la zi. Numele coloanelor vin doar din cod. Coloanele
     * din $momente (TIMESTAMP) primesc momentul datei (ora site-ului) prin FROM_UNIXTIME.
     *
     * @param array<string, mixed> $valori
     * @param array<int, int> $harta
     * @param list<string> $momente
     * @return array{0: int, 1: bool} id-ul și dacă rândul e nou
     */
    private static function scrie(PDO $db, string $tabel, string $cheie, int $valoareCheie, array $valori, array &$harta, array $momente = []): array
    {
        $loc = static fn (string $c): string => in_array($c, $momente, true) ? 'FROM_UNIXTIME(?)' : '?';
        foreach ($momente as $c) {
            if (array_key_exists($c, $valori)) {
                $valori[$c] = self::unix($valori[$c]);
            }
        }
        if (isset($harta[$valoareCheie])) {
            unset($valori['created_at']);
            $set = implode(', ', array_map(static fn (string $c): string => '`' . $c . '` = ' . $loc($c), array_keys($valori)));
            $db->prepare(sprintf('UPDATE %s SET %s WHERE id = ?', $tabel, $set))->execute(array_merge(array_values($valori), [$harta[$valoareCheie]]));
            return [$harta[$valoareCheie], false];
        }
        $valori[$cheie] = $valoareCheie;
        $coloane = array_keys($valori);
        $db->prepare('INSERT INTO ' . $tabel . ' (`' . implode('`, `', $coloane) . '`) VALUES (' . implode(', ', array_map($loc, $coloane)) . ')')
            ->execute(array_values($valori));
        $id = (int) $db->lastInsertId();
        $harta[$valoareCheie] = $id;
        return [$id, true];
    }
}

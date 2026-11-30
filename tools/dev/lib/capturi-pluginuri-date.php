<?php

declare(strict_types=1);

/**
 * Datele INVENTATE de care au nevoie pozele de prezentare ale pluginurilor (tools/dev/capturi-pluginuri.cjs;
 * docs/ui/pluginuri-imagini.md), peste datele demo ale bazei de dezvoltare (tools/dev/date-demo.php).
 *
 * date-demo.php acoperă produsele, comenzile, clienții, cupoanele, punctele, recenziile, blogul, newsletterul, cererile de
 * ofertă, produsele promoționale, linkurile de plată, BT și FAN. Aici se adaugă, doar în baza de dezvoltare, ce lipsește:
 * campania pe site, vizitele pentru statistici, automatizările newsletterului, donațiile, membrii, analiza concurenței,
 * punctele manechinului, acordurile GDPR semnate, un pachet de produse, fișierele din cloud (o zonă bunny.net falsă, locală),
 * stările ERP ale comenzilor și setările acestor pluginuri.
 *
 * Totul e inventat: „Firma Demo”, persoane ca „Ana Popescu”, adrese @exemplu.ro, telefoane 0700 000 xxx, coduri cu „DEMO”.
 * Nicio cheie adevărată: câmpurile de plată și ERP rămân goale sau au valori care se văd că sunt de probă.
 *
 * Se poate rula de mai multe ori: fiecare parte își șterge întâi rândurile ei (după nume, adresă sau marcaj), apoi le scrie
 * din nou. Rulează doar pe o bază de test (numele începe cu „cms_”) și doar cu APP_URL pe 127.0.0.1, cu mediul din
 * tools/dev/comun.sh:
 *
 *   tools/dev/php.sh tools/dev/lib/capturi-pluginuri-date.php
 *
 * Variabile: CMS_DEV_PORT (portul zonei bunny.net false e CMS_DEV_PORT + 62), CMS_DEV_DIR (fișierele zonei false stau în
 * $CMS_DEV_DIR/capturi-pluginuri/bunny/). Nu se urcă pe niciun site (tools/ e export-ignore).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../../../bootstrap.php';

use App\Support\Automatizari\Flux;
use App\Support\Automatizari\Sabloane;
use App\Support\Database;
use App\Support\Settings;
use App\Support\StatisticiAgregare;

$config = require __DIR__ . '/../../../config/app.php';
$numeBaza = (string) ($config['db']['database'] ?? '');
if (preg_match('/^cms_[a-z0-9_]+$/', $numeBaza) !== 1) {
    fwrite(STDERR, "Baza '{$numeBaza}' nu începe cu cms_; datele pozelor se scriu doar pe baze de test.\n");
    exit(1);
}
if (!str_starts_with((string) ($config['url'] ?? ''), 'http://127.0.0.1:')) {
    fwrite(STDERR, "APP_URL trebuie să fie http://127.0.0.1:<port> (vezi tools/dev/comun.sh).\n");
    exit(1);
}
$db = Database::connection($config['db']);
if (!$db instanceof PDO) {
    fwrite(STDERR, "Nu mă pot conecta la baza {$numeBaza}.\n");
    exit(1);
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$acum = time();
$port = (int) (getenv('CMS_DEV_PORT') ?: 8701);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: (__DIR__ . '/../../../storage/logs/dev')), '/');
$scrie = static function (string $linie): void {
    echo $linie, "\n";
};
$unu = static function (string $sql, array $p = []) use ($db): mixed {
    $s = $db->prepare($sql);
    $s->execute($p);
    return $s->fetchColumn();
};
$rand = static function (string $tabel, array $valori) use ($db): int {
    $coloane = array_keys($valori);
    $db->prepare('INSERT INTO `' . $tabel . '` (`' . implode('`, `', $coloane) . '`) VALUES ('
        . implode(', ', array_fill(0, count($coloane), '?')) . ')')->execute(array_values($valori));
    return (int) $db->lastInsertId();
};
$data = static fn (int $secunde): string => date('Y-m-d H:i:s', $secunde);
$produs = static function (string $slug) use ($unu): int {
    return (int) $unu('SELECT id FROM products WHERE slug = ? AND deleted_at IS NULL LIMIT 1', [$slug]);
};

// ── Setările pluginurilor (doar valori inventate) ───────────────────────────────────────────────────────────────────────
$idCeaiMenta = $produs('ceai-de-menta');
$idCeaiMusetel = $produs('ceai-de-musetel');
$idCeaiTei = $produs('ceai-de-tei');
$idCeaiGhimbir = $produs('ceai-de-ghimbir');
$idMagneziu = $produs('magneziu-bisglicinat');
$idVitC = $produs('vitamina-c-500-mg');
$idVitD = $produs('vitamina-d3-2000-ui');
$idOmega = $produs('omega-3-din-alge');
$idCrema = $produs('crema-de-maini-cu-galbenele');
$idBalsam = $produs('balsam-de-buze-cu-ceara-de-albine');
$idSampon = $produs('sampon-solid-cu-urzica');
$idProbiotic = $produs('probiotic-10-tulpini');
$idZinc = $produs('zinc-15-mg');
$idMiere = $produs('miere-de-manuka-mgo-400');
$idPropolis = $produs('tinctura-de-propolis');

$puncteManechin = [
    ['id' => 'cap', 'label' => 'Cap și somn', 'x' => 50, 'y' => 7, 'product_ids' => [$idCeaiTei, $idCeaiMusetel, $idMagneziu]],
    ['id' => 'gat', 'label' => 'Gât', 'x' => 50, 'y' => 17, 'product_ids' => [$idPropolis, $idMiere, $idCeaiMenta]],
    ['id' => 'piept', 'label' => 'Imunitate', 'x' => 50, 'y' => 30, 'product_ids' => [$idVitC, $idVitD, $idZinc]],
    ['id' => 'stomac', 'label' => 'Digestie', 'x' => 50, 'y' => 45, 'product_ids' => [$idProbiotic, $idCeaiGhimbir, $idCeaiMenta]],
    ['id' => 'maini', 'label' => 'Piele și mâini', 'x' => 22, 'y' => 52, 'product_ids' => [$idCrema, $idBalsam]],
    ['id' => 'genunchi', 'label' => 'Articulații', 'x' => 42, 'y' => 74, 'product_ids' => [$idOmega, $idMagneziu]],
];
$zonaBunny = 'firma-demo';
Settings::save($db, [
    // Donații: sertarul „SUSȚINE” pe site, în modul demonstrativ (fără Stripe, nicio plată reală).
    'donations_enabled' => '1',
    'donations_demo_enabled' => '1',
    'donations_monthly_enabled' => '1',
    'donations_campaign_title' => 'Susține atelierele demo',
    'donations_campaign_text' => 'Cu ajutorul tău organizăm ateliere gratuite despre alimentația sănătoasă (text inventat).',
    'donations_designations' => "Unde e nevoie mai mult\nAteliere gratuite\nMateriale pentru cursanți",
    // Acordurile GDPR: datele operatorului, inventate.
    'gdpr_operator_nume' => 'Firma Demo SRL',
    'gdpr_operator_reprezentant' => 'Ana Popescu',
    'gdpr_operator_regcom' => 'J00/000/2026',
    'gdpr_operator_cui' => 'RO00000000',
    'gdpr_operator_sediu' => 'Strada Exemplului 1, București',
    'gdpr_operator_telefon' => '0700 000 100',
    'gdpr_operator_email' => 'gdpr@exemplu.ro',
    'gdpr_operator_marca' => 'Firma Demo',
    'gdpr_operator_adresa_retragere' => 'Strada Exemplului 1, București',
    'gdpr_scop' => 'primirea de oferte și noutăți despre produsele demo',
    // Manechinul: zonele corpului, cu produse demo.
    'mannequin_enabled' => '1',
    'mannequin_points_json' => (string) json_encode($puncteManechin, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    // ERP: legătura pornită spre o adresă inventată (cererile se opresc oricum în proxy-ul local, tools/dev/comun.sh).
    'erp_enabled' => '1',
    'erp_url' => 'https://erp.exemplu.ro',
    'erp_trimite_din' => $data($acum - 200 * 86400),
    // Plățile cu cardul arătate în checkout, cu datele de probă ale bazei de dezvoltare (tools/dev/date-demo.php: „DEMO-MERCHANT”,
    // „pk_test_demo”); nicio plată nu pornește: cererile spre procesatori se opresc în proxy-ul local și în browser.
    'euplatesc_enabled' => '1',
    'stripe_enabled' => '1',
    // FANbox la finalizarea comenzii, cu un preț fix (lockerele sunt cele inventate ale datelor demo).
    'shipping_fixed_fanbox_enabled' => '1',
    'shipping_fixed_fanbox' => '12',
    // Chat live: pornit, cu un identificator care se vede că e de probă (scriptul tawk.to e oprit oricum în browser).
    'tawk_enabled' => '1',
    'tawk_property_id' => 'cont-demo-exemplu',
    'tawk_widget_id' => 'default',
    // Fișiere în cloud: zona falsă din tools/dev/lib/bunny-fals.php (CMS_DEV_BUNNY_URL), nimic spre bunny.net.
    'bunny_enabled' => '1',
    'bunny_storage_zone' => $zonaBunny,
    'bunny_storage_password' => 'cheie-zona-demo',
    'bunny_storage_region' => '',
    'bunny_cdn_url' => 'https://fisiere.exemplu.ro',
    'bunny_base_folder' => '',
    'bunny_timeout' => '5',
    'bunny_upload_target' => 'local',
    'bunny_gallery_folder' => 'galerie',
    'bunny_lock_expire_hours' => '24',
    'bunny_versions_keep' => '5',
    'bunny_work_folder' => 'documente',
    'bunny_app_download_path' => 'aplicatie/FirmaDemoFisiere.exe',
]);
$db->exec("DELETE FROM pages WHERE slug = 'recomandari-pe-zone'");
$rand('pages', ['title' => 'Recomandări pe zone', 'slug' => 'recomandari-pe-zone', 'is_published' => 1,
    'html_content' => '<section style="max-width:1100px;margin:0 auto;padding:24px 16px">{{mannequin_section}}</section>',
    'css_content' => '', 'js_content' => '']);
// Newsletter: un formular de abonare (ca cel făcut din admin, Formulare opt-in).
$db->exec("DELETE FROM newsletter_optin_forms WHERE slug = 'abonare-noutati-demo'");
$listaNl = (int) $unu('SELECT id FROM newsletter_lists ORDER BY id LIMIT 1');
$rand('newsletter_optin_forms', ['name' => 'Abonare noutăți', 'slug' => 'abonare-noutati-demo', 'list_id' => $listaNl, 'button_label' => 'Mă abonez',
    'success_message' => 'Mulțumim! Verifică emailul ca să confirmi abonarea.', 'is_active' => 1,
    'fields_json' => (string) json_encode([
        ['type' => 'text', 'name' => 'first_name', 'label' => 'Prenume', 'placeholder' => 'Ana', 'required' => 0, 'width' => 'full', 'offset_y' => 0,
            'label_color' => '#334155', 'input_text_color' => '#0f172a', 'input_bg_color' => '#f8fafc', 'input_border_color' => '#cbd5e1'],
        ['type' => 'email', 'name' => 'email', 'label' => 'Email', 'placeholder' => 'ana@exemplu.ro', 'required' => 1, 'width' => 'full', 'offset_y' => 0,
            'label_color' => '#334155', 'input_text_color' => '#0f172a', 'input_bg_color' => '#f8fafc', 'input_border_color' => '#cbd5e1'],
        ['type' => '__meta', 'layout_columns' => 1],
        ['type' => '__submit', 'label' => 'Mă abonez', 'style' => 'primary', 'align' => 'left', 'width' => 'full', 'offset_y' => 0,
            'bg_color' => '#0f8f7a', 'text_color' => '#ffffff', 'border_color' => '#0f8f7a', 'required' => 0],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
$scrie('setări: donații (demo), operatorul acordurilor GDPR, manechinul (' . count($puncteManechin) . ' zone, pagina /recomandari-pe-zone), ERP, '
    . 'chat, bunny.net (zona falsă); un formular de abonare la newsletter');

// ── Campanii pe site ────────────────────────────────────────────────────────────────────────────────────────────────────
$slugCampanie = 'saptamana-ceaiurilor-demo';
foreach ([$slugCampanie, 'black-friday-demo', 'reduceri-de-vara-demo'] as $slug) {
    $vechi = (int) $unu('SELECT id FROM campanii WHERE slug = ?', [$slug]);
    if ($vechi > 0) {
        $db->prepare('DELETE FROM campanii_produse WHERE campanie_id = ?')->execute([$vechi]);
        $db->prepare('DELETE FROM campanii WHERE id = ?')->execute([$vechi]);
    }
}
$db->prepare("DELETE FROM pages WHERE slug = 'campanie-saptamana-ceaiurilor-demo'")->execute();
$idPaginaCampanie = $rand('pages', ['title' => 'Săptămâna ceaiurilor', 'slug' => 'campanie-saptamana-ceaiurilor-demo', 'is_published' => 0,
    'html_content' => '<section style="padding:56px 16px;text-align:center;background:#ecfdf5"><p style="letter-spacing:.12em;text-transform:uppercase;'
        . 'color:#047857;font-weight:600">Doar săptămâna aceasta</p><h1 style="font-size:44px;margin:8px 0">Săptămâna ceaiurilor</h1>'
        . '<p style="font-size:20px">-20% la toate ceaiurile din magazinul demo.</p><p><a href="/categorie/ceaiuri" style="display:inline-block;'
        . 'margin-top:12px;padding:14px 28px;background:#047857;color:#fff;border-radius:8px;text-decoration:none">Vezi ceaiurile</a></p></section>',
    'css_content' => '', 'js_content' => '']);
$idCampanie = $rand('campanii', ['nume' => 'Săptămâna ceaiurilor', 'slug' => $slugCampanie, 'pornita' => 1,
    'incepe_la' => $data($acum - 2 * 86400), 'se_termina_la' => $data($acum + 5 * 86400), 'pagina_id' => $idPaginaCampanie,
    'pagina_la_intrare' => 1, 'text_inapoi' => 'Înapoi în magazin', 'insigna_text' => '-20%', 'insigna_fundal' => '#dc2626',
    'insigna_culoare' => '#ffffff', 'banner_pornit' => 1, 'banner_text' => 'Săptămâna ceaiurilor: -20% la toate ceaiurile, până duminică',
    'banner_link' => '/categorie/ceaiuri', 'banner_fundal' => '#065f46', 'banner_culoare' => '#ffffff', 'banner_font' => 'rubik',
    'banner_marime' => 16, 'banner_lipit' => 1]);
$ceaiuri = $db->query("SELECT p.id, p.price FROM products p JOIN product_categories c ON c.id = p.category_id
    WHERE c.slug = 'ceaiuri' AND p.deleted_at IS NULL AND p.is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
foreach ($ceaiuri as $c) {
    $rand('campanii_produse', ['campanie_id' => $idCampanie, 'product_id' => (int) $c['id'], 'pret_campanie' => round((float) $c['price'] * 0.8, 2)]);
}
$rand('campanii', ['nume' => 'Black Friday demo', 'slug' => 'black-friday-demo', 'pornita' => 1,
    'incepe_la' => $data($acum + 300 * 86400), 'se_termina_la' => $data($acum + 304 * 86400), 'pagina_id' => null, 'pagina_la_intrare' => 0,
    'insigna_text' => 'Black Friday', 'insigna_fundal' => '#111827', 'insigna_culoare' => '#facc15', 'banner_pornit' => 1,
    'banner_text' => 'Black Friday demo: reduceri la tot magazinul', 'banner_fundal' => '#111827', 'banner_culoare' => '#facc15',
    'banner_font' => 'rubik', 'banner_marime' => 16, 'banner_lipit' => 0]);
$rand('campanii', ['nume' => 'Reduceri de vară', 'slug' => 'reduceri-de-vara-demo', 'pornita' => 0,
    'incepe_la' => $data($acum - 150 * 86400), 'se_termina_la' => $data($acum - 120 * 86400), 'pagina_id' => null, 'pagina_la_intrare' => 0,
    'insigna_text' => 'Vară', 'insigna_fundal' => '#f59e0b', 'insigna_culoare' => '#ffffff', 'banner_pornit' => 0]);
$scrie('campanii: „Săptămâna ceaiurilor” activă (' . count($ceaiuri) . ' ceaiuri, -20%), una programată, una încheiată');

// ── Statistici: vizite inventate în ultimele 30 de zile, agregate ca de cron ──────────────────────────────────────────────
foreach (['statistici_evenimente', 'statistici_vizite', 'statistici_pagini', 'statistici_produse', 'statistici_cautari',
    'statistici_comenzi', 'statistici_zile'] as $t) {
    $db->exec('DELETE FROM ' . $t);
}
mt_srand(20261130);
$surse = [['google', 'google.ro', 38], ['direct', '', 20], ['facebook', 'facebook.com', 12], ['instagram', 'instagram.com', 9],
    ['email', 'newsletter', 7], ['tiktok', 'aplicația TikTok', 6], ['google_ads', 'google.ro', 5], ['alt_site', 'blog-exemplu.ro', 3]];
$alegeSursa = static function () use ($surse): array {
    $r = mt_rand(1, 100);
    foreach ($surse as $s) {
        $r -= $s[2];
        if ($r <= 0) {
            return $s;
        }
    }
    return $surse[0];
};
$pagini = [['/', 'acasa', 0], ['/magazin', 'magazin', 0], ['/categorie/ceaiuri', 'categorie', 0], ['/categorie/miere', 'categorie', 0],
    ['/produs/ceai-de-menta', 'produs', $idCeaiMenta], ['/produs/miere-de-manuka-mgo-400', 'produs', $idMiere],
    ['/produs/vitamina-c-500-mg', 'produs', $idVitC], ['/produs/magneziu-bisglicinat', 'produs', $idMagneziu],
    ['/blog', 'blog', 0], ['/blog/cum-alegi-un-ceai-pentru-seara', 'articol', 0], ['/blog/ghid-demo-pastrarea-mierii', 'articol', 0]];
$cautari = ['ceai', 'miere', 'vitamina c', 'magneziu', 'ceai verde', 'propolis'];
$dispozitive = [['mobil', 'Chrome', 'Android'], ['mobil', 'Safari', 'iOS'], ['desktop', 'Chrome', 'Windows'], ['desktop', 'Firefox', 'Windows'],
    ['desktop', 'Safari', 'macOS'], ['tableta', 'Safari', 'iOS']];
// Rândurile lăsate de o versiune mai veche a acestui fișier (comenzi copiate doar pentru statistici).
$db->exec("DELETE FROM orders WHERE order_number LIKE 'STDEMO%'");
$ev = $db->prepare('INSERT INTO statistici_evenimente (creat_la, vizitator, ip_cheie, tip, cale, tip_pagina, produs_id, sursa, detaliu,
    dispozitiv, browser, os, durata, cautare, rezultate, utm_sursa, utm_mediu, utm_campanie) VALUES
    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$eveniment = static function (int $cand, string $viz, int $tip, array $pagina, array $sursa, array $disp, array $extra = []) use ($ev): void {
    $ev->bindValue(1, date('Y-m-d H:i:s', $cand));
    $ev->bindValue(2, $viz, PDO::PARAM_LOB);
    $ev->bindValue(3, substr($viz, 0, 8), PDO::PARAM_LOB);
    $ev->bindValue(4, $tip, PDO::PARAM_INT);
    $ev->bindValue(5, $pagina[0]);
    $ev->bindValue(6, $pagina[1]);
    $ev->bindValue(7, $pagina[2] > 0 ? $pagina[2] : null, $pagina[2] > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $ev->bindValue(8, $sursa[0]);
    $ev->bindValue(9, $sursa[1]);
    $ev->bindValue(10, $disp[0]);
    $ev->bindValue(11, $disp[1]);
    $ev->bindValue(12, $disp[2]);
    $ev->bindValue(13, (int) ($extra['durata'] ?? 0), PDO::PARAM_INT);
    $ev->bindValue(14, (string) ($extra['cautare'] ?? ''));
    $ev->bindValue(15, (int) ($extra['rezultate'] ?? 0), PDO::PARAM_INT);
    $ev->bindValue(16, (string) ($extra['utm_sursa'] ?? ''));
    $ev->bindValue(17, (string) ($extra['utm_mediu'] ?? ''));
    $ev->bindValue(18, (string) ($extra['utm_campanie'] ?? ''));
    $ev->execute();
};
$nrEvenimente = 0;
$nrComenziStat = 0;
for ($z = 29; $z >= 0; $z--) {
    $ziua = strtotime(date('Y-m-d', $acum - $z * 86400) . ' 00:00:00');
    $vizitatori = 45 + mt_rand(0, 25) + (int) round(15 * sin($z / 3)) + ((int) date('N', $ziua) >= 6 ? 12 : 0);
    for ($v = 0; $v < $vizitatori; $v++) {
        $viz = random_bytes(16);
        $sursa = $alegeSursa();
        $disp = $dispozitive[mt_rand(0, count($dispozitive) - 1)];
        $ora = mt_rand(7, 22);
        $start = $ziua + $ora * 3600 + mt_rand(0, 3500);
        if ($z === 0 && $start > $acum - 600) {
            $start = $acum - mt_rand(700, 6 * 3600);
        }
        $utm = $sursa[0] === 'email' ? ['utm_sursa' => 'newsletter', 'utm_mediu' => 'email', 'utm_campanie' => 'noutati-demo'] : [];
        $intrare = mt_rand(1, 100) <= 45 ? $pagini[0] : $pagini[mt_rand(1, count($pagini) - 1)];
        $eveniment($start, $viz, 1, $intrare, $sursa, $disp, $utm);
        $t = $start;
        $nrPagini = mt_rand(1, 100) <= 35 ? 1 : mt_rand(2, 6);
        for ($p = 1; $p < $nrPagini; $p++) {
            $t += mt_rand(15, 120);
            $eveniment($t, $viz, 1, $pagini[mt_rand(1, count($pagini) - 1)], ['intern', ''], $disp);
            $nrEvenimente++;
        }
        if (mt_rand(1, 100) <= 18) {
            $termen = $cautari[mt_rand(0, count($cautari) - 1)];
            $eveniment($t + 5, $viz, 6, ['/cautare', 'cautare', 0], ['intern', ''], $disp, ['cautare' => $termen, 'rezultate' => mt_rand(0, 6) === 0 ? 0 : mt_rand(1, 8)]);
            $nrEvenimente++;
        }
        if ($nrPagini >= 3 && mt_rand(1, 100) <= 30) {
            $prod = $pagini[mt_rand(4, 7)];
            $eveniment($t + 10, $viz, 3, ['/cos', 'cos', $prod[2]], ['intern', ''], $disp);
            $nrEvenimente++;
            if (mt_rand(1, 100) <= 45) {
                $eveniment($t + 60, $viz, 4, ['/checkout', 'checkout', 0], ['intern', ''], $disp);
                $nrEvenimente++;
            }
        }
        $eveniment($t + mt_rand(20, 200), $viz, 2, $intrare, ['intern', ''], $disp, ['durata' => mt_rand(8, 420)]);
        $nrEvenimente += 2;
    }
}
// Comenzile demo din ultimele 30 de zile: fiecare primește vizita din care a venit (nicio comandă nouă în listă).
$comenziDemo = $db->prepare("SELECT id, created_at FROM orders WHERE deleted_at IS NULL AND created_at >= ? AND created_at <= ?
    AND status NOT IN ('cancelled', 'failed')");
$comenziDemo->execute([$data($acum - 29 * 86400), $data($acum - 900)]);
$cuVizitator = $db->prepare('UPDATE orders SET statistici_vizitator = ? WHERE id = ?');
foreach ($comenziDemo->fetchAll(PDO::FETCH_ASSOC) as $c) {
    $viz = random_bytes(16);
    $t = (int) strtotime((string) $c['created_at']);
    $disp = $dispozitive[mt_rand(0, count($dispozitive) - 1)];
    $prod = $pagini[mt_rand(4, 7)];
    $eveniment($t - 900, $viz, 1, $pagini[0], $alegeSursa(), $disp);
    $eveniment($t - 700, $viz, 1, $prod, ['intern', ''], $disp);
    $eveniment($t - 500, $viz, 3, ['/cos', 'cos', $prod[2]], ['intern', ''], $disp);
    $eveniment($t - 240, $viz, 4, ['/checkout', 'checkout', 0], ['intern', ''], $disp);
    $eveniment($t, $viz, 5, ['/checkout', 'comanda', 0], ['intern', ''], $disp);
    $cuVizitator->bindValue(1, $viz, PDO::PARAM_LOB);
    $cuVizitator->bindValue(2, (int) $c['id'], PDO::PARAM_INT);
    $cuVizitator->execute();
    $nrEvenimente += 5;
    $nrComenziStat++;
}
// Câțiva vizitatori chiar acum, pentru „Acum pe site”.
for ($v = 0; $v < 7; $v++) {
    $viz = random_bytes(16);
    $eveniment($acum - mt_rand(20, 240), $viz, 1, $pagini[mt_rand(0, count($pagini) - 1)], $alegeSursa(), $dispozitive[mt_rand(0, 5)]);
    $nrEvenimente++;
}
for ($z = 29; $z >= 0; $z--) {
    StatisticiAgregare::agregaZiua($db, date('Y-m-d', $acum - $z * 86400), $acum);
}
$scrie('statistici: ' . $nrEvenimente . ' evenimente în 30 de zile, ' . $nrComenziStat . ' comenzi demo atribuite surselor, agregate');

// ── Automatizările newsletterului: trei fluxuri din șabloanele adminului ──────────────────────────────────────────────────
$setariSite = Settings::all($db);
foreach (['bun_venit' => 'activa', 'cos_abandonat' => 'activa', 'multumire' => 'ciorna'] as $cheie => $stare) {
    $sablon = Sabloane::sablon($cheie, $db, $setariSite);
    if ($sablon === null) {
        continue;
    }
    foreach ($db->query('SELECT id FROM automatizari WHERE sablon = ' . $db->quote($cheie))->fetchAll(PDO::FETCH_COLUMN) as $idVechi) {
        foreach (['automatizari_jurnal', 'automatizari_trimiteri', 'automatizari_rulari', 'automatizari_emailuri', 'automatizari_pasi'] as $t) {
            $db->prepare('DELETE FROM ' . $t . ' WHERE automatizare_id = ?')->execute([(int) $idVechi]);
        }
        $db->prepare('DELETE FROM automatizari WHERE id = ?')->execute([(int) $idVechi]);
    }
    $id = Flux::creeaza($db, $sablon['nume'], $sablon['declansator'], $sablon['setari'], $sablon['pasi'], $cheie, $sablon['emailuri']);
    if ($stare === 'activa') {
        $db->prepare("UPDATE automatizari SET stare = 'activa', pornita_la = ? WHERE id = ?")->execute([$data($acum - 21 * 86400), $id]);
    }
}
// Câțiva abonați (inventați) trecuți prin cele două fluxuri active: unii au terminat, alții sunt încă pe drum.
$abonati = $db->query("SELECT id, email FROM newsletter_subscribers WHERE email LIKE '%@exemplu.ro' ORDER BY id LIMIT 24")->fetchAll(PDO::FETCH_ASSOC);
foreach (['bun_venit' => [0, 14, 4], 'cos_abandonat' => [14, 8, 2]] as $cheie => [$dela, $cati, $peDrum]) {
    $idAuto = (int) $unu('SELECT id FROM automatizari WHERE sablon = ? ORDER BY id DESC LIMIT 1', [$cheie]);
    foreach (array_slice($abonati, $dela, $cati) as $i => $ab) {
        $intrata = $acum - (2 + $i) * 86400 - 3600 * $i;
        $activa = $i < $peDrum;
        $rand('automatizari_rulari', ['automatizare_id' => $idAuto, 'cheie_unica' => hash('sha256', $cheie . '|' . $ab['email']),
            'email' => $ab['email'], 'abonat_id' => (int) $ab['id'], 'stare' => $activa ? 'activa' : 'terminata', 'pas_curent' => $activa ? 'p2' : null,
            'pas_inceput_la' => $data($intrata), 'urmatoarea_la' => $data($activa ? $acum + 2 * 86400 : $intrata + 3 * 86400), 'incercari' => 0,
            'motiv_iesire' => $activa ? null : 'final', 'intrata_la' => $data($intrata), 'terminata_la' => $activa ? null : $data($intrata + 3 * 86400)]);
    }
}
$scrie('automatizări: „Bun venit” și „Coș abandonat” active (cu abonați trecuți prin ele), „Mulțumire după prima comandă” ciornă');

// ── Newsletter: încă două campanii trimise și deschiderile / clicurile lor ───────────────────────────────────────────────
$trimisa = $db->query("SELECT * FROM newsletter_campaigns WHERE status = 'sent' AND name NOT LIKE '% (demo)' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
foreach ($db->query("SELECT id FROM newsletter_campaigns WHERE name LIKE '% (demo)'")->fetchAll(PDO::FETCH_COLUMN) as $idVechi) {
    foreach (['newsletter_campaign_opens', 'newsletter_campaign_clicks', 'newsletter_campaign_sends'] as $t) {
        $db->prepare('DELETE FROM ' . $t . ' WHERE campaign_id = ?')->execute([(int) $idVechi]);
    }
    $db->prepare('DELETE FROM newsletter_campaigns WHERE id = ?')->execute([(int) $idVechi]);
}
if (is_array($trimisa)) {
    $campanii = [(int) $trimisa['id']];
    foreach ([['Rețete de toamnă (demo)', 'Trei rețete cu miere pentru serile reci', 26], ['Oferta lunii (demo)', 'Ceaiurile lunii, cu 15% mai ieftine', 12]]
        as [$nume, $subiect, $zile]) {
        $copie = $trimisa;
        unset($copie['id']);
        $copie['name'] = $nume;
        $copie['subject'] = $subiect;
        $copie['sent_at'] = $data($acum - $zile * 86400);
        $copie['created_at'] = $data($acum - ($zile + 1) * 86400);
        $campanii[] = $rand('newsletter_campaigns', $copie);
    }
    // Trimiterile fiecărei campanii, către abonații activi (datele demo au doar totalul, fără rânduri).
    $activi = $db->query("SELECT id, email FROM newsletter_subscribers WHERE status = 'active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($campanii as $k => $idCampanie) {
        $db->prepare('DELETE FROM newsletter_campaign_sends WHERE campaign_id = ?')->execute([$idCampanie]);
        $trimisLa = (string) $unu('SELECT sent_at FROM newsletter_campaigns WHERE id = ?', [$idCampanie]);
        foreach ($activi as $ab) {
            $rand('newsletter_campaign_sends', ['campaign_id' => $idCampanie, 'subscriber_id' => (int) $ab['id'], 'email' => (string) $ab['email'],
                'status' => 'sent', 'sent_at' => $trimisLa !== '' ? $trimisLa : $data($acum - 5 * 86400), 'attempts' => 1]);
        }
        $db->prepare('UPDATE newsletter_campaigns SET total_recipients = ?, total_sent = ? WHERE id = ?')->execute([count($activi), count($activi), $idCampanie]);
        $db->prepare('DELETE FROM newsletter_campaign_opens WHERE campaign_id = ?')->execute([$idCampanie]);
        $db->prepare('DELETE FROM newsletter_campaign_clicks WHERE campaign_id = ?')->execute([$idCampanie]);
        $s = $db->prepare("SELECT id, subscriber_id, email, sent_at FROM newsletter_campaign_sends WHERE campaign_id = ? AND status = 'sent' ORDER BY id");
        $s->execute([$idCampanie]);
        $deschideri = 0;
        $clicuri = 0;
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $j => $t) {
            $trimisLa = (int) strtotime((string) ($t['sent_at'] ?: $data($acum - 5 * 86400)));
            $deschis = ($j * 7 + $k * 3) % 10 < 6;
            $apasat = $deschis && ($j + $k) % 4 === 0;
            $db->prepare('UPDATE newsletter_campaign_sends SET opened_at = ?, open_count = ?, clicked_at = ?, click_count = ? WHERE id = ?')->execute([
                $deschis ? $data($trimisLa + 3600 * (1 + $j % 9)) : null, $deschis ? 1 + $j % 3 : 0,
                $apasat ? $data($trimisLa + 3600 * (2 + $j % 9)) : null, $apasat ? 1 : 0, (int) $t['id']]);
            if ($deschis) {
                $rand('newsletter_campaign_opens', ['campaign_id' => $idCampanie, 'send_id' => (int) $t['id'], 'opened_at' => $data($trimisLa + 3600 * (1 + $j % 9)), 'ip' => '127.0.0.1']);
                $deschideri++;
            }
            if ($apasat) {
                $rand('newsletter_campaign_clicks', ['campaign_id' => $idCampanie, 'subscriber_id' => $t['subscriber_id'], 'email' => (string) $t['email'],
                    'url' => '/magazin', 'clicked_at' => $data($trimisLa + 3600 * (2 + $j % 9)), 'ip' => '127.0.0.1']);
                $clicuri++;
            }
        }
        $db->prepare('UPDATE newsletter_campaigns SET total_opens = ?, total_clicks = ? WHERE id = ?')->execute([$deschideri, $clicuri, $idCampanie]);
    }
    $scrie('newsletter: 3 campanii trimise, cu deschideri și clicuri');
}

// ── Donații ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
$db->exec("DELETE FROM donations WHERE reference LIKE 'DEMO-%'");
$donatori = [['Ana Popescu', 'ana.popescu@exemplu.ro', 10000, 'once', 'Ateliere gratuite', 'paid', 2],
    ['Mihai Ionescu', 'mihai.ionescu@exemplu.ro', 5000, 'monthly', 'Unde e nevoie mai mult', 'paid', 4],
    ['Elena Dumitrescu', 'elena.dumitrescu@exemplu.ro', 25000, 'once', 'Materiale pentru cursanți', 'paid', 6],
    ['Andrei Stan', 'andrei.stan@exemplu.ro', 2500, 'monthly', 'Unde e nevoie mai mult', 'paid', 9],
    ['Ioana Marin', 'ioana.marin@exemplu.ro', 5000, 'once', 'Ateliere gratuite', 'pending', 11],
    ['Radu Georgescu', 'radu.georgescu@exemplu.ro', 10000, 'monthly', 'Ateliere gratuite', 'paid', 15],
    ['Maria Constantin', 'maria.constantin@exemplu.ro', 50000, 'once', 'Unde e nevoie mai mult', 'paid', 19],
    ['Victor Neagu', 'victor.neagu@exemplu.ro', 2500, 'once', 'Materiale pentru cursanți', 'failed', 23],
    ['Cristina Matei', 'cristina.matei@exemplu.ro', 10000, 'once', 'Ateliere gratuite', 'paid', 27]];
foreach ($donatori as $i => [$nume, $email, $suma, $frecventa, $destinatie, $stare, $zile]) {
    $creata = $acum - $zile * 86400 - 3600 * ($i + 2);
    $rand('donations', ['reference' => 'DEMO-' . str_pad((string) ($i + 1), 6, '0', STR_PAD_LEFT), 'donor_name' => $nume, 'donor_email' => $email,
        'amount_cents' => $suma, 'fee_cents' => 0, 'currency' => 'ron', 'frequency' => $frecventa, 'designation' => $destinatie,
        'cover_fees' => 0, 'newsletter_optin' => $i % 2, 'consent' => 1, 'status' => $stare, 'created_at' => $data($creata),
        'paid_at' => $stare === 'paid' ? $data($creata + 60) : null]);
}
$scrie('donații: ' . count($donatori));

// ── Membri: două tipuri de cont, cereri în fiecare stare ──────────────────────────────────────────────────────────────────
foreach (['nutritionist-demo', 'voluntar-demo'] as $slug) {
    $idVechi = (int) $unu('SELECT id FROM professions WHERE slug = ?', [$slug]);
    if ($idVechi > 0) {
        $db->prepare('DELETE FROM profession_fields WHERE profession_id = ?')->execute([$idVechi]);
        $db->prepare('DELETE FROM account_activations WHERE profession_id = ?')->execute([$idVechi]);
        $db->prepare('DELETE FROM account_verifications WHERE profession_id = ?')->execute([$idVechi]);
        $db->prepare('UPDATE users SET profession_id = NULL, account_status = \'none\', account_active_until = NULL, member_code = NULL
            WHERE profession_id = ?')->execute([$idVechi]);
        $db->prepare('DELETE FROM professions WHERE id = ?')->execute([$idVechi]);
    }
}
$idNutritionist = $rand('professions', ['name' => 'Nutriționist', 'slug' => 'nutritionist-demo', 'description' => 'Specialiști în nutriție (categorie inventată).',
    'activation_price' => 120.00, 'activation_months' => 12, 'is_active' => 1, 'sort_order' => 1]);
$idVoluntar = $rand('professions', ['name' => 'Voluntar', 'slug' => 'voluntar-demo', 'description' => 'Voluntarii atelierelor (categorie inventată).',
    'activation_price' => 30.00, 'activation_months' => 12, 'is_active' => 1, 'sort_order' => 2]);
$rand('profession_fields', ['profession_id' => $idNutritionist, 'field_key' => 'specialitate', 'label' => 'Specialitate', 'field_type' => 'select',
    'options_json' => '["Nutriție clinică","Nutriție sportivă"]', 'is_required' => 1, 'is_active' => 1, 'sort_order' => 1]);
$rand('profession_fields', ['profession_id' => $idNutritionist, 'field_key' => 'cod_atestat', 'label' => 'Cod atestat', 'field_type' => 'text',
    'help_text' => 'Codul din atestat', 'is_required' => 1, 'is_active' => 1, 'sort_order' => 2]);
$rand('profession_fields', ['profession_id' => $idVoluntar, 'field_key' => 'oras', 'label' => 'Orașul', 'field_type' => 'text',
    'is_required' => 0, 'is_active' => 1, 'sort_order' => 1]);
$membri = [['ana.test@exemplu.ro', $idNutritionist, 'Nutriționist', 'pending', null, 1],
    ['daria.model@exemplu.ro', $idNutritionist, 'Nutriționist', 'approved', $acum + 280 * 86400, 3],
    ['paul.exemplu@exemplu.ro', $idVoluntar, 'Voluntar', 'approved', $acum + 150 * 86400, 5],
    ['sorin.test@exemplu.ro', $idNutritionist, 'Nutriționist', 'pending', null, 2],
    ['bianca.proba@exemplu.ro', $idVoluntar, 'Voluntar', 'approved', null, 7],
    ['tudor.model@exemplu.ro', $idNutritionist, 'Nutriționist', 'rejected', null, 9]];
$raspuns = (string) json_encode(['specialitate' => ['label' => 'Specialitate', 'type' => 'select', 'value' => 'Nutriție clinică'],
    'cod_atestat' => ['label' => 'Cod atestat', 'type' => 'text', 'value' => 'DEMO-0001']], JSON_UNESCAPED_UNICODE);
foreach ($membri as [$email, $idProf, $numeProf, $stare, $panaLa, $zile]) {
    $idUser = (int) $unu('SELECT id FROM users WHERE email = ?', [$email]);
    if ($idUser <= 0) {
        continue;
    }
    $db->prepare('UPDATE users SET profession_id = ?, account_status = ?, account_active_until = ?, member_code = ? WHERE id = ?')
        ->execute([$idProf, $stare, $panaLa !== null ? $data($panaLa) : null, 'DEMO-' . str_pad((string) $idUser, 5, '0', STR_PAD_LEFT), $idUser]);
    $creata = $acum - $zile * 86400;
    $rand('account_verifications', ['user_id' => $idUser, 'profession_id' => $idProf, 'profession_name' => $numeProf, 'status' => $stare,
        'answers_json' => $idProf === $idNutritionist ? $raspuns : '{}', 'gdpr_accepted' => 1, 'gdpr_accepted_at' => $data($creata),
        'confirmed_at' => $data($creata + 300), 'review_note' => $stare === 'rejected' ? 'Atestatul nu se citește (demo).' : null,
        'reviewed_at' => $stare === 'pending' ? null : $data($creata + 7200), 'created_at' => $data($creata)]);
    if ($panaLa !== null) {
        $pret = $idProf === $idNutritionist ? 120.00 : 30.00;
        $rand('account_activations', ['user_id' => $idUser, 'profession_id' => $idProf, 'profession_name' => $numeProf, 'amount' => $pret,
            'currency' => 'ron', 'status' => 'paid', 'months' => 12, 'stripe_session_id' => 'cs_demo_' . $idUser,
            'period_start' => $data($creata + 7300), 'period_end' => $data($panaLa), 'paid_at' => $data($creata + 7300)]);
    }
}
$db->exec("DELETE FROM pages WHERE slug = 'resurse-membri-demo'");
$rand('pages', ['title' => 'Resurse pentru membri', 'slug' => 'resurse-membri-demo', 'is_published' => 1, 'requires_active_account' => 1,
    'html_content' => '<section style="max-width:760px;margin:0 auto;padding:32px 16px"><h1>Resurse pentru membri</h1>'
        . '<p>Pagină văzută doar de membrii activi (conținut inventat).</p><ul><li>Ghidul atelierelor demo (PDF)</li>'
        . '<li>Calendarul întâlnirilor</li><li>Modele de fișe pentru cursanți</li></ul></section>', 'css_content' => '', 'js_content' => '']);
$scrie('membri: 2 tipuri de cont, ' . count($membri) . ' cereri (în așteptare, aprobate, respinsă), o pagină doar pentru membri');

// ── Analiza prețurilor concurenței ──────────────────────────────────────────────────────────────────────────────────────
$db->exec("DELETE cp FROM competition_prices cp JOIN competition_partners p ON p.id = cp.partner_id WHERE p.name LIKE '% (demo)'");
$db->exec("DELETE FROM competition_partners WHERE name LIKE '% (demo)'");
$parteneri = [];
foreach ([['Magazin Verde (demo)', 'magazin-verde.exemplu.ro', 0], ['Natura Plus (demo)', 'natura-plus.exemplu.ro', 1], ['Bio Market (demo)', 'bio-market.exemplu.ro', 0]]
    as $i => [$nume, $site, $campanie]) {
    $parteneri[] = $rand('competition_partners', ['name' => $nume, 'website' => $site, 'has_campaign' => $campanie,
        'campaign_start' => $campanie ? date('Y-m-d', $acum - 3 * 86400) : null, 'campaign_end' => $campanie ? date('Y-m-d', $acum + 10 * 86400) : null,
        'is_active' => 1, 'sort_order' => $i + 1]);
}
$deComparat = $db->query('SELECT id, price, sale_price FROM products WHERE deleted_at IS NULL AND is_active = 1 ORDER BY id LIMIT 14')->fetchAll(PDO::FETCH_ASSOC);
foreach ($deComparat as $j => $p) {
    $al = (float) ($p['sale_price'] !== null && (float) $p['sale_price'] > 0 ? $p['sale_price'] : $p['price']);
    foreach ($parteneri as $i => $idPartener) {
        if (($j + $i) % 7 === 6) {
            continue;
        }
        $factor = [0.92, 1.05, 0.98, 1.12, 0.95, 1.0, 1.08][($j * 3 + $i * 2) % 7];
        $rand('competition_prices', ['partner_id' => $idPartener, 'product_id' => (int) $p['id'], 'price' => round($al * $factor, 2),
            'campaign_active' => $i === 1 && $j % 3 === 0 ? 1 : 0, 'campaign_price' => $i === 1 && $j % 3 === 0 ? round($al * $factor * 0.85, 2) : null,
            'out_of_stock' => ($j + $i) % 9 === 4 ? 1 : 0]);
    }
}
$scrie('concurență: 3 parteneri, prețuri la ' . count($deComparat) . ' produse');

// ── Acorduri GDPR semnate ───────────────────────────────────────────────────────────────────────────────────────────────
$db->exec("DELETE FROM gdpr_agreements WHERE email LIKE '%@exemplu.ro'");
$semnatura = static function (string $nume): string {
    $im = imagecreatetruecolor(360, 120);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    $cerneala = imagecolorallocate($im, 30, 58, 138);
    imagesetthickness($im, 3);
    $x0 = 20;
    $y0 = 70;
    $seed = crc32($nume);
    for ($i = 0; $i < 28; $i++) {
        $x1 = $x0 + 11;
        $y1 = 60 + (int) (28 * sin(($i + $seed % 7) / 1.7)) + (($seed >> ($i % 16)) & 7);
        imageline($im, $x0, $y0, $x1, $y1, $cerneala);
        $x0 = $x1;
        $y0 = $y1;
    }
    ob_start();
    imagepng($im);
    return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
};
$medici = [['Ana', 'Popescu', 'Medic primar', 'Medicină de familie', 'Cabinet Demo Sănătate', 3],
    ['Mihai', 'Ionescu', 'Medic specialist', 'Pediatrie', 'Clinica Exemplu', 5],
    ['Elena', 'Dumitrescu', 'Medic rezident', 'Dermatologie', 'Spitalul Demo', 8],
    ['Andrei', 'Stan', 'Medic primar', 'Gastroenterologie', 'Policlinica Exemplu', 12],
    ['Ioana', 'Marin', 'Medic specialist', 'Nutriție', 'Cabinet Demo Nutriție', 17],
    ['Radu', 'Georgescu', 'Medic primar', 'Cardiologie', 'Centrul Medical Demo', 24]];
foreach ($medici as $i => [$prenume, $nume, $tip, $specializare, $institutie, $zile]) {
    $creat = $acum - $zile * 86400 - 3600 * ($i + 1);
    $email = strtolower($prenume . '.' . $nume) . '@exemplu.ro';
    $rand('gdpr_agreements', ['subiect_nume_complet' => $prenume . ' ' . $nume, 'ci_serie' => 'XX', 'ci_numar' => str_pad((string) ($i + 1), 6, '0', STR_PAD_LEFT),
        'ci_emitent' => 'SPCLEP Demo', 'ci_data_eliberare' => date('Y-m-d', $creat - 900 * 86400), 'nume' => $nume, 'prenume' => $prenume,
        'cnp' => '0000000000' . str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT), 'cuim' => 'DEMO' . (1000 + $i), 'telefon' => '0700 000 ' . (200 + $i),
        'email' => $email, 'adresa_corespondenta' => 'Strada Exemplului ' . ($i + 2) . ', București', 'institutie_medicala' => $institutie,
        'institutie_activitate' => $institutie, 'institutie_adresa' => 'Bulevardul Demo ' . ($i + 10) . ', București',
        'institutie_activitate_adresa' => 'Bulevardul Demo ' . ($i + 10) . ', București', 'tip_medic' => $tip, 'specializare' => $specializare,
        'data_semnare' => date('Y-m-d', $creat), 'nume_semnatura' => $prenume . ' ' . $nume, 'signature_data_url' => $semnatura($prenume . $nume),
        'source_url' => '/acorduri-gdpr', 'ip_address' => '127.0.0.1', 'user_agent' => 'Browser demo', 'created_at' => $data($creat)]);
}
$scrie('acorduri GDPR: ' . count($medici));

// ── Pachete de produse: „Set cadou ceaiuri” făcut din trei ceaiuri, cu un șablon care arată conținutul ──────────────────────
$idSet = $produs('set-cadou-ceaiuri');
$db->exec("DELETE FROM product_templates WHERE slug = 'sablon-pachet-demo'");
$sablonDemo = (string) $unu("SELECT html_content FROM product_templates WHERE slug <> 'sablon-pachet-demo' ORDER BY id LIMIT 1");
$cssDemo = (string) $unu("SELECT css_content FROM product_templates WHERE slug <> 'sablon-pachet-demo' ORDER BY id LIMIT 1");
$carduri = '';
for ($n = 1; $n <= 3; $n++) {
    $carduri .= '<a class="pachet-demo__card" href="{{bundle_item_' . $n . '_url}}">{{bundle_item_' . $n . '_image}}<strong>{{bundle_item_' . $n
        . '_name}}</strong><span>{{bundle_item_' . $n . '_qty}} × · {{bundle_item_' . $n . '_desc}}</span></a>';
}
$sectiune = '<section class="pachet-demo"><h2>Ce conține pachetul ({{bundle_items_count}} produse)</h2><div class="pachet-demo__grila">' . $carduri . '</div></section>';
$htmlPachet = str_contains($sablonDemo, '<section>{{product_tabs_section}}')
    ? str_replace('<section>{{product_tabs_section}}', $sectiune . '<section>{{product_tabs_section}}', $sablonDemo) : $sablonDemo . $sectiune;
$idSablon = $rand('product_templates', ['name' => 'Pachet (demo)', 'slug' => 'sablon-pachet-demo', 'description' => 'Pagina unui pachet, cu produsele lui.',
    'html_content' => $htmlPachet, 'is_active' => 1, 'js_content' => '',
    'css_content' => $cssDemo . '.pachet-demo{padding:8px 0 24px}.pachet-demo h2{font-size:24px;margin:0 0 14px}'
        . '.pachet-demo__grila{display:grid;grid-template-columns:repeat(3,1fr);gap:16px}'
        . '.pachet-demo__card{display:flex;flex-direction:column;gap:6px;padding:12px;border:1px solid #e5e7eb;border-radius:10px;'
        . 'color:inherit;text-decoration:none;background:#fff}.pachet-demo__card img{width:100%;height:140px;object-fit:cover;border-radius:8px}'
        . '.pachet-demo__card span{color:#6b7280;font-size:14px}']);
if ($idSet > 0) {
    $db->prepare('UPDATE products SET bundle_items_json = ?, product_template_id = ? WHERE id = ?')->execute([
        (string) json_encode([['id' => $idCeaiMenta, 'qty' => '1', 'desc' => 'Pentru dimineți liniștite'],
            ['id' => $idCeaiMusetel, 'qty' => '1', 'desc' => 'Pentru seară'], ['id' => $idCeaiTei, 'qty' => '1', 'desc' => 'Pentru zilele reci']],
            JSON_UNESCAPED_UNICODE), $idSablon, $idSet]);
}
$scrie('pachete: „Set cadou ceaiuri” = 3 ceaiuri, cu șablonul „Pachet (demo)”');

// ── Recenzii: câteva păreri aprobate pe același produs, ca secțiunea recenziilor să arate ca pe un site folosit ─────────────
$db->exec("DELETE FROM product_reviews WHERE user_email LIKE '%.recenzie@exemplu.ro'");
foreach ([['Ana Popescu', 5, 'Foarte bună, o iau a treia oară. Ajunge repede și e bine ambalată.', 2],
    ['Mihai Ionescu', 5, 'Gust excelent, exact ca în descriere. Recomand!', 6],
    ['Elena Dumitrescu', 4, 'Calitate bună, aș vrea și un borcan mai mare.', 11],
    ['Andrei Stan', 5, 'Comanda a venit a doua zi. Mulțumesc!', 17]] as [$nume, $nota, $text, $zile]) {
    $rand('product_reviews', ['product_id' => $idMiere, 'user_name' => $nume, 'user_email' => strtolower(str_replace(' ', '.', $nume)) . '.recenzie@exemplu.ro',
        'rating' => $nota, 'review_text' => $text, 'is_approved' => 1, 'source' => 'site', 'created_at' => $data($acum - $zile * 86400),
        'ip_address' => '127.0.0.1', 'is_spam' => 0]);
}
$scrie('recenzii: 4 păreri aprobate pe „Miere de Manuka MGO 400+”');

// ── Cereri de ofertă: butonul „Cere ofertă” apare doar unde șablonul produsului îl cere ({{product_quote_button}}) ───────────
$db->exec("DELETE FROM product_templates WHERE slug = 'sablon-cerere-oferta-demo'");
$htmlOferta = str_contains($sablonDemo, '{{product_add_to_cart_button}}</div>')
    ? str_replace('{{product_add_to_cart_button}}</div>', '{{product_add_to_cart_button}}</div><div class="cerere-oferta-demo">{{product_quote_button}}</div>', $sablonDemo)
    : $sablonDemo . '{{product_quote_button}}';
$idSablonOferta = $rand('product_templates', ['name' => 'Produs cu cerere de ofertă (demo)', 'slug' => 'sablon-cerere-oferta-demo',
    'description' => 'Pagina produsului, cu butonul „Cere ofertă”.', 'html_content' => $htmlOferta, 'is_active' => 1, 'js_content' => '',
    'css_content' => $cssDemo . '.cerere-oferta-demo{margin-top:14px}']);
$idCurcuma = $produs('curcuma-pudra');
if ($idCurcuma > 0) {
    $db->prepare('UPDATE products SET product_template_id = ? WHERE id = ?')->execute([$idSablonOferta, $idCurcuma]);
}
$scrie('cereri de ofertă: butonul „Cere ofertă” pe „Curcuma pudră”');

// ── ERP: starea comenzilor în ERP ───────────────────────────────────────────────────────────────────────────────────────
$db->exec("UPDATE orders SET erp_status = 'sent', erp_order_id = CONCAT('DEMO-', id), erp_synced_at = created_at,
    erp_factura_numar = CONCAT('FD-', LPAD(id, 5, '0')), erp_attempts = 1, erp_last_error = NULL
    WHERE deleted_at IS NULL AND status IN ('completed', 'processing')");
$db->exec("UPDATE orders SET erp_status = 'skipped' WHERE deleted_at IS NULL AND status IN ('cancelled', 'refunded', 'failed', 'returned')");
$db->exec("UPDATE orders SET erp_status = 'pending', erp_order_id = NULL, erp_factura_numar = NULL, erp_attempts = 0
    WHERE deleted_at IS NULL AND status IN ('pending', 'on-hold', 'pending_payment')");
$idEsuata = (int) $unu("SELECT id FROM orders WHERE deleted_at IS NULL AND status = 'processing' ORDER BY id DESC LIMIT 1");
if ($idEsuata > 0) {
    $db->prepare("UPDATE orders SET erp_status = 'failed', erp_order_id = NULL, erp_factura_numar = NULL, erp_attempts = 3,
        erp_last_error = 'ERP-ul nu a răspuns la timp (demo).', erp_next_retry_at = ? WHERE id = ?")->execute([$data($acum + 3600), $idEsuata]);
}
$scrie('ERP: stările comenzilor (trimise, în așteptare, una eșuată)');

// ── Fișiere în cloud: zona falsă (tools/dev/lib/bunny-fals.php), cu foldere și fișiere inventate ─────────────────────────
$dosarZona = $dosarDev . '/capturi-pluginuri/bunny/zona';
$stergeDosar = static function (string $cale) use (&$stergeDosar): void {
    if (is_dir($cale) && !is_link($cale)) {
        foreach (scandir($cale) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                $stergeDosar($cale . '/' . $f);
            }
        }
        rmdir($cale);
    } elseif (is_file($cale) || is_link($cale)) {
        unlink($cale);
    }
};
$stergeDosar($dosarZona);
$fisiere = ['documente/Contracte/Contract furnizor demo.pdf' => 18432, 'documente/Contracte/Anexa 1 - preturi demo.xlsx' => 9120,
    'documente/Oferte/Oferta ceaiuri 2027.pdf' => 24510, 'documente/Oferte/Lista de preturi demo.xlsx' => 11200,
    'documente/Rapoarte/Raport vanzari noiembrie.xlsx' => 15400, 'documente/Rapoarte/Stoc depozit demo.csv' => 4200,
    'documente/Proceduri interne.docx' => 30120, 'documente/Prezentare firma demo.pdf' => 52100,
    'documente/Etichete produse.docx' => 12800, 'aplicatie/FirmaDemoFisiere.exe' => 4096];
foreach ($fisiere as $cale => $marime) {
    $tinta = $dosarZona . '/' . $cale;
    @mkdir(dirname($tinta), 0775, true);
    file_put_contents($tinta, str_repeat("Fișier inventat pentru poza de prezentare.\n", (int) ceil($marime / 45)));
    touch($tinta, $acum - (abs(crc32($cale)) % 40) * 86400);
}
$db->exec("DELETE FROM file_locks WHERE admin_email LIKE '%@exemplu.ro'");
$db->exec("DELETE FROM file_versions WHERE admin_email LIKE '%@exemplu.ro'");
$db->exec("DELETE FROM bunny_protected_folders WHERE created_by_email LIKE '%@exemplu.ro'");
$caleHash = static fn (string $cale): string => hash('sha256', $cale);
$rand('file_locks', ['storage' => 'bunny', 'file_path' => 'documente/Oferte/Oferta ceaiuri 2027.pdf',
    'path_hash' => $caleHash('documente/Oferte/Oferta ceaiuri 2027.pdf'), 'admin_id' => 2, 'admin_email' => 'magazin@exemplu.ro',
    'note' => 'Actualizez prețurile', 'origin' => 'app', 'locked_at' => $data($acum - 2400), 'expires_at' => $data($acum + 20 * 3600)]);
foreach ([3, 9, 16] as $zile) {
    $rand('file_versions', ['storage' => 'bunny', 'file_path' => 'documente/Proceduri interne.docx', 'path_hash' => $caleHash('documente/Proceduri interne.docx'),
        'version_path' => '_versiuni/Proceduri interne.' . date('Ymd-His', $acum - $zile * 86400) . '.docx', 'size_bytes' => 29000 + $zile * 40,
        'admin_id' => 1, 'admin_email' => 'admin@exemplu.ro', 'created_at' => $data($acum - $zile * 86400)]);
}
$rand('bunny_protected_folders', ['folder_path' => 'documente/Contracte', 'path_hash' => $caleHash('documente/Contracte'),
    'password_hash' => password_hash('parola-demo-' . bin2hex(random_bytes(4)), PASSWORD_DEFAULT), 'hint' => 'Doar pentru contabilitate',
    'created_by' => 1, 'created_by_email' => 'admin@exemplu.ro']);
$db->exec("DELETE FROM admin_app_tokens WHERE name LIKE '% (demo)'");
foreach ([['Laptop birou (demo)', 1, 2], ['Calculator depozit (demo)', 2, 30]] as [$numeT, $adminT, $ore]) {
    $rand('admin_app_tokens', ['admin_id' => $adminT, 'name' => $numeT, 'token_hash' => hash('sha256', random_bytes(24)),
        'last_used_at' => $data($acum - $ore * 3600), 'last_used_ip' => '127.0.0.1', 'created_at' => $data($acum - 40 * 86400)]);
}
$scrie('fișiere în cloud: ' . count($fisiere) . ' fișiere în zona falsă (' . $dosarZona . '), un folder cu parolă, un fișier blocat, 3 versiuni, '
    . '2 dispozitive; serverul de dezvoltare are nevoie de CMS_DEV_BUNNY_URL=http://127.0.0.1:' . ($port + 62));

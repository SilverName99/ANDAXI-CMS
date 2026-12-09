<?php

declare(strict_types=1);

/**
 * Pluginul `fisiere_cloud` (din Biovitality; docs/PLUGINURI.md, „Fișiere în cloud”) față de codul Biovitality însuși, la
 * „ultimul commit revizuit” din docs/de-portat.md: aplicația Windows instalată pe calculatoarele firmei (desktop/BiovitalityFiles
 * din repo-ul Biovitality) trebuie să meargă neschimbată pe codul comun.
 *
 *   tools/dev/php.sh tools/dev/test-fisiere-cloud.php
 *
 * Două baze cu structura codului Biovitality (tools/dev/migrari/vechi/bv.sql) și aceleași rânduri inventate (rândurile demo ale
 * bazei de dezvoltare, plus ce are un site cu pluginul: chei de aplicație, un folder cu parolă, o deblocare, un lacăt, o versiune,
 * setările bunny_*). Pe a doua rulează migrările codului comun cu `--site=biovitality`, ca la adoptare; pe fiecare, câte o zonă
 * bunny.net falsă (tools/dev/lib/bunny-fals.php) cu aceleași fișiere. Apoi:
 *
 * A  adoptarea: cele cinci tabele (admin_app_tokens, file_locks, file_versions, bunny_protected_folders, bunny_folder_unlocks) au
 *    după migrări exact structura (SHOW CREATE TABLE) și rândurile de dinainte, setările bunny_* la fel; migrarea fisiere_cloud/0059
 *    e „detectata” (nimic schimbat); nucleu/0020 face contul „Cloud user” Administrator General, iar
 *    scripts/restaureaza-roluri-cloud.php îl pune la loc din copia de dinainte (mysqldump | gzip, ca deploy/adopta.php,
 *    și una cu INSERT-uri rând cu rând): simularea, --aplica, conturile schimbate de mână și cele șterse, cheile de după adoptare,
 *    a doua rulare, fără hash-uri de parolă în ieșire;
 * B  contractul API-ului aplicației: aceeași listă de cereri (fiecare adresă /api/desktop/*, cu antetele aplicației, Bearer și
 *    X-App-Token, JSON și multipart, ca ApiClient.cs) pe codul Biovitality și pe codul comun, una după alta: același cod de stare,
 *    același Content-Type, același corp (JSON-ul octet cu octet, după ce datele și momentele sunt înlocuite cu un semn; la descărcare
 *    conținutul și antetele Content-Disposition, Content-Length, X-File-Checksum), iar la final aceleași fișiere în zonă și aceleași
 *    rânduri în tabele (fără momente; pauza după greșeli e acum pe administrator, nu pe cheie). Singura cerere cu alt răspuns e
 *    declarată (ștergerea unui folder cu un subfolder cu parolă închis: 409 → 423). Fiecare cod de stare al controllerului apare cel puțin o dată (200, 401, 403, 409, 413 nu: 64 MB,
 *    422, 423, 502, 503);
 * C  doar pe codul comun: cu pluginul oprit, /api/desktop/* răspunde cu JSON-ul 404 al gărzii, cu `error` (aplicația îl arată);
 *    garda căilor (`..`); adminul web: paginile, formularele fără jetonul CSRF refuzate (nimic făcut), cu el aceleași efecte ca pe
 *    codul Biovitality, rolul „Cloud user” doar la fișiere (nu Administrator General), parola de folder cu limita de încercări;
 * D  revizia de securitate (doar pe codul comun): copiile din `_versiuni` păzite ca originalul și ascunse (aplicația și browserul),
 *    căile cu alte litere mari, ștergerea unui folder cu un subfolder închis, nimic scris în `_versiuni`, frâna pe administrator
 *    (două chei; zece cereri deodată), parolele care nu se pot citi (503 / „Nu pot verifica”), parola unui subfolder doar cu cel de
 *    deasupra deschis și doar pe foldere, scoaterea parolei prin aceeași frână, Galeria cale cu cale, fără adrese CDN într-un
 *    folder cu parolă, confirm() cu JSON, limita de 64 MB și cererea peste post_max_size, zonele detectate fără parolă în pagină,
 *    plafonul de 10 chei și cheile celorlalți la Administratorul General; redenumirea unui folder cu un subfolder închis (refuzată),
 *    protecțiile mutate literă cu literă, numărătoarea greșelilor păstrată peste o redenumire.
 *
 * Își face și își șterge bazele cms_fc_vechi, cms_fc_nou (cu `_<CMS_DEV_PORT>` la un port altul decât 8701) și dosarul $CMS_DEV_DIR/fisiere-cloud. Baza de dezvoltare trebuie să fie
 * făcută de tools/dev/instaleaza.sh (o citește, n-o schimbă). Raportul: $CMS_DEV_DIR/test-fisiere-cloud-raport.txt; cod de ieșire 0
 * doar dacă totul a trecut. Toate datele sunt inventate.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = dirname(__DIR__, 2);
$dosarDev = rtrim((string) (getenv('CMS_DEV_DIR') ?: $radacina . '/storage/logs/dev'), '/');
$fisierRaport = $dosarDev . '/test-fisiere-cloud-raport.txt';
@file_put_contents($fisierRaport, '');
$trecute = 0;
$esuate = 0;
$scrie = static function (string $linie) use ($fisierRaport): void {
    echo $linie, "\n";
    file_put_contents($fisierRaport, $linie . "\n", FILE_APPEND);
};
$verifica = static function (string $eticheta, bool $ok, string $detalii = '') use (&$trecute, &$esuate, $scrie): void {
    if ($ok) {
        $trecute++;
        $scrie('  OK    ' . $eticheta);
    } else {
        $esuate++;
        $scrie('  EȘEC  ' . $eticheta . ($detalii !== '' ? ': ' . mb_substr($detalii, 0, 3000) : ''));
    }
};
$scrie('Test fisiere_cloud (aplicația de desktop și adminul) — ' . date('Y-m-d H:i:s') . ', PHP ' . PHP_VERSION);

$sock = (string) (getenv('CMS_DEV_SOCK') ?: '/tmp/claude-0/maria/sock');
$bazaDev = (string) getenv('DB_DATABASE');
// Cu alt CMS_DEV_PORT decât cel implicit (o a doua copie de lucru pe aceeași bază de date), bazele poartă portul, ca două rulări
// deodată să nu-și șteargă una alteia bazele.
$sufixBaze = (int) (getenv('CMS_DEV_PORT') ?: 8701) === 8701 ? '' : '_' . (int) getenv('CMS_DEV_PORT');
$baze = ['vechi' => 'cms_fc_vechi' . $sufixBaze, 'nou' => 'cms_fc_nou' . $sufixBaze];
$dosarTest = $dosarDev . '/fisiere-cloud';
// Folderul temporar al serverului codului comun (TMPDIR): fișierele temporare ale descărcărilor și arhivelor ZIP se văd aici.
$tmpNou = $dosarTest . '/tmp-nou';
$pachetCopie = $dosarTest . '/pachet';
$dosarLicenta = $dosarTest . '/licenta';
$portBaza = (int) (getenv('CMS_DEV_PORT') ?: 8701);
$porturi = ['vechi' => $portBaza + 44, 'nou' => $portBaza + 45];
$porturiBunny = ['vechi' => $portBaza + 46, 'nou' => $portBaza + 47];
$servere = [];
$zona = 'zona-test';
$cheieZona = 'parola-zonei-de-test';
$parolaAdmin = (string) getenv('ADMIN_DEFAULT_PASSWORD');

$conectare = static function (?string $db = null) use ($sock): PDO {
    return new PDO('mysql:unix_socket=' . $sock . ($db !== null ? ';dbname=' . $db : '') . ';charset=utf8mb4', (string) (getenv('CMS_DEV_DB_USER') ?: 'root'),
        (string) (getenv('CMS_DEV_DB_PAROLA') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
};
$opresteServerele = static function () use (&$servere): void {
    foreach ($servere as $pid) {
        // Doar procesele pornite aici, după pid (și copiii lor, lucrătorii lui php -S).
        exec('pkill -TERM -P ' . (int) $pid . ' 2>/dev/null; kill ' . (int) $pid . ' 2>/dev/null');
    }
    $servere = [];
};
$curata = static function () use ($conectare, $baze, $dosarTest, $dosarDev, $opresteServerele): void {
    $opresteServerele();
    try {
        $root = $conectare();
        foreach ($baze as $b) {
            $root->exec('DROP DATABASE IF EXISTS ' . $b);
        }
    } catch (Throwable) {
    }
    if (str_starts_with($dosarTest, $dosarDev . '/') && is_dir($dosarTest)) {
        exec('chmod -R u+rwX ' . escapeshellarg($dosarTest) . ' 2>/dev/null; rm -rf ' . escapeshellarg($dosarTest));
    }
};
register_shutdown_function($curata);
$curata();
mkdir($dosarTest, 0770, true);

/** O comandă cu mediul dat (proc_open, cu termen). */
$proces = static function (array $comanda, array $mediu, int $termen = 900) use ($radacina): array {
    $p = proc_open($comanda, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tevi, $radacina, $mediu);
    if (!is_resource($p)) {
        return ['cod' => -1, 'iesire' => '', 'tot' => 'nu pornește'];
    }
    $iesire = (string) stream_get_contents($tevi[1]);
    $erori = (string) stream_get_contents($tevi[2]);
    fclose($tevi[1]);
    fclose($tevi[2]);
    return ['cod' => proc_close($p), 'iesire' => $iesire, 'tot' => $iesire . $erori];
};
$ini = ['-d', 'pdo_mysql.default_socket=' . $sock, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'memory_limit=512M',
    '-d', 'allow_url_fopen=0', '-d', 'upload_max_filesize=80M', '-d', 'post_max_size=90M'];
/** Mediul unei părți: baza ei, pachetul Biovitality, licența testului, zona falsă; fără proxy (cererile spre 127.0.0.1). */
$mediu = static function (string $parte, array $inPlus = []) use ($baze, $pachetCopie, $dosarLicenta, $porturiBunny): array {
    $m = array_merge(getenv(), ['DB_DATABASE' => $baze[$parte], 'SITE_DATE_DOSAR' => $pachetCopie, 'LICENTA_DOSAR' => $dosarLicenta,
        'CMS_DEV_BUNNY_URL' => 'http://127.0.0.1:' . $porturiBunny[$parte], 'NO_PROXY' => '*', 'no_proxy' => '*'], $inPlus);
    foreach (['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'all_proxy', 'CMS_DEV_MARCAJE_PORT'] as $k) {
        unset($m[$k]);
    }
    foreach ($m as $k => $v) {
        if ($v === null) {
            unset($m[$k]);
        }
    }
    return $m;
};
$php = static fn (string $parte, string $script, array $argumente): array
    => $proces(array_merge([PHP_BINARY], $ini, [$radacina . '/' . $script], $argumente), $mediu($parte));
$coloane = static function (PDO $db, string $tabel): array {
    $s = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
    $s->execute([$tabel]);
    return array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN));
};
$tabeleFc = ['admin_app_tokens', 'file_locks', 'file_versions', 'bunny_protected_folders', 'bunny_folder_unlocks'];
/** Structura și rândurile tabelelor pluginului (cu momentele), plus setările bunny_*: ce nu are voie să schimbe adoptarea. */
$instantaneu = static function (PDO $db) use ($tabeleFc): array {
    $r = [];
    foreach ($tabeleFc as $t) {
        $creare = (string) ($db->query('SHOW CREATE TABLE `' . $t . '`')->fetch(PDO::FETCH_NUM)[1] ?? '');
        $r[$t] = ['creare' => preg_replace('/ AUTO_INCREMENT=\d+/', '', $creare), 'randuri' => $db->query('SELECT * FROM `' . $t . '` ORDER BY id')->fetchAll()];
    }
    $r['settings'] = $db->query("SELECT `key`, `value` FROM settings WHERE `key` LIKE 'bunny\\_%' ORDER BY `key`")->fetchAll(PDO::FETCH_KEY_PAIR);
    return $r;
};

// ── Codul Biovitality, scos cu git archive, cu zona falsă în locul adresei bunny.net (doar în copia testului) ──
$repoBv = (string) (getenv('CMS_DEV_REPO_BV') ?: dirname($radacina) . '/Mutare-Site-Biovitality');
$commitBv = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($radacina . '/tools/dev/de-portat.php') . ' --revizuit=biovitality'));
$codVechi = $dosarTest . '/cod-bv';
$tokenuri = [];

try {
    if (preg_match('/^cms_[a-z0-9_]+$/', $bazaDev) !== 1 || (int) $conectare($bazaDev)->query('SELECT COUNT(*) FROM admins')->fetchColumn() < 4) {
        throw new RuntimeException('baza de dezvoltare (DB_DATABASE) lipsește sau e goală: rulează întâi tools/dev/instaleaza.sh');
    }
    if ($parolaAdmin === '') {
        throw new RuntimeException('ADMIN_DEFAULT_PASSWORD lipsește (rulează testul cu tools/dev/php.sh)');
    }
    if (preg_match('/^[0-9a-f]{7,40}$/', $commitBv) !== 1 || !is_dir($repoBv)) {
        throw new RuntimeException('clona Biovitality (CMS_DEV_REPO_BV) sau commit-ul ei revizuit lipsește: ' . $repoBv . ' @ ' . $commitBv);
    }
    mkdir($codVechi, 0770, true);
    exec('git -C ' . escapeshellarg($repoBv) . ' archive ' . escapeshellarg($commitBv) . ' | tar -x -C ' . escapeshellarg($codVechi), $o, $cod);
    $fisierBunnyVechi = $codVechi . '/src/Support/BunnyStorage.php';
    $textBunny = (string) @file_get_contents($fisierBunnyVechi);
    $inlocuite = substr_count($textBunny, "'https://' . \$this->storageHost()");
    file_put_contents($fisierBunnyVechi, str_replace("'https://' . \$this->storageHost()", "(getenv('CMS_DEV_BUNNY_URL') ?: 'https://' . \$this->storageHost())",
        $textBunny));
    foreach (['storage/sessions', 'storage/cache/pages', 'storage/logs'] as $d) {
        @mkdir($codVechi . '/' . $d, 0770, true);
    }
    $scrie('');
    $scrie('Pregătirea');
    $verifica('codul Biovitality @' . $commitBv . ' scos din ' . basename($repoBv) . ', cu zona falsă în cele ' . $inlocuite . ' cereri ale BunnyStorage',
        $cod === 0 && $inlocuite === 3 && is_file($codVechi . '/src/Http/Controllers/DesktopApiController.php'));

    // Pachetul Biovitality, într-o copie, cu valori private inventate (ca tools/dev/test-calcule-bv.php).
    exec('mkdir -p ' . escapeshellarg($pachetCopie) . ' ' . escapeshellarg($dosarLicenta) . ' && cp -a ' . escapeshellarg($radacina . '/site-uri/biovitality/.')
        . ' ' . escapeshellarg($pachetCopie) . ' && rm -rf ' . escapeshellarg($pachetCopie . '/privat'));
    $inghetare = json_decode((string) file_get_contents($pachetCopie . '/setari-inghetate.json'), true);
    $textInghetare = (string) file_get_contents($pachetCopie . '/setari-inghetate.json');
    $privat = ['site' => $inghetare['site'], 'sursa' => $inghetare['sursa'], 'pentru' => hash('sha256', str_replace("\r\n", "\n", $textInghetare)), 'setari' => []];
    $cheiLipsa = [];
    foreach ((array) $inghetare['setari'] as $cheie => $intrare) {
        if (($intrare['privat'] ?? false) === true) {
            $privat['setari'][$cheie] = str_contains((string) $cheie, 'telefon') ? '0700 000 009' : 'test.' . $cheie . '@exemplu.ro';
        }
        if (($intrare['mod'] ?? '') === 'lipsa') {
            $cheiLipsa[] = (string) $cheie;
        }
    }
    mkdir($pachetCopie . '/privat', 0700, true);
    file_put_contents($pachetCopie . '/privat/setari-inghetate.json', (string) json_encode($privat));

    // ── Cele două baze: structura codului Biovitality, rândurile demo, ce are un site cu pluginul ──
    $root = $conectare();
    preg_match_all('/^CREATE TABLE `([^`]+)`.*?;$/ms', (string) file_get_contents($radacina . '/tools/dev/migrari/vechi/bv.sql'), $creari, PREG_SET_ORDER);
    $dev = $conectare($bazaDev);
    $hashParola = password_hash($parolaAdmin, PASSWORD_DEFAULT);
    foreach (['general' => 'tok-general', 'magazin' => 'tok-magazin', 'cloud' => 'tok-cloud', 'retrasa' => 'tok-retrasa', 'blog' => 'tok-blog'] as $cine => $samanta) {
        $tokenuri[$cine] = 'bvd_' . substr(hash('sha256', 'test-fisiere-cloud:' . $samanta), 0, 48);
    }
    foreach ($baze as $parte => $numeBaza) {
        $root->exec('CREATE DATABASE ' . $numeBaza . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $db = $conectare($numeBaza);
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($creari as [$sql]) {
            $db->exec($sql);
        }
        foreach ($creari as [, $tabel]) {
            $comune = array_values(array_intersect($coloane($db, $tabel), $coloane($dev, $tabel)));
            if ($comune === [] || $tabel === 'customer_email_confirmations' || in_array($tabel, $tabeleFc, true)) {
                continue;
            }
            $lista = '`' . implode('`, `', $comune) . '`';
            $unde = $tabel === 'settings' ? " WHERE `key` NOT IN (" . implode(', ', array_map([$db, 'quote'], $cheiLipsa)) . ") AND `key` NOT LIKE 'bunny\\_%'" : '';
            $db->exec('INSERT INTO `' . $tabel . '` (' . $lista . ') SELECT ' . $lista . ' FROM `' . $bazaDev . '`.`' . $tabel . '`' . $unde);
        }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
        // Adminii: cei demo (general, magazin, blog, emailuri) și un „Cloud user”; aceeași parolă.
        $db->prepare("INSERT INTO admins (email, password_hash, role, roles_json) VALUES ('cloud@exemplu.ro', ?, 'utilizator_cloud', '[\"utilizator_cloud\"]')")
            ->execute([$hashParola]);
        $id = static fn (string $email): int => (int) $db->query('SELECT id FROM admins WHERE email = ' . $db->quote($email))->fetchColumn();
        $adminGeneral = $id('admin@exemplu.ro');
        $adminMagazin = $id('magazin@exemplu.ro');
        $adminCloud = $id('cloud@exemplu.ro');
        $adminBlog = $id('blog@exemplu.ro');
        // Setările unui site cu pluginul pornit (zona falsă: numele, parola, o adresă CDN inventată).
        $setari = ['bunny_enabled' => '1', 'bunny_storage_zone' => $zona, 'bunny_storage_password' => $cheieZona, 'bunny_storage_region' => '',
            'bunny_cdn_url' => 'https://cdn.exemplu.invalid', 'bunny_base_folder' => '', 'bunny_api_key' => '', 'bunny_timeout' => '20',
            'bunny_upload_target' => 'local', 'bunny_gallery_folder' => 'galerie', 'bunny_lock_expire_hours' => '24', 'bunny_versions_keep' => '2',
            'bunny_work_folder' => 'documente', 'bunny_app_download_path' => 'aplicatie/BiovitalityFiles.exe'];
        $s = $db->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)');
        foreach ($setari as $k => $v) {
            $s->execute([$k, $v]);
        }
        // Rândurile unui site în lucru: cheile de aplicație, un folder cu parolă, o deblocare veche, un lacăt al magazinului, o versiune.
        $t = $db->prepare('INSERT INTO admin_app_tokens (admin_id, name, token_hash, revoked_at, created_at) VALUES (?, ?, ?, ?, ?)');
        foreach (['general' => $adminGeneral, 'magazin' => $adminMagazin, 'cloud' => $adminCloud, 'retrasa' => $adminGeneral, 'blog' => $adminBlog] as $cine => $admin) {
            $t->execute([$admin, 'Calculator ' . $cine, hash('sha256', $tokenuri[$cine]), $cine === 'retrasa' ? '2026-10-01 10:00:00' : null, '2026-09-01 09:00:00']);
        }
        $hashFolder = static fn (string $cale): string => hash('sha256', 'folder:' . $cale);
        $hashFisier = static fn (string $cale): string => hash('sha256', 'bunny:' . $cale);
        $db->prepare('INSERT INTO bunny_protected_folders (folder_path, path_hash, password_hash, hint, created_by, created_by_email, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute(['documente/contracte', $hashFolder('documente/contracte'), password_hash('parola-folderului', PASSWORD_DEFAULT),
            'ca de obicei', $adminGeneral, 'admin@exemplu.ro', '2026-09-02 09:00:00', '2026-09-02 09:00:00']);
        $db->prepare('INSERT INTO bunny_folder_unlocks (who, folder_path, path_hash, unlocked_until, greseli, blocked_until, updated_at) VALUES (?, ?, ?, ?, 0, NULL, ?)')
            ->execute(['aplicatie:999', 'documente/contracte', $hashFolder('documente/contracte'), '2026-09-02 10:00:00', '2026-09-02 09:00:00']);
        $db->prepare("INSERT INTO file_locks (storage, file_path, path_hash, admin_id, admin_email, note, origin, locked_at, expires_at)
            VALUES ('bunny', ?, ?, ?, ?, ?, 'web', ?, ?)")->execute(['documente/stoc.xlsx', $hashFisier('documente/stoc.xlsx'), $adminMagazin, 'magazin@exemplu.ro',
            'inventarul lunii', date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() + 86400)]);
        $db->prepare("INSERT INTO file_versions (storage, file_path, path_hash, version_path, size_bytes, admin_id, admin_email, created_at)
            VALUES ('bunny', ?, ?, ?, 12, ?, ?, ?)")->execute(['documente/preturi.xlsx', $hashFisier('documente/preturi.xlsx'),
            '_versiuni/documente/preturi.xlsx/20260901-090000-preturi.xlsx', $adminGeneral, 'admin@exemplu.ro', '2026-09-01 09:00:00']);
    }
    $verifica('bazele cms_fc_vechi și cms_fc_nou: structura codului Biovitality (bv.sql), rândurile demo, un „Cloud user”, 5 chei de aplicație (una retrasă), '
        . 'un folder cu parolă, o deblocare, un lacăt al altui admin, o versiune, setările bunny_*', true);

    // Pentru scripts/restaureaza-roluri-cloud.php (H3): încă trei conturi cu „Cloud user” pe cms_fc_nou (unul și cu
    // Blog; unul schimbat apoi de mână; unul șters apoi), apoi copia bazei „de dinainte de adoptare”, făcută ca deploy/adopta.php
    // (Baza::copie: mysqldump cu INSERT-uri lungi, gzip) și una cu INSERT-uri rând cu rând, cu lista coloanelor.
    $dbNou = $conectare($baze['nou']);
    $extra = $dbNou->prepare('INSERT INTO admins (email, password_hash, role, roles_json) VALUES (?, ?, ?, ?)');
    $extra->execute(['cloud-blog@exemplu.ro', $hashParola, 'administrator_blog', '["administrator_blog","utilizator_cloud"]']);
    $extra->execute(["cloud-mana@exemplu.ro", $hashParola, 'utilizator_cloud', '["utilizator_cloud"]']);
    $extra->execute(['cloud-plecat@exemplu.ro', $hashParola, 'utilizator_cloud', null]);
    $copieBaza = $dosarTest . '/baza-inainte.sql.gz';
    $copieSql = $dosarTest . '/baza-inainte-randuri.sql';
    $dump = static function (string $optiuni, string $tinta) use ($sock, $baze): int {
        exec(escapeshellarg((string) (trim((string) shell_exec('command -v mariadb-dump')) ?: 'mysqldump'))
            . ' --socket=' . escapeshellarg($sock) . ' -u' . escapeshellarg((string) (getenv('CMS_DEV_DB_USER') ?: 'root'))
            . ' --single-transaction --quick --hex-blob --default-character-set=utf8mb4 --no-tablespaces --triggers --add-drop-table --skip-dump-date '
            . $optiuni . ' ' . $baze['nou'] . ' 2>/dev/null' . $tinta, $iesireDump, $codDump);
        return (int) $codDump;
    };
    $codDump = $dump('', ' | gzip -c > ' . escapeshellarg($copieBaza));
    $codDump2 = $dump('--complete-insert --skip-extended-insert', ' > ' . escapeshellarg($copieSql));
    $verifica('copia bazei de dinainte (mysqldump | gzip, ca la adoptare) și una cu INSERT-uri rând cu rând', $codDump === 0 && $codDump2 === 0
        && filesize($copieBaza) > 1000 && str_contains((string) file_get_contents($copieSql), 'INSERT INTO `admins` (`id`'));

    // ── A: adoptarea (migrările codului comun cu --site=biovitality, pe cms_fc_nou) ──
    $scrie('');
    $scrie('A. Adoptarea: migrările nu ating tabelele și setările pluginului');
    $dbNou = $conectare($baze['nou']);
    $inainte = $instantaneu($dbNou);
    $r = $php('nou', 'scripts/migreaza.php', ['--aplica', '--site=biovitality']);
    $verifica('scripts/migreaza.php --aplica --site=biovitality pe baza în forma Biovitality: cod 0', $r['cod'] === 0, mb_substr($r['tot'], -2000));
    $dupa = $instantaneu($dbNou);
    foreach ($tabeleFc as $t) {
        $verifica('A ' . $t . ': aceeași structură (SHOW CREATE TABLE) și aceleași ' . count($inainte[$t]['randuri']) . ' rânduri după migrări',
            $inainte[$t] === $dupa[$t], json_encode([$inainte[$t]['creare'], $dupa[$t]['creare']]) ?: '');
    }
    $verifica('A setările bunny_* neschimbate (' . count($inainte['settings']) . ' chei, și cele „secrete”)', $inainte['settings'] === $dupa['settings'],
        json_encode(array_diff_assoc($dupa['settings'], $inainte['settings'])) ?: '');
    // Migrarea de date nucleu/0020 (rolurile adminilor, publicată în WP-03, înaintea pluginului) știe doar cele patru roluri ale
    // Bioscem, deci un cont „Cloud user” devine la adoptare Administrator General (rândul se rescrie: role și roles_json). Pe
    // biovitality.ro s-a întâmplat la adoptare (5 nov): rolul se pune la loc de mână, din Administratori (docs/PLUGINURI.md).
    $rolCloud = $dbNou->query("SELECT role, roles_json FROM admins WHERE email = 'cloud@exemplu.ro'")->fetch();
    $verifica('A (de știut) nucleu/0020 a făcut contul „Cloud user” Administrator General: ' . json_encode($rolCloud) . '; îl pune la loc '
        . 'scripts/restaureaza-roluri-cloud.php', is_array($rolCloud) && $rolCloud['role'] === 'administrator_general'
        && $rolCloud['roles_json'] === '["administrator_general"]');

    // ── A (H3): rolurile „Cloud user” puse la loc din copia de dinainte ──
    $roluriAcum = static fn (): array => $dbNou->query("SELECT email, role, roles_json FROM admins WHERE email LIKE 'cloud%' ORDER BY email")
        ->fetchAll(PDO::FETCH_UNIQUE);
    $dbNou->exec("UPDATE admins SET role = 'administrator_magazin', roles_json = '[\"administrator_magazin\"]' WHERE email = 'cloud-mana@exemplu.ro'");
    $dbNou->exec("DELETE FROM admins WHERE email = 'cloud-plecat@exemplu.ro'");
    $idCloudBlog = (int) $dbNou->query("SELECT id FROM admins WHERE email = 'cloud-blog@exemplu.ro'")->fetchColumn();
    $cheieNoua = $dbNou->prepare('INSERT INTO admin_app_tokens (admin_id, name, token_hash, created_at) VALUES (?, ?, ?, ?)');
    $cheieNoua->execute([$idCloudBlog, 'Laptop dupa adoptare', hash('sha256', 'cheie-dupa'), '2026-11-06 08:00:00']);
    $idCheieDupa = (int) $dbNou->lastInsertId();
    $cheieNoua->execute([$idCloudBlog, 'Laptop dinainte', hash('sha256', 'cheie-inainte'), '2026-11-01 08:00:00']);
    $idCheieInainte = (int) $dbNou->lastInsertId();
    $inainteScript = $roluriAcum();
    $script = 'scripts/restaureaza-roluri-cloud.php';
    $sim = $php('nou', $script, ['--copie=' . $copieBaza]);
    $asteptateSim = ['cloud@exemplu.ro: acum administrator_general → utilizator_cloud', 'cloud-blog@exemplu.ro: acum administrator_blog → '
        . 'administrator_blog, utilizator_cloud', 'cloud-mana@exemplu.ro: acum administrator_magazin (înainte de adoptare: utilizator_cloud)',
        'Nu mai există (1): cloud-plecat@exemplu.ro', '„Laptop dupa adoptare” (#' . $idCheieDupa . ')', 'Simulare: nimic scris.'];
    $lipsesc = array_values(array_filter($asteptateSim, static fn (string $l): bool => !str_contains($sim['iesire'], $l)));
    $verifica('A H3 simularea: cine se pune la loc („acum … → …”), cine a fost schimbat de mână și cine nu mai e, cheia de după adoptare; '
        . 'nimic scris', $sim['cod'] === 0 && $lipsesc === [] && $roluriAcum() === $inainteScript && !str_contains($sim['iesire'], 'Laptop dinainte'),
        $sim['tot'] . ' | lipsesc: ' . implode(' / ', $lipsesc));
    $hashuri = $dbNou->query('SELECT password_hash FROM admins')->fetchAll(PDO::FETCH_COLUMN);
    $verifica('A H3 scriptul nu afișează hash-uri de parolă', !str_contains($sim['tot'], '$2y$') && array_filter($hashuri, static fn ($h): bool
        => str_contains($sim['tot'], (string) $h)) === []);
    $sim2 = $php('nou', $script, ['--copie=' . $copieSql]);
    $faraCopie = static fn (string $t): string => (string) preg_replace('/^copie .*$/m', '', $t);
    $verifica('A H3 aceeași simulare din copia cu INSERT-uri rând cu rând (.sql, cu lista coloanelor)', $sim2['cod'] === 0
        && $faraCopie($sim2['iesire']) === $faraCopie($sim['iesire']), $sim2['tot']);
    $gresit = $php('nou', $script, ['--copie=' . $dosarTest . '/nu-exista.sql.gz']);
    $verifica('A H3 fără copie: cod 2', $gresit['cod'] === 2, $gresit['tot']);
    $apl = $php('nou', $script, ['--copie=' . $copieBaza, '--aplica']);
    $dupaScript = $roluriAcum();
    $chei = $dbNou->query('SELECT id, revoked_at IS NOT NULL AS retrasa FROM admin_app_tokens WHERE id IN (' . $idCheieDupa . ', ' . $idCheieInainte . ')')
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $verifica('A H3 --aplica: „Cloud user” și „Blog + Cloud user” la loc (role și roles_json de dinainte), cel schimbat de mână neatins, '
        . 'cheia de după adoptare retrasă, cea dinainte nu, un rând în Jurnal', $apl['cod'] === 0
        && ($dupaScript['cloud@exemplu.ro'] ?? null) === ['role' => 'utilizator_cloud', 'roles_json' => '["utilizator_cloud"]']
        && ($dupaScript['cloud-blog@exemplu.ro'] ?? null) === ['role' => 'administrator_blog', 'roles_json' => '["administrator_blog","utilizator_cloud"]']
        && ($dupaScript['cloud-mana@exemplu.ro'] ?? null) === ['role' => 'administrator_magazin', 'roles_json' => '["administrator_magazin"]']
        && (int) ($chei[$idCheieDupa] ?? 0) === 1 && (int) ($chei[$idCheieInainte] ?? 1) === 0
        && (int) $dbNou->query("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'roluri_cloud_restaurate'")->fetchColumn() === 1,
        $apl['tot'] . ' ' . json_encode([$dupaScript, $chei]));
    $iar = $php('nou', $script, ['--copie=' . $copieBaza, '--aplica']);
    $verifica('A H3 a doua rulare: „Deja la loc”, nimic de scris', $iar['cod'] === 0 && str_contains($iar['iesire'], 'Deja la loc (2)')
        && str_contains($iar['iesire'], 'Nimic de scris.') && $roluriAcum() === $dupaScript, $iar['tot']);
    // Rândurile ajutătoare pleacă: B compară cheile de aplicație cu codul Biovitality (care nu le are).
    $dbNou->exec('DELETE FROM admin_app_tokens WHERE id IN (' . $idCheieDupa . ', ' . $idCheieInainte . ')');
    $dbNou->exec("DELETE FROM admins WHERE email IN ('cloud-blog@exemplu.ro', 'cloud-mana@exemplu.ro')");
    $rand0059 = $dbNou->query("SELECT rezultat, operatii FROM _platforma_migrari WHERE id = 'fisiere_cloud/0059_fisiere_cloud'")->fetch();
    $verifica('A migrarea fisiere_cloud/0059 e „detectata”, 0 operații (totul exista)', is_array($rand0059) && $rand0059['rezultat'] === 'detectata'
        && (int) $rand0059['operatii'] === 0, json_encode($rand0059) ?: 'lipsă');
    $r = $php('nou', 'tools/dev/licenta.php', ['biovitality']);
    $verifica('licența de dezvoltare a Biovitality (cu fisiere_cloud), în dosarul testului', $r['cod'] === 0 && is_file($dosarLicenta . '/licenta.json'), $r['tot']);

    // ── Zonele false (aceleași fișiere) și cele două coduri ──
    $fisiereInitiale = [
        'documente/preturi.xlsx' => "preturi-v1\n",
        'documente/raport.xlsx' => "raport\n",
        'documente/stoc.xlsx' => "stoc\n",
        'documente/contracte/contract.docx' => "contract\n",
        'documente/contracte/anexe/anexa.pdf' => "%PDF-anexa\n",
        'documente/de-mutat/a.txt' => "a\n",
        'documente/de-mutat/sub/b.txt' => "b\n",
        'poze/logo.png' => "\x89PNG-fals\n",
        'poze/.bunny-folder' => "bunny\n",
        '_versiuni/documente/preturi.xlsx/20260901-090000-preturi.xlsx' => "preturi-v0\n",
        'aplicatie/BiovitalityFiles.exe' => "MZ-fals\n",
    ];
    $porneste = static function (array $comanda, string $cwd, array $env, int $port) use (&$servere, $dosarTest): bool {
        $jurnal = $dosarTest . '/server-' . $port . '.log';
        $p = proc_open($comanda, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $jurnal, 'a'], 2 => ['file', $jurnal, 'a']], $tevi, $cwd, $env);
        $servere[] = (int) proc_get_status($p)['pid'];
        for ($i = 0; $i < 100; $i++) {
            $c = curl_init('http://127.0.0.1:' . $port . '/robots.txt');
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*']);
            curl_exec($c);
            $raspuns = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            curl_close($c);
            if ($raspuns > 0) {
                return true;
            }
            usleep(100000);
        }
        return false;
    };
    $pornite = true;
    foreach (['vechi' => $codVechi, 'nou' => $radacina] as $parte => $cod) {
        $dosarZona = $dosarTest . '/zona-' . $parte . '/date';
        foreach ($fisiereInitiale as $cale => $continut) {
            @mkdir(dirname($dosarZona . '/' . $cale), 0770, true);
            file_put_contents($dosarZona . '/' . $cale, $continut);
            touch($dosarZona . '/' . $cale, 1788000000);
        }
        $pornite = $pornite && $porneste([PHP_BINARY, '-S', '127.0.0.1:' . $porturiBunny[$parte], $radacina . '/tools/dev/lib/bunny-fals.php'], $dosarTest,
            ['BUNNY_FALS_DOSAR' => $dosarZona, 'BUNNY_FALS_CHEIE' => $cheieZona, 'BUNNY_FALS_ZONA' => $zona, 'PATH' => (string) getenv('PATH')], $porturiBunny[$parte]);
        $pornite = $pornite && $porneste(array_merge([PHP_BINARY], $ini, ['-S', '127.0.0.1:' . $porturi[$parte], '-t', $cod . '/public',
            $radacina . '/tools/dev/router.php']), $cod, $mediu($parte, ['APP_URL' => 'http://127.0.0.1:' . $porturi[$parte], 'PHP_CLI_SERVER_WORKERS' => '4']
            + ($parte === 'nou' && (is_dir($tmpNou) || mkdir($tmpNou, 0770, true)) ? ['TMPDIR' => $tmpNou] : [])), $porturi[$parte]);
    }
    $verifica('serverele pornesc: codul Biovitality (+44) și codul comun (+45), fiecare cu zona lui falsă (+46, +47)', $pornite);
    if (!$pornite) {
        throw new RuntimeException('serverele nu pornesc (jurnalele în ' . $dosarTest . ')');
    }

    // ── B: contractul API-ului, cerere cu cerere ──
    $scrie('');
    $scrie('B. API-ul aplicației de desktop: aceleași cereri pe codul Biovitality și pe codul comun');
    /**
     * O cerere ca ApiClient.cs: Authorization: Bearer (sau X-App-Token), User-Agent-ul aplicației, corp JSON sau multipart.
     *
     * @return array{cod: int, tip: string, corp: string, antete: array<string, string>}
     */
    $cere = static function (string $parte, string $metoda, string $cale, ?string $token, array $optiuni = []) use ($porturi): array {
        $antete = ['User-Agent: BiovitalityFiles/1.0'];
        if ($token !== null) {
            $antete[] = ($optiuni['antet'] ?? 'bearer') === 'x-app-token' ? 'X-App-Token: ' . $token : 'Authorization: Bearer ' . $token;
        }
        $c = curl_init('http://127.0.0.1:' . $porturi[$parte] . $cale);
        $primite = [];
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
            CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_HEADERFUNCTION => static function ($c, string $rand) use (&$primite): int {
                if (str_contains($rand, ':')) {
                    [$k, $v] = explode(':', $rand, 2);
                    $primite[strtolower(trim($k))] = trim($v);
                }
                return strlen($rand);
            }]);
        if (array_key_exists('json', $optiuni)) {
            $antete[] = 'Content-Type: application/json; charset=utf-8';
            curl_setopt($c, CURLOPT_POSTFIELDS, is_string($optiuni['json']) ? $optiuni['json'] : json_encode($optiuni['json'], JSON_UNESCAPED_UNICODE));
        } elseif (array_key_exists('multipart', $optiuni)) {
            $campuri = [];
            foreach ($optiuni['multipart'] as $k => $v) {
                $campuri[$k] = is_array($v) ? new CURLStringFile($v[1], $v[0], 'application/octet-stream') : $v;
            }
            curl_setopt($c, CURLOPT_POSTFIELDS, $campuri);
        }
        curl_setopt($c, CURLOPT_HTTPHEADER, $antete);
        $corp = (string) curl_exec($c);
        $cod = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        return ['cod' => $cod, 'tip' => (string) ($primite['content-type'] ?? ''), 'corp' => $corp, 'antete' => $primite];
    };
    /** Momentele (data lacătului, a versiunii, a fișierului din zonă) înlocuite cu un semn, ca cele două rulări să se poată compara. */
    $normalizeaza = static function (string $text): string {
        $text = (string) preg_replace('#\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}#', '<DATA>', $text);
        $text = (string) preg_replace('#\d{8}-\d{6}-#', '<MOMENT>-', $text);
        return (string) preg_replace('#"updated_at":"[^"]*"#', '"updated_at":"<MOMENT>"', $text);
    };
    $coduriVazute = [];
    $pasi = 0;
    $diferite = [];
    // `$declarat` = [cod Biovitality, cod comun, motivul]: o cerere pe care revizia de securitate o refuză acum pe drept (singurele
    // diferențe permise față de codul Biovitality; docs/PLUGINURI.md).
    $pas = static function (string $eticheta, string $metoda, string $cale, ?string $token, array $optiuni = [], ?int $codAsteptat = null,
        ?array $declarat = null) use ($cere, $normalizeaza, $verifica, &$coduriVazute, &$pasi, &$diferite): array {
        $vechi = $cere('vechi', $metoda, $cale, $token, $optiuni);
        $nou = $cere('nou', $metoda, $cale, $token, $optiuni);
        $pasi++;
        $coduriVazute[$nou['cod']] = true;
        $descarcare = str_starts_with($nou['tip'], 'application/octet-stream');
        $parti = static function (array $r) use ($normalizeaza, $descarcare): array {
            $p = ['cod' => $r['cod'], 'tip' => $r['tip'], 'corp' => $descarcare ? hash('sha256', $r['corp']) : $normalizeaza($r['corp']),
                'cache' => $r['antete']['cache-control'] ?? ''];
            if ($descarcare) {
                foreach (['content-disposition', 'content-length', 'x-file-checksum'] as $a) {
                    $p[$a] = $r['antete'][$a] ?? '';
                }
            }
            return $p;
        };
        $pv = $parti($vechi);
        $pn = $parti($nou);
        $json = json_decode($nou['corp'], true);
        $ok = $pv === $pn && ($codAsteptat === null || $nou['cod'] === $codAsteptat) && ($descarcare || is_array($json));
        if ($declarat !== null) {
            $ok = $vechi['cod'] === $declarat[0] && $nou['cod'] === $declarat[1] && is_array($json);
            $eticheta .= ' [diferență declarată, ' . $declarat[2] . ': ' . $declarat[0] . ' → ' . $declarat[1] . ']';
        }
        if (!$ok) {
            $diferite[] = $eticheta;
        }
        $verifica('B ' . $eticheta . ' → ' . $nou['cod'] . ($descarcare ? ' (fișierul)' : ' ' . mb_substr($pn['corp'], 0, 110)), $ok,
            'Biovitality: ' . json_encode($pv, JSON_UNESCAPED_UNICODE) . ' | comun: ' . json_encode($pn, JSON_UNESCAPED_UNICODE));
        return ['vechi' => $vechi, 'nou' => $nou, 'json' => is_array($json) ? $json : []];
    };
    $tg = $tokenuri['general'];
    $tm = $tokenuri['magazin'];
    $tc = $tokenuri['cloud'];
    $tb = $tokenuri['blog'];
    $peAmbele = static function (callable $f) use ($conectare, $baze): void {
        foreach ($baze as $b) {
            $f($conectare($b));
        }
    };

    // Autentificarea.
    $pas('ping fără cheie', 'GET', '/api/desktop/ping', null, [], 401);
    $pas('ping cu o cheie greșită', 'GET', '/api/desktop/ping', 'bvd_' . str_repeat('0', 48), [], 401);
    $pas('ping cu o cheie fără prefixul bvd_', 'GET', '/api/desktop/ping', 'abc', [], 401);
    $pas('ping cu cheia retrasă', 'GET', '/api/desktop/ping', $tokenuri['retrasa'], [], 401);
    $r = $pas('ping, Administrator General (Bearer)', 'GET', '/api/desktop/ping', $tg, [], 200);
    $verifica('B ping: cheile pe care le citește aplicația (PingResponse)', array_keys($r['json']) === ['ok', 'api_version', 'email', 'roles', 'device',
        'storage_ready', 'lock_expire_hours'] && $r['json']['api_version'] === 1 && $r['json']['storage_ready'] === true, json_encode($r['json']) ?: '');
    $pas('ping cu X-App-Token', 'GET', '/api/desktop/ping', $tm, ['antet' => 'x-app-token'], 200);
    $r = $pas('ping, „Cloud user”', 'GET', '/api/desktop/ping', $tc, [], 200);
    $verifica('B rolul „Cloud user” rămâne „utilizator_cloud” (nu Administrator General)', ($r['json']['roles'] ?? null) === ['utilizator_cloud'],
        json_encode($r['json']) ?: '');
    $pas('ping, Administrator Blog', 'GET', '/api/desktop/ping', $tb, [], 200);

    // Listarea, folderul cu parolă, deblocarea și frâna.
    $r = $pas('lista rădăcinii', 'GET', '/api/desktop/files', $tg, [], 200);
    $verifica('B lista: cheile ListResponse / RemoteFolder / RemoteFile', array_keys($r['json']) === ['ok', 'path', 'folders', 'files']
        && array_keys($r['json']['folders'][0] ?? []) === ['name', 'path', 'locked'], json_encode($r['json']) ?: '');
    $r = $pas('lista folderului „documente” (stoc.xlsx preluat de magazin, contracte cu parolă)', 'GET', '/api/desktop/files?path=documente', $tg, [], 200);
    $verifica('B fișierul preluat de altcineva are lacătul (LockInfo) și folderul cu parolă e „locked”', array_keys($r['json']['files'][2]['lock'] ?? [])
        === ['owner', 'owner_id', 'is_mine', 'note', 'since', 'expires', 'expired'] && ($r['json']['folders'][0]['locked'] ?? null) === true,
        json_encode($r['json']) ?: '');
    $pas('calea cu „..” se curăță (garda căilor): ../../documente = documente', 'GET', '/api/desktop/files?path=' . rawurlencode('../../documente/./'), $tg, [], 200);
    $r = $pas('folderul cu parolă, închis', 'GET', '/api/desktop/files?path=documente/contracte', $tg, [], 423);
    $verifica('B 423: cheile pe care le citește aplicația pentru parolă (reason, folder, folder_name, hint, wait_minutes, error)',
        array_keys($r['json']) === ['ok', 'reason', 'folder', 'folder_name', 'hint', 'wait_minutes', 'error'] && $r['json']['reason'] === 'folder_locked',
        json_encode($r['json']) ?: '');
    $pas('un subfolder al folderului cu parolă', 'GET', '/api/desktop/files?path=documente/contracte/anexe', $tg, [], 423);
    $pas('descărcarea unui fișier din folderul cu parolă', 'GET', '/api/desktop/download?path=documente/contracte/contract.docx', $tg, [], 423);
    $pas('deblocarea fără cale', 'POST', '/api/desktop/folders/unlock', $tc, ['json' => ['password' => 'x']], 422);
    $pas('deblocarea unui folder fără parolă', 'POST', '/api/desktop/folders/unlock', $tc, ['json' => ['path' => 'poze', 'password' => 'x']], 200);
    for ($i = 1; $i <= 5; $i++) {
        $pas('parola greșită (' . $i . '/5)', 'POST', '/api/desktop/folders/unlock', $tc, ['json' => ['path' => 'documente/contracte', 'password' => 'gresit' . $i]], 403);
    }
    $r = $pas('după 5 greșeli: pauză, și cu parola bună', 'POST', '/api/desktop/folders/unlock', $tc,
        ['json' => ['path' => 'documente/contracte', 'password' => 'parola-folderului']], 403);
    $verifica('B frâna: „throttled”, wait_minutes 5', ($r['json']['reason'] ?? '') === 'throttled' && ($r['json']['wait_minutes'] ?? 0) === 5, json_encode($r['json']) ?: '');
    $pas('folderul rămâne închis pentru cheia oprită', 'GET', '/api/desktop/files?path=documente/contracte', $tc, [], 423);
    $r = $pas('deblocarea cu parola bună (altă cheie), dintr-un subfolder', 'POST', '/api/desktop/folders/unlock', $tg,
        ['json' => ['path' => 'documente/contracte/anexe', 'password' => 'parola-folderului']], 200);
    $verifica('B deblocarea: folderul care păzește calea, 60 de minute', ($r['json']['folder'] ?? '') === 'documente/contracte' && ($r['json']['minutes'] ?? 0) === 60);
    $pas('lista folderului deblocat', 'GET', '/api/desktop/files?path=documente/contracte', $tg, [], 200);
    $pas('lista „documente”: contracte nu mai e „locked” pentru cheia asta', 'GET', '/api/desktop/files?path=documente', $tg, [], 200);

    // Preluarea, descărcarea, salvarea, eliberarea.
    $pas('preluarea fără cale', 'POST', '/api/desktop/checkout', $tg, ['json' => ['note' => '']], 422);
    $r = $pas('preluarea lui preturi.xlsx', 'POST', '/api/desktop/checkout', $tg, ['json' => ['path' => 'documente/preturi.xlsx', 'note' => 'prețurile de toamnă']], 200);
    $verifica('B preluarea: download_url și lacătul meu', ($r['json']['download_url'] ?? '') === '/api/desktop/download?path=documente%2Fpreturi.xlsx'
        && ($r['json']['lock']['is_mine'] ?? false) === true, json_encode($r['json']) ?: '');
    $pas('a doua preluare, de același om', 'POST', '/api/desktop/checkout', $tg, ['json' => ['path' => 'documente/preturi.xlsx', 'note' => '']], 200);
    $pas('preluarea unui fișier preluat de altcineva', 'POST', '/api/desktop/checkout', $tg, ['json' => ['path' => 'documente/stoc.xlsx', 'note' => '']], 409);
    $pas('preluarea dintr-un folder cu parolă, închis pentru cheie', 'POST', '/api/desktop/checkout', $tc,
        ['json' => ['path' => 'documente/contracte/contract.docx', 'note' => '']], 423);
    $pas('descărcarea', 'GET', '/api/desktop/download?path=documente/preturi.xlsx', $tg, [], 200);
    $pas('descărcarea unui fișier care nu e în zonă', 'GET', '/api/desktop/download?path=documente/nu-exista.xlsx', $tg, [], 502);
    $pas('descărcarea fără cale', 'GET', '/api/desktop/download', $tg, [], 422);
    $pas('descărcarea cu „..” (rămâne în zonă: etc/passwd nu e acolo)', 'GET', '/api/desktop/download?path=' . rawurlencode('../../../../etc/passwd'), $tg, [], 502);
    $pas('salvarea unui fișier nepreluat', 'POST', '/api/desktop/upload', $tg, ['multipart' => ['path' => 'documente/raport.xlsx', 'release' => '1',
        'file' => ['raport.xlsx', "raport-v2\n"]]], 409);
    $pas('salvarea peste lacătul altcuiva', 'POST', '/api/desktop/upload', $tg, ['multipart' => ['path' => 'documente/stoc.xlsx', 'release' => '1',
        'file' => ['stoc.xlsx', "stoc-v2\n"]]], 409);
    $pas('salvarea fără fișier', 'POST', '/api/desktop/upload', $tg, ['multipart' => ['path' => 'documente/preturi.xlsx', 'release' => '0']], 422);
    $pas('salvarea fără cale', 'POST', '/api/desktop/upload', $tg, ['multipart' => ['file' => ['preturi.xlsx', 'x']]], 422);
    $r = $pas('salvarea, cu fișierul păstrat preluat (release=0)', 'POST', '/api/desktop/upload', $tg, ['multipart' => ['path' => 'documente/preturi.xlsx',
        'release' => '0', 'file' => ['preturi.xlsx', "preturi-v2\n"]]], 200);
    $verifica('B salvarea: copia veche în _versiuni, fișierul rămâne preluat', str_starts_with((string) ($r['json']['archived_version'] ?? ''),
        '_versiuni/documente/preturi.xlsx/') && ($r['json']['released'] ?? true) === false, json_encode($r['json']) ?: '');
    // A doua salvare în aceeași secundă ar da aceeași cale de arhivă: o secundă de pauză, ca în viață.
    sleep(1);
    $pas('a doua salvare, cu eliberarea (release=1)', 'POST', '/api/desktop/upload', $tg, ['multipart' => ['path' => 'documente/preturi.xlsx', 'release' => '1',
        'file' => ['preturi.xlsx', "preturi-v3\n"]]], 200);
    $pas('salvarea după eliberare (fișierul nu mai e preluat)', 'POST', '/api/desktop/upload', $tg, ['multipart' => ['path' => 'documente/preturi.xlsx',
        'release' => '1', 'file' => ['preturi.xlsx', "preturi-v4\n"]]], 409);
    $pas('preluarea din nou', 'POST', '/api/desktop/checkout', $tg, ['json' => ['path' => 'documente/preturi.xlsx', 'note' => '']], 200);
    sleep(1);
    $pas('a treia salvare (bunny_versions_keep = 2: cea mai veche copie se șterge)', 'POST', '/api/desktop/upload', $tg, ['multipart' => [
        'path' => 'documente/preturi.xlsx', 'release' => '1', 'file' => ['preturi.xlsx', "preturi-v4\n"]]], 200);
    $pas('eliberarea fără cale', 'POST', '/api/desktop/release', $tg, ['json' => ['force' => '0']], 422);
    $pas('eliberarea lacătului altcuiva, fără drept de forțare (Administrator Blog)', 'POST', '/api/desktop/release', $tb, ['json' => ['path' => 'documente/stoc.xlsx',
        'force' => '1']], 409);
    $pas('eliberarea unui fișier liber', 'POST', '/api/desktop/release', $tg, ['json' => ['path' => 'documente/raport.xlsx', 'force' => '0']], 200);
    $pas('preluarea lui raport.xlsx', 'POST', '/api/desktop/checkout', $tg, ['json' => ['path' => 'documente/raport.xlsx', 'note' => '']], 200);
    $pas('lista lacătelor', 'GET', '/api/desktop/locks', $tg, [], 200);
    $pas('lista lacătelor, „Cloud user”', 'GET', '/api/desktop/locks', $tc, [], 200);
    $pas('„Termină tot” (release-all)', 'POST', '/api/desktop/release-all', $tg, ['json' => []], 200);
    $pas('eliberarea forțată de Administratorul General', 'POST', '/api/desktop/release', $tg, ['json' => ['path' => 'documente/stoc.xlsx', 'force' => '1']], 200);

    // Fișierele noi, redenumirea, folderele, ștergerea.
    $r = $pas('fișier nou într-un folder', 'POST', '/api/desktop/upload-new', $tg, ['multipart' => ['path' => 'documente', 'file' => ['Ofertă nouă.xlsx', "oferta\n"]]],
        200);
    $verifica('B fișierul nou: numele curățat (UploadNewResponse)', array_keys($r['json']) === ['ok', 'path', 'name', 'renamed']
        && ($r['json']['name'] ?? '') === 'Oferta-noua.xlsx', json_encode($r['json']) ?: '');
    $r = $pas('fișier nou cu un nume luat', 'POST', '/api/desktop/upload-new', $tg, ['multipart' => ['path' => 'documente', 'file' => ['raport.xlsx', "raport-2\n"]]], 200);
    $verifica('B numele luat: „raport-1.xlsx”, renamed', ($r['json']['name'] ?? '') === 'raport-1.xlsx' && ($r['json']['renamed'] ?? false) === true);
    $pas('fișier nou cu un nume care nu se poate folosi', 'POST', '/api/desktop/upload-new', $tg, ['multipart' => ['path' => 'documente', 'file' => ['---', "x\n"]]], 422);
    $pas('fișier nou fără fișier', 'POST', '/api/desktop/upload-new', $tg, ['multipart' => ['path' => 'documente']], 422);
    $pas('fișier nou în folderul cu parolă, închis pentru cheie', 'POST', '/api/desktop/upload-new', $tc, ['multipart' => ['path' => 'documente/contracte',
        'file' => ['x.txt', "x\n"]]], 423);
    $pas('redenumirea fără nume nou', 'POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'documente/raport.xlsx', 'new_name' => '', 'type' => 'file']], 422);
    $pas('redenumirea spre un nume luat', 'POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'documente/raport.xlsx', 'new_name' => 'stoc.xlsx', 'type' => 'file']], 409);
    $pas('redenumirea cu același nume', 'POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'documente/raport.xlsx', 'new_name' => 'raport.xlsx', 'type' => 'file']],
        200);
    $pas('redenumirea unui fișier', 'POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'documente/raport.xlsx', 'new_name' => 'raport final.xlsx', 'type' => 'file']],
        200);
    $pas('preluarea de către magazin', 'POST', '/api/desktop/checkout', $tm, ['json' => ['path' => 'documente/Oferta-noua.xlsx', 'note' => '']], 200);
    $pas('redenumirea unui fișier preluat de altcineva', 'POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'documente/Oferta-noua.xlsx',
        'new_name' => 'oferta.xlsx', 'type' => 'file']], 409);
    $pas('redenumirea arhivei de versiuni', 'POST', '/api/desktop/rename', $tg, ['json' => ['path' => '_versiuni', 'new_name' => 'vechi', 'type' => 'folder']], 409);
    $pas('redenumirea unui folder în care lucrează altcineva', 'POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'documente', 'new_name' => 'docs',
        'type' => 'folder']], 409);
    $r = $pas('redenumirea unui folder (copiat fișier cu fișier)', 'POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'documente/de-mutat', 'new_name' => 'mutat',
        'type' => 'folder']], 200);
    $verifica('B folderul redenumit: câte fișiere s-au mutat', ($r['json']['files'] ?? 0) === 2, json_encode($r['json']) ?: '');
    $pas('folderul deblocat se redenumește, cu parola după el', 'POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'documente/contracte',
        'new_name' => 'acte', 'type' => 'folder']], 200);
    $pas('folderul redenumit rămâne cu parolă (pentru altă cheie)', 'GET', '/api/desktop/files?path=documente/acte', $tm, [], 423);
    $pas('folder nou fără nume', 'POST', '/api/desktop/folders', $tg, ['json' => ['path' => 'documente', 'name' => '']], 422);
    $pas('folder nou', 'POST', '/api/desktop/folders', $tg, ['json' => ['path' => 'documente', 'name' => 'Facturi Noiembrie']], 200);
    $pas('folder nou cu un nume luat', 'POST', '/api/desktop/folders', $tg, ['json' => ['path' => 'documente', 'name' => 'facturi-noiembrie']], 409);
    $pas('folder nou în rădăcină', 'POST', '/api/desktop/folders', $tg, ['json' => ['path' => '', 'name' => 'arhiva 2025']], 200);
    $pas('ștergerea fără cale', 'POST', '/api/desktop/delete', $tg, ['json' => ['type' => 'file']], 422);
    $pas('ștergerea arhivei de versiuni', 'POST', '/api/desktop/delete', $tg, ['json' => ['path' => '_versiuni/documente', 'type' => 'folder']], 409);
    $pas('ștergerea unui fișier preluat de altcineva', 'POST', '/api/desktop/delete', $tg, ['json' => ['path' => 'documente/Oferta-noua.xlsx', 'type' => 'file']], 409);
    $pas('ștergerea unui folder în care lucrează altcineva (și cu „acte”, cu parolă, închis)', 'POST', '/api/desktop/delete', $tg, ['json' => ['path' => 'documente',
        'type' => 'folder']], null, [409, 423, 'M3: subfolderul cu parolă închis se verifică întâi']);
    $pas('ștergerea unui fișier', 'POST', '/api/desktop/delete', $tg, ['json' => ['path' => 'documente/raport-1.xlsx', 'type' => 'file']], 200);
    $pas('ștergerea unui fișier care nu mai e', 'POST', '/api/desktop/delete', $tg, ['json' => ['path' => 'documente/raport-1.xlsx', 'type' => 'file']], 502);
    $pas('ștergerea unui folder', 'POST', '/api/desktop/delete', $tg, ['json' => ['path' => 'documente/mutat', 'type' => 'folder']], 200);
    $pas('după redenumire folderul e din nou închis (deblocarea era pe calea veche)', 'POST', '/api/desktop/delete', $tg, ['json' => ['path' => 'documente/acte',
        'type' => 'folder']], 423);
    $pas('deblocarea sub numele nou', 'POST', '/api/desktop/folders/unlock', $tg, ['json' => ['path' => 'documente/acte', 'password' => 'parola-folderului']], 200);
    $pas('ștergerea folderului cu parolă, deblocat (parola pleacă odată cu el)', 'POST', '/api/desktop/delete', $tg, ['json' => ['path' => 'documente/acte',
        'type' => 'folder']], 200);
    $pas('închiderea folderelor (toate)', 'POST', '/api/desktop/folders/lock', $tg, ['json' => []], 200);
    $pas('închiderea unui folder', 'POST', '/api/desktop/folders/lock', $tg, ['json' => ['path' => 'documente/contracte']], 200);
    $pas('corp JSON stricat (ca un formular gol)', 'POST', '/api/desktop/checkout', $tg, ['json' => '{nu e json'], 422);

    // Integrarea oprită și pornită la loc.
    $peAmbele(static fn (PDO $db) => $db->exec("UPDATE settings SET `value` = '0' WHERE `key` = 'bunny_enabled'"));
    $r = $pas('integrarea oprită: ping', 'GET', '/api/desktop/ping', $tg, [], 200);
    $verifica('B integrarea oprită: storage_ready = false', ($r['json']['storage_ready'] ?? true) === false);
    $pas('integrarea oprită: lista', 'GET', '/api/desktop/files', $tg, [], 503);
    $pas('integrarea oprită: descărcarea', 'GET', '/api/desktop/download?path=poze/logo.png', $tg, [], 503);
    $peAmbele(static fn (PDO $db) => $db->exec("UPDATE settings SET `value` = '1' WHERE `key` = 'bunny_enabled'"));
    $peAmbele(static fn (PDO $db) => $db->exec("UPDATE settings SET `value` = '' WHERE `key` = 'bunny_storage_password'"));
    $pas('integrarea fără parola zonei', 'GET', '/api/desktop/files', $tg, [], 503);
    $peAmbele(static fn (PDO $db) => $db->exec("UPDATE settings SET `value` = 'parola-gresita' WHERE `key` = 'bunny_storage_password'"));
    $pas('parola zonei greșită (Bunny răspunde 401)', 'GET', '/api/desktop/files', $tg, [], 502);
    $peAmbele(static fn (PDO $db) => $db->prepare("UPDATE settings SET `value` = ? WHERE `key` = 'bunny_storage_password'")->execute([$cheieZona]));

    $verifica('B ' . $pasi . ' cereri pe ambele coduri, ' . count($diferite) . ' diferite', $diferite === [], implode(' | ', $diferite));
    ksort($coduriVazute);
    $verifica('B codurile de stare ale controllerului, fiecare cel puțin o dată: ' . implode(', ', array_keys($coduriVazute)),
        array_diff([200, 401, 403, 409, 422, 423, 502, 503], array_keys($coduriVazute)) === []);

    // Starea de după: zonele și tabelele.
    $continutZona = static function (string $parte) use ($dosarTest, $normalizeaza): array {
        $dosar = $dosarTest . '/zona-' . $parte . '/date';
        $cai = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dosar, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $cai[] = substr($f->getPathname(), strlen($dosar) + 1);
        }
        // În ordinea căilor, nu a directorului: două copii din _versiuni făcute în secunde diferite au, după înlocuirea
        // momentului, același nume, iar cea care rămâne trebuie să fie aceeași în ambele zone (altfel testul pica la întâmplare).
        sort($cai, SORT_STRING);
        $r = [];
        foreach ($cai as $cale) {
            $r[$normalizeaza($cale)] = (string) file_get_contents($dosar . '/' . $cale);
        }
        ksort($r);
        return $r;
    };
    $zv = $continutZona('vechi');
    $zn = $continutZona('nou');
    $verifica('B la final, aceleași ' . count($zn) . ' fișiere în cele două zone, cu același conținut (versiunile păstrate: bunny_versions_keep = 2)', $zv === $zn,
        json_encode([array_keys(array_diff_assoc($zv, $zn)), array_keys(array_diff_assoc($zn, $zv))]) ?: '');
    $starea = static function (PDO $db) use ($normalizeaza): array {
        return [
            'file_locks' => $db->query('SELECT storage, file_path, path_hash, admin_id, admin_email, note, origin FROM file_locks ORDER BY path_hash')->fetchAll(),
            'file_versions' => array_map(static fn (array $r): array => ['version_path' => $normalizeaza((string) $r['version_path'])] + $r,
                $db->query('SELECT file_path, path_hash, version_path, size_bytes, admin_id, admin_email FROM file_versions ORDER BY id')->fetchAll()),
            'bunny_protected_folders' => $db->query('SELECT folder_path, path_hash, hint, created_by, created_by_email FROM bunny_protected_folders ORDER BY id')->fetchAll(),
            // Deblocările (pe sesiune sau cheie) la fel; pauza după prea multe greșeli tot pe același folder, dar ținută acum pe
            // administrator (`admin:<id>`), nu pe cheie (`aplicatie:<id>`): diferența declarată a reviziei de securitate (M1).
            'bunny_folder_unlocks' => $db->query('SELECT who, folder_path, path_hash, greseli, unlocked_until IS NULL AS inchis, blocked_until IS NULL AS neblocat
                FROM bunny_folder_unlocks WHERE unlocked_until IS NOT NULL ORDER BY who, path_hash')->fetchAll(),
            // (rândul pauzei are acum cheia protecției, nu a căii: se compară folderul și numărul)
            'pauze' => $db->query('SELECT folder_path, greseli FROM bunny_folder_unlocks WHERE blocked_until IS NOT NULL ORDER BY folder_path')->fetchAll(),
            'admin_app_tokens' => $db->query('SELECT admin_id, name, token_hash, revoked_at, last_used_at IS NULL AS nefolosita, last_used_ip FROM admin_app_tokens
                ORDER BY id')->fetchAll(),
            'jurnal' => $db->query("SELECT action, context_json FROM admin_activity_log WHERE action LIKE 'bunny\\_%' ORDER BY id")->fetchAll(),
        ];
    };
    $sv = $starea($conectare($baze['vechi']));
    $sn = $starea($conectare($baze['nou']));
    foreach ($sv as $tabel => $randuri) {
        $verifica('B la final, ' . $tabel . ': aceleași ' . count($sn[$tabel]) . ' rânduri', $randuri === $sn[$tabel],
            json_encode([$randuri, $sn[$tabel]], JSON_UNESCAPED_UNICODE) ?: '');
    }
    // Cu momentul copiei din `_versiuni` înlocuit (cele două coduri pot cădea în secunde diferite).
    $cereri = static fn (string $parte): array => array_count_values(array_map($normalizeaza, file($dosarTest . '/zona-' . $parte . '/cereri.log',
        FILE_IGNORE_NEW_LINES) ?: []));
    $verifica('B aceleași cereri spre zonă (metoda și calea, de câte ori)', $cereri('vechi') == $cereri('nou'),
        json_encode([array_diff_assoc($cereri('vechi'), $cereri('nou')), array_diff_assoc($cereri('nou'), $cereri('vechi'))]) ?: '');

    // ── C: doar pe codul comun ──
    $scrie('');
    $scrie('C. Doar pe codul comun: pluginul oprit, adminul web, CSRF, rolul „Cloud user”');
    $r = $php('nou', 'tools/dev/licenta.php', ['biovitality', 'fisiere_cloud=oprit']);
    $verifica('licența Biovitality cu fisiere_cloud oprit', $r['cod'] === 0, $r['tot']);
    foreach (['GET /api/desktop/ping', 'GET /api/desktop/files', 'POST /api/desktop/checkout'] as $cerere) {
        [$metoda, $cale] = explode(' ', $cerere);
        $x = $cere('nou', $metoda, $cale, $tg, $metoda === 'POST' ? ['json' => ['path' => 'poze/logo.png']] : []);
        $j = json_decode($x['corp'], true);
        $verifica('C pluginul oprit: ' . $cerere . ' → 404 JSON al gărzii, cu `error` (ApiResponse.Error, arătat de aplicație)', $x['cod'] === 404
            && str_starts_with($x['tip'], 'application/json') && is_array($j) && ($j['ok'] ?? null) === false && ($j['error'] ?? '') === 'Pagina nu a fost găsită.',
            $x['cod'] . ' ' . $x['corp']);
    }
    $sesiune = static function (string $email) use ($porturi, $parolaAdmin, $dosarTest): array {
        $borcan = $dosarTest . '/cookies-' . md5($email . microtime()) . '.txt';
        // `$antete`: în plus (scriptul paginii: Accept: application/json, X-CSRF-Token; Sec-Fetch-Site).
        $c = static function (string $metoda, string $cale, array $campuri = [], array $antete = []) use ($porturi, $borcan): array {
            $h = curl_init('http://127.0.0.1:' . $porturi['nou'] . $cale);
            curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_COOKIEJAR => $borcan,
                CURLOPT_COOKIEFILE => $borcan, CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $antete]);
            if ($metoda === 'POST') {
                // Cu un fișier (CURLFile): multipart, ca formularul de urcare; altfel ca un formular obișnuit.
                $cuFisier = array_filter($campuri, static fn ($v): bool => $v instanceof CURLFile) !== [];
                curl_setopt($h, CURLOPT_POSTFIELDS, $cuFisier ? $campuri : http_build_query($campuri));
            }
            $tot = (string) curl_exec($h);
            $cod = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
            $marime = (int) curl_getinfo($h, CURLINFO_HEADER_SIZE);
            curl_close($h);
            $antetePrimite = substr($tot, 0, $marime);
            return ['cod' => $cod, 'corp' => substr($tot, $marime), 'location' => preg_match('/^Location: (.+)$/mi', $antetePrimite, $m) === 1 ? trim($m[1]) : '',
                'antete' => $antetePrimite];
        };
        $c('GET', '/admin/login');
        $c('POST', '/admin/login', ['email' => $email, 'password' => $parolaAdmin]);
        return [$c, $borcan];
    };
    $r = $php('nou', 'tools/dev/licenta.php', ['biovitality']);
    [$adm] = $sesiune('admin@exemplu.ro');
    $pagina = $adm('GET', '/admin/bunny?path=documente');
    $verifica('C /admin/bunny (Administrator General): 200, folderele zonei și formularele cu jetonul CSRF', $pagina['cod'] === 200
        && str_contains($pagina['corp'], 'Facturi-Noiembrie') && preg_match_all('/name="_csrf" value="[0-9a-f]{64}"/', $pagina['corp']) >= 5, (string) $pagina['cod']);
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $pagina['corp'], $m);
    $jeton = (string) ($m[1] ?? '');
    $x = $adm('POST', '/admin/bunny/folders', ['path' => 'documente', 'name' => 'fara-jeton']);
    $verifica('C un POST fără jeton (folder nou) e refuzat: înapoi la folder, nimic creat', $x['cod'] === 302 && str_contains($x['location'], '/admin/bunny?path=documente')
        && !is_dir($dosarTest . '/zona-nou/date/documente/fara-jeton'), $x['cod'] . ' ' . $x['location']);
    $x = $adm('POST', '/admin/bunny/folders', ['path' => 'documente', 'name' => 'cu-jeton', '_csrf' => $jeton]);
    $verifica('C cu jeton, folderul se creează (marcajul .bunny-folder)', $x['cod'] === 302 && is_file($dosarTest . '/zona-nou/date/documente/cu-jeton/.bunny-folder'));
    $x = $adm('POST', '/admin/bunny/app/tokens', ['name' => 'Laptop test']);
    $verifica('C o cheie de aplicație nouă fără jeton: refuzată', $x['cod'] === 302 && (int) $conectare($baze['nou'])->query("SELECT COUNT(*) FROM admin_app_tokens
        WHERE name = 'Laptop test'")->fetchColumn() === 0);
    $x = $adm('POST', '/admin/bunny/app/tokens', ['name' => 'Laptop test', '_csrf' => $jeton]);
    $pagina = $adm('GET', '/admin/bunny/app');
    $verifica('C cheia nouă se arată o dată (bvd_ + 48 hex), iar în bază rămâne doar amprenta ei', preg_match('/id="bunny-fresh-token">(bvd_[0-9a-f]{48})</',
        $pagina['corp'], $mt) === 1 && (int) $conectare($baze['nou'])->query("SELECT COUNT(*) FROM admin_app_tokens WHERE name = 'Laptop test' AND token_hash = "
        . $conectare($baze['nou'])->quote(hash('sha256', $mt[1] ?? '')))->fetchColumn() === 1 && !str_contains($adm('GET', '/admin/bunny/app')['corp'], $mt[1] ?? 'x'));
    $x = $cere('nou', 'GET', '/api/desktop/ping', (string) ($mt[1] ?? ''));
    $verifica('C cheia nouă merge în aplicație', $x['cod'] === 200);
    foreach (['/admin/settings/bunny' => 'Activează integrarea bunny.net', '/admin/gallery' => 'Fișiere bunny.net'] as $cale => $semn) {
        $p = $adm('GET', $cale);
        $verifica('C ' . $cale . ': 200, „' . $semn . '”', $p['cod'] === 200 && str_contains($p['corp'], $semn));
    }
    $p = $adm('GET', '/admin/settings/bunny');
    $verifica('C Setări → bunny.net nu arată parola zonei, doar ultimele 4 caractere', !str_contains($p['corp'], $cheieZona) && str_contains($p['corp'], '••••••test'));
    $x = $adm('POST', '/admin/settings/bunny', ['action' => 'save', 'bunny_enabled' => '1', 'bunny_storage_zone' => $zona, 'bunny_timeout' => '20']);
    $verifica('C Setări → bunny.net fără jeton: refuzat, nimic salvat', $x['cod'] === 302 && (string) $conectare($baze['nou'])->query("SELECT `value` FROM settings
        WHERE `key` = 'bunny_versions_keep'")->fetchColumn() === '2');

    [$cloud] = $sesiune('cloud@exemplu.ro');
    $p = $cloud('GET', '/admin');
    $verifica('C „Cloud user” după logare: nu vede Acasă, e trimis la /admin/bunny', $p['cod'] === 302 && str_ends_with($p['location'], '/admin/bunny'), $p['cod'] . ' '
        . $p['location']);
    $p = $cloud('GET', '/admin/bunny');
    $verifica('C „Cloud user”: /admin/bunny 200, meniul fără altceva în afară de bunny.net', $p['cod'] === 200 && !str_contains($p['corp'], 'href="/admin/products"')
        && !str_contains($p['corp'], 'href="/admin/settings/admins"'));
    foreach (['/admin/products', '/admin/settings/admins', '/admin/settings/bunny', '/admin/orders'] as $cale) {
        $p = $cloud('GET', $cale);
        $verifica('C „Cloud user”: ' . $cale . ' refuzat (302 la /admin/bunny)', $p['cod'] === 302 && str_ends_with($p['location'], '/admin/bunny'), $p['cod'] . ' ' . $p['location']);
    }
    $p = $cloud('GET', '/admin/bunny?path=documente');
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $p['corp'], $m);
    $jetonCloud = (string) ($m[1] ?? '');
    $dbNou = $conectare($baze['nou']);
    $dbNou->prepare('INSERT INTO bunny_protected_folders (folder_path, path_hash, password_hash, hint) VALUES (?, ?, ?, NULL)')
        ->execute(['poze', hash('sha256', 'folder:poze'), password_hash('parola-pozelor', PASSWORD_DEFAULT)]);
    $p = $cloud('GET', '/admin/bunny?path=poze');
    $verifica('C adminul web: folderul cu parolă arată poarta, fără numele fișierelor', $p['cod'] === 200 && str_contains($p['corp'], 'are parolă')
        && !str_contains($p['corp'], 'logo.png'));
    for ($i = 1; $i <= 5; $i++) {
        $cloud('POST', '/admin/bunny/folders/unlock', ['target' => 'poze', 'path' => 'poze', 'password' => 'gresit', '_csrf' => $jetonCloud]);
    }
    $p = $cloud('GET', '/admin/bunny?path=poze');
    $verifica('C adminul web: după 5 parole greșite, pauza (fără formular)', str_contains($p['corp'], 'Prea multe încercări greșite') && !str_contains($p['corp'],
        'action="/admin/bunny/folders/unlock"'));
    $jurnal = (int) $dbNou->query("SELECT COUNT(*) FROM admin_activity_log WHERE action = 'bunny_folder_unlock_failed'")->fetchColumn();
    $verifica('C fiecare încercare greșită e în Jurnal activitate (bunny_folder_unlock_failed): ' . $jurnal, $jurnal >= 5 + 5);
    $randuri = $dbNou->query("SELECT password_hash FROM bunny_protected_folders")->fetchAll(PDO::FETCH_COLUMN);
    $verifica('C parolele folderelor stau doar ca password_hash (niciun text clar)', $randuri !== [] && array_filter($randuri, static fn ($h): bool
        => password_get_info((string) $h)['algo'] === null) === [] && !in_array('parola-pozelor', $randuri, true));

    // ── D: revizia de securitate (doar pe codul comun; docs/PLUGINURI.md, „Fișiere în cloud” → „Ce s-a strâns după revizie”) ──
    $scrie('');
    $scrie('D. Revizia de securitate: arhiva, literele mari, folderele din folder, frâna pe administrator, cheile, Galeria, CDN-ul');
    $zonaNou = $dosarTest . '/zona-nou/date';
    $versiuneSecreta = '_versiuni/secret/plan.png/20260101-000000-plan.png';
    $numeCiudat = "x'-alert(1)-'";
    foreach (['secret/plan.png' => "\x89PNG-secret\n", 'secret/sub/x.txt' => "x\n", $versiuneSecreta => "\x89PNG-secret-v0\n", 'public/a.png' => "\x89PNG-a\n",
        'public/' . $numeCiudat . '/.bunny-folder' => "bunny\n", 'arhiva-proiecte/intern/doc.txt' => "doc\n", 'proiecte/p.txt' => "p\n",
        'proiecte/public2/.bunny-folder' => "bunny\n"] as $cale => $continut) {
        @mkdir(dirname($zonaNou . '/' . $cale), 0770, true);
        file_put_contents($zonaNou . '/' . $cale, $continut);
    }
    $protejeaza = $dbNou->prepare('INSERT INTO bunny_protected_folders (folder_path, path_hash, password_hash, hint) VALUES (?, ?, ?, NULL)');
    foreach (['secret' => 'parola-secret', 'arhiva-proiecte/intern' => 'parola-intern', 'proiecte' => 'parola-proiecte'] as $folder => $parolaF) {
        $protejeaza->execute([$folder, hash('sha256', 'folder:' . $folder), password_hash($parolaF, PASSWORD_DEFAULT)]);
    }
    $idAdmin = static fn (string $email): int => (int) $dbNou->query('SELECT id FROM admins WHERE email = ' . $dbNou->quote($email))->fetchColumn();
    $nou = static fn (string $metoda, string $cale, ?string $token, array $optiuni = []): array => $cere('nou', $metoda, $cale, $token, $optiuni);
    $j = static fn (array $r): array => is_array($x = json_decode($r['corp'], true)) ? $x : [];

    // H1: copiile din _versiuni sunt păzite ca originalul și nu apar cât folderul e închis.
    $r = $nou('GET', '/api/desktop/files?path=_versiuni', $tm);
    $numeFoldere = array_column($j($r)['folders'] ?? [], 'name');
    $verifica('D H1 aplicația: în _versiuni nu apare „secret” (folder cu parolă închis), apare „documente”', $r['cod'] === 200
        && !in_array('secret', $numeFoldere, true) && in_array('documente', $numeFoldere, true), $r['corp']);
    $r = $nou('GET', '/api/desktop/files?path=_versiuni/secret', $tm);
    $verifica('D H1 aplicația: _versiuni/secret → 423, folderul „secret”', $r['cod'] === 423 && ($j($r)['folder'] ?? '') === 'secret', $r['corp']);
    $r = $nou('GET', '/api/desktop/download?path=' . rawurlencode($versiuneSecreta), $tm);
    $verifica('D H1 aplicația: descărcarea unei copii din _versiuni/secret → 423', $r['cod'] === 423, $r['cod'] . ' ' . mb_substr($r['corp'], 0, 200));
    // Literele mari nu ocolesc parola.
    $r = $nou('GET', '/api/desktop/download?path=SECRET/plan.png', $tm);
    $r2 = $nou('GET', '/api/desktop/files?path=Secret/sub', $tm);
    $verifica('D aplicația: SECRET/plan.png și Secret/sub tot închise (423)', $r['cod'] === 423 && $r2['cod'] === 423, $r['corp'] . ' ' . $r2['corp']);
    // M3: un folder cu un subfolder cu parolă închis nu se șterge.
    $r = $nou('POST', '/api/desktop/delete', $tm, ['json' => ['path' => 'arhiva-proiecte', 'type' => 'folder']]);
    $verifica('D M3 aplicația: ștergerea unui folder cu un subfolder cu parolă închis → 423 (subfolderul), nimic șters', $r['cod'] === 423
        && ($j($r)['folder'] ?? '') === 'arhiva-proiecte/intern' && is_file($zonaNou . '/arhiva-proiecte/intern/doc.txt'), $r['corp']);
    // L4: nimic scris de mână în _versiuni.
    $arhiva = [
        'fișier nou în _versiuni' => ['POST', '/api/desktop/upload-new', ['multipart' => ['path' => '_versiuni', 'file' => ['x.txt', "x\n"]]]],
        'folder nou în _versiuni' => ['POST', '/api/desktop/folders', ['json' => ['path' => '_versiuni', 'name' => 'nou']]],
        'folder nou „_Versiuni” în rădăcină' => ['POST', '/api/desktop/folders', ['json' => ['path' => '', 'name' => '_Versiuni']]],
        'folderul public redenumit „_versiuni”' => ['POST', '/api/desktop/rename', ['json' => ['path' => 'public', 'new_name' => '_versiuni', 'type' => 'folder']]],
        'redenumirea unei copii din _versiuni' => ['POST', '/api/desktop/rename', ['json' => ['path' => '_versiuni/documente/preturi.xlsx/x.xlsx',
            'new_name' => 'y.xlsx', 'type' => 'file']]],
    ];
    foreach ($arhiva as $eticheta => [$metoda, $cale, $optiuni]) {
        $r = $nou($metoda, $cale, $tg, $optiuni);
        $verifica('D L4 aplicația: ' . $eticheta . ' → 409 „archive”', $r['cod'] === 409 && ($j($r)['reason'] ?? '') === 'archive', $r['cod'] . ' ' . $r['corp']);
    }
    $copiaPreluata = '_versiuni/documente/preturi.xlsx/de-salvat.xlsx';
    $nou('POST', '/api/desktop/checkout', $tg, ['json' => ['path' => $copiaPreluata, 'note' => '']]);
    $r = $nou('POST', '/api/desktop/upload', $tg, ['multipart' => ['path' => $copiaPreluata, 'release' => '1', 'file' => ['x.xlsx', "x\n"]]]);
    $nou('POST', '/api/desktop/release', $tg, ['json' => ['path' => $copiaPreluata, 'force' => '0']]);
    $verifica('D L4 aplicația: salvarea peste o copie din _versiuni (preluată) → 409 „archive”, nimic scris', $r['cod'] === 409
        && ($j($r)['reason'] ?? '') === 'archive' && !is_file($zonaNou . '/' . $copiaPreluata) && !is_dir($zonaNou . '/_versiuni/nou')
        && !is_dir($zonaNou . '/_Versiuni'), $r['corp']);

    // M1: greșelile se numără pe administrator și folder, nu pe cheie.
    $tm2 = 'bvd_' . substr(hash('sha256', 'test-fisiere-cloud:tok-magazin-2'), 0, 48);
    $dbNou->prepare('INSERT INTO admin_app_tokens (admin_id, name, token_hash) VALUES (?, ?, ?)')->execute([$idAdmin('magazin@exemplu.ro'), 'Al doilea',
        hash('sha256', $tm2)]);
    for ($i = 1; $i <= 5; $i++) {
        $nou('POST', '/api/desktop/folders/unlock', $tm, ['json' => ['path' => 'secret', 'password' => 'gresit' . $i]]);
    }
    $r = $nou('POST', '/api/desktop/folders/unlock', $tm2, ['json' => ['path' => 'secret', 'password' => 'parola-secret']]);
    $verifica('D M1 după 5 greșeli cu o cheie, a doua cheie a aceluiași administrator e oprită și cu parola bună (throttled)', $r['cod'] === 403
        && ($j($r)['reason'] ?? '') === 'throttled', $r['corp']);
    $r = $nou('GET', '/api/desktop/files?path=secret', $tm2);
    $verifica('D M1 423 arată pauza administratorului (wait_minutes > 0)', $r['cod'] === 423 && (int) ($j($r)['wait_minutes'] ?? 0) > 0, $r['corp']);
    // Zece încercări trimise deodată (serverul are 4 lucrători): cel mult 5 verificate.
    $multi = curl_multi_init();
    $manere = [];
    for ($i = 0; $i < 10; $i++) {
        $h = curl_init('http://127.0.0.1:' . $porturi['nou'] . '/api/desktop/folders/unlock');
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['path' => 'proiecte', 'password' => 'gresit-' . $i]),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tb, 'Content-Type: application/json']]);
        curl_multi_add_handle($multi, $h);
        $manere[] = $h;
    }
    do {
        $stare = curl_multi_exec($multi, $active);
        if ($active) {
            curl_multi_select($multi, 1.0);
        }
    } while ($active && $stare === CURLM_OK);
    $motive = [];
    foreach ($manere as $h) {
        $motive[] = (string) (json_decode((string) curl_multi_getcontent($h), true)['reason'] ?? '?');
        curl_multi_remove_handle($multi, $h);
        curl_close($h);
    }
    curl_multi_close($multi);
    $numarate = array_count_values($motive);
    $verifica('D M1 10 parole greșite trimise deodată: cel mult 5 verificate (wrong_password), restul „throttled”: ' . json_encode($numarate),
        ($numarate['wrong_password'] ?? 0) <= 5 && ($numarate['wrong_password'] ?? 0) + ($numarate['throttled'] ?? 0) === 10);

    // M5: lista folderelor cu parolă nu se poate citi → totul închis.
    $dbNou->exec('RENAME TABLE bunny_protected_folders TO bunny_protected_folders_ascuns');
    $r = $nou('GET', '/api/desktop/files?path=public', $tg);
    $r2 = $nou('POST', '/api/desktop/folders/unlock', $tg, ['json' => ['path' => 'secret', 'password' => 'parola-secret']]);
    $pg = $adm('GET', '/admin/bunny?path=public');
    $dbNou->exec('RENAME TABLE bunny_protected_folders_ascuns TO bunny_protected_folders');
    $verifica('D M5 parolele nu se pot citi: aplicația primește 503 (lista și deblocarea), adminul „Nu pot verifica acum parolele”, fără fișiere',
        $r['cod'] === 503 && str_contains($r['corp'], 'Nu pot verifica') && $r2['cod'] === 503 && $pg['cod'] === 200
        && str_contains($pg['corp'], 'Nu pot verifica acum parolele') && !str_contains($pg['corp'], 'a.png'), $r['cod'] . ' ' . $r['corp'] . ' / ' . $r2['corp']);

    // Adminul web: sesiuni noi (magazin, blog), jetonul fiecăreia.
    $jetonDin = static function (callable $c, string $cale = '/admin/bunny'): string {
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $c('GET', $cale)['corp'], $m);
        return (string) ($m[1] ?? '');
    };
    [$mag] = $sesiune('magazin@exemplu.ro');
    $jMag = $jetonDin($mag);
    [$blog] = $sesiune('blog@exemplu.ro');
    $jBlog = $jetonDin($blog);
    $jAdm = $jetonDin($adm);
    $p = $mag('GET', '/admin/bunny?path=secret');
    $verifica('D M1 adminul web: pauza magazinului (pusă din aplicație) se vede și în browser', str_contains($p['corp'], 'Prea multe încercări greșite'));

    // H1 în browser.
    $p = $mag('GET', '/admin/bunny?path=_versiuni');
    $p2 = $mag('GET', '/admin/bunny?path=_versiuni/secret');
    $x = $mag('GET', '/admin/bunny/download?path=' . rawurlencode($versiuneSecreta));
    $verifica('D H1 adminul web: _versiuni fără „secret”, _versiuni/secret arată poarta, descărcarea copiei refuzată (302, fără conținut)',
        $p['cod'] === 200 && str_contains($p['corp'], 'bunny-folder-name">documente<') && !str_contains($p['corp'], 'bunny-folder-name">secret<')
        && str_contains($p2['corp'], 'are parolă') && !str_contains($p2['corp'], 'plan.png')
        && $x['cod'] === 302 && !str_contains($x['corp'], 'PNG-secret'));
    $p = $adm('GET', '/admin/bunny?path=_versiuni/documente');
    $verifica('D L4 adminul web: în _versiuni fără „Folder nou”, „Urcă fișiere”, „Preia”, „Redenumește”', $p['cod'] === 200
        && !str_contains($p['corp'], 'id="bunny-open-upload-modal"') && !str_contains($p['corp'], 'data-action="bunny-checkout"' . "\n")
        && !str_contains($p['corp'], 'data-action="bunny-rename"' . "\n"));

    // H2: parola unui subfolder doar cu folderele de deasupra deschise; doar pe foldere; parola actuală prin aceeași frână.
    $protectie = static fn (string $tinta): int => (int) $dbNou->query('SELECT COUNT(*) FROM bunny_protected_folders WHERE folder_path = '
        . $dbNou->quote($tinta))->fetchColumn();
    $mag('POST', '/admin/bunny/folders/protect', ['path' => 'proiecte', 'target' => 'proiecte/public2', 'password' => 'parola-mea-1',
        'password_confirm' => 'parola-mea-1', '_csrf' => $jMag]);
    $p = $mag('GET', '/admin/bunny');
    $verifica('D H2 cu „proiecte” închis, magazinul nu poate pune parolă pe proiecte/public2', $protectie('proiecte/public2') === 0
        && str_contains($p['corp'], 'de deasupra are parolă'));
    $adm('POST', '/admin/bunny/folders/protect', ['path' => 'public', 'target' => 'public/a.png', 'password' => 'parola-mea-1',
        'password_confirm' => 'parola-mea-1', '_csrf' => $jAdm]);
    $p = $adm('GET', '/admin/bunny');
    $verifica('D H2 parola nu se pune pe un fișier (nici de Administratorul General)', $protectie('public/a.png') === 0
        && str_contains($p['corp'], 'doar pe un folder'));
    $mag('POST', '/admin/bunny/folders/unlock', ['target' => 'proiecte', 'path' => 'proiecte', 'password' => 'parola-proiecte', '_csrf' => $jMag]);
    $mag('POST', '/admin/bunny/folders/protect', ['path' => 'proiecte', 'target' => 'proiecte/public2', 'password' => 'parola-mea-1',
        'password_confirm' => 'parola-mea-1', '_csrf' => $jMag]);
    $verifica('D H2 după deblocarea lui „proiecte”, parola pe proiecte/public2 se pune', $protectie('proiecte/public2') === 1);
    for ($i = 1; $i <= 5; $i++) {
        $mag('POST', '/admin/bunny/folders/unprotect', ['path' => 'proiecte', 'target' => 'proiecte/public2', 'current_password' => 'gresit' . $i,
            '_csrf' => $jMag]);
    }
    $mag('POST', '/admin/bunny/folders/unprotect', ['path' => 'proiecte', 'target' => 'proiecte/public2', 'current_password' => 'parola-mea-1',
        '_csrf' => $jMag]);
    $p = $mag('GET', '/admin/bunny?path=proiecte');
    $verifica('D H2 scoaterea parolei: după 5 parole actuale greșite, nici cea bună nu mai trece (aceeași frână ca deblocarea)',
        $protectie('proiecte/public2') === 1 && str_contains($p['corp'], 'Prea multe încercări greșite'));

    // M2 + L5: Galeria și adresele CDN.
    $adm('POST', '/admin/bunny/folders/unlock', ['target' => 'secret', 'path' => 'secret', 'password' => 'parola-secret', '_csrf' => $jAdm]);
    $p = $adm('GET', '/admin/bunny?path=secret');
    $p2 = $adm('GET', '/admin/bunny?path=public');
    $verifica('D L5 în „secret” (deschis) fără adrese CDN și miniaturi de pe CDN; în „public” cu ele', $p['cod'] === 200 && str_contains($p['corp'], 'plan.png')
        && !str_contains($p['corp'], 'cdn.exemplu.invalid') && str_contains($p2['corp'], 'https://cdn.exemplu.invalid/public/a.png'));
    $p = $adm('GET', '/admin/bunny?path=_versiuni');
    $verifica('D H1 cu „secret” deschis, Administratorul General vede _versiuni/secret', str_contains($p['corp'], 'bunny-folder-name">secret<'));
    $x = $adm('POST', '/admin/bunny/import', ['path' => 'public', 'folder_id' => '', '_csrf' => $jAdm, 'paths' => ['secret/plan.png', $versiuneSecreta,
        'SECRET/plan.png', 'public/a.png']]);
    $galerie = $dbNou->query("SELECT image_url FROM gallery_images WHERE image_url LIKE 'https://cdn.exemplu.invalid/%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $p = $adm('GET', '/admin/bunny?path=public');
    $verifica('D M2 trimiterea în Galerie: fiecare cale verificată; ce e în „secret” (deschis sau nu, și copia din _versiuni, și SECRET/…) rămâne, '
        . 'public/a.png pleacă', $galerie === ['https://cdn.exemplu.invalid/public/a.png'] && str_contains($p['corp'], 'într-un folder cu parolă'),
        json_encode($galerie));

    // M4: confirm() fără ieșire din șirul JS (numele folderului, emailul din lacăt).
    $dbNou->prepare("INSERT INTO file_locks (storage, file_path, path_hash, admin_id, admin_email, note, origin, locked_at, expires_at)
        VALUES ('bunny', 'public/a.png', ?, ?, ?, '', 'web', NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY))")
        ->execute([hash('sha256', 'bunny:public/a.png'), $idAdmin('blog@exemplu.ro'), "o'brien\"<b>@exemplu.ro"]);
    $p = $adm('GET', '/admin/bunny?path=public');
    $verifica('D M4 confirm(): numele folderului și emailul din lacăt ca JSON (\\u0027, \\u0022, \\u003C), nu ca text care închide șirul',
        str_contains($p['corp'], 'confirm(&quot;Ștergi folderul „x\\u0027-alert(1)-\\u0027”') && str_contains($p['corp'], 'o\\u0027brien\\u0022\\u003Cb\\u003E@')
        && !str_contains($p['corp'], "confirm('Ștergi folderul „x") && !str_contains($p['corp'], "preluat de o&#039;brien"));

    // L4 în browser.
    $adm('POST', '/admin/bunny/folders', ['path' => '_versiuni', 'name' => 'de-mana', '_csrf' => $jAdm]);
    $adm('POST', '/admin/bunny/rename', ['path' => '', 'target' => 'public', 'new_name' => '_versiuni', 'type' => 'folder', '_csrf' => $jAdm]);
    $p = $adm('GET', '/admin/bunny');
    $verifica('D L4 adminul web: folder nou în _versiuni și redenumirea spre „_versiuni” refuzate', !is_dir($zonaNou . '/_versiuni/de-mana')
        && is_dir($zonaNou . '/public') && str_contains($p['corp'], 'se completează singur'));

    // L3 + L6: limita de 64 MB și cererea peste post_max_size (90M aici).
    $mare = $dosarTest . '/mare.bin';
    $foarteMare = $dosarTest . '/foarte-mare.bin';
    foreach ([$mare => 65, $foarteMare => 95] as $fisier => $mb) {
        $f = fopen($fisier, 'wb');
        ftruncate($f, $mb * 1024 * 1024);
        fclose($f);
    }
    $x = $adm('POST', '/admin/bunny/upload', ['path' => 'public', '_csrf' => $jAdm, 'files[0]' => new CURLFile($mare, 'application/octet-stream', 'mare.bin')]);
    $p = $adm('GET', '/admin/bunny?path=public');
    $verifica('D L3 un fișier de 65 MB din browser: refuzat, „Fișierul e prea mare” (64 MB), nimic urcat', $x['cod'] === 302
        && str_contains($p['corp'], 'Fișierul e prea mare') && !is_file($zonaNou . '/public/mare.bin'));
    $x = $adm('POST', '/admin/bunny/upload', ['path' => 'public', '_csrf' => $jAdm, 'files[0]' => new CURLFile($foarteMare, 'application/octet-stream',
        'foarte-mare.bin')]);
    $p = $adm('GET', '/admin/bunny');
    $verifica('D L6 o cerere peste post_max_size: „Fișierul e prea mare”, nu „Sesiunea formularului a expirat”', $x['cod'] === 302
        && str_contains($p['corp'], 'Fișierul e prea mare') && !str_contains($p['corp'], 'Sesiunea formularului a expirat'), $x['cod'] . ' ' . $x['location']);
    @unlink($mare);
    @unlink($foarteMare);

    // L1: parola zonelor detectate nu ajunge în pagină și nu se ia din formular.
    $p = $adm('GET', '/admin/settings/bunny');
    $adm('POST', '/admin/settings/bunny/use-zone', ['zone_index' => '0', 'zone_name' => 'zona-straina', 'zone_password' => 'parola-straina', '_csrf' => $jAdm]);
    $verifica('D L1 Setări: fără zone_password în pagină; „Folosește zona” nu ia numele și parola din formular (fără zone detectate în sesiune, refuzat)',
        !str_contains($p['corp'], 'zone_password') && (string) $dbNou->query("SELECT `value` FROM settings WHERE `key` = 'bunny_storage_zone'")->fetchColumn()
        === $zona);

    // Cheile de aplicație: plafonul și Administratorul General.
    $cheie = $dbNou->prepare('INSERT INTO admin_app_tokens (admin_id, name, token_hash) VALUES (?, ?, ?)');
    $idBlog = $idAdmin('blog@exemplu.ro');
    $activeBlog = static fn (): int => (int) $dbNou->query('SELECT COUNT(*) FROM admin_app_tokens WHERE revoked_at IS NULL AND admin_id = ' . $idBlog)->fetchColumn();
    for ($i = $activeBlog(); $i < 10; $i++) {
        $cheie->execute([$idBlog, 'Calculator ' . $i, hash('sha256', 'cheie-blog-' . $i)]);
    }
    $blog('POST', '/admin/bunny/app/tokens', ['name' => 'A unsprezecea', '_csrf' => $jBlog]);
    $p = $blog('GET', '/admin/bunny/app');
    $verifica('D cheile: cu 10 chei active, a unsprezecea e refuzată, cu mesaj', $activeBlog() === 10 && str_contains($p['corp'], 'Ai deja 10 chei active'));
    $idCheieBlog = (int) $dbNou->query("SELECT id FROM admin_app_tokens WHERE admin_id = " . $idBlog . " AND revoked_at IS NULL ORDER BY id DESC LIMIT 1")
        ->fetchColumn();
    $mag('POST', '/admin/bunny/app/tokens/revoke', ['token_id' => (string) $idCheieBlog, '_csrf' => $jMag]);
    $verifica('D cheile: magazinul nu poate retrage cheia altcuiva', $activeBlog() === 10);
    $p = $adm('GET', '/admin/bunny/app');
    $adm('POST', '/admin/bunny/app/tokens/revoke', ['token_id' => (string) $idCheieBlog, '_csrf' => $jAdm]);
    $verifica('D cheile: Administratorul General vede cheile celorlalți (cu emailul) și o retrage pe a blogului', str_contains($p['corp'],
        'Cheile celorlalți administratori') && str_contains($p['corp'], 'blog@exemplu.ro') && $activeBlog() === 9);

    // Redenumirea unui folder (a doua revizie): subfolderele cu parolă închise, literele mari, numărătoarea greșelilor.
    foreach (['numarat/f.txt' => "f\n", 'ARHIVA-PROIECTE/x.txt' => "x\n"] as $cale => $continut) {
        @mkdir(dirname($zonaNou . '/' . $cale), 0770, true);
        file_put_contents($zonaNou . '/' . $cale, $continut);
    }
    $protejeaza->execute(['numarat', hash('sha256', 'folder:numarat'), password_hash('parola-numarat', PASSWORD_DEFAULT)]);
    $protectiiSub = static fn (string $prefix): array => $dbNou->query('SELECT folder_path FROM bunny_protected_folders WHERE folder_path LIKE '
        . $dbNou->quote($prefix . '%') . ' ORDER BY folder_path')->fetchAll(PDO::FETCH_COLUMN);
    $r = $nou('POST', '/api/desktop/rename', $tm, ['json' => ['path' => 'arhiva-proiecte', 'new_name' => 'ap-mutat', 'type' => 'folder']]);
    $verifica('D redenumire aplicația: un folder cu un subfolder cu parolă închis → 423 (subfolderul), nimic mutat', $r['cod'] === 423
        && ($j($r)['folder'] ?? '') === 'arhiva-proiecte/intern' && is_file($zonaNou . '/arhiva-proiecte/intern/doc.txt') && !is_dir($zonaNou . '/ap-mutat'),
        $r['corp']);
    $mag('POST', '/admin/bunny/rename', ['path' => '', 'target' => 'arhiva-proiecte', 'new_name' => 'ap-mutat', 'type' => 'folder', '_csrf' => $jMag]);
    $p = $mag('GET', '/admin/bunny');
    $verifica('D redenumire browser: același refuz, cu mesaj', !is_dir($zonaNou . '/ap-mutat') && str_contains($p['corp'], 'subfolder cu parolă'));
    $r = $nou('POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'ARHIVA-PROIECTE', 'new_name' => 'mare-mutat', 'type' => 'folder']]);
    $verifica('D redenumirea lui „ARHIVA-PROIECTE” (alt folder, aceleași litere) cu arhiva-proiecte/intern închis: tot 423', $r['cod'] === 423, $r['corp']);
    $nou('POST', '/api/desktop/folders/unlock', $tg, ['json' => ['path' => 'arhiva-proiecte/intern', 'password' => 'parola-intern']]);
    $r = $nou('POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'ARHIVA-PROIECTE', 'new_name' => 'mare-mutat', 'type' => 'folder']]);
    $r2 = $nou('GET', '/api/desktop/files?path=arhiva-proiecte/intern', $tm);
    $verifica('D cu el deschis, „ARHIVA-PROIECTE” → „mare-mutat” se face, dar protecția lui arhiva-proiecte/intern rămâne pe loc (mutarea e '
        . 'literă cu literă) și folderul rămâne închis pentru ceilalți', $r['cod'] === 200 && is_file($zonaNou . '/mare-mutat/x.txt')
        && $protectiiSub('arhiva-proiecte') === ['arhiva-proiecte/intern'] && $protectiiSub('mare-mutat') === [] && $r2['cod'] === 423, $r['corp']
        . ' ' . json_encode([$protectiiSub('arhiva-proiecte'), $protectiiSub('mare-mutat')]));
    for ($i = 1; $i <= 5; $i++) {
        $nou('POST', '/api/desktop/folders/unlock', $tb, ['json' => ['path' => 'numarat', 'password' => 'gresit' . $i]]);
    }
    $nou('POST', '/api/desktop/folders/unlock', $tg, ['json' => ['path' => 'numarat', 'password' => 'parola-numarat']]);
    $r = $nou('POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'numarat', 'new_name' => 'numarat-2', 'type' => 'folder']]);
    $r2 = $nou('POST', '/api/desktop/folders/unlock', $tb, ['json' => ['path' => 'numarat-2', 'password' => 'parola-numarat']]);
    $verifica('D numărătoarea greșelilor ține de protecție, nu de cale: după 5 greșeli ale blogului, redenumirea „numarat” → „numarat-2” nu-i '
        . 'dă încercări noi (throttled și cu parola bună)', $r['cod'] === 200 && $r2['cod'] === 403 && ($j($r2)['reason'] ?? '') === 'throttled',
        $r['corp'] . ' ' . $r2['corp']);

    // ── E: copiile din `_versiuni` ale unui folder cu parolă, la redenumire și la ștergere (gaura din revizia mutării) ──
    $scrie('');
    $scrie('E. Copiile din _versiuni ale unui folder cu parolă rămân păzite după redenumire și se șterg cu el');
    $copie = static function (string $fisier, string $stamp) use ($dbNou, $zonaNou, $idAdmin): string {
        $cale = '_versiuni/' . $fisier . '/' . $stamp . '-' . basename($fisier);
        @mkdir(dirname($zonaNou . '/' . $cale), 0770, true);
        file_put_contents($zonaNou . '/' . $cale, 'copie-veche ' . $fisier . "\n");
        $dbNou->prepare("INSERT INTO file_versions (storage, file_path, path_hash, version_path, size_bytes, admin_id, admin_email)
            VALUES ('bunny', ?, ?, ?, 12, ?, 'admin@exemplu.ro')")->execute([$fisier, hash('sha256', 'bunny:' . $fisier), $cale, $idAdmin('admin@exemplu.ro')]);
        return $cale;
    };
    $versiuniDin = static fn (string $prefix): array => array_values(array_filter($dbNou->query('SELECT version_path FROM file_versions ORDER BY id')
        ->fetchAll(PDO::FETCH_COLUMN), static fn ($v): bool => str_starts_with((string) $v, '_versiuni/' . $prefix . '/')));
    foreach (['taine/plan.txt' => "plan\n", 'taine/sub/nota.txt' => "nota\n", 'taine-app/x.txt' => "x\n", 'taine-sters/y.txt' => "y\n"] as $cale => $continut) {
        @mkdir(dirname($zonaNou . '/' . $cale), 0770, true);
        file_put_contents($zonaNou . '/' . $cale, $continut);
    }
    foreach (['taine' => 'parola-taine', 'taine-app' => 'parola-taine-app', 'taine-sters' => 'parola-taine-sters'] as $folder => $parolaF) {
        $protejeaza->execute([$folder, hash('sha256', 'folder:' . $folder), password_hash($parolaF, PASSWORD_DEFAULT)]);
    }
    $c1 = $copie('taine/plan.txt', '20260101-000000');
    $c2 = $copie('taine/sub/nota.txt', '20260101-000001');
    $c3 = $copie('taine-app/x.txt', '20260101-000002');
    $c4 = $copie('taine-sters/y.txt', '20260101-000003');
    $adm('POST', '/admin/bunny/folders/unlock', ['target' => 'taine', 'path' => 'taine', 'password' => 'parola-taine', '_csrf' => $jAdm]);
    $adm('POST', '/admin/bunny/rename', ['path' => '', 'target' => 'taine', 'new_name' => 'taine-noi', 'type' => 'folder', '_csrf' => $jAdm]);
    $nouaCopie = '_versiuni/taine-noi/plan.txt/20260101-000000-plan.txt';
    $x = $mag('GET', '/admin/bunny/download?path=' . rawurlencode($nouaCopie));
    $p = $mag('GET', '/admin/bunny?path=_versiuni');
    $verifica('E redenumirea din browser a unui folder cu parolă: copiile lui din _versiuni merg după el (și subfolderul), evidența la fel, '
        . 'iar sub numele nou rămân închise pentru ceilalți', is_file($zonaNou . '/taine-noi/plan.txt') && !file_exists($zonaNou . '/' . $c1)
        && !is_dir($zonaNou . '/_versiuni/taine') && is_file($zonaNou . '/' . $nouaCopie)
        && is_file($zonaNou . '/_versiuni/taine-noi/sub/nota.txt/20260101-000001-nota.txt') && $versiuniDin('taine') === []
        && $versiuniDin('taine-noi') === [$nouaCopie, '_versiuni/taine-noi/sub/nota.txt/20260101-000001-nota.txt']
        && $x['cod'] === 302 && !str_contains($x['corp'], 'copie-veche') && !str_contains($p['corp'], 'bunny-folder-name">taine'),
        json_encode([$versiuniDin('taine'), $versiuniDin('taine-noi'), $x['cod']]) . ' ' . $c2);
    $nou('POST', '/api/desktop/folders/unlock', $tg, ['json' => ['path' => 'taine-app', 'password' => 'parola-taine-app']]);
    $r = $nou('POST', '/api/desktop/rename', $tg, ['json' => ['path' => 'taine-app', 'new_name' => 'taine-app-2', 'type' => 'folder']]);
    $r2 = $nou('GET', '/api/desktop/download?path=' . rawurlencode('_versiuni/taine-app-2/x.txt/20260101-000002-x.txt'), $tm);
    $verifica('E redenumirea din aplicație: la fel (copia sub numele nou, 423 pentru altă cheie)', $r['cod'] === 200 && !file_exists($zonaNou . '/' . $c3)
        && is_file($zonaNou . '/_versiuni/taine-app-2/x.txt/20260101-000002-x.txt') && $r2['cod'] === 423, $r['corp'] . ' ' . $r2['cod']);
    $adm('POST', '/admin/bunny/folders/unlock', ['target' => 'taine-sters', 'path' => 'taine-sters', 'password' => 'parola-taine-sters', '_csrf' => $jAdm]);
    $adm('POST', '/admin/bunny/delete', ['path' => '', 'target' => 'taine-sters', 'type' => 'folder', '_csrf' => $jAdm]);
    $verifica('E ștergerea unui folder cu parolă îi șterge și copiile din _versiuni (cu evidența): nimic nu rămâne deschis', !is_dir($zonaNou . '/taine-sters')
        && !file_exists($zonaNou . '/' . $c4) && !is_dir($zonaNou . '/_versiuni/taine-sters') && $versiuniDin('taine-sters') === []);

    // ── F: urcarea din scriptul paginii (fișierele trase din calculator, cu foldere) ──
    $scrie('');
    $scrie('F. Urcarea trasă din calculator: JSON, subfoldere, parolele și arhiva pe folderul final, 64 MB, CSRF');
    $jsonDe = static fn (callable $c, string $jeton): Closure => static fn (string $cale, array $campuri, array $inPlus = []): array
        => $c('POST', $cale, $campuri, array_merge(['Accept: application/json', 'X-CSRF-Token: ' . $jeton], $inPlus));
    $jAdmJ = $jsonDe($adm, $jAdm);
    $jMagJ = $jsonDe($mag, $jMag);
    $fisierLocal = static function (string $nume, string $continut) use ($dosarTest): CURLFile {
        $cale = $dosarTest . '/local-' . md5($nume . $continut);
        file_put_contents($cale, $continut);
        return new CURLFile($cale, 'application/octet-stream', $nume);
    };
    $ultimulDin = static fn (array $lista): array => $lista === [] ? [] : (array) $lista[array_key_last($lista)];
    $jurnal = static fn (string $actiune): array => array_map(static fn ($r): array => json_decode((string) $r, true) ?: [], $dbNou->query(
        'SELECT context_json FROM admin_activity_log WHERE action = ' . $dbNou->quote($actiune) . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    $r = $jAdmJ('/admin/bunny/upload', ['path' => 'public', 'subpath' => 'Dosar Nou/Sub Ăla', 'files[0]' => $fisierLocal('Raport Ș.txt', "raport\n")]);
    $r2 = $jAdmJ('/admin/bunny/upload', ['path' => 'public', 'subpath' => 'Dosar Nou/Sub Ăla', 'files[0]' => $fisierLocal('Raport Ș.txt', "raport 2\n")]);
    $jr = json_decode($r['corp'], true);
    $jr2 = json_decode($r2['corp'], true);
    $verifica('F un fișier dintr-un folder tras: JSON 200, segmentele căii curățate ca nume (public/Dosar-Nou/Sub-Ala/Raport-S.txt), al doilea cu '
        . 'același nume „-1”, un rând bunny_upload în jurnal', $r['cod'] === 200 && str_starts_with($r['antete'], 'HTTP/1.1 200')
        && ($jr['files'][0]['path'] ?? '') === 'public/Dosar-Nou/Sub-Ala/Raport-S.txt' && ($jr2['files'][0]['name'] ?? '') === 'Raport-S-1.txt'
        && ($jr2['files'][0]['renamed'] ?? false) === true && file_get_contents($zonaNou . '/public/Dosar-Nou/Sub-Ala/Raport-S-1.txt') === "raport 2\n"
        && in_array('public/Dosar-Nou/Sub-Ala', array_column($jurnal('bunny_upload'), 'folder'), true), $r['corp'] . ' ' . $r2['corp']);
    $r = $jMagJ('/admin/bunny/upload', ['path' => '', 'subpath' => 'secret/nou', 'files[0]' => $fisierLocal('x.txt', "x\n")]);
    $verifica('F un subfolder al unui folder cu parolă închis (secret/nou): 423 JSON, nimic urcat', $r['cod'] === 423
        && (json_decode($r['corp'], true)['ok'] ?? null) === false && !is_dir($zonaNou . '/secret/nou'), $r['cod'] . ' ' . $r['corp']);
    $r = $jAdmJ('/admin/bunny/upload', ['path' => '', 'subpath' => '_Versiuni/x', 'files[0]' => $fisierLocal('y.txt', "y\n")]);
    $verifica('F un folder tras numit „_Versiuni”: 409 JSON (arhiva), nimic urcat', $r['cod'] === 409 && !is_dir($zonaNou . '/_Versiuni')
        && !is_dir($zonaNou . '/_versiuni/x'), $r['cod'] . ' ' . $r['corp']);
    $mare = $dosarTest . '/mare-f.bin';
    $f = fopen($mare, 'wb');
    ftruncate($f, 65 * 1024 * 1024);
    fclose($f);
    $r = $jAdmJ('/admin/bunny/upload', ['path' => 'public', 'files[0]' => new CURLFile($mare, 'application/octet-stream', 'mare-f.bin')]);
    @unlink($mare);
    $verifica('F 65 MB din script: 422 JSON „Fișierul e prea mare”, nimic urcat', $r['cod'] === 422 && str_contains($r['corp'], 'prea mare')
        && !is_file($zonaNou . '/public/mare-f.bin'), $r['cod'] . ' ' . mb_substr($r['corp'], 0, 200));
    $r = $adm('POST', '/admin/bunny/upload', ['path' => 'public', 'files[0]' => $fisierLocal('fara-jeton.txt', "f\n")], ['Accept: application/json']);
    $verifica('F fără jeton: 403 JSON, nimic urcat', $r['cod'] === 403 && str_contains($r['corp'], 'Sesiunea formularului')
        && !is_file($zonaNou . '/public/fara-jeton.txt'), $r['cod'] . ' ' . $r['corp']);
    $r = $jAdmJ('/admin/bunny/upload', ['path' => 'public', 'files[0]' => $fisierLocal('alt-site.txt', "f\n")], ['Sec-Fetch-Site: cross-site']);
    $verifica('F de pe alt site (Sec-Fetch-Site: cross-site), chiar cu jetonul: 403, nimic urcat', $r['cod'] === 403
        && !is_file($zonaNou . '/public/alt-site.txt'), (string) $r['cod']);
    $anonim = static function (string $metoda, string $cale, array $antete = []) use ($porturi): array {
        $h = curl_init('http://127.0.0.1:' . $porturi['nou'] . $cale);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HEADER => true,
            CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_HTTPHEADER => $antete]);
        $tot = (string) curl_exec($h);
        $marime = (int) curl_getinfo($h, CURLINFO_HEADER_SIZE);
        $cod = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        curl_close($h);
        return ['cod' => $cod, 'antete' => substr($tot, 0, $marime), 'corp' => substr($tot, $marime)];
    };
    $r = $anonim('POST', '/admin/bunny/move', ['Accept: application/json']);
    $verifica('F fără sesiune, scriptul primește 401 JSON (nu pagina de logare)', $r['cod'] === 401 && str_contains($r['corp'], '"ok":false'), $r['cod'] . ' ' . $r['corp']);

    // ── G: mutarea (fișiere și foldere) ──
    $scrie('');
    $scrie('G. Mutarea: „-1”, lacătele, istoricul și copiile din _versiuni, parolele, Galeria, arhiva, anularea');
    foreach (['mutari/a/doc.txt' => "doc a\n", 'mutari/a/doc2.txt' => "doc2\n", 'mutari/a/blocat.txt' => "blocat\n", 'mutari/a/poza.png' => "\x89PNG-poza\n",
        'mutari/b/doc.txt' => "doc b\n", 'mutari/dosar/sub/f.txt' => "f\n", 'mutari/dosar/g.txt' => "g\n", 'mutari/seif/x.txt' => "x seif\n",
        'mutari/seif/.bunny-folder' => "bunny\n", 'mutari/cu-seif/s/z.txt' => "z\n"] as $cale => $continut) {
        @mkdir(dirname($zonaNou . '/' . $cale), 0770, true);
        file_put_contents($zonaNou . '/' . $cale, $continut);
    }
    foreach (['mutari/seif' => 'parola-seif', 'mutari/cu-seif/s' => 'parola-s'] as $folder => $parolaF) {
        $protejeaza->execute([$folder, hash('sha256', 'folder:' . $folder), password_hash($parolaF, PASSWORD_DEFAULT)]);
    }
    $copieDoc = $copie('mutari/a/doc.txt', '20260102-000000');
    $dbNou->prepare("INSERT INTO file_locks (storage, file_path, path_hash, admin_id, admin_email, note, origin, locked_at, expires_at)
        VALUES ('bunny', ?, ?, ?, ?, '', 'web', NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY))")->execute(['mutari/a/blocat.txt', hash('sha256', 'bunny:mutari/a/blocat.txt'),
        $idAdmin('blog@exemplu.ro'), 'blog@exemplu.ro']);
    $dbNou->prepare("INSERT INTO file_locks (storage, file_path, path_hash, admin_id, admin_email, note, origin, locked_at, expires_at)
        VALUES ('bunny', ?, ?, ?, ?, '', 'web', NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY))")->execute(['mutari/a/doc2.txt', hash('sha256', 'bunny:mutari/a/doc2.txt'),
        $idAdmin('admin@exemplu.ro'), 'admin@exemplu.ro']);
    $dbNou->prepare("INSERT INTO gallery_images (title, media_type, image_url, folder_id, alt_text, sort_order, is_active) VALUES ('poza', 'image', ?, NULL, 'poza', 0, 1)")
        ->execute(['https://cdn.exemplu.invalid/mutari/a/poza.png']);
    $muta = static fn (callable $j, string $tinta, string $dest, string $tip = 'file', array $inPlus = []): array
        => ['r' => $r = $j('/admin/bunny/move', ['path' => 'mutari', 'target' => $tinta, 'type' => $tip, 'destination' => $dest] + $inPlus),
            'j' => json_decode($r['corp'], true) ?: []];

    $m = $muta($jAdmJ, 'mutari/a/doc.txt', 'mutari/b');
    $randVersiune = $dbNou->query("SELECT file_path, version_path FROM file_versions WHERE version_path LIKE '%20260102-000000-doc.txt'")->fetch();
    $verifica('G un fișier mutat peste un nume luat: „doc-1.txt” (nimic suprascris), originalul plecat, copia lui din _versiuni și evidența după el',
        $m['r']['cod'] === 200 && ($m['j']['to'] ?? '') === 'mutari/b/doc-1.txt' && ($m['j']['renamed'] ?? false) === true
        && file_get_contents($zonaNou . '/mutari/b/doc.txt') === "doc b\n" && file_get_contents($zonaNou . '/mutari/b/doc-1.txt') === "doc a\n"
        && !is_file($zonaNou . '/mutari/a/doc.txt') && !is_file($zonaNou . '/' . $copieDoc)
        && is_file($zonaNou . '/_versiuni/mutari/b/doc-1.txt/20260102-000000-doc.txt')
        && ($randVersiune['file_path'] ?? '') === 'mutari/b/doc-1.txt' && ($randVersiune['version_path'] ?? '') === '_versiuni/mutari/b/doc-1.txt/20260102-000000-doc.txt',
        $m['r']['corp'] . ' ' . json_encode($randVersiune));
    $ultimaMutare = $ultimulDin($jurnal('bunny_move'));
    $verifica('G rândul bunny_move din Jurnal activitate (de unde, unde)', ($ultimaMutare['from'] ?? '') === 'mutari/a/doc.txt'
        && ($ultimaMutare['to'] ?? '') === 'mutari/b/doc-1.txt', json_encode($ultimaMutare));
    $m = $muta($jAdmJ, 'mutari/a/doc2.txt', 'mutari/b');
    $verifica('G fișierul preluat de mine se mută cu lacătul lui', $m['r']['cod'] === 200 && (int) $dbNou->query("SELECT COUNT(*) FROM file_locks
        WHERE file_path = 'mutari/b/doc2.txt'")->fetchColumn() === 1, $m['r']['corp']);
    $m = $muta($jAdmJ, 'mutari/a/blocat.txt', 'mutari/b');
    $verifica('G fișierul preluat de altcineva nu se mută (409)', $m['r']['cod'] === 409 && is_file($zonaNou . '/mutari/a/blocat.txt'), $m['r']['corp']);
    $m = $muta($jAdmJ, 'mutari/a/poza.png', 'mutari/b', 'file', ['simulare' => '1']);
    $verifica('G simularea: avertismentul Galeriei (1 poză), nimic mutat', $m['r']['cod'] === 200 && ($m['j']['gallery'] ?? 0) === 1
        && ($m['j']['mutat'] ?? true) === false && is_file($zonaNou . '/mutari/a/poza.png'), $m['r']['corp']);
    $m = $muta($jAdmJ, 'mutari/a/poza.png', 'mutari/b');
    $verifica('G o poză folosită în Galerie se mută totuși (doar avertisment), cu numărul în răspuns și în jurnal', $m['r']['cod'] === 200
        && ($m['j']['gallery'] ?? 0) === 1 && is_file($zonaNou . '/mutari/b/poza.png') && ($ultimulDin($jurnal('bunny_move'))['galerie'] ?? 0) === 1, $m['r']['corp']);
    $m = $muta($jAdmJ, 'mutari/dosar', 'mutari/b', 'folder');
    $verifica('G un folder mutat cu tot ce are (mutari/b/dosar/sub/f.txt)', $m['r']['cod'] === 200 && ($m['j']['to'] ?? '') === 'mutari/b/dosar'
        && is_file($zonaNou . '/mutari/b/dosar/sub/f.txt') && is_file($zonaNou . '/mutari/b/dosar/g.txt') && !is_dir($zonaNou . '/mutari/dosar'), $m['r']['corp']);
    $m = $muta($jAdmJ, 'mutari/b', 'mutari/b/dosar', 'folder');
    $verifica('G un folder în el însuși: 409', $m['r']['cod'] === 409 && is_dir($zonaNou . '/mutari/b/dosar'), $m['r']['corp']);
    $m = $muta($jAdmJ, '_versiuni/documente', 'mutari', 'folder');
    $m2 = $muta($jAdmJ, 'mutari/b/doc.txt', '_versiuni');
    $verifica('G nimic din _versiuni sau în _versiuni (409)', $m['r']['cod'] === 409 && $m2['r']['cod'] === 409 && is_file($zonaNou . '/mutari/b/doc.txt'),
        $m['r']['corp'] . ' ' . $m2['r']['corp']);
    $m = $muta($jMagJ, 'mutari/b/doc.txt', 'mutari/seif');
    $m2 = $muta($jMagJ, 'mutari/seif/x.txt', 'mutari');
    $verifica('G cu „seif” închis: nici în el, nici din el (423)', $m['r']['cod'] === 423 && $m2['r']['cod'] === 423 && is_file($zonaNou . '/mutari/seif/x.txt')
        && is_file($zonaNou . '/mutari/b/doc.txt'), $m['r']['corp'] . ' ' . $m2['r']['corp']);
    $m = $muta($jAdmJ, 'mutari/cu-seif', 'mutari/b', 'folder');
    $verifica('G un folder cu un subfolder cu parolă închis nu se mută (423)', $m['r']['cod'] === 423 && is_dir($zonaNou . '/mutari/cu-seif/s'), $m['r']['corp']);
    $adm('POST', '/admin/bunny/folders/unlock', ['target' => 'mutari/seif', 'path' => 'mutari/seif', 'password' => 'parola-seif', '_csrf' => $jAdm]);
    $m = $muta($jAdmJ, 'mutari/seif/x.txt', 'mutari', 'file', ['simulare' => '1']);
    $m2 = $muta($jAdmJ, 'mutari/seif/x.txt', 'mutari');
    $verifica('G scos dintr-un folder cu parolă (deschis): avertismentul în simulare, mutarea, iar jurnalul are „scos_din_folder_cu_parola”',
        ($m['j']['left_protected'] ?? false) === true && $m2['r']['cod'] === 200 && is_file($zonaNou . '/mutari/x.txt')
        && ($ultimulDin($jurnal('bunny_move'))['scos_din_folder_cu_parola'] ?? '') === 'mutari/seif', $m['r']['corp'] . ' ' . $m2['r']['corp']);
    $copieB = $copie('mutari/b/doc.txt', '20260103-000000');
    $m = $muta($jAdmJ, 'mutari/b/doc.txt', 'mutari/seif');
    $x = $mag('GET', '/admin/bunny/download?path=' . rawurlencode('_versiuni/mutari/seif/doc.txt/20260103-000000-doc.txt'));
    $verifica('G intrat într-un folder cu parolă: copia lui din _versiuni merge după el și e închisă pentru ceilalți', $m['r']['cod'] === 200
        && ($m['j']['into_protected'] ?? false) === true && !is_file($zonaNou . '/' . $copieB)
        && is_file($zonaNou . '/_versiuni/mutari/seif/doc.txt/20260103-000000-doc.txt') && $x['cod'] === 302 && !str_contains($x['corp'], 'copie-veche'),
        $m['r']['corp'] . ' ' . $x['cod']);
    $m = $muta($jAdmJ, 'mutari/b/doc2.txt', 'mutari/a');
    $idAnulare = (string) ($m['j']['anulare'] ?? '');
    $r = $jMagJ('/admin/bunny/move/undo', ['path' => 'mutari', 'id' => $idAnulare]);
    $r2 = $jAdmJ('/admin/bunny/move/undo', ['path' => 'mutari', 'id' => $idAnulare]);
    $r3 = $jAdmJ('/admin/bunny/move/undo', ['path' => 'mutari', 'id' => $idAnulare]);
    $verifica('G „Anulează”: doar în sesiunea care a mutat (altcineva: 410), aduce fișierul înapoi (cu lacătul), a doua oară 410',
        $idAnulare !== '' && $r['cod'] === 410 && $r2['cod'] === 200 && is_file($zonaNou . '/mutari/b/doc2.txt') && !is_file($zonaNou . '/mutari/a/doc2.txt')
        && (int) $dbNou->query("SELECT COUNT(*) FROM file_locks WHERE file_path = 'mutari/b/doc2.txt'")->fetchColumn() === 1 && $r3['cod'] === 410
        && ($ultimulDin($jurnal('bunny_move'))['anulare'] ?? false) === true, $m['r']['corp'] . ' ' . $r['cod'] . ' ' . $r2['corp'] . ' ' . $r3['cod']);
    $jCloud = $jsonDe($cloud, $jetonDin($cloud, '/admin/bunny?path=mutari'));
    $m = $muta($jCloud, 'mutari/x.txt', 'mutari/b');
    $verifica('G „Cloud user” mută și el', $m['r']['cod'] === 200 && is_file($zonaNou . '/mutari/b/x.txt'), $m['r']['corp']);
    $m = $muta($jAdmJ, 'mutari/b/x.txt', 'mutari', 'file', ['_csrf' => 'x']);
    $r = $adm('POST', '/admin/bunny/move', ['path' => 'mutari', 'target' => 'mutari/b/x.txt', 'type' => 'file', 'destination' => 'mutari'], ['Accept: application/json']);
    $r2 = $jAdmJ('/admin/bunny/move', ['path' => 'mutari', 'target' => 'mutari/b/x.txt', 'type' => 'file', 'destination' => 'mutari'],
        ['Sec-Fetch-Site: cross-site']);
    $verifica('G fără jeton (403 JSON) și de pe alt site (403): nimic mutat', $r['cod'] === 403 && $r2['cod'] === 403 && is_file($zonaNou . '/mutari/b/x.txt'),
        $r['cod'] . ' ' . $r2['cod']);
    $r = $adm('POST', '/admin/bunny/move', ['path' => 'mutari', 'target' => 'mutari/b/x.txt', 'type' => 'file', 'destination' => 'mutari', '_csrf' => $jAdm]);
    $p = $adm('GET', '/admin/bunny?path=mutari');
    $verifica('G fără script (formularul): înapoi la folder, cu mesajul „a fost mutat”', $r['cod'] === 302 && is_file($zonaNou . '/mutari/x.txt')
        && str_contains($p['corp'], 'a fost mutat'), $r['cod'] . ' ' . $r['location']);
    $r = $jAdmJ('/admin/bunny/folders/list?path=mutari', []);
    $r = $adm('GET', '/admin/bunny/folders/list?path=mutari', [], ['Accept: application/json']);
    $lista = json_decode($r['corp'], true);
    $r2 = $mag('GET', '/admin/bunny/folders/list?path=mutari/seif', [], ['Accept: application/json']);
    $r3 = $adm('GET', '/admin/bunny/folders/list?path=', [], ['Accept: application/json']);
    $verifica('G lista folderelor pentru „Mută în…”: subfolderele, cu parolă marcată; un folder închis 423; fără _versiuni în rădăcină',
        $r['cod'] === 200 && in_array('mutari/seif', array_column($lista['folders'] ?? [], 'path'), true) && $r2['cod'] === 423
        && !in_array('_versiuni', array_column(json_decode($r3['corp'], true)['folders'] ?? [], 'path'), true), $r['corp'] . ' ' . $r2['cod']);

    // Bunny care pică la mijloc (tools/dev/lib/bunny-fals.php, refuza.txt): nimic scris peste altceva, nimic lăsat fără parolă.
    $refuza = static function (array $cereri) use ($zonaNou): void {
        file_put_contents(dirname($zonaNou) . '/refuza.txt', implode("\n", $cereri) . ($cereri !== [] ? "\n" : ''));
    };
    foreach (['mutari/lista/doc.txt' => "vechi\n", 'mutari/sursa/doc.txt' => "nou\n", 'mutari/seif3/a.txt' => "a seif3\n",
        'mutari/seif4/a.txt' => "a seif4\n", 'mutari/seif5/a.txt' => "a seif5\n", 'mutari/seif5/z.txt' => "z seif5\n", 'mutari/c/.bunny-folder' => "bunny\n"] as $cale => $continut) {
        @mkdir(dirname($zonaNou . '/' . $cale), 0770, true);
        file_put_contents($zonaNou . '/' . $cale, $continut);
    }
    $refuza(['GET /zona-test/mutari/lista/']);
    $m = $muta($jAdmJ, 'mutari/sursa/doc.txt', 'mutari/lista');
    $u = $jAdmJ('/admin/bunny/upload', ['path' => 'mutari/lista', 'files[0]' => $fisierLocal('doc.txt', "urcat\n")]);
    $refuza([]);
    $verifica('G lista destinației nu se poate citi (Bunny pică): mutarea și urcarea se refuză (502), nimic scris peste „doc.txt” de acolo',
        $m['r']['cod'] === 502 && $u['cod'] === 502 && file_get_contents($zonaNou . '/mutari/lista/doc.txt') === "vechi\n"
        && is_file($zonaNou . '/mutari/sursa/doc.txt'), $m['r']['corp'] . ' ' . $u['cod'] . ' ' . $u['corp']);
    foreach (['mutari/seif3' => 'parola-seif3', 'mutari/seif4' => 'parola-seif4', 'mutari/seif5' => 'parola-seif5'] as $folder => $parolaF) {
        $protejeaza->execute([$folder, hash('sha256', 'folder:' . $folder), password_hash($parolaF, PASSWORD_DEFAULT)]);
        $adm('POST', '/admin/bunny/folders/unlock', ['target' => $folder, 'path' => 'mutari', 'password' => $parolaF, '_csrf' => $jAdm]);
    }
    $protectii = static fn (string $folder): array => $dbNou->query('SELECT id FROM bunny_protected_folders WHERE folder_path = '
        . $dbNou->quote($folder))->fetchAll(PDO::FETCH_COLUMN);
    $idSeif4 = $protectii('mutari/seif4');
    $refuza(['DELETE /zona-test/mutari/seif3/']);
    $m = $muta($jAdmJ, 'mutari/seif3', 'mutari/c', 'folder');
    $refuza([]);
    $x = $mag('GET', '/admin/bunny/download?drag=1&path=' . rawurlencode('mutari/c/seif3/a.txt'));
    $verifica('G un folder cu parolă copiat, dar originalul nu se poate șterge: 502 cu mesajul, folderul în ambele locuri, amândouă cu parola '
        . '(copia închisă pentru ceilalți), rândul din jurnal marcat', $m['r']['cod'] === 502 && str_contains((string) ($m['j']['error'] ?? ''), 'în ambele locuri')
        && is_file($zonaNou . '/mutari/seif3/a.txt') && is_file($zonaNou . '/mutari/c/seif3/a.txt') && count($protectii('mutari/seif3')) === 1
        && count($protectii('mutari/c/seif3')) === 1 && $x['cod'] === 403 && !str_contains($x['corp'], 'a seif3')
        && ($ultimulDin($jurnal('bunny_move'))['original_ramas'] ?? false) === true, $m['r']['corp'] . ' ' . $x['cod']);
    $refuza(['PUT /zona-test/mutari/c/seif5/z.txt']);
    $m = $muta($jAdmJ, 'mutari/seif5', 'mutari/c', 'folder');
    $refuza([]);
    $verifica('G copierea unui folder cu parolă pică la mijloc: 502, copia începută ștearsă, originalul neatins, nicio parolă rămasă pe calea copiei',
        $m['r']['cod'] === 502 && !is_dir($zonaNou . '/mutari/c/seif5') && is_file($zonaNou . '/mutari/seif5/z.txt')
        && $protectii('mutari/c/seif5') === [] && count($protectii('mutari/seif5')) === 1, $m['r']['corp']);
    $m = $muta($jAdmJ, 'mutari/seif4', 'mutari/c', 'folder');
    $verifica('G un folder cu parolă mutat: parola merge după el (același rând, deci și numărătoarea greșelilor), nimic rămas pe calea veche',
        $m['r']['cod'] === 200 && is_file($zonaNou . '/mutari/c/seif4/a.txt') && !is_dir($zonaNou . '/mutari/seif4')
        && $protectii('mutari/c/seif4') === $idSeif4 && $protectii('mutari/seif4') === [], $m['r']['corp'] . ' ' . json_encode([$idSeif4, $protectii('mutari/c/seif4')]));
    foreach (['mutari/ist/f.txt' => "f ist\n", 'mutari/ist2/g.txt' => "g ist2\n"] as $cale => $continut) {
        @mkdir(dirname($zonaNou . '/' . $cale), 0770, true);
        file_put_contents($zonaNou . '/' . $cale, $continut);
    }
    $copieF = $copie('mutari/ist/f.txt', '20260104-000000');
    $copieG = $copie('mutari/ist2/g.txt', '20260104-000001');
    $randuriCopie = static fn (string $cale): int => (int) $dbNou->query('SELECT COUNT(*) FROM file_versions WHERE version_path = '
        . $dbNou->quote($cale))->fetchColumn();
    $refuza(['PUT /zona-test/_versiuni/mutari/c/f.txt/20260104-000000-f.txt', 'PUT /zona-test/_versiuni/mutari/seif/g.txt/20260104-000001-g.txt']);
    $m = $muta($jAdmJ, 'mutari/ist/f.txt', 'mutari/c');
    $m2 = $muta($jAdmJ, 'mutari/ist2/g.txt', 'mutari/seif');
    $refuza([]);
    $verifica('G o copie din _versiuni care nu se poate muta (Bunny pică) rămâne unde e, cu rândul ei, când acolo e la fel de păzită '
        . '(între foldere fără parolă); intrată într-un folder cu parolă, se șterge (nu rămâne la vedere)', $m['r']['cod'] === 200
        && is_file($zonaNou . '/mutari/c/f.txt') && is_file($zonaNou . '/' . $copieF) && $randuriCopie($copieF) === 1
        && $m2['r']['cod'] === 200 && is_file($zonaNou . '/mutari/seif/g.txt') && !is_file($zonaNou . '/' . $copieG) && $randuriCopie($copieG) === 0,
        $m['r']['corp'] . ' ' . $m2['r']['corp']);
    [$comun] = $sesiune('admin@exemplu.ro');
    $jComun = $jetonDin($comun, '/admin/bunny?path=mutari');
    $m = $muta($jsonDe($comun, $jComun), 'mutari/sursa/doc.txt', 'mutari/c');
    $comun('POST', '/admin/logout', ['_csrf' => $jComun]);
    $comun('GET', '/admin/login');
    $comun('POST', '/admin/login', ['email' => 'magazin@exemplu.ro', 'password' => $parolaAdmin]);
    $r = $jsonDe($comun, $jetonDin($comun, '/admin/bunny?path=mutari'))('/admin/bunny/move/undo', ['path' => 'mutari', 'id' => (string) ($m['j']['anulare'] ?? '')]);
    $verifica('G „Anulează” pe un calculator comun: după delogare, colegul logat în aceeași sesiune nu anulează mutarea (410)',
        $m['r']['cod'] === 200 && $r['cod'] === 410 && is_file($zonaNou . '/' . (string) ($m['j']['to'] ?? '-'))
        && !is_file($zonaNou . '/mutari/sursa/doc.txt'), $m['r']['corp'] . ' ' . $r['cod'] . ' ' . $r['corp']);

    // ── H: descărcarea (și trasă pe desktop) și arhiva ZIP ──
    $scrie('');
    $scrie('H. Descărcarea (drag=1 fără redirecționare) și „Descarcă selecția (ZIP)”');
    $x = $adm('GET', '/admin/bunny/download?path=' . rawurlencode('mutari/b/doc-1.txt'));
    $x2 = $adm('GET', '/admin/bunny/download?path=' . rawurlencode('mutari/seif/doc.txt'));
    $verifica('H „Descarcă” în afara preluării: 200, conținutul, attachment cu numele', $x['cod'] === 200 && $x['corp'] === "doc a\n"
        && str_contains($x['antete'], 'Content-Disposition: attachment; filename="doc-1.txt"'), $x['cod'] . ' ' . $x['antete']);
    $verifica('H „Descarcă” într-un folder cu parolă deschis: 200', $x2['cod'] === 200 && $x2['corp'] === "doc b\n", (string) $x2['cod']);
    $x = $anonim('GET', '/admin/bunny/download?drag=1&path=' . rawurlencode('mutari/b/doc.txt'));
    $x2 = $mag('GET', '/admin/bunny/download?drag=1&path=' . rawurlencode('mutari/seif/doc.txt'));
    $x3 = $adm('GET', '/admin/bunny/download?drag=1&path=' . rawurlencode('mutari/b/nu-exista.txt'));
    $verifica('H drag=1: fără sesiune 403, folder închis 403, fișier lipsă 404, toate text scurt, fără Location (Explorer ar salva pagina de logare)',
        $x['cod'] === 403 && $x2['cod'] === 403 && $x3['cod'] === 404 && !str_contains($x['antete'] . $x2['antete'] . $x3['antete'], 'Location:')
        && str_contains($x['antete'], 'text/plain') && !str_contains($x2['corp'], 'doc b'), $x['cod'] . ' ' . $x2['cod'] . ' ' . $x3['cod']);
    $x = $anonim('GET', '/admin/bunny/download?path=' . rawurlencode('mutari/b/doc.txt'));
    $verifica('H fără drag=1, ca înainte: logarea (302)', $x['cod'] === 302 && str_contains($x['antete'], '/admin/login'), (string) $x['cod']);
    $deschideZip = static function (string $octeti) use ($dosarTest): ?array {
        $cale = $dosarTest . '/primit-' . md5($octeti) . '.zip';
        file_put_contents($cale, $octeti);
        $z = new ZipArchive();
        if ($z->open($cale, ZipArchive::CHECKCONS) !== true) {
            return null;
        }
        $continut = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $nume = (string) $z->getNameIndex($i);
            $continut[$nume] = (string) $z->getFromIndex($i);
        }
        $z->close();
        ksort($continut);
        return $continut;
    };
    $x = $adm('POST', '/admin/bunny/zip', ['path' => 'mutari', '_csrf' => $jAdm, 'paths' => ['mutari/x.txt'], 'folders' => ['mutari/b', 'mutari/seif']]);
    $zip = $deschideZip($x['corp']);
    $verifica('H ZIP: application/zip, arhiva bună (CHECKCONS), fișierul bifat și folderele cu tot ce au (și cel cu parolă, deschis)', $x['cod'] === 200
        && str_contains($x['antete'], 'Content-Type: application/zip') && $zip !== null && ($zip['x.txt'] ?? '') === "x seif\n"
        && ($zip['b/doc2.txt'] ?? '') === "doc2\n" && ($zip['b/dosar/sub/f.txt'] ?? '') === "f\n" && ($zip['seif/doc.txt'] ?? '') === "doc b\n"
        && !isset($zip['seif/.bunny-folder']), $x['cod'] . ' ' . json_encode(array_keys($zip ?? [])));
    $x = $mag('POST', '/admin/bunny/zip', ['path' => '', '_csrf' => $jMag, 'folders' => ['mutari']]);
    $p = $mag('GET', '/admin/bunny');
    $verifica('H ZIP cu un subfolder cu parolă închis: refuzat înainte de primul octet (înapoi la pagină, cu mesajul)', $x['cod'] === 302
        && str_contains($p['corp'], 'subfolder cu parolă'), $x['cod'] . ' ' . mb_substr($x['corp'], 0, 100));
    $x = $adm('POST', '/admin/bunny/zip', ['path' => '', '_csrf' => $jAdm, 'folders' => ['_versiuni']]);
    $x2 = $adm('POST', '/admin/bunny/zip', ['path' => '_versiuni', '_csrf' => $jAdm, 'folders' => ['_versiuni/documente']]);
    $zip2 = $deschideZip($x2['corp']);
    $verifica('H ZIP: _versiuni bifată din rădăcină se sare (nimic de pus), din interiorul ei se descarcă', $x['cod'] === 302 && $x2['cod'] === 200
        && $zip2 !== null && array_filter(array_keys($zip2), static fn (string $n): bool => str_starts_with($n, 'documente/preturi.xlsx/')) !== [],
        $x['cod'] . ' ' . $x2['cod']);
    for ($i = 0; $i <= 1000; $i++) {
        @mkdir($zonaNou . '/multe', 0770, true);
        file_put_contents($zonaNou . '/multe/f' . $i . '.txt', 'f');
    }
    $x = $adm('POST', '/admin/bunny/zip', ['path' => '', '_csrf' => $jAdm, 'folders' => ['multe']]);
    $p = $adm('GET', '/admin/bunny');
    $verifica('H ZIP: peste 1000 de fișiere, refuz cu mesaj clar înainte de primul octet', $x['cod'] === 302 && str_contains($p['corp'], 'prea mare pentru o arhivă'),
        (string) $x['cod']);
    $x = $adm('POST', '/admin/bunny/zip', ['path' => 'mutari', 'paths' => ['mutari/x.txt']]);
    $verifica('H ZIP fără jeton: refuzat', $x['cod'] === 302 && !str_contains($x['antete'], 'application/zip'));
    // Numele din zonă pot fi oricum (puse din panoul bunny.net sau prin FTP): nicio intrare nu iese din folderul dezarhivat.
    foreach (['zip-nume/a:b.txt' => "doi puncte\n", "zip-nume/ctl\x01\x1F.txt" => "control\n", 'zip-nume/.. ./sus.txt' => "puncte\n",
        'zip-nume/C:/win.txt' => "disc\n"] as $cale => $continut) {
        @mkdir(dirname($zonaNou . '/' . $cale), 0770, true);
        file_put_contents($zonaNou . '/' . $cale, $continut);
    }
    $x = $adm('POST', '/admin/bunny/zip', ['path' => '', '_csrf' => $jAdm, 'folders' => ['zip-nume']]);
    $zip = $deschideZip($x['corp']);
    $verifica('H ZIP cu nume ciudate în zonă („:”, caractere de control, un folder „.. .”, „C:”): intrările rămân în folderul arhivei',
        $zip !== null && array_keys($zip) === ['zip-nume/C_/win.txt', 'zip-nume/a_b.txt', 'zip-nume/ctl.txt', 'zip-nume/sus.txt']
        && ($zip['zip-nume/sus.txt'] ?? '') === "puncte\n", json_encode(array_keys($zip ?? [])));
    require_once $radacina . '/src/Support/ZipFlux.php';
    $octeti = '';
    $flux = new App\Support\ZipFlux(static function (string $b) use (&$octeti): void {
        $octeti .= $b;
    });
    $sursaZip = $dosarTest . '/sursa-zip.txt';
    file_put_contents($sursaZip, str_repeat("continut\n", 100));
    foreach (['../../afara.txt', '/radacina/abs.txt', '\\\\server\\share\\x.txt', "nul\0.txt", 'a/ . /../b.txt', str_repeat('n', 70000) . '.txt']
        as $nume) {
        $flux->adaugaFisier($nume, $sursaZip, time());
    }
    $flux->inchide();
    $zip = $deschideZip($octeti);
    $octeti = '';
    $flux = new App\Support\ZipFlux(static function (string $b) use (&$octeti): void {
        $octeti .= $b;
    });
    (fn () => $this->scrisi = 0xFFFFFFFF - 2000)->call($flux);
    try {
        $flux->adaugaFisier('ultimul.txt', $sursaZip, time());
        $refuzat = false;
    } catch (RuntimeException) {
        $refuzat = true;
    }
    $verifica('H ZipFlux: „..”, căile absolute, „\\”, NUL, segmentele lungi (cel mult 255 de octeți) curățate, arhiva bună; aproape de 4 GB, '
        . 'intrarea următoare refuzată înainte de primul ei octet', $zip !== null && array_keys($zip) === ['a/b.txt', 'afara.txt', str_repeat('n', 255),
        'nul.txt', 'radacina/abs.txt', 'server/share/x.txt'] && $refuzat && $octeti === '',
        json_encode(array_map(static fn (string $n): string => mb_substr($n, 0, 40), array_keys($zip ?? []))) . ' refuzat ' . var_export($refuzat, true)
        . ', scris ' . strlen($octeti));
    // O arhivă întreruptă de browser nu lasă fișiere temporare (PHP se oprește la `echo`, fără blocurile `finally`): serverul
    // codului comun are TMPDIR-ul lui, în care după fiecare cerere nu rămâne nimic al nostru.
    @mkdir($zonaNou . '/zip-mare', 0770, true);
    for ($i = 0; $i < 4; $i++) {
        file_put_contents($zonaNou . '/zip-mare/mare-' . $i . '.bin', random_bytes(1024 * 1024));
    }
    [$admZip, $borcanZip] = $sesiune('admin@exemplu.ro');
    $jZip = $jetonDin($admZip);
    $primiti = 0;
    $h = curl_init('http://127.0.0.1:' . $porturi['nou'] . '/admin/bunny/zip');
    curl_setopt_array($h, [CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => $borcanZip,
        CURLOPT_POSTFIELDS => http_build_query(['path' => '', '_csrf' => $jZip, 'folders' => ['zip-mare']]),
        CURLOPT_WRITEFUNCTION => static function ($h, string $bucata) use (&$primiti): int {
            $primiti += strlen($bucata);
            // Altă lungime decât cea primită: curl închide legătura, ca un browser oprit din descărcare.
            return $primiti > 64 * 1024 ? 0 : strlen($bucata);
        }]);
    curl_exec($h);
    curl_close($h);
    $ramase = [];
    for ($i = 0; $i < 50; $i++) {
        usleep(100000);
        $ramase = glob($tmpNou . '/{zip,descarca,bunny}-*', GLOB_BRACE) ?: [];
        if ($ramase === []) {
            break;
        }
    }
    $verifica('H arhiva ZIP întreruptă de browser după primii octeți: niciun fișier temporar rămas pe server', $primiti > 64 * 1024 && $ramase === [],
        $primiti . ' ' . json_encode($ramase));

    // ── I: în Chromium (tools/dev/fisiere-cloud-browser.cjs) ──
    $scrie('');
    $scrie('I. În Chromium: tragerea din calculator, DownloadURL, „Descarcă”, mutarea trasă, „Mută în…”, „Anulează”, arhiva ZIP');
    foreach (['browser/doc.txt' => "doc\n", 'browser/de-mutat.txt' => "de mutat\n", 'browser/al-doilea.txt' => "al doilea\n",
        'browser/destinatie/.bunny-folder' => "bunny\n"] as $cale => $continut) {
        @mkdir(dirname($zonaNou . '/' . $cale), 0770, true);
        file_put_contents($zonaNou . '/' . $cale, $continut);
    }
    $zipBrowser = $dosarTest . '/browser.zip';
    $env = ['CMS_DEV_URL=http://127.0.0.1:' . $porturi['nou'], 'CMS_DEV_ADMIN_EMAIL=admin@exemplu.ro', 'CMS_DEV_PAROLA=' . $parolaAdmin,
        'CMS_DEV_ZONA=' . $zonaNou, 'CMS_DEV_ZIP=' . $zipBrowser, 'NO_PROXY=*', 'no_proxy=*'];
    $iesire = [];
    exec('env -u http_proxy -u https_proxy -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u all_proxy ' . implode(' ', array_map('escapeshellarg', $env))
        . ' node ' . escapeshellarg(__DIR__ . '/fisiere-cloud-browser.cjs') . ' 2>&1', $iesire, $codNode);
    $rezultate = json_decode((string) end($iesire), true);
    if (!is_array($rezultate) || $rezultate === []) {
        $verifica('Chromium a rulat', false, 'cod ' . $codNode . ': ' . implode("\n", array_slice($iesire, -15)));
    } else {
        foreach ($rezultate as $rezultat) {
            $verifica((string) $rezultat['eticheta'], (bool) $rezultat['ok'], (string) $rezultat['detalii']);
        }
    }
    $zip = is_file($zipBrowser) ? $deschideZip((string) file_get_contents($zipBrowser)) : null;
    $verifica('I arhiva ZIP din browser se deschide (ZipArchive, CHECKCONS): doc.txt și folderul destinatie cu ce s-a urcat în el',
        $zip !== null && ($zip['doc.txt'] ?? '') === "doc\n" && ($zip['destinatie/Proiect-Nou/plan.txt'] ?? '') === "plan\n", json_encode(array_keys($zip ?? [])));

    // Paginile cu pluginul oprit: „Modulul nu este inclus în abonament” (403), meniul fără bunny.net.
    $php('nou', 'tools/dev/licenta.php', ['biovitality', 'fisiere_cloud=oprit']);
    $p = $adm('GET', '/admin/bunny');
    $verifica('C pluginul oprit: /admin/bunny → 403 „Modulul nu este inclus în abonament”', $p['cod'] === 403 && str_contains($p['corp'], 'nu este inclus'));
    $p = $adm('GET', '/admin/gallery');
    $verifica('C pluginul oprit: Galeria fără butonul „Fișiere bunny.net”, meniul fără bunny.net', $p['cod'] === 200 && !str_contains($p['corp'], 'bunny'));
    $p = $adm('GET', '/admin/settings/admins');
    $verifica('C pluginul oprit: Administratori nu mai oferă „Cloud user”, iar contul lui îl păstrează (câmp ascuns)', $p['cod'] === 200
        && !str_contains($p['corp'], '>Cloud user<') && str_contains($p['corp'], 'type="hidden" name="roles[]" value="utilizator_cloud"'));
    [$cloud2] = $sesiune('cloud@exemplu.ro');
    $p = $cloud2('GET', '/admin/products');
    $verifica('C pluginul oprit: „Cloud user” tot nu primește restul adminului', $p['cod'] === 302 && !str_contains($p['location'], '/admin/products'), $p['location']);
} catch (Throwable $e) {
    $verifica('testul a rulat până la capăt', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}

$opresteServerele();
$scrie('');
$scrie('Rezultat: ' . $trecute . ' trecute, ' . $esuate . ' eșuate. Raport: ' . $fisierRaport);
exit($esuate === 0 ? 0 : 1);

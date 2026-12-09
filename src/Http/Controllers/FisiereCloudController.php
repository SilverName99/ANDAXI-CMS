<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AdminActivityLog;
use App\Support\AdminCsrf;
use App\Support\AppTokens;
use App\Support\Auth;
use App\Support\BunnyStorage;
use App\Support\FileLocks;
use App\Support\FileVersions;
use App\Support\Flash;
use App\Support\FolderPasswords;
use App\Support\Settings;
use App\Support\View;
use App\Support\ZipFlux;
use PDO;
use Throwable;

/**
 * Pluginul `fisiere_cloud` în admin (din Biovitality f5486ee … f9b4d78, metodele `bunny*` ale lui AdminController la d95598e;
 * docs/PLUGINURI.md, „Fișiere în cloud”): Conținut → bunny.net (`/admin/bunny`: folderele și fișierele zonei de storage, urcarea,
 * folderele noi, ștergerea, redenumirea, preluarea pentru editare cu lacăt, versiunea nouă cu copia veche în `_versiuni`,
 * descărcarea prin server, parolele pe foldere, trimiterea în Galerie), Aplicația de desktop (`/admin/bunny/app`: cheile
 * fiecărui administrator) și Setări → bunny.net (`/admin/settings/bunny`, doar administratorul general).
 *
 * Copiat cum e (aceleași texte, aceleași reguli, aceleași adrese și câmpuri), cu două schimbări: fiecare POST cere jetonul
 * formularului (AdminCsrf; codul Biovitality se baza doar pe cookie-ul `SameSite=Lax`), iar schema o face migrarea
 * `fisiere_cloud/0059`, nu `ensureSchema` la fiecare cerere.
 *
 * Revizia de securitate (docs/PLUGINURI.md, „Fișiere în cloud” → „Ce s-a strâns după revizie”): copiile din `_versiuni`
 * păzite ca originalul și ascunse cât folderul e închis; parola unui folder se pune sau se scoate doar cu folderele de
 * deasupra deschise, doar pe foldere, iar parola actuală se verifică cu aceeași numărătoare de greșeli ca deblocarea;
 * Galeria refuză orice fișier dintr-un folder cu parolă; ștergerea unui folder cu un subfolder închis se refuză; fără
 * adrese CDN și miniaturi într-un folder cu parolă; nimic scris de mână în `_versiuni`; limita de 64 MB și mesajul clar
 * când cererea depășește `post_max_size`; parolele zonelor detectate rămân pe server; cel mult
 * AppTokens::MAX_ACTIVE chei pe administrator, iar Administratorul General le vede și le retrage pe ale tuturor.
 */
final class FisiereCloudController
{
    use Comun;

    /** Cât de mare poate fi un fișier urcat din browser (aceeași limită ca în aplicația de desktop). */
    private const MAX_UPLOAD_BYTES = 64 * 1024 * 1024;

    /** Cât se poate anula o mutare din admin. */
    private const ANULARE_MINUTE = 10;

    /** Garda arhivei ZIP: cel mult atâtea fișiere și atâția octeți (fără ZIP64; o cerere care nu ține ore). */
    private const ZIP_MAX_FISIERE = 1000;
    private const ZIP_MAX_OCTETI = 2 * 1024 * 1024 * 1024;

    /** Cât rămân în sesiune zonele detectate, ca să poată fi alese din formular. */
    private const ZONE_DETECTATE_MINUTE = 15;

    public function bunnySettingsForm(): void
    {
        if (!$this->guard()) {
            return;
        }

        $db = $this->db();
        $settings = Settings::all($db);

        // Zonele descoperite cu cheia de cont rămân în sesiune, pe server, câteva minute, cât să poată fi alese din
        // formular. Pagina primește doar numele, regiunea și adresa CDN; parola zonei nu ajunge în HTML (formularul
        // trimite numărul zonei din listă).
        $detectedZones = array_map(
            static fn (array $zone): array => array_diff_key($zone, ['password' => true]),
            $this->zoneDetectate()
        );

        View::render('admin/settings-bunny', [
            'title' => 'bunny.net',
            'settings' => $settings,
            'detectedZones' => $detectedZones,
            'regions' => BunnyStorage::REGIONS,
        ], 'admin/layout');
    }

    public function bunnySettingsSave(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid('/admin/settings/bunny')) {
            return;
        }

        $db = $this->db();
        $settings = Settings::all($db);
        $action = trim((string) ($_POST['action'] ?? 'save'));

        // Parola zonei și cheia de cont se păstrează dacă rândul e lăsat gol,
        // ca să nu fie nevoie de re-lipire la fiecare salvare.
        $storagePassword = trim((string) ($_POST['bunny_storage_password'] ?? ''));
        if ($storagePassword === '') {
            $storagePassword = (string) ($settings['bunny_storage_password'] ?? '');
        }
        $apiKey = trim((string) ($_POST['bunny_api_key'] ?? ''));
        if ($apiKey === '') {
            $apiKey = (string) ($settings['bunny_api_key'] ?? '');
        }

        $uploadTarget = trim((string) ($_POST['bunny_upload_target'] ?? 'local'));
        if (!in_array($uploadTarget, ['local', 'bunny'], true)) {
            $uploadTarget = 'local';
        }

        $values = [
            'bunny_enabled' => isset($_POST['bunny_enabled']) ? '1' : '0',
            'bunny_storage_zone' => trim((string) ($_POST['bunny_storage_zone'] ?? '')),
            'bunny_storage_password' => $storagePassword,
            'bunny_storage_region' => BunnyStorage::normalizeRegion((string) ($_POST['bunny_storage_region'] ?? '')),
            'bunny_cdn_url' => BunnyStorage::normalizeCdnUrl((string) ($_POST['bunny_cdn_url'] ?? '')),
            'bunny_base_folder' => BunnyStorage::normalizePath((string) ($_POST['bunny_base_folder'] ?? '')),
            'bunny_api_key' => $apiKey,
            'bunny_timeout' => (string) max(5, min(60, (int) ($_POST['bunny_timeout'] ?? 20))),
            'bunny_upload_target' => $uploadTarget,
            'bunny_gallery_folder' => BunnyStorage::normalizePath((string) ($_POST['bunny_gallery_folder'] ?? 'galerie')),
            'bunny_lock_expire_hours' => (string) max(1, min(720, (int) ($_POST['bunny_lock_expire_hours'] ?? 24))),
            'bunny_versions_keep' => (string) max(0, min(100, (int) ($_POST['bunny_versions_keep'] ?? 10))),
            'bunny_app_download_path' => BunnyStorage::normalizePath((string) ($_POST['bunny_app_download_path'] ?? '')),
        ];

        Settings::save($db, $values);
        $settings = array_merge($settings, $values);

        if ($db instanceof PDO) {
            AdminActivityLog::log($db, 'bunny_settings_save', [
                'action' => $action,
                'zone' => $values['bunny_storage_zone'],
                'cdn_url' => $values['bunny_cdn_url'],
                'upload_target' => $values['bunny_upload_target'],
            ]);
        }

        if ($action === 'detect') {
            try {
                $zones = BunnyStorage::accountZones($apiKey, (int) $values['bunny_timeout']);
                if ($zones === []) {
                    Flash::set('error', 'Contul bunny.net nu are nicio zonă de storage.');
                } else {
                    $_SESSION['bunny_detected_zones'] = ['la' => time(), 'zone' => array_values($zones)];
                    Flash::set('success', 'Am găsit ' . count($zones) . ' zone în contul bunny.net. Alege una mai jos.');
                }
            } catch (Throwable $e) {
                Flash::set('error', $e->getMessage());
            }

            header('Location: /admin/settings/bunny');
            return;
        }

        if ($action === 'test') {
            $client = BunnyStorage::fromSettings($settings);
            if ($client === null) {
                Flash::set('error', 'Completează numele zonei și parola de storage înainte de test.');
            } else {
                try {
                    $info = $client->ping();
                    Flash::set('success', sprintf(
                        'Conexiune reușită la %s: %d foldere și %d fișiere în rădăcina zonei.',
                        $info['host'],
                        $info['folders'],
                        $info['files']
                    ));
                } catch (Throwable $e) {
                    Flash::set('error', $e->getMessage());
                }
            }

            header('Location: /admin/settings/bunny');
            return;
        }

        Flash::set('success', 'Setările bunny.net au fost salvate.');
        header('Location: /admin/settings/bunny');
    }

    /** Alege o zonă detectată automat și îi salvează datele. */
    public function bunnySettingsUseZone(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid('/admin/settings/bunny')) {
            return;
        }

        // Datele zonei se iau din sesiune, după numărul ei din listă; din formular vine doar numărul.
        $zone = $this->zoneDetectate();
        $index = (string) ($_POST['zone_index'] ?? '');
        $aleasa = ctype_digit($index) ? ($zone[(int) $index] ?? null) : null;
        $name = trim((string) ($aleasa['name'] ?? ''));
        $password = trim((string) ($aleasa['password'] ?? ''));
        if ($name === '' || $password === '') {
            Flash::set('error', 'Zona selectată nu mai e în listă. Apasă din nou „Detectează zonele din cont”.');
            header('Location: /admin/settings/bunny');
            return;
        }

        Settings::save($this->db(), [
            'bunny_storage_zone' => $name,
            'bunny_storage_password' => $password,
            'bunny_storage_region' => BunnyStorage::normalizeRegion((string) ($aleasa['region'] ?? '')),
            'bunny_cdn_url' => BunnyStorage::normalizeCdnUrl((string) ($aleasa['cdn_url'] ?? '')),
        ]);
        unset($_SESSION['bunny_detected_zones']);

        Flash::set('success', 'Zona „' . $name . '” a fost preluată în setări. Verifică adresa CDN și salvează.');
        header('Location: /admin/settings/bunny');
    }

    public function bunnyMedia(): void
    {
        if (!$this->guard()) {
            return;
        }

        $db = $this->db();
        $settings = Settings::all($db);
        $path = BunnyStorage::normalizePath((string) ($_GET['path'] ?? ''));
        $searchQuery = trim((string) ($_GET['q'] ?? ''));

        $client = (string) ($settings['bunny_enabled'] ?? '0') === '1'
            ? BunnyStorage::fromSettings($settings)
            : null;

        $folders = [];
        $files = [];
        $error = '';
        $adminId = (int) (Auth::id() ?? 0);

        // Folder cu parolă: nu se citește nimic din el până nu e deschis. Lista
        // se cere de la Bunny abia după poartă, ca nici măcar numele fișierelor
        // să nu ajungă în pagină.
        $lockedFolder = $this->bunnyLocked($db, $path);

        if ($lockedFolder === null) {
            if ($client === null) {
                $error = (string) ($settings['bunny_enabled'] ?? '0') === '1'
                    ? 'Integrarea bunny.net nu este configurată complet.'
                    : '';
            } else {
                try {
                    $contents = $client->listPath($path);
                    $folders = $contents['folders'];
                    $files = $contents['files'];
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }
                // În `_versiuni`, copiile fișierelor dintr-un folder cu parolă închis nu apar deloc.
                if (FileVersions::isArchivePath($path) && $db instanceof PDO) {
                    $vizibil = static fn (array $item): bool => FolderPasswords::lockedFor(
                        $db,
                        FolderPasswords::whoSession(),
                        (string) $item['path'],
                        false
                    ) === null;
                    $folders = array_values(array_filter($folders, $vizibil));
                    $files = array_values(array_filter($files, $vizibil));
                }
            }
        }

        if ($searchQuery !== '') {
            $needle = mb_strtolower($searchQuery);
            $matches = static fn (string $name): bool => str_contains(mb_strtolower($name), $needle);
            $folders = array_values(array_filter($folders, static fn (array $f): bool => $matches($f['name'])));
            $files = array_values(array_filter($files, static fn (array $f): bool => $matches($f['name'])));
        }

        $galleryFolders = [];
        $locks = [];
        if ($db instanceof PDO) {
            try {
                $galleryFolders = $db->query('SELECT id, name FROM gallery_folders ORDER BY name ASC')->fetchAll() ?: [];
            } catch (Throwable) {
                $galleryFolders = [];
            }

            // Lacătele expirate nu mai blochează pe nimeni: le curățăm la fiecare
            // afișare, ca lista să arate starea adevărată.
            FileLocks::purgeExpired($db);
            $locks = FileLocks::forPaths($db, array_map(
                static fn (array $file): string => (string) $file['path'],
                $files
            ));
        }

        // Care dintre folderele afișate au parolă, ca să poarte lacătul; și
        // dacă folderul deschis acum e el însuși unul cu parolă, ca să apară
        // butonul de închis la loc.
        $protectedFolders = [];
        $currentProtected = null;
        $openGuard = null;
        if ($db instanceof PDO) {
            // După calea din listă (fără să conteze literele mari); în arhivă nu se pune parolă.
            foreach ($folders as $folder) {
                $record = FileVersions::isArchivePath((string) $folder['path'])
                    ? null
                    : FolderPasswords::find($db, (string) $folder['path']);
                if ($record !== null) {
                    $protectedFolders[(string) $folder['path']] = $record;
                }
            }
            $currentProtected = FileVersions::isArchivePath($path) ? null : FolderPasswords::find($db, $path);
            // Folderul cu parolă în care ne aflăm și care e deschis acum — poate
            // fi chiar ăsta sau unul de mai sus.
            if ($lockedFolder === null) {
                $openGuard = FolderPasswords::guardFor($db, $path);
            }
        }
        // Într-un folder cu parolă (sau în copiile lui din `_versiuni`) pagina nu primește adresele CDN: nici linkuri,
        // nici miniaturi încărcate direct de pe CDN.
        if ($openGuard !== null || $lockedFolder !== null) {
            $files = array_map(static function (array $file): array {
                $file['url'] = '';

                return $file;
            }, $files);
        }

        View::render('admin/bunny-media', [
            'title' => 'bunny.net',
            'settings' => $settings,
            'client' => $client,
            'path' => $path,
            'breadcrumbs' => $this->bunnyBreadcrumbs($path),
            'folders' => $folders,
            'files' => $files,
            'galleryFolders' => $galleryFolders,
            'locks' => $locks,
            'currentAdminId' => (int) (Auth::id() ?? 0),
            'canForceRelease' => Auth::isGeneralAdmin(),
            'searchQuery' => $searchQuery,
            'error' => $error,
            'lockedFolder' => $lockedFolder,
            'protectedFolders' => $protectedFolders,
            'currentProtected' => $currentProtected,
            'openGuard' => $openGuard,
            'isGeneralAdmin' => Auth::isGeneralAdmin(),
            'inArchive' => FileVersions::isArchivePath($path),
            'lockWaitMinutes' => $lockedFolder !== null && $db instanceof PDO && ($lockedFolder['no_db'] ?? false) !== true
                ? FolderPasswords::waitMinutes($db, FolderPasswords::whoSession(), (string) $lockedFolder['folder_path'], $adminId)
                : 0,
        ], 'admin/layout');
    }

    /**
     * Urcarea din browser: formularul „Urcă fișiere” (mai multe fișiere, înapoi la pagină cu mesajul) sau scriptul paginii
     * (fișierele trase din calculator, câte unul pe cerere, cu `Accept: application/json` și jetonul în `X-CSRF-Token`;
     * răspunsul JSON). `subpath` (doar din script): calea relativă a fișierului dintr-un folder tras din calculator; fiecare
     * segment se curăță ca un nume, iar parola și arhiva se verifică pe folderul final al fiecărui fișier.
     */
    public function bunnyUpload(): void
    {
        if (!$this->gardaJson()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $json = $this->cereJson();
        $path = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $subcale = $this->subcaleCurata((string) ($_POST['subpath'] ?? ''));
        $folder = $subcale === '' ? $path : ($path === '' ? $subcale : $path . '/' . $subcale);
        $refuz = function (string $mesaj, int $cod) use ($json, $path): void {
            if ($json) {
                $this->jsonResponse(['ok' => false, 'error' => $mesaj], $cod);
                return;
            }
            Flash::set('error', $mesaj);
            header('Location: ' . $this->bunnyMediaUrl($path));
        };

        $db = $this->db();
        if (($inchis = $this->bunnyLocked($db, $folder)) !== null) {
            $refuz($this->bunnyLockedMessage($inchis), ($inchis['no_db'] ?? false) === true ? 503 : 423);
            return;
        }
        if (FileVersions::isArchivePath($folder)) {
            $refuz($this->mesajArhiva(), 409);
            return;
        }

        $client = $this->bunnyClient();
        if ($client === null) {
            $refuz('Integrarea bunny.net nu este configurată.', 503);
            return;
        }

        $uploads = $this->normalizeUploadedFiles($_FILES['files'] ?? null);
        if ($uploads === []) {
            $refuz('Nu ai ales niciun fișier.', 422);
            return;
        }

        try {
            $taken = $this->numeOcupate($client, $folder);
        } catch (Throwable $e) {
            $refuz('Nu pot citi folderul din bunny.net, deci nu știu ce nume sunt luate (n-am urcat nimic, ca să nu scriu peste '
                . 'un fișier): ' . $e->getMessage(), 502);
            return;
        }
        $done = 0;
        $errors = [];
        $urcate = [];
        foreach ($uploads as $upload) {
            $eroareUpload = (int) ($upload['error'] ?? UPLOAD_ERR_OK);
            if (in_array($eroareUpload, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                || (int) ($upload['size'] ?? 0) > self::MAX_UPLOAD_BYTES) {
                $errors[] = (string) $upload['name'] . ': ' . $this->mesajPreaMare();
                continue;
            }
            if ($eroareUpload !== UPLOAD_ERR_OK) {
                $errors[] = (string) $upload['name'] . ': încărcarea a eșuat (limita PHP de upload?).';
                continue;
            }
            $tmp = (string) ($upload['tmp_name'] ?? '');
            if ($tmp === '' || !is_uploaded_file($tmp)) {
                continue;
            }
            $cerut = BunnyStorage::sanitizeName((string) ($upload['name'] ?? ''));
            $name = $this->bunnyFreeName($cerut, $taken);
            if ($name === '') {
                $errors[] = 'Un fișier are un nume pe care nu îl pot folosi.';
                continue;
            }
            $cale = $folder === '' ? $name : $folder . '/' . $name;
            if (FileVersions::isArchivePath($cale)) {
                $errors[] = $name . ': ' . $this->mesajArhiva();
                continue;
            }
            try {
                $client->uploadFile($cale, $tmp);
                $taken[strtolower($name)] = true;
                $done++;
                $urcate[] = ['name' => $name, 'path' => $cale, 'renamed' => $name !== $cerut];
            } catch (Throwable $e) {
                $errors[] = $name . ': ' . $e->getMessage();
            }
        }

        if ($done > 0 && $db instanceof PDO) {
            AdminActivityLog::log($db, 'bunny_upload', [
                'folder' => $folder,
                'files' => $done,
                'names' => array_slice(array_column($urcate, 'name'), 0, 20),
            ]);
        }

        if ($json) {
            $this->jsonResponse(
                ['ok' => $done > 0, 'files' => $urcate, 'errors' => $errors] + ($done === 0 ? ['error' => $errors[0] ?? 'Nu am urcat nimic.'] : []),
                $done > 0 ? 200 : 422
            );
            return;
        }

        if ($done > 0) {
            Flash::set('success', $done === 1 ? 'Fișierul a fost urcat în Bunny.' : $done . ' fișiere au fost urcate în Bunny.');
        }
        if ($errors !== []) {
            Flash::set('error', implode(' ', array_slice($errors, 0, 3)));
        }

        header('Location: ' . $this->bunnyMediaUrl($path));
    }

    public function bunnyCreateFolder(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $path = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $name = BunnyStorage::sanitizeName((string) ($_POST['name'] ?? ''));
        $client = $this->bunnyClient();
        $inchis = $this->bunnyLocked($this->db(), $path);

        if ($inchis !== null) {
            Flash::set('error', $this->bunnyLockedMessage($inchis));
        } elseif ($client === null) {
            Flash::set('error', 'Integrarea bunny.net nu este configurată.');
        } elseif ($name === '') {
            Flash::set('error', 'Numele folderului este obligatoriu.');
        } elseif (FileVersions::isArchivePath($path === '' ? $name : $path . '/' . $name)) {
            Flash::set('error', $this->mesajArhiva());
        } else {
            try {
                $client->createFolder($path === '' ? $name : $path . '/' . $name);
                Flash::set('success', 'Folderul „' . $name . '” a fost creat în Bunny.');
            } catch (Throwable $e) {
                Flash::set('error', $e->getMessage());
            }
        }

        header('Location: ' . $this->bunnyMediaUrl($path));
    }

    public function bunnyDelete(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $parent = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $target = BunnyStorage::normalizePath((string) ($_POST['target'] ?? ''));
        $isFolder = (string) ($_POST['type'] ?? 'file') === 'folder';
        $client = $this->bunnyClient();
        $db = $this->db();

        if ($client === null) {
            Flash::set('error', 'Integrarea bunny.net nu este configurată.');
        } elseif ($target === '') {
            Flash::set('error', 'Nu am primit ce anume să șterg.');
        } elseif (($busy = $this->bunnyBusyWith($db, $target, $isFolder)) !== null) {
            // Ștergerea nu se ia înapoi, deci nu trece peste munca altuia.
            Flash::set('error', $busy);
        } else {
            try {
                if ($isFolder) {
                    $client->deleteFolder($target);
                    Flash::set('success', 'Folderul a fost șters din Bunny.');
                } else {
                    $client->deleteFile($target);
                    Flash::set('success', 'Fișierul a fost șters din Bunny.');
                }
                if ($db instanceof PDO) {
                    // Fără asta, lacătul ar rămâne agățat de o cale moartă și un
                    // fișier viitor cu același nume ar părea ocupat din prima.
                    FileLocks::forget($db, $target, $isFolder);
                    // Cu parola pleacă și copiile din `_versiuni` ale folderului: altfel ar rămâne deschise oricui.
                    if ($isFolder && FolderPasswords::forgetPrefix($db, $target) > 0) {
                        FileVersions::forgetArchive($db, $client, $target);
                    }
                    AdminActivityLog::log($db, 'bunny_delete', ['target' => $target, 'folder' => $isFolder]);
                }
            } catch (Throwable $e) {
                Flash::set('error', $e->getMessage());
            }
        }

        header('Location: ' . $this->bunnyMediaUrl($parent));
    }

    /**
     * Trece fișierele bifate din Bunny în Galerie, ca înregistrări care arată
     * spre adresa de pe CDN. De acolo sunt folosibile în pagini, produse și blog.
     */
    public function bunnyImportToGallery(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $path = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $client = $this->bunnyClient();
        $db = $this->db();

        if ($client === null || !$db instanceof PDO) {
            Flash::set('error', 'Integrarea bunny.net sau conexiunea DB nu este disponibilă.');
            header('Location: ' . $this->bunnyMediaUrl($path));
            return;
        }
        if (!$client->hasCdnUrl()) {
            Flash::set('error', 'Adaugă întâi adresa Pull Zone (CDN) în setări, altfel fișierele nu au adresă publică.');
            header('Location: ' . $this->bunnyMediaUrl($path));
            return;
        }
        // Trimiterea în Galerie face fișierul vizibil pe site: un folder cu
        // parolă n-are voie să iasă pe ușa asta cât e închis.
        if (($inchis = $this->bunnyLocked($db, $path)) !== null) {
            Flash::set('error', $this->bunnyLockedMessage($inchis));
            header('Location: ' . $this->bunnyMediaUrl($path));
            return;
        }

        $paths = $_POST['paths'] ?? [];
        if (!is_array($paths) || $paths === []) {
            Flash::set('error', 'Nu ai bifat niciun fișier.');
            header('Location: ' . $this->bunnyMediaUrl($path));
            return;
        }

        $folderId = (int) ($_POST['folder_id'] ?? 0);

        $exists = $db->prepare('SELECT id FROM gallery_images WHERE image_url = :url LIMIT 1');
        $insert = $db->prepare(
            'INSERT INTO gallery_images (title, media_type, image_url, folder_id, alt_text, sort_order, is_active)
             VALUES (:title, :media_type, :image_url, :folder_id, :alt_text, 0, 1)'
        );

        $imported = 0;
        $skipped = 0;
        $unsupported = 0;
        $protejate = 0;
        foreach ($paths as $rawPath) {
            $filePath = BunnyStorage::normalizePath((string) $rawPath);
            if ($filePath === '') {
                continue;
            }
            // Fiecare cale bifată, nu doar folderul paginii: în Galerie fișierul devine public pe site, deci nimic
            // dintr-un folder cu parolă (sau din copiile lui din `_versiuni`) nu trece, nici deschis.
            if (FolderPasswords::guardFor($db, $filePath) !== null) {
                $protejate++;
                continue;
            }
            // Galeria ține doar imagini și clipuri; un PDF acolo ar apărea rupt.
            $mediaType = BunnyStorage::mediaType($filePath);
            if ($mediaType === 'file') {
                $unsupported++;
                continue;
            }
            $url = $client->publicUrl($filePath);
            if ($url === '') {
                continue;
            }

            $exists->execute(['url' => $url]);
            if ($exists->fetchColumn() !== false) {
                $skipped++;
                continue;
            }

            $baseName = basename($filePath);
            $title = trim((string) (preg_replace(
                '/\s+/',
                ' ',
                str_replace(['-', '_'], ' ', pathinfo($baseName, PATHINFO_FILENAME))
            ) ?? ''));

            // `title` e VARCHAR(190), `alt_text` VARCHAR(255): tăiem numele lungi.
            $title = mb_substr($title !== '' ? $title : $baseName, 0, 190);

            $insert->execute([
                'title' => $title,
                'media_type' => $mediaType,
                'image_url' => $url,
                'folder_id' => $folderId > 0 ? $folderId : null,
                'alt_text' => mb_substr($title, 0, 255),
            ]);
            $imported++;
        }

        if ($imported > 0) {
            Flash::set('success', $imported . ' fișiere din Bunny au fost adăugate în Galerie.'
                . ($skipped > 0 ? ' ' . $skipped . ' erau deja acolo.' : ''));
        } elseif ($skipped > 0) {
            Flash::set('success', 'Fișierele bifate erau deja în Galerie.');
        } elseif ($unsupported === 0 && $protejate === 0) {
            Flash::set('error', 'Nu am putut importa fișierele bifate.');
        }
        if ($unsupported > 0) {
            Flash::set('error', $unsupported . ' fișiere au fost sărite: Galeria ține doar imagini și clipuri.');
        }
        if ($protejate > 0) {
            Flash::set('error', $protejate === 1
                ? 'Un fișier e într-un folder cu parolă și nu a plecat în Galerie: acolo ar deveni public pe site.'
                : $protejate . ' fișiere sunt într-un folder cu parolă și nu au plecat în Galerie: acolo ar deveni publice pe site.');
        }

        header('Location: ' . $this->bunnyMediaUrl($path));
    }



    /**
     * Pune sau schimbă parola unui folder.
     *
     * Parola nouă nu se poate pune peste una veche fără s-o știi — altfel
     * oricine ar putea ocoli protecția schimbând-o. Singura excepție e
     * Administratorul General, ca o parolă uitată să nu însemne un folder
     * pierdut pentru totdeauna; resetarea lui se scrie în jurnal.
     */
    public function bunnyFolderProtect(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $parent = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $target = BunnyStorage::normalizePath((string) ($_POST['target'] ?? ''));
        $parola = (string) ($_POST['password'] ?? '');
        $confirmare = (string) ($_POST['password_confirm'] ?? '');
        $veche = (string) ($_POST['current_password'] ?? '');
        $indiciu = trim((string) ($_POST['hint'] ?? ''));
        $db = $this->db();
        $redirect = $this->bunnyMediaUrl($parent);

        if (!$db instanceof PDO || $target === '') {
            Flash::set('error', 'Nu am primit folderul.');
            header('Location: ' . $redirect);
            return;
        }
        if ($parola !== $confirmare) {
            Flash::set('error', 'Cele două parole nu se potrivesc.');
            header('Location: ' . $redirect);
            return;
        }

        $general = Auth::isGeneralAdmin();
        if (($refuz = $this->refuzParola($db, $target, $veche, $general, true)) !== null) {
            Flash::set('error', $refuz);
            header('Location: ' . $redirect);
            return;
        }
        $existenta = FolderPasswords::find($db, $target);

        $rezultat = FolderPasswords::protect(
            $db,
            $target,
            $parola,
            $indiciu,
            (int) (Auth::id() ?? 0),
            $this->currentAdminEmail(),
            $existenta === null
        );
        if (!$rezultat['ok']) {
            Flash::set('error', $rezultat['error']);
            header('Location: ' . $redirect);
            return;
        }

        AdminActivityLog::log($db, $existenta === null ? 'bunny_folder_protect' : 'bunny_folder_password_change', [
            'folder' => $target,
            'resetat_de_general' => $existenta !== null && $general && !FolderPasswords::verify($veche, $existenta),
        ]);

        Flash::set('success', $existenta === null
            ? 'Folderul „' . basename($target) . '” are acum parolă.'
            : 'Parola folderului „' . basename($target) . '” a fost schimbată. Cine îl avea deschis trebuie s-o scrie din nou.');
        header('Location: ' . $redirect);
    }

    /** Scoate parola unui folder. Aceleași reguli ca la schimbare. */
    public function bunnyFolderUnprotect(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $parent = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $target = BunnyStorage::normalizePath((string) ($_POST['target'] ?? ''));
        $veche = (string) ($_POST['current_password'] ?? '');
        $db = $this->db();
        $redirect = $this->bunnyMediaUrl($parent);

        if (!$db instanceof PDO || $target === '') {
            Flash::set('error', 'Nu am primit folderul.');
            header('Location: ' . $redirect);
            return;
        }

        $existenta = FolderPasswords::find($db, $target);
        if ($existenta === null) {
            Flash::set('error', FolderPasswords::indisponibil($db)
                ? $this->bunnyLockedMessage(['no_db' => true])
                : 'Folderul ăsta n-are parolă.');
            header('Location: ' . $redirect);
            return;
        }

        $general = Auth::isGeneralAdmin();
        if (($refuz = $this->refuzParola($db, $target, $veche, $general, false)) !== null) {
            Flash::set('error', $refuz);
            header('Location: ' . $redirect);
            return;
        }
        $stiaParola = FolderPasswords::verify($veche, $existenta);

        FolderPasswords::remove($db, $target);

        AdminActivityLog::log($db, 'bunny_folder_unprotect', [
            'folder' => $target,
            'fara_parola' => !$stiaParola,
        ]);

        Flash::set('success', 'Folderul „' . basename($target) . '” nu mai are parolă.');
        header('Location: ' . $redirect);
    }

    /** Deschide un folder cu parolă pentru sesiunea curentă. */
    public function bunnyFolderUnlock(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $target = BunnyStorage::normalizePath((string) ($_POST['target'] ?? ''));
        $catre = BunnyStorage::normalizePath((string) ($_POST['path'] ?? $target));
        $parola = (string) ($_POST['password'] ?? '');
        $db = $this->db();

        if (!$db instanceof PDO || $target === '') {
            Flash::set('error', 'Nu am primit folderul.');
            header('Location: ' . $this->bunnyMediaUrl(''));
            return;
        }

        $rezultat = FolderPasswords::unlock($db, FolderPasswords::whoSession(), $target, $parola, (int) (Auth::id() ?? 0));
        if (!$rezultat['ok']) {
            AdminActivityLog::log($db, 'bunny_folder_unlock_failed', [
                'folder' => $target,
                'motiv' => $rezultat['reason'],
            ]);
            Flash::set('error', $this->mesajParolaRefuzata($rezultat));
            header('Location: ' . $this->bunnyMediaUrl($catre));
            return;
        }

        header('Location: ' . $this->bunnyMediaUrl($catre));
    }

    /** Închide la loc un folder deschis, fără să aștepte expirarea. */
    public function bunnyFolderLock(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $target = BunnyStorage::normalizePath((string) ($_POST['target'] ?? ''));
        $db = $this->db();
        if ($db instanceof PDO) {
            FolderPasswords::lock($db, FolderPasswords::whoSession(), $target !== '' ? $target : null);
        }

        Flash::set('success', $target !== ''
            ? 'Folderul „' . basename($target) . '” s-a închis la loc.'
            : 'Toate folderele cu parolă s-au închis la loc.');
        header('Location: ' . $this->bunnyMediaUrl($target !== '' ? dirname($target) === '.' ? '' : dirname($target) : ''));
    }

    public function bunnyAppAccess(): void
    {
        if (!$this->guard()) {
            return;
        }

        $db = $this->db();
        $adminId = (int) (Auth::id() ?? 0);

        // Cheia nou generată se arată o singură dată, imediat după creare.
        $freshToken = (string) ($_SESSION['bunny_fresh_token'] ?? '');
        unset($_SESSION['bunny_fresh_token']);

        $settings = Settings::all($db);
        $appPath = BunnyStorage::normalizePath((string) ($settings['bunny_app_download_path'] ?? ''));

        // Executabilul urcat în Bunny, dacă e acolo: administratorii îl iau din
        // admin, nu de pe GitHub, și nu le trebuie niciun cont în plus.
        $appFile = null;
        if ($appPath !== '' && (string) ($settings['bunny_enabled'] ?? '0') === '1') {
            $client = BunnyStorage::fromSettings($settings);
            if ($client !== null) {
                try {
                    $appFile = $client->fileInfo($appPath);
                } catch (Throwable) {
                    $appFile = null;
                }
            }
        }

        // Administratorul General vede cheile tuturor și le poate retrage (un calculator pierdut al unui coleg).
        $general = Auth::isGeneralAdmin();
        $cheiAltii = [];
        if ($general && $db instanceof PDO) {
            $cheiAltii = array_values(array_filter(
                AppTokens::allActive($db),
                static fn (array $cheie): bool => (int) ($cheie['admin_id'] ?? 0) !== $adminId
            ));
        }

        View::render('admin/bunny-app', [
            'title' => 'Aplicația de desktop',
            'settings' => $settings,
            'tokens' => $db instanceof PDO ? AppTokens::forAdmin($db, $adminId) : [],
            'otherTokens' => $cheiAltii,
            'maxTokens' => AppTokens::MAX_ACTIVE,
            'freshToken' => $freshToken,
            'adminEmail' => $this->currentAdminEmail(),
            'apiBaseUrl' => $this->appUrl(),
            'appFile' => $appFile,
            'appPath' => $appPath,
        ], 'admin/layout');
    }

    public function bunnyAppTokenCreate(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid('/admin/bunny/app')) {
            return;
        }

        $db = $this->db();
        $adminId = (int) (Auth::id() ?? 0);
        if (!$db instanceof PDO || $adminId <= 0) {
            Flash::set('error', 'Nu am putut genera cheia.');
            header('Location: /admin/bunny/app');
            return;
        }

        if (AppTokens::activeCount($db, $adminId) >= AppTokens::MAX_ACTIVE) {
            Flash::set('error', 'Ai deja ' . AppTokens::MAX_ACTIVE . ' chei active, cât se poate. Retrage una pe care n-o mai folosești, apoi generează alta.');
            header('Location: /admin/bunny/app');
            return;
        }

        $issued = AppTokens::issue($db, $adminId, (string) ($_POST['name'] ?? ''));
        if ($issued === null) {
            Flash::set('error', 'Nu am putut genera cheia.');
            header('Location: /admin/bunny/app');
            return;
        }

        $_SESSION['bunny_fresh_token'] = $issued['token'];
        AdminActivityLog::log($db, 'app_token_issue', ['token_id' => $issued['id']]);

        Flash::set('success', 'Cheie generată. Copiaz-o acum — nu se mai poate vedea după ce pleci de pe pagină.');
        header('Location: /admin/bunny/app');
    }

    public function bunnyAppTokenRevoke(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid('/admin/bunny/app')) {
            return;
        }

        $db = $this->db();
        $adminId = (int) (Auth::id() ?? 0);
        $tokenId = (int) ($_POST['token_id'] ?? 0);

        // Administratorul General poate retrage cheia oricui; ceilalți doar pe ale lor.
        if ($db instanceof PDO && AppTokens::revoke($db, $tokenId, $adminId, Auth::isGeneralAdmin())) {
            AdminActivityLog::log($db, 'app_token_revoke', ['token_id' => $tokenId]);
            Flash::set('success', 'Cheia a fost retrasă. Aplicația de pe acel calculator nu mai are acces.');
        } else {
            Flash::set('error', 'Nu am putut retrage cheia.');
        }

        header('Location: /admin/bunny/app');
    }

    /** Preia un fișier pentru editare din interfața web. */
    public function bunnyCheckout(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $parent = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $target = BunnyStorage::normalizePath((string) ($_POST['target'] ?? ''));
        $note = trim((string) ($_POST['note'] ?? ''));
        $db = $this->db();

        if (!$db instanceof PDO || $target === '') {
            Flash::set('error', 'Nu am putut prelua fișierul.');
            header('Location: ' . $this->bunnyMediaUrl($parent));
            return;
        }

        if (($inchis = $this->bunnyLocked($db, $target)) !== null) {
            Flash::set('error', $this->bunnyLockedMessage($inchis));
            header('Location: ' . $this->bunnyMediaUrl($parent));
            return;
        }

        $settings = Settings::all($db);
        $result = FileLocks::acquire(
            $db,
            $target,
            (int) (Auth::id() ?? 0),
            $this->currentAdminEmail(),
            $note,
            FileLocks::expireHours($settings)
        );

        if ($result['ok']) {
            Flash::set('success', 'Ai preluat „' . basename($target) . '”. Descarcă-l, modifică-l, apoi încarcă versiunea nouă.');
        } else {
            Flash::set('error', $result['reason'] === 'locked'
                ? 'Fișierul este preluat de ' . (string) ($result['lock']['owner_label'] ?? 'altcineva') . ' din ' . (string) ($result['lock']['locked_at_human'] ?? '') . '.'
                : 'Nu am putut prelua fișierul.');
        }

        header('Location: ' . $this->bunnyMediaUrl($parent));
    }


    /** Redenumește un fișier din Bunny. Vezi `DesktopApiController::rename` pentru reguli. */
    public function bunnyRename(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $parent = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $target = BunnyStorage::normalizePath((string) ($_POST['target'] ?? ''));
        $wanted = BunnyStorage::sanitizeName((string) ($_POST['new_name'] ?? ''));
        $db = $this->db();
        $redirect = $this->bunnyMediaUrl($parent);

        if (!$db instanceof PDO || $target === '' || $wanted === '') {
            Flash::set('error', 'Lipsește fișierul sau numele nou.');
            header('Location: ' . $redirect);
            return;
        }

        if (($inchis = $this->bunnyLocked($db, $target)) !== null) {
            Flash::set('error', $this->bunnyLockedMessage($inchis));
            header('Location: ' . $redirect);
            return;
        }

        if ((string) ($_POST['type'] ?? 'file') === 'folder') {
            $this->bunnyRenameFolder($db, $target, $wanted, $redirect);
            return;
        }
        if (FileVersions::isArchivePath($target)) {
            Flash::set('error', $this->mesajArhiva());
            header('Location: ' . $redirect);
            return;
        }

        $lock = FileLocks::find($db, $target);
        if ($lock !== null && (int) ($lock['admin_id'] ?? 0) !== (int) (Auth::id() ?? 0)) {
            Flash::set('error', 'Fișierul este deschis de ' . (string) ($lock['owner_label'] ?? 'altcineva') . '. Nu-l pot redenumi acum.');
            header('Location: ' . $redirect);
            return;
        }

        $folder = str_contains($target, '/') ? substr($target, 0, (int) strrpos($target, '/')) : '';
        $destination = $folder === '' ? $wanted : $folder . '/' . $wanted;
        if ($destination === $target) {
            header('Location: ' . $redirect);
            return;
        }
        if (FileVersions::isArchivePath($destination)) {
            Flash::set('error', $this->mesajArhiva());
            header('Location: ' . $redirect);
            return;
        }

        $client = $this->bunnyClient();
        if ($client === null) {
            Flash::set('error', 'Integrarea bunny.net nu este configurată.');
            header('Location: ' . $redirect);
            return;
        }

        try {
            if ($client->exists($destination)) {
                Flash::set('error', 'Există deja un fișier cu numele „' . $wanted . '” în folderul ăsta.');
                header('Location: ' . $redirect);
                return;
            }
            $client->moveFile($target, $destination);
        } catch (Throwable $e) {
            Flash::set('error', $e->getMessage());
            header('Location: ' . $redirect);
            return;
        }

        FileLocks::repath($db, $target, $destination);
        FileVersions::repath($db, $target, $destination);

        AdminActivityLog::log($db, 'bunny_rename', ['from' => $target, 'to' => $destination]);

        Flash::set('success', 'Redenumit în „' . $wanted . '”.');
        header('Location: ' . $redirect);
    }

    /**
     * Redenumește un folder cu tot ce are în el.
     *
     * Bunny n-are redenumire nici la foldere, deci fiecare fișier trece prin
     * server: se copiază tot sub numele nou și abia apoi se șterge folderul
     * vechi. Cât timp cineva are un fișier preluat dinăuntru, operația se
     * refuză — i-ar dispărea calea de sub mână.
     *
     * Atenție: linkurile publice către fișierele din folder se schimbă odată
     * cu el, exact ca la redenumirea unui fișier.
     */
    private function bunnyRenameFolder(PDO $db, string $target, string $wanted, string $redirect): void
    {
        if (FileVersions::isArchivePath($target)) {
            Flash::set('error', 'Folderul „' . FileVersions::ARCHIVE_FOLDER . '” ține copiile de siguranță ale '
                . 'fișierelor. Redenumit, istoricul ar arăta spre fișiere care nu mai există.');
            header('Location: ' . $redirect);
            return;
        }

        $parinte = str_contains($target, '/') ? substr($target, 0, (int) strrpos($target, '/')) : '';
        if (FileVersions::isArchivePath($parinte === '' ? $wanted : $parinte . '/' . $wanted)) {
            Flash::set('error', $this->mesajArhiva());
            header('Location: ' . $redirect);
            return;
        }
        // Ca la ștergere: un subfolder cu parolă închis pentru cel logat (literele mari nu contează) oprește redenumirea.
        $sub = FolderPasswords::lockedUnder($db, FolderPasswords::whoSession(), $target);
        if ($sub !== null) {
            Flash::set('error', ($sub['no_db'] ?? false) === true
                ? $this->bunnyLockedMessage($sub)
                : 'În folder e un subfolder cu parolă, „' . basename((string) $sub['folder_path'])
                    . '”. Deschide-l întâi, ca să poți redenumi tot.');
            header('Location: ' . $redirect);
            return;
        }

        $blocking = FileLocks::blockedUnder($db, $target, (int) (Auth::id() ?? 0));
        if ($blocking !== null) {
            Flash::set('error', 'În folder e ceva la lucru: „' . basename((string) $blocking['file_path'])
                . '” este deschis de ' . (string) ($blocking['owner_label'] ?? 'altcineva')
                . '. Redenumește folderul după ce termină.');
            header('Location: ' . $redirect);
            return;
        }

        $parent = str_contains($target, '/') ? substr($target, 0, (int) strrpos($target, '/')) : '';
        $destination = $parent === '' ? $wanted : $parent . '/' . $wanted;
        if ($destination === $target) {
            header('Location: ' . $redirect);
            return;
        }

        $client = $this->bunnyClient();
        if ($client === null) {
            Flash::set('error', 'Integrarea bunny.net nu este configurată.');
            header('Location: ' . $redirect);
            return;
        }

        try {
            $moved = $client->moveFolder($target, $destination);
        } catch (Throwable $e) {
            Flash::set('error', $e->getMessage());
            header('Location: ' . $redirect);
            return;
        }

        FileLocks::repathPrefix($db, $target, $destination);
        FileVersions::repathPrefix($db, $target, $destination);
        // Parola merge după folder. Altfel ar rămâne agățată de o cale moartă,
        // iar folderul, sub numele nou, ar apărea deschis pentru toată lumea.
        // La fel copiile lui din `_versiuni`: sub calea veche n-ar mai avea parolă.
        if (FolderPasswords::repathPrefix($db, $target, $destination) > 0) {
            FileVersions::moveArchive($db, $client, $target, $destination);
        }

        AdminActivityLog::log($db, 'bunny_rename_folder', [
            'from' => $target,
            'to' => $destination,
            'files' => $moved,
        ]);

        Flash::set('success', 'Folderul se numește acum „' . $wanted . '”'
            . ($moved > 0 ? ', cu tot cu cele ' . $moved . ' fișiere din el.' : '.'));
        header('Location: ' . $redirect);
    }

    /** Eliberează un fișier preluat. Administratorul General poate forța. */
    public function bunnyRelease(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $parent = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $target = BunnyStorage::normalizePath((string) ($_POST['target'] ?? ''));
        $db = $this->db();

        if (!$db instanceof PDO || $target === '') {
            Flash::set('error', 'Nu am putut elibera fișierul.');
            header('Location: ' . $this->bunnyMediaUrl($parent));
            return;
        }

        if (($inchis = $this->bunnyLocked($db, $target)) !== null) {
            Flash::set('error', $this->bunnyLockedMessage($inchis));
            header('Location: ' . $this->bunnyMediaUrl($parent));
            return;
        }

        $force = Auth::isGeneralAdmin();
        $result = FileLocks::release($db, $target, (int) (Auth::id() ?? 0), $force);

        if ($result['ok']) {
            Flash::set('success', $result['reason'] === 'forced'
                ? 'Ai eliberat forțat „' . basename($target) . '”, preluat de ' . (string) ($result['lock']['owner_label'] ?? 'altcineva') . '.'
                : 'Ai eliberat „' . basename($target) . '”.');
            if ($result['reason'] === 'forced') {
                AdminActivityLog::log($db, 'file_lock_forced_release', [
                    'path' => $target,
                    'owner' => (string) ($result['lock']['admin_email'] ?? ''),
                ]);
            }
        } else {
            Flash::set('error', 'Fișierul este preluat de ' . (string) ($result['lock']['owner_label'] ?? 'altcineva') . '.');
        }

        header('Location: ' . $this->bunnyMediaUrl($parent));
    }

    /**
     * Trimite fișierul către browser, luat din Bunny cu cheia serverului.
     * Documentele de lucru nu trec prin adresa publică de CDN.
     *
     * Fișierul trece printr-un fișier temporar de pe disc (nu în memorie). Cu `drag=1` (adresa pe care scriptul paginii o
     * pune în `DownloadURL` când un fișier e tras din pagină pe desktop, în Chrome și Edge): browserul salvează orice
     * primește sub numele fișierului, deci un refuz e un 403 sau 404 cu un text scurt, niciodată o redirecționare spre
     * pagina de logare (care s-ar salva în locul fișierului).
     */
    public function bunnyDownload(): void
    {
        $tras = (string) ($_GET['drag'] ?? '') === '1';
        if ($tras) {
            $cale = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/admin/bunny/download'), PHP_URL_PATH) ?: '/admin/bunny/download');
            if (!Auth::check() || !Auth::canAccessPath($cale)) {
                $this->textRefuz(403, 'Sesiunea adminului a expirat sau nu ai acces la fișiere. Deschide din nou pagina și trage fișierul încă o dată.');
                return;
            }
        } elseif (!$this->guard()) {
            return;
        }

        $target = BunnyStorage::normalizePath((string) ($_GET['path'] ?? ''));
        $client = $this->bunnyClient();
        $inapoi = $this->bunnyMediaUrl(str_contains($target, '/') ? substr($target, 0, (int) strrpos($target, '/')) : '');
        $refuz = function (int $cod, string $mesaj, string $unde) use ($tras): void {
            if ($tras) {
                $this->textRefuz($cod, $mesaj);
                return;
            }
            Flash::set('error', $mesaj);
            header('Location: ' . $unde);
        };

        if ($client === null || $target === '') {
            $refuz(404, 'Nu am putut descărca fișierul.', '/admin/bunny');
            return;
        }
        if (($inchis = $this->bunnyLocked($this->db(), $target)) !== null) {
            $refuz(403, $this->bunnyLockedMessage($inchis), $inapoi);
            return;
        }

        try {
            $temporar = BunnyStorage::fisierTemporar('descarca-');
        } catch (Throwable $e) {
            $refuz(503, $e->getMessage(), $inapoi);
            return;
        }
        try {
            $client->downloadToFile($target, $temporar);
        } catch (Throwable $e) {
            @unlink($temporar);
            $refuz(404, $e->getMessage(), $inapoi);
            return;
        }

        // Sesiunea nu mai e scrisă de aici: o închidem, ca o descărcare lungă să nu țină pe loc celelalte pagini ale omului.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string) (filesize($temporar) ?: 0));
        header('Content-Disposition: ' . $this->dispozitie(basename($target)));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        $this->trimiteFisier($temporar);
        @unlink($temporar);
    }

    /**
     * „Descarcă selecția (ZIP)”: fișierele și folderele bifate într-o singură arhivă ZIP, scrisă din mers (App\Support\ZipFlux):
     * fiecare fișier vine din Bunny într-un fișier temporar și trece în arhivă în bucăți, deci nici serverul, nici browserul nu
     * țin totul în memorie. Înainte de primul octet: parolele (un folder închis, oricât de adânc, oprește tot, ca la ștergere),
     * `_versiuni` (doar din interiorul ei), garda de mărime. Un fișier care nu se poate citi la mijloc intră în `_ERORI.txt`.
     */
    public function bunnyZip(): void
    {
        if (!$this->guard()) {
            return;
        }
        $path = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $inapoi = $this->bunnyMediaUrl($path);
        if (!$this->formularValid($inapoi)) {
            return;
        }

        $db = $this->db();
        $client = $this->bunnyClient();
        if ($client === null) {
            Flash::set('error', 'Integrarea bunny.net nu este configurată.');
            header('Location: ' . $inapoi);
            return;
        }
        $fisiere = $this->caiBifate($_POST['paths'] ?? []);
        $foldere = $this->caiBifate($_POST['folders'] ?? []);
        if ($fisiere === [] && $foldere === []) {
            Flash::set('error', 'Nu ai bifat nimic de descărcat.');
            header('Location: ' . $inapoi);
            return;
        }

        try {
            $lista = $this->listaZip($db, $client, $path, $fisiere, $foldere);
        } catch (Throwable $e) {
            Flash::set('error', $e->getMessage());
            header('Location: ' . $inapoi);
            return;
        }
        if ($lista['fisiere'] === [] && $lista['foldere'] === []) {
            Flash::set('error', 'Nu e nimic de pus în arhivă' . ($lista['sarite'] > 0 ? ' (arhiva de versiuni se descarcă doar din interiorul ei).' : '.'));
            header('Location: ' . $inapoi);
            return;
        }

        if ($db instanceof PDO) {
            AdminActivityLog::log($db, 'bunny_zip', [
                'folder' => $path,
                'files' => count($lista['fisiere']),
                'bytes' => $lista['octeti'],
                'items' => array_slice([...$foldere, ...$fisiere], 0, 20),
            ]);
        }

        $numeArhiva = count($foldere) === 1 && $fisiere === []
            ? basename($foldere[0])
            : ($path !== '' ? basename($path) : 'fisiere') . '-' . date('Ymd-Hi');
        $numeArhiva = BunnyStorage::sanitizeName($numeArhiva);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        @set_time_limit(0);
        // Fiecare bucată pleacă imediat: fără comprimarea ieșirii de către PHP (ar ține arhiva în buffer) și fără bufferele paginii.
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: ' . $this->dispozitie(($numeArhiva !== '' ? $numeArhiva : 'fisiere') . '.zip'));
        header('X-Accel-Buffering: no');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        $zip = new ZipFlux(static function (string $octeti): void {
            echo $octeti;
            flush();
        });
        foreach ($lista['foldere'] as $folder) {
            $zip->adaugaFolder($folder);
        }
        $erori = [];
        foreach ($lista['fisiere'] as $fisier) {
            if (connection_aborted()) {
                return;
            }
            try {
                $temporar = BunnyStorage::fisierTemporar('zip-');
            } catch (Throwable $e) {
                $erori[] = $fisier['nume'] . ': ' . $e->getMessage();
                continue;
            }
            try {
                $client->downloadToFile($fisier['cale'], $temporar);
                $zip->adaugaFisier($fisier['nume'], $temporar, $fisier['moment']);
            } catch (Throwable $e) {
                $erori[] = $fisier['nume'] . ': ' . $e->getMessage();
            } finally {
                @unlink($temporar);
            }
        }
        if ($erori !== []) {
            $zip->adaugaText('_ERORI.txt', "Fișierele de mai jos n-au putut fi citite din bunny.net și lipsesc din arhivă:\r\n\r\n"
                . implode("\r\n", $erori) . "\r\n");
        }
        $zip->inchide();
    }

    /**
     * „Mută în…” și tragerea unui fișier sau folder pe un folder, pe o bucată din calea de sus sau pe „↰ Sus”: un element pe
     * cerere (scriptul paginii le trimite pe rând, cu `Accept: application/json`; fără script, formularul, cu mesajul pe
     * pagină). `simulare=1`: doar verificările și avertismentele (Galeria, parola), nimic mutat. Un nume luat la destinație
     * primește „-1” (ca la urcare); niciodată peste altceva. Mutarea se poate anula 10 minute (`bunnyMoveUndo`).
     */
    public function bunnyMove(): void
    {
        if (!$this->gardaJson()) {
            return;
        }
        $path = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        if (!$this->formularValid($this->bunnyMediaUrl($path))) {
            return;
        }
        // Copierea și ștergerea originalului merg până la capăt și dacă browserul închide cererea între timp.
        @ignore_user_abort(true);

        $db = $this->db();
        $client = $this->bunnyClient();
        $rezultat = !$db instanceof PDO || $client === null
            ? ['ok' => false, 'cod' => 503, 'error' => 'Integrarea bunny.net sau baza de date nu sunt disponibile acum.']
            : $this->mutaElement(
                $db,
                $client,
                BunnyStorage::normalizePath((string) ($_POST['target'] ?? '')),
                (string) ($_POST['type'] ?? 'file') === 'folder',
                BunnyStorage::normalizePath((string) ($_POST['destination'] ?? '')),
                null,
                (string) ($_POST['simulare'] ?? '') === '1'
            );
        if (($rezultat['ok'] ?? false) === true && ($rezultat['mutat'] ?? false) === true) {
            $rezultat['anulare'] = $this->tineMinteMutarea((string) $rezultat['from'], (string) $rezultat['to'], (bool) $rezultat['folder']);
        }
        $this->raspundeMutare($rezultat, $path);
    }

    /** „Anulează” după o mutare (cel mult 10 minute, aceeași sesiune, aceleași verificări): înapoi în folderul de unde a plecat. */
    public function bunnyMoveUndo(): void
    {
        if (!$this->gardaJson()) {
            return;
        }
        $path = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        if (!$this->formularValid($this->bunnyMediaUrl($path))) {
            return;
        }

        @ignore_user_abort(true);
        $id = (string) ($_POST['id'] ?? '');
        $mutari = $this->mutariRecente();
        $mutare = $mutari[$id] ?? null;
        $db = $this->db();
        $client = $this->bunnyClient();
        if ($mutare === null) {
            $rezultat = ['ok' => false, 'cod' => 410, 'error' => 'Mutarea nu mai poate fi anulată (au trecut cele '
                . self::ANULARE_MINUTE . ' minute sau a fost deja anulată). Mută elementul înapoi de mână.'];
        } elseif (!$db instanceof PDO || $client === null) {
            $rezultat = ['ok' => false, 'cod' => 503, 'error' => 'Integrarea bunny.net sau baza de date nu sunt disponibile acum.'];
        } else {
            $deUnde = (string) $mutare['from'];
            $parinte = str_contains($deUnde, '/') ? substr($deUnde, 0, (int) strrpos($deUnde, '/')) : '';
            $rezultat = $this->mutaElement($db, $client, (string) $mutare['to'], (bool) $mutare['folder'], $parinte, basename($deUnde), false, true);
            if (($rezultat['ok'] ?? false) === true) {
                unset($mutari[$id]);
                $_SESSION['bunny_mutari'] = $mutari;
            }
        }
        $this->raspundeMutare($rezultat, $path);
    }

    /**
     * Folderele unui folder, pentru alegerea destinației din „Mută în…” (răsfoire pe rând, fără tot copacul): JSON, fără
     * `_versiuni`; un folder cu parolă închis apare cu `locked`, iar conținutul lui nu se arată.
     */
    public function bunnyFolderList(): void
    {
        if (!$this->gardaJson()) {
            return;
        }
        $path = BunnyStorage::normalizePath((string) ($_GET['path'] ?? ''));
        $db = $this->db();
        $client = $this->bunnyClient();
        // 409, nu 5xx: integrarea oprită sau neconfigurată e o stare a site-ului, nu o eroare a serverului.
        if ($client === null || !$db instanceof PDO) {
            $this->jsonResponse(['ok' => false, 'error' => 'Integrarea bunny.net nu este configurată.'], 409);
            return;
        }
        if (FileVersions::isArchivePath($path)) {
            $this->jsonResponse(['ok' => false, 'error' => $this->mesajArhivaMutare()], 409);
            return;
        }
        if (($inchis = $this->bunnyLocked($db, $path)) !== null) {
            $this->jsonResponse(['ok' => false, 'error' => $this->bunnyLockedMessage($inchis), 'folder' => (string) $inchis['folder_path']],
                ($inchis['no_db'] ?? false) === true ? 503 : 423);
            return;
        }
        try {
            $foldere = $client->listPath($path)['folders'];
        } catch (Throwable $e) {
            $this->jsonResponse(['ok' => false, 'error' => $e->getMessage()], 502);
            return;
        }
        $lista = [];
        foreach ($foldere as $folder) {
            $cale = (string) $folder['path'];
            if (FileVersions::isArchivePath($cale)) {
                continue;
            }
            $lista[] = [
                'name' => (string) $folder['name'],
                'path' => $cale,
                'protected' => FolderPasswords::find($db, $cale) !== null,
                // Fără să prelungească deschiderea folderelor doar pentru că apar în listă.
                'locked' => FolderPasswords::lockedFor($db, FolderPasswords::whoSession(), $cale, false) !== null,
            ];
        }
        $this->jsonResponse(['ok' => true, 'path' => $path, 'folders' => $lista]);
    }

    /** Încarcă versiunea nouă a unui fișier preluat, păstrând copia veche. */
    public function bunnyReplace(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!$this->formularValid($this->bunnyMediaUrl((string) ($_POST['path'] ?? '')))) {
            return;
        }

        $parent = BunnyStorage::normalizePath((string) ($_POST['path'] ?? ''));
        $target = BunnyStorage::normalizePath((string) ($_POST['target'] ?? ''));
        $db = $this->db();
        $redirect = $this->bunnyMediaUrl($parent);

        if (!$db instanceof PDO || $target === '') {
            Flash::set('error', 'Nu am putut încărca versiunea nouă.');
            header('Location: ' . $redirect);
            return;
        }

        if (($inchis = $this->bunnyLocked($db, $target)) !== null) {
            Flash::set('error', $this->bunnyLockedMessage($inchis));
            header('Location: ' . $redirect);
            return;
        }
        if (FileVersions::isArchivePath($target)) {
            Flash::set('error', $this->mesajArhiva());
            header('Location: ' . $redirect);
            return;
        }

        $adminId = (int) (Auth::id() ?? 0);
        $lock = FileLocks::find($db, $target);
        if ($lock === null) {
            Flash::set('error', 'Preia întâi fișierul, apoi încarcă versiunea nouă.');
            header('Location: ' . $redirect);
            return;
        }
        if ((int) ($lock['admin_id'] ?? 0) !== $adminId) {
            Flash::set('error', 'Fișierul este preluat de ' . (string) ($lock['owner_label'] ?? 'altcineva') . '.');
            header('Location: ' . $redirect);
            return;
        }

        $upload = $_FILES['file'] ?? null;
        if (is_array($upload) && (in_array((int) ($upload['error'] ?? 0), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            || (int) ($upload['size'] ?? 0) > self::MAX_UPLOAD_BYTES)) {
            Flash::set('error', $this->mesajPreaMare());
            header('Location: ' . $redirect);
            return;
        }
        if (!is_array($upload) || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Flash::set('error', 'Nu ai ales niciun fișier.');
            header('Location: ' . $redirect);
            return;
        }
        $tmp = (string) ($upload['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            Flash::set('error', 'Fișierul primit nu este valid.');
            header('Location: ' . $redirect);
            return;
        }

        $client = $this->bunnyClient();
        if ($client === null) {
            Flash::set('error', 'Integrarea bunny.net nu este configurată.');
            header('Location: ' . $redirect);
            return;
        }

        $settings = Settings::all($db);
        FileVersions::archive($db, $client, $target, $adminId, $this->currentAdminEmail(), FileVersions::keepCount($settings));

        try {
            $client->uploadFile($target, $tmp);
        } catch (Throwable $e) {
            Flash::set('error', $e->getMessage());
            header('Location: ' . $redirect);
            return;
        }

        if (!isset($_POST['keep_lock'])) {
            FileLocks::release($db, $target, $adminId);
        }

        Flash::set('success', 'Versiunea nouă a fost salvată. Copia veche a rămas în istoric.');
        header('Location: ' . $redirect);
    }

    /** Emailul administratorului logat, pentru evidența lacătelor. */
    private function currentAdminEmail(): string
    {
        $db = $this->db();
        $adminId = Auth::id();
        if (!$db instanceof PDO || $adminId === null) {
            return '';
        }

        try {
            $stmt = $db->prepare('SELECT email FROM admins WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $adminId]);
            $email = $stmt->fetchColumn();
        } catch (Throwable) {
            return '';
        }

        return $email !== false ? (string) $email : '';
    }

    /**
     * Motivul pentru care ceva nu poate fi atins acum, sau null dacă e liber.
     * La folder se uită la tot ce conține, oricât de adânc.
     */
    private function bunnyBusyWith(?PDO $db, string $target, bool $isFolder): ?string
    {
        $inchis = $this->bunnyLocked($db, $target);
        if ($inchis !== null) {
            return $this->bunnyLockedMessage($inchis);
        }
        if (FileVersions::isArchivePath($target)) {
            return 'Folderul „' . FileVersions::ARCHIVE_FOLDER . '” ține copiile de siguranță ale fișierelor. '
                . 'Nu se atinge de aici.';
        }
        if (!$db instanceof PDO) {
            return null;
        }

        $me = (int) (Auth::id() ?? 0);
        if ($isFolder) {
            // Un subfolder cu parolă închis pentru cel logat: n-are voie să șteargă ce n-are voie să vadă.
            $sub = FolderPasswords::lockedUnder($db, FolderPasswords::whoSession(), $target);
            if ($sub !== null) {
                return ($sub['no_db'] ?? false) === true
                    ? $this->bunnyLockedMessage($sub)
                    : 'În folder e un subfolder cu parolă, „' . basename((string) $sub['folder_path'])
                        . '”. Deschide-l întâi, ca să poți șterge tot.';
            }
            $blocking = FileLocks::blockedUnder($db, $target, $me);

            return $blocking === null ? null : 'În folder e ceva la lucru: „'
                . basename((string) $blocking['file_path']) . '” este deschis de '
                . (string) ($blocking['owner_label'] ?? 'altcineva') . '.';
        }

        $lock = FileLocks::find($db, $target);
        if ($lock === null || (int) ($lock['admin_id'] ?? 0) === $me || FileLocks::isExpired($lock)) {
            return null;
        }

        return 'Fișierul este deschis de ' . (string) ($lock['owner_label'] ?? 'altcineva') . '.';
    }

    /**
     * Folderul cu parolă care ține închisă calea asta pentru cel logat acum,
     * sau null dacă e liberă — fie nu e păzită, fie a fost deja deschisă.
     *
     * Fără bază de date nu se poate ști ce e închis, iar atunci răspunsul e
     * „închis": o barieră care dispare când baza sughiță n-ar fi o barieră.
     *
     * @return array<string, mixed>|null
     */
    private function bunnyLocked(?PDO $db, string $path): ?array
    {
        if (!$db instanceof PDO) {
            return ['folder_path' => BunnyStorage::normalizePath($path), 'hint' => null, 'no_db' => true];
        }

        return FolderPasswords::lockedFor($db, FolderPasswords::whoSession(), $path);
    }

    /**
     * De ce nu se poate pune, schimba sau scoate parola folderului, sau null dacă se poate.
     *
     * Ținta trebuie să fie un folder care există (nu un fișier, nu arhiva), iar folderele cu parolă de deasupra ei
     * trebuie să fie deschise pentru cel logat: altfel cine n-are parola lui `contracte` ar pune una a lui pe
     * `contracte/2026` și ar intra cu ea. Parola actuală (la schimbare și la scoatere) se verifică prin aceeași
     * numărătoare de greșeli ca deblocarea, ca formularul să nu fie o ușă fără limită de încercări. Administratorul
     * General e scutit (resetarea lui se scrie în jurnal).
     */
    private function refuzParola(PDO $db, string $target, string $veche, bool $general, bool $punere): ?string
    {
        if (FileVersions::isArchivePath($target)) {
            return 'Arhiva de versiuni nu poate primi parolă.';
        }
        if (FolderPasswords::indisponibil($db)) {
            return $this->bunnyLockedMessage(['no_db' => true]);
        }
        if ($punere) {
            $client = $this->bunnyClient();
            if ($client === null) {
                return 'Integrarea bunny.net nu este configurată.';
            }
            try {
                $esteFolder = $client->folderExists($target);
            } catch (Throwable $e) {
                return $e->getMessage();
            }
            if (!$esteFolder) {
                return 'Parola se pune doar pe un folder care există.';
            }
        }
        if ($general) {
            return null;
        }

        $parinte = str_contains($target, '/') ? substr($target, 0, (int) strrpos($target, '/')) : '';
        $deasupra = $parinte === '' ? null : FolderPasswords::lockedChain($db, FolderPasswords::whoSession(), $parinte);
        if ($deasupra !== null) {
            return 'Folderul „' . basename((string) $deasupra['folder_path'])
                . '” de deasupra are parolă. Deschide-l întâi, apoi pune sau schimbă parola de aici.';
        }

        if (FolderPasswords::find($db, $target) === null) {
            return null;
        }
        $verificare = FolderPasswords::checkPassword(
            $db,
            FolderPasswords::whoSession(),
            $target,
            $veche,
            (int) (Auth::id() ?? 0)
        );
        if ($verificare['reason'] === 'ok') {
            return null;
        }

        return $verificare['reason'] === 'wrong_password'
            ? ($punere ? 'Parola actuală a folderului nu e bună.' : 'Parola folderului nu e bună.')
            : $this->mesajParolaRefuzata($verificare);
    }

    /** @param array{reason: string, wait_minutes: int} $rezultat */
    private function mesajParolaRefuzata(array $rezultat): string
    {
        return match ($rezultat['reason']) {
            'throttled' => 'Prea multe încercări greșite. Mai așteaptă ' . $rezultat['wait_minutes'] . ' minute.',
            'unavailable' => $this->bunnyLockedMessage(['no_db' => true]),
            default => 'Parola nu e bună.',
        };
    }

    private function mesajArhiva(): string
    {
        return 'Folderul „' . FileVersions::ARCHIVE_FOLDER . '” ține copiile de siguranță ale fișierelor și se '
            . 'completează singur. Nu se urcă, nu se creează și nu se redenumește nimic în el de mână.';
    }

    private function mesajPreaMare(): string
    {
        return 'Fișierul e prea mare: limita este de ' . intdiv(self::MAX_UPLOAD_BYTES, 1024 * 1024) . ' MB pe fișier.';
    }

    /**
     * Zonele detectate cu cheia de cont, ținute în sesiune câteva minute (cu parolele lor; nu ajung în pagină).
     *
     * @return list<array<string, mixed>>
     */
    private function zoneDetectate(): array
    {
        $salvate = $_SESSION['bunny_detected_zones'] ?? null;
        if (!is_array($salvate) || !is_array($salvate['zone'] ?? null)
            || (int) ($salvate['la'] ?? 0) < time() - self::ZONE_DETECTATE_MINUTE * 60) {
            unset($_SESSION['bunny_detected_zones']);

            return [];
        }

        return array_values(array_filter($salvate['zone'], 'is_array'));
    }

    /** Ce i se spune omului despre un folder închis. */
    private function bunnyLockedMessage(array $guard): string
    {
        if (($guard['no_db'] ?? false) === true) {
            return 'Nu pot verifica acum parolele folderelor, așa că nu deschid nimic. Încearcă din nou peste puțin.';
        }

        return 'Folderul „' . basename((string) $guard['folder_path'])
            . '” are parolă. Deschide-l întâi, apoi încearcă din nou.';
    }

    private function bunnyClient(): ?BunnyStorage
    {
        $settings = Settings::all($this->db());
        if ((string) ($settings['bunny_enabled'] ?? '0') !== '1') {
            return null;
        }

        return BunnyStorage::fromSettings($settings);
    }

    private function bunnyMediaUrl(string $path): string
    {
        $path = BunnyStorage::normalizePath($path);

        return '/admin/bunny' . ($path !== '' ? '?path=' . rawurlencode($path) : '');
    }

    /** @return list<array{name: string, path: string}> */
    private function bunnyBreadcrumbs(string $path): array
    {
        $crumbs = [];
        $current = '';
        foreach (explode('/', BunnyStorage::normalizePath($path)) as $segment) {
            if ($segment === '') {
                continue;
            }
            $current = $current === '' ? $segment : $current . '/' . $segment;
            $crumbs[] = ['name' => $segment, 'path' => $current];
        }

        return $crumbs;
    }

    /** @param array<string, true> $taken */
    private function bunnyFreeName(string $name, array $taken): string
    {
        return BunnyStorage::pickFreeName($name, $taken);
    }

    /**
     * Normalizează `$_FILES['câmp']` (multiplu sau simplu) într-o listă de fișiere.
     *
     * @return list<array{name: string, tmp_name: string, error: int, size: int}>
     */
    private function normalizeUploadedFiles(mixed $field): array
    {
        if (!is_array($field)) {
            return [];
        }

        $names = $field['name'] ?? null;
        if (!is_array($names)) {
            if ((string) $names === '') {
                return [];
            }
            return [[
                'name' => (string) $names,
                'tmp_name' => (string) ($field['tmp_name'] ?? ''),
                'error' => (int) ($field['error'] ?? UPLOAD_ERR_NO_FILE),
                'size' => (int) ($field['size'] ?? 0),
            ]];
        }

        $files = [];
        foreach (array_keys($names) as $index) {
            $name = (string) ($names[$index] ?? '');
            $error = (int) ($field['error'][$index] ?? UPLOAD_ERR_NO_FILE);
            if ($name === '' || $error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $files[] = [
                'name' => $name,
                'tmp_name' => (string) ($field['tmp_name'][$index] ?? ''),
                'error' => $error,
                'size' => (int) ($field['size'][$index] ?? 0),
            ];
        }

        return $files;
    }

    /**
     * Jetonul formularului (AdminCsrf) e cel al sesiunii? Altfel mesajul și întoarcerea la pagina de unde a venit formularul,
     * fără să se facă nimic.
     */
    private function formularValid(string $inapoi): bool
    {
        // Cerere mai mare decât `post_max_size`: PHP aruncă tot corpul, deci lipsesc și jetonul, și fișierele. Altfel
        // omul ar citi „sesiunea a expirat” pentru un fișier prea mare.
        if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            if ($this->cereJson()) {
                $this->jsonResponse(['ok' => false, 'error' => $this->mesajPreaMare()], 413);
                return false;
            }
            Flash::set('error', $this->mesajPreaMare());
            header('Location: ' . $inapoi);
            return false;
        }
        if (AdminCsrf::valid()) {
            return true;
        }
        // Scriptul paginii (fetch): JSON, cu jetonul trimis în antetul X-CSRF-Token.
        if ($this->cereJson()) {
            $this->jsonResponse(['ok' => false, 'error' => 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.'], 403);
            return false;
        }
        Flash::set('error', 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.');
        header('Location: ' . $inapoi);
        return false;
    }

    /** Cererea vine din scriptul paginii și așteaptă JSON (`Accept: application/json`)? */
    private function cereJson(): bool
    {
        return str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
    }

    /** Garda adminului; pentru scriptul paginii, 401/403 JSON în loc de redirecționare (fetch ar urma-o spre pagina de logare). */
    private function gardaJson(): bool
    {
        if (!$this->cereJson()) {
            return $this->guard();
        }
        if (!Auth::check()) {
            $this->jsonResponse(['ok' => false, 'error' => 'Sesiunea adminului a expirat. Reîncarcă pagina și loghează-te din nou.'], 401);
            return false;
        }
        $cale = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/admin'), PHP_URL_PATH) ?: '/admin');
        if (!Auth::canAccessPath($cale)) {
            $this->jsonResponse(['ok' => false, 'error' => 'Nu ai permisiunea necesară pentru această secțiune.'], 403);
            return false;
        }
        return true;
    }

    /** Un refuz fără redirecționare (descărcarea trasă pe desktop): codul și un text scurt. */
    private function textRefuz(int $cod, string $mesaj): void
    {
        http_response_code($cod);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $mesaj, "\n";
    }

    /** `Content-Disposition: attachment` cu numele în ASCII și în UTF-8 (RFC 6266), fără ghilimele sau rânduri noi. */
    private function dispozitie(string $nume): string
    {
        $nume = str_replace(["\r", "\n", '"', '\\'], '', $nume);
        $ascii = (string) preg_replace('/[^\x20-\x7E]/', '_', $nume);

        return 'attachment; filename="' . ($ascii !== '' ? $ascii : 'fisier') . '"; filename*=UTF-8\'\'' . rawurlencode($nume);
    }

    /** Trimite un fișier de pe disc în bucăți de 1 MB (fără să-l citească întreg în memorie). */
    private function trimiteFisier(string $fisier): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $citire = @fopen($fisier, 'rb');
        if ($citire === false) {
            return;
        }
        while (!feof($citire) && !connection_aborted()) {
            $bucata = fread($citire, 1048576);
            if ($bucata === false) {
                break;
            }
            echo $bucata;
            flush();
        }
        fclose($citire);
    }

    /**
     * Căile bifate (`paths[]`, `folders[]`), curățate, fără dubluri.
     *
     * @return list<string>
     */
    private function caiBifate(mixed $brut): array
    {
        if (!is_array($brut)) {
            return [];
        }
        $cai = [];
        foreach ($brut as $cale) {
            $cale = is_string($cale) ? BunnyStorage::normalizePath($cale) : '';
            if ($cale !== '') {
                $cai[$cale] = true;
            }
        }

        return array_keys($cai);
    }

    /**
     * Ce intră în arhiva ZIP: fișierele (calea din zonă, numele din arhivă, momentul) și folderele goale, după verificări.
     * Un folder sau fișier închis cu parolă (sau un subfolder închis al unui folder bifat) oprește tot, cu mesaj; `_versiuni`
     * se sare dacă pagina nu e chiar în ea; peste ZIP_MAX_FISIERE fișiere sau ZIP_MAX_OCTETI, refuz.
     *
     * @param list<string> $fisiere
     * @param list<string> $foldere
     * @return array{fisiere: list<array{cale: string, nume: string, moment: int}>, foldere: list<string>, octeti: int, sarite: int}
     */
    private function listaZip(?PDO $db, BunnyStorage $client, string $path, array $fisiere, array $foldere): array
    {
        $inArhiva = FileVersions::isArchivePath($path);
        $rezultat = ['fisiere' => [], 'foldere' => [], 'octeti' => 0, 'sarite' => 0];
        $liste = [];
        $listeaza = static function (string $folder) use ($client, &$liste): array {
            return $liste[$folder] ??= $client->listPath($folder);
        };
        $moment = static function (array $fisier): int {
            $t = strtotime((string) ($fisier['updated_at'] ?? '') . ' UTC');
            return $t !== false ? $t : 0;
        };
        $adauga = function (string $cale, string $nume, int $marime, int $cand) use (&$rezultat): void {
            $rezultat['fisiere'][] = ['cale' => $cale, 'nume' => $nume, 'moment' => $cand];
            $rezultat['octeti'] += $marime;
            if (count($rezultat['fisiere']) > self::ZIP_MAX_FISIERE || $rezultat['octeti'] > self::ZIP_MAX_OCTETI) {
                throw new \RuntimeException('Selecția e prea mare pentru o arhivă: cel mult ' . self::ZIP_MAX_FISIERE . ' de fișiere și '
                    . intdiv(self::ZIP_MAX_OCTETI, 1024 * 1024 * 1024) . ' GB odată. Bifează mai puține (sau descarcă folderele pe rând).');
            }
        };

        foreach ($fisiere as $cale) {
            if (FileVersions::isArchivePath($cale) && !$inArhiva) {
                $rezultat['sarite']++;
                continue;
            }
            if (($inchis = $this->bunnyLocked($db, $cale)) !== null) {
                throw new \RuntimeException($this->bunnyLockedMessage($inchis));
            }
            $parinte = str_contains($cale, '/') ? substr($cale, 0, (int) strrpos($cale, '/')) : '';
            $gasit = null;
            foreach ($listeaza($parinte)['files'] as $fisier) {
                if ((string) $fisier['path'] === $cale) {
                    $gasit = $fisier;
                    break;
                }
            }
            if ($gasit === null) {
                throw new \RuntimeException('Fișierul „' . basename($cale) . '” nu mai există. Reîncarcă pagina.');
            }
            $adauga($cale, basename($cale), (int) $gasit['size'], $moment($gasit));
        }

        foreach ($foldere as $radacina) {
            if (FileVersions::isArchivePath($radacina) && !$inArhiva) {
                $rezultat['sarite']++;
                continue;
            }
            if (($inchis = $this->bunnyLocked($db, $radacina)) !== null) {
                throw new \RuntimeException($this->bunnyLockedMessage($inchis));
            }
            if ($db instanceof PDO && ($sub = FolderPasswords::lockedUnder($db, FolderPasswords::whoSession(), $radacina)) !== null) {
                throw new \RuntimeException(($sub['no_db'] ?? false) === true
                    ? $this->bunnyLockedMessage($sub)
                    : 'În „' . basename($radacina) . '” e un subfolder cu parolă, „' . basename((string) $sub['folder_path'])
                        . '”. Deschide-l întâi, ca să intre și el în arhivă.');
            }
            $coada = [$radacina];
            while ($coada !== []) {
                $folder = array_shift($coada);
                $continut = $listeaza($folder);
                $relativ = basename($radacina) . substr($folder, strlen($radacina));
                if ($continut['folders'] === [] && $continut['files'] === []) {
                    $rezultat['foldere'][] = $relativ;
                }
                foreach ($continut['folders'] as $sub) {
                    if (FileVersions::isArchivePath((string) $sub['path']) && !$inArhiva) {
                        continue;
                    }
                    $coada[] = (string) $sub['path'];
                }
                foreach ($continut['files'] as $fisier) {
                    $adauga((string) $fisier['path'], $relativ . '/' . $fisier['name'], (int) $fisier['size'], $moment($fisier));
                }
            }
        }

        return $rezultat;
    }

    /** Calea relativă a unui fișier dintr-un folder tras din calculator: fiecare segment curățat ca un nume, cel mult 20. */
    private function subcaleCurata(string $subcale): string
    {
        $segmente = [];
        foreach (explode('/', str_replace('\\', '/', $subcale)) as $segment) {
            $curat = BunnyStorage::sanitizeName($segment);
            if ($curat !== '') {
                $segmente[] = $curat;
            }
        }

        return implode('/', array_slice($segmente, 0, 20));
    }

    /**
     * Numele ocupate dintr-un folder (litere mici), ca `BunnyStorage::existingNames`, dar o listă care nu se poate citi e o
     * eroare, nu „folder gol”: altfel „-1” n-ar ști de nimic și fișierul nou ar scrie peste cel de acolo.
     *
     * @return array<string, true>
     */
    private function numeOcupate(BunnyStorage $client, string $folder): array
    {
        $continut = $client->listPath($folder);
        $ocupate = [];
        foreach ([...$continut['folders'], ...$continut['files']] as $element) {
            $ocupate[strtolower((string) $element['name'])] = true;
        }

        return $ocupate;
    }

    private function mesajArhivaMutare(): string
    {
        return 'Folderul „' . FileVersions::ARCHIVE_FOLDER . '” ține copiile de siguranță ale fișierelor: nu se mută nimic din el '
            . 'sau în el. Copiile merg singure după fișierul lor.';
    }

    /**
     * Mută un fișier sau un folder în alt folder (sau îl aduce înapoi, la anulare). Verificările: nimic din sau spre
     * `_versiuni`; sursa și destinația nu sunt închise cu parolă pentru cel logat; destinația există; un folder nu intră în el
     * însuși; un fișier preluat de altcineva nu se mută (lacătul propriu merge după el); la un folder, ca la redenumire:
     * un subfolder cu parolă închis sau un fișier preluat de altcineva dinăuntru oprește mutarea, iar peste 400 de elemente
     * se refuză. Numele luat la destinație primește „-1”. Apoi copierea (prin fișiere temporare) și ștergerea originalului,
     * lacătele, istoricul, parolele și copiile din `_versiuni` mutate după el, și un rând `bunny_move` în Jurnal activitate.
     *
     * @return array<string, mixed> `ok`, `cod` (starea HTTP), `error` sau datele mutării (și avertismentele: `gallery`,
     *                              `left_protected`, `into_protected`)
     */
    private function mutaElement(
        PDO $db,
        BunnyStorage $client,
        string $target,
        bool $isFolder,
        string $destination,
        ?string $numeDorit = null,
        bool $simulare = false,
        bool $anulare = false
    ): array {
        $refuz = static fn (int $cod, string $mesaj): array => ['ok' => false, 'cod' => $cod, 'error' => $mesaj];
        if ($target === '') {
            return $refuz(422, 'Nu am primit ce anume să mut.');
        }
        if (FileVersions::isArchivePath($target) || FileVersions::isArchivePath($destination)) {
            return $refuz(409, $this->mesajArhivaMutare());
        }
        foreach ([$target, $destination] as $cale) {
            if (($inchis = $this->bunnyLocked($db, $cale)) !== null) {
                return $refuz(($inchis['no_db'] ?? false) === true ? 503 : 423, $this->bunnyLockedMessage($inchis));
            }
        }
        $parinte = str_contains($target, '/') ? substr($target, 0, (int) strrpos($target, '/')) : '';
        $nume = $numeDorit ?? basename($target);
        if ($parinte === $destination && $nume === basename($target)) {
            return ['ok' => true, 'cod' => 200, 'mutat' => false, 'message' => '„' . basename($target) . '” e deja în folderul ăsta.'];
        }
        if ($isFolder && ($destination === $target || str_starts_with($destination . '/', $target . '/'))) {
            return $refuz(409, 'Nu pot muta folderul „' . basename($target) . '” în el însuși.');
        }

        $me = (int) (Auth::id() ?? 0);
        try {
            if ($destination !== '' && !$client->folderExists($destination)) {
                return $refuz(404, 'Folderul „' . basename($destination) . '” nu mai există. Reîncarcă pagina.');
            }
            if ($isFolder ? !$client->folderExists($target) : !$client->exists($target)) {
                return $refuz(404, ($isFolder ? 'Folderul' : 'Fișierul') . ' „' . basename($target) . '” nu mai există. Reîncarcă pagina.');
            }
            $ocupate = $this->numeOcupate($client, $destination);
        } catch (Throwable $e) {
            return $refuz(502, $e->getMessage());
        }
        if ($isFolder) {
            $sub = FolderPasswords::lockedUnder($db, FolderPasswords::whoSession(), $target);
            if ($sub !== null) {
                return $refuz(423, ($sub['no_db'] ?? false) === true
                    ? $this->bunnyLockedMessage($sub)
                    : 'În folder e un subfolder cu parolă, „' . basename((string) $sub['folder_path']) . '”. Deschide-l întâi, ca să poți muta tot.');
            }
            $blocking = FileLocks::blockedUnder($db, $target, $me);
            if ($blocking !== null) {
                return $refuz(409, 'În folder e ceva la lucru: „' . basename((string) $blocking['file_path']) . '” este deschis de '
                    . (string) ($blocking['owner_label'] ?? 'altcineva') . '. Mută folderul după ce termină.');
            }
        } else {
            $lock = FileLocks::find($db, $target);
            if ($lock !== null && (int) ($lock['admin_id'] ?? 0) !== $me && !FileLocks::isExpired($lock)) {
                return $refuz(409, 'Fișierul este deschis de ' . (string) ($lock['owner_label'] ?? 'altcineva') . '. Nu-l pot muta acum.');
            }
        }

        $final = BunnyStorage::pickFreeName($nume, $ocupate);
        $to = $destination === '' ? $final : $destination . '/' . $final;

        // Avertismentele: pozele din Galerie care arată spre adresa veche de pe CDN; ieșirea dintr-un folder cu parolă.
        $galerie = 0;
        $adresa = $client->publicUrl($target);
        if ($adresa !== '') {
            try {
                $stmt = $db->prepare($isFolder
                    ? "SELECT COUNT(*) FROM gallery_images WHERE image_url LIKE :prefix ESCAPE '|'"
                    : 'SELECT COUNT(*) FROM gallery_images WHERE image_url = :prefix');
                $stmt->execute(['prefix' => $isFolder ? str_replace(['|', '%', '_'], ['||', '|%', '|_'], $adresa) . '/%' : $adresa]);
                $galerie = (int) $stmt->fetchColumn();
            } catch (Throwable) {
                $galerie = 0;
            }
        }
        $paznicSursa = FolderPasswords::guardFor($db, $parinte);
        $paznicDest = FolderPasswords::guardFor($db, $destination);
        $cheie = static fn (?array $p): string => $p === null ? '' : mb_strtolower((string) $p['folder_path']);
        $iesire = $paznicSursa !== null && $cheie($paznicSursa) !== $cheie($paznicDest);
        $intrare = $paznicDest !== null && $cheie($paznicSursa) !== $cheie($paznicDest);
        $date = [
            'ok' => true,
            'cod' => 200,
            'from' => $target,
            'to' => $to,
            'name' => $final,
            'folder' => $isFolder,
            'renamed' => $final !== $nume,
            'gallery' => $galerie,
            'left_protected' => $iesire,
            'into_protected' => $intrare,
        ];
        if ($simulare) {
            return $date + ['simulare' => true, 'mutat' => false];
        }

        $jurnal = static fn (array $date, array $inPlus = []): array => array_filter([
            'from' => $target,
            'to' => $to,
            'folder' => $isFolder,
            'files' => $date['files'] ?? null,
            'scos_din_folder_cu_parola' => $iesire ? (string) $paznicSursa['folder_path'] : null,
            'galerie' => $galerie > 0 ? $galerie : null,
            'anulare' => $anulare ?: null,
        ] + $inPlus, static fn ($v): bool => $v !== null);
        $acoperire = [];
        try {
            if ($isFolder) {
                // Copia primește parolele originalului cât se face (și rămâne cu ele dacă originalul nu se poate șterge):
                // altfel `dest/contracte`, pe jumătate copiat, ar sta minute întregi fără parolă la vederea oricui.
                $acoperire = FolderPasswords::acoperaCopia($db, $target, $to);
                try {
                    $date['files'] = $client->copyFolder($target, $to, 400, true);
                } catch (Throwable $e) {
                    FolderPasswords::uitaAcoperirea($db, $acoperire);
                    return $refuz(502, $e->getMessage());
                }
                try {
                    $client->deleteFolder($target);
                } catch (Throwable $e) {
                    AdminActivityLog::log($db, 'bunny_move', $jurnal($date, ['original_ramas' => true]));
                    return $refuz(502, 'Folderul a fost copiat în „' . ($destination === '' ? 'rădăcină' : $destination) . '” (ca „' . $final
                        . '”), dar originalul n-a putut fi șters: ' . $e->getMessage() . ' Acum e în ambele locuri, cu aceleași parole; '
                        . 'verifică și șterge-l de mână pe cel vechi.');
                }
            } else {
                $client->moveFileStreamed($target, $to);
            }
        } catch (Throwable $e) {
            return $refuz(502, $e->getMessage());
        }

        if ($isFolder) {
            FileLocks::repathPrefix($db, $target, $to);
            FileVersions::repathPrefix($db, $target, $to);
            FolderPasswords::inlocuiesteAcoperirea($db, $acoperire, $target, $to);
        } else {
            FileLocks::repath($db, $target, $to);
            FileVersions::repath($db, $target, $to);
        }
        // Rândul din jurnal înaintea copiilor din `_versiuni` (multe, la un folder cu istoric): mutarea s-a făcut deja.
        AdminActivityLog::log($db, 'bunny_move', $jurnal($date));
        // Copiile din `_versiuni` merg după fișier (sau folder): păzite de parola noului loc, nu lăsate sub calea veche.
        FileVersions::moveArchive($db, $client, $target, $to);

        return $date + ['mutat' => true];
    }

    /** JSON pentru scriptul paginii; altfel mesajul pe pagină și înapoi la folder. */
    private function raspundeMutare(array $rezultat, string $path): void
    {
        $cod = (int) ($rezultat['cod'] ?? 200);
        unset($rezultat['cod']);
        if ($this->cereJson()) {
            $this->jsonResponse($rezultat, $cod);
            return;
        }
        if (($rezultat['ok'] ?? false) !== true) {
            Flash::set('error', (string) ($rezultat['error'] ?? 'Nu am putut muta.'));
        } elseif (($rezultat['mutat'] ?? false) !== true) {
            Flash::set('success', (string) ($rezultat['message'] ?? 'Nimic de mutat.'));
        } else {
            $unde = dirname((string) $rezultat['to']);
            Flash::set('success', '„' . basename((string) $rezultat['from']) . '” a fost mutat în „' . ($unde === '.' ? 'rădăcină' : $unde) . '”'
                . (($rezultat['renamed'] ?? false) === true ? ', ca „' . (string) $rezultat['name'] . '” (numele era luat)' : '') . '.'
                . ((int) ($rezultat['gallery'] ?? 0) > 0 ? ' Atenție: ' . (int) $rezultat['gallery'] . ' poze din Galerie foloseau adresa veche '
                    . 'de pe CDN; pe site nu se mai văd până nu le pui din nou.' : ''));
        }
        header('Location: ' . $this->bunnyMediaUrl($path));
    }

    /** Ține minte mutarea în sesiune, pentru „Anulează” (cel mult ANULARE_MINUTE minute, ultimele 30). Întoarce cheia ei. */
    private function tineMinteMutarea(string $from, string $to, bool $folder): string
    {
        $mutari = $this->mutariRecente();
        $id = bin2hex(random_bytes(8));
        $mutari[$id] = ['from' => $from, 'to' => $to, 'folder' => $folder, 'la' => time(), 'admin' => (int) (Auth::id() ?? 0)];
        $_SESSION['bunny_mutari'] = array_slice($mutari, -30, null, true);

        return $id;
    }

    /**
     * Mutările din ultimele ANULARE_MINUTE minute ale adminului logat acum: delogarea lasă sesiunea (doar cheile adminului
     * pleacă), deci pe un calculator comun colegul logat după el n-are voie să-i anuleze mutările.
     *
     * @return array<string, array{from: string, to: string, folder: bool, la: int, admin: int}>
     */
    private function mutariRecente(): array
    {
        $mutari = $_SESSION['bunny_mutari'] ?? [];
        if (!is_array($mutari)) {
            return [];
        }
        $eu = (int) (Auth::id() ?? 0);

        return array_filter($mutari, static fn ($m): bool => is_array($m) && (int) ($m['la'] ?? 0) >= time() - self::ANULARE_MINUTE * 60
            && $eu > 0 && (int) ($m['admin'] ?? 0) === $eu);
    }
}

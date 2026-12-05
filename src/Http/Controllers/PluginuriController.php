<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AbonamentCrm;
use App\Support\AdminActivityLog;
use App\Support\AdminCsrf;
use App\Support\Auth;
use App\Support\Flash;
use App\Support\LimitaCereri;
use App\Support\PaginaPluginuri;
use App\Support\View;
use PDO;

/**
 * Pagina „Pluginuri” din admin (docs/PLUGINURI.md, „Pagina Pluginuri”), doar pentru administratorul general (nicio listă de
 * roluri din `Auth` nu are adresa):
 *
 *  - `GET /admin/pluginuri`: toate pluginurile de vânzare, pe categorii, cu starea și prețul lor, plus abonamentul;
 *  - `GET /admin/pluginuri/{cheie}`: detaliile unui plugin (pagina întreagă, sau doar corpul sertarului când o cere
 *    `panou.js`, cu `X-Requested-With: XMLHttpRequest`); 404 pentru o cheie necunoscută, internă sau neportată;
 *  - `POST /admin/pluginuri/cere`: „Vreau acest plugin” / „Vreau să-l păstrez”, trimis la CRM (`AbonamentCrm::trimiteCerere`),
 *    cu jetonul formularului, o limită de 5 cereri pe oră (`LimitaCereri`) și fără a doua cerere pentru același plugin 7 zile.
 *
 * Excepția de la regula „clientul nu vede nimic despre pluginurile pe care nu le are” e doar aici: meniul, Acasă,
 * „Abonamentul tău”, căutarea (în afară de titlul paginii) și site-ul public rămân cum erau.
 *
 * Pagina se vede doar cu comutatorul din CRM pornit (`AbonamentCrm::paginaActiva`; oprit implicit). Altfel toate trei
 * adresele răspund ca o adresă care nu există (404, înaintea gărzii: nici pagina de login, nici redirecționarea rolului).
 */
final class PluginuriController
{
    use Comun;

    public function lista(): void
    {
        if (!$this->vizibila() || !$this->guard()) {
            return;
        }
        header('Cache-Control: no-store, private');
        View::render('admin/pluginuri', [
            'title' => 'Pluginuri',
            'categorii' => PaginaPluginuri::categorii(),
            'crm' => AbonamentCrm::date(),
            'email' => PaginaPluginuri::emailContact(),
        ], 'admin/layout');
    }

    public function detaliu(array $params = []): void
    {
        if (!$this->vizibila() || !$this->guard()) {
            return;
        }
        header('Cache-Control: no-store, private');
        $cheie = (string) ($params['cheie'] ?? '');
        $fragment = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $plugin = preg_match('/^[a-z0-9_]{1,40}$/', $cheie) === 1 ? PaginaPluginuri::plugin($cheie) : null;
        if ($plugin === null) {
            http_response_code(404);
            if ($fragment) {
                header('Content-Type: text/html; charset=utf-8');
                echo '<p class="adm-sertar__eroare">Pluginul nu există.</p>';
                return;
            }
            View::render('admin/pluginuri/lipsa', ['title' => 'Pluginuri'], 'admin/layout');
            return;
        }
        $date = [
            'title' => $plugin['nume'] . ' | Pluginuri',
            'plugin' => $plugin,
            'necesare' => PaginaPluginuri::inchidere($cheie),
            'imagini' => PaginaPluginuri::imagini($cheie),
            'crm' => AbonamentCrm::date(),
            'crmConfigurat' => AbonamentCrm::configurat(),
            'email' => PaginaPluginuri::emailContact(),
            'complet' => !$fragment,
        ];
        if ($fragment) {
            header('Content-Type: text/html; charset=utf-8');
        }
        View::render('admin/pluginuri/detaliu', $date, $fragment ? 'admin/fragment' : 'admin/layout');
    }

    public function cere(): void
    {
        if (!$this->vizibila() || !$this->guard()) {
            return;
        }
        if (!AdminCsrf::valid()) {
            Flash::set('error', 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.');
            $this->inapoi('/admin/pluginuri');
            return;
        }
        $cheie = is_string($_POST['plugin'] ?? null) ? trim($_POST['plugin']) : '';
        $tip = is_string($_POST['tip'] ?? null) ? trim($_POST['tip']) : '';
        $plugin = preg_match('/^[a-z0-9_]{1,40}$/', $cheie) === 1 ? PaginaPluginuri::plugin($cheie) : null;
        if ($plugin === null) {
            Flash::set('error', 'Pluginul cerut nu există.');
            $this->inapoi('/admin/pluginuri');
            return;
        }
        $adresa = '/admin/pluginuri/' . $cheie;
        $potrivit = ($tip === 'activare' && $plugin['baza'] === 'disponibil') || ($tip === 'pastrare' && $plugin['baza'] === 'se_opreste');
        if (!$potrivit) {
            Flash::set('error', $plugin['baza'] === 'activ'
                ? '„' . $plugin['nume'] . '” e deja pornit pe site-ul tău.'
                : 'Cererea nu se potrivește cu starea pluginului. Reîncarcă pagina și încearcă din nou.');
            $this->inapoi($adresa);
            return;
        }
        $mesaj = is_string($_POST['mesaj'] ?? null) ? self::curataMesaj($_POST['mesaj']) : '';
        $email = PaginaPluginuri::emailContact();
        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Cererea nu a putut fi trimisă acum. Încearcă din nou mai târziu sau scrie-ne la ' . $email . '.');
            $this->inapoi($adresa);
            return;
        }

        if (!LimitaCereri::incearca($db, 'cerere_plugin', 5, 60)) {
            $rezultat = ['rezultat' => AbonamentCrm::CERERE_LIMITA];
        } elseif (($locala = AbonamentCrm::cereri()[$cheie] ?? null) !== null) {
            // Cerută deja de pe site în ultimele 7 zile: nicio cerere nouă la CRM.
            $rezultat = ['rezultat' => AbonamentCrm::CERERE_DEJA_CERUTA,
                'cerut_la' => $locala['cerut_la'] ?? date('Y-m-d', $locala['la'])];
        } else {
            $rezultat = AbonamentCrm::trimiteCerere($cheie, $tip, $mesaj, ['nume' => '', 'email' => $this->emailAdmin($db)]);
        }

        AdminActivityLog::log($db, 'cerere_plugin', ['plugin' => $cheie, 'tip' => $tip, 'rezultat' => $rezultat['rezultat']]);

        $nume = $plugin['nume'];
        $cerutLa = isset($rezultat['cerut_la']) ? AbonamentCrm::dataZi((string) $rezultat['cerut_la']) : null;
        [$tipMesaj, $text] = match ($rezultat['rezultat']) {
            AbonamentCrm::CERERE_TRIMISA => ['success', 'Am primit cererea pentru „' . $nume . '”. Te contactăm în curând.'],
            AbonamentCrm::CERERE_DEJA_CERUTA => ['success', 'Ai cerut deja „' . $nume . '” pe '
                . PaginaPluginuri::data($cerutLa ?? time()) . '. Te contactăm în curând.'],
            AbonamentCrm::CERERE_DEJA_ACTIV => ['success', '„' . $nume . '” e deja pornit pentru site-ul tău. Apare aici în cel mult 5 minute.'],
            AbonamentCrm::CERERE_LIMITA => ['error', 'Ai trimis mai multe cereri într-un timp scurt. Încearcă din nou peste o oră.'],
            AbonamentCrm::NECONFIGURAT => ['error', ($tip === 'pastrare' ? 'Ca să-l păstrezi' : 'Ca să ceri acest plugin') . ', scrie-ne la ' . $email . '.'],
            AbonamentCrm::VERIFICARE => ['error', 'Pe copia de verificare cererile nu se trimit.'],
            default => ['error', 'Cererea nu a putut fi trimisă acum. Încearcă din nou mai târziu sau scrie-ne la ' . $email . '.'],
        };
        Flash::set($tipMesaj, $text);
        $this->inapoi($adresa);
    }

    /** Mesajul clientului: fără spații la capete, fără caractere de control (în afară de rândurile noi), cel mult 1000. */
    public static function curataMesaj(string $mesaj): string
    {
        if (preg_match('//u', $mesaj) !== 1) {
            $mesaj = mb_convert_encoding($mesaj, 'UTF-8', 'UTF-8');
        }
        $mesaj = str_replace(["\r\n", "\r"], "\n", $mesaj);
        $mesaj = (string) preg_replace('/[^\P{Cc}\n]/u', '', $mesaj);
        return mb_substr(trim($mesaj), 0, AbonamentCrm::MESAJ_MAXIM);
    }

    private function emailAdmin(PDO $db): string
    {
        $id = Auth::id();
        if ($id === null) {
            return '';
        }
        $interogare = $db->prepare('SELECT email FROM admins WHERE id = ? LIMIT 1');
        $interogare->execute([$id]);
        $email = (string) ($interogare->fetchColumn() ?: '');
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
    }

    /**
     * Comutatorul din CRM e pornit? Dacă nu, răspunde ca la o adresă care nu există și întoarce false: GET primește pagina 404 a
     * site-ului (ca `/admin/<orice>` necunoscut), POST 404-ul scurt al routerului; fără cache.
     */
    private function vizibila(): bool
    {
        if (AbonamentCrm::paginaActiva()) {
            return true;
        }
        header('Cache-Control: no-store, private');
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
            (new SiteController())->paginaNegasita();
            return false;
        }
        http_response_code(404);
        echo 'Pagina nu a fost găsită.';
        return false;
    }

    private function inapoi(string $adresa): void
    {
        header('Location: ' . $adresa, true, 303);
    }
}

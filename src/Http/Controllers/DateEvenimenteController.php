<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AdminActivityLog;
use App\Support\AdminCsrf;
use App\Support\DateEvenimente\Alegere;
use App\Support\DateEvenimente\Date;
use App\Support\DateEvenimente\DateEvenimente;
use App\Support\DateEvenimente\Participanti;
use App\Support\DateEvenimente\Setari;
use App\Support\Flash;
use App\Support\GardaOrigine;
use App\Support\View;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Panoul pluginului „Date pentru evenimente” (docs/PLUGINURI.md; pista K, docs/MAGAZIN-WC.md, „K. Datele evenimentelor”), pentru
 * orice magazin al CMS-ului:
 *
 *  - `GET`/`POST /admin/products/{id}/date`: datele unui produs (adaugă, schimbă ziua, orele, nota, ordinea, ascunde / arată,
 *    șterge doar o dată fără comenzi);
 *  - `GET /admin/products/evenimente`: datele care urmează și cele trecute, cu participanții plătiți ai fiecăreia, și setările
 *    (etichetele datelor din coș și din comandă, textele listei de pe pagina produsului); `POST`: setările;
 *  - `GET /admin/products/evenimente/{id}` (`?toate=1`: și comenzile neplătite sau anulate) și `…/export`: lista participanților unei
 *    date (comanda, numele, emailul, telefonul, starea), în pagină și în CSV.
 * Rutele sunt sub `/admin/products/`, deci le vede și administratorul magazinului (Auth::canAccessPath).
 */
final class DateEvenimenteController
{
    use Comun;

    /** `GET /admin/products/evenimente`. */
    public function lista(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $disponibil = $db instanceof PDO && DateEvenimente::schema($db);
        $urmeaza = [];
        $trecute = [];
        if ($disponibil) {
            $azi = Alegere::azi();
            $randuri = $db->query('SELECT d.id, d.product_id, d.data_inceput, d.data_sfarsit, d.ora_inceput, d.ora_sfarsit, d.toata_ziua, d.nota, d.ordine,
                    d.activ, d.wc_cheie, d.created_at, d.updated_at, p.name AS produs_nume, p.is_active AS produs_activ
                FROM produse_date d JOIN products p ON p.id = d.product_id WHERE p.deleted_at IS NULL
                ORDER BY d.data_inceput, d.ora_inceput, d.id')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($randuri as $r) {
                $d = Date::dupaId($db, (int) $r['id']);
                if ($d === null) {
                    continue;
                }
                $d['produs_nume'] = (string) $r['produs_nume'];
                $d['produs_activ'] = (int) $r['produs_activ'];
                $d['participanti'] = Participanti::numar($db, $d);
                if (Date::inViitor($d, $azi)) {
                    $urmeaza[] = $d;
                } else {
                    $trecute[] = $d;
                }
            }
            $trecute = array_slice(array_reverse($trecute), 0, 200);
        }
        View::render('admin/evenimente', [
            'title' => 'Evenimente',
            'disponibil' => $disponibil,
            'urmeaza' => $urmeaza,
            'trecute' => $trecute,
            'setariEv' => Setari::toate($db instanceof PDO ? $db : null),
        ], 'admin/layout');
    }

    /** `POST /admin/products/evenimente`: etichetele și textele. */
    public function setari(): void
    {
        $inapoi = '/admin/products/evenimente';
        if (!$this->guard() || !$this->formularBun($inapoi)) {
            return;
        }
        $db = $this->db();
        if ($db instanceof PDO) {
            $s = Setari::toate($db);
            $etichete = is_array($_POST['etichete'] ?? null) ? $_POST['etichete'] : [];
            $texte = is_array($_POST['texte'] ?? null) ? $_POST['texte'] : [];
            foreach (array_keys(Setari::IMPLICITE['etichete']) as $k) {
                $s['etichete'][$k] = is_string($etichete[$k] ?? null) ? $etichete[$k] : $s['etichete'][$k];
            }
            foreach (['lista_eticheta', 'lista_gol'] as $k) {
                $s['texte'][$k] = is_string($texte[$k] ?? null) ? $texte[$k] : $s['texte'][$k];
            }
            Setari::salveaza($db, $s);
            AdminActivityLog::log($db, 'date_evenimente_setari', []);
            Flash::set('success', 'Setările evenimentelor au fost salvate.');
        }
        $this->inapoi($inapoi);
    }

    /** `GET /admin/products/evenimente/{id}`: participanții unei date. */
    public function participanti(array $params): void
    {
        if (!$this->guard()) {
            return;
        }
        [$db, $d, $produs] = $this->data((int) ($params['id'] ?? 0));
        if ($d === null) {
            return;
        }
        $toate = ($_GET['toate'] ?? '') === '1';
        $randuri = Participanti::aleDatei($db, $d, $toate);
        View::render('admin/evenimente-data', [
            'title' => 'Participanți: ' . (string) $produs['name'],
            'data' => $d,
            'produs' => $produs,
            'randuri' => $randuri,
            'toate' => $toate,
            'numar' => Participanti::numar($db, $d),
            'trecuta' => !Date::inViitor($d, Alegere::azi()),
        ], 'admin/layout');
    }

    /** `GET /admin/products/evenimente/{id}/export`: lista participanților, CSV. */
    public function export(array $params): void
    {
        if (!$this->guard()) {
            return;
        }
        [$db, $d] = $this->data((int) ($params['id'] ?? 0));
        if ($d === null) {
            return;
        }
        $csv = Participanti::csv(Participanti::aleDatei($db, $d, ($_GET['toate'] ?? '') === '1'));
        AdminActivityLog::log($db, 'date_evenimente_export', ['data_id' => (int) $d['id']]);
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="participanti-' . (string) $d['data_inceput'] . '-' . (int) $d['id'] . '.csv"');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        echo $csv;
    }

    /** `GET /admin/products/{id}/date`: datele unui produs. */
    public function produs(array $params): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $produs = $db instanceof PDO ? $this->produsul($db, (int) ($params['id'] ?? 0)) : null;
        if ($produs === null || !DateEvenimente::schema($db)) {
            Flash::set('error', $produs === null ? 'Produsul nu a fost găsit.' : 'Tabelul datelor lipsește. Rulează migrările.');
            $this->inapoi('/admin/products');
            return;
        }
        $azi = Alegere::azi();
        $date = Date::aleProdusului($db, (int) $produs['id']);
        foreach ($date as &$d) {
            $d['trecuta'] = !Date::inViitor($d, $azi);
            $d['folosiri'] = Date::folosiri($db, (int) $d['id']);
            $d['participanti'] = Participanti::numar($db, $d);
        }
        unset($d);
        View::render('admin/date-produs', [
            'title' => 'Date: ' . (string) $produs['name'],
            'produs' => $produs,
            'date' => $date,
        ], 'admin/layout');
    }

    /** `POST /admin/products/{id}/date`: o acțiune pe datele produsului (`actiune`). */
    public function produsTrimis(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $inapoi = '/admin/products/' . $id . '/date';
        if (!$this->guard() || !$this->formularBun($inapoi)) {
            return;
        }
        $db = $this->db();
        $produs = $db instanceof PDO ? $this->produsul($db, $id) : null;
        if ($produs === null || !DateEvenimente::schema($db)) {
            Flash::set('error', 'Produsul nu a fost găsit.');
            $this->inapoi('/admin/products');
            return;
        }
        $dataId = (int) ($_POST['data'] ?? 0);
        $aDatei = static function () use ($db, $dataId, $id): array {
            $d = Date::dupaId($db, $dataId);
            if ($d === null || $d['product_id'] !== $id) {
                throw new RuntimeException('Data nu mai există.');
            }
            return $d;
        };
        $actiune = (string) ($_POST['actiune'] ?? '');
        try {
            switch ($actiune) {
                case 'adauga':
                    $nou = Date::adauga($db, $id, Date::valori($_POST));
                    $mesaj = 'Data „' . Date::etichetaRo((array) Date::dupaId($db, $nou)) . '” a fost adăugată.';
                    break;
                case 'salveaza':
                    $d = $aDatei();
                    Date::actualizeaza($db, (int) $d['id'], Date::valori($_POST));
                    $mesaj = 'Data a fost salvată.' . (Date::folosiri($db, (int) $d['id']) > 0
                        ? ' Comenzile deja plasate păstrează ce scria la plasare; anunță participanții dacă s-a schimbat ziua sau ora.' : '');
                    break;
                case 'sus':
                case 'jos':
                    $d = $aDatei();
                    Date::muta($db, (int) $d['id'], $actiune === 'sus' ? -1 : 1);
                    $mesaj = 'Ordinea datelor a fost schimbată.';
                    break;
                case 'ascunde':
                case 'arata':
                    $d = $aDatei();
                    Date::seteazaActiv($db, (int) $d['id'], $actiune === 'arata');
                    $mesaj = $actiune === 'arata' ? 'Data se vede din nou (în calendar și la cumpărare).'
                        : 'Data e ascunsă: nu mai apare în calendar și nu se mai poate alege. Comenzile ei rămân.';
                    break;
                case 'sterge':
                    $d = $aDatei();
                    Date::sterge($db, (int) $d['id']);
                    $mesaj = 'Data a fost ștearsă.';
                    break;
                default:
                    throw new RuntimeException('Acțiune necunoscută.');
            }
            AdminActivityLog::log($db, 'date_evenimente_produs', ['product_id' => $id, 'actiune' => $actiune, 'data' => $dataId]);
            Flash::set('success', $mesaj);
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: date evenimente: produsul ' . $id . ': ' . get_class($e) . ': ' . $e->getMessage());
            Flash::set('error', 'Nu s-a putut salva. Încearcă din nou.');
        }
        $this->inapoi($inapoi);
    }

    // ── Ajutoare ────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Baza, data și produsul ei; fără ele, un mesaj și înapoi la listă (null). @return array{0: PDO, 1: ?array<string, mixed>, 2: ?array<string, mixed>} */
    private function data(int $id): array
    {
        $db = $this->db();
        $d = $db instanceof PDO && DateEvenimente::schema($db) ? Date::dupaId($db, $id) : null;
        $produs = $d !== null ? $this->produsul($db, (int) $d['product_id']) : null;
        if ($d === null || $produs === null) {
            Flash::set('error', 'Data nu a fost găsită.');
            $this->inapoi('/admin/products/evenimente');
            return [$db, null, null];
        }
        return [$db, $d, $produs];
    }

    /** @return array<string, mixed>|null */
    private function produsul(PDO $db, int $id): ?array
    {
        $q = $db->prepare('SELECT id, name, slug, wc_id, is_active FROM products WHERE id = ? AND deleted_at IS NULL');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /** Jetonul formularului și aceeași origine; altfel un mesaj și înapoi. */
    private function formularBun(string $inapoi): bool
    {
        if (GardaOrigine::aceeasiOrigine($_SERVER, $this->appUrl()) !== null || !AdminCsrf::valid()) {
            Flash::set('error', 'Sesiunea a expirat. Reîncarcă pagina și încearcă din nou.');
            $this->inapoi($inapoi);
            return false;
        }
        return true;
    }

    private function inapoi(string $catre): void
    {
        header('Location: ' . $catre, true, 303);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AdminActivityLog;
use App\Support\AdminCsrf;
use App\Support\CadouriCheckout;
use App\Support\CheckoutCalculator;
use App\Support\ErpStock;
use App\Support\Flash;
use App\Support\Plugins;
use App\Support\Settings;
use App\Support\View;
use PDO;
use Throwable;

/**
 * Pluginul `cadouri_checkout` (docs/PLUGINURI.md, „Cadouri în Checkout”; App\Support\CadouriCheckout): alegerea cadoului din
 * coș și din checkout (`POST /cos/cadou`, formularul sau JSON) și Marketing → Cadouri în admin (lista cu previzualizarea
 * cardurilor, editorul, ștergerea; doar administratorul general).
 */
final class CadouriController
{
    use Comun;

    /**
     * Alegerea unui cadou (sau 0 = renunț). Jetonul sesiunii (anti-CSRF), un singur cadou, totul verificat pe server pe
     * coșul de acum (CadouriCheckout::alegeDinCerere). Cu `Accept: application/json`: {ok, mesaj, html} (blocul refăcut);
     * altfel înapoi la coș sau la checkout (`redirect_to`, doar acestea două), la blocul cadourilor.
     */
    public function alege(): void
    {
        $inapoi = (string) ($_POST['redirect_to'] ?? '/cos');
        $inapoi = in_array($inapoi, ['/cos', '/checkout'], true) ? $inapoi : '/cos';
        $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        $db = $this->db();

        if (!CadouriCheckout::jetonValid($_POST['jeton'] ?? null)) {
            $this->raspunde($json, $inapoi, false, CadouriCheckout::MESAJ_JETON, 403, $db);
            return;
        }
        $summary = CheckoutCalculator::buildSummary($db, Settings::all($db));
        $rezultat = CadouriCheckout::alegeDinCerere($db, $_POST['cadou'] ?? null, $summary);
        $this->raspunde($json, $inapoi, $rezultat['ok'], $rezultat['mesaj'], $rezultat['ok'] ? 200 : 422, $db, $summary);
    }

    /** @param array<string, mixed>|null $summary */
    private function raspunde(bool $json, string $inapoi, bool $ok, string $mesaj, int $cod, ?PDO $db, ?array $summary = null): void
    {
        header('Cache-Control: no-store, private');
        if (!$json) {
            if (!$ok) {
                Flash::set('error', $mesaj);
            }
            header('Location: ' . $inapoi . '#cadouri', true, 303);
            return;
        }
        $html = '';
        if ($summary !== null) {
            $stare = CadouriCheckout::stare($db, $summary);
            if ($stare !== null) {
                if (!$ok) {
                    $stare['mesaj'] = $mesaj;
                }
                $html = View::fragment('site/components/cadouri', [
                    'stareCadouri' => $stare,
                    'modCadouri' => $inapoi === '/checkout' ? 'checkout' : 'cos',
                ]);
            }
        }
        $this->jsonResponse(['ok' => $ok, 'mesaj' => $mesaj, 'ales' => CadouriCheckout::ales(), 'html' => $html], $cod);
    }

    // ── Admin ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function lista(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $disponibil = CadouriCheckout::disponibil($db);
        $cadouri = $disponibil ? CadouriCheckout::lista($db) : [];
        // Previzualizarea cardurilor (fără coș): la o valoare a comenzii aleasă în pagină (implicit 0).
        $valoare = str_replace(',', '.', trim((string) ($_GET['valoare'] ?? '')));
        $valoare = is_numeric($valoare) ? max(0.0, min(1000000.0, round((float) $valoare, 2))) : null;
        View::render('admin/cadouri', [
            'title' => 'Cadouri',
            'disponibil' => $disponibil,
            'cadouri' => $cadouri,
            'stocuri' => $disponibil ? CadouriCheckout::stocuri($db, $cadouri) : [],
            'valoarePrevizualizare' => $valoare,
            'previzualizare' => $disponibil ? $this->previzualizare($db, $cadouri, $valoare) : null,
        ], 'admin/layout');
    }

    /**
     * Cardurile cum le vede clientul, la o valoare a coșului: cadourile active acum, cu stoc (celelalte nu apar pe site).
     * Fără valoare aleasă: pragul cel mai mic.
     *
     * @param list<array<string, mixed>> $cadouri
     */
    private function previzualizare(?PDO $db, array $cadouri, ?float $valoare): ?array
    {
        if (!$db instanceof PDO) {
            return null;
        }
        $vizibile = CadouriCheckout::cuStoc($db, CadouriCheckout::deArata($db));
        if ($vizibile === []) {
            return null;
        }
        if ($valoare === null) {
            // Implicit: pragul cel mai mic, deci primul cadou deblocat, iar cele cu prag mai mare blocate.
            $valoare = min(array_map(static fn (array $c): float => (float) $c['prag'], $vizibile));
        }
        foreach ($vizibile as &$c) {
            $c['deblocat'] = CadouriCheckout::deblocat($valoare, (float) $c['prag']);
            $c['lipsa'] = $c['deblocat'] ? 0.0 : round(max(0.0, (float) $c['prag'] - $valoare), 2);
        }
        unset($c);
        return ['baza' => $valoare, 'cadouri' => $vizibile, 'ales' => 0, 'mesaj' => null, 'jeton' => ''];
    }

    public function nou(): void
    {
        if (!$this->guard()) {
            return;
        }
        $this->editor(CadouriCheckout::nou(), []);
    }

    /** @param array<string, string> $params */
    public function editeaza(array $params): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $id = ctype_digit((string) ($params['id'] ?? '')) ? (int) $params['id'] : 0;
        $cadou = $db instanceof PDO && CadouriCheckout::disponibil($db) ? CadouriCheckout::citeste($db, $id) : null;
        if ($cadou === null) {
            Flash::set('error', 'Cadoul nu există.');
            header('Location: /admin/cadouri');
            return;
        }
        $this->editor($cadou, []);
    }

    public function salveaza(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $id = ctype_digit((string) ($_POST['id'] ?? '')) ? (int) $_POST['id'] : 0;
        $inapoi = $id > 0 ? '/admin/cadouri/' . $id : '/admin/cadouri/nou';
        if (!AdminCsrf::valid()) {
            Flash::set('error', 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.');
            header('Location: ' . $inapoi);
            return;
        }
        if (!$db instanceof PDO || !CadouriCheckout::disponibil($db)) {
            Flash::set('error', 'Tabelele cadourilor lipsesc: rulează migrările (scripts/migreaza.php --aplica).');
            header('Location: /admin/cadouri');
            return;
        }
        if ($id > 0 && CadouriCheckout::citeste($db, $id) === null) {
            Flash::set('error', 'Cadoul nu există.');
            header('Location: /admin/cadouri');
            return;
        }
        // Poza încărcată acum intră în galerie (ca orice poză a site-ului) și devine poza cadoului.
        $post = $_POST;
        $fisier = $_FILES['imagine_fisier'] ?? null;
        $eroareUpload = null;
        if (is_array($fisier) && (int) ($fisier['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $url = (new AdminController())->urcaPozaInGalerie($db, $fisier, CadouriCheckout::text($post['nume'] ?? '', 80));
            if ($url === null) {
                $eroareUpload = 'Poza nu a putut fi încărcată (JPG, PNG, WebP sau GIF).';
            } else {
                $post['imagine'] = $url;
            }
        }
        [$cadou, $erori] = CadouriCheckout::dinFormular($db, $post, $id);
        if ($eroareUpload !== null) {
            $erori[] = $eroareUpload;
        }
        if ($erori !== []) {
            http_response_code(422);
            $this->editor($cadou, $erori);
            return;
        }
        try {
            $id = CadouriCheckout::salveaza($db, $cadou);
        } catch (Throwable) {
            Flash::set('error', 'Cadoul nu a putut fi salvat.');
            header('Location: ' . $inapoi);
            return;
        }
        AdminActivityLog::log($db, 'cadou_salvat', ['id' => $id, 'activ' => (int) $cadou['activ'], 'produse' => count($cadou['continut'])]);
        Flash::set('success', 'Cadoul a fost salvat.');
        header('Location: /admin/cadouri/' . $id);
    }

    /** @param array<string, string> $params */
    public function sterge(array $params): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $id = ctype_digit((string) ($params['id'] ?? '')) ? (int) $params['id'] : 0;
        if (!AdminCsrf::valid()) {
            Flash::set('error', 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.');
        } elseif ($db instanceof PDO && CadouriCheckout::disponibil($db) && CadouriCheckout::sterge($db, $id)) {
            AdminActivityLog::log($db, 'cadou_sters', ['id' => $id]);
            Flash::set('success', 'Cadoul a fost șters. Comenzile plasate cu el își păstrează liniile.');
        } else {
            Flash::set('error', 'Cadoul nu a putut fi șters.');
        }
        header('Location: /admin/cadouri');
    }

    /**
     * @param array<string, mixed> $cadou
     * @param list<string> $erori
     */
    private function editor(array $cadou, array $erori): void
    {
        $db = $this->db();
        $disponibil = $db instanceof PDO && CadouriCheckout::disponibil($db);
        // Stocul fiecărui rând salvat (codurile din ERP cu stoc necunoscut: „nu se afișează”).
        $stocuri = [];
        if ($disponibil && (int) ($cadou['id'] ?? 0) > 0 && $erori === []) {
            $stocuri = CadouriCheckout::stocuri($db, [$cadou]);
        }
        View::render('admin/cadou-editor', [
            'title' => (int) ($cadou['id'] ?? 0) > 0 ? 'Cadou: ' . (string) $cadou['nume'] : 'Cadou nou',
            'cadou' => $cadou,
            'erori' => $erori,
            'disponibil' => $disponibil,
            'stocuri' => $stocuri,
            'erpStoc' => ErpStock::enabled($db),
            'produse' => $disponibil && Plugins::vizibil('catalog') ? CadouriCheckout::produsePentruEditor($db) : [],
            'poze' => $disponibil ? CadouriCheckout::pozeGalerie($db) : [],
        ], 'admin/layout');
    }
}

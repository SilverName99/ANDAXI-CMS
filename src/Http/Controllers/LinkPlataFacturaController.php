<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\BtIpayPayments;
use App\Support\EuPlatescGateway;
use App\Support\Flash;
use App\Support\LimitaCereri;
use App\Support\LinkPlataFactura;
use App\Support\PaymentLink;
use App\Support\Settings;
use App\Support\View;
use PDO;
use Throwable;

/**
 * Linkurile de plată pentru facturile din ERP (App\Support\LinkPlataFactura; docs/PLUGINURI.md, „Link de plată pentru o
 * factură din ERP”):
 *  - adresele pe care le cheamă ERP-ul (`/api/erp/link-plata-factura/...`), cu aceeași cheie de integrare ca
 *    notificările (antetul `X-Andaxi-Site-Key`, `erp_api_key`): e disponibil, creează, trimite pe email, anulează, starea;
 *  - pagina publică a linkului (`/plata/factura/{token}`) și pornirea plății, cu bugetul pe vizitator (LimitaCereri).
 */
final class LinkPlataFacturaController
{
    use Comun;

    // ------------------------------------------------------------------ ERP → site

    /** POST /api/erp/link-plata-factura/disponibil */
    public function apiDisponibil(): void
    {
        $db = $this->dbErp();
        if ($db === null) {
            return;
        }
        $this->jsonResponse(['ok' => true] + LinkPlataFactura::disponibil($db, Settings::all($db)));
    }

    /** POST /api/erp/link-plata-factura */
    public function apiCreeaza(): void
    {
        $db = $this->dbErp();
        if ($db === null) {
            return;
        }
        $rez = LinkPlataFactura::creeaza($db, $this->corpJson(), Settings::all($db));
        if (!$rez['ok']) {
            $this->jsonResponse(['ok' => false, 'message' => $rez['eroare'] ?? 'Linkul nu s-a putut crea.'], 422);
            return;
        }
        $this->jsonResponse(['ok' => true] + LinkPlataFactura::pentruErp($rez['link']));
    }

    /** POST /api/erp/link-plata-factura/email */
    public function apiEmail(): void
    {
        $db = $this->dbErp();
        if ($db === null) {
            return;
        }
        $corp = $this->corpJson();
        $link = LinkPlataFactura::dupaErpLinkId($db, (int) ($corp['erpLinkId'] ?? 0));
        if ($link === null) {
            $this->jsonResponse(['ok' => false, 'message' => 'Linkul nu există pe site.'], 404);
            return;
        }
        $rez = LinkPlataFactura::trimiteEmail($db, $link, Settings::all($db), trim((string) ($corp['email'] ?? '')));
        if (!$rez['ok']) {
            $this->jsonResponse(['ok' => false, 'message' => $rez['eroare']], 422);
            return;
        }
        $this->jsonResponse(['ok' => true] + LinkPlataFactura::pentruErp(LinkPlataFactura::dupaId($db, (int) $link['id']) ?? $link));
    }

    /** POST /api/erp/link-plata-factura/anuleaza */
    public function apiAnuleaza(): void
    {
        $db = $this->dbErp();
        if ($db === null) {
            return;
        }
        $rez = LinkPlataFactura::aplicaVesteErp($db, ['actiune' => 'anuleaza'] + $this->corpJson());
        $link = LinkPlataFactura::dupaErpLinkId($db, (int) ($this->corpJson()['erpLinkId'] ?? 0));
        $this->jsonResponse(['ok' => $rez['ok'], 'message' => $rez['message']] + ($link !== null ? LinkPlataFactura::pentruErp($link) : []),
            $rez['ok'] ? 200 : 422);
    }

    /** POST /api/erp/link-plata-factura/stare */
    public function apiStare(): void
    {
        $db = $this->dbErp();
        if ($db === null) {
            return;
        }
        $link = LinkPlataFactura::dupaErpLinkId($db, (int) ($this->corpJson()['erpLinkId'] ?? 0));
        if ($link === null) {
            $this->jsonResponse(['ok' => false, 'message' => 'Linkul nu există pe site.'], 404);
            return;
        }
        $this->jsonResponse(['ok' => true] + LinkPlataFactura::pentruErp(LinkPlataFactura::expiraDacaE($db, $link)));
    }

    /**
     * Baza, după cheia de integrare (ca `AdminController::erpNotification`). Null = răspunsul de refuz a plecat deja.
     */
    private function dbErp(): ?PDO
    {
        $db = $this->db();
        if (!$db instanceof PDO) {
            $this->jsonResponse(['ok' => false, 'message' => 'Baza de date nu este disponibilă.'], 503);
            return null;
        }
        $settings = Settings::all($db);
        $asteptata = trim((string) ($settings['erp_api_key'] ?? ''));
        $primita = trim((string) ($_SERVER['HTTP_X_ANDAXI_SITE_KEY'] ?? ''));
        if ((string) ($settings['erp_enabled'] ?? '0') !== '1') {
            $this->jsonResponse(['ok' => false, 'message' => 'Integrarea cu ERP-ul este dezactivată pe site.'], 401);
            return null;
        }
        if ($asteptata === '' || $primita === '' || !hash_equals($asteptata, $primita)) {
            $this->jsonResponse(['ok' => false, 'message' => 'Cheie de integrare invalidă.'], 401);
            return null;
        }
        if (!LinkPlataFactura::areTabel($db)) {
            $this->jsonResponse(['ok' => false, 'message' => 'Site-ul nu are încă actualizarea pentru linkurile de plată pe facturi.'], 503);
            return null;
        }
        return $db;
    }

    /** @return array<string, mixed> */
    private function corpJson(): array
    {
        static $corp = null;
        if ($corp === null) {
            $brut = (string) file_get_contents('php://input', false, null, 0, 65536);
            $decodat = json_decode($brut, true);
            $corp = is_array($decodat) ? $decodat : [];
        }
        return $corp;
    }

    // ------------------------------------------------------------------ pagina publică

    /** GET /plata/factura/{token} */
    public function pagina(array $params): void
    {
        $db = $this->db();
        if (!$db instanceof PDO || !LinkPlataFactura::areTabel($db)) {
            $this->arata(null, 'Linkul de plată nu este disponibil acum. Încearcă din nou peste câteva minute.', 503);
            return;
        }
        if (!LimitaCereri::incearca($db, 'plata_factura', LinkPlataFactura::VIZITE_LA_15_MINUTE)) {
            $this->arata(null, 'Prea multe încercări într-un timp scurt. Te rugăm să revii peste câteva minute.', 429);
            return;
        }
        $link = LinkPlataFactura::dupaToken($db, (string) ($params['token'] ?? ''));
        if ($link === null) {
            $this->arata(null, 'Linkul nu există sau a fost înlocuit de unul mai nou.', 404);
            return;
        }
        $link = LinkPlataFactura::expiraDacaE($db, $link);
        $settings = Settings::all($db);
        $inCurs = (string) $link['status'] === LinkPlataFactura::STATUS_ASTEPTARE && BtIpayPayments::areTabele($db)
            && BtIpayPayments::plataFacturaInCurs($db, (int) $link['id']) !== null;
        $ref = trim((string) ($_GET['verificare'] ?? ''));
        $urlReverificare = $ref !== '' && BtIpayPayments::sesiuneaDetine($ref) ? '/checkout/bt/retur?ref=' . rawurlencode($ref) : '';
        // Pagina nu întreabă ERP-ul la fiecare vizită (o face pornirea plății); arată ce știe linkul.
        $motiv = (string) $link['status'] === LinkPlataFactura::STATUS_ASTEPTARE ? '' : LinkPlataFactura::motivNeplatibil($db, $link, false);
        $procesator = PaymentLink::procesorEfectiv(['procesator' => (string) $link['procesator']], $settings);
        $deschis = in_array((string) $link['status'], [LinkPlataFactura::STATUS_ASTEPTARE, LinkPlataFactura::STATUS_PLATIT], true);
        $this->arata($link, $motiv, $deschis || $motiv === '' ? 200 : 410, [
            'inCurs' => $inCurs || ($urlReverificare !== '' && (string) $link['status'] !== LinkPlataFactura::STATUS_PLATIT),
            'urlReverificare' => $urlReverificare,
            'procesator' => $procesator,
            'procesorOprit' => PaymentLink::procesorScosDinLicenta($procesator) || !PaymentLink::procesorDisponibil($procesator, $settings),
            'firma' => \App\Support\Brand::numeSite($settings),
        ]);
    }

    /** POST /plata/factura/{token}: pornește plata cu cardul. */
    public function porneste(array $params): void
    {
        $db = $this->db();
        if (!$db instanceof PDO || !LinkPlataFactura::areTabel($db)) {
            $this->arata(null, 'Linkul de plată nu este disponibil acum. Încearcă din nou peste câteva minute.', 503);
            return;
        }
        if (!LimitaCereri::incearca($db, 'plata_factura_start', LinkPlataFactura::PORNIRI_LA_15_MINUTE)) {
            $this->arata(null, 'Prea multe încercări într-un timp scurt. Te rugăm să revii peste câteva minute.', 429);
            return;
        }
        $link = LinkPlataFactura::dupaToken($db, (string) ($params['token'] ?? ''));
        if ($link === null) {
            $this->arata(null, 'Linkul nu există sau a fost înlocuit de unul mai nou.', 404);
            return;
        }
        $pagina = '/plata/factura/' . rawurlencode((string) $link['token']);
        if (BtIpayPayments::areTabele($db) && BtIpayPayments::plataFacturaInCurs($db, (int) $link['id']) !== null) {
            Flash::set('error', 'Plata acestui link a fost deja autorizată și se încasează acum; nu e nevoie să plătești din nou.');
            header('Location: ' . $pagina);
            return;
        }
        // Înainte de orice plată: ERP-ul spune cât mai e de încasat pe factură (sau, fără răspuns, ultimul rest trimis).
        $motiv = LinkPlataFactura::motivNeplatibil($db, $link);
        if ($motiv !== '') {
            Flash::set('error', $motiv);
            header('Location: ' . $pagina);
            return;
        }
        $link = LinkPlataFactura::dupaId($db, (int) $link['id']) ?? $link;
        $settings = Settings::all($db);
        $procesator = PaymentLink::procesorEfectiv(['procesator' => (string) $link['procesator']], $settings);
        if (PaymentLink::procesorScosDinLicenta($procesator) || !PaymentLink::procesorDisponibil($procesator, $settings)) {
            header('Location: ' . $pagina);
            return;
        }
        $appUrl = $this->appUrl();

        if ($procesator === PaymentLink::PROCESATOR_BT) {
            $start = BtIpayPayments::pornestePlataFactura($db, $link, $appUrl . '/checkout/bt/retur', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            if (!$start['ok']) {
                Flash::set('error', 'Plata nu a putut fi pornită: ' . $start['eroare']);
                header('Location: ' . $pagina);
                return;
            }
            BtIpayPayments::memoreazaInSesiune($start['numar']);
            header('Location: ' . $start['url']);
            return;
        }

        if ($procesator === PaymentLink::PROCESATOR_STRIPE) {
            try {
                $sesiune = LinkPlataFactura::sesiuneStripe($db, $link, $settings, $appUrl);
            } catch (Throwable $e) {
                Flash::set('error', 'Plata nu a putut fi pornită: ' . $e->getMessage());
                header('Location: ' . $pagina);
                return;
            }
            if ($sesiune === null) {
                header('Location: ' . $pagina . '?platit=1');
                return;
            }
            $url = trim((string) ($sesiune['url'] ?? ''));
            header('Location: ' . ($url !== '' ? $url : $pagina), true, 303);
            return;
        }

        $nume = trim((string) ($link['client_nume'] ?? ''));
        try {
            $campuri = EuPlatescGateway::buildRequest($settings, [
                'order_number' => (string) $link['referinta'],
                'amount' => round((float) $link['suma'], 2),
                'description' => 'Factura ' . (string) $link['factura_numar'],
                'first_name' => $nume,
                'last_name' => '',
                'address' => '',
                'city' => '',
                'county' => '',
                'zip' => '',
                'phone' => (string) ($link['client_telefon'] ?? ''),
                'email' => (string) ($link['client_email'] ?? ''),
                'success_url' => $appUrl . $pagina . '?platit=1',
                'failed_url' => $appUrl . $pagina . '?esuat=1',
                'silent_url' => $appUrl . '/webhook/euplatesc',
                'back_url' => $appUrl . $pagina,
            ]);
        } catch (Throwable $e) {
            Flash::set('error', 'Plata nu a putut fi pornită: ' . $e->getMessage());
            header('Location: ' . $pagina);
            return;
        }
        View::render('site/euplatesc-redirect', [
            'title' => 'Redirecționare către plată',
            'gatewayUrl' => EuPlatescGateway::GATEWAY_URL,
            'fields' => $campuri,
            'orderNumber' => (string) $link['factura_numar'],
        ]);
    }

    /** @param array<string, mixed>|null $link */
    private function arata(?array $link, string $mesaj, int $cod, array $extra = []): void
    {
        http_response_code($cod);
        header('X-Robots-Tag: noindex, nofollow');
        // Cheia linkului e în adresă: nu pleacă mai departe (pagina băncii ori a procesatorului) în antetul Referer.
        header('Referrer-Policy: no-referrer');
        View::render('site/plata-factura', [
            'title' => $link !== null ? 'Plata facturii ' . (string) $link['factura_numar'] : 'Link de plată',
            'link' => $link,
            'mesaj' => $mesaj,
            'inCurs' => (bool) ($extra['inCurs'] ?? false),
            'urlReverificare' => (string) ($extra['urlReverificare'] ?? ''),
            'procesator' => (string) ($extra['procesator'] ?? ''),
            'procesorOprit' => (bool) ($extra['procesorOprit'] ?? false),
            'firma' => (string) ($extra['firma'] ?? ''),
        ]);
    }
}

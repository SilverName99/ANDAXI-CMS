<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Linkul de plată pentru o factură emisă în ERP (pluginul `link_plata`, docs/PLUGINURI.md, „Link de plată pentru o factură
 * din ERP”). Factura nu e o comandă a site-ului: firma o face de mână în ERP, iar clientul o plătește cu cardul printr-o
 * pagină a site-ului (/plata/factura/{token}), cu procesatorul linkurilor de plată (PaymentLink::procesorPentruLinkNou: BT
 * când e pornit în producție, altfel EuPlătesc, altfel Stripe).
 *
 * Drumul:
 *  - ERP-ul cere linkul (POST /api/erp/link-plata-factura, cu cheia de integrare): factura, clientul, suma = ce mai e de
 *    încasat pe factură, câte zile e valabil. Site-ul ține un rând în `link_plata_facturi`, cu o cheie de neghicit (token);
 *    un link nou pentru aceeași factură îl anulează pe cel neplătit de dinainte (un singur link activ pe factură);
 *  - referința trimisă procesatorului e `F-{numărul facturii}-{n}`: unică pe fiecare link, recunoscută la întoarcere;
 *  - înainte de fiecare plată pornită, site-ul întreabă ERP-ul cât mai e de încasat (POST /api/site/facturi/link-plata/
 *    stare); fără răspuns, se uită la ultimul rest trimis de ERP. Nimic de încasat, factura stornată sau anulată, linkul
 *    anulat în ERP: plata nu pornește, linkul se anulează;
 *  - plata confirmată (callback-ul BT, notificarea EuPlătesc, webhook-ul Stripe) face linkul plătit și anunță ERP-ul
 *    (POST /api/site/facturi/link-plata/platit), care trece încasarea pe factură. ERP-ul căzut: cronul ERP-ului
 *    (scripts/erp-sync.php) reia anunțul, cu pauze tot mai lungi;
 *  - bani veniți pe un link deja anulat, expirat sau plătit: se scriu totuși (linkul e plătit, cu semnul „plătit în plus”),
 *    iar ERP-ul primește plata cu `platitInPlus`, ca s-o arate pe factură „de rambursat”. Nu se pierde nimic în tăcere.
 *
 * La Banca Transilvania plata e o tranzacție separată (`kind` = `factura`, fără comandă, cu `link_id` = rândul de aici),
 * autorizată și încasată imediat, ca o diferență plătită prin link (BtIpayPayments): nu există o aprobare de așteptat,
 * factura e deja emisă. Înainte de încasare se verifică din nou că linkul e încă de plătit; un link anulat între autorizare
 * și încasare nu se încasează: suma se eliberează (și din cronul BT).
 *
 * Pagina publică arată doar numărul facturii, suma și numele firmei; numele, emailul și telefonul clientului rămân în baza
 * site-ului (procesatorul le cere pentru plată). Doar date inventate în teste și în documentație.
 */
final class LinkPlataFactura
{
    public const STATUS_ASTEPTARE = 'pending';
    public const STATUS_PLATIT = 'paid';
    public const STATUS_ANULAT = 'cancelled';
    public const STATUS_EXPIRAT = 'expired';

    public const TABEL = 'link_plata_facturi';

    /** Valabilitatea implicită a unui link (zile) și cea mai lungă primită de la ERP. */
    public const ZILE_IMPLICIT = 7;
    public const ZILE_MAXIM = 30;

    /** Câte vizualizări ale paginilor de plată (cu orice cheie) primește un vizitator în 15 minute. */
    public const VIZITE_LA_15_MINUTE = 40;
    /** Câte porniri de plată (POST pe pagină) primește un vizitator în 15 minute. */
    public const PORNIRI_LA_15_MINUTE = 10;

    /** Pauzele dintre reîncercările anunțului către ERP (secunde), apoi ultima, la nesfârșit. */
    private const PAUZE_ERP = [60, 300, 900, 3600, 21600, 43200];

    /** Cât așteaptă site-ul răspunsul ERP-ului la verificarea dinaintea plății (secunde). */
    private const TIMEOUT_VERIFICARE = 6;

    /** Câte minute trăiește o sesiune Stripe a linkului (Stripe cere cel puțin 30). */
    private const MINUTE_STRIPE = 35;

    // ------------------------------------------------------------------ citiri

    public static function areTabel(PDO $db): bool
    {
        try {
            $db->query('SELECT id FROM ' . self::TABEL . ' LIMIT 0');
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed>|null */
    public static function dupaToken(PDO $db, string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || preg_match('/^[a-f0-9]{48}$/', $token) !== 1) {
            return null;
        }
        return self::unul($db, 'token = :v', $token);
    }

    /** @return array<string, mixed>|null */
    public static function dupaId(PDO $db, int $id): ?array
    {
        return $id > 0 ? self::unul($db, 'id = :v', $id) : null;
    }

    /** @return array<string, mixed>|null */
    public static function dupaErpLinkId(PDO $db, int $erpLinkId): ?array
    {
        return $erpLinkId > 0 ? self::unul($db, 'erp_link_id = :v', $erpLinkId) : null;
    }

    /** @return array<string, mixed>|null */
    public static function dupaReferinta(PDO $db, string $referinta): ?array
    {
        $referinta = trim($referinta);
        return $referinta !== '' ? self::unul($db, 'referinta = :v', $referinta) : null;
    }

    /** @return array<string, mixed>|null */
    private static function unul(PDO $db, string $conditie, int|string $valoare): ?array
    {
        try {
            $stmt = $db->prepare('SELECT * FROM ' . self::TABEL . ' WHERE ' . $conditie . ' LIMIT 1');
            $stmt->execute(['v' => $valoare]);
            $rand = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }
        return is_array($rand) ? $rand : null;
    }

    /** Referința arată ca a unui link de factură („F-ABC100-1”)? Comenzile site-ului au numere fără „F-” în față. */
    public static function pareReferinta(string $referinta): bool
    {
        return preg_match('/^F-[A-Za-z0-9_\-]+-\d+$/', trim($referinta)) === 1;
    }

    public static function esteExpirat(array $link): bool
    {
        $expira = strtotime((string) ($link['expires_at'] ?? '')) ?: 0;
        return $expira > 0 && $expira < time();
    }

    public static function url(array $link): string
    {
        return AppUrl::absolut('/plata/factura/' . rawurlencode((string) ($link['token'] ?? '')));
    }

    /**
     * Se pot crea linkuri pentru facturi acum? Pluginul linkurilor de plată (și cel al legăturii cu ERP-ul) pe site și un
     * procesator care încasează linkuri. Răspunsul merge la ERP, care arată butonul doar cu `disponibil`.
     *
     * @return array{disponibil: bool, procesator: string, motiv: string}
     */
    public static function disponibil(PDO $db, array $settings): array
    {
        if (!self::areTabel($db)) {
            return ['disponibil' => false, 'procesator' => '', 'motiv' => 'Site-ul nu are încă actualizarea pentru linkurile de plată pe facturi.'];
        }
        if (!Plugins::permiteInceput('link_plata')) {
            return ['disponibil' => false, 'procesator' => '', 'motiv' => 'Linkurile de plată nu sunt pornite pe site.'];
        }
        $procesator = PaymentLink::procesorPentruLinkNou($settings);
        if ($procesator === '') {
            return ['disponibil' => false, 'procesator' => '', 'motiv' => 'Pe site nu e pornită plata cu cardul pentru linkuri.'];
        }
        return ['disponibil' => true, 'procesator' => $procesator, 'motiv' => ''];
    }

    // ------------------------------------------------------------------ crearea

    /**
     * Creează linkul cerut de ERP. Același `erpLinkId` cerut din nou întoarce linkul deja făcut (ERP-ul a reîncercat).
     * Linkurile neplătite ale aceleiași facturi se anulează: rămâne unul singur activ.
     *
     * @param array<string, mixed> $date
     * @return array{ok: bool, link?: array<string, mixed>, eroare?: string}
     */
    public static function creeaza(PDO $db, array $date, array $settings): array
    {
        $erpLinkId = (int) ($date['erpLinkId'] ?? 0);
        $facturaId = (int) ($date['facturaId'] ?? 0);
        $numar = trim((string) ($date['facturaNumar'] ?? ''));
        $suma = round((float) ($date['suma'] ?? 0), 2);
        $rest = isset($date['rest']) && is_numeric($date['rest']) ? round((float) $date['rest'], 2) : $suma;
        $email = trim((string) ($date['email'] ?? ''));
        $zile = (int) ($date['zile'] ?? self::ZILE_IMPLICIT);
        if ($erpLinkId <= 0 || $facturaId <= 0 || $numar === '') {
            return ['ok' => false, 'eroare' => 'Lipsesc datele facturii (erpLinkId, facturaId, facturaNumar).'];
        }
        if ($suma <= 0 || $suma > 999999.99) {
            return ['ok' => false, 'eroare' => 'Suma linkului trebuie să fie pozitivă.'];
        }
        if ($suma - $rest > 0.005) {
            return ['ok' => false, 'eroare' => 'Suma linkului nu poate fi mai mare decât ce mai e de încasat pe factură.'];
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'eroare' => 'Adresa de email a clientului nu e validă.'];
        }
        $disponibil = self::disponibil($db, $settings);
        $existent = self::dupaErpLinkId($db, $erpLinkId);
        if ($existent !== null) {
            return ['ok' => true, 'link' => $existent];
        }
        if (!$disponibil['disponibil']) {
            return ['ok' => false, 'eroare' => $disponibil['motiv']];
        }
        $zile = max(1, min(self::ZILE_MAXIM, $zile > 0 ? $zile : self::ZILE_IMPLICIT));
        $baza = substr((string) preg_replace('/[^A-Za-z0-9_\-]/', '', $numar), 0, 24);
        if ($baza === '') {
            $baza = (string) $facturaId;
        }

        $amDeschis = false;
        try {
            if (!$db->inTransaction()) {
                $db->beginTransaction();
                $amDeschis = true;
            }
            // Cererile pentru aceeași factură, pe rând: întâi linkurile ei.
            $stmt = $db->prepare('SELECT id FROM ' . self::TABEL . ' WHERE factura_id = :f FOR UPDATE');
            $stmt->execute(['f' => $facturaId]);
            $stmt->fetchAll();
            $db->prepare(
                'UPDATE ' . self::TABEL . ' SET status = :anulat, cancelled_at = NOW(), motiv_anulare = :motiv
                 WHERE factura_id = :f AND status = :asteptare'
            )->execute([
                'anulat' => self::STATUS_ANULAT,
                'motiv' => 'Înlocuit de un link nou pentru aceeași factură.',
                'f' => $facturaId,
                'asteptare' => self::STATUS_ASTEPTARE,
            ]);
            $stmt = $db->prepare('SELECT COUNT(*) FROM ' . self::TABEL . ' WHERE factura_id = :f');
            $stmt->execute(['f' => $facturaId]);
            $existente = (int) $stmt->fetchColumn();
            $id = 0;
            for ($n = $existente + 1; $n <= $existente + 30 && $id === 0; $n++) {
                try {
                    $db->prepare(
                        'INSERT INTO ' . self::TABEL . ' (erp_link_id, factura_id, factura_numar, client_nume, client_email,
                            client_telefon, descriere, suma, rest_cunoscut, rest_cunoscut_la, referinta, token, status, procesator,
                            expires_at, created_at)
                         VALUES (:erp, :f, :nr, :nume, :email, :tel, :desc, :suma, :rest, NOW(), :ref, :token, :status, :proc,
                            :expira, NOW())'
                    )->execute([
                        'erp' => $erpLinkId,
                        'f' => $facturaId,
                        'nr' => mb_substr($numar, 0, 40),
                        'nume' => mb_substr(trim((string) ($date['clientNume'] ?? '')), 0, 190),
                        'email' => $email !== '' ? mb_substr($email, 0, 190) : null,
                        'tel' => mb_substr(trim((string) ($date['telefon'] ?? '')), 0, 40) ?: null,
                        'desc' => mb_substr(trim((string) ($date['descriere'] ?? '')), 0, 190) ?: null,
                        'suma' => number_format($suma, 2, '.', ''),
                        'rest' => number_format($rest, 2, '.', ''),
                        'ref' => 'F-' . $baza . '-' . $n,
                        'token' => bin2hex(random_bytes(24)),
                        'status' => self::STATUS_ASTEPTARE,
                        'proc' => $disponibil['procesator'],
                        'expira' => date('Y-m-d H:i:s', time() + $zile * 86400),
                    ]);
                    $id = (int) $db->lastInsertId();
                } catch (Throwable $e) {
                    // Referința folosită (un link vechi cu același număr): următorul. Același erpLinkId: altă cerere l-a făcut.
                    if (self::dupaErpLinkId($db, $erpLinkId) !== null) {
                        break;
                    }
                }
            }
            if ($amDeschis) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($amDeschis && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'eroare' => 'Linkul nu s-a putut salva pe site.'];
        }
        $link = self::dupaErpLinkId($db, $erpLinkId);
        return $link !== null ? ['ok' => true, 'link' => $link] : ['ok' => false, 'eroare' => 'Linkul nu s-a putut salva pe site.'];
    }

    // ------------------------------------------------------------------ anularea și restul

    /** Anulează un link încă neplătit. True dacă acum a fost anulat. */
    public static function anuleaza(PDO $db, int $id, string $motiv): bool
    {
        try {
            $stmt = $db->prepare(
                'UPDATE ' . self::TABEL . ' SET status = :anulat, cancelled_at = NOW(), motiv_anulare = :motiv
                 WHERE id = :id AND status = :asteptare'
            );
            $stmt->execute(['anulat' => self::STATUS_ANULAT, 'motiv' => mb_substr($motiv, 0, 255), 'id' => $id,
                'asteptare' => self::STATUS_ASTEPTARE]);
            return $stmt->rowCount() > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /** Linkul neplătit și trecut de termen devine „expirat”. */
    public static function expiraDacaE(PDO $db, array $link): array
    {
        if ((string) ($link['status'] ?? '') === self::STATUS_ASTEPTARE && self::esteExpirat($link)) {
            $db->prepare('UPDATE ' . self::TABEL . ' SET status = :e WHERE id = :id AND status = :a')
                ->execute(['e' => self::STATUS_EXPIRAT, 'id' => (int) $link['id'], 'a' => self::STATUS_ASTEPTARE]);
            return self::dupaId($db, (int) $link['id']) ?? $link;
        }
        return $link;
    }

    /** Ultimul rest trimis de ERP pentru factură, pe link. */
    public static function noteazaRest(PDO $db, int $id, float $rest): void
    {
        try {
            $db->prepare('UPDATE ' . self::TABEL . ' SET rest_cunoscut = :r, rest_cunoscut_la = NOW() WHERE id = :id')
                ->execute(['r' => number_format(max(0.0, $rest), 2, '.', ''), 'id' => $id]);
        } catch (Throwable) {
        }
    }

    /**
     * De ce nu se mai poate plăti linkul acum (text pentru client), sau '' dacă se poate. Întâi starea linkului, apoi ERP-ul
     * (cât mai e de încasat pe factură); ERP-ul care nu răspunde: ultimul rest pe care l-a trimis. Un link de care ERP-ul
     * spune că nu mai e nimic de plătit se anulează.
     */
    public static function motivNeplatibil(PDO $db, array $link, bool $intrebaErp = true): string
    {
        $link = self::expiraDacaE($db, $link);
        $status = (string) ($link['status'] ?? '');
        if ($status === self::STATUS_PLATIT) {
            return 'Factura a fost deja plătită prin acest link. Mulțumim!';
        }
        if ($status === self::STATUS_EXPIRAT) {
            return 'Linkul a expirat. Cere-ne unul nou.';
        }
        if ($status !== self::STATUS_ASTEPTARE) {
            return 'Linkul nu mai este valabil. Dacă mai ai ceva de plată, cere-ne unul nou.';
        }
        $suma = round((float) ($link['suma'] ?? 0), 2);
        if ($intrebaErp) {
            $stare = self::stareLaErp($db, $link);
            if ($stare !== null) {
                self::noteazaRest($db, (int) $link['id'], $stare['deIncasat']);
                if (!$stare['activ'] || $stare['deIncasat'] + 0.005 < $suma) {
                    self::anuleaza($db, (int) $link['id'], $stare['motiv'] !== '' ? $stare['motiv'] : 'Nu mai e nimic de plătit pe factură.');
                    return 'Pentru această factură nu mai e nimic de plătit prin acest link. Dacă ai nelămuriri, scrie-ne.';
                }
                return '';
            }
        }
        $rest = $link['rest_cunoscut'] ?? null;
        if ($rest !== null && $rest !== '' && round((float) $rest, 2) + 0.005 < $suma) {
            return 'Nu putem verifica acum factura. Încearcă din nou peste câteva minute.';
        }
        return '';
    }

    /**
     * Ce spune ERP-ul acum despre link: `activ` (linkul încă valabil în ERP, factura emisă) și `deIncasat` (lei). Null =
     * ERP-ul nu răspunde (sau legătura nu e configurată).
     *
     * @return array{activ: bool, deIncasat: float, motiv: string}|null
     */
    public static function stareLaErp(PDO $db, array $link): ?array
    {
        $settings = Settings::all($db);
        $client = ErpClient::fromSettings(['erp_timeout' => (string) self::TIMEOUT_VERIFICARE] + $settings);
        if ($client === null) {
            return null;
        }
        try {
            $r = $client->linkPlataFacturaStare(['erpLinkId' => (int) $link['erp_link_id'], 'referinta' => (string) $link['referinta']]);
        } catch (Throwable) {
            return null;
        }
        if (!array_key_exists('deIncasat', $r) || !is_numeric($r['deIncasat'])) {
            return null;
        }
        return [
            'activ' => ($r['activ'] ?? false) === true,
            'deIncasat' => round(max(0.0, (float) $r['deIncasat']), 2),
            'motiv' => mb_substr(trim((string) ($r['motiv'] ?? '')), 0, 255),
        ];
    }

    /**
     * O veste de la ERP pentru un link (prin /api/erp/notificare sau din coada cron-ului): `anuleaza` (factura plătită altfel,
     * stornată, anulată, alt link) sau `rest` (cât mai e de încasat acum). Un link pe care site-ul nu-l are: „ok”, ignorat,
     * ca ERP-ul să închidă vestea.
     *
     * @return array{ok: bool, message: string}
     */
    public static function aplicaVesteErp(PDO $db, array $event): array
    {
        if (!self::areTabel($db)) {
            return ['ok' => true, 'message' => 'Site-ul nu are linkuri de plată pe facturi.'];
        }
        $link = self::dupaErpLinkId($db, (int) ($event['erpLinkId'] ?? 0));
        if ($link === null) {
            return ['ok' => true, 'message' => 'Linkul nu există pe site.'];
        }
        $actiune = (string) ($event['actiune'] ?? '');
        if (isset($event['rest']) && is_numeric($event['rest'])) {
            self::noteazaRest($db, (int) $link['id'], (float) $event['rest']);
        }
        if ($actiune === 'anuleaza') {
            $anulat = self::anuleaza($db, (int) $link['id'], trim((string) ($event['motiv'] ?? '')) ?: 'Anulat din ERP.');
            return ['ok' => true, 'message' => $anulat ? 'Linkul a fost anulat.' : 'Linkul nu mai era în așteptare.'];
        }
        if ($actiune === 'rest') {
            return ['ok' => true, 'message' => 'Restul a fost notat.'];
        }
        return ['ok' => false, 'message' => 'Acțiune necunoscută pentru linkul de plată: ' . $actiune];
    }

    // ------------------------------------------------------------------ plata

    /**
     * Confirmă plata linkului (idempotentă pe același id de plată). Banii veniți pe un link anulat, expirat sau deja plătit
     * cu altă plată se scriu totuși, cu semnul „plătit în plus” și nota: sunt de rambursat, nu de pierdut.
     *
     * @return array{nou: bool, in_plus: bool, eroare: bool}
     */
    public static function confirmaPlata(PDO $db, array $link, float $suma, string $procesator, string $idPlata, string $aprobare = ''): array
    {
        $id = (int) ($link['id'] ?? 0);
        $rezultat = ['nou' => false, 'in_plus' => false, 'eroare' => false];
        if ($id <= 0 || $suma <= 0) {
            $rezultat['eroare'] = true;
            return $rezultat;
        }
        $idPlata = mb_substr(trim($idPlata), 0, 64);
        $amDeschis = false;
        try {
            if (!$db->inTransaction()) {
                $db->beginTransaction();
                $amDeschis = true;
            }
            $stmt = $db->prepare('SELECT * FROM ' . self::TABEL . ' WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $id]);
            $acum = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($acum)) {
                throw new RuntimeException('Linkul nu mai există.');
            }
            $status = (string) $acum['status'];
            if ($status === self::STATUS_PLATIT) {
                if ($idPlata !== '' && $idPlata === (string) ($acum['ep_id'] ?? '')) {
                    // Aceeași confirmare, a doua oară.
                    if ($amDeschis) {
                        $db->commit();
                    }
                    return $rezultat;
                }
                // Același link plătit de două ori: a doua plată e de rambursat.
                $nota = 'Plătit de două ori: ' . PaymentLink::numeProcesator($procesator) . ' ' . $idPlata . ', '
                    . number_format($suma, 2, ',', '.') . ' lei, de rambursat (plata socotită: ' . (string) ($acum['ep_id'] ?? '') . ').';
                $db->prepare(
                    'UPDATE ' . self::TABEL . ' SET platit_in_plus = 1, nota = LEFT(CONCAT_WS(" | ", nota, :nota), 1000),
                        erp_anuntat_la = NULL, erp_urmatoarea = NOW(), suma_in_plus = ROUND(COALESCE(suma_in_plus, 0) + :suma, 2)
                     WHERE id = :id'
                )->execute(['nota' => $nota, 'suma' => number_format($suma, 2, '.', ''), 'id' => $id]);
                $rezultat['in_plus'] = true;
                $rezultat['nou'] = true;
            } else {
                $inPlus = $status !== self::STATUS_ASTEPTARE;
                $nota = $inPlus
                    ? 'Plata a venit după ce linkul era ' . ($status === self::STATUS_EXPIRAT ? 'expirat' : 'anulat')
                        . ' (' . mb_substr((string) ($acum['motiv_anulare'] ?? ''), 0, 120) . '): de verificat și, dacă factura e deja '
                        . 'plătită, de rambursat.'
                    : null;
                $db->prepare(
                    'UPDATE ' . self::TABEL . ' SET status = :platit, paid_at = NOW(), suma_platita = :suma, procesator_plata = :proc,
                        ep_id = :ep, approval = :ap, platit_in_plus = :plus, suma_in_plus = :suma_plus,
                        nota = CASE WHEN :are_nota = 1 THEN LEFT(CONCAT_WS(" | ", nota, :nota), 1000) ELSE nota END,
                        erp_anuntat_la = NULL, erp_incercari = 0, erp_urmatoarea = NOW(), erp_eroare = NULL
                     WHERE id = :id'
                )->execute([
                    'platit' => self::STATUS_PLATIT,
                    'suma' => number_format($suma, 2, '.', ''),
                    'proc' => mb_substr($procesator, 0, 20),
                    'ep' => $idPlata !== '' ? $idPlata : null,
                    'ap' => mb_substr($aprobare, 0, 64) ?: null,
                    'plus' => $inPlus ? 1 : 0,
                    'suma_plus' => $inPlus ? number_format($suma, 2, '.', '') : null,
                    'are_nota' => $nota !== null ? 1 : 0,
                    'nota' => (string) $nota,
                    'id' => $id,
                ]);
                $rezultat['nou'] = true;
                $rezultat['in_plus'] = $inPlus;
            }
            if ($amDeschis) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($amDeschis && $db->inTransaction()) {
                $db->rollBack();
            }
            if (!$amDeschis) {
                throw $e;
            }
            $rezultat['eroare'] = true;
        }
        return $rezultat;
    }

    /** După o confirmare nouă: ERP-ul află (o dată acum; altfel cronul). */
    public static function dupaConfirmare(PDO $db, int $id, array $confirmare): void
    {
        if (!$confirmare['nou']) {
            return;
        }
        try {
            self::anuntaErp($db, $id);
        } catch (Throwable) {
            // Cronul ERP-ului reîncearcă.
        }
        if ($confirmare['in_plus']) {
            try {
                AdminActivityLog::log($db, 'link_plata_factura_in_plus', ['link_id' => $id]);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Anunță ERP-ul că linkul a fost plătit (semnat cu cheia de integrare). Reușit: notat; altfel următoarea încercare peste
     * o pauză tot mai lungă (cronul, `reiaAnunturile`). True dacă ERP-ul a primit plata.
     */
    public static function anuntaErp(PDO $db, int $id): bool
    {
        $link = self::dupaId($db, $id);
        if ($link === null || (string) $link['status'] !== self::STATUS_PLATIT) {
            return false;
        }
        $client = ErpClient::fromSettings(Settings::all($db));
        $eroare = '';
        if ($client === null) {
            $eroare = 'Legătura cu ERP-ul nu e configurată pe site.';
        } else {
            try {
                $raspuns = $client->linkPlataFacturaPlatit([
                    'erpLinkId' => (int) $link['erp_link_id'],
                    'siteLinkId' => (int) $link['id'],
                    'facturaId' => (int) $link['factura_id'],
                    'referinta' => (string) $link['referinta'],
                    'suma' => round((float) ($link['suma_platita'] ?? $link['suma']), 2),
                    'sumaInPlus' => round((float) ($link['suma_in_plus'] ?? 0), 2),
                    'procesator' => (string) ($link['procesator_plata'] ?: $link['procesator']),
                    'referintaProcesator' => (string) ($link['ep_id'] ?? ''),
                    'aprobare' => (string) ($link['approval'] ?? ''),
                    'platitLa' => self::iso((string) ($link['paid_at'] ?? '')),
                    'platitInPlus' => (int) ($link['platit_in_plus'] ?? 0) === 1,
                    'nota' => (string) ($link['nota'] ?? ''),
                ]);
                if (($raspuns['ok'] ?? false) === true) {
                    $db->prepare('UPDATE ' . self::TABEL . ' SET erp_anuntat_la = NOW(), erp_urmatoarea = NULL, erp_eroare = NULL WHERE id = :id')
                        ->execute(['id' => $id]);
                    return true;
                }
                $eroare = mb_substr((string) ($raspuns['message'] ?? 'ERP-ul n-a confirmat plata.'), 0, 500);
            } catch (Throwable $e) {
                $eroare = mb_substr($e->getMessage(), 0, 500);
            }
        }
        $incercari = (int) ($link['erp_incercari'] ?? 0) + 1;
        $pauza = self::PAUZE_ERP[min($incercari - 1, count(self::PAUZE_ERP) - 1)];
        $db->prepare('UPDATE ' . self::TABEL . ' SET erp_incercari = :n, erp_urmatoarea = :la, erp_eroare = :e WHERE id = :id')
            ->execute(['n' => $incercari, 'la' => date('Y-m-d H:i:s', time() + $pauza), 'e' => $eroare, 'id' => $id]);
        return false;
    }

    /**
     * Cronul ERP-ului (scripts/erp-sync.php): plățile încă neanunțate ERP-ului, ajunse la rând.
     *
     * @return array{incercate: int, reusite: int}
     */
    public static function reiaAnunturile(PDO $db, int $limita = 25): array
    {
        $rez = ['incercate' => 0, 'reusite' => 0];
        if (!self::areTabel($db)) {
            return $rez;
        }
        $stmt = $db->prepare(
            'SELECT id FROM ' . self::TABEL . ' WHERE status = :p AND erp_anuntat_la IS NULL
               AND (erp_urmatoarea IS NULL OR erp_urmatoarea <= NOW()) ORDER BY id ASC LIMIT ' . max(1, min(200, $limita))
        );
        $stmt->execute(['p' => self::STATUS_PLATIT]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $rez['incercate']++;
            if (self::anuntaErp($db, (int) $id)) {
                $rez['reusite']++;
            }
        }
        // Linkurile trecute de termen, ca ERP-ul să le vadă „expirat” când întreabă.
        $db->prepare('UPDATE ' . self::TABEL . ' SET status = :e WHERE status = :a AND expires_at IS NOT NULL AND expires_at < NOW()')
            ->execute(['e' => self::STATUS_EXPIRAT, 'a' => self::STATUS_ASTEPTARE]);
        return $rez;
    }

    // ------------------------------------------------------------------ procesatoarele

    /**
     * Notificarea EuPlătesc pentru referința unui link de factură (`F-…-n`). Semnată corect, aprobată, cu suma linkului:
     * linkul plătit, ERP-ul anunțat. False = EuPlătesc primește o eroare (și reîncearcă).
     *
     * @param array<string, mixed> $response
     */
    public static function aplicaEuPlatesc(PDO $db, array $response, array $settings): bool
    {
        if (!EuPlatescGateway::verifyResponse($response, (string) ($settings['euplatesc_secret_key'] ?? ''))) {
            return false;
        }
        $link = self::dupaReferinta($db, (string) ($response['invoice_id'] ?? ''));
        if ($link === null) {
            return false;
        }
        if (!EuPlatescGateway::isApproved($response)) {
            return true; // Refuz de card: linkul rămâne valabil.
        }
        $incasat = round((float) ($response['amount'] ?? 0), 2);
        if (abs($incasat - round((float) $link['suma'], 2)) > 0.01) {
            return false;
        }
        $confirmare = self::confirmaPlata($db, $link, $incasat, PaymentLink::PROCESATOR_EUPLATESC,
            (string) ($response['ep_id'] ?? ''), (string) ($response['approval'] ?? ''));
        if ($confirmare['eroare']) {
            return false;
        }
        self::dupaConfirmare($db, (int) $link['id'], $confirmare);
        return true;
    }

    /**
     * Sesiunea Stripe plătită a unui link de factură (`metadata.factura_link_token`): suma exactă a linkului, în bani.
     *
     * @param array<string, mixed> $session
     */
    public static function aplicaStripe(PDO $db, array $session): bool
    {
        $link = self::dupaToken($db, (string) ($session['metadata']['factura_link_token'] ?? ''));
        if ($link === null) {
            return false;
        }
        $cerut = (int) round((float) $link['suma'] * 100);
        if ($cerut <= 0 || (int) ($session['amount_total'] ?? 0) !== $cerut) {
            return false;
        }
        $intent = $session['payment_intent'] ?? '';
        $intentId = is_array($intent) ? (string) ($intent['id'] ?? '') : (string) $intent;
        $confirmare = self::confirmaPlata($db, $link, $cerut / 100, PaymentLink::PROCESATOR_STRIPE, (string) ($session['id'] ?? ''), $intentId);
        if ($confirmare['eroare']) {
            throw new RuntimeException('Plata linkului facturii nu s-a putut scrie; Stripe reîncearcă.');
        }
        self::dupaConfirmare($db, (int) $link['id'], $confirmare);
        return true;
    }

    /**
     * Sesiunea Stripe a linkului: cea deschisă de dinainte (aceeași pagină de plată), altfel una nouă, care expiră singură.
     * Una de dinainte plătită între timp se confirmă și întoarce null (linkul e plătit). Pe rând, pe link.
     *
     * @return array<string, mixed>|null
     */
    public static function sesiuneStripe(PDO $db, array $link, array $settings, string $appUrl): ?array
    {
        $secret = trim((string) ($settings['stripe_secret_key'] ?? ''));
        if ($secret === '') {
            throw new RuntimeException('Plata cu cardul nu este configurată.');
        }
        $lacat = 'link-factura-stripe:' . (int) $link['id'];
        if (!PaymentLink::blocheaza($db, $lacat, 10)) {
            throw new RuntimeException('Plata se pornește chiar acum; reîncearcă în câteva secunde.');
        }
        try {
            $link = self::dupaId($db, (int) $link['id']) ?? $link;
            if ((string) $link['status'] !== self::STATUS_ASTEPTARE) {
                return null;
            }
            $veche = trim((string) ($link['ep_id'] ?? ''));
            if (str_starts_with($veche, 'cs_')) {
                $sesiune = StripeGateway::retrieveCheckoutSession($secret, $veche);
                if (hash_equals((string) $link['token'], (string) ($sesiune['metadata']['factura_link_token'] ?? ''))) {
                    if (in_array(strtolower((string) ($sesiune['payment_status'] ?? '')), ['paid', 'no_payment_required'], true)) {
                        self::aplicaStripe($db, $sesiune);
                        return null;
                    }
                    if (strtolower((string) ($sesiune['status'] ?? '')) === 'open' && trim((string) ($sesiune['url'] ?? '')) !== '') {
                        return $sesiune;
                    }
                }
            }
            $currency = strtolower(trim((string) ($settings['stripe_currency'] ?? 'ron')));
            $token = rawurlencode((string) $link['token']);
            $campuri = [
                'payment_method_types[0]' => 'card',
                'mode' => 'payment',
                'success_url' => $appUrl . '/plata/factura/' . $token . '?platit=1',
                'cancel_url' => $appUrl . '/plata/factura/' . $token . '?esuat=1',
                'client_reference_id' => (string) $link['referinta'],
                'metadata[factura_link_token]' => (string) $link['token'],
                'metadata[factura_link_reference]' => (string) $link['referinta'],
                'payment_intent_data[metadata][factura_link_token]' => (string) $link['token'],
                'line_items[0][price_data][currency]' => preg_match('/^[a-z]{3}$/', $currency) === 1 ? $currency : 'ron',
                'line_items[0][price_data][product_data][name]' => 'Factura ' . (string) $link['factura_numar'],
                'line_items[0][price_data][unit_amount]' => (string) (int) round((float) $link['suma'] * 100),
                'line_items[0][quantity]' => '1',
                'locale' => 'auto',
                'expires_at' => (string) (time() + self::MINUTE_STRIPE * 60),
            ];
            $email = trim((string) ($link['client_email'] ?? ''));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $campuri['customer_email'] = $email;
            }
            $sesiune = StripeGateway::createCheckoutSession($secret, $campuri);
            $id = trim((string) ($sesiune['id'] ?? ''));
            if ($id !== '') {
                $db->prepare('UPDATE ' . self::TABEL . ' SET ep_id = :id WHERE id = :l AND status = :s')
                    ->execute(['id' => substr($id, 0, 64), 'l' => (int) $link['id'], 's' => self::STATUS_ASTEPTARE]);
            }
            return $sesiune;
        } finally {
            PaymentLink::elibereaza($db, $lacat);
        }
    }

    // ------------------------------------------------------------------ emailul

    /**
     * Trimite clientului linkul pe email (cerut din ERP, „Trimite pe email”), cu șablonul emailurilor site-ului.
     *
     * @return array{ok: bool, eroare: string}
     */
    public static function trimiteEmail(PDO $db, array $link, array $settings, string $email = ''): array
    {
        $link = self::expiraDacaE($db, $link);
        if ((string) $link['status'] !== self::STATUS_ASTEPTARE) {
            return ['ok' => false, 'eroare' => 'Linkul nu mai e de plătit (' . (string) $link['status'] . ').'];
        }
        $email = trim($email !== '' ? $email : (string) ($link['client_email'] ?? ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'eroare' => 'Clientul nu are o adresă de email validă.'];
        }
        $url = self::url($link);
        $suma = number_format(round((float) $link['suma'], 2), 2, ',', '.') . ' lei';
        $numar = (string) $link['factura_numar'];
        $nume = trim((string) ($link['client_nume'] ?? ''));
        $expira = strtotime((string) ($link['expires_at'] ?? '')) ?: 0;
        $html = BrandedEmail::render($settings, [
            'title' => 'Plata facturii ' . $numar,
            'greeting' => 'Bună' . ($nume !== '' ? ', ' . $nume : '') . '!',
            'intro' => 'Îți trimitem linkul pentru plata cu cardul a facturii ' . $numar . '. Suma de plată este ' . $suma . '.',
            'facts' => array_values(array_filter([
                ['label' => 'Factura', 'value' => $numar],
                ['label' => 'De plată', 'value' => $suma],
                $expira > 0 ? ['label' => 'Link valabil până la', 'value' => date('d.m.Y', $expira)] : null,
            ])),
            'button' => ['label' => 'Plătește ' . $suma, 'url' => $url],
            'fallback_url' => $url,
            'note' => 'Plata se face securizat, pe pagina procesatorului de plăți. Datele cardului nu ajung la noi. '
                . 'Dacă ai plătit deja factura, poți ignora acest email.',
            'recipient' => $email,
        ]);
        try {
            OrderMailer::sendCustom($email, 'Plata facturii ' . $numar, $html, $settings, $db, [
                'email_type' => 'payment_link_factura',
                'source' => 'erp',
                'trigger' => 'link_plata_factura',
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'eroare' => 'Emailul nu a plecat: ' . mb_substr($e->getMessage(), 0, 200)];
        }
        $db->prepare('UPDATE ' . self::TABEL . ' SET email_trimis_la = NOW(), emailuri = emailuri + 1 WHERE id = :id')
            ->execute(['id' => (int) $link['id']]);
        return ['ok' => true, 'eroare' => ''];
    }

    // ------------------------------------------------------------------ pentru ERP

    /** Câmpurile linkului trimise înapoi ERP-ului. @return array<string, mixed> */
    public static function pentruErp(array $link): array
    {
        return [
            'siteLinkId' => (int) $link['id'],
            'erpLinkId' => (int) $link['erp_link_id'],
            'url' => self::url($link),
            'referinta' => (string) $link['referinta'],
            'procesator' => (string) $link['procesator'],
            'status' => self::esteExpirat($link) && (string) $link['status'] === self::STATUS_ASTEPTARE
                ? self::STATUS_EXPIRAT : (string) $link['status'],
            'suma' => round((float) $link['suma'], 2),
            'expiraLa' => self::iso((string) ($link['expires_at'] ?? '')),
            'emailTrimisLa' => self::iso((string) ($link['email_trimis_la'] ?? '')),
            'platitLa' => self::iso((string) ($link['paid_at'] ?? '')),
            'platitInPlus' => (int) ($link['platit_in_plus'] ?? 0) === 1,
        ];
    }

    private static function iso(string $valoare): ?string
    {
        $t = strtotime($valoare);
        return $t !== false && trim($valoare) !== '' ? date(DATE_ATOM, $t) : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Automatizari;

use App\Support\Plugins;
use App\Support\Settings;
use PDO;
use Throwable;

/**
 * Declanșatorii membrilor, ai donațiilor și ai conturilor de clienți (docs/PLUGINURI.md, „Automatizări newsletter”):
 *
 *  - din codul pluginurilor, prin punctele App\Support\Hooks (config/hooks.php, doar cu `automatizari` pornit): cererea de
 *    membru aprobată (`membri.decizie`), cotizația plătită sau prelungită (`membri.cotizatie`), o donație plătită
 *    (`donatii.platita`), o lună neîncasată a unei donații lunare (`donatii.luna_esuata`), o donație lunară oprită
 *    (`donatii.abonament_oprit`);
 *  - din cron (Motor, cel mult o dată pe oră): cotizațiile care expiră curând și cele expirate, donatorii inactivi, conturile
 *    cu adresa neconfirmată, clienții care nu s-au mai logat.
 *
 * Fiecare intrare cere și pluginul sursă pornit (o intrare într-un flux e „ceva nou”; cât pluginul se oprește nu mai intră
 * nimeni). O agățare nu aruncă niciodată: o greșeală aici nu are voie să oprească o decizie din admin sau un webhook Stripe
 * (care ar fi reluat); se notează în jurnalul PHP, fără date personale. Fiecare punct e chemat o singură dată pe o schimbare
 * reală de stare (garda tranziției în codul pluginului), iar cheia rulării are evenimentul (id-ul rândului sursă): o reluare
 * nu face a doua rulare.
 */
final class DeclansatoareServicii
{
    /** Fereastra „a expirat de X zile”: doar cine a trecut pragul în ultimele 30 de zile (nu toți membrii vechi deodată). */
    public const ZILE_FEREASTRA_EXPIRAT = 30;

    /** Fereastra donatorului inactiv: doar cine a trecut pragul în ultimele 30 de zile (ca la clienții inactivi). */
    public const ZILE_FEREASTRA_INACTIV = Declansatoare::ZILE_FEREASTRA_INACTIV;

    /** Fereastra adresei neconfirmate: doar conturile făcute în ultimele 7 zile de după prag. */
    public const ZILE_FEREASTRA_NECONFIRMAT = 7;

    /**
     * Câte pagini (de câte `$limita` candidați) citește o scanare cel mult. Candidații care nu pot intra (Rulari::intra întoarce
     * null: de exemplu o adresă pe care filtrul email-ului o refuză) nu primesc niciun rând de rulare, deci ar fi aleși din nou la
     * fiecare trecere, în aceleași prime locuri: scanarea trece de ei (OFFSET = câți au fost refuzați) până adună `$limita`
     * intrări sau până la atâtea pagini.
     */
    public const PAGINI_SCANARE = 10;

    /** Declanșatorii pe care îi caută cronul (scaneaza). */
    public const DIN_CRON = ['cotizatie_expira', 'cotizatie_expirata', 'donator_inactiv', 'adresa_neconfirmata', 'fara_logare'];

    private static function sigur(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            error_log('Automatizari: declanșatorul de serviciu a eșuat (' . get_class($e) . ' la ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        }
    }

    /** Pluginul sursă e pornit (nu „se oprește”, nu oprit)? Intrările noi cer „pornit”. */
    public static function sursaPornita(string $plugin): bool
    {
        return Plugins::activ($plugin);
    }

    // ── Membrii ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Punctul `membri.decizie` (MembriController::decizie, după ce cererea a trecut din „pending” în decizie). */
    public static function laDecizieMembru(PDO $db, int $idCerere, int $idUtilizator, string $decizie): void
    {
        self::sigur(static function () use ($db, $idCerere, $idUtilizator, $decizie): void {
            if ($decizie !== 'approved' || $idCerere <= 0 || !self::sursaPornita('membri') || !Flux::disponibil($db)) {
                return;
            }
            $automatizari = Flux::activeCu($db, 'cerere_aprobata');
            $utilizator = self::utilizator($db, $idUtilizator);
            if ($automatizari === [] || $utilizator === null) {
                return;
            }
            $stmt = $db->prepare('SELECT profession_id FROM account_verifications WHERE id = :id AND user_id = :u LIMIT 1');
            $stmt->execute(['id' => $idCerere, 'u' => $idUtilizator]);
            $categorie = (int) ($stmt->fetchColumn() ?: 0);
            foreach ($automatizari as $a) {
                $categorii = Catalog::iduri($a['setari']['categorii'] ?? []);
                if ($categorii !== [] && !in_array($categorie, $categorii, true)) {
                    continue;
                }
                Rulari::intra($db, $a, $utilizator['email'], ['prenume' => $utilizator['prenume'], 'utilizator_id' => $idUtilizator,
                    'cerere_id' => $idCerere, 'categorie_id' => $categorie], 'cerere:' . $idCerere, $idUtilizator);
            }
        });
    }

    /**
     * Punctul `membri.cotizatie`: o cotizație plătită prin Stripe (`platita`, MembriController::applyActivationSessionResult,
     * o singură dată pe plată) sau luni acordate din admin fără plată (`gratuita`, MembriController::prelungeste).
     */
    public static function laCotizatie(PDO $db, int $idActivare, int $idUtilizator, string $fel): void
    {
        self::sigur(static function () use ($db, $idActivare, $idUtilizator, $fel): void {
            if ($idActivare <= 0 || !in_array($fel, ['platita', 'gratuita'], true) || !self::sursaPornita('membri') || !Flux::disponibil($db)) {
                return;
            }
            $automatizari = Flux::activeCu($db, 'cotizatie_platita');
            $utilizator = self::utilizator($db, $idUtilizator);
            if ($automatizari === [] || $utilizator === null) {
                return;
            }
            $stmt = $db->prepare('SELECT status FROM account_activations WHERE id = :id AND user_id = :u LIMIT 1');
            $stmt->execute(['id' => $idActivare, 'u' => $idUtilizator]);
            $stare = (string) ($stmt->fetchColumn() ?: '');
            if ($stare !== ($fel === 'platita' ? 'paid' : 'granted')) {
                return;
            }
            $categorie = Servicii::idCategorie($db, $idUtilizator, $utilizator['profession_id']);
            foreach ($automatizari as $a) {
                $s = $a['setari'];
                if ($fel === 'gratuita' && empty($s['si_gratuita'])) {
                    continue;
                }
                $categorii = Catalog::iduri($s['categorii'] ?? []);
                if ($categorii !== [] && !in_array((int) $categorie, $categorii, true)) {
                    continue;
                }
                if (!empty($s['doar_prima'])) {
                    $stari = !empty($s['si_gratuita']) ? "'paid', 'granted'" : "'paid'";
                    $anterior = $db->prepare("SELECT 1 FROM account_activations WHERE user_id = :u AND id < :id AND status IN ({$stari}) LIMIT 1");
                    $anterior->execute(['u' => $idUtilizator, 'id' => $idActivare]);
                    if ($anterior->fetchColumn()) {
                        continue;
                    }
                }
                Rulari::intra($db, $a, $utilizator['email'], ['prenume' => $utilizator['prenume'], 'utilizator_id' => $idUtilizator,
                    'activare_id' => $idActivare, 'fel' => $fel], 'cotizatie:' . $idActivare, $idUtilizator);
            }
        });
    }

    // ── Donațiile ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Punctul `donatii.platita` (DonatiiController: o donație trecută acum în „paid”, prima plată sau o lună următoare a unei
     * donații lunare; o singură dată pe rând).
     */
    public static function laDonatiePlatita(PDO $db, int $idDonatie): void
    {
        self::sigur(static function () use ($db, $idDonatie): void {
            if ($idDonatie <= 0 || !self::sursaPornita('donatii') || !Flux::disponibil($db)) {
                return;
            }
            $automatizari = Flux::activeCu($db, 'donatie_noua');
            $donatie = $automatizari !== [] ? self::donatie($db, $idDonatie) : null;
            if ($donatie === null || (string) $donatie['status'] !== 'paid') {
                return;
            }
            $abonament = trim((string) ($donatie['stripe_subscription_id'] ?? ''));
            $lunaUrmatoare = false;
            if ($abonament !== '') {
                $stmt = $db->prepare('SELECT 1 FROM donations WHERE stripe_subscription_id = :s AND id < :id LIMIT 1');
                $stmt->execute(['s' => $abonament, 'id' => $idDonatie]);
                $lunaUrmatoare = (bool) $stmt->fetchColumn();
            }
            $lunara = (string) ($donatie['frequency'] ?? '') === 'monthly';
            foreach ($automatizari as $a) {
                $s = $a['setari'];
                $frecventa = (string) ($s['frecventa'] ?? 'oricare');
                if (($frecventa === 'unica' && $lunara) || ($frecventa === 'lunara' && !$lunara)) {
                    continue;
                }
                if ($lunaUrmatoare && empty($s['lunile_urmatoare'])) {
                    continue;
                }
                if ((int) $donatie['amount_cents'] < (int) ($s['suma_minima'] ?? 0) * 100) {
                    continue;
                }
                $destinatii = (array) ($s['destinatii'] ?? []);
                if ($destinatii !== [] && !in_array(trim((string) ($donatie['designation'] ?? '')), $destinatii, true)) {
                    continue;
                }
                if (!empty($s['doar_prima'])) {
                    $anterior = $db->prepare("SELECT 1 FROM donations WHERE LOWER(donor_email) = :e AND status IN ('paid', 'refunded') AND id < :id LIMIT 1");
                    $anterior->execute(['e' => $donatie['email'], 'id' => $idDonatie]);
                    if ($anterior->fetchColumn()) {
                        continue;
                    }
                }
                Rulari::intra($db, $a, $donatie['email'], self::contextDonatie($donatie), 'donatie:' . $idDonatie, $donatie['user_id']);
            }
        });
    }

    /**
     * Punctul `donatii.luna_esuata` (`invoice.payment_failed`, un rând nou „failed”): doar o lună de după prima (pe rândurile
     * abonamentului e deja o plată), a unei donații lunare încă neoprite. Linkul facturii Stripe se păstrează doar dacă e
     * https pe stripe.com (Servicii::urlFacturaStripe).
     */
    public static function laLunaEsuata(PDO $db, int $idDonatie, string $urlFactura): void
    {
        self::sigur(static function () use ($db, $idDonatie, $urlFactura): void {
            if ($idDonatie <= 0 || !self::sursaPornita('donatii') || !Flux::disponibil($db)) {
                return;
            }
            $automatizari = Flux::activeCu($db, 'donatie_esuata');
            $donatie = $automatizari !== [] ? self::donatie($db, $idDonatie) : null;
            $abonament = trim((string) ($donatie['stripe_subscription_id'] ?? ''));
            if ($donatie === null || (string) $donatie['status'] !== 'failed' || (string) ($donatie['frequency'] ?? '') !== 'monthly'
                || $abonament === '' || Servicii::abonamentOprit($db, $abonament)) {
                return;
            }
            $platit = $db->prepare("SELECT 1 FROM donations WHERE stripe_subscription_id = :s AND id <> :id AND status IN ('paid', 'refunded') LIMIT 1");
            $platit->execute(['s' => $abonament, 'id' => $idDonatie]);
            if (!$platit->fetchColumn()) {
                return;
            }
            $context = self::contextDonatie($donatie) + ['abonament' => $abonament, 'url_factura' => Servicii::urlFacturaStripe($urlFactura)];
            foreach ($automatizari as $a) {
                Rulari::intra($db, $a, $donatie['email'], $context, 'esuata:' . $idDonatie, $donatie['user_id']);
            }
        });
    }

    /**
     * Punctul `donatii.abonament_oprit` (oprirea din cont, `cerere`; încheierea în Stripe, `cerere` sau `plata` după plăți
     * eșuate; doar când abonamentul trece acum în „oprit”). Nu și ștergerea unui cont (regula: niciun email unui cont șters).
     * Doar un abonament plătit măcar o dată; adresa și contul sunt ale primului rând, donația e ultima plătită.
     */
    public static function laAbonamentOprit(PDO $db, string $idAbonament, string $sursa): void
    {
        self::sigur(static function () use ($db, $idAbonament, $sursa): void {
            $idAbonament = trim($idAbonament);
            if ($idAbonament === '' || !self::sursaPornita('donatii') || !Flux::disponibil($db)) {
                return;
            }
            $automatizari = Flux::activeCu($db, 'donatie_oprita');
            if ($automatizari === []) {
                return;
            }
            $stmt = $db->prepare('SELECT id FROM donations WHERE stripe_subscription_id = :s ORDER BY id ASC LIMIT 1');
            $stmt->execute(['s' => $idAbonament]);
            $primul = self::donatie($db, (int) ($stmt->fetchColumn() ?: 0));
            $stmt = $db->prepare("SELECT MAX(id) FROM donations WHERE stripe_subscription_id = :s AND status IN ('paid', 'refunded')");
            $stmt->execute(['s' => $idAbonament]);
            $ultima = (int) ($stmt->fetchColumn() ?: 0);
            if ($primul === null || $ultima <= 0) {
                return;
            }
            $context = array_merge(self::contextDonatie($primul), ['donatie_id' => $ultima, 'abonament' => $idAbonament, 'sursa' => $sursa]);
            foreach ($automatizari as $a) {
                $deCine = (string) ($a['setari']['de_cine'] ?? 'oricine');
                if ($deCine !== 'oricine' && $deCine !== $sursa) {
                    continue;
                }
                Rulari::intra($db, $a, $primul['email'], $context, 'oprita:' . $idAbonament, $primul['user_id']);
            }
        });
    }

    // ── Cronul ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Declanșatorii din cron (Motor::ruleaza, cu `automatizari` pornit). Fără niciun flux activ cu ei nu atinge nimic (nici
     * setarea); altfel cel mult o dată pe oră (setarea `automatizari_scanare_servicii`, ca la clienții inactivi; `$oricand` doar
     * în teste). Fiecare cere și pluginul lui pornit. Întoarce câți au intrat.
     */
    public static function scaneaza(PDO $db, bool $oricand = false): int
    {
        $active = [];
        foreach (self::DIN_CRON as $tip) {
            $active[$tip] = Flux::activeCu($db, $tip);
        }
        if (array_filter($active) === []) {
            return 0;
        }
        $acum = Ceas::acum();
        $ultima = (string) (Settings::all($db)['automatizari_scanare_servicii'] ?? '');
        if (!$oricand && $ultima !== '' && strtotime($ultima) !== false && strtotime($ultima) > $acum->getTimestamp() - 3600
            && strtotime($ultima) <= $acum->getTimestamp()) {
            return 0;
        }
        Settings::save($db, ['automatizari_scanare_servicii' => Ceas::sql($acum)]);
        $intrate = 0;
        if (self::sursaPornita('membri')) {
            foreach ($active['cotizatie_expira'] as $a) {
                $intrate += self::scanCotizatie($db, $a, true);
            }
            foreach ($active['cotizatie_expirata'] as $a) {
                $intrate += self::scanCotizatie($db, $a, false);
            }
        }
        if (self::sursaPornita('donatii')) {
            foreach ($active['donator_inactiv'] as $a) {
                $intrate += self::scanDonatorInactiv($db, $a);
            }
        }
        if (self::sursaPornita('conturi_clienti')) {
            // Adresa neconfirmată: doar cât confirmarea e cerută la înregistrare (altfel nu există pagina de unde omul își cere
            // un link nou fără să-și vadă comenzile fără cont).
            if (self::confirmareCeruta($db)) {
                foreach ($active['adresa_neconfirmata'] as $a) {
                    $intrate += self::scanNeconfirmat($db, $a);
                }
            }
            foreach ($active['fara_logare'] as $a) {
                $intrate += self::scanFaraLogare($db, $a);
            }
        }
        return $intrate;
    }

    /** Confirmarea adresei e cerută la înregistrare (`customer_email_confirmation_required`)? */
    public static function confirmareCeruta(PDO $db): bool
    {
        return (string) (Settings::all($db)['customer_email_confirmation_required'] ?? '0') === '1';
    }

    /**
     * Conturile noi care nu și-au confirmat adresa de X zile (dar de cel mult X + 7): cele cu un link de confirmare cerut la
     * înregistrare sau, cu `membri` pornit, cu o cerere de membru care așteaptă confirmarea; o rulare pe cont. Cine a cerut să nu
     * mai primească emailurile acestui declanșator nu e candidat (SQL), ca să nu ocupe locurile celor care pot intra.
     */
    private static function scanNeconfirmat(PDO $db, array $a, int $limita = 200): int
    {
        if (!Servicii::disponibil($db)) {
            return 0;
        }
        $acum = Ceas::acum();
        $zile = (int) ($a['setari']['zile'] ?? 2);
        $cheieSql = !empty($a['permite_reintrarea']) ? "SHA2(CONCAT(LOWER(u.email), '|neconfirmat:', u.id), 256)" : 'SHA2(LOWER(u.email), 256)';
        $membri = Plugins::activ('membri')
            ? " OR EXISTS (SELECT 1 FROM account_verifications v WHERE v.user_id = u.id AND v.status = 'awaiting_email')" : '';
        $sql = "SELECT u.id, u.email, u.first_name FROM users u
             WHERE u.email_confirmed_at IS NULL AND u.created_at <= :prag AND u.created_at > :fereastra
               AND u.email LIKE '%@%' AND u.email NOT LIKE '%@local.invalid'
               AND (EXISTS (SELECT 1 FROM customer_email_confirmations c WHERE c.user_id = u.id AND c.scop = 'inregistrare'){$membri})
               AND NOT EXISTS (SELECT 1 FROM automatizari_rulari r WHERE r.automatizare_id = :a AND r.cheie_unica = {$cheieSql})
               AND " . self::faraOprire('u.email') . "
             ORDER BY u.created_at ASC, u.id ASC";
        $parametri = [
            'prag' => Ceas::sql($acum->modify('-' . $zile . ' days')),
            'fereastra' => Ceas::sql($acum->modify('-' . ($zile + self::ZILE_FEREASTRA_NECONFIRMAT) . ' days')),
            'a' => (int) $a['id'],
            'declansator' => 'adresa_neconfirmata',
        ];
        return self::parcurge($db, $sql, $parametri, $limita, static function (array $u) use ($db, $a): bool {
            $id = (int) $u['id'];
            $context = ['prenume' => trim((string) ($u['first_name'] ?? '')), 'utilizator_id' => $id];
            return Rulari::intra($db, $a, (string) $u['email'], $context, 'neconfirmat:' . $id, $id) !== null;
        });
    }

    /**
     * Condiția SQL „adresa nu a oprit emailurile declanșatorului” (`automatizari_opriri`, aceeași amprentă ca
     * NewsletterService::amprentaAdresa; parametrul `:declansator`).
     */
    private static function faraOprire(string $coloana): string
    {
        return "NOT EXISTS (SELECT 1 FROM automatizari_opriri o WHERE o.email_hash = SHA2(LOWER(TRIM({$coloana})), 256) AND o.declansator = :declansator)";
    }

    /**
     * Clienții abonați care nu s-au mai logat de X zile (dar de cel mult X + 30; `users.last_login_at`, conturi_clienti/0084:
     * NULL = nu s-au logat de la actualizare, deci nu intră). Ca la clienții inactivi: o rulare pe logare (cu reintrarea) sau pe
     * adresă, și niciuna dacă adresa a intrat deja după ultima logare.
     */
    private static function scanFaraLogare(PDO $db, array $a, int $limita = 200): int
    {
        $acum = Ceas::acum();
        $zile = (int) ($a['setari']['zile'] ?? 90);
        $cheieSql = !empty($a['permite_reintrarea'])
            ? "SHA2(CONCAT(LOWER(u.email), '|logare:', u.id, ':', DATE_FORMAT(u.last_login_at, '%Y-%m-%d %H:%i:%s')), 256)"
            : 'SHA2(LOWER(u.email), 256)';
        $sql = "SELECT u.id, u.email, u.first_name, DATE_FORMAT(u.last_login_at, '%Y-%m-%d %H:%i:%s') AS ultima FROM users u
             JOIN newsletter_subscribers s ON s.email = u.email AND s.status = 'active'
             WHERE u.last_login_at IS NOT NULL AND u.last_login_at <= :prag AND u.last_login_at > :fereastra
               AND NOT EXISTS (SELECT 1 FROM automatizari_rulari r WHERE r.automatizare_id = :a AND r.cheie_unica = {$cheieSql})
               AND NOT EXISTS (SELECT 1 FROM automatizari_rulari r2 WHERE r2.automatizare_id = :a2 AND r2.email = u.email
                   AND r2.intrata_la >= u.last_login_at)
             ORDER BY u.last_login_at ASC, u.id ASC";
        $parametri = [
            'prag' => Ceas::sql($acum->modify('-' . $zile . ' days')),
            'fereastra' => Ceas::sql($acum->modify('-' . ($zile + Declansatoare::ZILE_FEREASTRA_INACTIV) . ' days')),
            'a' => (int) $a['id'],
            'a2' => (int) $a['id'],
        ];
        return self::parcurge($db, $sql, $parametri, $limita, static function (array $u) use ($db, $a): bool {
            $id = (int) $u['id'];
            $context = ['prenume' => trim((string) ($u['first_name'] ?? '')), 'utilizator_id' => $id, 'ultima_logare' => (string) $u['ultima']];
            return Rulari::intra($db, $a, (string) $u['email'], $context, 'logare:' . $id . ':' . (string) $u['ultima'], $id) !== null;
        });
    }

    /**
     * Donatorii a căror ultimă donație plătită a trecut de X zile, dar de cel mult X + 30 (doar cine a trecut pragul recent),
     * abonați activi ai newsletterului (un flux de marketing: Rulari::intra verifică din nou abonatul). O rulare pe ultima
     * donație (cu reintrarea) sau pe adresă, și niciuna dacă adresa a intrat deja după ultima donație.
     */
    private static function scanDonatorInactiv(PDO $db, array $a, int $limita = 200): int
    {
        $acum = Ceas::acum();
        $zile = (int) ($a['setari']['zile'] ?? 365);
        $cheieSql = !empty($a['permite_reintrarea']) ? "SHA2(CONCAT(d.email, '|donator:', d.ultima_id), 256)" : 'SHA2(d.email, 256)';
        $sql = "SELECT d.email, d.ultima_id, d.ultima FROM (
                 SELECT LOWER(x.donor_email) AS email, MAX(x.paid_at) AS ultima, MAX(x.id) AS ultima_id
                 FROM donations x
                 WHERE x.status = 'paid' AND x.paid_at IS NOT NULL AND x.donor_email IS NOT NULL AND x.donor_email <> ''
                 GROUP BY LOWER(x.donor_email)
             ) d
             JOIN newsletter_subscribers s ON s.email = d.email AND s.status = 'active'
             WHERE d.ultima <= :prag AND d.ultima > :fereastra
               AND NOT EXISTS (SELECT 1 FROM automatizari_rulari r WHERE r.automatizare_id = :a AND r.cheie_unica = {$cheieSql})
               AND NOT EXISTS (SELECT 1 FROM automatizari_rulari r2 WHERE r2.automatizare_id = :a2 AND r2.email = d.email
                   AND r2.intrata_la >= d.ultima)
             ORDER BY d.ultima ASC, d.ultima_id ASC";
        $parametri = [
            'prag' => Ceas::sql($acum->modify('-' . $zile . ' days')),
            'fereastra' => Ceas::sql($acum->modify('-' . ($zile + self::ZILE_FEREASTRA_INACTIV) . ' days')),
            'a' => (int) $a['id'],
            'a2' => (int) $a['id'],
        ];
        return self::parcurge($db, $sql, $parametri, $limita, static function (array $d) use ($db, $a): bool {
            $donatie = self::donatie($db, (int) $d['ultima_id']);
            $context = $donatie !== null ? self::contextDonatie($donatie) : ['donatie_id' => (int) $d['ultima_id']];
            return Rulari::intra($db, $a, (string) $d['email'], $context, 'donator:' . (int) $d['ultima_id']) !== null;
        });
    }

    /**
     * Cotizațiile care expiră în cel mult X zile (`$inainte`) sau care au expirat de X zile, dar de cel mult X + 30 (doar cine
     * a trecut pragul recent), ale membrilor a căror ultimă cerere e aprobată, cu adresa validă; o rulare pe dată de expirare.
     * Cine a cerut să nu mai primească emailurile acestui declanșator nu e candidat (SQL), ca să nu ocupe locurile celor care
     * pot intra.
     */
    private static function scanCotizatie(PDO $db, array $a, bool $inainte, int $limita = 200): int
    {
        if (!Servicii::disponibil($db)) {
            return 0;
        }
        $acum = Ceas::acum();
        $zile = (int) ($a['setari']['zile'] ?? ($inainte ? 14 : 3));
        $eveniment = $inainte ? 'expira' : 'expirata';
        $cheieSql = "SHA2(CONCAT(LOWER(u.email), '|{$eveniment}:', u.id, ':', DATE_FORMAT(u.account_active_until, '%Y-%m-%d %H:%i:%s')), 256)";
        $parametri = ['a' => (int) $a['id'], 'declansator' => $inainte ? 'cotizatie_expira' : 'cotizatie_expirata'];
        if ($inainte) {
            $fereastra = 'u.account_active_until > :de AND u.account_active_until <= :pana';
            $parametri['de'] = Ceas::sql($acum);
            $parametri['pana'] = Ceas::sql($acum->modify('+' . $zile . ' days'));
        } else {
            $fereastra = 'u.account_active_until <= :pana AND u.account_active_until > :de';
            $parametri['pana'] = Ceas::sql($acum->modify('-' . $zile . ' days'));
            $parametri['de'] = Ceas::sql($acum->modify('-' . ($zile + self::ZILE_FEREASTRA_EXPIRAT) . ' days'));
        }
        $categorii = Catalog::iduri($a['setari']['categorii'] ?? []);
        $filtruCategorii = $categorii !== []
            ? ' AND COALESCE(u.profession_id, (SELECT v2.profession_id FROM account_verifications v2 WHERE v2.user_id = u.id ORDER BY v2.id DESC LIMIT 1)) IN ('
                . implode(',', $categorii) . ')'
            : '';
        $sql = "SELECT u.id, u.email, u.first_name, DATE_FORMAT(u.account_active_until, '%Y-%m-%d %H:%i:%s') AS pana
             FROM users u
             WHERE {$fereastra}
               AND u.email LIKE '%@%' AND u.email NOT LIKE '%@local.invalid'
               AND (SELECT v.status FROM account_verifications v WHERE v.user_id = u.id ORDER BY v.id DESC LIMIT 1) = 'approved'
               {$filtruCategorii}
               AND NOT EXISTS (SELECT 1 FROM automatizari_rulari r WHERE r.automatizare_id = :a AND r.cheie_unica = {$cheieSql})
               AND " . self::faraOprire('u.email') . "
             ORDER BY u.account_active_until ASC, u.id ASC";
        return self::parcurge($db, $sql, $parametri, $limita, static function (array $u) use ($db, $a, $eveniment): bool {
            $id = (int) $u['id'];
            $context = ['prenume' => trim((string) ($u['first_name'] ?? '')), 'utilizator_id' => $id, 'expira_la' => (string) $u['pana']];
            return Rulari::intra($db, $a, (string) $u['email'], $context, $eveniment . ':' . $id . ':' . (string) $u['pana'], $id) !== null;
        });
    }

    /**
     * Parcurge candidații unei scanări (`$sql` fără LIMIT, ordonat stabil) în pagini, până la `$limita` intrări: o pagină cere
     * doar câți mai lipsesc, sărind peste cei refuzați deja (cei intrați ies singuri din SQL, prin NOT EXISTS pe cheia rulării).
     * `$intra` întoarce true dacă rândul a intrat. Întoarce câți au intrat.
     *
     * @param callable(array<string, mixed>): bool $intra
     */
    private static function parcurge(PDO $db, string $sql, array $parametri, int $limita, callable $intra): int
    {
        $intrate = 0;
        $refuzate = 0;
        for ($pagina = 0; $pagina < self::PAGINI_SCANARE && $intrate < $limita; $pagina++) {
            $cate = $limita - $intrate;
            $stmt = $db->prepare($sql . ' LIMIT ' . $cate . ' OFFSET ' . $refuzate);
            $stmt->execute($parametri);
            $randuri = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($randuri as $rand) {
                if ($intra($rand)) {
                    $intrate++;
                } else {
                    $refuzate++;
                }
            }
            if (count($randuri) < $cate) {
                break;
            }
        }
        return $intrate;
    }

    // ── Ajutoare ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Rândul unei donații, cu adresa donatorului (litere mici) și contul (sau null). @return array<string, mixed>|null */
    private static function donatie(PDO $db, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $db->prepare('SELECT * FROM donations WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $d = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($d) || trim((string) ($d['donor_email'] ?? '')) === '') {
            return null;
        }
        $d['email'] = strtolower(trim((string) $d['donor_email']));
        $d['user_id'] = ($d['user_id'] ?? null) !== null && (int) $d['user_id'] > 0 ? (int) $d['user_id'] : null;
        return $d;
    }

    /** Contextul unei rulări de donație: prenumele și numele din numele donatorului, donația. @return array<string, mixed> */
    private static function contextDonatie(array $donatie): array
    {
        $parti = preg_split('/\s+/u', trim((string) ($donatie['donor_name'] ?? ''))) ?: [];
        $parti = array_values(array_filter($parti, static fn (string $p): bool => $p !== ''));
        return ['prenume' => (string) ($parti[0] ?? ''), 'nume' => implode(' ', array_slice($parti, 1)), 'donatie_id' => (int) $donatie['id']];
    }

    /** @return array{email: string, prenume: string, profession_id: ?int}|null */
    private static function utilizator(PDO $db, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $db->prepare('SELECT email, first_name, profession_id FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $u = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($u) || trim((string) $u['email']) === '') {
            return null;
        }
        return ['email' => strtolower(trim((string) $u['email'])), 'prenume' => trim((string) ($u['first_name'] ?? '')),
            'profession_id' => $u['profession_id'] !== null ? (int) $u['profession_id'] : null];
    }
}

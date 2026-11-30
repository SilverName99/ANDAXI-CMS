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
 *    membru aprobată (`membri.decizie`), cotizația plătită sau prelungită (`membri.cotizatie`);
 *  - din cron (Motor, cel mult o dată pe oră): cotizațiile care expiră curând și cele expirate.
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

    /** Declanșatorii pe care îi caută cronul (scaneaza). */
    public const DIN_CRON = ['cotizatie_expira', 'cotizatie_expirata'];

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
        return $intrate;
    }

    /**
     * Cotizațiile care expiră în cel mult X zile (`$inainte`) sau care au expirat de X zile, dar de cel mult X + 30 (doar cine
     * a trecut pragul recent), ale membrilor a căror ultimă cerere e aprobată, cu adresa validă; o rulare pe dată de expirare.
     */
    private static function scanCotizatie(PDO $db, array $a, bool $inainte, int $limita = 200): int
    {
        $acum = Ceas::acum();
        $zile = (int) ($a['setari']['zile'] ?? ($inainte ? 14 : 3));
        $eveniment = $inainte ? 'expira' : 'expirata';
        $cheieSql = "SHA2(CONCAT(LOWER(u.email), '|{$eveniment}:', u.id, ':', DATE_FORMAT(u.account_active_until, '%Y-%m-%d %H:%i:%s')), 256)";
        $parametri = ['a' => (int) $a['id']];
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
        $stmt = $db->prepare(
            "SELECT u.id, u.email, u.first_name, DATE_FORMAT(u.account_active_until, '%Y-%m-%d %H:%i:%s') AS pana
             FROM users u
             WHERE {$fereastra}
               AND u.email LIKE '%@%' AND u.email NOT LIKE '%@local.invalid'
               AND (SELECT v.status FROM account_verifications v WHERE v.user_id = u.id ORDER BY v.id DESC LIMIT 1) = 'approved'
               {$filtruCategorii}
               AND NOT EXISTS (SELECT 1 FROM automatizari_rulari r WHERE r.automatizare_id = :a AND r.cheie_unica = {$cheieSql})
             ORDER BY u.account_active_until ASC
             LIMIT {$limita}"
        );
        $stmt->execute($parametri);
        $intrate = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) {
            $id = (int) $u['id'];
            $context = ['prenume' => trim((string) ($u['first_name'] ?? '')), 'utilizator_id' => $id, 'expira_la' => (string) $u['pana']];
            if (Rulari::intra($db, $a, (string) $u['email'], $context, $eveniment . ':' . $id . ':' . (string) $u['pana'], $id) !== null) {
                $intrate++;
            }
        }
        return $intrate;
    }

    // ── Ajutoare ──────────────────────────────────────────────────────────────────────────────────────────────────────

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

<?php

declare(strict_types=1);

namespace App\Support\Automatizari;

use App\Support\NewsletterEtichete;
use PDO;

/**
 * Condițiile pasului „Dacă / altfel” (Catalog::CONDITII): puține și clare. Fiecare se evaluează la momentul pasului, pe
 * datele de atunci; o condiție care nu se poate afla (fără comandă, fără urmărire) e „Nu”.
 */
final class Conditii
{
    public static function adevarata(PDO $db, array $rulare, array $cfg, ?array $automatizare = null): bool
    {
        $conditie = (string) ($cfg['conditie'] ?? '');
        // Condiția unui plugin care nu mai e pe site (membri, donații, conturi): „Nu”.
        if (!Catalog::conditieDisponibila($conditie)) {
            return false;
        }
        $abonat = Rulari::abonatActiv($db, (string) $rulare['email']);
        $serviciu = $automatizare !== null && Catalog::eServiciu((string) ($automatizare['declansator'] ?? ''));
        switch ($conditie) {
            case 'in_lista':
                return $abonat !== null && (int) ($cfg['lista_id'] ?? 0) > 0
                    && Declansatoare::inLista($db, $abonat['id'], (int) $cfg['lista_id']);
            case 'are_eticheta':
                return $abonat !== null && (int) ($cfg['eticheta_id'] ?? 0) > 0 && NewsletterEtichete::disponibil($db)
                    && NewsletterEtichete::are($db, $abonat['id'], (int) $cfg['eticheta_id']);
            case 'a_deschis':
            case 'a_dat_clic':
                // Fără urmărire (abonatul a refuzat-o) nu știm nimic: „Nu”. Într-un flux de serviciu, cine nu e abonat activ nu e
                // urmărit (emailul îi pleacă fără pixel și fără linkuri rescrise): tot „Nu”.
                if (($abonat !== null && $abonat['fara_urmarire']) || ($serviciu && $abonat === null)) {
                    return false;
                }
                $coloana = $cfg['conditie'] === 'a_deschis' ? 'deschis_la' : 'clic_la';
                $pas = (string) ($cfg['email_pas'] ?? '');
                $sql = "SELECT 1 FROM automatizari_trimiteri WHERE rulare_id = :r AND email_id IS NOT NULL AND {$coloana} IS NOT NULL"
                    . ($pas !== '' ? ' AND pas_cheie = :p' : '') . ' LIMIT 1';
                $stmt = $db->prepare($sql);
                $stmt->execute($pas !== '' ? ['r' => $rulare['id'], 'p' => $pas] : ['r' => $rulare['id']]);
                return (bool) $stmt->fetchColumn();
            case 'total_minim':
                $comanda = Declansatoare::comanda($db, (int) ($rulare['comanda_id'] ?? 0));
                return $comanda !== null && $comanda['total'] + 0.0001 >= (float) ($cfg['valoare'] ?? 0);
            case 'a_cumparat':
                return self::aCumparat($db, $rulare, Catalog::iduri($cfg['produse'] ?? []), Catalog::iduri($cfg['categorii'] ?? []),
                    !empty($cfg['de_la_intrare']));
            case 'membru_activ':
                $membru = self::membru($db, $rulare);
                return $membru !== null && $membru['aprobat'] && $membru['pana'] !== false && $membru['pana'] > Ceas::acum()->getTimestamp();
            case 'categorie_membru':
                $categorii = Catalog::iduri($cfg['categorii'] ?? []);
                $membru = self::membru($db, $rulare);
                return $categorii !== [] && $membru !== null && $membru['categorie'] !== null && in_array($membru['categorie'], $categorii, true);
            case 'are_cont':
                // Un cont cu aceeași adresă (comparația logării: colaționarea nu ține cont de litere mari).
                $stmt = $db->prepare('SELECT 1 FROM users WHERE email = :e LIMIT 1');
                $stmt->execute(['e' => trim((string) ($rulare['email'] ?? ''))]);
                return (bool) $stmt->fetchColumn();
            case 'a_folosit_codul':
                // Codul unic al rulării (pasul „Cod unic de reducere” de mai sus, Motor → context `cod_reducere`) are `used_at`:
                // checkout-ul îl pune în tranzacția comenzii (SiteController::checkoutSubmit). Fără cod (niciun pas de cod înainte,
                // pluginul cupoane oprit) sau într-un flux de serviciu (acolo nu se dau coduri): „Nu”.
                $cod = is_array($rulare['context']['cod_reducere'] ?? null) ? trim((string) ($rulare['context']['cod_reducere']['cod'] ?? '')) : '';
                if ($cod === '' || $serviciu) {
                    return false;
                }
                $stmt = $db->prepare('SELECT 1 FROM coupons WHERE code = :c AND is_unique = 1 AND used_at IS NOT NULL LIMIT 1');
                $stmt->execute(['c' => $cod]);
                return (bool) $stmt->fetchColumn();
            case 'a_donat':
                // O donație plătită a aceleiași adrese, alta decât cea care a pornit fluxul (o donație rambursată nu se numără).
                $sql = "SELECT 1 FROM donations WHERE LOWER(donor_email) = :e AND status = 'paid' AND id <> :d";
                $parametri = ['e' => strtolower(trim((string) ($rulare['email'] ?? ''))), 'd' => (int) ($rulare['context']['donatie_id'] ?? 0)];
                if (($cfg['perioada'] ?? 'oricand') === 'zile') {
                    $sql .= ' AND paid_at >= :de';
                    $parametri['de'] = Ceas::sql(Ceas::acum()->modify('-' . max(1, min(3650, (int) ($cfg['zile'] ?? 30))) . ' days'));
                }
                $stmt = $db->prepare($sql . ' LIMIT 1');
                $stmt->execute($parametri);
                return (bool) $stmt->fetchColumn();
        }
        return false;
    }

    /**
     * Contul de membru al rulării (după `utilizator_id`, altfel după adresă; aceeași comparație ca la logare): dacă ultima
     * cerere e aprobată, până când e plătită cotizația și categoria (a contului, altfel a ultimei cereri). Ca
     * ProfessionAccounts::hasActiveAccount, dar cu ceasul motorului.
     *
     * @return array{aprobat: bool, pana: int|false, categorie: ?int}|null
     */
    private static function membru(PDO $db, array $rulare): ?array
    {
        $id = (int) ($rulare['utilizator_id'] ?? 0);
        if ($id > 0) {
            $stmt = $db->prepare('SELECT id, profession_id, account_active_until FROM users WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
        } else {
            $stmt = $db->prepare('SELECT id, profession_id, account_active_until FROM users WHERE email = :e LIMIT 1');
            $stmt->execute(['e' => strtolower(trim((string) $rulare['email']))]);
        }
        $u = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($u)) {
            return null;
        }
        $cerere = $db->prepare('SELECT status FROM account_verifications WHERE user_id = :u ORDER BY id DESC LIMIT 1');
        $cerere->execute(['u' => (int) $u['id']]);
        return [
            'aprobat' => (string) ($cerere->fetchColumn() ?: '') === 'approved',
            'pana' => strtotime((string) ($u['account_active_until'] ?? '')),
            'categorie' => Servicii::idCategorie($db, (int) $u['id'], $u['profession_id'] !== null ? (int) $u['profession_id'] : null),
        ];
    }

    /**
     * Adresa are o comandă (nu anulată, nu cea care a pornit fluxul), opțional plasată după intrarea în flux și cu un produs
     * sau o categorie dintre cele alese?
     *
     * @param list<int> $produse
     * @param list<int> $categorii
     */
    public static function aCumparat(PDO $db, array $rulare, array $produse, array $categorii, bool $deLaIntrare): bool
    {
        $nule = "'" . implode("', '", Declansatoare::COMENZI_NULE) . "'";
        $unde = "o.billing_email = ? AND o.deleted_at IS NULL AND o.status NOT IN ({$nule}) AND o.id <> ?";
        $parametri = [(string) $rulare['email'], (int) ($rulare['comanda_id'] ?? 0)];
        if ($deLaIntrare) {
            $unde .= ' AND o.created_at >= ?';
            $parametri[] = (string) $rulare['intrata_la'];
        }
        if ($produse !== [] || $categorii !== []) {
            return Declansatoare::produseInComenzi($db, $unde, $parametri, $produse, $categorii);
        }
        $stmt = $db->prepare('SELECT 1 FROM orders o WHERE ' . $unde . ' LIMIT 1');
        $stmt->execute($parametri);
        return (bool) $stmt->fetchColumn();
    }

    /** Coș abandonat: coșul s-a finalizat sau adresa a plasat o comandă de la intrarea în flux? */
    public static function aCumparatDeLaIntrare(PDO $db, array $rulare): bool
    {
        $cos = (int) ($rulare['context']['cos_id'] ?? 0);
        if ($cos > 0) {
            $stmt = $db->prepare('SELECT converted_at FROM cart_abandonments WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $cos]);
            if ((string) ($stmt->fetchColumn() ?: '') !== '') {
                return true;
            }
        }
        return self::aCumparat($db, $rulare, [], [], true);
    }
}

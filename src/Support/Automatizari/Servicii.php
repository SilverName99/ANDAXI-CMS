<?php

declare(strict_types=1);

namespace App\Support\Automatizari;

use App\Support\AppUrl;
use App\Support\ConfirmareEmail;
use App\Support\NewsletterService;
use App\Support\Plugins;
use PDO;
use Throwable;

/**
 * Emailurile de serviciu ale automatizărilor (docs/PLUGINURI.md, „Automatizări newsletter”, „Cine primește”): fluxurile
 * pornite de membri, donații și conturi (Catalog::DECLANSATOARE, `public` = `serviciu`) ajung la toți cei în cauză, abonați la
 * newsletter sau nu. Pentru ei:
 *
 *  - nu contează lista „nu trimite” a newsletterului (abonații șterși de admin) și nici dezabonarea de la newsletter;
 *  - contează linkul „Nu mai vreau aceste emailuri” din fiecare email (semnat, fără logare, mereu deschis): o oprire pe fel de
 *    email (declanșator), pentru o singură adresă (tabelul `automatizari_opriri`, doar amprenta adresei);
 *  - o adresă invalidă sau internă (`@local.invalid`) nu primește nimic; un cont șters (sau cu altă adresă) iese din flux;
 *  - urmărirea (pixelul, linkurile rescrise) doar pentru un abonat activ care n-a refuzat-o: cine nu e abonat n-a văzut nicăieri
 *    nota despre urmărire;
 *  - pașii cu etichete și liste nu fac nimic pentru un neabonat (nu abonăm pe nimeni), iar codurile de reducere lipsesc.
 *
 * Fluxurile de marketing (`abonati`) rămân cum erau (Rulari::abonatActiv la intrare și la fiecare email).
 */
final class Servicii
{
    /** Tabelul opririlor există (migrarea automatizari/0085)? Fără el nu pleacă niciun email de serviciu (refuz, nu tăcere). */
    public static function disponibil(PDO $db): bool
    {
        static $rezultat = [];
        $cheie = spl_object_id($db);
        if (isset($rezultat[$cheie])) {
            return $rezultat[$cheie];
        }
        try {
            $db->query('SELECT 1 FROM automatizari_opriri LIMIT 1');
            return $rezultat[$cheie] = true;
        } catch (Throwable) {
            return $rezultat[$cheie] = false;
        }
    }

    /** O adresă la care se poate trimite: validă și nu una internă (`@local.invalid`, conturile fără adresă). */
    public static function adresaValida(string $email): bool
    {
        $email = strtolower(trim($email));
        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && !str_ends_with($email, '@local.invalid');
    }

    /** Adresa a cerut să nu mai primească emailurile acestui declanșator? */
    public static function oprit(PDO $db, string $declansator, string $email): bool
    {
        $stmt = $db->prepare('SELECT 1 FROM automatizari_opriri WHERE email_hash = :h AND declansator = :d LIMIT 1');
        $stmt->execute(['h' => NewsletterService::amprentaAdresa($email), 'd' => $declansator]);
        return (bool) $stmt->fetchColumn();
    }

    /** Câte adrese au oprit emailurile acestui declanșator (editorul). */
    public static function numarOpriri(PDO $db, string $declansator): int
    {
        if (!self::disponibil($db)) {
            return 0;
        }
        $stmt = $db->prepare('SELECT COUNT(*) FROM automatizari_opriri WHERE declansator = :d');
        $stmt->execute(['d' => $declansator]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Oprirea cerută din link: rândul în `automatizari_opriri` (o dată) și rulările acelui declanșator pentru adresa asta care
     * așteaptă (`activa`) ies acum (`oprit_de_destinatar`). Una aflată chiar acum în lucru iese la pasul ei de email
     * (destinatar()). Întoarce câte rulări au ieșit.
     */
    public static function opreste(PDO $db, string $declansator, string $amprenta, string $sursa): int
    {
        $db->prepare('INSERT IGNORE INTO automatizari_opriri (email_hash, declansator, sursa, created_at) VALUES (:h, :d, :s, :c)')
            ->execute(['h' => $amprenta, 'd' => $declansator, 's' => $sursa === 'unu_clic' ? 'unu_clic' : 'link', 'c' => Ceas::sql()]);
        $stmt = $db->prepare(
            "SELECT r.id, r.automatizare_id, r.pas_curent FROM automatizari_rulari r JOIN automatizari a ON a.id = r.automatizare_id
             WHERE a.declansator = :d AND r.stare = 'activa' AND SHA2(LOWER(r.email), 256) = :h"
        );
        $stmt->execute(['d' => $declansator, 'h' => $amprenta]);
        $iesite = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $upd = $db->prepare(
                "UPDATE automatizari_rulari SET stare = 'iesita', terminata_la = :acum, motiv_iesire = 'oprit_de_destinatar', revendicata_de = NULL
                 WHERE id = :id AND stare = 'activa'"
            );
            $upd->execute(['acum' => Ceas::sql(), 'id' => (int) $r['id']]);
            if ($upd->rowCount() === 1) {
                $iesite++;
                Rulari::jurnal($db, (int) $r['automatizare_id'], (int) $r['id'], $r['pas_curent'] !== null ? (string) $r['pas_curent'] : null,
                    'iesit', 'oprit_de_destinatar');
            }
        }
        return $iesite;
    }

    /**
     * Linkul „Nu mai vreau aceste emailuri” al unei adrese pentru un declanșator: fără adresă și fără id-ul vreunui rând (merge
     * și după ce automatizarea e ștearsă), semnat cu cheia newsletterului (mesajul are prefixul lui, „automatizare|o|”).
     */
    public static function urlOprire(string $declansator, string $email): string
    {
        return self::urlOprireDinAmprenta($declansator, NewsletterService::amprentaAdresa($email));
    }

    public static function urlOprireDinAmprenta(string $declansator, string $amprenta): string
    {
        return rtrim(NewsletterService::appBaseUrl(), '/') . '/automatizari/oprire/' . rawurlencode($declansator) . '/' . $amprenta . '/'
            . NewsletterService::semneaza('automatizare|o|' . $declansator . '|' . $amprenta);
    }

    /** Linkul de oprire e unul făcut de noi (declanșator de serviciu, amprentă, semnătură cu o cheie nouă)? */
    public static function verificaOprire(string $tip, string $amprenta, string $token): bool
    {
        if (!Catalog::areOprire($tip) || preg_match('/^[a-f0-9]{64}$/', $amprenta) !== 1
            || $token === '' || strlen($token) > 200) {
            return false;
        }
        return NewsletterService::semnaturaNoua('automatizare|o|' . $tip . '|' . $amprenta, $token);
    }

    /**
     * Cine primește un email de serviciu, chiar înainte de trimitere (și la intrare, fără ultimul pas): ['ok', destinatar] sau
     * ['iese', motiv]. În ordine: tabelul opririlor există, adresa e validă, adresa n-a oprit emailurile acestui declanșator,
     * contul (dacă rularea ține de unul) există și are aceeași adresă. Urmărirea: doar pentru un abonat activ al newsletterului
     * care n-a refuzat-o.
     *
     * @return array{0: string, 1: mixed}
     */
    public static function destinatar(PDO $db, array $automatizare, array $rulare): array
    {
        $email = strtolower(trim((string) ($rulare['email'] ?? '')));
        $declansator = (string) ($automatizare['declansator'] ?? '');
        // Emailul de serviciu după cumpărare (pista J) pleacă la adresa de facturare a comenzii: contul comenzii nu contează.
        $cont = Catalog::eServiciu($declansator) && ($rulare['utilizator_id'] ?? null) !== null ? (int) $rulare['utilizator_id'] : null;
        $motiv = self::verificaAdresa($db, $declansator, $email, $cont);
        if ($motiv !== null) {
            return ['iese', $motiv];
        }
        $abonat = Rulari::abonatActiv($db, $email);
        // Nivelul „basic” al urmăririi MailPoet (pista J) oprește urmărirea pentru toți, ca la campanii.
        $urmarit = $abonat !== null && !$abonat['fara_urmarire'] && !Trimitere::faraUrmarire($db, (int) $abonat['id']);
        return ['ok', ['id' => $abonat['id'] ?? 0, 'email' => $email, 'name' => (string) ($abonat['name'] ?? ''), 'urmarit' => $urmarit,
            'fara_urmarire' => !$urmarit]];
    }

    /** Motivul pentru care adresa nu primește emailurile declanșatorului, sau null (destinatar(), intrarea). */
    public static function verificaAdresa(PDO $db, string $declansator, string $email, ?int $utilizatorId): ?string
    {
        if (!self::disponibil($db)) {
            return 'lista_oprire_lipsa';
        }
        if (!self::adresaValida($email)) {
            return 'adresa_invalida';
        }
        if (self::oprit($db, $declansator, $email)) {
            return 'oprit_de_destinatar';
        }
        if ($utilizatorId !== null && $utilizatorId > 0) {
            return self::motivCont($db, $utilizatorId, $email, self::siAdresaContului($declansator));
        }
        return null;
    }

    /**
     * Rularea cere ca adresa contului să fie aceeași (altfel `cont_schimbat`)? Da la membri și la conturi (emailul pleacă la
     * adresa contului); nu la donații: emailul pleacă la adresa scrisă în donație, iar contul contează doar ca să nu scriem unui
     * cont șters.
     */
    private static function siAdresaContului(string $declansator): bool
    {
        return Catalog::pluginSursa($declansator) !== 'donatii';
    }

    /**
     * Agățarea `utilizator.sters` (Admin → Utilizatori și „Șterge contul”, în tranzacția ștergerii, înainte ca rândul să dispară):
     * rulările în curs (`activa`, și cele luate chiar acum de cron) ale fluxurilor de serviciu ale contului ies cu `cont_sters`:
     * cele legate de cont (`utilizator_id`) și, ca la donațiile contului (DonatiiController::donatiileContului), cele fără cont
     * cu adresa lui, doar dacă adresa e confirmată (o donație făcută fără cont, apoi un cont cu aceeași adresă, șters înainte de
     * mulțumire). Fără nicio automatizare de serviciu nu atinge nimic. Nu aruncă niciodată: ștergerea contului merge oricum.
     *
     * @param list<int|string> $iduri
     */
    public static function laUtilizatorSters(PDO $db, array $iduri, string $sursa = ''): void
    {
        try {
            if (!Flux::disponibil($db)) {
                return;
            }
            $servicii = array_keys(array_filter(Catalog::DECLANSATOARE, static fn (array $d): bool => ($d['public'] ?? '') === 'serviciu'));
            $in = implode(',', array_fill(0, count($servicii), '?'));
            $stmt = $db->prepare("SELECT id FROM automatizari WHERE declansator IN ({$in})");
            $stmt->execute($servicii);
            $automatizari = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if ($automatizari === []) {
                return;
            }
            $inA = implode(',', $automatizari);
            foreach ($iduri as $idUtilizator) {
                $idUtilizator = (int) $idUtilizator;
                if ($idUtilizator <= 0) {
                    continue;
                }
                $stmt = $db->prepare('SELECT email FROM users WHERE id = :id LIMIT 1');
                $stmt->execute(['id' => $idUtilizator]);
                $adresa = $stmt->fetchColumn();
                if ($adresa === false) {
                    continue;
                }
                $adresa = strtolower(trim((string) $adresa));
                $siAdresa = $adresa !== '' && ConfirmareEmail::confirmat($db, $idUtilizator);
                $rulari = $db->prepare(
                    "SELECT id, automatizare_id, pas_curent FROM automatizari_rulari
                     WHERE automatizare_id IN ({$inA}) AND stare IN ('activa', 'in_lucru')
                       AND (utilizator_id = :u" . ($siAdresa ? ' OR (utilizator_id IS NULL AND email = :e)' : '') . ')'
                );
                $rulari->execute($siAdresa ? ['u' => $idUtilizator, 'e' => $adresa] : ['u' => $idUtilizator]);
                $upd = $db->prepare(
                    "UPDATE automatizari_rulari SET stare = 'iesita', terminata_la = :acum, motiv_iesire = 'cont_sters', revendicata_de = NULL
                     WHERE id = :id AND stare IN ('activa', 'in_lucru')"
                );
                foreach ($rulari->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                    $upd->execute(['acum' => Ceas::sql(), 'id' => (int) $r['id']]);
                    if ($upd->rowCount() === 1) {
                        Rulari::jurnal($db, (int) $r['automatizare_id'], (int) $r['id'], $r['pas_curent'] !== null ? (string) $r['pas_curent'] : null,
                            'iesit', 'cont_sters');
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Automatizari: ieșirea rulărilor unui cont șters a eșuat (' . get_class($e) . ')');
        }
    }

    /** Contul nu mai există (`cont_sters`) sau are altă adresă (`cont_schimbat`, cu `$siAdresa`)? null = contul e bun. */
    private static function motivCont(PDO $db, int $utilizatorId, string $email, bool $siAdresa = true): ?string
    {
        $stmt = $db->prepare('SELECT email FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $utilizatorId]);
        $adresa = $stmt->fetchColumn();
        if ($adresa === false) {
            return 'cont_sters';
        }
        return !$siAdresa || strtolower(trim((string) $adresa)) === strtolower(trim($email)) ? null : 'cont_schimbat';
    }

    /**
     * Ieșirea unei rulări a unui declanșator nou, verificată înaintea fiecărui pas, pe datele de acum (null = merge mai
     * departe): pluginul sursei oprit de tot, contul șters sau schimbat, apoi motivul declanșatorului (a plătit, rambursată…).
     */
    public static function motivIesire(PDO $db, array $automatizare, array $rulare): ?string
    {
        $declansator = (string) ($automatizare['declansator'] ?? '');
        $plugin = Catalog::pluginSursa($declansator);
        if ($plugin !== null && !Plugins::vizibil($plugin)) {
            return 'plugin_oprit';
        }
        $context = (array) ($rulare['context'] ?? []);
        $utilizator = ($rulare['utilizator_id'] ?? null) !== null ? (int) $rulare['utilizator_id'] : 0;
        if ($utilizator > 0) {
            $motiv = self::motivCont($db, $utilizator, (string) $rulare['email'], self::siAdresaContului($declansator));
            if ($motiv !== null) {
                return $motiv;
            }
        }
        switch ($declansator) {
            case 'cotizatie_expira':
            case 'cotizatie_expirata':
                $stmt = $db->prepare('SELECT account_active_until FROM users WHERE id = :id LIMIT 1');
                $stmt->execute(['id' => $utilizator]);
                $pana = strtotime((string) ($stmt->fetchColumn() ?: ''));
                $laIntrare = strtotime((string) ($context['expira_la'] ?? ''));
                return $pana !== false && $laIntrare !== false && $pana > $laIntrare ? 'a_platit' : null;
            case 'cotizatie_platita':
                $stmt = $db->prepare('SELECT amount, refunded_cents FROM account_activations WHERE id = :id LIMIT 1');
                $stmt->execute(['id' => (int) ($context['activare_id'] ?? 0)]);
                $activare = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($activare) && (int) $activare['refunded_cents'] > 0
                    && (int) $activare['refunded_cents'] >= (int) round((float) $activare['amount'] * 100)) {
                    return 'rambursata';
                }
                return null;
            case 'donatie_noua':
                return self::stareDonatie($db, (int) ($context['donatie_id'] ?? 0)) === 'refunded' ? 'rambursata' : null;
            case 'donatie_oprita':
                // A donat din nou după ce a intrat în flux, sau abonamentul a pornit iar (markSubscriptionActive).
                $stmt = $db->prepare("SELECT 1 FROM donations WHERE LOWER(donor_email) = :e AND status = 'paid' AND paid_at >= :la LIMIT 1");
                $stmt->execute(['e' => strtolower(trim((string) $rulare['email'])), 'la' => (string) ($rulare['intrata_la'] ?? '')]);
                if ($stmt->fetchColumn()) {
                    return 'a_donat';
                }
                return self::abonamentOprit($db, (string) ($context['abonament'] ?? '')) ? null : 'reactivata';
            case 'donatie_esuata':
                if (in_array(self::stareDonatie($db, (int) ($context['donatie_id'] ?? 0)), ['paid', 'refunded'], true)) {
                    return 'a_platit';
                }
                return self::abonamentOprit($db, (string) ($context['abonament'] ?? '')) ? 'donatie_oprita' : null;
            case 'adresa_neconfirmata':
                $stmt = $db->prepare('SELECT email_confirmed_at FROM users WHERE id = :id LIMIT 1');
                $stmt->execute(['id' => $utilizator]);
                return ($stmt->fetchColumn() ?: null) !== null ? 'confirmat' : null;
            case 'fara_logare':
                $stmt = $db->prepare('SELECT last_login_at FROM users WHERE id = :id LIMIT 1');
                $stmt->execute(['id' => $utilizator]);
                $ultima = strtotime((string) ($stmt->fetchColumn() ?: ''));
                $laIntrare = strtotime((string) ($context['ultima_logare'] ?? ''));
                return $ultima !== false && $laIntrare !== false && $ultima > $laIntrare ? 's_a_logat' : null;
            case 'donator_inactiv':
                $stmt = $db->prepare("SELECT 1 FROM donations WHERE LOWER(donor_email) = :e AND status = 'paid' AND id > :id LIMIT 1");
                $stmt->execute(['e' => strtolower(trim((string) $rulare['email'])), 'id' => (int) ($context['donatie_id'] ?? 0)]);
                return $stmt->fetchColumn() ? 'a_donat' : null;
        }
        return null;
    }

    private static function stareDonatie(PDO $db, int $id): string
    {
        $stmt = $db->prepare('SELECT status FROM donations WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    /** Un rând al abonamentului are `cancelled_at` (donația lunară e oprită)? */
    public static function abonamentOprit(PDO $db, string $abonament): bool
    {
        if ($abonament === '') {
            return false;
        }
        $stmt = $db->prepare('SELECT 1 FROM donations WHERE stripe_subscription_id = :s AND cancelled_at IS NOT NULL LIMIT 1');
        $stmt->execute(['s' => $abonament]);
        return (bool) $stmt->fetchColumn();
    }

    /** Suma unei donații ca text: „50,00 lei” (sau „50,00 EUR”). */
    public static function textSuma(int $bani, string $moneda): string
    {
        $moneda = strtolower(trim($moneda));
        return number_format($bani / 100, 2, ',', '.') . ($moneda === '' || $moneda === 'ron' ? ' lei' : ' ' . strtoupper($moneda));
    }

    /** Linkul Stripe al facturii neplătite, păstrat doar dacă e https pe stripe.com (altfel gol). */
    public static function urlFacturaStripe(string $url): string
    {
        $url = trim($url);
        $parti = parse_url($url);
        if (!is_array($parti) || strtolower((string) ($parti['scheme'] ?? '')) !== 'https' || isset($parti['user']) || isset($parti['pass'])) {
            return '';
        }
        $gazda = strtolower((string) ($parti['host'] ?? ''));
        return $gazda === 'stripe.com' || str_ends_with($gazda, '.stripe.com') ? $url : '';
    }

    /** Textul „de ce primești acest email” din subsolul unui email de serviciu. */
    public static function deCe(string $declansator): string
    {
        $date = NewsletterService::dateSubsol();
        $marca = (string) $date['marca'];
        $site = (string) $date['site'] !== '' ? (string) $date['site'] : $marca;
        if (Catalog::emailServiciuPermis($declansator)) {
            return 'Primești acest email pentru că ai cumpărat de pe ' . $site . '.';
        }
        return match (Catalog::pluginSursa($declansator)) {
            'membri' => 'Primești acest email pentru că ai un cont de membru la ' . $marca . '.',
            'donatii' => 'Primești acest email pentru că ai donat pentru ' . $marca . '.',
            default => 'Primești acest email pentru că ți-ai făcut cont pe ' . $site . '.',
        };
    }

    /**
     * Valorile codurilor unei rulări, calculate la trimitere pe datele de acum (se adaugă în contextul emailului, fără să se
     * salveze): numele, iar pentru declanșatorii membrilor codul de membru, categoria, expirarea, zilele rămase, linkul
     * cotizației. Un cod fără valoare iese gol.
     *
     * @return array<string, string>
     */
    public static function valoriCoduri(PDO $db, array $automatizare, array $rulare): array
    {
        $declansator = (string) ($automatizare['declansator'] ?? '');
        $context = (array) ($rulare['context'] ?? []);
        $valori = [];
        $utilizator = null;
        $idUtilizator = ($rulare['utilizator_id'] ?? null) !== null ? (int) $rulare['utilizator_id'] : 0;
        try {
            if ($idUtilizator > 0) {
                $stmt = $db->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
                $stmt->execute(['id' => $idUtilizator]);
                $utilizator = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if (is_array($utilizator)) {
                $valori['nume'] = trim((string) ($utilizator['last_name'] ?? ''));
            } elseif (!isset($context['nume'])) {
                $abonat = Rulari::abonatActiv($db, (string) ($rulare['email'] ?? ''));
                $parti = preg_split('/\s+/u', trim((string) ($abonat['name'] ?? ''))) ?: [];
                $valori['nume'] = count($parti) > 1 ? implode(' ', array_slice($parti, 1)) : '';
            }
            if (Catalog::pluginSursa($declansator) === 'membri' && is_array($utilizator)) {
                $valori['cod_membru'] = trim((string) ($utilizator['member_code'] ?? ''));
                $valori['categoria'] = self::numeCategorie($db, $utilizator);
                $pana = strtotime((string) ($utilizator['account_active_until'] ?? ''));
                if ($pana !== false) {
                    $valori['data_expirarii'] = date('d.m.Y', $pana);
                    $valori['zile_ramase'] = (string) max(0, (int) ceil(($pana - Ceas::acum()->getTimestamp()) / 86400));
                }
                $valori['link_cotizatie'] = AppUrl::absolut('/contul-meu?section=activare');
            }
            if (Catalog::pluginSursa($declansator) === 'donatii') {
                $stmt = $db->prepare('SELECT amount_cents, currency, designation FROM donations WHERE id = :id LIMIT 1');
                $stmt->execute(['id' => (int) ($context['donatie_id'] ?? 0)]);
                $donatie = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($donatie)) {
                    $valori['suma_donatiei'] = self::textSuma((int) $donatie['amount_cents'], (string) ($donatie['currency'] ?? 'ron'));
                    $valori['destinatia'] = trim((string) ($donatie['designation'] ?? ''));
                }
                $valori['link_doneaza'] = AppUrl::absolut('/');
                $valori['link_donatii_cont'] = AppUrl::absolut('/contul-meu?section=donations');
                $factura = self::urlFacturaStripe((string) ($context['url_factura'] ?? ''));
                $valori['link_plata_lunii'] = $factura !== '' ? $factura : $valori['link_donatii_cont'];
            }
            if ($declansator === 'adresa_neconfirmata') {
                // Pagina de intrare: cu adresa și parola, omul își cere acolo un link nou (niciun token în email).
                $valori['link_confirmare'] = AppUrl::absolut('/login');
            }
        } catch (Throwable) {
            // Un cod fără valoare iese gol; emailul pleacă oricum.
        }
        return $valori;
    }

    /** Categoria de membru: a contului, altfel a ultimei cereri (ca ProfessionAccounts::accountState). */
    public static function idCategorie(PDO $db, int $idUtilizator, ?int $dinCont): ?int
    {
        if ($dinCont !== null && $dinCont > 0) {
            return $dinCont;
        }
        $stmt = $db->prepare('SELECT profession_id FROM account_verifications WHERE user_id = :u ORDER BY id DESC LIMIT 1');
        $stmt->execute(['u' => $idUtilizator]);
        $id = (int) ($stmt->fetchColumn() ?: 0);
        return $id > 0 ? $id : null;
    }

    private static function numeCategorie(PDO $db, array $utilizator): string
    {
        $id = self::idCategorie($db, (int) $utilizator['id'], isset($utilizator['profession_id']) ? (int) $utilizator['profession_id'] : null);
        if ($id !== null) {
            $stmt = $db->prepare('SELECT name FROM professions WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $nume = trim((string) ($stmt->fetchColumn() ?: ''));
            if ($nume !== '') {
                return $nume;
            }
        }
        $stmt = $db->prepare('SELECT profession_name FROM account_verifications WHERE user_id = :u ORDER BY id DESC LIMIT 1');
        $stmt->execute(['u' => (int) $utilizator['id']]);
        return trim((string) ($stmt->fetchColumn() ?: ''));
    }

    /** Valorile de exemplu ale codurilor (emailul de test și previzualizarea din editor). @return array<string, mixed> */
    public static function exemple(): array
    {
        return ['prenume' => 'Ana', 'nume' => 'Popescu', 'numar_comanda' => '100001', 'total_comanda' => 149.9,
            'cod_reducere' => ['cod' => 'EXEMPLU10', 'valoare_text' => '10%', 'expira_text' => date('d.m.Y', time() + 14 * 86400),
                'expira' => date('Y-m-d 23:59:59', time() + 14 * 86400)],
            'cod_membru' => 'M-0042', 'categoria' => 'Membru titular', 'data_expirarii' => date('d.m.Y', time() + 14 * 86400), 'zile_ramase' => '14',
            'link_cotizatie' => AppUrl::absolut('/contul-meu?section=activare'), 'suma_donatiei' => '50,00 lei',
            'destinatia' => 'Unde e nevoie mai mult', 'link_doneaza' => AppUrl::absolut('/'),
            'link_donatii_cont' => AppUrl::absolut('/contul-meu?section=donations'),
            'link_plata_lunii' => AppUrl::absolut('/contul-meu?section=donations'), 'link_confirmare' => AppUrl::absolut('/login')];
    }
}

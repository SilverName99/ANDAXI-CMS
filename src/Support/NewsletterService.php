<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use RuntimeException;
use Throwable;

final class NewsletterService
{
    private const UNSUBSCRIBE_FOOTER_START = '<!-- newsletter-unsubscribe-footer:start -->';
    private const UNSUBSCRIBE_FOOTER_END = '<!-- newsletter-unsubscribe-footer:end -->';

    /**
     * Locul unui bloc „Produse” ales pentru fiecare abonat („Recomandate”, „Produsele din ultima comandă”, „Produsele din
     * coș”): la trimitere, emailul se randează o dată, cu acest semn, iar produseAbonat() îl înlocuiește pentru fiecare
     * destinatar. Semnul e un comentariu HTML cu setările blocului (base64url din JSON; într-o coloană și `_latime`, lățimea
     * coloanei); nu ajunge niciodată într-un email trimis.
     */
    private const SEMN_PRODUSE_ABONAT = 'nl-produse-abonat:';

    /**
     * Locul unui bloc „Countdown” care numără până la expirarea codului unic al abonatului (modul `cod`, doar în emailurile
     * automatizărilor): ca la produse, semnul cu blocul, înlocuit la trimitere de numaratoareAbonat() cu imaginea semnată pentru
     * sfârșitul acelui abonat.
     */
    private const SEMN_NUMARATOARE_COD = 'nl-numaratoare-cod:';

    /** Randarea de acum lasă semnul de mai sus în locul blocurilor „pe abonat” (doar trimiterea campaniei și testul ei). */
    private static bool $cuSemnePeAbonat = false;

    /**
     * Lățimea (px) în care stă blocul randat acum: 680 (emailul) sau a coloanei unei secțiuni. Din ea iese lățimea scrisă
     * în eticheta unei poze „outlook” (30 nov 2026: Outlook pe Windows nu înțelege lățimea în procente).
     */
    private static int $latimeCadru = 680;

    /** Sfârșitul tabelului de 680 px pentru Outlook (emailurile cu blocuri „outlook”); subsolul automat intră înaintea lui. */
    private const MSO_SFARSIT = '<!--[if mso]></td></tr></table><![endif]-->';

    /** @var list<string> articolele de blog spre care emailul randat acum are deja un link (blocul „Articole blog” nu le repetă) */
    private static array $articoleInEmail = [];

    /** Blocul „Articole blog” alege doar dintre articolele publicate până la acest moment (începutul trimiterii campaniei); null = acum. */
    private static ?string $articolePanaLa = null;

    /** @var array<string, mixed>|null datele subsolului (setările firmei), citite o dată pe proces; uitaDateSubsol() le golește */
    private static ?array $dateSubsol = null;

    /** De câte ori se încearcă, cel mult, o adresă care a fost respinsă. */
    public const MAX_INCERCARI = 3;

    /**
     * După atâtea respingeri la rând, serverul de email are o problemă (parolă
     * schimbată, limită atinsă), nu adresele: campania se oprește și așteaptă
     * un om, în loc să marcheze toată lista drept „eșuată”.
     */
    public const ESECURI_LA_RAND_PAUZA = 5;

    /**
     * Campaniile importate din MailPoet (`sursa` = `mailpoet`, pista E) sunt arhiva emailurilor trimise: se văd (statisticile, „vezi în
     * browser”), dar nu se editează, nu se trimit, nu se testează și nu se duplică (HTML-ul lor are legăturile MailPoet ale cozii lor).
     */
    public const MESAJ_ARHIVA_MAILPOET = 'Newsletterul e din arhiva importată din MailPoet: se poate doar vedea (nu se editează, nu se trimite și nu se duplică).';

    /** Stările unei campanii, cu numele arătat în admin. */
    public const STARI = [
        'draft' => 'Ciornă',
        'scheduled' => 'Programat',
        'sending' => 'Se trimite',
        'paused' => 'Oprit',
        'sent' => 'Trimis',
    ];

    public static function ensureSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS newsletter_lists (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(190) NOT NULL UNIQUE,
                    description VARCHAR(255) DEFAULT NULL,
                    is_default TINYINT(1) NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )'
            );
        } catch (Throwable) {
        }

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS newsletter_subscribers (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    email VARCHAR(190) NOT NULL UNIQUE,
                    name VARCHAR(190) DEFAULT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT "active",
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                )'
            );
        } catch (Throwable) {
        }

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS newsletter_list_subscribers (
                    list_id INT UNSIGNED NOT NULL,
                    subscriber_id INT UNSIGNED NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (list_id, subscriber_id)
                )'
            );
        } catch (Throwable) {
        }

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS newsletter_campaigns (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(190) NOT NULL,
                    template_type VARCHAR(20) NOT NULL DEFAULT "newsletter",
                    template_ref VARCHAR(190) DEFAULT NULL,
                    subscriber_list_id INT UNSIGNED DEFAULT NULL,
                    subject VARCHAR(255) NOT NULL,
                    blocks_json LONGTEXT DEFAULT NULL,
                    html_content LONGTEXT NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT "draft",
                    scheduled_at DATETIME DEFAULT NULL,
                    sent_at DATETIME DEFAULT NULL,
                    total_recipients INT NOT NULL DEFAULT 0,
                    total_sent INT NOT NULL DEFAULT 0,
                    total_failed INT NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                )'
            );
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE newsletter_campaigns ADD COLUMN blocks_json LONGTEXT DEFAULT NULL AFTER subject');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE newsletter_campaigns ADD COLUMN subscriber_list_ids TEXT DEFAULT NULL AFTER subscriber_list_id');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE newsletter_campaigns ADD COLUMN total_opens INT UNSIGNED DEFAULT 0');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE newsletter_campaigns ADD COLUMN total_clicks INT UNSIGNED DEFAULT 0');
        } catch (Throwable) {
        }

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS newsletter_campaign_clicks (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    campaign_id INT UNSIGNED NOT NULL,
                    subscriber_id INT UNSIGNED DEFAULT NULL,
                    email VARCHAR(190) NOT NULL,
                    url VARCHAR(2048) NOT NULL,
                    clicked_at DATETIME NOT NULL,
                    ip VARCHAR(64) DEFAULT NULL,
                    INDEX idx_campaign_id (campaign_id)
                )'
            );
        } catch (Throwable) {
        }

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS newsletter_campaign_opens (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    campaign_id INT UNSIGNED NOT NULL,
                    send_id INT UNSIGNED DEFAULT NULL,
                    opened_at DATETIME NOT NULL,
                    ip VARCHAR(64) DEFAULT NULL,
                    INDEX idx_campaign_id (campaign_id)
                )'
            );
        } catch (Throwable) {
        }

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS newsletter_campaign_sends (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    campaign_id INT UNSIGNED NOT NULL,
                    subscriber_id INT UNSIGNED DEFAULT NULL,
                    email VARCHAR(190) NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT "sent",
                    error_message TEXT DEFAULT NULL,
                    sent_at DATETIME DEFAULT NULL,
                    opened_at DATETIME DEFAULT NULL,
                    open_count INT UNSIGNED DEFAULT 0,
                    clicked_at DATETIME DEFAULT NULL,
                    click_count INT UNSIGNED DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_campaign_subscriber (campaign_id, subscriber_id)
                )'
            );
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE newsletter_campaign_sends ADD COLUMN opened_at DATETIME DEFAULT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE newsletter_campaign_sends ADD COLUMN open_count INT UNSIGNED DEFAULT 0');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE newsletter_campaign_sends ADD COLUMN clicked_at DATETIME DEFAULT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE newsletter_campaign_sends ADD COLUMN click_count INT UNSIGNED DEFAULT 0');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE orders ADD COLUMN nl_campaign_id INT UNSIGNED DEFAULT NULL');
        } catch (Throwable) {
        }
        try {
            $db->exec('ALTER TABLE orders ADD INDEX idx_nl_campaign_id (nl_campaign_id)');
        } catch (Throwable) {
        }

        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS newsletter_optin_forms (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(190) NOT NULL,
                    slug VARCHAR(190) NOT NULL UNIQUE,
                    list_id INT UNSIGNED NOT NULL,
                    button_label VARCHAR(120) NOT NULL DEFAULT "Ma abonez",
                    success_message VARCHAR(255) NOT NULL DEFAULT "Te-ai abonat cu succes.",
                    fields_json LONGTEXT NOT NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                )'
            );
        } catch (Throwable) {
        }

        try {
            $db->exec(
                'INSERT INTO newsletter_lists (name, description, is_default)
                 SELECT "Toți abonații", "Listă implicită", 1
                 WHERE NOT EXISTS (SELECT 1 FROM newsletter_lists WHERE is_default = 1)'
            );
        } catch (Throwable) {
        }
    }

    public static function defaultListId(PDO $db): int
    {
        if (!$db->inTransaction()) {
            self::ensureSchema($db);
        }
        $id = (int) $db->query('SELECT id FROM newsletter_lists WHERE is_default = 1 ORDER BY id ASC LIMIT 1')->fetchColumn();
        if ($id > 0) {
            return $id;
        }

        $stmt = $db->prepare('INSERT INTO newsletter_lists (name, description, is_default) VALUES (:name, :description, 1)');
        $stmt->execute([
            'name' => 'Toți abonații',
            'description' => 'Listă implicită',
        ]);
        return (int) $db->lastInsertId();
    }

    /**
     * Adaugă adresa în listă (și în lista implicită).
     *
     * @param bool $reactiveaza Doar când omul se abonează SINGUR (formularul
     *   opt-in de pe site). Un import, adăugarea din admin sau importul din
     *   WordPress nu au voie să-l reaboneze pe cine s-a dezabonat: retragerea
     *   consimțământului rămâne în picioare până o schimbă chiar persoana.
     *   Înainte, orice import punea „active” peste „unsubscribed”.
     */
    public static function subscribeToList(PDO $db, int $listId, string $email, string $name = '', bool $reactiveaza = false): int
    {
        if (!$db->inTransaction()) {
            self::ensureSchema($db);
        }
        $email = strtolower(trim($email));
        $name = trim($name);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Email invalid.');
        }

        // Lista „nu trimite”: o adresă ștearsă la cererea omului nu revine prin
        // import sau adăugare din admin (doar el, prin dubla confirmare).
        if (!$reactiveaza && self::esteSuprimat($db, $email)) {
            throw new AdresaSuprimata('Adresa ' . $email . ' e pe lista „nu trimite”.');
        }

        if ($listId <= 0) {
            $listId = self::defaultListId($db);
        }

        $subscriberId = 0;
        $find = $db->prepare('SELECT id FROM newsletter_subscribers WHERE email = :email LIMIT 1');
        $find->execute(['email' => $email]);
        $existingId = (int) ($find->fetchColumn() ?: 0);
        if ($existingId > 0) {
            $subscriberId = $existingId;
            // Un nume gol (importurile fără coloană de nume) nu șterge numele
            // știut deja.
            $update = $db->prepare(
                'UPDATE newsletter_subscribers
                 SET name = CASE WHEN :name_gol = 1 THEN name ELSE :name END'
                 . ($reactiveaza ? ', status = "active"' : '') . '
                 WHERE id = :id'
            );
            $update->execute([
                'name_gol' => $name === '' ? 1 : 0,
                'name' => $name,
                'id' => $subscriberId,
            ]);
        } else {
            $insert = $db->prepare(
                'INSERT INTO newsletter_subscribers (email, name, status)
                 VALUES (:email, :name, "active")'
            );
            $insert->execute([
                'email' => $email,
                'name' => $name,
            ]);
            $subscriberId = (int) $db->lastInsertId();
        }

        $defaultListId = self::defaultListId($db);
        $link = $db->prepare(
            'INSERT IGNORE INTO newsletter_list_subscribers (list_id, subscriber_id)
             VALUES (:list_id, :subscriber_id)'
        );
        $link->execute([
            'list_id' => $defaultListId,
            'subscriber_id' => $subscriberId,
        ]);
        if ($listId !== $defaultListId) {
            $link->execute([
                'list_id' => $listId,
                'subscriber_id' => $subscriberId,
            ]);
        }

        return $subscriberId;
    }

    /** Adresa există și s-a dezabonat (singură sau din admin). */
    public static function esteDezabonat(PDO $db, string $email): bool
    {
        $stmt = $db->prepare('SELECT status FROM newsletter_subscribers WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => strtolower(trim($email))]);
        return (string) ($stmt->fetchColumn() ?: '') === 'unsubscribed';
    }

    /** Cât e valabil linkul de confirmare (și cât stă o cerere neconfirmată). */
    public const ZILE_CONFIRMARE = 30;

    /**
     * Amprenta unei adrese pentru lista „nu trimite” și pentru limite: SHA-256
     * al adresei normalizate (fără spații, litere mici). Ajunge pentru căutare;
     * adresa însăși nu se mai păstrează.
     */
    public static function amprentaAdresa(string $email): string
    {
        return hash('sha256', strtolower(trim($email)));
    }

    public static function esteSuprimat(PDO $db, string $email): bool
    {
        try {
            $stmt = $db->prepare('SELECT 1 FROM newsletter_suprimate WHERE email_hash = :h LIMIT 1');
            $stmt->execute(['h' => self::amprentaAdresa($email)]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    /** Pune adresa pe lista „nu trimite” (doar amprenta). */
    public static function suprima(PDO $db, string $email, string $motiv = 'stergere_admin'): void
    {
        $db->prepare('INSERT IGNORE INTO newsletter_suprimate (email_hash, motiv) VALUES (:h, :m)')
            ->execute(['h' => self::amprentaAdresa($email), 'm' => substr($motiv, 0, 40)]);
    }

    /**
     * Câte emailuri de confirmare a abonării pleacă pe oră, cel mult, pe tot
     * site-ul. Emailurile „linkul tău de dezabonare” NU intră aici: altfel
     * cineva cu câteva IP-uri ar umple plafonul și un abonat real n-ar mai
     * putea primi linkul de dezabonare (problemă GDPR). Pe ele le limitează
     * „unul pe abonat la 24 de ore”.
     */
    public const LIMITA_GLOBALA_ORA = 300;

    /** Câte cereri pe oră se primesc de la aceeași adresă IP (IPv4) sau rețea /64 (IPv6). */
    public const LIMITA_IP_ORA = 20;

    /**
     * Cheia după care se numără limita pe IP: adresa IPv4 ca atare, iar la IPv6
     * prefixul /64 (un singur client primește de obicei o rețea /64 întreagă,
     * deci altfel ar avea miliarde de „IP-uri”).
     */
    public static function cheieIp(string $ip): string
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $binar = inet_pton($ip);
            if ($binar !== false) {
                $prefix = inet_ntop(substr($binar, 0, 8) . str_repeat("\0", 8));
                return $prefix !== false ? $prefix . '/64' : $ip;
            }
        }
        return substr($ip, 0, 64);
    }

    /**
     * Rezervă dreptul de a trimite un email declanșat din pagina publică
     * (confirmarea abonării, linkul de dezabonare). Numărarea și înregistrarea
     * se fac sub același lacăt (GET_LOCK), deci zeci de cereri în paralel nu mai
     * pot trece toate de limite înainte să fie scrise. Înainte, limitele se
     * numărau întâi și cererea se scria abia la final: 40 de cereri simultane
     * pentru aceeași adresă au trimis 17 emailuri.
     *
     * Limite: pe IP (IpClient::adresa(), adică adresa conexiunii fără un proxy de încredere; IPv6 pe /64) LIMITA_IP_ORA pe oră; pe adresă:
     * la abonare un email la 5 minute și 3 pe zi, la linkul de dezabonare unul
     * pe zi; doar la abonare, și LIMITA_GLOBALA_ORA pe oră pe tot site-ul.
     *
     * @return string ok | limita_adresa | limita_ip | limita_globala | ocupat
     */
    private static int $ultimaRezervare = 0;

    /** Emailul n-a plecat: rezervarea nu consumă limita, omul poate reîncerca. */
    private static function anuleazaRezervarea(PDO $db): void
    {
        if (self::$ultimaRezervare > 0) {
            $db->prepare('DELETE FROM newsletter_cereri_confirmare WHERE id = :id')->execute(['id' => self::$ultimaRezervare]);
            self::$ultimaRezervare = 0;
        }
    }

    private static function rezervaTrimitere(PDO $db, string $tip, string $amprenta, string $ip): string
    {
        $ip = $ip !== '' ? self::cheieIp($ip) : '';
        $lacat = 'nl_optin_' . substr(sha1((string) ($db->query('SELECT DATABASE()')->fetchColumn() ?: '')), 0, 16);
        try {
            $ia = $db->prepare('SELECT GET_LOCK(:n, 5)');
            $ia->execute(['n' => $lacat]);
            if ((int) $ia->fetchColumn() !== 1) {
                return 'ocupat';
            }
        } catch (Throwable) {
            return 'ocupat';
        }
        try {
            if ($ip !== '') {
                $peIp = $db->prepare('SELECT COUNT(*) FROM newsletter_cereri_confirmare WHERE ip = :ip AND created_at > NOW() - INTERVAL 1 HOUR');
                $peIp->execute(['ip' => $ip]);
                if ((int) $peIp->fetchColumn() >= self::LIMITA_IP_ORA) {
                    return 'limita_ip';
                }
            }
            $peAdresa = $db->prepare(
                'SELECT COUNT(*) AS pe_zi, COALESCE(SUM(created_at > NOW() - INTERVAL 5 MINUTE), 0) AS recent
                 FROM newsletter_cereri_confirmare
                 WHERE email_hash = :h AND tip = :tip AND created_at > NOW() - INTERVAL 1 DAY'
            );
            $peAdresa->execute(['h' => $amprenta, 'tip' => $tip]);
            $limite = $peAdresa->fetch() ?: [];
            $maxPeZi = $tip === 'abonare' ? 3 : 1;
            if ((int) ($limite['recent'] ?? 0) > 0 || (int) ($limite['pe_zi'] ?? 0) >= $maxPeZi) {
                return 'limita_adresa';
            }
            $global = $tip === 'abonare'
                ? (int) $db->query('SELECT COUNT(*) FROM newsletter_cereri_confirmare WHERE tip = "abonare" AND created_at > NOW() - INTERVAL 1 HOUR')->fetchColumn()
                : 0;
            if ($global >= self::LIMITA_GLOBALA_ORA) {
                // Se vede în admin (Liste abonați, Statistici): poate fi un atac.
                Settings::save($db, ['newsletter_limita_globala_atinsa' => date('Y-m-d H:i:s')]);
                return 'limita_globala';
            }
            $db->prepare('INSERT INTO newsletter_cereri_confirmare (email_hash, ip, tip, created_at) VALUES (:h, :ip, :tip, NOW())')
                ->execute(['h' => $amprenta, 'ip' => $ip !== '' ? $ip : null, 'tip' => $tip]);
            self::$ultimaRezervare = (int) $db->lastInsertId();
            return 'ok';
        } finally {
            try {
                $db->prepare('SELECT RELEASE_LOCK(:n)')->execute(['n' => $lacat]);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Cererea de abonare din formularul public (dubla confirmare).
     *
     * Nu abonează pe nimeni direct: o adresă nouă devine „pending”, una
     * dezabonată rămâne dezabonată (cu pending_at), iar omul primește un email
     * cu linkul de confirmare. Doar clicul lui din email (și butonul de pe
     * pagină) îl face abonat activ. Un abonat activ nu se atinge.
     *
     * `$ip` trebuie să fie IpClient::adresa(): adresa conexiunii cât nu e declarat un
     * proxy de încredere (pe Hostinger/LiteSpeed e deja IP-ul real al clientului);
     * X-Forwarded-For se poate falsifica.
     *
     * Starea pe listă (migrarea newsletter/0077): lista cerută devine `subscribed` (și când rândul ei era `unsubscribed`: o cerere nouă a
     * omului însuși), iar lista internă rămâne legată ca înainte (INSERT IGNORE). Un abonat activ care primește o listă nouă: evenimentul
     * `abonare.confirmata` pentru ea (abonareConfirmata()).
     *
     * `$extra` (pista E, un site mutat de pe MailPoet): `sursa` (`api` din formularele Divi, `woocommerce_checkout` din checkout,
     * `wordpress_user` la un cont nou; scrisă la un abonat nou), `prenume`, `nume`; `liste` (alte liste cerute deodată, ca bifa din
     * checkout). Pe un site cu `wp-compat.json` → `mailpoet` se mai scrie IP-ul cererii ca dovadă a abonării (`subscribed_ip`, la un abonat
     * nou), iar emailul de confirmare e cel importat din MailPoet (emailConfirmareMailPoet()), cu linkul în forma MailPoet.
     *
     * @param array{sursa?: string, prenume?: string, nume?: string, liste?: list<int>} $extra
     * @return array{stare: string, email: string} stare: trimis | deja_activ | limita_adresa | limita_ip | limita_globala | ocupat
     */
    public static function cerereAbonare(PDO $db, int $listId, string $email, string $name, string $ip, array $settings, array $extra = []): array
    {
        self::ensureSchema($db);
        $email = strtolower(trim($email));
        $name = trim($name);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Adresa de email este invalidă.');
        }
        $ip = substr(trim($ip), 0, 64);

        $rand = $db->prepare('SELECT id, status FROM newsletter_subscribers WHERE email = :email LIMIT 1');
        $rand->execute(['email' => $email]);
        $existent = $rand->fetch();
        if ($listId <= 0) {
            $listId = self::defaultListId($db);
        }
        $liste = array_values(array_unique(array_filter(array_merge([$listId], array_map('intval', (array) ($extra['liste'] ?? []))), static fn (int $x): bool => $x > 0)));
        // Pe un site mutat de pe MailPoet, lista internă „Toți abonații” nu primește pe nimeni (E-LEG-02): fiecare abonare e pe lista ei,
        // cu acordul ei (MailPoet nu are o listă a tuturor).
        $faraImplicita = WpCompat::mailpoet();
        if ($faraImplicita) {
            $implicitaMp = self::defaultListId($db);
            $liste = array_values(array_filter($liste, static fn (int $x): bool => $x !== $implicitaMp));
        }
        /** Leagă abonatul de listele cerute; întoarce listele care nu erau `subscribed` înainte. @return list<int> */
        $leaga = function (int $id) use ($db, $liste, $faraImplicita): array {
            if (!$faraImplicita) {
                $db->prepare('INSERT IGNORE INTO newsletter_list_subscribers (list_id, subscriber_id) VALUES (:l, :s)')
                    ->execute(['l' => self::defaultListId($db), 's' => $id]);
            }
            $stare = $db->prepare('SELECT status FROM newsletter_list_subscribers WHERE list_id = :l AND subscriber_id = :s');
            $leg = $db->prepare("INSERT INTO newsletter_list_subscribers (list_id, subscriber_id, status, updated_at) VALUES (:l, :s, 'subscribed', NOW())
                ON DUPLICATE KEY UPDATE updated_at = IF(status <> 'subscribed', NOW(), updated_at), status = 'subscribed'");
            $noi = [];
            foreach ($liste as $l) {
                $stare->execute(['l' => $l, 's' => $id]);
                $inainte = $stare->fetchColumn();
                if ($inainte !== 'subscribed') {
                    $leg->execute(['l' => $l, 's' => $id]);
                    $noi[] = $l;
                }
            }
            return $noi;
        };
        /** Un abonat deja activ: doar listele cerute, fără email de confirmare. */
        $dejaActiv = function (int $id) use ($db, $leaga, $liste, $extra): void {
            // Deja abonat (și deci confirmat): doar listele din formular; o listă nouă e o abonare nouă (evenimentul ei). Pe un site mutat
            // de pe MailPoet pleacă și emailul „Abonat nou la <listele cerute>”, și pentru listele la care era deja abonat (ca
            // API::subscribeToLists al lui MailPoet, care îl trimite cu listele cerute; fără nicio listă MailPoet cerută, niciunul).
            foreach ($leaga($id) as $l) {
                self::abonareConfirmata($db, $id, $l, (string) ($extra['sursa'] ?? 'formular'));
            }
            if (WpCompat::mailpoet()) {
                $implicita = self::defaultListId($db);
                $cerute = array_values(array_filter($liste, static fn (int $l): bool => $l !== $implicita));
                if ($cerute !== []) {
                    self::notificareAbonatNou($db, $id, $cerute);
                }
            }
        };
        if (is_array($existent) && (string) $existent['status'] === 'active') {
            $dejaActiv((int) $existent['id']);
            return ['stare' => 'deja_activ', 'email' => $email];
        }

        $rezervare = self::rezervaTrimitere($db, 'abonare', self::amprentaAdresa($email), $ip);
        if ($rezervare !== 'ok') {
            return ['stare' => $rezervare, 'email' => $email];
        }

        $acum = date('Y-m-d H:i:s');
        $mailpoet = WpCompat::mailpoet();
        $prenume = mb_substr(trim((string) ($extra['prenume'] ?? '')), 0, 255);
        $numeFamilie = mb_substr(trim((string) ($extra['nume'] ?? '')), 0, 255);
        $rand->execute(['email' => $email]);
        $existent = $rand->fetch();
        if (!is_array($existent)) {
            try {
                $db->prepare('INSERT INTO newsletter_subscribers (email, name, status, pending_at) VALUES (:e, :n, "pending", :p)')
                    ->execute(['e' => $email, 'n' => $name, 'p' => $acum]);
                $id = (int) $db->lastInsertId();
                if ($mailpoet && $id > 0) {
                    // Dovada abonării (ca MailPoet: IP-ul și sursa cererii, numele pe părți), doar pe un site mutat de pe MailPoet.
                    $db->prepare('UPDATE newsletter_subscribers SET subscribed_ip = :ip, source = :src, first_name = :p, last_name = :n WHERE id = :id')
                        ->execute(['ip' => $ip !== '' ? mb_substr($ip, 0, 45) : null, 'src' => mb_substr((string) ($extra['sursa'] ?? 'api'), 0, 30),
                            'p' => $prenume, 'n' => $numeFamilie, 'id' => $id]);
                }
            } catch (Throwable) {
                // Rândul a apărut între timp (altă cerere pentru aceeași adresă).
                $rand->execute(['email' => $email]);
                $id = (int) (($rand->fetch() ?: [])['id'] ?? 0);
            }
        } else {
            $id = (int) $existent['id'];
            if ((string) $existent['status'] === 'active') {
                $dejaActiv($id);
                return ['stare' => 'deja_activ', 'email' => $email];
            }
            // „pending” rămâne „pending”; „unsubscribed” (și „inactive”, „bounced”) rămâne cum e până la clic.
            $db->prepare('UPDATE newsletter_subscribers SET pending_at = :p, name = CASE WHEN :gol = 1 THEN name ELSE :n END WHERE id = :id')
                ->execute(['p' => $acum, 'gol' => $name === '' ? 1 : 0, 'n' => $name, 'id' => $id]);
        }
        if ($id <= 0) {
            throw new RuntimeException('Nu am putut înregistra cererea de abonare.');
        }
        $leaga($id);

        $mesaj = $mailpoet ? self::emailConfirmareMailPoet($db, $id, $email, (int) strtotime($acum), $liste) : null;
        if ($mesaj === null) {
            $url = self::urlConfirmare($id, $email, (int) strtotime($acum));
            $numeMagazin = Brand::numeExpeditor($settings);
            $mesaj = ['subiect' => 'Confirmă abonarea la newsletterul ' . $numeMagazin,
                'html' => self::renderHtmlFromBlocks(NewsletterSabloane::emailConfirmare($url, $numeMagazin), 'Confirmă abonarea la newsletterul ' . $numeMagazin, false)];
        }
        try {
            OrderMailer::sendCustom($email, $mesaj['subiect'], $mesaj['html'], $settings, $db, [
                'email_type' => 'newsletter_confirmare',
                'source' => 'newsletter_optin',
                'meta' => ['subscriber_id' => $id],
            ]);
        } catch (Throwable $exception) {
            self::anuleazaRezervarea($db);
            throw $exception instanceof RuntimeException ? $exception : new RuntimeException($exception->getMessage());
        }
        // Bugetul comun al trimiterilor (doar cu rândul lui, pe un site mutat): confirmarea pleacă oricum, dar se numără.
        RitmTrimitere::consuma($db);
        return ['stare' => 'trimis', 'email' => $email];
    }

    /**
     * Emailul de confirmare importat din MailPoet (setarea `mailpoet_email_confirmare`: subiectul, HTML-ul și textul randate de exportator,
     * cu codurile scurte la locul lor), cu linkul de confirmare în forma MailPoet (`action=confirm`, jetonul CMS-ului legat de momentul
     * cererii, valabil ZILE_CONFIRMARE zile) în locul lui `[activation_link]`, numele listelor cerute în locul lui `[lists_to_confirm]` și
     * celelalte coduri scurte (MailPoetCompat\Shortcoduri). Null fără șablon (atunci pleacă emailul de confirmare al CMS-ului).
     *
     * @param list<int> $liste
     * @return array{subiect: string, html: string}|null
     */
    public static function emailConfirmareMailPoet(PDO $db, int $id, string $email, int $moment, array $liste): ?array
    {
        $q = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
        $q->execute(['k' => 'mailpoet_email_confirmare']);
        $sablon = json_decode((string) ($q->fetchColumn() ?: ''), true);
        if (!is_array($sablon) || !is_string($sablon['html'] ?? null) || trim((string) $sablon['html']) === '' || !is_string($sablon['subiect'] ?? null)) {
            return null;
        }
        $abonat = MailPoetCompat\Abonati::dupaId($db, $id) ?? ['id' => $id, 'email' => $email];
        $jeton = MailPoetCompat\Jetoane::ax1Confirmare($id, $email, $moment);
        if ($jeton === '') {
            return null;
        }
        $url = MailPoetCompat\Url::abonare($db, 'confirm', $abonat, $jeton, null, true, ['t' => $moment]);
        // `[lists_to_confirm]`: fiecare listă pe care abonatul are un rând, oricare ar fi starea lui, nu doar cele ale cererii (ca
        // ConfirmationEmailMailer al lui MailPoet, cu SubscriberEntity::getSegments); `$liste` rămâne pentru un apel fără rânduri.
        $nume = self::numeleListelor($db, array_values(array_unique(array_merge(self::listeleAbonatului($db, $id), $liste))));
        $ctx = ['abonat' => $abonat, 'jeton' => MailPoetCompat\Jetoane::ax1($id, $email)];
        // Adresa și numele listelor intră escapate (MailPoet le pune așa cum sunt; în HTML înseamnă același lucru).
        $e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_HTML401, 'UTF-8');
        if (($sablon['mod'] ?? '') === 'simplu') {
            // Modul simplu, ca ConfirmationEmailMailer::getMailBody: nl2br pe corpul din setări, numele listelor în <strong>, apoi
            // `[activation_link]…[/activation_link]` ca legătură cu target="_blank" și spațiile strânse (Helpers::replaceLinkTags);
            // `[lists_to_confirm]` din subiect rămâne cum e.
            $html = str_replace('[lists_to_confirm]', '<strong>' . $e(implode(', ', $nume)) . '</strong>', nl2br((string) $sablon['html']));
            $html = (string) preg_replace('/\s+/', ' ', str_replace(['[activation_link]', '[/activation_link]'], ['<a target="_blank" href="' . $e($url) . '">', '</a>'], $html));
            $subiectBrut = (string) $sablon['subiect'];
        } else {
            $html = str_replace(['http://[activation_link]', 'https://[activation_link]', '[activation_link]'], $e($url), (string) $sablon['html']);
            $html = str_replace('[lists_to_confirm]', $e(implode(', ', $nume)), $html);
            $subiectBrut = str_replace('[lists_to_confirm]', implode(', ', $nume), (string) $sablon['subiect']);
        }
        $subiect = MailPoetCompat\Shortcoduri::inlocuieste($db, $subiectBrut, $ctx + ['text' => true]);
        // `[newsletter:subject]` din corp: subiectul emailului de confirmare (MailPoet: subiectul newsletterului de confirmare).
        return [
            'subiect' => $subiect,
            'html' => MailPoetCompat\Shortcoduri::inlocuieste($db, $html, $ctx + ['campanie' => ['subject' => $subiect]]),
        ];
    }

    /**
     * Linkurile vechi de dezabonare (semnate doar cu cheia veche, ghicibilă):
     * butonul de pe pagină cere serverului să trimită, pe adresa abonatului,
     * un link nou (cheia secretă). Doar cine are acces la inbox se poate apoi
     * dezabona.
     *
     * Rezultat: „gata” (trimis, sau nimic de trimis: abonat inexistent, deja
     * dezabonat ori link primit deja azi; răspuns identic, ca pagina să nu spună
     * cine e abonat), „limita_ip”, „ocupat” sau „eroare” (emailul chiar n-a
     * plecat; pagina o spune, ca nimeni să nu aștepte degeaba un email).
     * Limite: un email pe abonat la 24 de ore și limita pe IP; plafonul global
     * nu se aplică (n-are voie să blocheze o dezabonare).
     */
    public static function trimiteLinkDezabonare(PDO $db, string $token, string $ip, array $settings): string
    {
        $parsed = self::parseUnsubscribeToken($token);
        if (!is_array($parsed) || empty($parsed['vechi'])) {
            return 'gata';
        }
        self::ensureSchema($db);
        $rand = $db->prepare('SELECT id, email, status FROM newsletter_subscribers WHERE id = :id AND email = :email LIMIT 1');
        $rand->execute(['id' => (int) $parsed['id'], 'email' => (string) $parsed['email']]);
        $abonat = $rand->fetch();
        if (!is_array($abonat) || (string) $abonat['status'] === 'unsubscribed') {
            return 'gata';
        }
        $rezervare = self::rezervaTrimitere($db, 'dezabonare', hash('sha256', 'dez|' . (int) $abonat['id']), trim($ip));
        if ($rezervare === 'limita_adresa') {
            return 'gata';
        }
        if ($rezervare !== 'ok') {
            return $rezervare;
        }
        $numeMagazin = Brand::numeExpeditor($settings);
        $subiect = 'Linkul tău de dezabonare de la newsletterul ' . $numeMagazin;
        $html = self::renderHtmlFromBlocks(
            NewsletterSabloane::emailLinkDezabonare(self::unsubscribeUrlForSubscriber($abonat), $numeMagazin),
            $subiect,
            false
        );
        try {
            OrderMailer::sendCustom((string) $abonat['email'], $subiect, $html, $settings, $db, [
                'email_type' => 'newsletter_link_dezabonare',
                'source' => 'newsletter_unsubscribe',
                'meta' => ['subscriber_id' => (int) $abonat['id']],
            ]);
        } catch (Throwable) {
            // Eroarea rămâne și în istoricul trimiterilor. Omul poate reîncerca.
            self::anuleazaRezervarea($db);
            return 'eroare';
        }
        RitmTrimitere::consuma($db);
        return 'gata';
    }

    /** Linkul de confirmare, semnat cu cheia nouă (niciodată cu cea veche). */
    public static function urlConfirmare(int $subscriberId, string $email, int $moment): string
    {
        $plata = self::base64UrlEncode('c|' . $subscriberId . '|' . strtolower(trim($email)) . '|' . $moment);
        $token = $plata . '.' . self::base64UrlEncode(hash_hmac('sha256', $plata, self::cheieSemnare(), true));
        return self::appBaseUrl() . '/newsletter/confirmare/' . rawurlencode($token);
    }

    /**
     * Verifică linkul de confirmare, fără să schimbe nimic.
     *
     * @return array{ok: bool, motiv: string, email: string, id: int} motiv: invalid | expirat | deja_activ
     */
    public static function verificaConfirmare(PDO $db, string $token): array
    {
        $nu = fn(string $motiv, string $email = '') => ['ok' => false, 'motiv' => $motiv, 'email' => $email, 'id' => 0];
        $token = trim($token);
        if (!str_contains($token, '.')) {
            return $nu('invalid');
        }
        [$plata, $semnatura] = explode('.', $token, 2);
        $potrivire = false;
        foreach (self::cheiNoi() as $cheie) {
            if (hash_equals(self::base64UrlEncode(hash_hmac('sha256', $plata, $cheie, true)), $semnatura)) {
                $potrivire = true;
                break;
            }
        }
        $brut = $potrivire ? self::base64UrlDecode($plata) : null;
        $parti = $brut !== null ? explode('|', $brut) : [];
        if (count($parti) !== 4 || $parti[0] !== 'c') {
            return $nu('invalid');
        }
        $id = (int) $parti[1];
        $email = strtolower(trim($parti[2]));
        $moment = (int) $parti[3];
        if ($moment < time() - self::ZILE_CONFIRMARE * 86400) {
            return $nu('expirat', $email);
        }
        self::ensureSchema($db);
        $stmt = $db->prepare('SELECT status, pending_at FROM newsletter_subscribers WHERE id = :id AND email = :email LIMIT 1');
        $stmt->execute(['id' => $id, 'email' => $email]);
        $rand = $stmt->fetch();
        if (!is_array($rand)) {
            return $nu('expirat', $email);
        }
        if ((string) $rand['status'] === 'active') {
            return ['ok' => false, 'motiv' => 'deja_activ', 'email' => $email, 'id' => $id];
        }
        if (empty($rand['pending_at'])) {
            return $nu('expirat', $email);
        }
        return ['ok' => true, 'motiv' => '', 'email' => $email, 'id' => $id];
    }

    /**
     * Clicul pe „Confirm abonarea”: abonatul devine activ, cu ora confirmării,
     * iar adresa iese de pe lista „nu trimite” (consimțământ nou, al lui).
     */
    public static function confirmaAbonare(PDO $db, string $token): array
    {
        $rezultat = self::verificaConfirmare($db, $token);
        if (!$rezultat['ok']) {
            return $rezultat;
        }
        // Cum arăta adresa înainte de clic: după confirmare și DELETE-ul de mai jos starea veche, o confirmare mai veche și
        // lista „nu trimite” nu se mai văd. Le primesc agățările (automatizările: „Doar adresele abonate prima dată”).
        $inainte = self::abonareInainteDeConfirmare($db, (int) $rezultat['id'], (string) $rezultat['email']);
        $confirmat = self::confirmaAbonat($db, (int) $rezultat['id'], ['pending', 'unsubscribed', 'inactive', 'bounced'], IpClient::adresa(), 'newsletter', true);
        $db->prepare('DELETE FROM newsletter_suprimate WHERE email_hash = :h')
            ->execute(['h' => self::amprentaAdresa($rezultat['email'])]);
        // Abonarea tocmai a devenit activă: punctul pentru automatizări („Abonat nou confirmat”); fără agățări, nimic.
        if ($confirmat) {
            Hooks::ruleaza('newsletter.abonare_confirmata', $db, (int) $rezultat['id'], (string) $rezultat['email'], $inainte);
        }
        return $rezultat;
    }

    /**
     * Rândul abonatului chiar înaintea confirmării: `status` („pending” la o adresă nouă, „unsubscribed” la cine s-a
     * dezabonat), `confirmed_at` (o confirmare mai veche, altfel gol) și `suprimat` (adresa e pe lista „nu trimite”: un
     * abonat șters).
     *
     * @return array{status: string, confirmed_at: string, suprimat: bool}
     */
    private static function abonareInainteDeConfirmare(PDO $db, int $id, string $email): array
    {
        $stmt = $db->prepare('SELECT status, confirmed_at FROM newsletter_subscribers WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $rand = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['status' => (string) (is_array($rand) ? ($rand['status'] ?? '') : ''),
            'confirmed_at' => (string) (is_array($rand) ? ($rand['confirmed_at'] ?? '') : ''),
            'suprimat' => self::esteSuprimat($db, $email)];
    }

    /**
     * Momentul confirmării unei abonări (dubla confirmare: linkul CMS-ului, linkul în forma MailPoet; pista E), un singur loc: abonatul
     * cu una din `$stari` devine `active`, cu `confirmed_at` și `last_subscribed_at` acum și cererea închisă (`pending_at` NULL); pe un
     * site mutat de pe MailPoet se scrie și IP-ul clicului (`confirmed_ip`, dovada acordului) și pleacă, dacă e pornit
     * (`mailpoet_notificare_abonat_nou`), emailul „Abonat nou la …” către administrator (`mailpoet_notificare_adresa`; fără adresă,
     * nimic, ca MailPoet). Apoi, pentru fiecare listă a abonatului care e
     * `subscribed`, evenimentul `abonare.confirmata` (abonareConfirmata()). `$cuPending`: doar o cerere deschisă (`pending_at` setat).
     * Întoarce true dacă abonatul s-a schimbat (altfel nimic, niciun eveniment).
     *
     * @param list<string> $stari
     */
    public static function confirmaAbonat(PDO $db, int $id, array $stari, string $ip, string $sursa, bool $cuPending = false): bool
    {
        $stari = array_values(array_intersect($stari, ['pending', 'unsubscribed', 'inactive', 'bounced']));
        if ($id <= 0 || $stari === []) {
            return false;
        }
        $mailpoet = WpCompat::mailpoet();
        if ($mailpoet) {
            // Rândul de dinaintea confirmării, pentru agățările lui `abonare.confirmata` (automatizările: „Doar adresele abonate prima
            // dată”; stareInainteConfirmare). Doar pe un site mutat de pe MailPoet, unde automatizările ascultă acest punct.
            $inainte = $db->prepare('SELECT status, confirmed_at, email FROM newsletter_subscribers WHERE id = ?');
            $inainte->execute([$id]);
            $r = $inainte->fetch(PDO::FETCH_ASSOC);
            self::$stariInainte[$id] = is_array($r) ? ['status' => (string) $r['status'], 'confirmed_at' => (string) ($r['confirmed_at'] ?? ''),
                'suprimat' => self::esteSuprimat($db, (string) $r['email'])] : null;
        }
        $q = $db->prepare('UPDATE newsletter_subscribers SET status = "active", confirmed_at = NOW(), last_subscribed_at = NOW(), pending_at = NULL'
            . ($mailpoet ? ', confirmed_ip = ?' : '') . ' WHERE id = ? AND status IN (' . implode(',', array_fill(0, count($stari), '?')) . ')'
            . ($cuPending ? ' AND pending_at IS NOT NULL' : ''));
        $q->execute(array_merge($mailpoet ? [$ip !== '' ? mb_substr($ip, 0, 45) : null] : [], [$id], $stari));
        if ($q->rowCount() === 0) {
            return false;
        }
        $liste = $db->prepare("SELECT ls.list_id FROM newsletter_list_subscribers ls INNER JOIN newsletter_lists l ON l.id = ls.list_id
            WHERE ls.subscriber_id = ? AND ls.status = 'subscribed' AND l.is_default = 0 ORDER BY ls.list_id");
        $liste->execute([$id]);
        $idListe = array_map('intval', $liste->fetchAll(PDO::FETCH_COLUMN));
        if ($mailpoet) {
            // Ca Pages::confirm al lui MailPoet: emailul „Abonat nou la …” numește fiecare listă pe care abonatul are un rând, oricare ar fi
            // starea rândului (SubscriberEntity::getSegments).
            self::notificareAbonatNou($db, $id, self::listeleAbonatului($db, $id));
        }
        foreach ($idListe as $l) {
            self::abonareConfirmata($db, $id, $l, $sursa);
        }
        // Starea de dinainte contează doar pentru evenimentele acestei confirmări.
        unset(self::$stariInainte[$id]);
        return true;
    }

    /**
     * Listele pe care abonatul are un rând (oricare ar fi starea lui), fără lista internă a CMS-ului, în ordinea în care le-a primit
     * (ca SubscriberEntity::getSegments al lui MailPoet). @return list<int>
     */
    public static function listeleAbonatului(PDO $db, int $id): array
    {
        $q = $db->prepare('SELECT ls.list_id FROM newsletter_list_subscribers ls INNER JOIN newsletter_lists l ON l.id = ls.list_id
            WHERE ls.subscriber_id = ? AND l.is_default = 0 ORDER BY ls.created_at, ls.list_id');
        $q->execute([$id]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @var array<int, array{status: string, confirmed_at: string, suprimat: bool}|null> rândul abonaților chiar înaintea confirmării lor */
    private static array $stariInainte = [];

    /**
     * Rândul abonatului chiar înaintea confirmării lui (confirmaAbonat, pe un site mutat de pe MailPoet), cât rulează evenimentele
     * `abonare.confirmata` ale ei: `{status, confirmed_at, suprimat}`, ca `$inainte` al lui `newsletter.abonare_confirmata`; null în
     * afara lor (de pildă o listă nouă a unui abonat deja activ).
     *
     * @return array{status: string, confirmed_at: string, suprimat: bool}|null
     */
    public static function stareInainteConfirmare(int $abonatId): ?array
    {
        return self::$stariInainte[$abonatId] ?? null;
    }

    /** Punctul de legătură al confirmării (App\Support\Hooks): o abonare confirmată pe o listă. */
    public const PUNCT_ABONARE_CONFIRMATA = 'abonare.confirmata';

    /**
     * Evenimentul „abonare confirmată pe lista L” (pista E; îl ascultă automatizările, pista J, prin config/hooks.php, punctul
     * `abonare.confirmata`, cu argumentele `$db`, id-ul abonatului, id-ul listei CMS și sursa: `newsletter`, `mailpoet`, `formular`, `api`,
     * `manage`, `cont`, `woocommerce_checkout`). Se cheamă doar când abonatul e activ și lista tocmai a devenit `subscribed` pentru el, sau
     * când abonatul tocmai a devenit activ (pentru fiecare listă `subscribed`), ca `mailpoet_segment_subscribed`. O agățare care aruncă nu
     * oprește abonarea (rândul din jurnal, fără date personale).
     */
    public static function abonareConfirmata(PDO $db, int $abonatId, int $listaId, string $sursa): void
    {
        if ($abonatId <= 0 || $listaId <= 0) {
            return;
        }
        try {
            Hooks::ruleaza(self::PUNCT_ABONARE_CONFIRMATA, $db, $abonatId, $listaId, $sursa);
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: newsletter: o agățare a lui abonare.confirmata a aruncat ' . get_class($e) . ' (abonatul ' . $abonatId . ', lista ' . $listaId . ')');
        }
    }

    /**
     * Câte perechi (abonat, listă) se anunță pe oră pe tot site-ul înainte ca emailurile „Abonat nou” să se oprească (SEC-E-01): un
     * email anunță cel puțin o pereche, deci pleacă cel mult atâtea emailuri pe oră.
     */
    public const LIMITA_NOTIFICARI_ORA = 60;

    /**
     * Emailul „Abonat nou la <liste>” către administrator (ca MailPoet, NewSubscriberNotificationMailer): la o confirmare și la listele
     * noi alese în formularul de administrare (MailPoetCompat\Abonati::actualizeaza), doar cu setarea `mailpoet_notificare_abonat_nou`
     * pornită și adresa ei (`mailpoet_notificare_adresa`). Nu oprește confirmarea sau salvarea dacă nu pleacă.
     *
     * Limitele (SEC-E-01; oricine poate retrimite formularul de abonare cu adresa unui abonat activ): cel mult un email pe abonat și listă
     * în 24 de ore (o listă anunțată de curând nu se mai anunță); niciun email nou după ce în ultima oră s-au anunțat
     * LIMITA_NOTIFICARI_ORA perechi (abonat, listă) pe tot site-ul (un email cu k liste numără k perechi, deci pleacă cel mult atâtea
     * emailuri pe oră); și doar cu un jeton din bugetul comun al trimiterilor (RitmTrimitere::ia: ritmul nu coboară niciodată sub zero
     * pentru el; fără jeton, emailul nu pleacă). Evidența: `newsletter_cereri_confirmare`, felul `notificare`, un rând pe pereche
     * anunțată, cu amprenta perechii în locul amprentei adresei; se curăță după 2 zile, ca restul jurnalului.
     *
     * @param list<int> $liste listele CMS (numele lor în subiect și în text)
     */
    public static function notificareAbonatNou(PDO $db, int $id, array $liste): void
    {
        try {
            $setari = Settings::all($db);
            if (!in_array((string) ($setari['mailpoet_notificare_abonat_nou'] ?? ''), ['1', 'true'], true)) {
                return;
            }
            // Adresa din setările MailPoet (scrisă de import); fără ea nimic, ca MailPoet (NewSubscriberNotificationMailer::isDisabled).
            $catre = trim((string) ($setari['mailpoet_notificare_adresa'] ?? ''));
            if ($catre === '' || !filter_var($catre, FILTER_VALIDATE_EMAIL)) {
                return;
            }
            $amprenta = static fn (int $l): string => hash('sha256', 'notificare|' . $id . '|' . $l);
            $recent = $db->prepare("SELECT 1 FROM newsletter_cereri_confirmare WHERE tip = 'notificare' AND email_hash = ? AND created_at > NOW() - INTERVAL 1 DAY LIMIT 1");
            $deAnuntat = [];
            foreach (array_values(array_unique(array_filter(array_map('intval', $liste), static fn (int $l): bool => $l > 0))) as $l) {
                $recent->execute([$amprenta($l)]);
                if ($recent->fetchColumn() === false) {
                    $deAnuntat[] = $l;
                }
            }
            if ($deAnuntat === []) {
                return;
            }
            $peOra = (int) $db->query("SELECT COUNT(*) FROM newsletter_cereri_confirmare WHERE tip = 'notificare' AND created_at > NOW() - INTERVAL 1 HOUR")->fetchColumn();
            if ($peOra >= self::LIMITA_NOTIFICARI_ORA || !RitmTrimitere::ia($db)) {
                return;
            }
            $q = $db->prepare('SELECT email FROM newsletter_subscribers WHERE id = ?');
            $q->execute([$id]);
            $email = (string) ($q->fetchColumn() ?: '');
            $nume = self::numeleListelor($db, $deAnuntat);
            $e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_HTML401, 'UTF-8');
            $html = '<p>Salutare,</p><p>Abonatul ' . $e($email) . ' s-a abonat la lista ta ' . $e(implode(', ', $nume)) . '!</p><p>Noroc,</p>';
            $nota = $db->prepare("INSERT INTO newsletter_cereri_confirmare (email_hash, ip, tip, created_at) VALUES (?, NULL, 'notificare', NOW())");
            foreach ($deAnuntat as $l) {
                $nota->execute([$amprenta($l)]);
            }
            OrderMailer::sendCustom($catre, sprintf(MailPoetCompat\Texte::ABONAT_NOU, implode(', ', $nume)), $html, $setari, $db, [
                'email_type' => 'newsletter_abonat_nou', 'source' => 'newsletter_optin', 'meta' => ['subscriber_id' => $id]]);
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: newsletter: emailul „Abonat nou” n-a plecat (' . get_class($e) . ')');
        }
    }

    /** Numele listelor date, în ordinea lor (fără lista internă a CMS-ului). @param list<int> $liste @return list<string> */
    private static function numeleListelor(PDO $db, array $liste): array
    {
        $liste = array_values(array_unique(array_filter(array_map('intval', $liste), static fn (int $l): bool => $l > 0)));
        if ($liste === []) {
            return [];
        }
        $q = $db->prepare('SELECT id, name FROM newsletter_lists WHERE is_default = 0 AND id IN (' . implode(',', array_fill(0, count($liste), '?')) . ')');
        $q->execute($liste);
        $dupaId = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_values(array_map('strval', array_filter(array_map(static fn (int $l): ?string => $dupaId[$l] ?? null, $liste), 'is_string')));
    }

    /**
     * Curățenie (din cron): cererile neconfirmate în ZILE_CONFIRMARE zile.
     * Adresele noi neconfirmate se șterg de tot (n-au dat niciun acord); la un
     * dezabonat se șterge doar cererea. Jurnalul limitelor se păstrează 2 zile.
     */
    public static function curataCereriExpirate(PDO $db): int
    {
        $prag = date('Y-m-d H:i:s', time() - self::ZILE_CONFIRMARE * 86400);
        // Câte zile stă un abonat neconfirmat (setarea site-ului `newsletter_sterge_neconfirmati_zile`; implicit ZILE_CONFIRMARE, ca
        // înainte). 0 = niciodată (ca MailPoet fără setarea lui de ștergere): nimeni nu se șterge, doar cererile vechi ale celor care nu
        // sunt „pending” se închid.
        $q = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
        $q->execute(['k' => 'newsletter_sterge_neconfirmati_zile']);
        $setare = $q->fetchColumn();
        $zile = is_string($setare) && preg_match('/^\d{1,4}$/D', trim($setare)) === 1 ? (int) trim($setare) : self::ZILE_CONFIRMARE;
        $sterse = 0;
        if ($zile > 0) {
            $pragSterse = date('Y-m-d H:i:s', time() - $zile * 86400);
            // Pe un site mutat de pe MailPoet, ca SubscribersRepository::removeOldUnconfirmed: un neconfirmat cu cont (wp_user_id) sau
            // client al magazinului (is_woocommerce_user) nu se șterge niciodată (abonații făcuți de conturi și de comenzi).
            $faraConturi = WpCompat::mailpoet() ? ' AND s.wp_user_id IS NULL AND s.is_woocommerce_user = 0' : '';
            $db->prepare(
                'DELETE ls FROM newsletter_list_subscribers ls
                 INNER JOIN newsletter_subscribers s ON s.id = ls.subscriber_id
                 WHERE s.status = "pending" AND (s.pending_at IS NULL OR s.pending_at < :p)' . $faraConturi
            )->execute(['p' => $pragSterse]);
            $q = $db->prepare('DELETE s FROM newsletter_subscribers s WHERE s.status = "pending" AND (s.pending_at IS NULL OR s.pending_at < :p)' . $faraConturi);
            $q->execute(['p' => $pragSterse]);
            $sterse = $q->rowCount();
        }
        $db->prepare('UPDATE newsletter_subscribers SET pending_at = NULL WHERE status <> "pending" AND pending_at < :p')
            ->execute(['p' => $prag]);
        $db->exec('DELETE FROM newsletter_cereri_confirmare WHERE created_at < NOW() - INTERVAL 2 DAY');
        // Jetoanele vechi MailPoet de 6 caractere, după perioada lor de grație (doar pe un site mutat, cu setarea ei).
        MailPoetCompat\Jetoane::curataJetoaneVechi($db);
        return $sterse;
    }

    /**
     * @param bool $cuFooterDezabonare Emailurile tranzacționale (confirmare de
     *   comandă, expediere) nu sunt newsletter: nu primesc subsol de
     *   dezabonare. Fără el, subsolul ar afișa „Email de test", pentru că nu
     *   există un link de dezabonare real.
     * @param string|null $articolePanaLa Blocul „Articole blog” alege doar dintre articolele publicate până atunci
     *   (începutul trimiterii campaniei, newsletter_campaigns.sent_at): toate loturile unei campanii, și „Vezi” din Emailuri
     *   trimise, arată aceleași articole. Null (builderul, previzualizarea, automatizările): cele publicate până acum.
     */
    public static function renderHtmlFromBlocks(
        array $blocks,
        string $subject,
        bool $cuFooterDezabonare = true,
        bool $semnePeAbonat = false,
        ?string $articolePanaLa = null
    ): string {
        $normalized = self::normalizeBlocks($blocks);
        $parts = [];
        $inainte = self::$cuSemnePeAbonat;
        $articoleInainte = self::$articoleInEmail;
        $panaLaInainte = self::$articolePanaLa;
        self::$cuSemnePeAbonat = $semnePeAbonat;
        self::$articolePanaLa = $articolePanaLa;
        // Blocul „Articole blog” nu repetă un articol spre care emailul are deja un link (de exemplu cel recomandat sus).
        $cuArticole = self::areTip($normalized, 'articole');
        self::$articoleInEmail = $cuArticole
            ? ArticoleEmail::sluguriDinText((string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (string) parse_url(self::appBaseUrl(), PHP_URL_HOST))
            : [];
        try {
            foreach ($normalized as $block) {
                $parts[] = self::wrapDeviceHide($block, self::renderBlock($block));
            }
        } finally {
            self::$cuSemnePeAbonat = $inainte;
            self::$articoleInEmail = $articoleInainte;
            self::$articolePanaLa = $panaLaInainte;
        }
        // Un email cu blocuri „outlook” (șabloanele și blocurile noi, din 30 nov 2026) stă în Outlook pe Windows într-un tabel
        // de 680 px (Outlook nu înțelege max-width); un comentariu condiționat, deci ceilalți clienți nu-l văd. Emailurile
        // de dinainte (fără niciun bloc „outlook”) ies octet cu octet ca înainte.
        $outlook = self::areOutlook($normalized);
        $subjectSafe = self::esc($subject);

        // Mobile-first defaults (work even when the client strips <head> media queries,
        // e.g. Gmail Android with non-Google accounts). Desktop chrome is added via a
        // min-width media query, which desktop clients honor reliably.
        $html = '<!doctype html><html lang="ro"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
            . 'body,table,td,a{-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;}'
            . 'body{margin:0!important;padding:0!important;width:100%!important;}'
            . 'table,td{border-collapse:collapse;mso-table-lspace:0pt;mso-table-rspace:0pt;}'
            . '@media only screen and (min-width:601px){'
            . '.nl-body{padding:24px 0!important;}'
            . '.nl-card{border:1px solid #e5e7eb!important;border-radius:12px!important;overflow:hidden!important;}'
            . '}'
            . '@media only screen and (max-width:640px){'
            . '.nl-text-desktop{display:none!important;}'
            . '.nl-text-mobile{display:block!important;}'
            . '}'
            . '@media only screen and (max-width:600px){.nl-hide-mobile{display:none!important;max-height:0!important;overflow:hidden!important;mso-hide:all;}}'
            // Cardurile blocului „Articole blog” (2–3 pe rând, ArticoleEmail) pe telefon: cât ecranul, nu cât o coloană de 200–300 px.
            // Doar în emailurile cu un astfel de bloc (din 30 nov 2026), deci celelalte ies octet cu octet ca înainte.
            . ($cuArticole ? '@media only screen and (max-width:600px){.nl-art-col{max-width:100%!important;}.nl-art-col img{max-width:100%!important;}}' : '')
            . '@media only screen and (min-width:601px) and (max-width:900px){.nl-hide-tablet{display:none!important;max-height:0!important;overflow:hidden!important;}}'
            . '@media only screen and (min-width:901px){.nl-hide-desktop{display:none!important;max-height:0!important;overflow:hidden!important;}}'
            . '</style><title>'
            . $subjectSafe
            . '</title></head>'
            . '<body class="nl-body" style="margin:0;padding:0;Margin:0;background:#f4f6f8;font-family:Arial,sans-serif;color:#1f2937;">'
            . ($outlook ? '<!--[if mso]><table role="presentation" align="center" width="680" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->' : '')
            . '<div class="nl-card" style="max-width:680px;margin:0 auto;background:#ffffff;">'
            . implode('', $parts)
            . '</div>'
            . ($outlook ? self::MSO_SFARSIT : '')
            . '</body></html>';

        return $cuFooterDezabonare ? self::withNewsletterFooter($html) : $html;
    }

    /**
     * Scoate subsolul de dezabonare dintr-un email deja salvat. Folosit pentru
     * șabloanele de comandă salvate înainte de separarea de mai sus.
     */
    public static function faraFooterDezabonare(string $html): string
    {
        $pattern = '/'
            . preg_quote(self::UNSUBSCRIBE_FOOTER_START, '/')
            . '.*?'
            . preg_quote(self::UNSUBSCRIBE_FOOTER_END, '/')
            . '/si';
        return preg_replace($pattern, '', $html) ?? $html;
    }

    public static function withNewsletterFooter(string $htmlContent, ?string $unsubscribeUrl = null, bool $isTest = false): string
    {
        $html = trim($htmlContent);
        if ($html === '') {
            return $html;
        }

        $pattern = '/'
            . preg_quote(self::UNSUBSCRIBE_FOOTER_START, '/')
            . '.*?'
            . preg_quote(self::UNSUBSCRIBE_FOOTER_END, '/')
            . '/si';
        $html = preg_replace($pattern, '', $html) ?? $html;
        $footer = self::buildUnsubscribeFooterHtml($unsubscribeUrl, $isTest);

        $closingBodyPos = strripos($html, '</body>');
        if ($closingBodyPos !== false) {
            // Un email cu tabelul pentru Outlook (blocuri „outlook”): subsolul stă în tabel, la aceeași lățime ca emailul.
            if (str_ends_with(substr($html, 0, $closingBodyPos), self::MSO_SFARSIT)) {
                $closingBodyPos -= strlen(self::MSO_SFARSIT);
            }
            return substr($html, 0, $closingBodyPos) . $footer . substr($html, $closingBodyPos);
        }

        return $html . $footer;
    }

    /**
     * Subsolul unui email de serviciu al automatizărilor (App\Support\Automatizari\Servicii: membri, donații, conturi; trimis
     * și celor care nu sunt abonați la newsletter), cu aceleași marcaje și aceleași date ale firmei ca subsolul newsletterului:
     * de ce primește omul emailul și butonul „Nu mai trimite” (linkul de oprire a acestui fel de email, nu dezabonarea). La
     * test (sau fără link), textul de test. Metodă nouă: newsletterul nu o folosește.
     */
    public static function withServiceFooter(string $htmlContent, string $deCe, ?string $urlOprire, bool $isTest = false, string $eticheta = ''): string
    {
        $html = trim($htmlContent);
        if ($html === '') {
            return $html;
        }
        $pattern = '/' . preg_quote(self::UNSUBSCRIBE_FOOTER_START, '/') . '.*?' . preg_quote(self::UNSUBSCRIBE_FOOTER_END, '/') . '/si';
        $html = preg_replace($pattern, '', $html) ?? $html;
        $date = self::dateSubsol();
        $firma = '<b style="color:#334155;">' . self::esc((string) $date['firma']) . '</b>';
        foreach (['adresa', 'regcom', 'cui'] as $cheie) {
            if ((string) $date[$cheie] !== '') {
                $firma .= ' &middot; ' . self::esc(($cheie === 'regcom' ? 'Reg. Com. ' : ($cheie === 'cui' ? 'CUI ' : '')) . (string) $date[$cheie]);
            }
        }
        $confidentialitate = (string) $date['confidentialitate'] !== ''
            ? '<p style="margin:10px 0 0;"><a href="' . self::esc((string) $date['confidentialitate']) . '" style="color:#64748b;text-decoration:underline;">'
                . 'Politica de confidențialitate</a></p>'
            : '';
        $subsol = self::UNSUBSCRIBE_FOOTER_START
            . '<div style="max-width:680px;margin:16px auto 0;padding:14px 16px;text-align:center;color:#64748b;font-size:12px;line-height:1.55;">'
            . '<p style="margin:0 0 6px;">' . $firma . '</p>'
            . '<p style="margin:0 0 8px;">' . self::esc($deCe) . '</p>';
        $url = trim((string) $urlOprire);
        if ($isTest || $url === '' || $url === '#') {
            $subsol .= '<p style="margin:0;">Email de test – linkul de oprire este inactiv.</p>';
        } else {
            $subsol .= '<p style="margin:0 0 8px;">' . self::esc('Nu mai vrei emailuri despre „' . $eticheta . '”?') . '</p>'
                . '<a href="' . self::esc($url) . '" style="display:inline-block;padding:8px 14px;border:1px solid #cbd5e1;border-radius:999px;background:#ffffff;color:#334155;font-weight:600;text-decoration:none;">'
                . self::esc('Nu mai trimite') . '</a>';
        }
        $subsol .= $confidentialitate . '</div>' . self::UNSUBSCRIBE_FOOTER_END;
        $poz = strripos($html, '</body>');
        return $poz !== false ? substr($html, 0, $poz) . $subsol . substr($html, $poz) : $html . $subsol;
    }

    /**
     * Dezabonează după linkul semnat. Un link semnat DOAR cu cheia veche
     * (ghicibilă) nu dezabonează direct: întoarce `confirmare` = true, iar
     * pagina îi cere omului să apese „Confirm dezabonarea” (formular cu un
     * token nou, semnat cu cheia nouă). Altfel oricine ar fi putut dezabona
     * toată lista cu id-uri la rând.
     */
    public static function unsubscribeByToken(PDO $db, string $token): array
    {
        $parsed = self::parseUnsubscribeToken($token);
        if (!is_array($parsed)) {
            return ['ok' => false, 'email' => ''];
        }
        // Cheia veche: niciodată dezabonare directă, și același răspuns fie că
        // abonatul există, fie că nu (verificarea existenței vine abia după).
        if (!empty($parsed['vechi'])) {
            return ['ok' => false, 'confirmare' => true, 'email' => ''];
        }

        $subscriberId = (int) ($parsed['id'] ?? 0);
        $email = strtolower(trim((string) ($parsed['email'] ?? '')));
        if ($subscriberId <= 0 || $email === '') {
            return ['ok' => false, 'email' => ''];
        }

        self::ensureSchema($db);
        $find = $db->prepare(
            'SELECT id
             FROM newsletter_subscribers
             WHERE id = :id AND email = :email
             LIMIT 1'
        );
        $find->execute([
            'id' => $subscriberId,
            'email' => $email,
        ]);
        $exists = (int) ($find->fetchColumn() ?: 0);
        if ($exists <= 0) {
            return ['ok' => false, 'email' => ''];
        }

        if (WpCompat::mailpoet()) {
            // Un site mutat de pe MailPoet: dezabonarea lui MailPoet (fiecare listă `unsubscribed`, afară de utilizatorii WordPress și
            // lista internă; rândul din `newsletter_dezabonari`), ca pe adresele vechi.
            $abonat = MailPoetCompat\Abonati::dupaId($db, $subscriberId);
            if ($abonat !== null) {
                MailPoetCompat\Abonati::dezaboneaza($db, $abonat, 'newsletter', 'unknown');
            }
            return ['ok' => true, 'email' => $email];
        }

        $update = $db->prepare(
            'UPDATE newsletter_subscribers
             SET status = "unsubscribed"
             WHERE id = :id'
        );
        $update->execute(['id' => $subscriberId]);

        return [
            'ok' => true,
            'email' => $email,
        ];
    }

    /**
     * Pentru pagina de la linkul din email (GET): nu schimbă nimic, doar spune
     * pe cine privește și dă tokenul (semnat cu cheia nouă) pentru butonul
     * „Confirm dezabonarea”. Dezabonarea o face doar POST-ul acelui buton, sau
     * POST-ul „cu un clic” al clientului de email.
     *
     * @return array{ok: bool, email: string, token_nou: string, deja: bool}
     */
    public static function verificaDezabonare(PDO $db, string $token): array
    {
        $parsed = self::parseUnsubscribeToken($token);
        if (!is_array($parsed)) {
            return ['ok' => false, 'email' => '', 'token_nou' => '', 'deja' => false, 'vechi' => false];
        }
        if (!empty($parsed['vechi'])) {
            // Cheia veche se poate falsifica: pagina NU dă un token nou și nu
            // spune dacă abonatul există; butonul ei trimite linkul pe email.
            return ['ok' => true, 'email' => '', 'token_nou' => '', 'deja' => false, 'vechi' => true];
        }
        self::ensureSchema($db);
        $stmt = $db->prepare('SELECT status FROM newsletter_subscribers WHERE id = :id AND email = :email LIMIT 1');
        $stmt->execute(['id' => (int) $parsed['id'], 'email' => (string) $parsed['email']]);
        $stare = $stmt->fetchColumn();
        if ($stare === false) {
            return ['ok' => false, 'email' => '', 'token_nou' => '', 'deja' => false, 'vechi' => false];
        }
        return [
            'ok' => true,
            'email' => (string) $parsed['email'],
            'token_nou' => $token,
            'deja' => (string) $stare === 'unsubscribed',
            'vechi' => false,
        ];
    }

    public static function unsubscribeUrlForSubscriber(array $subscriber): string
    {
        $subscriberId = (int) ($subscriber['id'] ?? 0);
        $email = strtolower(trim((string) ($subscriber['email'] ?? '')));
        if ($subscriberId <= 0 || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return '#';
        }

        $token = self::buildUnsubscribeToken($subscriberId, $email);
        $path = '/newsletter/unsubscribe/' . rawurlencode($token);
        $baseUrl = self::appBaseUrl();
        if ($baseUrl !== '') {
            return $baseUrl . $path;
        }

        return $path;
    }

    public static function normalizeBlocks(array $blocks): array
    {
        $normalized = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $normalized[] = self::normalizeBlock($block, true, 'Text');
        }
        if ($normalized === []) {
            $normalized[] = [
                'type' => 'text',
                'content' => 'Conținut newsletter',
                'align' => 'left',
                'background' => '#ffffff',
                'text_color' => '#1f2937',
                'font_size' => 15,
            ];
        }

        return $normalized;
    }

    public static function sendCampaignTest(PDO $db, int $campaignId, string $to, array $settings): void
    {
        $campaign = self::loadCampaign($db, $campaignId);
        if (!is_array($campaign)) {
            throw new RuntimeException('Campanie invalidă.');
        }
        if ((string) ($campaign['sursa'] ?? 'cms') === 'mailpoet') {
            throw new RuntimeException(self::MESAJ_ARHIVA_MAILPOET);
        }
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Email test invalid.');
        }

        $blocksJsonRaw = trim((string) ($campaign['blocks_json'] ?? ''));
        if ($blocksJsonRaw !== '' && $blocksJsonRaw !== '[]') {
            $parsedBlocks = json_decode($blocksJsonRaw, true);
            if (is_array($parsedBlocks) && count($parsedBlocks) > 0) {
                // Blocurile „Produse” alese pe abonat primesc, în test, produsele adresei de test (o adresă fără comenzi, la
                // „Produsele din ultima comandă”, exemplul: cea mai nouă comandă a magazinului).
                // Un „Countdown” până la codul unic n-are cod într-o campanie: nu apare (numaratoareAbonat cu null).
                $campaign['html_content'] = self::numaratoareAbonat(self::produseAbonat(
                    self::renderHtmlFromBlocks($parsedBlocks, (string) ($campaign['subject'] ?? ''), true, true),
                    $to,
                    null,
                    true
                ), null);
            }
        }

        $testFooterUrl = self::appBaseUrl() !== '' ? self::appBaseUrl() . '#test-email' : '#test-email';
        OrderMailer::sendCustom(
            $to,
            (string) ($campaign['subject'] ?? 'Newsletter test'),
            self::withNewsletterFooter((string) ($campaign['html_content'] ?? '<p>Test.</p>'), $testFooterUrl, true),
            $settings,
            $db,
            [
                'email_type' => 'newsletter_campaign_test',
                'source' => 'newsletter_campaign_test',
                'campaign_id' => $campaignId,
                'trigger' => 'manual_test',
                'meta' => ['campaign_id' => $campaignId],
            ]
        );
        // Testul NU intră în evidența trimiterilor campaniei: acolo se numără
        // abonații serviți. Înainte, fiecare test urca „Trimise” și strica
        // procentele de deschidere; testul rămâne în „Istoric trimiteri”.
    }

    /**
     * Trimite o bucată din campanie și se oprește.
     *
     * Ce nu a apucat să plece rămâne pentru rulările următoare: campania stă în
     * starea „sending" până când nu mai are pe nimeni de servit. `$deadline` (un
     * timestamp) oprește lotul mai devreme, ca o rulare din cron să nu fie tăiată
     * la mijloc de limita de execuție a serverului.
     *
     * Nimeni nu primește aceeași campanie de două ori:
     *  - o campanie e trimisă de un singur proces odată (lacăt GET_LOCK pe
     *    conexiune, eliberat singur dacă procesul moare). Înainte, „Trimite
     *    acum” apăsat de două ori, sau apăsat cât lucra cronul, alegea aceiași
     *    destinatari în ambele procese și le trimitea de două ori;
     *  - fiecare adresă e trecută „pending” ÎNAINTE de trimitere. Dacă procesul
     *    moare între trimitere și „sent”, adresa rămâne „pending” și NU se
     *    retrimite: mai bine un mesaj lipsă decât unul dublu;
     *  - abonarea se verifică din nou chiar înainte de fiecare mesaj, nu doar la
     *    alegerea lotului: cine se dezabonează în timpul trimiterii nu-l primește.
     *
     * `$pornire` spune din ce stare are voie să pornească trimiterea, verificat
     * după lacăt, în baza de date:
     *  - „cron”: doar o campanie deja „sending” (continuarea);
     *  - „programat”: doar „scheduled” cu ora ajunsă;
     *  - „admin” (Trimite acum / Reia trimiterea): ciornă, programat, oprit, în curs.
     * Înainte, starea se trecea pe „sending” fără nicio condiție: o campanie
     * oprită („Oprește trimiterea”) sau cu programarea anulată cât timp cronul
     * lucra la alta în aceeași trecere era pornită oricum.
     */
    public static function sendCampaignNow(
        PDO $db,
        int $campaignId,
        array $settings,
        int $limit = 5000,
        ?int $deadline = null,
        string $pornire = 'admin'
    ): array {
        $campaign = self::loadCampaign($db, $campaignId);
        if (!is_array($campaign)) {
            throw new RuntimeException('Campanie invalidă.');
        }
        if ((string) ($campaign['sursa'] ?? 'cms') === 'mailpoet') {
            throw new RuntimeException(self::MESAJ_ARHIVA_MAILPOET);
        }
        if ((string) ($campaign['status'] ?? '') === 'sent') {
            throw new RuntimeException('Newsletterul a fost deja trimis. Ca să-l trimiți din nou, fă o copie (Duplică).');
        }

        $listIds = self::campaignListIds($campaign);
        // Pe un site mutat de pe MailPoet, lista internă „Toți abonații” nu e o țintă (E-LEG-02): acordul e pe fiecare listă.
        $mailpoet = WpCompat::mailpoet();
        if ($mailpoet) {
            $implicita = self::defaultListId($db);
            $listIds = array_values(array_filter($listIds, static fn (int $l): bool => $l !== $implicita));
        }
        if (empty($listIds)) {
            throw new RuntimeException('Campania nu are listă de abonați.');
        }
        // Fără adresa site-ului, linkul de dezabonare ar ieși „/newsletter/…”,
        // adică un link mort (din cron nu există HTTP_HOST). Un newsletter fără
        // dezabonare funcțională nu pleacă.
        if (self::appBaseUrl() === '') {
            throw new RuntimeException('Adresa site-ului (APP_URL) lipsește din .env, deci linkul de dezabonare n-ar funcționa. Nu trimit.');
        }

        $lacat = self::numeLacat($db, $campaignId);
        if (!self::iaLacat($db, $lacat)) {
            // Altcineva (cronul sau altă fereastră) trimite deja campania asta.
            return [
                'campaign_id' => $campaignId,
                'total' => self::totalRecipients($db, $listIds),
                'sent' => 0,
                'failed' => 0,
                'total_sent' => (int) ($campaign['total_sent'] ?? 0),
                'total_failed' => (int) ($campaign['total_failed'] ?? 0),
                'remaining' => self::remainingCount($db, $campaignId, $listIds),
                'stopped_early' => true,
                'finished' => false,
                'busy' => true,
                'paused' => false,
                'error' => '',
            ];
        }

        try {
            // Starea se schimbă la început, nu la sfârșit: cât timp trimite, în
            // admin se vede „Se trimite” și conținutul nu se mai poate modifica.
            // Doar din stările permise pentru cine a pornit trimiterea.
            $permise = match ($pornire) {
                'cron' => ['sending'],
                'programat' => ['scheduled'],
                default => ['draft', 'scheduled', 'paused', 'sending'],
            };
            $semne = implode(',', array_fill(0, count($permise), '?'));
            $db->prepare(
                'UPDATE newsletter_campaigns
                 SET status = "sending", sent_at = COALESCE(sent_at, NOW()), last_error = NULL
                 WHERE id = ? AND status IN (' . $semne . ')'
                 . ($pornire === 'programat' ? ' AND scheduled_at IS NOT NULL AND scheduled_at <= NOW()' : '')
            )->execute(array_merge([$campaignId], $permise));
            // rowCount() nu ajută aici (0 și când starea era deja „sending”),
            // deci se citește starea înapoi: dacă nu e „sending”, nu trimitem.
            if (!self::esteInCurs($db, $campaignId)) {
                return [
                    'campaign_id' => $campaignId,
                    'total' => 0,
                    'sent' => 0,
                    'failed' => 0,
                    'total_sent' => (int) ($campaign['total_sent'] ?? 0),
                    'total_failed' => (int) ($campaign['total_failed'] ?? 0),
                    'remaining' => self::remainingCount($db, $campaignId, $listIds),
                    'stopped_early' => true,
                    'finished' => false,
                    'busy' => false,
                    'nepornit' => true,
                    'paused' => false,
                    'error' => '',
                ];
            }

            // Limita zilnică a SMTP-ului atinsă (App\Support\LimitaSmtp): nimic de randat sau de ales azi; campania rămâne
            // „în curs” și cronul o continuă a doua zi, de unde a rămas.
            $limitaZilnica = LimitaSmtp::atinsa($db, $settings);

            // Blocurile „Produse” automate se aleg acum, la trimitere (o dată pe lot); cele alese pe abonat rămân semne,
            // înlocuite mai jos pentru fiecare destinatar (produseAbonat). Blocul „Articole blog” se alege tot la fiecare lot,
            // dar doar dintre articolele publicate până la începutul trimiterii (sent_at, pus mai sus o singură dată): o
            // campanie continuată a doua zi (limita zilnică) nu trimite celor de azi alte articole decât celor de ieri.
            $blocksJsonRaw = trim((string) ($campaign['blocks_json'] ?? ''));
            if (!$limitaZilnica && $blocksJsonRaw !== '' && $blocksJsonRaw !== '[]') {
                $parsedBlocks = json_decode($blocksJsonRaw, true);
                if (is_array($parsedBlocks) && count($parsedBlocks) > 0) {
                    $campaign['html_content'] = self::renderHtmlFromBlocks($parsedBlocks, (string) ($campaign['subject'] ?? ''), true, true,
                        self::inceputTrimitere($db, $campaignId));
                }
            }

            $recipients = $limitaZilnica ? [] : self::remainingRecipients($db, $campaignId, $listIds, $limit);
            // Urmărirea (E-LEG-01), doar pe un site mutat de pe MailPoet: niciun pixel și niciun link urmărit pentru cine a refuzat-o
            // (`fara_urmarire`), iar cu nivelul MailPoet „basic” (setarea `mailpoet_nivel_urmarire`) pentru nimeni.
            $faraUrmarire = $mailpoet ? self::faraUrmarireMailPoet($db, array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $recipients)) : [];
            $sent = 0;
            $failed = 0;
            $oprit = false;
            $esecuriLaRand = 0;
            $motivPauza = '';
            $marcheazaTrimis = $db->prepare(
                'UPDATE newsletter_campaign_sends
                 SET status = "sent", error_message = NULL, sent_at = NOW(), email = :email
                 WHERE campaign_id = :campaign_id AND subscriber_id = :subscriber_id'
            );
            $marcheazaEsuat = $db->prepare(
                'UPDATE newsletter_campaign_sends
                 SET status = "failed", error_message = :error_message, sent_at = NOW()
                 WHERE campaign_id = :campaign_id AND subscriber_id = :subscriber_id'
            );
            $marcheazaNeconfirmat = $db->prepare(
                'UPDATE newsletter_campaign_sends
                 SET status = "unknown", error_message = :error_message, sent_at = NOW()
                 WHERE campaign_id = :campaign_id AND subscriber_id = :subscriber_id'
            );

            $opritDeOm = false;
            foreach ($recipients as $pozitie => $recipient) {
                if ($deadline !== null && time() >= $deadline) {
                    $oprit = true;
                    break;
                }
                // „Oprește trimiterea” (sau ștergerea) din admin se vede aici,
                // la cel mult 20 de mesaje distanță, nu abia la lotul următor.
                if ($pozitie > 0 && $pozitie % 20 === 0 && !self::esteInCurs($db, $campaignId)) {
                    $opritDeOm = true;
                    break;
                }
                $subscriberId = (int) ($recipient['id'] ?? 0);
                $email = trim((string) ($recipient['email'] ?? ''));
                if ($subscriberId <= 0 || $email === '') {
                    continue;
                }
                // Locul în limita zilnică a SMTP-ului se ia înaintea revendicării: fără loc, lotul se oprește aici (adresa nu
                // e atinsă, deci nu e nici „pending”, nici „eșuată”) și campania continuă a doua zi.
                $ziLimita = LimitaSmtp::rezerva($db, $settings);
                if ($ziLimita === false) {
                    $limitaZilnica = true;
                    break;
                }
                // Ritmul trimiterilor importat din MailPoet (RitmTrimitere; doar pe un site care îl are): fără jeton, locul din
                // limita zilnică se dă înapoi, iar lotul se oprește aici și cronul îl continuă la rularea următoare.
                if (!RitmTrimitere::ia($db)) {
                    LimitaSmtp::elibereaza($db, $ziLimita);
                    $oprit = true;
                    break;
                }
                if (!self::revendicaDestinatar($db, $campaignId, $subscriberId, $email)) {
                    LimitaSmtp::elibereaza($db, $ziLimita);
                    continue;
                }

                try {
                    $unsubscribeUrl = self::unsubscribeUrlForSubscriber($recipient);
                    $baseUrl = self::appBaseUrl();
                    $emailHtml = self::withNewsletterFooter(
                        self::numaratoareAbonat(self::produseAbonat((string) ($campaign['html_content'] ?? '<p>Newsletter</p>'), $email), null),
                        $unsubscribeUrl
                    );
                    if ($baseUrl !== '' && !isset($faraUrmarire[$subscriberId]) && !isset($faraUrmarire[0])) {
                        $emailHtml = self::injectTrackingPixel($emailHtml, $campaignId, $subscriberId, $baseUrl);
                        $emailHtml = self::injectClickTracking($emailHtml, $campaignId, $subscriberId, $baseUrl);
                    }
                    OrderMailer::sendCustom(
                        $email,
                        (string) ($campaign['subject'] ?? 'Newsletter'),
                        $emailHtml,
                        $settings,
                        $db,
                        [
                            'email_type' => 'newsletter_campaign',
                            'source' => 'newsletter_campaign_send',
                            'campaign_id' => $campaignId,
                            'subscriber_id' => $subscriberId,
                            'trigger' => 'campaign_send_now',
                            'meta' => ['campaign_id' => $campaignId],
                            'headers' => self::anteteDezabonare($unsubscribeUrl),
                            LimitaSmtp::REZERVAT => true,
                        ]
                    );

                    $marcheazaTrimis->execute([
                        'email' => $email,
                        'campaign_id' => $campaignId,
                        'subscriber_id' => $subscriberId,
                    ]);
                    $sent++;
                    $esecuriLaRand = 0;
                } catch (Throwable $exception) {
                    $mesaj = substr(trim($exception->getMessage()), 0, 1000);
                    if ($exception instanceof TrimitereNeconfirmata) {
                        // Poate a ajuns: nu se retrimite (starea „unknown” nu mai
                        // e aleasă de nicio trecere), dar se vede la statistici.
                        $marcheazaNeconfirmat->execute([
                            'error_message' => $mesaj,
                            'campaign_id' => $campaignId,
                            'subscriber_id' => $subscriberId,
                        ]);
                    } else {
                        $marcheazaEsuat->execute([
                            'error_message' => $mesaj,
                            'campaign_id' => $campaignId,
                            'subscriber_id' => $subscriberId,
                        ]);
                    }
                    $failed++;
                    $esecuriLaRand++;
                    if ($esecuriLaRand >= self::ESECURI_LA_RAND_PAUZA) {
                        $motivPauza = 'Serverul de email a refuzat ' . $esecuriLaRand
                            . ' mesaje la rând. Ultimul răspuns: ' . $mesaj;
                        break;
                    }
                }
            }

            // Totalurile se citesc din evidența trimiterilor, nu din lotul curent:
            // altfel a doua rulare ar raporta mai puțin decât prima și ar șterge
            // istoricul campaniei.
            $totalRecipients = self::totalRecipients($db, $listIds);
            $ramase = self::remainingCount($db, $campaignId, $listIds);
            $totaluri = self::totaluriTrimiteri($db, $campaignId);
            $totalSent = $totaluri['trimise'];
            $totalFailed = $totaluri['esuate'];

            // Cât timp mai are cui trimite, campania rămâne „în curs": cronul o
            // reia singur, iar în listă se vede că nu s-a terminat. După prea
            // multe respingeri la rând se oprește și așteaptă un om. Dacă a
            // oprit-o chiar omul, starea și motivul lui rămân neatinse.
            $status = $motivPauza !== '' ? 'paused' : ($ramase > 0 ? 'sending' : 'sent');
            if ($opritDeOm || !self::esteInCurs($db, $campaignId)) {
                $opritDeOm = true;
                $status = $ramase > 0 ? 'paused' : 'sent';
                $motivPauza = '';
            }
            $stmt = $db->prepare(
                'UPDATE newsletter_campaigns
                 SET status = :status,
                     sent_at = COALESCE(sent_at, NOW()),
                     total_recipients = :total_recipients,
                     total_sent = :total_sent,
                     total_failed = :total_failed,
                     last_error = ' . ($opritDeOm ? 'last_error' : ':last_error') . '
                 WHERE id = :id'
            );
            $parametri = [
                'status' => $status,
                'total_recipients' => $totalRecipients,
                'total_sent' => $totalSent,
                'total_failed' => $totalFailed,
                'id' => $campaignId,
            ];
            if (!$opritDeOm) {
                $parametri['last_error'] = $motivPauza !== '' ? $motivPauza : null;
            }
            $stmt->execute($parametri);
        } finally {
            self::elibereazaLacat($db, $lacat);
        }

        return [
            'campaign_id' => $campaignId,
            'total' => $totalRecipients,
            'sent' => $sent,
            'failed' => $failed,
            'total_sent' => $totalSent,
            'total_failed' => $totalFailed,
            'remaining' => $ramase,
            'stopped_early' => $oprit || $motivPauza !== '' || $opritDeOm || ($limitaZilnica && $ramase > 0),
            'finished' => $status === 'sent',
            'busy' => false,
            'nepornit' => false,
            'paused' => $status === 'paused',
            'error' => $motivPauza,
            // Oprită azi de limita zilnică a SMTP-ului, cu destinatari rămași: continuă mâine, singură.
            'limita_zilnica' => $limitaZilnica && $ramase > 0 && $status === 'sending',
        ];
    }

    /** Campania mai e „în curs”? (Nu, dacă a fost oprită sau ștearsă din admin.) */
    private static function esteInCurs(PDO $db, int $campaignId): bool
    {
        $stmt = $db->prepare('SELECT status FROM newsletter_campaigns WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $campaignId]);
        return (string) ($stmt->fetchColumn() ?: '') === 'sending';
    }

    /**
     * Rezervă adresa pentru trimitere: rândul ei din evidență devine „pending”.
     * Întoarce false dacă nu trebuie trimis (s-a dezabonat între timp, a primit
     * deja, e în lucru sau a epuizat încercările).
     */
    private static function revendicaDestinatar(PDO $db, int $campaignId, int $subscriberId, string $email): bool
    {
        $activ = $db->prepare('SELECT 1 FROM newsletter_subscribers WHERE id = :id AND status = "active" LIMIT 1');
        $activ->execute(['id' => $subscriberId]);
        if (!(bool) $activ->fetchColumn()) {
            return false;
        }

        $rand = $db->prepare(
            'SELECT id, status, attempts
             FROM newsletter_campaign_sends
             WHERE campaign_id = :campaign_id AND subscriber_id = :subscriber_id
             LIMIT 1'
        );
        $rand->execute(['campaign_id' => $campaignId, 'subscriber_id' => $subscriberId]);
        $existent = $rand->fetch();
        if (is_array($existent)) {
            if ((string) ($existent['status'] ?? '') !== 'failed' || (int) ($existent['attempts'] ?? 0) >= self::MAX_INCERCARI) {
                return false;
            }
            $reia = $db->prepare(
                'UPDATE newsletter_campaign_sends
                 SET status = "pending", attempts = attempts + 1, error_message = NULL, sent_at = NOW()
                 WHERE id = :id AND status = "failed"'
            );
            $reia->execute(['id' => (int) $existent['id']]);
            return $reia->rowCount() === 1;
        }

        try {
            $db->prepare(
                'INSERT INTO newsletter_campaign_sends (campaign_id, subscriber_id, email, status, attempts, sent_at)
                 VALUES (:campaign_id, :subscriber_id, :email, "pending", 1, NOW())'
            )->execute([
                'campaign_id' => $campaignId,
                'subscriber_id' => $subscriberId,
                'email' => $email,
            ]);
        } catch (Throwable) {
            // Rândul a apărut între timp (cheia unică): nu e al nostru.
            return false;
        }
        return true;
    }

    /** Setarea nivelului urmăririi importat din MailPoet (`tracking.level`: full, partial, basic; fără ea, full). */
    public const CHEIE_NIVEL_URMARIRE = 'mailpoet_nivel_urmarire';

    /**
     * Pe un site mutat de pe MailPoet: abonații dintre `$idUri` fără urmărire (au refuzat-o: `fara_urmarire` = 1), ca chei; cu
     * nivelul „basic” al MailPoet, cheia 0 (nimeni nu e urmărit). Pe celelalte site-uri nu se cheamă (nicio interogare în plus).
     *
     * @param list<int> $idUri
     * @return array<int, true>
     */
    public static function faraUrmarireMailPoet(PDO $db, array $idUri): array
    {
        $q = $db->prepare('SELECT `value` FROM settings WHERE `key` = ? LIMIT 1');
        $q->execute([self::CHEIE_NIVEL_URMARIRE]);
        if ((string) $q->fetchColumn() === 'basic') {
            return [0 => true];
        }
        $idUri = array_values(array_unique(array_filter($idUri, static fn (int $i): bool => $i > 0)));
        $rez = [];
        foreach (array_chunk($idUri, 1000) as $bucata) {
            $r = $db->prepare('SELECT id FROM newsletter_subscribers WHERE fara_urmarire = 1 AND id IN (' . implode(',', array_fill(0, count($bucata), '?')) . ')');
            $r->execute($bucata);
            foreach ($r->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $rez[(int) $id] = true;
            }
        }
        return $rez;
    }

    /** Listele unei campanii: `subscriber_list_ids` (JSON), altfel lista unică. */
    public static function campaignListIds(array $campaign): array
    {
        $listIdsRaw = trim((string) ($campaign['subscriber_list_ids'] ?? ''));
        $decodat = $listIdsRaw !== '' ? json_decode($listIdsRaw, true) : null;
        $listIds = is_array($decodat)
            ? array_values(array_filter(array_map('intval', $decodat), fn($v) => $v > 0))
            : [];
        if (empty($listIds)) {
            $single = (int) ($campaign['subscriber_list_id'] ?? 0);
            if ($single > 0) {
                $listIds = [$single];
            }
        }
        return array_values(array_unique($listIds));
    }

    /**
     * Trimise / eșuate / neconfirmate, din evidență. Testele (fără abonat) nu
     * se numără. „Neconfirmate” = rezervate dar fără răspuns (proces oprit la
     * mijloc): nu se retrimit, ca să nu primească nimeni de două ori.
     */
    public static function totaluriTrimiteri(PDO $db, int $campaignId): array
    {
        $stmt = $db->prepare(
            'SELECT
                SUM(CASE WHEN status = "sent" THEN 1 ELSE 0 END) AS trimise,
                SUM(CASE WHEN status = "failed" THEN 1 ELSE 0 END) AS esuate,
                SUM(CASE WHEN status IN ("pending", "unknown") THEN 1 ELSE 0 END) AS neconfirmate
             FROM newsletter_campaign_sends
             WHERE campaign_id = :campaign_id AND subscriber_id IS NOT NULL'
        );
        $stmt->execute(['campaign_id' => $campaignId]);
        $rand = $stmt->fetch() ?: [];
        return [
            'trimise' => (int) ($rand['trimise'] ?? 0),
            'esuate' => (int) ($rand['esuate'] ?? 0),
            'neconfirmate' => (int) ($rand['neconfirmate'] ?? 0),
        ];
    }

    /**
     * Conținutul și destinatarii se pot schimba doar înainte să plece ceva:
     * ciornă, programat, sau oprit înainte de primul mesaj trimis.
     */
    public static function poateFiModificata(PDO $db, int $campaignId): bool
    {
        $stmt = $db->prepare('SELECT status, sursa FROM newsletter_campaigns WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $campaignId]);
        $rand = $stmt->fetch() ?: [];
        $status = (string) ($rand['status'] ?? '');
        // Arhiva campaniilor trimise de MailPoet (pista E): doar de citit (fără editare, trimitere sau test).
        if ((string) ($rand['sursa'] ?? 'cms') === 'mailpoet') {
            return false;
        }
        if (in_array($status, ['draft', 'scheduled'], true)) {
            return true;
        }
        if ($status === 'paused') {
            $totaluri = self::totaluriTrimiteri($db, $campaignId);
            return $totaluri['trimise'] === 0 && $totaluri['neconfirmate'] === 0;
        }
        return false;
    }

    /**
     * Antetele de dezabonare cerute de Gmail/Yahoo pentru trimiterile în masă
     * (din 2024): linkul personal și dezabonarea „cu un clic” (RFC 8058), pe
     * care o face chiar clientul de email printr-un POST la același link.
     */
    private static function anteteDezabonare(string $unsubscribeUrl): array
    {
        if (!preg_match('#^https?://#i', $unsubscribeUrl)) {
            return [];
        }
        return [
            'List-Unsubscribe' => '<' . $unsubscribeUrl . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];
    }

    /** Numele lacătului: pe serverul comun, alte baze pot avea campania cu același id. */
    private static function numeLacat(PDO $db, int $campaignId): string
    {
        $baza = '';
        try {
            $baza = (string) ($db->query('SELECT DATABASE()')->fetchColumn() ?: '');
        } catch (Throwable) {
        }
        return 'nl_' . substr(sha1($baza), 0, 16) . '_' . $campaignId;
    }

    private static function iaLacat(PDO $db, string $nume): bool
    {
        try {
            $stmt = $db->prepare('SELECT GET_LOCK(:nume, 0)');
            $stmt->execute(['nume' => $nume]);
            return (int) $stmt->fetchColumn() === 1;
        } catch (Throwable) {
            // Fără GET_LOCK pe server: rămâne rezervarea „pending” pe adresă.
            return true;
        }
    }

    private static function elibereazaLacat(PDO $db, string $nume): void
    {
        try {
            $stmt = $db->prepare('SELECT RELEASE_LOCK(:nume)');
            $stmt->execute(['nume' => $nume]);
        } catch (Throwable) {
        }
    }

    /**
     * Oprește o campanie cu motivul scris, ca să-l vadă omul din admin. Doar
     * dacă e încă în starea în care a găsit-o cronul: o programare anulată
     * între timp rămâne ciornă, nu devine „Oprit”.
     */
    private static function opresteCampania(PDO $db, int $campaignId, string $motiv, string $dinStarea): void
    {
        try {
            $db->prepare('UPDATE newsletter_campaigns SET status = "paused", last_error = :motiv WHERE id = :id AND status = :stare')
                ->execute(['motiv' => substr($motiv, 0, 1000), 'id' => $campaignId, 'stare' => $dinStarea]);
        } catch (Throwable) {
        }
    }

    /**
     * Reia campaniile rămase în curs (status „sending"), în ordinea începerii.
     * Se apelează din cron: o campanie mare se termină singură, în mai multe
     * treceri, fără ca cineva să apese butonul din nou. Campaniile oprite
     * („paused”) NU se reiau singure: le pornește un om, după ce vede motivul.
     */
    public static function continueRunningCampaigns(
        PDO $db,
        array $settings,
        int $perRun = 5000,
        ?int $deadline = null
    ): array {
        $stmt = $db->query(
            'SELECT id FROM newsletter_campaigns WHERE status = "sending" ORDER BY sent_at ASC, id ASC'
        );
        $rows = $stmt !== false ? (array) $stmt->fetchAll() : [];

        $reluate = 0;
        $trimise = 0;
        $esuate = 0;
        $terminate = 0;
        foreach ($rows as $row) {
            if ($deadline !== null && time() >= $deadline) {
                break;
            }
            $campaignId = (int) ($row['id'] ?? 0);
            if ($campaignId <= 0) {
                continue;
            }
            try {
                $rezultat = self::sendCampaignNow($db, $campaignId, $settings, $perRun, $deadline, 'cron');
                if (!empty($rezultat['nepornit']) || !empty($rezultat['busy'])) {
                    continue;
                }
                $reluate++;
                $trimise += (int) ($rezultat['sent'] ?? 0);
                $esuate += (int) ($rezultat['failed'] ?? 0);
                if (!empty($rezultat['finished'])) {
                    $terminate++;
                }
            } catch (Throwable $exception) {
                // O campanie stricată (listă ștearsă, de exemplu) nu trebuie să
                // blocheze restul și nici să fie reîncercată la nesfârșit: se
                // oprește, cu motivul, și se vede în listă.
                self::opresteCampania($db, $campaignId, $exception->getMessage(), 'sending');
                $esuate++;
            }
        }

        return [
            'resumed_campaigns' => $reluate,
            'finished_campaigns' => $terminate,
            'sent' => $trimise,
            'failed' => $esuate,
        ];
    }

    public static function sendDueScheduledCampaigns(
        PDO $db,
        array $settings,
        int $limit = 20,
        ?int $deadline = null,
        int $perRun = 10000
    ): array {
        $stmt = $db->prepare(
            'SELECT id
             FROM newsletter_campaigns
             WHERE status = "scheduled" AND scheduled_at IS NOT NULL AND scheduled_at <= NOW()
             ORDER BY scheduled_at ASC, id ASC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $processed = 0;
        $sent = 0;
        $failed = 0;
        foreach ($rows as $row) {
            if ($deadline !== null && time() >= $deadline) {
                break;
            }
            $campaignId = (int) ($row['id'] ?? 0);
            if ($campaignId <= 0) {
                continue;
            }
            try {
                $result = self::sendCampaignNow($db, $campaignId, $settings, $perRun, $deadline, 'programat');
                if (!empty($result['nepornit']) || !empty($result['busy'])) {
                    continue;
                }
                $processed++;
                $sent += (int) ($result['sent'] ?? 0);
                $failed += (int) ($result['failed'] ?? 0);
            } catch (Throwable $exception) {
                $failed++;
                // Înainte se întorcea tăcut la „ciornă”, iar programarea dispărea
                // fără nicio explicație. Acum rămâne oprită, cu motivul.
                self::opresteCampania($db, $campaignId, $exception->getMessage(), 'scheduled');
            }
        }

        return [
            'processed_campaigns' => $processed,
            'sent' => $sent,
            'failed' => $failed,
        ];
    }

    public static function listRecipients(PDO $db, int $listId, int $limit = 5000): array
    {
        if ($listId <= 0) {
            return [];
        }
        $stmt = $db->prepare(
            'SELECT s.id, s.email, s.name, s.status
             FROM newsletter_list_subscribers ls
             INNER JOIN newsletter_subscribers s ON s.id = ls.subscriber_id
             WHERE ls.list_id = :list_id AND s.status = "active" AND ls.status = "subscribed"
             ORDER BY s.id ASC
             LIMIT :limit'
        );
        $stmt->bindValue(':list_id', $listId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', max(1, min(10000, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Destinatarii care NU au primit încă această campanie.
     *
     * Selecția pe listă, fără să știe ce s-a trimis deja, întorcea mereu aceiași
     * primi N abonați: la a doua rulare erau toți marcați „sent", se săreau toți,
     * iar restul listei nu primea niciodată nimic. De aici, trimiterea se face
     * pe bucăți și fiecare rulare continuă de unde a rămas precedenta.
     *
     * Rămân de servit doar cei fără niciun rând în evidență și cei respinși
     * care mai au încercări. Un rând „pending” (proces oprit la mijloc) nu se
     * mai alege: s-ar putea ca mesajul să fi plecat deja.
     */
    public static function remainingRecipients(PDO $db, int $campaignId, array $listIds, int $limit = 5000): array
    {
        $listIds = array_values(array_filter(array_map('intval', $listIds), fn($v) => $v > 0));
        if ($listIds === [] || $campaignId <= 0) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($listIds), '?'));
        $stmt = $db->prepare(
            "SELECT DISTINCT s.id, s.email, s.name, s.status
             FROM newsletter_list_subscribers ls
             INNER JOIN newsletter_subscribers s ON s.id = ls.subscriber_id
             LEFT JOIN newsletter_campaign_sends cs
                    ON cs.campaign_id = ? AND cs.subscriber_id = s.id
             WHERE ls.list_id IN ($placeholders)
               AND s.status = 'active'
               AND ls.status = 'subscribed'
               AND (cs.id IS NULL OR (cs.status = 'failed' AND cs.attempts < " . self::MAX_INCERCARI . "))
             ORDER BY s.id ASC
             LIMIT " . max(1, min(50000, $limit))
        );
        $stmt->execute(array_merge([$campaignId], $listIds));
        return $stmt->fetchAll();
    }

    /** Câți abonați activi are campania în total, pe toate listele ei. */
    public static function totalRecipients(PDO $db, array $listIds): int
    {
        $listIds = array_values(array_filter(array_map('intval', $listIds), fn($v) => $v > 0));
        if ($listIds === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($listIds), '?'));
        $stmt = $db->prepare(
            "SELECT COUNT(DISTINCT s.id)
             FROM newsletter_list_subscribers ls
             INNER JOIN newsletter_subscribers s ON s.id = ls.subscriber_id
             WHERE ls.list_id IN ($placeholders) AND s.status = 'active' AND ls.status = 'subscribed'"
        );
        $stmt->execute($listIds);
        return (int) $stmt->fetchColumn();
    }

    /** Câți mai au de primit campania (0 = gata). */
    public static function remainingCount(PDO $db, int $campaignId, array $listIds): int
    {
        $listIds = array_values(array_filter(array_map('intval', $listIds), fn($v) => $v > 0));
        if ($listIds === [] || $campaignId <= 0) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($listIds), '?'));
        $stmt = $db->prepare(
            "SELECT COUNT(DISTINCT s.id)
             FROM newsletter_list_subscribers ls
             INNER JOIN newsletter_subscribers s ON s.id = ls.subscriber_id
             LEFT JOIN newsletter_campaign_sends cs
                    ON cs.campaign_id = ? AND cs.subscriber_id = s.id
             WHERE ls.list_id IN ($placeholders)
               AND s.status = 'active'
               AND ls.status = 'subscribed'
               AND (cs.id IS NULL OR (cs.status = 'failed' AND cs.attempts < " . self::MAX_INCERCARI . "))"
        );
        $stmt->execute(array_merge([$campaignId], $listIds));
        return (int) $stmt->fetchColumn();
    }

    public static function multiListRecipients(PDO $db, array $listIds, int $limit = 5000): array
    {
        $listIds = array_values(array_filter(array_map('intval', $listIds), fn($v) => $v > 0));
        if (empty($listIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($listIds), '?'));
        $stmt = $db->prepare(
            "SELECT DISTINCT s.id, s.email, s.name, s.status
             FROM newsletter_list_subscribers ls
             INNER JOIN newsletter_subscribers s ON s.id = ls.subscriber_id
             WHERE ls.list_id IN ($placeholders) AND s.status = 'active' AND ls.status = 'subscribed'
             ORDER BY s.id ASC
             LIMIT " . max(1, min(50000, $limit))
        );
        $stmt->execute($listIds);
        return $stmt->fetchAll();
    }

    /**
     * Începutul trimiterii unei campanii (newsletter_campaigns.sent_at, pus o dată, la prima pornire, și păstrat la „Reia
     * trimiterea”): reperul blocului „Articole blog” la trimitere și în „Vezi” din Emailuri trimise. Null dacă lipsește.
     */
    public static function inceputTrimitere(PDO $db, int $campaignId): ?string
    {
        try {
            $stmt = $db->prepare('SELECT sent_at FROM newsletter_campaigns WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $campaignId]);
            $valoare = $stmt->fetchColumn();
        } catch (Throwable) {
            return null;
        }
        return is_string($valoare) && $valoare !== '' ? substr($valoare, 0, 19) : null;
    }

    private static function loadCampaign(PDO $db, int $campaignId): ?array
    {
        $stmt = $db->prepare(
            'SELECT id, name, subject, html_content, blocks_json, subscriber_list_id, subscriber_list_ids, status,
                    total_sent, total_failed, sursa
             FROM newsletter_campaigns
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $campaignId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * Subsolul pus automat în fiecare newsletter (26 nov 2026): cine trimite (denumirea firmei, sediul, nr. de la Registrul
     * Comerțului, CUI-ul), de ce primește omul emailul, butonul „Dezabonează-mă” (obligatoriu, nu se poate scoate) și, dacă
     * există, linkul spre politica de confidențialitate. Linkul de dezabonare e cel de până acum (personal, semnat; în
     * emailul de test și fără adresă, textul „Email de test – linkul de dezabonare este inactiv.”), între aceleași semne.
     * Datele firmei vin din setări (dateSubsol()); un câmp gol nu apare, iar fără denumire apare numele magazinului.
     */
    private static function buildUnsubscribeFooterHtml(?string $unsubscribeUrl = null, bool $isTest = false): string
    {
        $safeUrl = trim((string) $unsubscribeUrl);
        if ($safeUrl === '') {
            $safeUrl = '#';
        }
        $date = self::dateSubsol();
        $firma = '<b style="color:#334155;">' . self::esc((string) $date['firma']) . '</b>';
        foreach (['adresa', 'regcom', 'cui'] as $cheie) {
            if ((string) $date[$cheie] !== '') {
                $firma .= ' &middot; ' . self::esc(($cheie === 'regcom' ? 'Reg. Com. ' : ($cheie === 'cui' ? 'CUI ' : '')) . (string) $date[$cheie]);
            }
        }
        $deCe = 'Primești acest email pentru că adresa ta e abonată la newsletterul ' . (string) $date['marca']
            . ((string) $date['site'] !== '' ? ' (' . (string) $date['site'] . ')' : '') . '.';
        $confidentialitate = (string) $date['confidentialitate'] !== ''
            ? '<p style="margin:10px 0 0;"><a href="' . self::esc((string) $date['confidentialitate']) . '" style="color:#64748b;text-decoration:underline;">'
                . 'Politica de confidențialitate</a></p>'
            : '';
        $inceput = self::UNSUBSCRIBE_FOOTER_START
            . '<div style="max-width:680px;margin:16px auto 0;padding:14px 16px;text-align:center;color:#64748b;font-size:12px;line-height:1.55;">'
            . '<p style="margin:0 0 6px;">' . $firma . '</p>'
            . '<p style="margin:0 0 8px;">' . self::esc($deCe) . '</p>';

        // For test emails or when the URL is non-functional, render plain-text notice
        if ($isTest || $safeUrl === '#') {
            return $inceput
                . '<p style="margin:0;">Email de test – linkul de dezabonare este inactiv.</p>'
                . $confidentialitate
                . '</div>'
                . self::UNSUBSCRIBE_FOOTER_END;
        }

        $safeUrl = self::esc($safeUrl);
        $safeButtonLabel = self::esc('Dezabonează-mă');
        $safeText = self::esc('Dacă nu mai vrei să primești email-uri de la noi, te poți dezabona aici ↓');

        return $inceput
            . '<p style="margin:0 0 8px;">' . $safeText . '</p>'
            . '<a href="' . $safeUrl . '" style="display:inline-block;padding:8px 14px;border:1px solid #cbd5e1;border-radius:999px;background:#ffffff;color:#334155;font-weight:600;text-decoration:none;">'
            . $safeButtonLabel
            . '</a>'
            . $confidentialitate
            . '</div>'
            . self::UNSUBSCRIBE_FOOTER_END;
    }

    /**
     * Subsolul așa cum îl vede un abonat, pentru pânza builderului (linkul de dezabonare e un loc gol, „#dezabonare”).
     */
    public static function subsolPrevizualizare(): string
    {
        return self::buildUnsubscribeFooterHtml('#dezabonare');
    }

    /**
     * Datele subsolului: denumirea firmei, sediul, nr. Reg. Com. și CUI-ul din setările firmei (Setări site → Date firmă;
     * aceleași chei ca operatorul din acordurile GDPR: `gdpr_operator_nume`, `gdpr_operator_sediu`, `gdpr_operator_regcom`,
     * `gdpr_operator_cui`), numele magazinului (BrandedEmail::brandName) și gazda site-ului, linkul politicii de
     * confidențialitate (`account_gdpr_url`: o adresă https, ori o pagină publicată a site-ului; altfel fără link).
     * `lipsa` = etichetele datelor firmei necompletate (avertismentul din builder). Citite o dată pe proces.
     *
     * @param array<string, mixed>|null $setari setările site-ului (null = din baza site-ului)
     * @return array{firma: string, adresa: string, regcom: string, cui: string, marca: string, site: string, confidentialitate: string, lipsa: list<string>}
     */
    public static function dateSubsol(?array $setari = null, ?PDO $db = null): array
    {
        if ($setari === null && self::$dateSubsol !== null) {
            return self::$dateSubsol;
        }
        $deMemorat = $setari === null;
        if ($setari === null || $db === null) {
            try {
                $config = require __DIR__ . '/../../config/app.php';
                $db = $db ?? Database::connection($config['db']);
            } catch (Throwable) {
                $db = null;
            }
        }
        if ($setari === null) {
            try {
                $setari = $db instanceof PDO ? Settings::all($db) : Settings::all(null);
            } catch (Throwable) {
                $setari = Settings::all(null);
            }
        }
        $val = static fn (string $cheie): string => trim((string) preg_replace('/\s+/u', ' ', (string) ($setari[$cheie] ?? '')));
        $marca = BrandedEmail::brandName($setari);
        $lipsa = [];
        foreach (['gdpr_operator_nume' => 'denumirea firmei', 'gdpr_operator_sediu' => 'sediul (adresa)',
            'gdpr_operator_regcom' => 'nr. Registrul Comerțului', 'gdpr_operator_cui' => 'CUI-ul'] as $cheie => $eticheta) {
            if ($val($cheie) === '') {
                $lipsa[] = $eticheta;
            }
        }
        $date = [
            'firma' => $val('gdpr_operator_nume') !== '' ? $val('gdpr_operator_nume') : $marca,
            'adresa' => $val('gdpr_operator_sediu'),
            'regcom' => $val('gdpr_operator_regcom'),
            'cui' => $val('gdpr_operator_cui'),
            'marca' => $marca,
            'site' => Brand::gazda(),
            'confidentialitate' => self::linkConfidentialitate($val('account_gdpr_url'), $db instanceof PDO ? $db : null),
            'lipsa' => $lipsa,
        ];
        if ($deMemorat) {
            self::$dateSubsol = $date;
        }
        return $date;
    }

    /** Pentru teste și după salvarea datelor firmei: subsolul citește din nou setările. */
    public static function uitaDateSubsol(): void
    {
        self::$dateSubsol = null;
        self::$setariSite = null;
    }

    /**
     * Linkul politicii de confidențialitate din subsol: o adresă https (sau http) e luată ca atare; o cale din site
     * („/politica-de-confidentialitate”) doar dacă pagina există și e publicată (altfel ar fi un link spre 404), completată cu
     * adresa site-ului. Altceva sau nimic: fără link.
     */
    private static function linkConfidentialitate(string $adresa, ?PDO $db): string
    {
        if ($adresa === '') {
            return '';
        }
        if (preg_match('#^https?://[^\s"<>]+$#i', $adresa) === 1) {
            return $adresa;
        }
        if (preg_match('#^/(?!/)[^\s"<>?\#]*$#', $adresa) !== 1 || !$db instanceof PDO) {
            return '';
        }
        try {
            $stmt = $db->prepare('SELECT 1 FROM pages WHERE slug = :slug AND is_published = 1 AND deleted_at IS NULL LIMIT 1');
            $stmt->execute(['slug' => trim($adresa, '/')]);
            if ($stmt->fetchColumn() === false) {
                return '';
            }
        } catch (Throwable) {
            return '';
        }
        $baza = self::appBaseUrl();
        return $baza !== '' ? $baza . $adresa : $adresa;
    }

    /**
     * Înlocuiește semnele blocurilor „Produse” alese pe abonat (SEMN_PRODUSE_ABONAT) cu produsele lui: recomandările după
     * ultima comandă a adresei `$email` (fără comenzi, cele mai vândute) sau produsele ultimei lui comenzi (`$comandaId` = comanda
     * care a pornit rularea unei automatizări, altfel cea mai nouă a adresei; fără comandă blocul nu apare sau are cele mai
     * vândute, după blocul lui) sau produsele coșului abandonat (`$cosId` = coșul rulării „Coș abandonat”; fără el, la fel:
     * nimic sau cele mai vândute). `$test`: un email de test, unde o adresă fără comenzi (sau fără coș) primește exemplul. Un
     * bloc dintr-o coloană se desenează cât coloana (`_latime` din semn). Fără semne, HTML-ul rămâne exact cum e.
     */
    public static function produseAbonat(string $html, string $email, ?int $comandaId = null, bool $test = false, int $cosId = 0): string
    {
        if (!str_contains($html, '<!--' . self::SEMN_PRODUSE_ABONAT)) {
            return $html;
        }
        $db = null;
        try {
            $config = require __DIR__ . '/../../config/app.php';
            $db = Database::connection($config['db']);
        } catch (Throwable) {
            $db = null;
        }
        return (string) preg_replace_callback(
            '/<!--' . preg_quote(self::SEMN_PRODUSE_ABONAT, '/') . '([A-Za-z0-9_-]+)-->/',
            static function (array $m) use ($db, $email, $comandaId, $test, $cosId): string {
                $json = self::base64UrlDecode($m[1]);
                $bloc = is_string($json) ? json_decode($json, true) : null;
                if (!is_array($bloc)) {
                    return '';
                }
                $cadruInainte = self::$latimeCadru;
                self::$latimeCadru = max(120, min(680, (int) ($bloc['_latime'] ?? 680)));
                try {
                    return self::randeazaProduse($bloc, ProduseEmail::rezolva($db instanceof PDO ? $db : null, $bloc, $email, $comandaId, $test, $cosId));
                } finally {
                    self::$latimeCadru = $cadruInainte;
                }
            },
            $html
        );
    }

    /**
     * Înlocuiește semnele blocurilor „Countdown” până la expirarea codului (SEMN_NUMARATOARE_COD) cu numărătoarea până la
     * `$sfarsit` („Y-m-d H:i:s”, ora României: `cod_reducere.expira` al rulării). Fără sfârșit (niciun cod în rulare, o campanie)
     * blocul nu apare deloc. Fără semne, HTML-ul rămâne exact cum e.
     */
    public static function numaratoareAbonat(string $html, ?string $sfarsit): string
    {
        if (!str_contains($html, '<!--' . self::SEMN_NUMARATOARE_COD)) {
            return $html;
        }
        $moment = $sfarsit !== null ? NumaratoareEmail::sfarsit($sfarsit, date_default_timezone_get()) : null;
        return (string) preg_replace_callback(
            '/<!--' . preg_quote(self::SEMN_NUMARATOARE_COD, '/') . '([A-Za-z0-9_-]+)-->/',
            static function (array $m) use ($moment): string {
                $json = self::base64UrlDecode($m[1]);
                $bloc = is_string($json) ? json_decode($json, true) : null;
                return is_array($bloc) && $moment !== null ? self::randeazaNumaratoare($bloc, $moment) : '';
            },
            $html
        );
    }

    /**
     * Blocul „Countdown” (NumaratoareEmail): textul de deasupra și imaginea semnată (lățimea și înălțimea în etichetă, pentru
     * Outlook; pe telefon se strânge cu max-width), opțional într-un link (care trece prin urmărirea clicurilor ca orice link).
     */
    private static function randeazaNumaratoare(array $block, int $sfarsit): string
    {
        $pl = max(0, (int) ($block['padding_left'] ?? 0));
        $pr = max(0, (int) ($block['padding_right'] ?? 0));
        $hPad = $pl || $pr ? 'padding-left:' . $pl . 'px;padding-right:' . $pr . 'px;' : '';
        $vPad = 'padding-top:' . max(0, (int) ($block['padding_top'] ?? 0)) . 'px;padding-bottom:' . max(0, (int) ($block['padding_bottom'] ?? 0)) . 'px;';
        $fontStack = self::fontStack((string) ($block['font_family'] ?? ''));
        $latime = NumaratoareEmail::MARIMI[(string) ($block['marime'] ?? 'mare')] ?? 600;
        $inaltime = NumaratoareEmail::inaltime($latime);
        $text = trim((string) ($block['content'] ?? ''));
        $img = '<img src="' . self::esc(NumaratoareEmail::url($block, $sfarsit)) . '" width="' . $latime . '" height="' . $inaltime . '" alt="'
            . self::esc('Timp rămas până pe ' . NumaratoareEmail::textSfarsit($sfarsit)) . '" style="display:inline-block;width:' . $latime
            . 'px;max-width:100%;height:auto;border:0;outline:none;text-decoration:none;vertical-align:top;">';
        $link = self::normalizeLinkUrl((string) ($block['link_url'] ?? ''));
        if ($link !== '') {
            $img = '<a href="' . self::esc($link) . '" target="_blank" style="display:inline-block;max-width:100%;text-decoration:none;border:none;">' . $img . '</a>';
        }
        return '<div style="' . self::fundal($block) . $hPad . $vPad . ($fontStack !== '' ? 'font-family:' . $fontStack . ';' : '')
            . 'text-align:' . self::esc(self::aliniere((string) ($block['align'] ?? 'center'))) . ';">'
            . ($text !== '' ? '<div style="color:' . self::esc(self::culoareSigura((string) ($block['text_color'] ?? ''), '#1f2937'))
                . ';font-size:16px;line-height:1.5;font-weight:600;margin-bottom:12px;">' . self::allowRichTags(self::newlineToBr(self::esc($text))) . '</div>' : '')
            . $img . '</div>';
    }

    /** Sfârșitul de exemplu al unei numărători până la expirarea codului, unde nu e un abonat (builderul, previzualizările). */
    private static function sfarsitExempluCod(): int
    {
        return (new \DateTimeImmutable('today 23:59:59', new \DateTimeZone('Europe/Bucharest')))->modify('+14 days')->getTimestamp();
    }

    public static function injectTrackingPixel(string $html, int $campaignId, int $subscriberId, string $baseUrl): string
    {
        $token = self::base64UrlEncode(
            hash_hmac('sha256', "open|{$campaignId}|{$subscriberId}", self::cheieSemnare(), true)
        );
        $src = rtrim($baseUrl, '/') . '/newsletter/track/open/' . $campaignId . '/' . $subscriberId . '/' . $token;
        $pixel = '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" width="1" height="1" style="display:block;width:1px;height:1px;border:none;opacity:0;" alt="">';
        $closeBody = strripos($html, '</body>');
        if ($closeBody !== false) {
            return substr($html, 0, $closeBody) . $pixel . substr($html, $closeBody);
        }
        return $html . $pixel;
    }

    public static function injectClickTracking(string $html, int $campaignId, int $subscriberId, string $baseUrl): string
    {
        $baseUrl = rtrim($baseUrl, '/');
        return preg_replace_callback(
            '/<a\s+([^>]*?)href=["\']([^"\']+)["\']([^>]*?)>/si',
            static function (array $m) use ($campaignId, $subscriberId, $baseUrl): string {
                $before = $m[1];
                // În HTML, „&” din adresă e scris „&amp;”. Fără decodare,
                // redirecționarea ducea la „?a=1&amp;b=2”, adică parametrul
                // „amp;b”: linkurile cu UTM (utm_source=…&utm_medium=…)
                // ajungeau stricate.
                $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $after = $m[3];
                // Skip: anchors, mailto, tel, already-tracked URLs, unsubscribe links
                if (
                    str_starts_with($url, '#')
                    || str_starts_with($url, 'mailto:')
                    || str_starts_with($url, 'tel:')
                    || str_contains($url, '/newsletter/track/')
                    || str_contains($url, '/newsletter/unsubscribe/')
                ) {
                    return $m[0];
                }
                $token = self::base64UrlEncode(
                    hash_hmac('sha256', "click|{$campaignId}|{$subscriberId}|{$url}", self::cheieSemnare(), true)
                );
                $tracked = $baseUrl . '/newsletter/track/click/' . $campaignId . '/' . $subscriberId . '/' . $token
                    . '?url=' . rawurlencode($url);
                return '<a ' . $before . 'href="' . htmlspecialchars($tracked, ENT_QUOTES, 'UTF-8') . '"' . $after . '>';
            },
            $html
        ) ?? $html;
    }

    public static function handleOpenTrack(PDO $db, int $campaignId, int $subscriberId, string $token): string
    {
        // Și cu cheia veche se numără deschiderea: pixelul nu pune cookie și nu
        // redirecționează nicăieri.
        if (self::semnaturaBuna("open|{$campaignId}|{$subscriberId}", $token) === null) {
            return base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        }
        // Pe un site mutat de pe MailPoet, nimic notat pentru cine a refuzat urmărirea (sau cu nivelul „basic”; E-LEG-01).
        if (WpCompat::mailpoet() && self::faraUrmarireMailPoet($db, [$subscriberId]) !== []) {
            return base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        }

        try {
            $sendStmt = $db->prepare(
                'SELECT id FROM newsletter_campaign_sends WHERE campaign_id = :cid AND subscriber_id = :sid LIMIT 1'
            );
            $sendStmt->execute(['cid' => $campaignId, 'sid' => $subscriberId]);
            $sendId = (int) ($sendStmt->fetchColumn() ?: 0);

            if ($sendId > 0) {
                $db->prepare(
                    'UPDATE newsletter_campaign_sends
                     SET opened_at = COALESCE(opened_at, NOW()), open_count = open_count + 1
                     WHERE id = :id'
                )->execute(['id' => $sendId]);
            }

            $ip = IpClient::adresa();
            $db->prepare(
                'INSERT INTO newsletter_campaign_opens (campaign_id, send_id, opened_at, ip)
                 VALUES (:cid, :sid, NOW(), :ip)'
            )->execute(['cid' => $campaignId, 'sid' => $sendId ?: null, 'ip' => $ip !== '' ? $ip : null]);

            $db->prepare(
                'UPDATE newsletter_campaigns SET total_opens = total_opens + 1 WHERE id = :id'
            )->execute(['id' => $campaignId]);
        } catch (Throwable) {
        }

        return base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    }

    /**
     * Înregistrează clicul și întoarce adresa la care se merge mai departe, sau
     * null dacă semnătura nu se potrivește. Înainte, o semnătură greșită
     * redirecționa oricum la adresa din `?url=`: oricine putea folosi domeniul
     * magazinului ca trambulină spre un site de phishing.
     */
    public static function handleClickTrack(PDO $db, int $campaignId, int $subscriberId, string $token, string $destUrl): ?string
    {
        return self::clicUrmarit($db, $campaignId, $subscriberId, $token, $destUrl)['destinatie'] ?? null;
    }

    /**
     * Ca handleClickTrack, plus semnul `urmarit`: false doar pe un site mutat de pe MailPoet, pentru cine a refuzat urmărirea (sau cu
     * nivelul MailPoet „basic”): clicul nu s-a notat, iar controllerul nu pune nici cookie-ul de atribuire `nl_cid` (E-LEG-01; MailPoet
     * nu pune niciun cookie fără acordul urmăririi). Pe orice alt site, `urmarit` e mereu true (nicio interogare în plus). null dacă
     * semnătura nu se potrivește.
     *
     * @return array{destinatie: string, urmarit: bool}|null
     */
    public static function clicUrmarit(PDO $db, int $campaignId, int $subscriberId, string $token, string $destUrl): ?array
    {
        $semnatura = self::semnaturaBuna("click|{$campaignId}|{$subscriberId}|{$destUrl}", $token);
        if ($semnatura === null) {
            return null;
        }
        // Cheia veche se poate ghici, deci un token doar cu ea e crezut numai
        // pentru o campanie trimisă înainte de cheia nouă și numai dacă adresa
        // chiar apare în acea campanie. Altfel: prima pagină, fără cookie.
        if ($semnatura === 'vechi') {
            $limita = self::limitaCheieVeche();
            if ($campaignId > $limita['campanie'] || $subscriberId > $limita['abonat']
                || !self::adresaEInCampanie($db, $campaignId, $destUrl)) {
                return null;
            }
        }
        // Emailurile trimise înainte de reparația de mai sus au semnat adresa
        // cu „&amp;” în ea; semnătura lor rămâne bună, iar adresa se curăță aici.
        $destUrl = html_entity_decode($destUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Pe un site mutat de pe MailPoet, cine a refuzat urmărirea ajunge la adresă fără ca clicul să se noteze (E-LEG-01).
        if (WpCompat::mailpoet() && self::faraUrmarireMailPoet($db, [$subscriberId]) !== []) {
            return ['destinatie' => $destUrl, 'urmarit' => false];
        }

        try {
            $sendStmt = $db->prepare(
                'SELECT id, email FROM newsletter_campaign_sends WHERE campaign_id = :cid AND subscriber_id = :sid LIMIT 1'
            );
            $sendStmt->execute(['cid' => $campaignId, 'sid' => $subscriberId]);
            $sendRow = $sendStmt->fetch();
            $sendId = (int) ($sendRow['id'] ?? 0);
            $email = (string) ($sendRow['email'] ?? '');

            if ($sendId > 0) {
                $db->prepare(
                    'UPDATE newsletter_campaign_sends
                     SET clicked_at = COALESCE(clicked_at, NOW()), click_count = click_count + 1
                     WHERE id = :id'
                )->execute(['id' => $sendId]);
            }

            $ip = IpClient::adresa();
            $db->prepare(
                'INSERT INTO newsletter_campaign_clicks (campaign_id, subscriber_id, email, url, clicked_at, ip)
                 VALUES (:cid, :sub, :email, :url, NOW(), :ip)'
            )->execute([
                'cid' => $campaignId,
                'sub' => $subscriberId ?: null,
                'email' => $email,
                'url' => substr($destUrl, 0, 2048),
                'ip' => $ip !== '' ? $ip : null,
            ]);

            $db->prepare(
                'UPDATE newsletter_campaigns SET total_clicks = total_clicks + 1 WHERE id = :id'
            )->execute(['id' => $campaignId]);
        } catch (Throwable) {
        }

        return ['destinatie' => $destUrl, 'urmarit' => true];
    }

    private static function buildUnsubscribeToken(int $subscriberId, string $email): string
    {
        $payload = $subscriberId . '|' . strtolower(trim($email));
        $payloadEncoded = self::base64UrlEncode($payload);
        $signature = hash_hmac('sha256', $payloadEncoded, self::cheieSemnare(), true);
        return $payloadEncoded . '.' . self::base64UrlEncode($signature);
    }

    private static function parseUnsubscribeToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || !str_contains($token, '.')) {
            return null;
        }

        [$payloadEncoded, $signatureEncoded] = explode('.', $token, 2);
        if ($payloadEncoded === '' || $signatureEncoded === '') {
            return null;
        }

        $providedSignature = self::base64UrlDecode($signatureEncoded);
        if ($providedSignature === null) {
            return null;
        }
        $potrivire = null;
        foreach (self::cheiNoi() as $cheie) {
            if (hash_equals(hash_hmac('sha256', $payloadEncoded, $cheie, true), $providedSignature)) {
                $potrivire = 'nou';
                break;
            }
        }
        if ($potrivire === null && hash_equals(hash_hmac('sha256', $payloadEncoded, self::cheieVeche(), true), $providedSignature)) {
            $potrivire = 'vechi';
        }
        if ($potrivire === null) {
            return null;
        }

        $payloadRaw = self::base64UrlDecode($payloadEncoded);
        if ($payloadRaw === null || !str_contains($payloadRaw, '|')) {
            return null;
        }

        [$idRaw, $emailRaw] = explode('|', $payloadRaw, 2);
        $id = (int) $idRaw;
        $email = strtolower(trim($emailRaw));
        if ($id <= 0 || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        // Cheia veche contează doar pentru abonații care existau când a apărut
        // cheia nouă (doar ei pot avea un email vechi).
        if ($potrivire === 'vechi' && $id > self::limitaCheieVeche()['abonat']) {
            return null;
        }

        return [
            'id' => $id,
            'email' => $email,
            'vechi' => $potrivire === 'vechi',
        ];
    }

    public static function appBaseUrl(): string
    {
        $config = require __DIR__ . '/../../config/app.php';
        $configured = rtrim((string) ($config['url'] ?? ''), '/');
        if ($configured !== '') {
            return $configured;
        }

        $https = (string) ($_SERVER['HTTPS'] ?? '');
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '') {
            return '';
        }
        $scheme = ($https !== '' && $https !== 'off') ? 'https' : 'http';
        return $scheme . '://' . $host;
    }

    /** Cheia de semnare din .env: 64 de cifre hexazecimale mici (de exemplu cheia derivată a unui site existent, înghețată la adoptare). */
    public const CHEIE_SEMNARE_ENV = 'NEWSLETTER_CHEIE_SEMNARE';

    /** Cheia secretă din tabelul settings (nu iese niciodată prin Settings::all). */
    public const CHEIE_SETARE = 'newsletter_cheie_semnare';

    private static ?string $cheieSemnare = null;

    /**
     * Cheia cu care se semnează linkurile noi (dezabonare, pixel, clic).
     *
     * Cheia veche era calculată din adresa site-ului, numele bazei și o sare
     * scrisă în codul vechi (cheieVeche), iar codul e public: cine ghicea numele bazei putea dezabona
     * toată lista sau falsifica linkuri. Acum e un secret aleator:
     * NEWSLETTER_SECRET din .env dacă există, altfel 32 de octeți aleatori
     * generați o singură dată și păstrați în baza de date (nimic de configurat).
     */
    private static function cheieSemnare(): string
    {
        if (self::$cheieSemnare !== null) {
            return self::$cheieSemnare;
        }
        self::limitaCheieVeche();
        $dinEnv = trim((string) Env::get('NEWSLETTER_SECRET', ''));
        if ($dinEnv !== '') {
            return self::$cheieSemnare = $dinEnv;
        }
        $dinBaza = self::cheieDinBaza(true);
        if ($dinBaza === '') {
            throw new RuntimeException('Nu am putut citi cheia de semnare a newsletterului.');
        }
        return self::$cheieSemnare = $dinBaza;
    }

    /** Cheia din baza de date; la nevoie o creează (o singură dată, fără cursă). */
    private static function cheieDinBaza(bool $creeaza): string
    {
        try {
            $config = require __DIR__ . '/../../config/app.php';
            $db = Database::connection($config['db']);
            if (!$db instanceof PDO) {
                return '';
            }
            $citeste = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
            $citeste->execute(['k' => self::CHEIE_SETARE]);
            $cheie = (string) ($citeste->fetchColumn() ?: '');
            if (strlen($cheie) < 32 && $creeaza) {
                // În codul comun prin Settings::secretGenerat (64 hex, ca în codul vechi): două cereri simultane primesc aceeași
                // cheie (INSERT IGNORE), iar un rând golit (încărcarea copiei de verificare o golește, ca linkurile site-ului
                // adevărat să nu meargă pe copie) se înlocuiește o singură dată.
                $cheie = Settings::secretGenerat($db, self::CHEIE_SETARE);
            }
            return strlen($cheie) >= 32 ? $cheie : '';
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Cheile noi (secrete) acceptate la verificare: cea curentă și cea din bază
     * (dacă între timp s-a pus NEWSLETTER_SECRET în .env).
     */
    private static function cheiNoi(): array
    {
        $chei = [];
        try {
            $chei[] = self::cheieSemnare();
        } catch (Throwable) {
        }
        $dinBaza = self::cheieDinBaza(false);
        if ($dinBaza !== '') {
            $chei[] = $dinBaza;
        }
        return array_values(array_unique($chei));
    }

    /**
     * Ce cheie a semnat tokenul: „nou” (secretă), „vechi” (cea ghicibilă, doar
     * pentru emailurile trimise înainte, cu restricțiile de la fiecare folosire)
     * sau null.
     */
    private static function semnaturaBuna(string $mesaj, string $token): ?string
    {
        foreach (self::cheiNoi() as $cheie) {
            if (hash_equals(self::base64UrlEncode(hash_hmac('sha256', $mesaj, $cheie, true)), $token)) {
                return 'nou';
            }
        }
        if (hash_equals(self::base64UrlEncode(hash_hmac('sha256', $mesaj, self::cheieVeche(), true)), $token)) {
            return 'vechi';
        }
        return null;
    }

    /**
     * Semnătura unui link din emailurile automatizărilor (App\Support\Automatizari\Trimitere: pixelul și clicurile), cu
     * aceeași cheie secretă ca linkurile newsletterului; mesajul are prefixul lui („automatizare|…”), deci nu se poate
     * folosi ca semnătura unui link de campanie sau de dezabonare.
     */
    public static function semneaza(string $mesaj): string
    {
        return self::base64UrlEncode(hash_hmac('sha256', $mesaj, self::cheieSemnare(), true));
    }

    /** Semnătura e făcută de noi, cu o cheie nouă (cheia veche, ghicibilă, nu contează aici: n-a semnat niciodată un astfel de link). */
    public static function semnaturaNoua(string $mesaj, string $token): bool
    {
        foreach (self::cheiNoi() as $cheie) {
            if (hash_equals(self::base64UrlEncode(hash_hmac('sha256', $mesaj, $cheie, true)), $token)) {
                return true;
            }
        }
        return false;
    }

    /** Antetele dezabonării „cu un clic” (List-Unsubscribe, RFC 8058) pentru un email trimis unui abonat. */
    public static function anteteListaDezabonare(string $unsubscribeUrl): array
    {
        return self::anteteDezabonare($unsubscribeUrl);
    }

    /** Pragul pentru cheia veche, lângă cheie în settings (ascuns la fel). */
    public const LIMITA_SETARE = 'newsletter_cheie_limita';

    private static ?array $limitaVeche = null;

    /**
     * Cea mai mare campanie și cel mai mare abonat de când a apărut cheia nouă:
     * doar ei pot avea linkuri semnate cu cheia veche. Se scrie o singură dată
     * (INSERT IGNORE), la prima folosire după actualizare (ensureSchema, cron,
     * prima semnare).
     *
     * @return array{campanie:int, abonat:int}
     */
    public static function limitaCheieVeche(?PDO $db = null): array
    {
        if (self::$limitaVeche !== null) {
            return self::$limitaVeche;
        }
        $nimic = ['campanie' => 0, 'abonat' => 0];
        try {
            if (!$db instanceof PDO) {
                $config = require __DIR__ . '/../../config/app.php';
                $db = Database::connection($config['db']);
            }
            if (!$db instanceof PDO) {
                return $nimic;
            }
            $citeste = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
            $citeste->execute(['k' => self::LIMITA_SETARE]);
            $brut = (string) ($citeste->fetchColumn() ?: '');
            if ($brut === '') {
                $campanie = (int) ($db->query('SELECT COALESCE(MAX(id), 0) FROM newsletter_campaigns')->fetchColumn() ?: 0);
                $abonat = (int) ($db->query('SELECT COALESCE(MAX(id), 0) FROM newsletter_subscribers')->fetchColumn() ?: 0);
                $db->prepare('INSERT IGNORE INTO settings (`key`, `value`) VALUES (:k, :v)')->execute([
                    'k' => self::LIMITA_SETARE,
                    'v' => json_encode(['campanie' => $campanie, 'abonat' => $abonat]),
                ]);
                $citeste->execute(['k' => self::LIMITA_SETARE]);
                $brut = (string) ($citeste->fetchColumn() ?: '');
            }
            $date = json_decode($brut, true);
            if (!is_array($date)) {
                return $nimic;
            }
            return self::$limitaVeche = [
                'campanie' => max(0, (int) ($date['campanie'] ?? 0)),
                'abonat' => max(0, (int) ($date['abonat'] ?? 0)),
            ];
        } catch (Throwable) {
            return $nimic;
        }
    }

    /**
     * Adresa apare în campanie (în HTML-ul salvat sau în blocurile ei),
     * normalizată ca la semnare: „&amp;” decodat și spațiile de la capete scoase.
     */
    private static function adresaEInCampanie(PDO $db, int $campaignId, string $destUrl): bool
    {
        $stmt = $db->prepare('SELECT subject, html_content, blocks_json FROM newsletter_campaigns WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $campaignId]);
        $rand = $stmt->fetch();
        if (!is_array($rand)) {
            return false;
        }
        $surse = [(string) ($rand['html_content'] ?? '')];
        $blocuri = json_decode((string) ($rand['blocks_json'] ?? ''), true);
        if (is_array($blocuri) && $blocuri !== []) {
            try {
                $surse[] = self::renderHtmlFromBlocks($blocuri, (string) ($rand['subject'] ?? ''));
            } catch (Throwable) {
            }
        }
        $norm = static fn(string $u): string => trim(html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $cautat = $norm($destUrl);
        if ($cautat === '') {
            return false;
        }
        foreach ($surse as $html) {
            if (preg_match_all('/<a\s[^>]*?href=["\']([^"\']+)["\']/si', $html, $m)) {
                foreach ($m[1] as $href) {
                    if ($norm($href) === $cautat) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Cheia de dinainte (ghicibilă): doar pentru verificarea linkurilor deja trimise. În codul comun e cheia din WP-17
     * (DB-17): `.env NEWSLETTER_CHEIE_SEMNARE` (cheia fixă a site-ului, scrisă la adoptare) → `site.json
     * newsletter_sare_semnatura` (derivarea veche a site-ului, cu sarea din codul lui vechi) → derivarea cu LICENTA_SITE drept sare (un site nou: n-are linkuri vechi, iar pragul lui e 0).
     * Derivarea folosește APP_URL și numele bazei, deci o schimbare a lor rupe linkurile vechi: de aceea, la adoptare,
     * cheia derivată se scrie în .env (docs/MIGRARI.md, „Pe server, la adoptare”). Linkurile noi nu o mai folosesc.
     */
    private static function cheieVeche(): string
    {
        $cheie = trim((string) Env::get(self::CHEIE_SEMNARE_ENV, ''));
        if (preg_match('/^[0-9a-f]{64}$/', $cheie) === 1) {
            return $cheie;
        }
        return self::cheieDerivata(self::sareSemnatura());
    }

    /**
     * Cheia derivată cu o sare (formula codului de dinainte, unde sarea era numele site-ului scris în cod). Publică pentru
     * scripts/diagnostic.php (cheia de scris în .env la adoptare) și pentru teste.
     */
    public static function cheieDerivata(string $sare): string
    {
        $config = require __DIR__ . '/../../config/app.php';
        $url = (string) ($config['url'] ?? '');
        $dbName = (string) ($config['db']['database'] ?? '');
        return hash('sha256', 'newsletter-unsubscribe|' . $url . '|' . $dbName . '|' . $sare);
    }

    /**
     * Cheile derivate din cheia SECRETĂ a newsletterului (NEWSLETTER_SECRET sau `newsletter_cheie_semnare`) pentru un scop anume (pista E:
     * jetonul `ax1.` al adreselor în forma MailPoet, MailPoetCompat\Jetoane): HMAC-SHA256 al scopului, câte una pe cheie acceptată (cea
     * curentă întâi, ca la verificarea semnăturilor). Niciodată din cheia veche, ghicibilă (cheieDerivata). [] dacă nicio cheie nu se
     * poate citi: linkurile nu se pot face și nici verifica (fail-closed).
     *
     * @return list<string>
     */
    public static function cheiScop(string $scop): array
    {
        return array_values(array_map(static fn (string $c): string => hash_hmac('sha256', 'scop|' . $scop, $c, true), self::cheiNoi()));
    }

    /** Sarea derivării: site.json → newsletter_sare_semnatura, altfel LICENTA_SITE. */
    private static function sareSemnatura(): string
    {
        $sare = DateSite::site('newsletter_sare_semnatura');
        return is_string($sare) && trim($sare) !== '' ? trim($sare) : trim((string) Env::get('LICENTA_SITE', ''));
    }

    /**
     * De unde vine cheia de semnare: „env” (cheia fixă din .env), „site.json” (derivarea veche a site-ului) sau „licenta”
     * (derivarea cu LICENTA_SITE). O valoare din .env care nu are forma cerută se ignoră și se spune („env_gresit”).
     */
    public static function sursaCheiiSemnare(): string
    {
        $cheie = trim((string) Env::get(self::CHEIE_SEMNARE_ENV, ''));
        if (preg_match('/^[0-9a-f]{64}$/', $cheie) === 1) {
            return 'env';
        }
        if ($cheie !== '') {
            return 'env_gresit';
        }
        $sare = DateSite::site('newsletter_sare_semnatura');
        return is_string($sare) && trim($sare) !== '' ? 'site.json' : 'licenta';
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $normalized = strtr($value, '-_', '+/');
        $padding = strlen($normalized) % 4;
        if ($padding > 0) {
            $normalized .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode($normalized, true);
        return $decoded === false ? null : $decoded;
    }

    /** Emailul are un bloc de tipul dat (și într-o coloană)? */
    private static function areTip(array $blocuri, string $tip): bool
    {
        foreach ($blocuri as $bloc) {
            if (!is_array($bloc)) {
                continue;
            }
            if (($bloc['type'] ?? '') === $tip) {
                return true;
            }
            foreach (is_array($bloc['columns'] ?? null) ? $bloc['columns'] : [] as $coloana) {
                if (is_array($coloana) && self::areTip($coloana, $tip)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Emailul are o poză sau un buton „outlook” (cheia `outlook` = 1, pusă de șabloane și de blocurile noi)? */
    private static function areOutlook(array $blocuri): bool
    {
        foreach ($blocuri as $bloc) {
            if (!is_array($bloc)) {
                continue;
            }
            if (!empty($bloc['outlook']) && in_array($bloc['type'] ?? '', ['image', 'button'], true)) {
                return true;
            }
            foreach (is_array($bloc['columns'] ?? null) ? $bloc['columns'] : [] as $coloana) {
                if (is_array($coloana) && self::areOutlook($coloana)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function wrapDeviceHide(array $block, string $html): string
    {
        $classes = [];
        if (!empty($block['hide_desktop'])) { $classes[] = 'nl-hide-desktop'; }
        if (!empty($block['hide_tablet']))  { $classes[] = 'nl-hide-tablet'; }
        if (!empty($block['hide_mobile']))  { $classes[] = 'nl-hide-mobile'; }
        if ($classes === []) {
            return $html;
        }
        return '<div class="' . implode(' ', $classes) . '">' . $html . '</div>';
    }

    private static function renderBlock(array $block): string
    {
        $type = (string) ($block['type'] ?? 'text');
        $pl = max(0, (int) ($block['padding_left'] ?? 0));
        $pr = max(0, (int) ($block['padding_right'] ?? 0));
        $pt = max(0, (int) ($block['padding_top'] ?? 0));
        $pb = max(0, (int) ($block['padding_bottom'] ?? 0));
        $bgImg = trim((string) ($block['bg_image'] ?? ''));
        $bgSize = in_array($block['bg_size'] ?? '', ['cover','contain','auto']) ? $block['bg_size'] : 'cover';
        // Padding is now applied directly to each block's outer div (not a wrapper) so background fills full width
        $hPad = $pl || $pr ? 'padding-left:' . $pl . 'px;padding-right:' . $pr . 'px;' : '';
        // Vertical spacing is fully user-controlled (no automatic gaps between sections).
        $vPad = 'padding-top:' . $pt . 'px;padding-bottom:' . $pb . 'px;';
        $fontStack = self::fontStack((string) ($block['font_family'] ?? ''));
        $fontStyle = $fontStack !== '' ? 'font-family:' . $fontStack . ';' : '';
        // bg_image: injected into the inner block's own style
        $bgStyle = '';
        if ($bgImg !== '') {
            $bgImgUrl = self::absoluteMediaUrl($bgImg);
            $bgStyle = "background-image:url('" . self::esc($bgImgUrl) . "');background-size:{$bgSize};background-repeat:no-repeat;background-position:center;";;
        }
        if ($type === 'header') {
            $desktopSize = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 34);
            $mobileSize = self::normalizeFontSize((int) ($block['font_size_mobile'] ?? $desktopSize), $desktopSize);
            // Enter în textul titlului = rând nou în email (ca la blocul Text; portul 48aefa3).
            $contentHtml = self::allowRichTags(self::newlineToBr(self::esc((string) ($block['content'] ?? ''))));
            $hdrBg = self::fundal($block, '#1a7a5e');
            return '<div class="nl-text-desktop" style="display:block;text-align:' . self::esc((string) ($block['align'] ?? 'center')) . ';' . $hdrBg . $bgStyle . $hPad . $vPad . $fontStyle . 'color:' . self::esc((string) ($block['text_color'] ?? '#ffffff')) . ';font-size:' . $desktopSize . 'px;font-weight:700;">'
                . $contentHtml
                . '</div>'
                . '<div class="nl-text-mobile" style="display:none;text-align:' . self::esc((string) ($block['align'] ?? 'center')) . ';' . $hdrBg . $bgStyle . $hPad . $vPad . $fontStyle . 'color:' . self::esc((string) ($block['text_color'] ?? '#ffffff')) . ';font-size:' . $mobileSize . 'px;font-weight:700;">'
                . $contentHtml
                . '</div>';
        }
        if ($type === 'text') {
            $desktopSize = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 15);
            $mobileSize = self::normalizeFontSize((int) ($block['font_size_mobile'] ?? $desktopSize), $desktopSize);
            $contentHtml = self::renderTextWithLinks((string) ($block['content'] ?? ''));
            $txtBg = self::fundal($block);
            return '<div class="nl-text-desktop" style="display:block;text-align:' . self::esc((string) ($block['align'] ?? 'left')) . ';' . $txtBg . $bgStyle . $hPad . $vPad . $fontStyle . 'color:' . self::esc((string) ($block['text_color'] ?? '#1f2937')) . ';font-size:' . $desktopSize . 'px;line-height:1.6;">'
                . $contentHtml
                . '</div>'
                . '<div class="nl-text-mobile" style="display:none;text-align:' . self::esc((string) ($block['align'] ?? 'left')) . ';' . $txtBg . $bgStyle . $hPad . $vPad . $fontStyle . 'color:' . self::esc((string) ($block['text_color'] ?? '#1f2937')) . ';font-size:' . $mobileSize . 'px;line-height:1.6;">'
                . $contentHtml
                . '</div>';
        }
        if ($type === 'image') {
            $url = self::absoluteMediaUrl((string) ($block['image_url'] ?? ''));
            if ($url === '') {
                return '';
            }
            $imgWidth  = min(100, max(10, (int) ($block['width'] ?? 100)));
            $imgAlign  = self::esc((string) ($block['align'] ?? 'center'));
            $imgRadius = max(0, (int) ($block['border_radius'] ?? 0));
            // O poză „outlook” are și lățimea în pixeli în etichetă (lățimea cadrului fără margini, cât arată procentul).
            $latimeOutlook = !empty($block['outlook']) ? ' width="' . max(1, (int) floor(max(0, self::$latimeCadru - $pl - $pr) * $imgWidth / 100)) . '"' : '';
            $imgTag = '<img src="' . self::esc($url) . '" alt="' . self::esc((string) ($block['alt'] ?? '')) . '"' . $latimeOutlook . ' style="width:' . $imgWidth . '%;max-width:100%;height:auto;border-radius:' . $imgRadius . 'px;border:none;display:inline-block;vertical-align:top;">';
            $imgLink = self::normalizeLinkUrl((string) ($block['link_url'] ?? ''));
            if ($imgLink !== '') {
                $imgTag = '<a href="' . self::esc($imgLink) . '" target="_blank" style="text-decoration:none;border:none;">' . $imgTag . '</a>';
            }
            return '<div style="' . $vPad . $hPad . 'text-align:' . $imgAlign . ';' . self::fundal($block) . $bgStyle . '">' . $imgTag . '</div>';
        }
        if ($type === 'button') {
            $fontSize = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 16);
            $padV = min(40, max(2, (int) ($block['btn_pad_v'] ?? 11)));
            $padH = min(80, max(4, (int) ($block['btn_pad_h'] ?? 22)));
            if (!empty($block['outlook'])) {
                // Butonul „outlook” (30 nov 2026): același buton, într-un tabel; Outlook pe Windows nu pune spațiu în jurul unui
                // link, deci culoarea și spațiul le dă celula (bgcolor, mso-padding-alt). Ceilalți clienți îl văd ca înainte.
                $culoareButon = self::esc(self::culoareSigura((string) ($block['button_color'] ?? ''), '#2d7d5f'));
                $raza = max(0, (int) ($block['border_radius'] ?? $block['radius'] ?? 6));
                return '<div style="' . $vPad . $hPad . self::fundal($block) . $bgStyle . '">'
                    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="' . self::esc(self::aliniere((string) ($block['align'] ?? 'center'))) . '">'
                    . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;"><tr>'
                    . '<td bgcolor="' . $culoareButon . '" style="background:' . $culoareButon . ';border-radius:' . $raza . 'px;mso-padding-alt:' . $padV . 'px ' . $padH . 'px;">'
                    . '<a href="' . self::esc(self::linkButon((string) ($block['url'] ?? '#'))) . '" target="_blank" style="display:inline-block;background:' . $culoareButon . ';color:'
                    . self::esc(self::culoareSigura((string) ($block['text_color'] ?? ''), '#ffffff')) . ';padding:' . $padV . 'px ' . $padH . 'px;border-radius:' . $raza
                    . 'px;text-decoration:none;font-weight:700;font-size:' . $fontSize . 'px;' . $fontStyle . '">' . self::esc((string) ($block['label'] ?? 'Buton')) . '</a>'
                    . '</td></tr></table></td></tr></table></div>';
            }
            return '<div style="text-align:' . self::esc((string) ($block['align'] ?? 'center')) . ';' . $vPad . $hPad . self::fundal($block) . $bgStyle . '"><a href="' . self::esc(self::linkButon((string) ($block['url'] ?? '#'))) . '" style="display:inline-block;background:' . self::esc((string) ($block['button_color'] ?? '#2d7d5f')) . ';color:' . self::esc((string) ($block['text_color'] ?? '#ffffff')) . ';padding:' . $padV . 'px ' . $padH . 'px;border-radius:' . max(0, (int) ($block['border_radius'] ?? $block['radius'] ?? 6)) . 'px;text-decoration:none;font-weight:700;font-size:' . $fontSize . 'px;">' . self::esc((string) ($block['label'] ?? 'Buton')) . '</a></div>';
        }
        if ($type === 'divider') {
            return '<div style="' . self::fundal($block) . $bgStyle . $hPad . $vPad . '"><hr style="border:none;border-top:' . max(1,(int)($block['thickness']??1)) . 'px solid ' . self::esc((string) ($block['color'] ?? $block['line_color'] ?? '#dbe2ea')) . ';margin:0 auto;width:' . min(100,max(10,(int)($block['width']??80))) . '%;"></div>';
        }
        if ($type === 'video') {
            // Niciun client de email nu redă video în mesaj: Gmail, Outlook și
            // Apple Mail scot `<video>` și `<iframe>`. Trimitem coperta cu un
            // buton de play desenat sub ea, totul într-un link către videoclip.
            $videoUrl = self::normalizeLinkUrl((string) ($block['video_url'] ?? ''));
            if ($videoUrl === '') {
                // Un fișier urcat la noi („/uploads/…/clip.mp4") e o adresă
                // relativă; în email trebuie să plece completă.
                $videoUrl = self::absoluteMediaUrl((string) ($block['video_url'] ?? ''));
            }
            $coperta = self::absoluteMediaUrl((string) ($block['thumbnail_url'] ?? ''));
            if ($videoUrl === '' && $coperta === '') {
                return '';
            }
            $latime = min(100, max(20, (int) ($block['width'] ?? 100)));
            $raza = max(0, (int) ($block['border_radius'] ?? 10));
            $aliniere = self::esc((string) ($block['align'] ?? 'center'));
            $fundal = self::fundal($block);
            $titlu = trim((string) ($block['title'] ?? ''));
            $etichetaButon = trim((string) ($block['label'] ?? '')) !== ''
                ? (string) $block['label']
                : '▶ Vezi videoclipul';
            $culoareButon = self::esc((string) ($block['button_color'] ?? '#2d7d5f'));
            $culoareText = self::esc((string) ($block['text_color'] ?? '#ffffff'));

            $interior = '';
            if ($coperta !== '') {
                $imagine = '<img src="' . self::esc($coperta) . '"'
                    . ' alt="' . self::esc($titlu !== '' ? $titlu : 'Deschide videoclipul') . '"'
                    . ' style="width:' . $latime . '%;max-width:100%;height:auto;border:none;'
                    . 'border-radius:' . $raza . 'px;display:inline-block;vertical-align:top;">';
                $interior .= $videoUrl !== ''
                    ? '<a href="' . self::esc($videoUrl) . '" target="_blank" style="text-decoration:none;border:none;">' . $imagine . '</a>'
                    : $imagine;
            }
            if ($titlu !== '') {
                $interior .= '<div style="margin-top:10px;' . $fontStyle . 'font-size:15px;font-weight:600;color:'
                    . self::esc((string) ($block['title_color'] ?? '#1f2937')) . ';">'
                    . self::esc($titlu) . '</div>';
            }
            if ($videoUrl !== '') {
                $interior .= '<div style="margin-top:' . ($coperta !== '' || $titlu !== '' ? 12 : 0) . 'px;">'
                    . '<a href="' . self::esc($videoUrl) . '" target="_blank"'
                    . ' style="display:inline-block;background:' . $culoareButon . ';color:' . $culoareText . ';'
                    . 'padding:11px 22px;border-radius:' . max(0, (int) ($block['button_radius'] ?? 6)) . 'px;'
                    . 'text-decoration:none;font-weight:700;font-size:15px;' . $fontStyle . '">'
                    . self::esc($etichetaButon) . '</a></div>';
            }

            return '<div style="text-align:' . $aliniere . ';' . $fundal . $bgStyle . $hPad . $vPad . '">'
                . $interior . '</div>';
        }
        if ($type === 'quote') {
            $qColor = self::esc((string) ($block['text_color'] ?? '#166534'));
            $autor = trim((string) ($block['author'] ?? ''));
            return '<div style="background:' . self::esc((string) ($block['background'] ?? '#f0fdf4')) . ';' . $bgStyle
                . 'border-left:4px solid ' . self::esc((string) ($block['border_color'] ?? '#2d7d5f')) . ';'
                . $vPad . 'padding-left:' . ($pl > 0 ? $pl : 16) . 'px;padding-right:' . $pr . 'px;' . $fontStyle
                . 'text-align:' . self::esc((string) ($block['align'] ?? 'left')) . ';">'
                . '<div style="color:' . $qColor . ';font-style:italic;font-size:' . self::normalizeFontSize((int) ($block['font_size'] ?? 0), 16) . 'px;line-height:1.6;">&bdquo;'
                . self::allowRichTags(self::newlineToBr(self::esc((string) ($block['content'] ?? '')))) . '&rdquo;</div>'
                . ($autor !== '' ? '<div style="font-size:12px;color:' . $qColor . ';opacity:.7;margin-top:5px;">— ' . self::esc($autor) . '</div>' : '')
                . '</div>';
        }
        if ($type === 'social') {
            $links  = is_array($block['links'] ?? null) ? $block['links'] : [];
            $size   = max(20, min(80, (int) ($block['icon_size'] ?? 32)));
            $align  = self::esc((string) ($block['align'] ?? 'center'));
            $bg     = self::esc((string) ($block['background'] ?? '#ffffff'));
            $half   = (int) round($size * 0.5);
            $svgPaths = [
                'facebook'  => ['#1877f2','M18 2h-3a5 5 0 00-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 011-1h3z'],
                'instagram' => ['#e1306c','M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069zM12 0C8.741 0 8.333.014 7.053.072 2.695.272.273 2.69.073 7.052.014 8.333 0 8.741 0 12c0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98C8.333 23.986 8.741 24 12 24c3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98C15.668.014 15.259 0 12 0zm0 5.838a6.162 6.162 0 100 12.324 6.162 6.162 0 000-12.324zM12 16a4 4 0 110-8 4 4 0 010 8zm6.406-11.845a1.44 1.44 0 100 2.881 1.44 1.44 0 000-2.881z'],
                'twitter'   => ['#000000','M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-4.714-6.231-5.401 6.231H2.744l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z'],
                'linkedin'  => ['#0a66c2','M20.447 20.452h-3.554v-5.569c0-1.328-.027-3.037-1.852-3.037-1.853 0-2.136 1.445-2.136 2.939v5.667H9.351V9h3.414v1.561h.046c.477-.9 1.637-1.85 3.37-1.85 3.601 0 4.267 2.37 4.267 5.455v6.286zM5.337 7.433a2.062 2.062 0 01-2.063-2.065 2.064 2.064 0 112.063 2.065zm1.782 13.019H3.555V9h3.564v11.452zM22.225 0H1.771C.792 0 .774 0 .774 1.729v20.542C0 23.227.792 24 1.771 24h20.451C23.2 24 24 23.227 24 22.271V1.729C24 .774 23.2 0 22.222 0h.003z'],
                'youtube'   => ['#ff0000','M23.495 6.205a3.007 3.007 0 00-2.088-2.088c-1.87-.501-9.396-.501-9.396-.501s-7.507-.01-9.396.501A3.007 3.007 0 00.527 6.205a31.247 31.247 0 00-.522 5.805 31.247 31.247 0 00.522 5.783 3.007 3.007 0 002.088 2.088c1.868.502 9.396.502 9.396.502s7.506 0 9.396-.502a3.007 3.007 0 002.088-2.088 31.247 31.247 0 00.5-5.783 31.247 31.247 0 00-.5-5.805zM9.609 15.601V8.408l6.264 3.602z'],
                'tiktok'    => ['#010101','M19.59 6.69a4.83 4.83 0 01-3.77-4.25V2h-3.45v13.67a2.89 2.89 0 01-2.88 2.5 2.89 2.89 0 01-2.89-2.89 2.89 2.89 0 012.89-2.89c.28 0 .54.04.79.1V9.01a6.33 6.33 0 00-.79-.05 6.34 6.34 0 00-6.34 6.34 6.34 6.34 0 006.34 6.34 6.34 6.34 0 006.33-6.34V9.02a8.19 8.19 0 004.77 1.52V7.1a4.85 4.85 0 01-1-.41z'],
                'pinterest' => ['#e60023','M12.017 0C5.396 0 .029 5.367.029 11.987c0 5.079 3.158 9.417 7.618 11.162-.105-.949-.2-2.405.042-3.441.218-.937 1.407-5.965 1.407-5.965s-.359-.719-.359-1.782c0-1.668.967-2.914 2.171-2.914 1.023 0 1.518.769 1.518 1.69 0 1.029-.655 2.568-.994 3.995-.283 1.194.599 2.169 1.777 2.169 2.133 0 3.772-2.249 3.772-5.495 0-2.873-2.064-4.882-5.012-4.882-3.414 0-5.418 2.561-5.418 5.207 0 1.031.397 2.138.893 2.738a.36.36 0 01.083.345l-.333 1.36c-.053.22-.174.267-.402.161-1.499-.698-2.436-2.889-2.436-4.649 0-3.785 2.75-7.262 7.929-7.262 4.163 0 7.398 2.967 7.398 6.931 0 4.136-2.607 7.464-6.227 7.464-1.216 0-2.359-.632-2.75-1.378l-.748 2.853c-.271 1.043-1.002 2.35-1.492 3.146C9.57 23.812 10.763 24 12.017 24c6.624 0 11.99-5.367 11.99-11.987C24.007 5.367 18.641.001 12.017.001z'],
            ];
            $icons = '';
            foreach ($links as $link) {
                $platform = strtolower((string) ($link['platform'] ?? 'facebook'));
                $known    = isset($svgPaths[$platform]) ? $platform : 'facebook';
                $url      = (string) ($link['url'] ?? '#');
                [$color, $path] = $svgPaths[$known];
                // Gmail (and most webmail clients) strip inline <svg>, leaving only the
                // colored circle. Use a hosted PNG via <img> instead; keep the circle as
                // the link background so it still looks right when images are blocked.
                $iconUrl = self::absoluteMediaUrl('/assets/img/social/' . $known . '.png');
                $icons .= '<a href="' . self::esc($url ?: '#') . '" style="display:inline-block;width:' . $size . 'px;height:' . $size . 'px;background:' . $color . ';border-radius:50%;margin:0 4px;text-decoration:none;" target="_blank">'
                    . '<img src="' . self::esc($iconUrl) . '" alt="' . self::esc(ucfirst($known)) . '" width="' . $size . '" height="' . $size . '" style="display:block;width:' . $size . 'px;height:' . $size . 'px;border:0;border-radius:50%;">'
                    . '</a>';
            }
            return '<div style="background:' . $bg . ';' . $bgStyle . $hPad . $vPad . 'text-align:' . $align . ';">' . ($icons ?: '') . '</div>';
        }
        if ($type === 'logo') {
            // Logo-ul site-ului (tema, altfel setările emailurilor sau ale magazinului) pe fundalul blocului (alb implicit);
            // fără nicio poză, numele magazinului scris mare. O poză aleasă în bloc are întâietate.
            $siteLogo = self::logoSite();
            $poza = trim((string) ($block['image_url'] ?? ''));
            $poza = self::absoluteMediaUrl($poza !== '' ? $poza : (string) $siteLogo['url']);
            $latime = min(600, max(40, (int) ($block['width'] ?? 160)));
            $link = self::normalizeLinkUrl((string) ($block['link_url'] ?? '/'));
            $alt = trim((string) ($block['alt'] ?? ''));
            $alt = $alt !== '' ? $alt : (string) $siteLogo['alt'];
            if ($poza !== '') {
                $interior = '<img src="' . self::esc($poza) . '" alt="' . self::esc($alt) . '" width="' . $latime . '"'
                    . ' style="width:' . $latime . 'px;max-width:100%;height:auto;border:none;display:inline-block;vertical-align:top;">';
            } else {
                $interior = '<span style="display:inline-block;' . $fontStyle . 'color:' . self::esc(self::culoareSigura((string) ($block['text_color'] ?? ''), '#1f2937'))
                    . ';font-size:' . self::normalizeFontSize((int) ($block['font_size'] ?? 0), 24) . 'px;font-weight:700;letter-spacing:.06em;line-height:1.2;">'
                    . self::esc((string) $siteLogo['alt']) . '</span>';
            }
            if ($link !== '') {
                $interior = '<a href="' . self::esc($link) . '" target="_blank" style="text-decoration:none;border:none;">' . $interior . '</a>';
            }
            return '<div style="' . self::fundal($block) . $bgStyle . $hPad . $vPad . 'text-align:' . self::esc(self::aliniere((string) ($block['align'] ?? 'center'))) . ';">'
                . $interior . '</div>';
        }
        if ($type === 'menu') {
            // Meniul magazinului: categoriile (sau orice link) pe un rând, care se rupe singur pe telefon.
            $culoare = self::esc(self::culoareSigura((string) ($block['text_color'] ?? ''), '#1f2937'));
            $marime = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 14);
            $linkuri = '';
            foreach (is_array($block['items'] ?? null) ? $block['items'] : [] as $item) {
                $eticheta = trim((string) ($item['label'] ?? ''));
                if ($eticheta === '') {
                    continue;
                }
                $adresa = self::normalizeLinkUrl((string) ($item['url'] ?? ''));
                $linkuri .= '<a href="' . self::esc($adresa !== '' ? $adresa : '#') . '" target="_blank" style="display:inline-block;padding:6px 12px;'
                    . $fontStyle . 'color:' . $culoare . ';font-size:' . $marime . 'px;font-weight:600;line-height:1.4;text-decoration:none;">'
                    . self::esc($eticheta) . '</a>';
            }
            if ($linkuri === '') {
                return '';
            }
            return '<div style="' . self::fundal($block) . $bgStyle . $hPad . $vPad . 'text-align:' . self::esc(self::aliniere((string) ($block['align'] ?? 'center'))) . ';">'
                . $linkuri . '</div>';
        }
        if ($type === 'coupon') {
            $cod = trim((string) ($block['code'] ?? ''));
            if ($cod === '') {
                return '';
            }
            $culoareText = self::esc(self::culoareSigura((string) ($block['text_color'] ?? ''), '#1f2937'));
            $text = trim((string) ($block['content'] ?? ''));
            $nota = trim((string) ($block['note'] ?? ''));
            return '<div style="' . self::fundal($block) . $bgStyle . $hPad . $vPad . $fontStyle . 'text-align:' . self::esc(self::aliniere((string) ($block['align'] ?? 'center'))) . ';">'
                . ($text !== '' ? '<div style="color:' . $culoareText . ';font-size:15px;line-height:1.5;margin-bottom:10px;">' . self::allowRichTags(self::newlineToBr(self::esc($text))) . '</div>' : '')
                . '<div style="display:inline-block;border:2px dashed ' . self::esc(self::culoareSigura((string) ($block['border_color'] ?? ''), '#2d7d5f')) . ';border-radius:8px;'
                . 'padding:12px 22px;background:' . self::esc(self::culoareSigura((string) ($block['code_background'] ?? ''), '#f0fdf4')) . ';'
                . 'color:' . self::esc(self::culoareSigura((string) ($block['code_color'] ?? ''), '#14532d')) . ';font-size:' . self::normalizeFontSize((int) ($block['font_size'] ?? 0), 24) . 'px;'
                . "font-weight:700;letter-spacing:.12em;font-family:'Courier New',Courier,monospace;\">" . self::esc($cod) . '</div>'
                . ($nota !== '' ? '<div style="color:' . $culoareText . ';font-size:13px;line-height:1.5;margin-top:10px;">' . self::esc($nota) . '</div>' : '')
                . '</div>';
        }
        if ($type === 'numaratoare') {
            // „Countdown” (3 dec 2026): până la o dată sau, într-o automatizare, până expiră codul unic al fiecărui abonat (la
            // trimitere semnul, înlocuit de numaratoareAbonat; în builder și în previzualizări un cod de exemplu, peste 14 zile).
            if (($block['mod'] ?? 'data') === 'cod') {
                if (self::$cuSemnePeAbonat) {
                    return '<!--' . self::SEMN_NUMARATOARE_COD . self::base64UrlEncode((string) json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '-->';
                }
                return self::randeazaNumaratoare($block, self::sfarsitExempluCod());
            }
            $sfarsit = NumaratoareEmail::sfarsit((string) ($block['sfarsit'] ?? ''));
            return $sfarsit !== null ? self::randeazaNumaratoare($block, $sfarsit) : '';
        }
        if ($type === 'products') {
            if (self::$cuSemnePeAbonat && ProduseEmail::ePeAbonat($block)) {
                // Într-o coloană (din 3 dec 2026) semnul ține și lățimea ei: produseAbonat desenează cardurile cât coloana.
                $semn = self::$latimeCadru < 600 ? $block + ['_latime' => self::$latimeCadru] : $block;
                return '<!--' . self::SEMN_PRODUSE_ABONAT . self::base64UrlEncode((string) json_encode($semn, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '-->';
            }
            $db = null;
            try {
                $config = require __DIR__ . '/../../config/app.php';
                $db = Database::connection($config['db']);
            } catch (Throwable) {
                $db = null;
            }
            return self::randeazaProduse($block, ProduseEmail::rezolva($db instanceof PDO ? $db : null, $block, null));
        }
        if ($type === 'articole') {
            // Blocul „Articole blog” (30 nov 2026): ultimele articole publicate, alese acum (la fiecare lot al trimiterii), la o
            // campanie doar dintre cele publicate până la începutul trimiterii (self::$articolePanaLa).
            $db = null;
            try {
                $config = require __DIR__ . '/../../config/app.php';
                $db = Database::connection($config['db']);
            } catch (Throwable) {
                $db = null;
            }
            $carduri = ArticoleEmail::html($block, ArticoleEmail::rezolva($db instanceof PDO ? $db : null, $block, self::$articoleInEmail, self::$articolePanaLa), self::appBaseUrl());
            if ($carduri === '') {
                return '';
            }
            $titlu = trim((string) ($block['title'] ?? ''));
            return '<div style="' . self::fundal($block) . $bgStyle . $hPad . $vPad . 'text-align:center;">'
                . ($titlu !== '' ? '<div style="' . ($fontStack !== '' ? 'font-family:' . $fontStack . ';' : '') . 'font-size:20px;font-weight:700;line-height:1.3;color:'
                    . self::esc(self::culoareSigura((string) ($block['title_color'] ?? ''), '#1f2937')) . ';padding:4px 12px 10px;">' . self::esc($titlu) . '</div>' : '')
                . '<div style="font-size:0;text-align:center;">' . $carduri . '</div>'
                . '</div>';
        }
        if (in_array($type, ['columns_2','columns_2_6040','columns_2_4060','columns_2_7030','columns_2_3070','columns_3'])) {
            // Prefer 'columns' (JS key, always updated) over 'columns_content' (normalized legacy)
            $colsRaw = $block['columns'] ?? null;
            $contents = (is_array($colsRaw) && isset($colsRaw[0]) && is_array($colsRaw[0]))
                ? $colsRaw
                : (is_array($block['columns_content'] ?? null) ? $block['columns_content'] : []);
            $colWidthsMap2 = ['columns_3'=>[33,34,33],'columns_2_6040'=>[60,40],'columns_2_4060'=>[40,60],'columns_2_7030'=>[70,30],'columns_2_3070'=>[30,70]];
            $widths2 = is_array($block['col_widths'] ?? null) ? $block['col_widths'] : ($colWidthsMap2[$type] ?? [50,50]);
            $columns = count($widths2);
            // Fluid hybrid (spongy) layout: each column is inline-block with width:100%
            // capped at a proportional max-width. On screens narrower than the sum of the
            // max-widths the columns wrap and stack automatically — no media query needed,
            // so it works even in clients that strip <head> styles (Gmail Android, etc.).
            $reference = 600; // desktop content width the columns add up to
            $colBg = self::fundal($block);
            $colText = self::esc((string) ($block['text_color'] ?? '#1f2937'));
            $cells = [];
            for ($index = 0; $index < $columns; $index++) {
                $defaultText = 'Coloana ' . ($index + 1);
                $columnBlocks = self::normalizeColumnBlocks($contents[$index] ?? null, $defaultText);
                $w = $widths2[$index];
                $maxW = max(120, (int) round($reference * $w / 100));
                $childHtml = '';
                // Pozele „outlook” din coloană: lățimea coloanei fără cei 10 px de jur împrejur.
                $cadruInainte = self::$latimeCadru;
                self::$latimeCadru = $maxW - 20;
                try {
                    foreach ($columnBlocks as $columnBlock) {
                        $childHtml .= self::wrapDeviceHide($columnBlock, self::renderBlock($columnBlock));
                    }
                } finally {
                    self::$latimeCadru = $cadruInainte;
                }
                $inner = '<div style="' . $colBg . 'color:' . $colText . ';padding:10px;line-height:1.55;">'
                    . $childHtml
                    . '</div>';
                $cells[] = '<!--[if mso]><td width="' . $w . '%" valign="top"><![endif]-->'
                    . '<div class="nl-col-div" style="display:inline-block;vertical-align:top;width:100%;max-width:' . $maxW . 'px;font-size:14px;text-align:left;">'
                    . $inner
                    . '</div>'
                    . '<!--[if mso]></td><![endif]-->';
            }
            return '<div style="' . $vPad . $hPad . 'background:' . self::esc((string) ($block['background'] ?? $block['block_background'] ?? '#ffffff')) . ';' . $bgStyle . 'font-size:0;text-align:center;">'
                . '<!--[if mso]><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;"><tr><![endif]-->'
                . implode('', $cells)
                . '<!--[if mso]></tr></table><![endif]-->'
                . '</div>';
        }

        return '<div style="height:' . max(4, (int) ($block['height'] ?? 24)) . 'px;' . $hPad . self::fundal($block) . $bgStyle . '"></div>';
    }

    /**
     * Blocul „Produse” cu produsele lui: fundalul, marginile, titlul (opțional) și cardurile (ProduseEmail::html, cât cadrul de
     * acum: emailul sau coloana în care stă). Fără produse, nimic (blocul nu lasă un loc gol în email).
     *
     * @param list<array<string, mixed>> $produse
     */
    private static function randeazaProduse(array $block, array $produse): string
    {
        $carduri = ProduseEmail::html($block, $produse, self::appBaseUrl(), self::$latimeCadru);
        if ($carduri === '') {
            return '';
        }
        $pl = max(0, (int) ($block['padding_left'] ?? 0));
        $pr = max(0, (int) ($block['padding_right'] ?? 0));
        $hPad = $pl || $pr ? 'padding-left:' . $pl . 'px;padding-right:' . $pr . 'px;' : '';
        $vPad = 'padding-top:' . max(0, (int) ($block['padding_top'] ?? 0)) . 'px;padding-bottom:' . max(0, (int) ($block['padding_bottom'] ?? 0)) . 'px;';
        $fontStack = self::fontStack((string) ($block['font_family'] ?? ''));
        $titlu = trim((string) ($block['title'] ?? ''));
        return '<div style="' . self::fundal($block) . $hPad . $vPad . 'text-align:center;">'
            . ($titlu !== '' ? '<div style="' . ($fontStack !== '' ? 'font-family:' . $fontStack . ';' : '') . 'font-size:18px;font-weight:700;line-height:1.3;color:'
                . self::esc(self::culoareSigura((string) ($block['title_color'] ?? ''), '#1f2937')) . ';padding:4px 12px 6px;">' . self::esc($titlu) . '</div>' : '')
            . '<div style="font-size:0;text-align:center;">' . $carduri . '</div>'
            . '</div>';
    }

    /**
     * Logo-ul site-ului pentru blocul „Logo”: din tema pachetului (`tema.json` → `newsletter.logo`, ca șabloanele
     * magazinului), altfel `email_logo_url`, altfel `store_logo_url`; `alt` = textul temei, altfel numele magazinului.
     *
     * @return array{url: string, alt: string}
     */
    public static function logoSite(): array
    {
        $tema = Tema::newsletter();
        $setari = self::setariSite();
        $url = $tema['logo'] ?? null;
        foreach (['email_logo_url', 'store_logo_url'] as $cheie) {
            if (($url === null || $url === '') && trim((string) ($setari[$cheie] ?? '')) !== '') {
                $url = trim((string) $setari[$cheie]);
            }
        }
        $alt = trim((string) ($tema['logo_alt'] ?? ''));
        return ['url' => (string) ($url ?? ''), 'alt' => $alt !== '' ? $alt : BrandedEmail::brandName($setari)];
    }

    /** @var array<string, mixed>|null */
    private static ?array $setariSite = null;

    /** Setările site-ului pentru blocurile care le citesc (logo-ul), o dată pe proces (uitaDateSubsol le golește). */
    private static function setariSite(): array
    {
        if (self::$setariSite !== null) {
            return self::$setariSite;
        }
        try {
            $config = require __DIR__ . '/../../config/app.php';
            $db = Database::connection($config['db']);
            return self::$setariSite = Settings::all($db instanceof PDO ? $db : null);
        } catch (Throwable) {
            return self::$setariSite = Settings::all(null);
        }
    }

    /** O culoare de pus în stil: `#rgb`…`#rrggbbaa`, altfel cea implicită (o valoare ciudată nu ajunge în emailul nou). */
    private static function culoareSigura(string $valoare, string $implicit): string
    {
        $valoare = trim($valoare);
        return preg_match('/^#[0-9a-fA-F]{3,8}$/', $valoare) === 1 ? $valoare : $implicit;
    }

    private static function aliniere(string $valoare): string
    {
        return in_array($valoare, ['left', 'center', 'right'], true) ? $valoare : 'center';
    }

    /**
     * Fundalul unui bloc, gata de pus în `style` (WP-21: C11c, din Biovitality b9fcaf8). Gol înseamnă fără fundal:
     * blocul lasă să se vadă ce e în spatele lui, de exemplu culoarea coloanei în care stă (altfel fiecare casetă își
     * punea albul ei peste ea). Codul de dinainte scria atunci `background:;`, o regulă greșită pe care clienții de email o
     * aruncă oricum. Orice valoare scrisă (și `#ffffff`, `transparent`) iese exact ca înainte, deci buletinele făcute
     * înainte rămân octet cu octet aceleași; un bloc fără cheie e alb, ca înainte.
     */
    private static function fundal(array $block, string $implicit = '#ffffff'): string
    {
        $culoare = (string) ($block['background'] ?? $implicit);
        if (trim($culoare) === '') {
            return '';
        }
        return 'background:' . self::esc($culoare) . ';';
    }

    private static function normalizeFontSize(int $fontSize, int $fallback): int
    {
        if ($fontSize <= 0) {
            $fontSize = $fallback;
        }

        return max(10, min(96, $fontSize));
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Maps a font key to an email-safe font stack. Empty/unknown => '' (inherit).
     */
    private static function fontStack(string $key): string
    {
        $map = [
            'arial'       => "Arial, Helvetica, sans-serif",
            'helvetica'   => "Helvetica, Arial, sans-serif",
            'verdana'     => "Verdana, Geneva, sans-serif",
            'tahoma'      => "Tahoma, Geneva, sans-serif",
            'trebuchet'   => "'Trebuchet MS', Helvetica, sans-serif",
            'georgia'     => "Georgia, 'Times New Roman', serif",
            'times'       => "'Times New Roman', Times, serif",
            'palatino'    => "'Palatino Linotype', 'Book Antiqua', Palatino, serif",
            'courier'     => "'Courier New', Courier, monospace",
            'lucida'      => "'Lucida Sans Unicode', 'Lucida Grande', sans-serif",
        ];
        $key = strtolower(trim($key));
        return $map[$key] ?? '';
    }

    private static function normalizeBlock(array $block, bool $allowColumns = true, string $fallbackText = 'Text'): array
    {
        $type = (string) ($block['type'] ?? 'text');
        if (!$allowColumns && ($type === 'columns_2' || $type === 'columns_3')) {
            $type = 'text';
        }

        $row = [
            'type' => $type,
            'align' => (string) ($block['align'] ?? 'left'),
            'background' => (string) ($block['background'] ?? '#ffffff'),
            'text_color' => (string) ($block['text_color'] ?? '#1f2937'),
            'block_background' => (string) ($block['block_background'] ?? '#ffffff'),
            'padding_left'  => max(0, (int) ($block['padding_left'] ?? 0)),
            'padding_right' => max(0, (int) ($block['padding_right'] ?? 0)),
            'padding_top'    => max(0, (int) ($block['padding_top'] ?? 0)),
            'padding_bottom' => max(0, (int) ($block['padding_bottom'] ?? 0)),
            'font_family' => (string) ($block['font_family'] ?? ''),
            'hide_desktop' => !empty($block['hide_desktop']) ? 1 : 0,
            'hide_tablet'  => !empty($block['hide_tablet']) ? 1 : 0,
            'hide_mobile'  => !empty($block['hide_mobile']) ? 1 : 0,
            'bg_image' => (string) ($block['bg_image'] ?? ''),
            'bg_size'  => in_array($block['bg_size'] ?? '', ['cover','contain','auto']) ? $block['bg_size'] : 'cover',
        ];
        if ($type === 'header') {
            $row['content'] = (string) ($block['content'] ?? 'Titlu');
            $row['align'] = (string) ($block['align'] ?? 'center');
            $desktopSize = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 34);
            $row['font_size'] = $desktopSize;
            $row['font_size_mobile'] = self::normalizeFontSize((int) ($block['font_size_mobile'] ?? $desktopSize), $desktopSize);
            return $row;
        }
        if ($type === 'text') {
            $row['content'] = (string) ($block['content'] ?? $fallbackText);
            $desktopSize = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 15);
            $row['font_size'] = $desktopSize;
            $row['font_size_mobile'] = self::normalizeFontSize((int) ($block['font_size_mobile'] ?? $desktopSize), $desktopSize);
            return $row;
        }
        if ($type === 'image') {
            $row['image_url'] = (string) ($block['image_url'] ?? '');
            $row['alt']       = (string) ($block['alt'] ?? '');
            $row['width']     = min(100, max(10, (int) ($block['width'] ?? 100)));
            $row['align']     = (string) ($block['align'] ?? 'center');
            $row['border_radius'] = max(0, (int) ($block['border_radius'] ?? 0));
            $row['link_url']  = (string) ($block['link_url'] ?? '');
            // Doar când blocul o are (șabloanele și blocurile noi): blocurile de dinainte rămân aceleași.
            if (array_key_exists('outlook', $block)) {
                $row['outlook'] = !empty($block['outlook']) ? 1 : 0;
            }
            return $row;
        }
        if ($type === 'video') {
            $row['video_url'] = (string) ($block['video_url'] ?? '');
            $row['thumbnail_url'] = (string) ($block['thumbnail_url'] ?? '');
            $row['title'] = (string) ($block['title'] ?? '');
            $row['title_color'] = (string) ($block['title_color'] ?? '#1f2937');
            $row['provider'] = (string) ($block['provider'] ?? '');
            $row['label'] = (string) ($block['label'] ?? '▶ Vezi videoclipul');
            $row['width'] = min(100, max(20, (int) ($block['width'] ?? 100)));
            $row['border_radius'] = max(0, (int) ($block['border_radius'] ?? 10));
            $row['button_radius'] = max(0, (int) ($block['button_radius'] ?? 6));
            $row['button_color'] = (string) ($block['button_color'] ?? '#2d7d5f');
            $row['text_color'] = (string) ($block['text_color'] ?? '#ffffff');
            $row['align'] = (string) ($block['align'] ?? 'center');
            $row['background'] = (string) ($block['background'] ?? '#ffffff');
            return $row;
        }
        if ($type === 'button') {
            $row['label'] = (string) ($block['label'] ?? 'Află mai multe');
            $row['url'] = (string) ($block['url'] ?? '#');
            $row['button_color'] = (string) ($block['button_color'] ?? '#2d7d5f');
            $row['border_radius'] = max(0, (int) ($block['border_radius'] ?? $block['radius'] ?? 6));
            $row['radius'] = $row['border_radius'];
            $row['font_size'] = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 16);
            $row['align'] = (string) ($block['align'] ?? 'center');
            $row['background'] = (string) ($block['background'] ?? '#ffffff');
            $row['text_color'] = (string) ($block['text_color'] ?? '#ffffff');
            $row['btn_pad_v'] = min(40, max(2, (int) ($block['btn_pad_v'] ?? 11)));
            $row['btn_pad_h'] = min(80, max(4, (int) ($block['btn_pad_h'] ?? 22)));
            if (array_key_exists('outlook', $block)) {
                $row['outlook'] = !empty($block['outlook']) ? 1 : 0;
            }
            return $row;
        }
        if ($type === 'divider') {
            $row['line_color'] = (string) ($block['line_color'] ?? $block['color'] ?? '#dbe2ea');
            $row['color']     = (string) ($block['color'] ?? $block['line_color'] ?? '#dbe2ea');
            $row['width']     = min(100, max(10, (int) ($block['width'] ?? 80)));
            $row['thickness'] = max(1, (int) ($block['thickness'] ?? 1));
            return $row;
        }
        if ($type === 'social') {
            $row['links']      = is_array($block['links'] ?? null) ? $block['links'] : [];
            $row['icon_size']  = (int) ($block['icon_size'] ?? 32);
            $row['align']      = (string) ($block['align'] ?? 'center');
            $row['background'] = (string) ($block['background'] ?? '#ffffff');
            return $row;
        }
        if ($type === 'spacer') {
            $row['height'] = (int) ($block['height'] ?? 24);
            return $row;
        }
        // Citatul există în paleta builderului, dar aici nu era cunoscut: la
        // salvare devenea text simplu (autorul și bordura se pierdeau), iar
        // emailul nu semăna cu ce se vedea în editor.
        if ($type === 'quote') {
            $row['content'] = (string) ($block['content'] ?? '');
            $row['author'] = (string) ($block['author'] ?? '');
            $row['background'] = (string) ($block['background'] ?? '#f0fdf4');
            $row['text_color'] = (string) ($block['text_color'] ?? '#166534');
            $row['border_color'] = (string) ($block['border_color'] ?? '#2d7d5f');
            $row['font_size'] = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 16);
            return $row;
        }
        if ($type === 'logo') {
            $row['image_url'] = (string) ($block['image_url'] ?? '');
            $row['alt'] = mb_substr((string) ($block['alt'] ?? ''), 0, 190);
            $row['width'] = min(600, max(40, (int) ($block['width'] ?? 160)));
            $row['align'] = self::aliniere((string) ($block['align'] ?? 'center'));
            $row['link_url'] = (string) ($block['link_url'] ?? '/');
            $row['font_size'] = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 24);
            return $row;
        }
        if ($type === 'menu') {
            $items = [];
            foreach (is_array($block['items'] ?? null) ? $block['items'] : [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $items[] = [
                    'label' => mb_substr(trim((string) ($item['label'] ?? '')), 0, 60),
                    'url' => mb_substr(trim((string) ($item['url'] ?? '')), 0, 500),
                    'category_id' => max(0, (int) ($item['category_id'] ?? 0)),
                ];
            }
            $row['items'] = array_slice($items, 0, 10);
            $row['align'] = self::aliniere((string) ($block['align'] ?? 'center'));
            $row['font_size'] = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 14);
            return $row;
        }
        if ($type === 'coupon') {
            $row['code'] = mb_substr(trim((string) ($block['code'] ?? '')), 0, 60);
            if (!empty($block['unic'])) {
                // „Cod unic” (din 3 dec 2026): codul făcut de automatizare pentru fiecare abonat, mereu {{cod_reducere}}.
                $row['unic'] = 1;
                $row['code'] = '{{cod_reducere}}';
            }
            $row['content'] = mb_substr((string) ($block['content'] ?? ''), 0, 500);
            $row['note'] = mb_substr((string) ($block['note'] ?? ''), 0, 300);
            $row['align'] = self::aliniere((string) ($block['align'] ?? 'center'));
            $row['font_size'] = self::normalizeFontSize((int) ($block['font_size'] ?? 0), 24);
            $row['border_color'] = (string) ($block['border_color'] ?? '#2d7d5f');
            $row['code_background'] = (string) ($block['code_background'] ?? '#f0fdf4');
            $row['code_color'] = (string) ($block['code_color'] ?? '#14532d');
            return $row;
        }
        if ($type === 'numaratoare') {
            // „Countdown” (3 dec 2026; NumaratoareEmail): până la o dată (ora României, ca în câmpul builderului) sau, în emailurile
            // automatizărilor, până expiră codul unic al abonatului (`cod`). Etichetele și textul de după sfârșit se desenează în
            // imagine, cu literele fontului ei (NumaratoareEmail::setari).
            $row['mod'] = ($block['mod'] ?? '') === 'cod' ? 'cod' : 'data';
            $sfarsit = trim((string) ($block['sfarsit'] ?? ''));
            $row['sfarsit'] = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $sfarsit) === 1 && NumaratoareEmail::sfarsit($sfarsit) !== null ? $sfarsit : '';
            $row['content'] = mb_substr((string) ($block['content'] ?? ''), 0, 300);
            $row['text_final'] = mb_substr(trim((string) ($block['text_final'] ?? '')), 0, 40);
            foreach (['eticheta_zile' => 'zile', 'eticheta_ore' => 'ore', 'eticheta_min' => 'min', 'eticheta_sec' => 'sec'] as $cheie => $implicit) {
                $row[$cheie] = mb_substr(trim((string) ($block[$cheie] ?? $implicit)), 0, 12);
            }
            $row['marime'] = array_key_exists((string) ($block['marime'] ?? ''), NumaratoareEmail::MARIMI) ? (string) $block['marime'] : 'mare';
            $row['align'] = self::aliniere((string) ($block['align'] ?? 'center'));
            $row['box_color'] = (string) ($block['box_color'] ?? '#1f2937');
            $row['digit_color'] = (string) ($block['digit_color'] ?? '#ffffff');
            $row['label_color'] = (string) ($block['label_color'] ?? '#4b5563');
            $row['link_url'] = mb_substr(trim((string) ($block['link_url'] ?? '')), 0, 500);
            return $row;
        }
        if ($type === 'products') {
            $s = ProduseEmail::setari($block);
            $copie = [];
            foreach (is_array($block['produse'] ?? null) ? $block['produse'] : [] as $p) {
                if (!is_array($p) || (int) ($p['id'] ?? 0) <= 0) {
                    continue;
                }
                $copie[] = [
                    'id' => (int) $p['id'],
                    'name' => mb_substr(trim((string) ($p['name'] ?? '')), 0, 190),
                    'image_url' => mb_substr(trim((string) ($p['image_url'] ?? '')), 0, 500),
                    'url' => mb_substr(trim((string) ($p['url'] ?? '')), 0, 500),
                    'price' => round(max(0.0, (float) ($p['price'] ?? 0)), 2),
                    'old_price' => isset($p['old_price']) && $p['old_price'] !== null && (float) $p['old_price'] > 0 ? round((float) $p['old_price'], 2) : null,
                ];
            }
            $row += [
                'mod' => $s['mod'], 'sursa' => $s['sursa'], 'zile' => $s['zile'], 'categorie_id' => $s['categorie_id'],
                'numar' => $s['numar'], 'pe_rand' => $s['pe_rand'], 'fara_comanda' => $s['fara_comanda'], 'produse' => array_slice($copie, 0, 12),
                'title' => mb_substr((string) ($block['title'] ?? ''), 0, 190),
                'title_color' => (string) ($block['title_color'] ?? '#1f2937'),
                'card_background' => (string) ($block['card_background'] ?? '#ffffff'),
                'price_color' => (string) ($block['price_color'] ?? '#1f2937'),
                'button_color' => (string) ($block['button_color'] ?? '#2d7d5f'),
                'button_text_color' => (string) ($block['button_text_color'] ?? '#ffffff'),
                'button_label' => mb_substr((string) ($block['button_label'] ?? 'Vezi produsul'), 0, 60),
                'show_price' => (int) ($block['show_price'] ?? 1) === 1 ? 1 : 0,
                'show_button' => (int) ($block['show_button'] ?? 1) === 1 ? 1 : 0,
            ];
            return $row;
        }
        if ($type === 'articole') {
            $row += ArticoleEmail::setari($block) + [
                'title' => mb_substr((string) ($block['title'] ?? ''), 0, 190),
                'title_color' => (string) ($block['title_color'] ?? '#1f2937'),
                'card_background' => (string) ($block['card_background'] ?? '#ffffff'),
                'excerpt_color' => (string) ($block['excerpt_color'] ?? '#4b5563'),
                'button_color' => (string) ($block['button_color'] ?? '#2d7d5f'),
                'button_label' => mb_substr((string) ($block['button_label'] ?? 'Citește articolul'), 0, 60),
            ];
            return $row;
        }
        $colTypes = ['columns_2','columns_2_6040','columns_2_4060','columns_2_7030','columns_2_3070','columns_3'];
        if ($allowColumns && in_array($type, $colTypes)) {
            $colWidthsMap = ['columns_3'=>[33,34,33],'columns_2_6040'=>[60,40],'columns_2_4060'=>[40,60],'columns_2_7030'=>[70,30],'columns_2_3070'=>[30,70]];
            $widths = $colWidthsMap[$type] ?? [50,50];
            $columns = count($widths);
            $contentArray = [];
            // 'columns' (JS key) takes priority — it's always up-to-date.
            // 'columns_content' is legacy / normalized output from a previous save.
            if (isset($block['columns']) && is_array($block['columns']) && isset($block['columns'][0]) && is_array($block['columns'][0])) {
                $contentArray = $block['columns'];
            } elseif (isset($block['columns_content']) && is_array($block['columns_content'])) {
                $contentArray = $block['columns_content'];
            } elseif (isset($block['content_columns']) && is_array($block['content_columns'])) {
                $contentArray = $block['content_columns'];
            }
            $normalizedColumns = [];
            for ($index = 0; $index < $columns; $index++) {
                $defaultText = 'Coloana ' . ($index + 1);
                $normalizedColumns[] = self::normalizeColumnBlocks($contentArray[$index] ?? null, $defaultText);
            }
            $row['columns'] = $normalizedColumns; // JS reads this as array-of-arrays
            $row['columns_content'] = $normalizedColumns; // PHP renderBlock reads this
            $row['col_widths'] = $widths;
            return $row;
        }

        return self::normalizeBlock([
            'type' => 'text',
            'content' => (string) ($block['content'] ?? $fallbackText),
            'align' => (string) ($block['align'] ?? 'left'),
            'background' => (string) ($block['background'] ?? '#ffffff'),
            'text_color' => (string) ($block['text_color'] ?? '#1f2937'),
            'block_background' => (string) ($block['block_background'] ?? '#ffffff'),
            'font_size' => (int) ($block['font_size'] ?? 0),
        ], false, $fallbackText);
    }

    private static function normalizeColumnBlocks(mixed $entry, string $defaultText): array
    {
        $items = [];
        if (is_array($entry)) {
            $looksLikeSingleBlock = isset($entry['type']) || isset($entry['content']) || isset($entry['image_url']) || isset($entry['label']);
            if ($looksLikeSingleBlock) {
                $items[] = self::normalizeBlock($entry, false, $defaultText);
            } else {
                $allScalars = $entry !== [];
                foreach ($entry as $value) {
                    if (is_array($value) || is_object($value)) {
                        $allScalars = false;
                        break;
                    }
                }
                if ($allScalars) {
                    $parts = [];
                    foreach ($entry as $value) {
                        $part = trim((string) $value);
                        if ($part !== '') {
                            $parts[] = $part;
                        }
                    }
                    if ($parts !== []) {
                        $items[] = self::normalizeBlock([
                            'type' => 'text',
                            'content' => implode("\n", $parts),
                        ], false, $defaultText);
                    }
                } else {
                    foreach ($entry as $value) {
                        if (is_array($value)) {
                            $items[] = self::normalizeBlock($value, false, $defaultText);
                        }
                    }
                }
            }
        } elseif (is_string($entry) || is_numeric($entry)) {
            $text = trim((string) $entry);
            if ($text !== '') {
                $items[] = self::normalizeBlock([
                    'type' => 'text',
                    'content' => $text,
                ], false, $defaultText);
            }
        }

        return $items;
    }

    /**
     * Din textul scăpat (htmlspecialchars), doar etichetele de formatare ale editorului redevin etichete: b, i, u, s, strike,
     * del, strong, em, `<a href="…">` și (din 26 nov 2026, culoarea din bara de pe pânză) `<span style="color:#…">`. Tot restul
     * rămâne text. Adresa unui link: orice adresă fără schemă (o cale, „#”, un {{token}}) sau cu http(s), mailto, tel; una cu
     * altă schemă (javascript:, data:…) devine „#”. Un link cu „&” în adresă (scris `&amp;` după scăpare) e recunoscut și el
     * (înainte rămânea text: eticheta se vedea în email).
     */
    private static function allowRichTags(string $escaped): string
    {
        $escaped = (string) preg_replace('/&lt;(\/?(b|i|u|s|strike|del|strong|em))&gt;/i', '<$1>', $escaped);
        $escaped = (string) preg_replace_callback(
            '/&lt;a\s+href=&quot;((?:[^&<>]|&amp;)*)&quot;&gt;/i',
            static fn (array $m): string => '<a href="' . (self::adresaLinkSigura(htmlspecialchars_decode($m[1], ENT_QUOTES)) ? $m[1] : '#') . '">',
            $escaped
        );
        $escaped = (string) preg_replace('/&lt;\/a&gt;/i', '</a>', $escaped);
        $escaped = (string) preg_replace('/&lt;span style=&quot;color:\s*(#[0-9a-fA-F]{3,8})\s*;?&quot;&gt;/', '<span style="color:$1">', $escaped);
        $escaped = (string) preg_replace('/&lt;\/span&gt;/i', '</span>', $escaped);
        return $escaped;
    }

    /** O adresă de link din text care nu poate rula cod: fără schemă, sau http(s), mailto, tel. */
    private static function adresaLinkSigura(string $adresa): bool
    {
        $curata = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $adresa));
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/', $curata, $m) !== 1) {
            return true;
        }
        return in_array($m[1], ['http', 'https', 'mailto', 'tel'], true);
    }

    private static function renderTextWithLinks(string $value): string
    {
        // Un link pus deja de editor (`<a href="…">…</a>`, de exemplu din bara de pe pânză) trece ca atare (allowRichTags îl
        // verifică); înainte, adresa din el era luată drept adresă de transformat în link și emailul ieșea stricat.
        $pattern = '/(<a\s+href="[^"<>]*">.*?<\/a>)|\[([^\]]+)\]\((https?:\/\/[^\s)]+|mailto:[^\s)]+|tel:[^\s)]+)\)|((?:https?:\/\/|www\.)[^\s<]+)/ius';
        $matches = [];
        if (!preg_match_all($pattern, $value, $matches, PREG_OFFSET_CAPTURE)) {
            return self::allowRichTags(self::newlineToBr(self::esc($value)));
        }

        $result = '';
        $cursor = 0;
        $total = count($matches[0]);
        for ($index = 0; $index < $total; $index++) {
            $full = (string) ($matches[0][$index][0] ?? '');
            $offset = (int) ($matches[0][$index][1] ?? 0);
            if ($offset > $cursor) {
                $result .= self::esc(substr($value, $cursor, $offset - $cursor));
            }

            if ((string) ($matches[1][$index][0] ?? '') !== '' && (int) ($matches[1][$index][1] ?? -1) >= 0) {
                $result .= self::esc($full);
                $cursor = $offset + strlen($full);
                continue;
            }
            $label = trim((string) ($matches[2][$index][0] ?? ''));
            $markdownUrl = trim((string) ($matches[3][$index][0] ?? ''));
            $autoUrl = trim((string) ($matches[4][$index][0] ?? ''));
            $url = $markdownUrl !== '' ? $markdownUrl : $autoUrl;
            $labelText = $label !== '' ? $label : $autoUrl;
            $href = self::normalizeLinkUrl($url);

            if ($href !== '') {
                $result .= '<a href="' . self::esc($href) . '" style="color:inherit;text-decoration:underline;">'
                    . self::esc($labelText !== '' ? $labelText : $href)
                    . '</a>';
            } else {
                $result .= self::esc($full);
            }
            $cursor = $offset + strlen($full);
        }

        if ($cursor < strlen($value)) {
            $result .= self::esc(substr($value, $cursor));
        }

        return self::allowRichTags(self::newlineToBr($result));
    }

    private static function normalizeLinkUrl(string $value): string
    {
        $raw = trim($value);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^(https?:\/\/|mailto:|tel:)/i', $raw)) {
            return $raw;
        }
        if (preg_match('/^www\./i', $raw)) {
            return 'https://' . $raw;
        }
        // O cale din site („/magazin”) devine adresă completă: în email nu
        // există „site curent”, iar o cale goală nu duce nicăieri.
        if (preg_match('#^/(?!/)#', $raw)) {
            $baseUrl = self::appBaseUrl();
            return $baseUrl !== '' ? $baseUrl . $raw : '';
        }

        return '';
    }

    /**
     * Adresa unui buton: căile din site devin adrese complete, restul rămân
     * cum le-a scris omul (inclusiv „#” sau {{token}}-urile din emailurile de
     * comandă).
     */
    private static function linkButon(string $value): string
    {
        $raw = trim($value);
        if (preg_match('#^/(?!/)#', $raw)) {
            $baseUrl = self::appBaseUrl();
            return $baseUrl !== '' ? $baseUrl . $raw : $raw;
        }
        return $raw === '' ? '#' : $raw;
    }

    private static function newlineToBr(string $value): string
    {
        return str_replace(["\r\n", "\n", "\r"], '<br>', $value);
    }

    private static function absoluteMediaUrl(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }
        if (preg_match('/^(https?:)?\/\//i', $trimmed)) {
            return $trimmed;
        }

        $baseUrl = self::appBaseUrl();
        if ($baseUrl === '') {
            return $trimmed;
        }
        if ($trimmed[0] === '/') {
            return $baseUrl . $trimmed;
        }

        return $baseUrl . '/' . ltrim($trimmed, '/');
    }
}

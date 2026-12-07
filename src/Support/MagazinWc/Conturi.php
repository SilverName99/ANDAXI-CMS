<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\AppUrl;
use App\Support\BrandedEmail;
use App\Support\CustomerAuth;
use App\Support\MailPoetCompat\Sincronizare;
use App\Support\OrderMailer;
use App\Support\Settings;
use App\Support\WordPressPassword;
use PDO;
use Throwable;

/**
 * Conturile clienților magazinului WooCommerce mutat (pista L; docs/MAGAZIN-WC.md, „L. Checkout-ul și contul”), pe conturile
 * CMS-ului (`users`; cele importate din WordPress de pista D, cu numele de utilizator și parola lor):
 *
 *  - logarea cu adresa de email sau cu numele de utilizator WordPress (`users.wp_login`), cu parola veche (WordPressPassword:
 *    phpass, bcrypt-ul WordPress) trecută pe bcrypt la prima logare reușită;
 *  - contul nou (înregistrarea din cont, cu parolă; sau „Creezi un cont?” din checkout, fără parolă: primește pe email linkul de
 *    setare a parolei);
 *  - linkurile de setare a parolei (contul nou din checkout, „Ai uitat parola?”): tabelul `parole_setare` (pista D, migrarea
 *    conturi_clienti/0076): doar amprenta sha256 a jetonului, cu expirarea; folosit o dată; o parolă setată așa încheie celelalte
 *    sesiuni ale contului și dovedește adresa (`email_confirmed_at`);
 *  - adresa de facturare a contului (`user_addresses`, eticheta „Facturare”, ca la import).
 *
 * Emailurile contului sunt ale CMS-ului (BrandedEmail, în culorile din setările emailurilor), trimise prin OrderMailer::sendCustom.
 */
final class Conturi
{
    /** Cât e bun un link de setare a parolei: o zi la „Ai uitat parola?”, 7 zile la contul nou din checkout. */
    public const ORE_RESETARE = 24;
    public const ORE_CONT_NOU = 168;
    public const PAROLA_MINIM = 8;
    public const ETICHETA_FACTURARE = 'Facturare';

    /** O amprentă bcrypt a unei parole pe care n-o are nimeni (verificarea de durată egală). */
    private const AMPRENTA_FALSA = '$2y$10$nmeFPDbpaKOW6IViM6wDNeDCRw1zsSTI8QJ/Nd3k.mpJp7Orppo6y';

    /** Contul cu adresa de email sau numele de utilizator WordPress dat, sau null. @return array<string, mixed>|null */
    public static function dupaLogin(PDO $db, string $login): ?array
    {
        $login = trim($login);
        if ($login === '' || mb_strlen($login) > 190) {
            return null;
        }
        $q = $db->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $q->execute([mb_strtolower($login)]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r) && !str_contains($login, '@')) {
            $q = $db->prepare('SELECT * FROM users WHERE wp_login = ? LIMIT 2');
            $q->execute([$login]);
            $toate = $q->fetchAll(PDO::FETCH_ASSOC);
            // Numele de utilizator e unic în WordPress; două conturi cu același nume (colația bazei) nu se ghicesc.
            $r = count($toate) === 1 ? $toate[0] : null;
        }
        return is_array($r) ? $r : null;
    }

    /** Contul cu adresa dată, sau null. @return array<string, mixed>|null */
    public static function dupaEmail(PDO $db, string $email): ?array
    {
        $q = $db->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $q->execute([mb_strtolower(trim($email))]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    public static function dupaId(PDO $db, int $id): ?array
    {
        $q = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /**
     * Verifică datele de logare; la succes trece parola pe bcrypt (dacă era una WordPress) și întoarce contul. Nu loghează (o face
     * controllerul, cu CustomerAuth::login).
     *
     * @return array<string, mixed>|null
     */
    public static function verifica(PDO $db, string $login, string $parola): ?array
    {
        $cont = self::dupaLogin($db, $login);
        // Aceeași durată și fără cont, și cu o parolă WordPress veche (phpass, rapidă): o verificare bcrypt pe o amprentă oarecare, ca
        // timpul răspunsului să nu spună dacă adresa există sau dacă un cont importat n-a intrat încă.
        $hash = $cont !== null ? (string) $cont['password_hash'] : self::AMPRENTA_FALSA;
        $bun = WordPressPassword::verify($parola, $hash);
        if ($cont !== null && !str_starts_with($hash, '$2y$')) {
            password_verify($parola, self::AMPRENTA_FALSA);
        }
        if ($cont === null || !$bun || $parola === '') {
            return null;
        }
        if (WordPressPassword::needsUpgradeToBcrypt($hash)) {
            $db->prepare('UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ?')
                ->execute([password_hash($parola, PASSWORD_BCRYPT), (int) $cont['id'], $hash]);
        }
        return $cont;
    }

    /**
     * Un cont nou: cu parola dată (înregistrarea din cont) sau cu una aleatoare, de neghicit (contul din checkout, care își setează
     * parola din linkul primit pe email). Întoarce id-ul. Adresa trebuie să fie liberă (o verifică cine cheamă).
     */
    public static function creeaza(PDO $db, string $email, string $prenume, string $nume, string $telefon, ?string $parola, string $ip = '', bool $sincronizeaza = true): int
    {
        $db->prepare('INSERT INTO users (first_name, last_name, email, phone, password_hash, created_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([
            mb_substr($prenume, 0, 100), mb_substr($nume, 0, 100), mb_strtolower(trim($email)), $telefon !== '' ? mb_substr($telefon, 0, 30) : null,
            password_hash($parola ?? bin2hex(random_bytes(24)), PASSWORD_BCRYPT), date('Y-m-d H:i:s'),
        ]);
        $id = (int) $db->lastInsertId();
        // MailPoet: contul nou intră în lista utilizatorilor WordPress (pista E), ca la WordPress. Din checkout, după tranzacția comenzii
        // (`$sincronizeaza` = false: o face Checkout::plaseaza, ca un email trimis să nu țină tranzacția și să nu rămână fără comandă).
        if ($sincronizeaza) {
            try {
                Sincronizare::contCreat($db, $id, $email, $prenume, $nume, $ip);
            } catch (Throwable) {
            }
        }
        return $id;
    }

    /** Un jeton nou de setare a parolei (întoarce jetonul; în bază stă doar amprenta lui). */
    public static function jetonNou(PDO $db, int $contId, int $ore): string
    {
        $jeton = bin2hex(random_bytes(24));
        $db->prepare('INSERT INTO parole_setare (user_id, jeton_hash, expira_la, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$contId, hash('sha256', $jeton), date('Y-m-d H:i:s', time() + $ore * 3600), date('Y-m-d H:i:s')]);
        return $jeton;
    }

    /** Jetonul e al contului, nefolosit și neexpirat? Întoarce id-ul rândului, sau null. */
    public static function jetonValid(PDO $db, int $contId, string $jeton): ?int
    {
        if ($contId <= 0 || preg_match('/^[a-f0-9]{48}$/', $jeton) !== 1) {
            return null;
        }
        $q = $db->prepare('SELECT id FROM parole_setare WHERE user_id = ? AND jeton_hash = ? AND folosit_la IS NULL AND expira_la > ? LIMIT 1');
        $q->execute([$contId, hash('sha256', $jeton), date('Y-m-d H:i:s')]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Setează parola din link: jetonul se folosește (o singură dată, condiționat: două trimiteri simultane nu trec amândouă),
     * parola devine bcrypt, celelalte sesiuni ale contului ies, iar adresa e dovedită. Întoarce dacă a reușit.
     */
    public static function parolaDinLink(PDO $db, int $contId, string $jeton, string $parola): bool
    {
        $rand = self::jetonValid($db, $contId, $jeton);
        if ($rand === null) {
            return false;
        }
        $q = $db->prepare('UPDATE parole_setare SET folosit_la = ? WHERE id = ? AND folosit_la IS NULL');
        $q->execute([date('Y-m-d H:i:s'), $rand]);
        if ($q->rowCount() !== 1) {
            return false;
        }
        // Celelalte linkuri ale contului nu mai sunt bune (o parolă nouă e setată).
        $db->prepare('UPDATE parole_setare SET folosit_la = ? WHERE user_id = ? AND folosit_la IS NULL')->execute([date('Y-m-d H:i:s'), $contId]);
        $db->prepare('UPDATE users SET password_hash = ?, email_confirmed_at = COALESCE(email_confirmed_at, ?) WHERE id = ?')
            ->execute([password_hash($parola, PASSWORD_BCRYPT), date('Y-m-d H:i:s'), $contId]);
        CustomerAuth::incheieAlteSesiuni($db, $contId);
        return true;
    }

    /** Schimbă parola contului logat (cu parola de acum verificată); celelalte sesiuni ies. */
    public static function schimbaParola(PDO $db, int $contId, string $actuala, string $noua): bool
    {
        $cont = self::dupaId($db, $contId);
        if ($cont === null || !WordPressPassword::verify($actuala, (string) $cont['password_hash'])) {
            return false;
        }
        $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($noua, PASSWORD_BCRYPT), $contId]);
        // Linkurile de setare a parolei încă nefolosite nu mai sunt bune (ca WordPress, care șterge cheia resetării).
        $db->prepare('UPDATE parole_setare SET folosit_la = ? WHERE user_id = ? AND folosit_la IS NULL')->execute([date('Y-m-d H:i:s'), $contId]);
        CustomerAuth::incheieAlteSesiuni($db, $contId);
        return true;
    }

    /** Adresa de facturare a contului (cea implicită, altfel prima), sau null. @return array<string, mixed>|null */
    public static function adresa(PDO $db, int $contId): ?array
    {
        $q = $db->prepare('SELECT * FROM user_addresses WHERE user_id = ? ORDER BY (label = ?) DESC, is_default DESC, id LIMIT 1');
        $q->execute([$contId, self::ETICHETA_FACTURARE]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /**
     * Scrie adresa de facturare a contului (din „Adrese” sau de la plasarea unei comenzi, ca WooCommerce, care ține adresa clientului
     * pe cea a ultimei comenzi): rândul „Facturare” al contului, altfel unul nou, implicit.
     *
     * @param array<string, string> $v valorile formularului de facturare (Checkout::CAMPURI)
     */
    public static function scrieAdresa(PDO $db, int $contId, array $v): void
    {
        $valori = [mb_substr(trim($v['prenume'] . ' ' . $v['nume']), 0, 190), $v['telefon'] !== '' ? mb_substr($v['telefon'], 0, 30) : null,
            mb_substr($v['strada'], 0, 255), $v['apartament'] !== '' ? mb_substr($v['apartament'], 0, 255) : null, mb_substr($v['localitate'], 0, 120),
            mb_substr(Tari::judetComanda($v['tara'], $v['judet']), 0, 120), $v['cod_postal'] !== '' ? mb_substr($v['cod_postal'], 0, 20) : null];
        $q = $db->prepare('SELECT id FROM user_addresses WHERE user_id = ? AND label = ? ORDER BY is_default DESC, id LIMIT 1');
        $q->execute([$contId, self::ETICHETA_FACTURARE]);
        $id = $q->fetchColumn();
        if ($id !== false) {
            $db->prepare('UPDATE user_addresses SET full_name = ?, phone = ?, address_line1 = ?, address_line2 = ?, city = ?, county = ?, postcode = ? WHERE id = ?')
                ->execute([...$valori, (int) $id]);
            return;
        }
        $q = $db->prepare('SELECT COUNT(*) FROM user_addresses WHERE user_id = ? AND is_default = 1');
        $q->execute([$contId]);
        $implicita = (int) $q->fetchColumn() === 0 ? 1 : 0;
        $db->prepare('INSERT INTO user_addresses (user_id, label, full_name, phone, address_line1, address_line2, city, county, postcode, is_default)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$contId, self::ETICHETA_FACTURARE, ...$valori, $implicita]);
    }

    /**
     * Emailul cu linkul de setare a parolei: pentru contul nou din checkout („Contul tău e gata”) sau pentru „Ai uitat parola?”.
     * O eroare de trimitere nu oprește nimic (linkul se poate cere din nou din „Ai uitat parola?”).
     *
     * @param array<string, mixed> $cont
     */
    public static function emailParola(PDO $db, array $cont, string $jeton, bool $contNou): void
    {
        $adresa = (string) ($cont['email'] ?? '');
        if ($adresa === '' || !filter_var($adresa, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $setari = Settings::all($db);
        $link = AppUrl::base() . rtrim((string) Setari::get($db, 'pagina_cont'), '/') . '/lost-password/?key=' . $jeton . '&id=' . (int) $cont['id'];
        $prenume = trim((string) ($cont['first_name'] ?? ''));
        $parti = $contNou ? [
            'title' => 'Contul tău e gata',
            'greeting' => 'Bună' . ($prenume !== '' ? ', ' . $prenume : '') . '!',
            'intro' => 'Ți-am făcut contul odată cu comanda. Alege-ți o parolă ca să intri în cont, unde vezi comenzile și datele tale. '
                . 'Linkul e valabil ' . (int) (self::ORE_CONT_NOU / 24) . ' zile și se poate folosi o singură dată.',
            'button' => ['label' => 'Setează parola', 'url' => $link],
            'note' => 'Dacă nu tu ai plasat comanda, poți ignora acest email.',
            'fallback_url' => $link,
        ] : [
            'title' => 'Resetează parola',
            'greeting' => 'Bună' . ($prenume !== '' ? ', ' . $prenume : '') . '!',
            'intro' => 'Cineva (sperăm că tu) a cerut o parolă nouă pentru contul tău. Apasă butonul de mai jos ca s-o alegi. Linkul e valabil '
                . self::ORE_RESETARE . ' de ore și se poate folosi o singură dată.',
            'button' => ['label' => 'Alege o parolă nouă', 'url' => $link],
            'note' => 'Dacă nu tu ai cerut asta, ignoră emailul: parola rămâne cea de acum.',
            'fallback_url' => $link,
        ];
        try {
            OrderMailer::sendCustom($adresa, $contNou ? 'Contul tău e gata: setează-ți parola' : 'Resetează parola', BrandedEmail::render($setari, $parti), $setari, $db,
                ['email_type' => $contNou ? 'customer_account_set_password' : 'customer_password_reset', 'source' => 'cont']);
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: emailul de setare a parolei nu s-a trimis (' . get_class($e) . ')');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Limita zilnică a emailurilor trimise prin SMTP (cererea proprietarului din 30 noiembrie 2026; docs/PLUGINURI.md,
 * „Limita zilnică a SMTP-ului”): când site-ul trimite prin „Folosire SMTP” (Email-uri → Setări trimitere, cu serverul
 * completat), cel mult 110 emailuri pe zi calendaristică, în ora României. Alt număr pentru un site îl pune doar agenția, pe
 * server: `SMTP_LIMITA_ZILNICA=<număr>` în .env-ul site-ului (0 = fără limită; docs/DEPLOY.md). Din admin nu se poate schimba.
 * SendGrid, rezerva mail() (SMTP ales, dar fără server) și copia de verificare (are limita ei) nu sunt atinse.
 *
 * - **Se numără toate** emailurile care pleacă prin SMTP: OrderMailer e singurul drum, iar sendHtmlEmail cheamă `numara`
 *   chiar înaintea serverului (fiecare încercare, și cea respinsă).
 * - **Se opresc la limită doar emailurile în masă**: campaniile (NewsletterService::sendCampaignNow), emailurile pașilor
 *   automatizărilor, și cele de serviciu ale membrilor, donațiilor și conturilor (Automatizari\Motor, pasEmail și
 *   pasEmailServiciu, prin BugetTrimitere::rezerva; în cronul newsletterului ele trec înaintea campaniilor)
 *   și emailul clasic de coș abandonat (EmailAutomation::sendDueAbandonedCartEmails, cel mult 3 încercări pe coș). Fiecare
 *   își rezervă locul înainte (`rezerva`: un singur UPDATE condiționat, deci cronul și o cerere web nu pot trece amândouă de
 *   ultimul loc) și dă mai departe cheia `REZERVAT` în $historyMeta, ca emailul să nu fie numărat a doua oară. Fără loc, se
 *   opresc curat și continuă a doua zi de unde au rămas: nimic pierdut, nimic trimis de două ori, nimic „eșuat” din cauza
 *   limitei.
 * - **Restul pleacă mereu**, și peste limită (comenzile, conturile, parolele, formularul de contact, chitanțele donațiilor și
 *   ale membrilor, anunțurile către administrator, inclusiv pasul „Anunță-mă” al automatizărilor, testele): doar se numără.
 *
 * Numărătoarea: un rând pe zi în `email_trimise_zilnic` (migrarea nucleu/0083), mărit atomic; rândurile mai vechi de
 * ZILE_PASTRARE zile se șterg la primul email al unei zile noi. Fără tabel sau la o eroare a bazei nimic nu se oprește:
 * emailurile pleacă nenumărate, ca înainte.
 */
final class LimitaSmtp
{
    public const IMPLICIT = 110;
    public const CHEIE_ENV = 'SMTP_LIMITA_ZILNICA';
    /** Cheia din $historyMeta al OrderMailer: emailul are deja locul rezervat (`rezerva`), deci nu se mai numără. */
    public const REZERVAT = 'limita_smtp_rezervat';
    public const FUS_ORAR = 'Europe/Bucharest';
    public const ZILE_PASTRARE = 60;
    private const TABEL = 'email_trimise_zilnic';

    private static ?DateTimeImmutable $ceasFixat = null;

    /** Limita pe zi: SMTP_LIMITA_ZILNICA din .env (un număr; 0 = fără limită), altfel 110. */
    public static function limita(): int
    {
        $valoare = trim((string) Env::get(self::CHEIE_ENV, ''));
        return preg_match('/^\d{1,7}$/', $valoare) === 1 ? (int) $valoare : self::IMPLICIT;
    }

    /** Limita se aplică: metoda „smtp” cu serverul completat (drumul SMTP din OrderMailer), în afara copiei de verificare. */
    public static function seAplica(array $setari): bool
    {
        if (self::limita() <= 0 || Verificare::activ()) {
            return false;
        }
        $metoda = strtolower(trim((string) ($setari['email_delivery_method'] ?? 'smtp')));
        return $metoda === 'smtp' && trim((string) ($setari['smtp_host'] ?? '')) !== '';
    }

    /** Ziua de azi (Y-m-d) în ora României, oricare ar fi APP_TIMEZONE sau fusul serverului. */
    public static function zi(): string
    {
        return self::acum()->format('Y-m-d');
    }

    /** Doar pentru teste: ceasul stă pe `$moment` (ora României); null = ceasul adevărat. */
    public static function fixeazaCeas(?string $moment): void
    {
        self::$ceasFixat = $moment === null ? null : new DateTimeImmutable($moment, new DateTimeZone(self::FUS_ORAR));
    }

    /**
     * Cum stă ziua de azi, sau null când limita nu se aplică (alt furnizor, fără server SMTP, fără bază).
     *
     * @return array{zi: string, trimise: int, limita: int, ramase: int, atinsa: bool}|null
     */
    public static function stare(?PDO $db, array $setari): ?array
    {
        if (!$db instanceof PDO || !self::seAplica($setari)) {
            return null;
        }
        $zi = self::zi();
        $limita = self::limita();
        $trimise = self::trimise($db, $zi);
        return ['zi' => $zi, 'trimise' => $trimise, 'limita' => $limita, 'ramase' => max(0, $limita - $trimise),
            'atinsa' => $trimise >= $limita];
    }

    /** Limita se aplică și e atinsă azi (emailurile în masă așteaptă ziua de mâine). */
    public static function atinsa(?PDO $db, array $setari): bool
    {
        $stare = self::stare($db, $setari);
        return $stare !== null && $stare['atinsa'];
    }

    /** Câte emailuri au plecat prin SMTP în ziua dată (0 fără rând sau fără tabel). */
    public static function trimise(PDO $db, string $zi): int
    {
        try {
            $stmt = $db->prepare('SELECT trimise FROM ' . self::TABEL . ' WHERE zi = :zi');
            $stmt->execute(['zi' => $zi]);
            return (int) ($stmt->fetchColumn() ?: 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Un email care pleacă oricum (nu în masă): +1 în ziua de azi, fără nicio condiție. Nu aruncă niciodată (numărătoarea
     * nu oprește un email). Fără efect când limita nu se aplică.
     */
    public static function numara(?PDO $db, array $setari): void
    {
        if (!$db instanceof PDO || !self::seAplica($setari)) {
            return;
        }
        $zi = self::zi();
        try {
            $stmt = $db->prepare(
                'INSERT INTO ' . self::TABEL . ' (zi, trimise, actualizat_la) VALUES (:zi, 1, :acum)
                 ON DUPLICATE KEY UPDATE trimise = trimise + 1, actualizat_la = VALUES(actualizat_la)'
            );
            $stmt->execute(['zi' => $zi, 'acum' => self::acum()->format('Y-m-d H:i:s')]);
            if ($stmt->rowCount() === 1) {
                self::curataVechi($db, $zi);
            }
        } catch (Throwable) {
        }
    }

    /**
     * Rezervă `$cate` locuri pentru emailuri în masă, atomic: întoarce ziua rezervării (Y-m-d; emailul pleacă cu
     * `REZERVAT` în $historyMeta, iar un loc nefolosit se dă înapoi cu `elibereaza`), '' când limita nu se aplică (nimic
     * numărat aici; emailul pleacă oricum) sau false când locurile de azi s-au terminat (emailul așteaptă ziua de mâine).
     */
    public static function rezerva(?PDO $db, array $setari, int $cate = 1): string|false
    {
        if (!$db instanceof PDO || !self::seAplica($setari) || $cate <= 0) {
            return '';
        }
        $zi = self::zi();
        $acum = self::acum()->format('Y-m-d H:i:s');
        try {
            $rand = $db->prepare('INSERT IGNORE INTO ' . self::TABEL . ' (zi, trimise, actualizat_la) VALUES (:zi, 0, :acum)');
            $rand->execute(['zi' => $zi, 'acum' => $acum]);
            if ($rand->rowCount() === 1) {
                self::curataVechi($db, $zi);
            }
            // Un singur UPDATE condiționat: două procese (cronul și „Trimite acum”) nu pot lua amândouă ultimul loc. Un grup mai
            // mare decât limita întreagă (emailul unui coș abandonat trimis și la 5 administratori, cu o limită de 3) pleacă doar
            // într-o zi încă goală, ca să nu aștepte la nesfârșit.
            $limita = self::limita();
            $stmt = $db->prepare(
                'UPDATE ' . self::TABEL . ' SET trimise = trimise + :cate, actualizat_la = :acum
                 WHERE zi = :zi AND trimise + :necesar <= :limita'
            );
            $stmt->execute(['cate' => $cate, 'acum' => $acum, 'zi' => $zi, 'necesar' => min($cate, $limita), 'limita' => $limita]);
            return $stmt->rowCount() === 1 ? $zi : false;
        } catch (Throwable) {
            return '';
        }
    }

    /** Dă înapoi locuri rezervate și nefolosite (destinatarul nu mai trebuia servit), în ziua rezervării. */
    public static function elibereaza(?PDO $db, string $zi, int $cate = 1): void
    {
        if (!$db instanceof PDO || $zi === '' || $cate <= 0) {
            return;
        }
        try {
            $db->prepare('UPDATE ' . self::TABEL . ' SET trimise = trimise - :cate WHERE zi = :zi AND trimise >= :cate2')
                ->execute(['cate' => $cate, 'zi' => $zi, 'cate2' => $cate]);
        } catch (Throwable) {
        }
    }

    /**
     * Textul estimării din builderul newsletterului (pasul „Trimite”), sau '' când limita nu se aplică: în câte zile primesc
     * `$destinatari` abonați newsletterul, la limita pe zi și cu ce a mai rămas azi.
     */
    public static function estimare(?PDO $db, array $setari, int $destinatari): string
    {
        $stare = self::stare($db, $setari);
        if ($stare === null || $destinatari <= 0) {
            return '';
        }
        $limita = $stare['limita'];
        $ramase = $stare['ramase'];
        $cine = $destinatari === 1 ? 'abonatul ales primește' : 'cei ' . self::numar($destinatari, 'abonat', 'abonați') . ' primesc';
        $text = 'La ' . self::numar($limita, 'email', 'emailuri') . ' pe zi (limita zilnică pentru SMTP), ' . $cine . ' newsletterul ';
        if ($destinatari <= $ramase) {
            return $text . 'azi (azi mai sunt ' . self::numar($ramase, 'loc liber', 'locuri libere') . ').';
        }
        $zile = (int) ceil(($destinatari - $ramase) / $limita) + ($ramase > 0 ? 1 : 0);
        $text .= $zile === 1 ? 'mâine' : 'în aproximativ ' . self::numar($zile, 'zi', 'zile');
        $text .= $ramase > 0
            ? ': azi pleacă ' . $ramase . ', restul singur, în zilele următoare.'
            : ($zile === 1 ? '' : ', începând de mâine') . ': limita de azi e atinsă.';
        return $text . ' Emailurile comenzilor și ale conturilor se numără și ele, deci poate dura puțin mai mult.';
    }

    /** „1 abonat”, „15 abonați”, „480 de abonați” (de la 20 în sus, cu „de”). */
    public static function numar(int $n, string $singular, string $plural): string
    {
        if ($n === 1) {
            return '1 ' . $singular;
        }
        $deLa = $n % 100;
        return $n . ($n >= 20 && ($deLa === 0 || $deLa >= 20) ? ' de ' : ' ') . $plural;
    }

    private static function acum(): DateTimeImmutable
    {
        return (self::$ceasFixat ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone(self::FUS_ORAR));
    }

    /** Prima numărare a unei zile noi: rândurile mai vechi de ZILE_PASTRARE zile se șterg. */
    private static function curataVechi(PDO $db, string $zi): void
    {
        try {
            $prag = (new DateTimeImmutable($zi, new DateTimeZone(self::FUS_ORAR)))->modify('-' . self::ZILE_PASTRARE . ' days')->format('Y-m-d');
            $db->prepare('DELETE FROM ' . self::TABEL . ' WHERE zi < :prag')->execute(['prag' => $prag]);
        } catch (Throwable) {
        }
    }
}

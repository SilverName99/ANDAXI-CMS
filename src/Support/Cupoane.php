<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Câmpul de cupon de pe site (cerut de un magazin fără cupoane active, decembrie 2026: câmpul „Cod cupon” din coș îi făcea pe
 * clienți să sune după un cod; docs/PLUGINURI.md, „Cupoane”): bifa „Arată câmpul de cupon pe site” din Cupoane (setarea
 * `cupon_camp_vizibil`, implicit '1' = ca până acum, în Settings::DEFAULTS; lipsa ei din `settings` înseamnă tot '1', deci
 * site-ul rămâne cel de dinainte până o debifează cineva).
 *
 * `campVizibil()` e singura întrebare pe care o pune codul: pluginul „Cupoane” pornit (Plugins::permiteInceput, regula de
 * dinainte) **și** bifa pusă. Cu bifa scoasă, ca la pluginul care „se oprește”: câmpul lipsește din coș (și din varianta cu
 * cadouri, unde stă în „Sumar comandă”), din coșul plutitor (`faraCupon`) și din checkout; cererile de aplicare
 * (`/cos/cupon`, `/api/cart/coupon/apply`) sunt refuzate cu `MESAJ_ASCUNS`, iar CheckoutCalculator nu mai aplică un cod rămas
 * în sesiunea unui client (totalurile, comanda și ERP-ul fără reducere). Cupoanele rămân în bază și în admin; comenzile deja
 * plasate își păstrează reducerea; bifa pusă la loc le face din nou folosibile (și un cod rămas în sesiune, dacă e încă bun).
 */
final class Cupoane
{
    /** Cheia setării: '1' (sau lipsă) = câmpul de cupon se arată pe site, '0' = nu. */
    public const CHEIE = 'cupon_camp_vizibil';

    /** Refuzul unei cereri de aplicare cât câmpul e ascuns (o pagină veche, deschisă înainte, sau o cerere directă). */
    public const MESAJ_ASCUNS = 'Momentan nu se pot folosi coduri de cupon pe site.';

    /** Bifa citită din bază pe cererea de acum (null = încă necitită). */
    private static ?bool $bifa = null;

    /** Doar în teste (folosesteBifa): bifa dată direct, peste setări și bază. null = nimic dat (mereu, pe site). */
    private static ?bool $deTest = null;

    /** Bifa din setări: true = câmpul se arată (implicit, și cu setarea lipsă). @param array<string, mixed> $setari */
    public static function bifaPusa(array $setari): bool
    {
        return trim((string) ($setari[self::CHEIE] ?? '1')) !== '0';
    }

    /**
     * Se poate scrie și folosi un cod de cupon într-o comandă nouă? Pluginul „Cupoane” pornit și bifa pusă. Cu setările date
     * (Settings::all, care are cheia în DEFAULTS) bifa se ia din ele; fără ele (paginile coșului și checkout-ului) sau fără
     * cheie se citește o dată pe cerere din bază (o singură cheie).
     *
     * @param array<string, mixed>|null $setari
     */
    public static function campVizibil(?array $setari = null): bool
    {
        if (!Plugins::permiteInceput('cupoane')) {
            return false;
        }
        if (self::$deTest !== null) {
            return self::$deTest;
        }
        if ($setari !== null && array_key_exists(self::CHEIE, $setari)) {
            return self::bifaPusa($setari);
        }

        return self::$bifa ??= self::bifaDinBaza(self::db());
    }

    /** Bifa citită din bază. Fără bază (sau fără rând): pusă, ca până acum. */
    public static function bifaDinBaza(?PDO $db): bool
    {
        if (!$db instanceof PDO) {
            return true;
        }
        try {
            $stmt = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
            $stmt->execute(['k' => self::CHEIE]);
            $valoare = $stmt->fetchColumn();
        } catch (Throwable) {
            return true;
        }

        return self::bifaPusa([self::CHEIE => is_string($valoare) ? $valoare : '1']);
    }

    /** Uită bifa citită (după salvarea ei din admin, în aceeași cerere). */
    public static function uita(): void
    {
        self::$bifa = null;
    }

    /**
     * Doar pentru teste (ca Plugins::folosesteStari): bifa dată direct, fără bază, peste setările date și peste bază. null = ca
     * pe site (setările, apoi baza, citită din nou). Site-ul nu o cheamă niciodată.
     */
    public static function folosesteBifa(?bool $bifa): void
    {
        self::$deTest = $bifa;
        self::$bifa = null;
    }

    private static function db(): ?PDO
    {
        $config = require __DIR__ . '/../../config/app.php';
        $db = Database::connection((array) ($config['db'] ?? []));

        return $db instanceof PDO ? $db : null;
    }
}

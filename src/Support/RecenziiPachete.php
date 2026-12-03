<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Recenziile la pachete (cerute de proprietar pe 3 decembrie 2026; docs/PLUGINURI.md, „Recenzii produse” și „Pachete de
 * produse”): bifa „Recenziile se pot da și la pachete” din Produse → „Pachete produse” (setarea `recenzii_la_pachete`, implicit
 * '1' = ca până acum; lipsa ei din `settings` înseamnă tot '1').
 *
 * Cu bifa scoasă, iar pluginurile `recenzii` și `pachete_produse` pe site, un pachet (un produs cu conținut, PacheteProduse::
 * idPachete) nu are recenzii în public: nu apare în formularul de recenzii ({{product_review_form}}), o recenzie trimisă pentru el
 * e refuzată, pagina lui n-are secțiunea, tab-urile, stelele, numărul și datele structurate ale recenziilor, iar cardurile lui
 * (catalogul, categoriile, {{products_by_template:…}}, produsele similare, manechinul, API-urile catalogului) n-au stele. Recenziile
 * lui rămân în bază și în admin (Recenzii, cu o notă); bifa pusă la loc le arată din nou.
 *
 * Fără unul din cele două pluginuri bifa nu contează (nimic de ascuns), iar cu bifa pusă nu se schimbă nimic, deci nici o
 * citire în plus: setarea se citește doar cu ambele pluginuri pe site, iar pachetele doar cu bifa scoasă, o singură dată pe
 * cerere (ținute aici, ca un card să nu facă nicio cerere la bază).
 */
final class RecenziiPachete
{
    /** Cheia setării: '1' (sau lipsă) = recenziile se pot da și la pachete, '0' = nu. */
    public const CHEIE = 'recenzii_la_pachete';

    /** Pachetele fără recenzii în public, pe cerere: id => true. null = încă necitite. */
    private static ?array $ascunse = null;

    private static ?PDO $db = null;

    /** Bifa are sens pe site: amândouă pluginurile sunt pe site (pornite sau „se oprește”). */
    public static function areSens(): bool
    {
        return PacheteProduse::activ() && Plugins::vizibil('recenzii');
    }

    /** Bifa din setări: true = recenziile se pot da și la pachete (implicit, și cu setarea lipsă). */
    public static function permise(array $setari): bool
    {
        return (string) ($setari[self::CHEIE] ?? '1') !== '0';
    }

    /**
     * Pachetele site-ului fără recenzii în public (id => true): toate pachetele cu bifa scoasă și ambele pluginuri pe site,
     * altfel niciunul. Citite o dată pe cerere.
     *
     * @return array<int, true>
     */
    public static function ascunse(?PDO $db = null): array
    {
        if (self::$ascunse !== null) {
            return self::$ascunse;
        }
        if (!self::areSens()) {
            return self::$ascunse = [];
        }
        $db = $db instanceof PDO ? $db : self::db();
        if (!$db instanceof PDO) {
            return self::$ascunse = [];
        }
        try {
            $stmt = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
            $stmt->execute(['k' => self::CHEIE]);
            $valoare = $stmt->fetchColumn();
        } catch (Throwable) {
            $valoare = false;
        }
        if (self::permise([self::CHEIE => is_string($valoare) ? $valoare : '1'])) {
            return self::$ascunse = [];
        }

        return self::$ascunse = PacheteProduse::idPachete($db);
    }

    /** Produsul e un pachet fără recenzii în public? */
    public static function ascuns(int $idProdus, ?PDO $db = null): bool
    {
        return $idProdus > 0 && isset(self::ascunse($db)[$idProdus]);
    }

    /** Măcar un pachet e fără recenzii în public (pentru scripturile care desenează carduri în browser). */
    public static function oricare(?PDO $db = null): bool
    {
        return self::ascunse($db) !== [];
    }

    /** Uită ce a citit (testele; după salvarea bifei). */
    public static function uita(): void
    {
        self::$ascunse = null;
    }

    private static function db(): ?PDO
    {
        if (self::$db instanceof PDO) {
            return self::$db;
        }
        $config = require __DIR__ . '/../../config/app.php';
        $db = Database::connection((array) ($config['db'] ?? []));

        return self::$db = $db instanceof PDO ? $db : null;
    }
}

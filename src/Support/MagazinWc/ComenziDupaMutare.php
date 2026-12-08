<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use PDO;
use Throwable;

/**
 * „Comenzi venite după mutare” (pista M, decizia 7; docs/MAGAZIN-WC.md, „M”): după comutarea unui site WooCommerce, comenzile noi nu
 * se mai duc înapoi în WooCommerce. În schimb, primele 48 de ore, lista comenzilor (Admin → Comenzi) arată deasupra câte comenzi au
 * venit pe site-ul nou de la mutare, cu legătura spre lista lor și spre CSV-ul lor (filtrul `dupa_mutare=1` al listei și al
 * exportului). La o revenire pe WordPress, proprietarul le reintroduce de mână în WooCommerce din acest CSV (docs/DEPLOY.md).
 *
 * Momentul mutării = ultimul import WordPress aplicat (cea mai nouă `import_amprente.scris_la`: fiecare `--aplica` le scrie din nou pe
 * toate): importul final e chiar înainte de deschidere, iar după comutare nu se mai importă. O comandă „venită după mutare” e o
 * comandă a site-ului (fără `wc_id`: nu vine din WooCommerce), făcută de atunci încolo, neștearsă. Doar pe un site `magazin_wc`.
 */
final class ComenziDupaMutare
{
    /** Cât timp după mutare se arată lista deasupra comenzilor. */
    public const ORE = 48;

    /** Momentul mutării (ora site-ului), sau null: fără import WordPress pe acest site (sau fără magazinul WooCommerce). */
    public static function moment(PDO $db): ?string
    {
        if (!Mod::activ()) {
            return null;
        }
        try {
            $v = $db->query('SELECT MAX(scris_la) FROM import_amprente')->fetchColumn();
        } catch (Throwable) {
            return null;
        }
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** Suntem încă în primele ORE ore de la mutare? */
    public static function inFereastra(PDO $db, ?int $acum = null): bool
    {
        $m = self::moment($db);
        return $m !== null && ($acum ?? time()) < (int) strtotime($m) + self::ORE * 3600;
    }

    /**
     * Condiția SQL a filtrului (pe tabelul `orders`), cu parametrii ei; [] fără momentul mutării.
     *
     * @return array{0: list<string>, 1: array<string, string>}
     */
    public static function conditie(PDO $db): array
    {
        $m = self::moment($db);
        if ($m === null) {
            return [['1 = 0'], []];
        }
        return [['wc_id IS NULL', 'created_at >= :dupa_mutare_de'], ['dupa_mutare_de' => $m]];
    }

    /** Câte comenzi au venit pe site-ul nou de la mutare. */
    public static function numar(PDO $db): int
    {
        [$unde, $p] = self::conditie($db);
        try {
            $q = $db->prepare('SELECT COUNT(*) FROM orders WHERE deleted_at IS NULL AND ' . implode(' AND ', $unde));
            $q->execute($p);
            return (int) $q->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    /** Textul de deasupra listei (gol în afara ferestrei). Doar numere și date, fără HTML. */
    public static function mesaj(PDO $db): string
    {
        if (!self::inFereastra($db)) {
            return '';
        }
        $m = (string) self::moment($db);
        return 'Comenzi venite după mutare (din ' . date('d.m.Y H:i', (int) strtotime($m)) . ', primele ' . self::ORE . ' de ore): ' . self::numar($db)
            . '. Dacă site-ul se întoarce pe WordPress, le reintroduci de acolo din CSV-ul lor (docs/DEPLOY.md, „Revenirea pe găzduirea veche”).';
    }
}

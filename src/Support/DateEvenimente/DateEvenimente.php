<?php

declare(strict_types=1);

namespace App\Support\DateEvenimente;

use App\Support\Plugins;
use PDO;
use Throwable;

/**
 * Pluginul „Date pentru evenimente” (`date_evenimente`; docs/PLUGINURI.md; pista K a mutării unui site WooCommerce,
 * docs/MAGAZIN-WC.md, „K. Datele evenimentelor”): datele unui produs-eveniment (zilele, orele, nota), alegerea datei la cumpărare,
 * calendarul evenimentelor, lista participanților.
 *
 * Ce e al oricărui magazin al CMS-ului: datele produselor (Date, migrarea `date_evenimente/0079`), paginile din panou (datele unui
 * produs, „Evenimente” cu participanții), data unei linii de comandă în panou. Ce e doar al unui site mutat de pe WooCommerce
 * (`magazin_wc`), deocamdată: calendarul public (RandareCalendar, `wcpc/v1/calendar.js`) și alegerea datei pe pagina produsului
 * (Alegere, în formularul `wc:adauga_in_cos`).
 */
final class DateEvenimente
{
    public const PLUGIN = 'date_evenimente';

    /** @var array<string, bool> schema verificată, pe conexiune */
    private static array $schema = [];

    /** Pluginul se vede (pornit sau se oprește) și tabelul lui există (migrarea 0079). */
    public static function disponibil(?PDO $db): bool
    {
        return $db instanceof PDO && Plugins::vizibil(self::PLUGIN) && self::schema($db);
    }

    /** Doar tabelul (importul și testele nu depind de licență). */
    public static function schema(PDO $db): bool
    {
        $k = spl_object_hash($db);
        if (!isset(self::$schema[$k])) {
            try {
                $db->query('SELECT 1 FROM produse_date LIMIT 0');
                self::$schema[$k] = true;
            } catch (Throwable) {
                self::$schema[$k] = false;
            }
        }
        return self::$schema[$k];
    }

    /** Uită ce s-a citit (testele, după o schimbare în bază). */
    public static function reseteaza(): void
    {
        self::$schema = [];
        Setari::reseteaza();
        Date::reseteaza();
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Momentul „comanda a fost plătită” (punctul `comanda.platita` din App\Support\Hooks): îl anunță fiecare drum al plății, o dată pe
 * plată, înaintea emailului de confirmare, ca pluginurile (de pildă `descarcari`: accesul la fișiere) să-și facă partea întâi. O
 * agățare care pică nu ține plata pe loc: eroarea merge în jurnalul serverului.
 */
final class ComandaPlatita
{
    public static function anunta(PDO $db, int $comanda, string $sursa): void
    {
        if ($comanda <= 0) {
            return;
        }
        try {
            Hooks::ruleaza('comanda.platita', $db, $comanda, $sursa);
        } catch (Throwable $e) {
            error_log('ANDAXI-CMS: comanda.platita: comanda ' . $comanda . ' (' . $sursa . '): ' . get_class($e) . ': ' . $e->getMessage());
        }
    }
}

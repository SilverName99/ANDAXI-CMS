<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Limita zilnică a emailurilor trimise prin SMTP (30 nov 2026, cererea proprietarului; App\Support\LimitaSmtp,
 * docs/PLUGINURI.md, „Limita zilnică a SMTP-ului”):
 *
 *  - `email_trimise_zilnic`: un rând pe zi calendaristică (ora României). `zi` (cheia), `trimise` (câte emailuri au plecat sau
 *    au fost rezervate prin SMTP în ziua aceea, mărit atomic), `actualizat_la`. Rândurile mai vechi de 60 de zile le șterge
 *    codul, la primul email al unei zile noi.
 *
 * Pornește gol; niciun alt tabel atins. Fără date personale (doar numere pe zi).
 */
return [
    'descriere' => 'Numărătoarea pe zi a emailurilor trimise prin SMTP (limita zilnică)',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->tabelComplet('email_trimise_zilnic', [
            'zi' => 'DATE NOT NULL',
            'trimise' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'actualizat_la' => 'DATETIME NULL',
        ], [
            'PRIMARY KEY (zi)',
        ]);
    },
];

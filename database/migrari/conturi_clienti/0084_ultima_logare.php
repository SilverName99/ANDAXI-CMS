<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Ziua ultimei logări a unui cont de client (pluginul `conturi_clienti`; pentru automatizarea „Fără logare de X zile”, docs/
 * PLUGINURI.md, „Automatizări newsletter”):
 *
 *  - `users.last_login_at`: momentul ultimei logări (parola, înregistrarea, Google, linkul de confirmare, linkul membrilor:
 *    toate trec prin App\Support\CustomerAuth::login). NULL = nu s-a mai logat de la această actualizare (pe un site vechi,
 *    toate conturile), deci în primele zile nu intră nimeni în fluxul „Fără logare”.
 *
 * Coloană la coadă, NULL, fără index (scanarea orară citește `users`, un tabel mic): ADD COLUMN instant, neblocant; codul de
 * dinainte merge pe schema nouă. Numărul 0084: primul liber după automatizari/0083 (la unire se poate renumerota, docs/
 * MIGRARI.md). `users` e deja în `tabele` al pluginului. Pe copia de verificare coloana se golește (o dată personală).
 */
return [
    'descriere' => 'Conturile de clienți: momentul ultimei logări (users.last_login_at)',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->coloana('users', 'last_login_at', 'DATETIME NULL');
    },
];

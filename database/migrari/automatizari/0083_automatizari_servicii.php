<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Emailurile de serviciu ale automatizărilor (pluginul `automatizari`, App\Support\Automatizari\Servicii; docs/PLUGINURI.md,
 * „Automatizări newsletter”): fluxurile pornite de membri, donații și conturi le trimit și celor care nu sunt abonați la
 * newsletter, cu linkul „Nu mai vreau aceste emailuri” (o oprire pe fel de email, pentru o singură adresă, fără logare).
 *
 *  - `automatizari_opriri`: cine a cerut să nu mai primească un fel de email automat: amprenta adresei (SHA-256 al adresei
 *    cu litere mici, fără spații, ca NewsletterService::amprentaAdresa; adresa însăși nu se păstrează), declanșatorul oprit
 *    și sursa cererii (`link` = butonul paginii, `unu_clic` = POST-ul „cu un clic” al clientului de email, RFC 8058).
 *
 * Numărul 0083: primul liber după newsletter/0082 (o altă lucrare în curs poate lua același număr: la unire se renumerotează,
 * docs/MIGRARI.md). Tabel nou, gol, pe toate site-urile (decizia OD-02). Cât pluginul nu e pornit, nimic nu-l citește în afară
 * de adresa mereu deschisă a linkului de oprire.
 */
return [
    'descriere' => 'Automatizările de serviciu: cine a cerut să nu mai primească un fel de email automat (automatizari_opriri)',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->tabelComplet('automatizari_opriri', [
            'email_hash' => 'CHAR(64) NOT NULL',
            'declansator' => 'VARCHAR(40) NOT NULL',
            'sursa' => "VARCHAR(20) NOT NULL DEFAULT 'link'",
            'created_at' => 'DATETIME NOT NULL',
        ], ['PRIMARY KEY (email_hash, declansator)']);
    },
];

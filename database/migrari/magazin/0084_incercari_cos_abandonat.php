<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Încercările emailului clasic de coș abandonat (30 nov 2026, odată cu limita zilnică a SMTP-ului; docs/PLUGINURI.md,
 * „Limita zilnică a SMTP-ului”): `cart_abandonments.abandoned_email_attempts`, de câte ori a eșuat emailul coșului.
 * EmailAutomation::sendDueAbandonedCartEmails îl reîncearcă la rulările următoare ale cronului de cel mult 3 ori în total
 * (ca trimiterile campaniilor și ale automatizărilor), apoi nu-l mai ia: un coș cu o adresă pe care serverul o refuză nu mai
 * ia un loc din limita zilnică la fiecare rulare, la nesfârșit.
 *
 * Coloană la coadă, cu valoarea implicită 0 (instant). Codul de dinainte merge pe schema nouă; codul nou, cât timp migrarea
 * n-a rulat, trimite ca înainte (fără plafon). Fără date: coșurile eșuate de dinainte pornesc de la 0. Pe copia de verificare
 * `cart_abandonments` vine doar cu structura (regulile copiei), deci și coloana.
 */
return [
    'descriere' => 'Coșurile abandonate: încercările eșuate ale emailului clasic',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->coloana('cart_abandonments', 'abandoned_email_attempts', 'TINYINT UNSIGNED NOT NULL DEFAULT 0');
    },
];

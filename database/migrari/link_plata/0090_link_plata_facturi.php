<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Linkurile de plată pentru facturile emise în ERP (pluginul `link_plata`, App\Support\LinkPlataFactura; docs/PLUGINURI.md,
 * „Link de plată pentru o factură din ERP”): ERP-ul cere un link pentru ce mai e de încasat pe o factură, clientul plătește
 * cu cardul pe /plata/factura/{token}, iar site-ul anunță ERP-ul, care trece încasarea pe factură.
 *
 *  - `link_plata_facturi`: un rând pe link: id-ul din ERP (`erp_link_id`, unic: o cerere reluată nu face încă un link),
 *    factura (id-ul și numărul din ERP), clientul (numele, emailul, telefonul; doar pentru email și procesator, nu pe
 *    pagină), suma, ultimul rest trimis de ERP, referința trimisă procesatorului (`F-{factura}-{n}`, unică), cheia paginii
 *    (unică, de neghicit), starea (pending / paid / cancelled / expired), procesatorul, plata (id-ul ei, suma, „plătit în
 *    plus” cu nota), emailul trimis și anunțul către ERP (încercările, următoarea, eroarea).
 *
 * Tabel nou, gol, pe toate site-urile (decizia OD-02): fără nicio cerere din ERP, nimic nu se schimbă. Plățile BT ale
 * linkurilor stau în `bt_ipay_transactions`, cu `kind` = `factura` (coloana are loc: VARCHAR(10)); nicio coloană nouă acolo.
 */
return [
    'descriere' => 'Linkurile de plată pentru facturile din ERP (link_plata_facturi)',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->tabelComplet('link_plata_facturi', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'erp_link_id' => 'INT UNSIGNED NOT NULL',
            'factura_id' => 'INT UNSIGNED NOT NULL',
            'factura_numar' => 'VARCHAR(40) NOT NULL',
            'client_nume' => "VARCHAR(190) NOT NULL DEFAULT ''",
            'client_email' => 'VARCHAR(190) NULL',
            'client_telefon' => 'VARCHAR(40) NULL',
            'descriere' => 'VARCHAR(190) NULL',
            'suma' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
            'rest_cunoscut' => 'DECIMAL(10,2) NULL',
            'rest_cunoscut_la' => 'DATETIME NULL',
            'referinta' => 'VARCHAR(60) NOT NULL',
            'token' => 'VARCHAR(64) NOT NULL',
            'status' => "VARCHAR(20) NOT NULL DEFAULT 'pending'",
            'procesator' => "VARCHAR(20) NOT NULL DEFAULT 'euplatesc'",
            'procesator_plata' => 'VARCHAR(20) NULL',
            'ep_id' => 'VARCHAR(64) NULL',
            'approval' => 'VARCHAR(64) NULL',
            'suma_platita' => 'DECIMAL(10,2) NULL',
            'platit_in_plus' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'suma_in_plus' => 'DECIMAL(10,2) NULL',
            'nota' => 'VARCHAR(1000) NULL',
            'motiv_anulare' => 'VARCHAR(255) NULL',
            'expires_at' => 'DATETIME NULL',
            'created_at' => 'DATETIME NOT NULL',
            'paid_at' => 'DATETIME NULL',
            'cancelled_at' => 'DATETIME NULL',
            'email_trimis_la' => 'DATETIME NULL',
            'emailuri' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'erp_anuntat_la' => 'DATETIME NULL',
            'erp_incercari' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'erp_urmatoarea' => 'DATETIME NULL',
            'erp_eroare' => 'VARCHAR(500) NULL',
        ], [
            'PRIMARY KEY (id)',
            'UNIQUE KEY uq_link_plata_facturi_erp (erp_link_id)',
            'UNIQUE KEY uq_link_plata_facturi_referinta (referinta)',
            'UNIQUE KEY uq_link_plata_facturi_token (token)',
            'KEY idx_link_plata_facturi_factura (factura_id, status)',
            'KEY idx_link_plata_facturi_erp (status, erp_anuntat_la, erp_urmatoarea)',
        ]);
    },
];

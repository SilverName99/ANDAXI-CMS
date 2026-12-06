<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Descărcările produselor (pluginul `descarcari`; schema o scrie pista D, care importă fișierele și permisiunile WooCommerce,
 * restul — descărcarea, limitele, emailurile — pista I; docs/MAGAZIN-WC.md, docs/PLUGINURI.md, „Descărcări”):
 *
 *  - `produse_fisiere`: fișierele unui produs descărcabil (numele arătat, adresa sau calea fișierului, id-ul lui WooCommerce);
 *  - `permisiuni_descarcare`: cine poate descărca un fișier al unei comenzi (comanda, contul sau adresa de email), câte descărcări
 *    mai are (NULL = nelimitat), de când și până când, câte a făcut; cu id-ul permisiunii WooCommerce (unic);
 *  - `jurnal_descarcari`: fiecare descărcare (permisiunea, contul, momentul), fără adresa IP.
 *
 * Tabele noi, goale pe orice site fără WooCommerce; fără date.
 */
return [
    'descriere' => 'Descărcările produselor: fișierele, permisiunile, jurnalul',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->tabelComplet('produse_fisiere', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'product_id' => 'INT UNSIGNED NOT NULL',
            // cheia fișierului în WooCommerce (un uuid sau un md5), aceeași în permisiuni
            'wc_download_id' => 'VARCHAR(64) NOT NULL',
            'nume' => 'VARCHAR(255) NOT NULL',
            'cale' => 'VARCHAR(1000) NOT NULL',
            'ordine' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
            'created_at' => 'DATETIME NOT NULL',
        ], [
            'PRIMARY KEY (id)',
            'UNIQUE KEY uniq_produse_fisiere_wc (product_id, wc_download_id)',
        ]);
        $s->tabelComplet('permisiuni_descarcare', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'product_id' => 'INT UNSIGNED NOT NULL',
            'wc_download_id' => 'VARCHAR(64) NOT NULL',
            'order_id' => 'INT UNSIGNED NOT NULL',
            'user_id' => 'INT UNSIGNED NULL',
            'email' => 'VARCHAR(190) NOT NULL',
            'descarcari_ramase' => 'INT NULL',
            'acces_de_la' => 'DATETIME NOT NULL',
            'acces_pana' => 'DATETIME NULL',
            'descarcari_facute' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'wc_permission_id' => 'BIGINT UNSIGNED NULL',
        ], [
            'PRIMARY KEY (id)',
            'KEY idx_permisiuni_comanda (order_id)',
            'KEY idx_permisiuni_cont (user_id)',
            'UNIQUE KEY uniq_permisiuni_wc (wc_permission_id)',
        ]);
        $s->tabelComplet('jurnal_descarcari', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'permisiune_id' => 'INT UNSIGNED NOT NULL',
            'user_id' => 'INT UNSIGNED NULL',
            'created_at' => 'DATETIME NOT NULL',
            'wc_log_id' => 'BIGINT UNSIGNED NULL',
        ], [
            'PRIMARY KEY (id)',
            'KEY idx_jurnal_permisiune (permisiune_id)',
            'UNIQUE KEY uniq_jurnal_wc (wc_log_id)',
        ]);
    },
];

<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Datele produselor-eveniment (pluginul `date_evenimente`, pista K a mutării unui site WooCommerce; numărul rezervat în
 * docs/MAGAZIN-WC.md; docs/PLUGINURI.md, „Date pentru evenimente”): `produse_date`, câte un rând pe fiecare dată a unui produs:
 *
 *  - `data_inceput`, `data_sfarsit` (NULL sau aceeași zi = o singură zi; o zi mai târziu = mai multe zile), `ora_inceput`,
 *    `ora_sfarsit` (NULL = fără oră), `toata_ziua`, `nota` (textul arătat lângă dată: în calendar, în coș, în comandă);
 *  - `ordine` (ordinea datelor unui produs, ca lista lor din WooCommerce) și `activ` (0 = ascunsă: nu se mai poate alege, rămâne
 *    pentru comenzile vechi și în calendar nu apare);
 *  - `wc_cheie`: ziua de început a datei în meta WooCommerce (`_available_dates`), cheia reimportului (unică pe produs); NULL la o
 *    dată făcută în panou.
 *
 * Tabel nou, gol pe orice site (OD-02); fără date. Indecșii: datele unui produs în ordine, zilele (calendarul, lista evenimentelor).
 */
return [
    'descriere' => 'Datele produselor-eveniment (produse_date)',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->tabelComplet('produse_date', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'product_id' => 'INT UNSIGNED NOT NULL',
            'data_inceput' => 'DATE NOT NULL',
            'data_sfarsit' => 'DATE NULL',
            'ora_inceput' => 'TIME NULL',
            'ora_sfarsit' => 'TIME NULL',
            'toata_ziua' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'nota' => 'TEXT NULL',
            'ordine' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
            'activ' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'wc_cheie' => 'VARCHAR(20) NULL',
            'created_at' => 'DATETIME NOT NULL',
            'updated_at' => 'DATETIME NULL',
        ], [
            'PRIMARY KEY (id)',
            'KEY idx_produse_date_produs (product_id, data_inceput)',
            'KEY idx_produse_date_zi (data_inceput)',
            'UNIQUE KEY uniq_produse_date_wc (product_id, wc_cheie)',
        ]);
    },
];

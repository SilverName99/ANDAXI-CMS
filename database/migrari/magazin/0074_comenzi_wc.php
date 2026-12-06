<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Comenzile unui magazin mutat de pe WooCommerce (pista D; docs/MAGAZIN-WC.md, „D. Datele magazinului”). Le scrie importul
 * (App\Support\ImportWordPress\WooCommerce\ScriereWooCommerce):
 *
 *  - `orders.wc_id`: id-ul comenzii în WooCommerce (cheia reimportului; unic); `wc_order_key`: cheia comenzii (`wc_order_…`), cu care
 *    pagina „Comandă primită” și plata unei comenzi vechi se deschid fără cont (pista L); `wc_status`: starea ei WooCommerce, întocmai;
 *    `wc_rambursat`: suma rambursată din WooCommerce (rambursările parțiale nu au o stare a lor);
 *  - `order_items.wc_item_id`: id-ul liniei în WooCommerce (unic);
 *  - `order_item_meta`: datele liniilor pe care tabelul liniilor nu le are (de exemplu data aleasă a unui atelier, pista K), cheie și
 *    valoare, ca `woocommerce_order_itemmeta` (fără cheile interne, care încep cu „_”);
 *  - `order_notes`: notele comenzii (ale magazinului și cele trimise clientului), cu id-ul comentariului WooCommerce (unic).
 *
 * Adoptivă și inertă: coloane la coadă, NULL sau 0; tabelele noi pornesc goale și rămân goale pe site-urile fără WooCommerce.
 */
return [
    'descriere' => 'Comenzile WooCommerce: id-urile, cheia comenzii, starea, rambursatul, datele liniilor, notele',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->coloana('orders', 'wc_id', 'BIGINT UNSIGNED NULL');
        $s->coloana('orders', 'wc_order_key', 'VARCHAR(64) NULL');
        $s->coloana('orders', 'wc_status', 'VARCHAR(30) NULL');
        $s->coloana('orders', 'wc_rambursat', 'DECIMAL(10,2) NOT NULL DEFAULT 0.00');
        $s->unic('orders', 'uniq_orders_wc_id', ['wc_id']);
        $s->index('orders', 'idx_orders_wc_order_key', ['wc_order_key']);
        $s->coloana('order_items', 'wc_item_id', 'BIGINT UNSIGNED NULL');
        $s->unic('order_items', 'uniq_order_items_wc_item_id', ['wc_item_id']);
        $s->tabelComplet('order_item_meta', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'order_item_id' => 'INT UNSIGNED NOT NULL',
            'cheie' => 'VARCHAR(255) NOT NULL',
            'valoare' => 'LONGTEXT NULL',
        ], [
            'PRIMARY KEY (id)',
            'KEY idx_order_item_meta_linie (order_item_id)',
        ]);
        $s->tabelComplet('order_notes', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'order_id' => 'INT UNSIGNED NOT NULL',
            'nota' => 'TEXT NOT NULL',
            'pentru_client' => 'TINYINT(1) NOT NULL DEFAULT 0',
            // „sistem” (WooCommerce însuși) sau numele afișat al omului care a scris-o
            'autor' => 'VARCHAR(190) NULL',
            'created_at' => 'DATETIME NOT NULL',
            'wc_comment_id' => 'BIGINT UNSIGNED NULL',
        ], [
            'PRIMARY KEY (id)',
            'KEY idx_order_notes_comanda (order_id, created_at)',
            'UNIQUE KEY uniq_order_notes_wc_comment_id (wc_comment_id)',
        ]);
    },
];

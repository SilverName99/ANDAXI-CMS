<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Produsele unui magazin mutat de pe WooCommerce (pista D a mutării unui site WooCommerce; docs/MAGAZIN-WC.md, „D. Datele
 * magazinului”). Le scrie importul (App\Support\ImportWordPress\WooCommerce\ScriereWooCommerce), le citesc paginile de produs ale
 * magazinului WooCommerce (pistele G și L):
 *
 *  - `wc_id`: id-ul produsului în WooCommerce (cheia reimportului: a doua aplicare nu dublează; unic);
 *  - `wc_tip`: tipul lui (`simple`; altul e NU la import cât pista lui lipsește);
 *  - `wc_virtual`, `wc_descarcabil`: produsul nu se livrează / are fișiere de descărcat (pista I).
 *
 * Adoptivă și inertă: coloane la coadă, NULL sau 0, deci produsele de azi rămân cum sunt pe orice site; ADD COLUMN instant și
 * un index unic online, fără copierea tabelului.
 */
return [
    'descriere' => 'Produsele WooCommerce: id-ul, tipul, virtual, descărcabil (products.wc_*)',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->coloana('products', 'wc_id', 'BIGINT UNSIGNED NULL');
        $s->coloana('products', 'wc_tip', 'VARCHAR(20) NULL');
        $s->coloana('products', 'wc_virtual', 'TINYINT(1) NOT NULL DEFAULT 0');
        $s->coloana('products', 'wc_descarcabil', 'TINYINT(1) NOT NULL DEFAULT 0');
        $s->unic('products', 'uniq_products_wc_id', ['wc_id']);
    },
];

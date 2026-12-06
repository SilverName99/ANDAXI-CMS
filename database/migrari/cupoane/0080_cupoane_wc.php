<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Cupoanele unui magazin mutat de pe WooCommerce (pista D; docs/MAGAZIN-WC.md, „D. Datele magazinului”): ce are un cupon
 * WooCommerce și cuponul CMS-ului nu, ca regulile lui să rămână aceleași (le aplică checkout-ul magazinului WooCommerce, pista L):
 *
 *  - `wc_id` (cheia reimportului; unic), `wc_tip` (`percent`, `fixed_cart`, `fixed_product`), `wc_descriere`;
 *  - suma minimă și maximă a coșului, „doar singur” (`wc_individual`), produsele și categoriile excluse, fără produsele reduse,
 *    adresele de email permise (`wc_emailuri_json`), limita pe client, limita de articole, de câte ori a fost folosit, transportul
 *    gratuit;
 *  - `cupoane_folosiri`: cine l-a folosit (contul, sau amprenta sha256 a adresei de email cu litere mici; niciodată adresa), pentru
 *    limita pe client.
 *
 * Adoptivă și inertă: coloane la coadă, NULL sau 0; tabelul nou gol pe orice alt site.
 */
return [
    'descriere' => 'Cupoanele WooCommerce: regulile lor și cine le-a folosit',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        foreach ([
            'wc_id' => 'BIGINT UNSIGNED NULL',
            'wc_tip' => 'VARCHAR(20) NULL',
            'wc_descriere' => 'TEXT NULL',
            'wc_minim' => 'DECIMAL(10,2) NULL',
            'wc_maxim' => 'DECIMAL(10,2) NULL',
            'wc_individual' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'wc_exclude_produse_json' => 'LONGTEXT NULL',
            'wc_exclude_categorii_json' => 'LONGTEXT NULL',
            'wc_exclude_reduse' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'wc_emailuri_json' => 'LONGTEXT NULL',
            'wc_limita_per_client' => 'INT UNSIGNED NULL',
            'wc_limita_articole' => 'INT UNSIGNED NULL',
            'wc_utilizari' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'wc_transport_gratuit' => 'TINYINT(1) NOT NULL DEFAULT 0',
        ] as $coloana => $definitie) {
            $s->coloana('coupons', $coloana, $definitie);
        }
        $s->unic('coupons', 'uniq_coupons_wc_id', ['wc_id']);
        $s->tabelComplet('cupoane_folosiri', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'coupon_id' => 'INT UNSIGNED NOT NULL',
            'user_id' => 'INT UNSIGNED NULL',
            'email_hash' => 'CHAR(64) NULL',
            'order_id' => 'INT UNSIGNED NULL',
            'created_at' => 'DATETIME NOT NULL',
        ], [
            'PRIMARY KEY (id)',
            'KEY idx_cupoane_folosiri_cupon (coupon_id)',
        ]);
    },
];

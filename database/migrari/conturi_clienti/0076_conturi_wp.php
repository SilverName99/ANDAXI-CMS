<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Conturile clienților unui site mutat de pe WordPress / WooCommerce (pista D; docs/MAGAZIN-WC.md, „D. Datele magazinului”):
 *
 *  - `users.wp_user_id`: id-ul contului WordPress (cheia reimportului; unic); `users.wp_login`: numele de utilizator WordPress, cu
 *    care contul vechi se putea loga (pagina „Contul meu” a magazinului WooCommerce primește numele sau adresa, pista L);
 *  - `metode_plata_salvate`: cardurile salvate ale clientului la Stripe (doar id-ul metodei Stripe, marca, ultimele 4 cifre și
 *    expirarea, ca în WooCommerce; niciodată numărul cardului), cu id-ul jetonului WooCommerce (unic);
 *  - `parole_setare`: linkurile „setează-ți parola” ale conturilor create la comandă (amprenta jetonului, expirarea; pista L).
 *
 * Adoptivă și inertă: coloane NULL la coadă, tabele noi goale pe orice alt site.
 */
return [
    'descriere' => 'Conturile WordPress: id-ul și numele de utilizator, cardurile salvate, linkurile de setare a parolei',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->coloana('users', 'wp_user_id', 'BIGINT UNSIGNED NULL');
        $s->coloana('users', 'wp_login', 'VARCHAR(60) NULL');
        $s->unic('users', 'uniq_users_wp_user_id', ['wp_user_id']);
        $s->index('users', 'idx_users_wp_login', ['wp_login']);
        $s->tabelComplet('metode_plata_salvate', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'user_id' => 'INT UNSIGNED NOT NULL',
            'procesator' => "VARCHAR(30) NOT NULL DEFAULT 'stripe'",
            // id-ul metodei la procesator (pm_… la Stripe)
            'token' => 'VARCHAR(255) NOT NULL',
            'tip' => "VARCHAR(20) NOT NULL DEFAULT 'card'",
            'marca' => 'VARCHAR(30) NULL',
            'ultimele4' => 'CHAR(4) NULL',
            'expira_luna' => 'TINYINT UNSIGNED NULL',
            'expira_an' => 'SMALLINT UNSIGNED NULL',
            'implicita' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'created_at' => 'DATETIME NOT NULL',
            'wc_token_id' => 'BIGINT UNSIGNED NULL',
        ], [
            'PRIMARY KEY (id)',
            'KEY idx_metode_cont (user_id)',
            'UNIQUE KEY uniq_metode_wc (wc_token_id)',
        ]);
        $s->tabelComplet('parole_setare', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'user_id' => 'INT UNSIGNED NOT NULL',
            'jeton_hash' => 'CHAR(64) NOT NULL',
            'expira_la' => 'DATETIME NOT NULL',
            'folosit_la' => 'DATETIME NULL',
            'created_at' => 'DATETIME NOT NULL',
        ], [
            'PRIMARY KEY (id)',
            'UNIQUE KEY uniq_parole_setare_jeton (jeton_hash)',
            'KEY idx_parole_setare_cont (user_id)',
        ]);
    },
];

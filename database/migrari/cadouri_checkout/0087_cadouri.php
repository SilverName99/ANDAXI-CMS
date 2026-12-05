<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Cadourile din coș și din checkout (pluginul `cadouri_checkout`, App\Support\CadouriCheckout; docs/PLUGINURI.md, „Cadouri în
 * Checkout”):
 *
 *  - `cadouri`: un cadou, cu numele, poza, descrierea scurtă, pragul (lei, valoarea produselor din coș cu TVA, după cupon și
 *    reduceri, fără transport), bifa „Activ”, perioada opțională (ora României) și ordinea în listă;
 *  - `cadouri_continut`: ce conține un cadou: produse din catalog (`product_id`, și unul ascuns sau inactiv) sau coduri din ERP
 *    scrise de mână (`cod_erp`, cu `nume`), fiecare cu cantitatea lui;
 *  - `orders.cadou_id`, `orders.cadou_nume`: cadoul ales, înghețat pe comandă (numele de atunci);
 *  - `order_items.cadou_id`, `order_items.cadou_cod_erp`: liniile cadoului (prețul 0, „(Cadou)” în nume), cu codul din ERP al
 *    unui produs care nu e pe site.
 *
 * Tabele și coloane noi pe toate site-urile (decizia OD-02), goale și NULL: fără niciun cadou, site-ul, comenzile și ERP-ul nu
 * se schimbă cu nimic. Coloanele la coadă, NULL, fără index: ADD COLUMN instant, neblocant; codul de dinainte merge pe schema
 * nouă.
 */
return [
    'descriere' => 'Cadourile din coș (cadouri, cadouri_continut, orders.cadou_*, order_items.cadou_*)',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->tabelComplet('cadouri', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'nume' => 'VARCHAR(160) NOT NULL',
            'imagine' => 'VARCHAR(500) NULL',
            'descriere' => 'VARCHAR(300) NULL',
            'prag' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
            'activ' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'valabil_de' => 'DATETIME NULL',
            'valabil_pana' => 'DATETIME NULL',
            'ordine' => 'INT NOT NULL DEFAULT 0',
            'created_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP',
            'updated_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        ], [
            'PRIMARY KEY (id)',
            'KEY idx_cadouri_activ (activ, ordine)',
        ]);
        $s->tabelComplet('cadouri_continut', [
            'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
            'cadou_id' => 'INT UNSIGNED NOT NULL',
            'product_id' => 'INT UNSIGNED NULL',
            'cod_erp' => 'VARCHAR(64) NULL',
            'nume' => 'VARCHAR(190) NULL',
            'cantitate' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 1',
            'ordine' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
        ], [
            'PRIMARY KEY (id)',
            'KEY idx_cadouri_continut_cadou (cadou_id, ordine)',
        ]);
        $s->coloana('orders', 'cadou_id', 'INT UNSIGNED NULL');
        $s->coloana('orders', 'cadou_nume', 'VARCHAR(160) NULL');
        $s->coloana('order_items', 'cadou_id', 'INT UNSIGNED NULL');
        $s->coloana('order_items', 'cadou_cod_erp', 'VARCHAR(64) NULL');
    },
];

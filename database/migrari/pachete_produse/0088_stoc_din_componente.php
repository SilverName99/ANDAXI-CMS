<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Stocul unui pachet socotit din produsele lui (pluginul `pachete_produse`; App\Support\PacheteProduse; docs/PLUGINURI.md,
 * „Pachete de produse”, „Stoc din produsele componente”).
 *
 *  - `products.bundle_stock_from_components`: bifa din editorul pachetului, oprită implicit (0 = stocul pachetului e al lui ori
 *    cel din ERP după SKU-ul lui, ca înainte; 1 = cât se poate face din stocul fiecărui produs din pachet);
 *  - `order_items.bundle_components_json`: pe linia unei comenzi cu un astfel de pachet, conținutul lui fixat la plasare
 *    (`[{"id", "sku", "name", "qty"}]`, cantitatea pe un pachet), ca ERP-ul să primească tot timpul exact produsele
 *    vândute, chiar dacă pachetul se schimbă între plasare și trimitere.
 *
 * Doar adăugări, cu valori implicite care păstrează comportamentul de dinainte: pe orice site de azi niciun pachet nu are bifa,
 * deci nimic nu se schimbă; codul de dinainte merge pe schema nouă (coloane la coadă).
 */
return [
    'descriere' => 'Pachetele: stocul din produsele componente și conținutul fixat pe comandă (pachete_produse)',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->coloana('products', 'bundle_stock_from_components', 'TINYINT(1) NOT NULL DEFAULT 0');
        $s->coloana('order_items', 'bundle_components_json', 'LONGTEXT NULL');
    },
];

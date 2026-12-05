<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Mărimile (variantele) din același cadou (pluginul `cadouri_checkout`, App\Support\CadouriCheckout; docs/PLUGINURI.md,
 * „Cadouri în Checkout”, „Mărimile unui cadou”; hotărârea proprietarului din 2 dec 2026: un cadou își are mărimile în el):
 *
 *  - `cadouri_continut.varianta`: eticheta scurtă a variantei unui rând din „Ce conține” (de exemplu „23-26”). NULL = rândul
 *    intră mereu în cadou (ca înainte); rândurile cu aceeași etichetă sunt o variantă, iar clientul alege exact una;
 *  - `orders.cadou_varianta`: varianta aleasă, înghețată pe comandă (NULL fără variantă; `cadou_nume` o are și el în nume).
 *
 * Coloane la coadă, NULL, fără index: ADD COLUMN instant, neblocant. Pe orice site de azi niciun rând nu are variantă, deci
 * cadourile, coșul, comenzile și ERP-ul rămân exact cum erau; codul de dinainte merge pe schema nouă.
 */
return [
    'descriere' => 'Cadourile: varianta (mărimea) unui rând din conținut și varianta aleasă pe comandă (cadouri_checkout)',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->coloana('cadouri_continut', 'varianta', 'VARCHAR(40) NULL');
        $s->coloana('orders', 'cadou_varianta', 'VARCHAR(40) NULL');
    },
];

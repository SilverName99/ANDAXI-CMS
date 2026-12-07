<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Descărcările în orice magazin al CMS-ului (pluginul `descarcari`, pista I; docs/PLUGINURI.md, „Descărcări”): ce lipsea schemei
 * pistei D (0075) ca fișierele să se poată încărca din panou și să se dea după plată și pe magazinul obișnuit:
 *
 *  - `products.descarcari_limita`: de câte ori se poate descărca fiecare fișier, pe bucată cumpărată (NULL = oricât; ca
 *    `_download_limit` al WooCommerce, unde -1 e „oricât”);
 *  - `products.descarcari_zile`: după câte zile de la plată expiră linkul (NULL = nu expiră; ca `_download_expiry`);
 *  - `produse_fisiere.fisier`: numele fișierului în dosarul privat al site-ului (`storage/descarcari/`), pentru un fișier încărcat
 *    în panou sau adus de import din dosarul protejat al WooCommerce; NULL = fișierul e o adresă (`cale`), spre care descărcarea
 *    trimite;
 *  - `produse_fisiere.marime`: mărimea fișierului privat, în octeți.
 *
 * Adoptivă și inertă: coloane la coadă, NULL; pe un site fără fișiere nimic nu le citește.
 */
return [
    'descriere' => 'Descărcările în magazinul CMS-ului: limita și expirarea pe produs, fișierele private',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->coloana('products', 'descarcari_limita', 'INT NULL');
        $s->coloana('products', 'descarcari_zile', 'INT NULL');
        $s->coloana('produse_fisiere', 'fisier', 'VARCHAR(255) NULL');
        $s->coloana('produse_fisiere', 'marime', 'BIGINT UNSIGNED NULL');
    },
];

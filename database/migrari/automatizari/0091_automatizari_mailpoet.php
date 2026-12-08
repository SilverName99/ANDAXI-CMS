<?php

declare(strict_types=1);

use App\Support\Migrari\Schema;

/**
 * Automatizările MailPoet importate (pista J a mutării unui site WooCommerce cu MailPoet; docs/MAGAZIN-WC.md, „J. Automatizările
 * newsletterului”; App\Support\ImportWordPress\MailPoet\ScriereAutomatizari). Le scrie importul, le citesc adresele vechi ale MailPoet
 * (App\Support\MailPoetCompat: clicul, deschiderea, „vezi în browser”):
 *
 *  - `automatizari.mailpoet_id`, `automatizari_rulari.mailpoet_id`, `automatizari_emailuri.mailpoet_id` (unice): fluxul, rularea și
 *    emailul din care vin, cheia unei noi aplicări a importului (fără dubluri);
 *  - `automatizari_pasi.mailpoet_pas`: id-ul pasului MailPoet (o rulare în curs continuă de la pasul ei, trimiterile vechi își găsesc
 *    pasul);
 *  - `automatizari_emailuri.mailpoet_hash`, `mailpoet_html`, `mailpoet_text`: hash-ul emailului din adresele vechi și randarea lui
 *    MailPoet din export, păstrată doar pentru „vezi în browser” al trimiterilor de dinainte de mutare (emailul care pleacă de acum
 *    e cel din blocurile builderului, `blocks_json`);
 *  - `newsletter_mailpoet_cozi.trimitere_automatizare_id`: trimiterea (`automatizari_trimiteri`) a cozii unui email de automatizare
 *    trimis de MailPoet, ca deschiderile și clicurile din emailurile vechi să intre în statisticile automatizării.
 *
 * Numărul 0091: primul liber după descarcari/0090 (0079 e rezervat pistei K, 0081 nu se refolosește). Doar coloane la sfârșit, NULL,
 * și indecși pe coloane goale (ALTER-uri instant): pe orice site fără un import MailPoet rămân goale și nimic nu se schimbă.
 */
return [
    'descriere' => 'Automatizările MailPoet importate: id-urile MailPoet ale fluxurilor, pașilor, emailurilor și rulărilor, randarea MailPoet '
        . 'a emailurilor pentru „vezi în browser” și legătura cozilor vechi cu trimiterile',
    'tip' => 'schema',
    'blocanta' => false,
    'sus' => static function (Schema $s): void {
        $s->coloana('automatizari', 'mailpoet_id', 'INT UNSIGNED NULL');
        $s->unic('automatizari', 'uniq_automatizari_mailpoet', ['mailpoet_id']);
        $s->coloana('automatizari_pasi', 'mailpoet_pas', 'VARCHAR(191) NULL');
        $s->coloana('automatizari_emailuri', 'mailpoet_id', 'INT UNSIGNED NULL');
        $s->coloana('automatizari_emailuri', 'mailpoet_hash', 'VARCHAR(150) NULL');
        $s->coloana('automatizari_emailuri', 'mailpoet_html', 'LONGTEXT NULL');
        $s->coloana('automatizari_emailuri', 'mailpoet_text', 'LONGTEXT NULL');
        $s->unic('automatizari_emailuri', 'uniq_automatizari_emailuri_mailpoet', ['mailpoet_id']);
        $s->coloana('automatizari_rulari', 'mailpoet_id', 'INT UNSIGNED NULL');
        $s->unic('automatizari_rulari', 'uniq_automatizari_rulari_mailpoet', ['mailpoet_id']);
        $s->coloana('newsletter_mailpoet_cozi', 'trimitere_automatizare_id', 'INT UNSIGNED NULL');
        $s->index('newsletter_mailpoet_cozi', 'idx_trimitere_automatizare', ['trimitere_automatizare_id']);
    },
];

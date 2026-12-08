<?php

declare(strict_types=1);

/**
 * Testul de fum al coșului și al finalizării comenzii pe SITE-UL NOU, niciodată pe site-ul live (N4 din pista N a mutării unui site
 * WooCommerce; docs/MAGAZIN-WC.md, „N. Comparația site vechi – site nou”). Îl rulăm noi, pe copia de verificare (Stripe în modul de
 * test, emailurile doar spre proprietar, cronurile oprite: gărzile copiei) sau pe oglinda locală făcută din exportul anonimizat:
 *
 *   read -rs VERIFICARE_POARTA_PAROLA; export VERIFICARE_POARTA_PAROLA
 *   php tools/verificare/fum-magazin.php --url=https://<copia de verificare> --poarta=verificare --produs=/product/<slug>/ \
 *       --checkout=/<pagina finalizării>/ --cos=/<pagina coșului>/ [--plaseaza] [--email=<adresă inventată>]
 *
 * Paza (înaintea oricărui coș): /_andaxi/ping trebuie să fie al codului comun, iar site-ul pe calculatorul tău sau o copie de
 * verificare (bannerul ei); o cheie Stripe live oprește totul. Ce face și ce verifică: capul lui lib/fum-magazin.php. Cod de ieșire:
 * 0 „TRECE”; 1 „PICĂ” (sau oprit de pază); 2 refuzat, nimic cerut.
 *
 * Fișierul folosește doar sintaxa PHP 7.0 (ca un PHP prea vechi să-și vadă versiunea); lib/fum-magazin.php e PHP 8.3.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/intrare.php';

$textConfig = (string) @file_get_contents(dirname(__DIR__, 2) . '/config/app.php');
$phpMin = preg_match("/'php_min'\\s*=>\\s*'([0-9.]+)'/", $textConfig, $m) === 1 ? $m[1] : '8.3';
if (version_compare(PHP_VERSION, $phpMin, '<')) {
    fwrite(STDERR, 'EROARE: PHP ' . PHP_VERSION . ' e mai vechi decât minimul codului (' . $phpMin . '). Nu am cerut nimic.' . "\n");
    exit(2);
}
require_once __DIR__ . '/lib/php-cli.php';
$lipsaExtensii = \Unelte\Verificare\PhpCli::lipsa(array('curl', 'dom'), 'tools/verificare/fum-magazin.php');
if ($lipsaExtensii !== null) {
    fwrite(STDERR, 'EROARE: ' . $lipsaExtensii . ". Nu am cerut nimic.\n");
    exit(2);
}

require_once __DIR__ . '/lib/fum-magazin.php';

exit(\Unelte\Verificare\FumMagazin::ruleaza($argv));

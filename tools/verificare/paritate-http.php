<?php

declare(strict_types=1);

/**
 * Comparația HTTP și SEO a site-ului vechi (WordPress) cu site-ul nou, adresă cu adresă (N1 din pista N a mutării unui site
 * WooCommerce; docs/MAGAZIN-WC.md, „N. Comparația site vechi – site nou”; docs/VERIFICARE.md, „Comparația HTTP a unei mutări
 * WordPress”). O rulează proprietarul pe server, din clona repo-ului, după restaurarea exportului și captură:
 *
 *   php tools/verificare/paritate-http.php --vechi=https://<domeniul> --captura=<dosarul capturii> --sha-captura=<sha256> \
 *       --adrese=<adrese.json al exportului> --nou=https://<copia de verificare> --poarta=verificare \
 *       --config=<site/privat/paritate.json> --iesire=<dosar nou, în afara repo-ului>
 *
 * Site-ul vechi se citește din captura verificată; doar adresele care lipsesc din ea se cer de pe site-ul live (doar GET, fără
 * cookie-uri, cel mult o cerere pe secundă, cel mult --buget cereri, implicit 200). Nu se cere niciodată, de pe niciun site, ce
 * refuză lib/adrese-sigure.php: interogările cu alte chei decât s, paged, orderby, et_blog, p, page_id (deci niciun add-to-cart,
 * wc-ajax, wc-api, descărcare sau router MailPoet), administrarea, logarea, wp-json, xmlrpc, wp-cron, sub-paginile contului și
 * ale finalizării comenzii. Doar documentele: niciun fișier al paginilor, niciun tracker.
 *
 * Opțiuni: --buget=<n> (cererile spre site-ul vechi; --buget=0 după comutare, când domeniul e al site-ului nou), --max=<n>
 * (adresele comparate, implicit 3000), --pauza-nou=<secunde> (implicit 1; cel puțin 1 pe un site care nu e pe calculatorul tău),
 * --poarta=<utilizator> (copia de verificare; parola doar în VERIFICARE_POARTA_PAROLA, niciodată în linia de comandă).
 *
 * Ce compară și ce scrie: capul lui lib/paritate-http.php. Cod de ieșire: 0 „LA FEL” (diferențele doar declarate); 1 „DIFERĂ”,
 * „PARȚIAL” (bugetul sau --max) sau oprită; 2 refuzată (argumentele, configurația, captura care nu trece verificarea, ieșirea în
 * repo), fără nicio cerere.
 *
 * Fișierul folosește doar sintaxa PHP 7.0 (ca un PHP prea vechi să-și vadă versiunea); lib/paritate-http.php e PHP 8.3.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/intrare.php';

$textConfig = (string) @file_get_contents(dirname(__DIR__, 2) . '/config/app.php');
$phpMin = preg_match("/'php_min'\\s*=>\\s*'([0-9.]+)'/", $textConfig, $m) === 1 ? $m[1] : '8.3';
if (version_compare(PHP_VERSION, $phpMin, '<')) {
    fwrite(STDERR, 'EROARE: PHP ' . PHP_VERSION . ' e mai vechi decât minimul codului (' . $phpMin . '). Rulează cu un PHP mai nou, '
        . "de exemplu /opt/alt/php83/usr/bin/php (versiunile: ls /opt/alt | grep php). Nu am cerut nimic.\n");
    exit(2);
}
require_once __DIR__ . '/lib/php-cli.php';
$lipsaExtensii = \Unelte\Verificare\PhpCli::lipsa(array('curl', 'dom', 'mbstring'), 'tools/verificare/paritate-http.php');
if ($lipsaExtensii !== null) {
    fwrite(STDERR, 'EROARE: ' . $lipsaExtensii . ". Nu am cerut nimic.\n");
    exit(2);
}

require_once __DIR__ . '/lib/paritate-http.php';

exit(\Unelte\Verificare\ParitateHttp::ruleaza($argv));

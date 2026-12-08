<?php

declare(strict_types=1);

/**
 * Adresele pe care uneltele de comparație le pot cere de pe un site WordPress live (pista N a mutării unui site WooCommerce;
 * docs/MAGAZIN-WC.md, „N. Comparația site vechi – site nou”; docs/VERIFICARE.md): site-ul vechi se citește doar ca un vizitator
 * care deschide pagini, fără coș, fără formulare, fără logare și fără nimic care să schimbe ceva pe el (decizia 9 a proprietarului).
 * O singură regulă, folosită de tools/verificare/paritate-http.php (N1) și de tools/verificare/amprenta-site.php:
 *
 *  - **interogarea**: doar cheile din CHEI_PERMISE (`s`, `paged`, `orderby`, `et_blog`, `p`, `page_id`), fiecare cu o valoare de
 *    forma ei; orice altă cheie (`add-to-cart`, `wc-ajax`, `wc-api`, `download_file`, `mailpoet_router`, `rest_route`, `action`,
 *    `utm_*`…) face adresa refuzată, oricât de nevinovată ar părea. Cheile se compară exact (PHP-ul WordPress le citește așa);
 *  - **căile WordPress** din INTERZISE (administrarea, logarea, REST, XML-RPC, cronul, comentariile, API-ul WooCommerce,
 *    descărcările protejate, MailPoet), orice fișier `.php` afară de `/index.php`, orice segment din SEGMENTE_INTERZISE
 *    (`add-to-cart`, ieșirea din cont, trackback);
 *  - **paginile contului și ale finalizării comenzii**: pagina însăși se poate cere (un vizitator fără cont vede formularul de
 *    logare sau coșul gol), sub-paginile ei niciodată (comenzile, adresele, ieșirea, comanda primită, plata unei comenzi):
 *    PAGINI_WC, plus cele date de configurația site-ului (adresele lor românești sau alese de site);
 *  - forma: o cale care începe cu „/” (nu „//”), fără octeți de control, fără „\”, fără „..”, cel mult 2000 de caractere;
 *    calea se compară decodată (`%2D` e „-”) și cu litere mici, iar decodată nu are „//” (`/%2Fwp-admin/`) și nici „;”.
 *
 * Sintaxa e PHP 8.3 (php_min); punctele de intrare ale uneltelor verifică versiunea cu sintaxă PHP 7.0.
 */

namespace Unelte\Verificare;

final class AdreseSigure
{
    /** Cheile de interogare permise și forma valorii lor. */
    public const CHEI_PERMISE = [
        's' => '/^[^\x00-\x1f\x7f]{0,200}$/u',
        'paged' => '/^[0-9]{1,6}$/',
        'orderby' => '/^[a-z_-]{1,40}$/',
        'et_blog' => '/^[A-Za-z0-9_-]{0,40}$/',
        'p' => '/^[0-9]{1,12}$/',
        'page_id' => '/^[0-9]{1,12}$/',
    ];

    /**
     * Prefixele căilor WordPress care nu se cer niciodată (calea decodată, cu litere mici): prefixul însuși și tot ce e sub el
     * (`/wp-admin`, `/wp-admin/`, `/wp-admin/x`, dar și `/wp-adminx`: administrarea nu are rude cerute).
     */
    public const INTERZISE = ['/wp-admin', '/wp-login', '/wp-json', '/xmlrpc', '/wp-cron', '/wp-signup', '/wp-activate', '/wp-trackback',
        '/wp-comments-post', '/wp-mail', '/wp-links-opml', '/wc-api', '/wc-auth', '/wc-ajax', '/wp-content/uploads/woocommerce_uploads',
        '/wp-content/plugins/mailpoet', '/mailpoet'];

    /** Segmentele de cale care fac o adresă refuzată oriunde ar fi (`/produs/x/add-to-cart/`, `/contul-meu/customer-logout/`). */
    public const SEGMENTE_INTERZISE = ['add-to-cart', 'customer-logout', 'logout', 'trackback', 'order-received', 'order-pay', 'lost-password',
        'reset-password'];

    /** Paginile WooCommerce (în engleză și în româna WooCommerce) ale căror sub-pagini nu se cer niciodată. */
    public const PAGINI_WC = ['/my-account/', '/contul-meu/', '/checkout/', '/finalizare-comanda/', '/cart/', '/cos/'];

    /**
     * Motivul pentru care adresa NU se cere, sau null dacă se poate cere (doar GET).
     *
     * @param list<string> $paginiWc paginile contului, coșului și finalizării comenzii ale site-ului, în plus față de PAGINI_WC
     * @param array<string, list<string>> $exceptii căile exacte (decodate, litere mici) cu cheile de interogare permise doar acolo
     *        (amprenta-site.php: `/magazin` cu `category`, adresa veche a unei categorii a codului comun, făcută de unealtă)
     */
    public static function refuz(string $cale, array $paginiWc = [], array $exceptii = []): ?string
    {
        if ($cale === '' || $cale[0] !== '/' || str_starts_with($cale, '//') || strlen($cale) > 2000) {
            return 'nu e o cale a site-ului';
        }
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $cale) === 1) {
            return 'caractere de control, spațiu sau „\\” în adresă';
        }
        $cale = explode('#', $cale, 2)[0];
        [$drumBrut, $interogare] = array_pad(explode('?', $cale, 2), 2, null);
        $drum = strtolower(rawurldecode((string) $drumBrut));
        if (preg_match('/[\x00-\x1f\x7f\\\\]/', $drum) === 1 || str_contains($drum, '%')) {
            return 'cale codată de două ori sau cu caractere de control';
        }
        // „//” după decodare (`/%2Fwp-admin/`, `/x/%2F/`): serverul poate uni barele (nginx, merge_slashes) și ajunge într-o cale
        // interzisă pe care prefixele de mai jos n-o văd; „;” (parametrii de cale, `/x/..;/wp-admin`): unele servere îl taie.
        if (str_contains($drum, '//') || str_contains($drum, ';')) {
            return 'cale cu bare duble sau punct și virgulă, după decodare';
        }
        $segmente = explode('/', $drum);
        if (in_array('..', $segmente, true) || in_array('.', $segmente, true)) {
            return 'cale cu „.” sau „..”';
        }
        foreach (self::INTERZISE as $prefix) {
            if (str_starts_with($drum, $prefix)) {
                return 'calea WordPress ' . $prefix . ' (administrare, logare, REST, cron, API, descărcări sau MailPoet)';
            }
        }
        if (str_contains($drum, '.php') && $drum !== '/index.php') {
            return 'un fișier .php';
        }
        foreach ($segmente as $segment) {
            if (in_array($segment, self::SEGMENTE_INTERZISE, true) || str_contains($segment, 'mailpoet')) {
                return 'segmentul „' . $segment . '”';
            }
        }
        foreach (array_merge(self::PAGINI_WC, $paginiWc) as $pagina) {
            $pagina = '/' . trim(strtolower(rawurldecode($pagina)), '/') . '/';
            if ($pagina !== '//' && str_starts_with($drum . '/', $pagina) && rtrim($drum, '/') . '/' !== $pagina) {
                return 'o sub-pagină a paginii ' . $pagina . ' (contul, coșul sau finalizarea comenzii)';
            }
        }
        if ($interogare === null || $interogare === '') {
            return null;
        }
        $deLaExceptie = $exceptii[rtrim($drum, '/') === '' ? '/' : $drum] ?? [];
        foreach (explode('&', $interogare) as $pereche) {
            if ($pereche === '') {
                continue;
            }
            [$cheieBruta, $valoare] = array_pad(explode('=', $pereche, 2), 2, '');
            $cheie = rawurldecode(str_replace('+', ' ', $cheieBruta));
            $valoare = rawurldecode(str_replace('+', ' ', $valoare));
            if (in_array($cheie, $deLaExceptie, true) && preg_match('/^[A-Za-z0-9._~-]{1,200}$/', $valoare) === 1) {
                continue;
            }
            if (!isset(self::CHEI_PERMISE[$cheie])) {
                return 'cheia de interogare „' . self::scurt($cheie) . '” (doar ' . implode(', ', array_keys(self::CHEI_PERMISE)) . ')';
            }
            if (preg_match(self::CHEI_PERMISE[$cheie], $valoare) !== 1) {
                return 'valoarea cheii „' . $cheie . '” nu e de forma ei';
            }
        }
        return null;
    }

    /** Felul refuzului, pentru numărătoare (fără valorile din adresă). */
    public static function fel(string $motiv): string
    {
        return (string) preg_replace('/ „[^”]*”/u', '', explode(' (', $motiv, 2)[0]);
    }

    private static function scurt(string $text): string
    {
        $text = (string) preg_replace('/[^\x21-\x7e]/', '?', $text);
        return strlen($text) > 40 ? substr($text, 0, 37) . '…' : $text;
    }
}

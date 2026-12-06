<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\CadruCapturat;

/**
 * Jetoanele magazinului în forma WooCommerce (pista G): un secret al sesiunii (`$_SESSION['wc_jeton']`, 32 hexa, făcut la prima
 * nevoie), din care ies:
 *
 *  - jetonul cererilor scripturilor (`GET /api/wc/jeton` → antetul `X-WC-Jeton` al fiecărui `POST /api/wc/cos/…`): paginile stau
 *    în cache, deci jetonul nu poate fi în ele;
 *  - nonce-urile formularelor și linkurilor paginii coșului (`woocommerce-cart-nonce`, `_wpnonce` al ștergerii și al anulării),
 *    10 hexa ca la WordPress: un HMAC cu cheia site-ului peste acțiune și secretul sesiunii.
 *
 * Fără sesiune (dovada unei regiuni) nonce-ul e unul fix, fără valoare (normalizat la dovadă); verifica() cere mereu sesiunea.
 */
final class Jeton
{
    private const SESIUNE = 'wc_jeton';

    /** Secretul sesiunii (făcut acum dacă lipsește; cere sesiunea pornită). */
    public static function secret(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        $s = $_SESSION[self::SESIUNE] ?? '';
        if (!is_string($s) || preg_match('/^[a-f0-9]{32}$/', $s) !== 1) {
            $s = bin2hex(random_bytes(16));
            $_SESSION[self::SESIUNE] = $s;
        }
        return $s;
    }

    /** Jetonul cererilor API (64 hexa), sau gol fără sesiune ori fără cheia site-ului. */
    public static function api(): string
    {
        $secret = self::secret();
        $cheie = CadruCapturat::cheie();
        return $secret === '' || $cheie === '' ? '' : hash_hmac('sha256', 'wc-api|' . $secret, $cheie);
    }

    /**
     * Nonce-ul unei acțiuni (10 hexa, ca `wp_create_nonce`), legat de sesiune (secretul ei se face acum dacă lipsește, ca nonce-ul
     * dat paginii să treacă la trimitere). Fără sesiune (dovada importului), unul fix.
     */
    public static function wp(string $actiune): string
    {
        $secret = self::secret();
        if ($secret === '') {
            return substr(hash('sha256', 'fara-sesiune|' . $actiune), 0, 10);
        }
        return substr(hash_hmac('sha256', 'wc-nonce|' . $actiune . '|' . $secret, CadruCapturat::cheie()), 0, 10);
    }

    /** Un nonce primit e al acțiunii, pe sesiunea curentă? */
    public static function verificaWp(string $actiune, mixed $primit): bool
    {
        if (!is_string($primit) || session_status() !== PHP_SESSION_ACTIVE || !is_string($_SESSION[self::SESIUNE] ?? null) || CadruCapturat::cheie() === '') {
            return false;
        }
        return hash_equals(self::wp($actiune), $primit);
    }

    /** Jetonul API primit (antetul `X-WC-Jeton`) e al sesiunii curente? */
    public static function verificaApi(mixed $primit): bool
    {
        if (!is_string($primit) || session_status() !== PHP_SESSION_ACTIVE || !is_string($_SESSION[self::SESIUNE] ?? null)) {
            return false;
        }
        $asteptat = self::api();
        return $asteptat !== '' && hash_equals($asteptat, $primit);
    }
}

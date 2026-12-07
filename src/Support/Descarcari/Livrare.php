<?php

declare(strict_types=1);

namespace App\Support\Descarcari;

/**
 * Trimiterea unui fișier cumpărat (pluginul `descarcari`): fișierul privat, citit bucată cu bucată (nimic în memorie, niciun buffer
 * al paginii), ca atașament, cu tipul lui din listă și `nosniff`, fără cache și fără indexare; cu o singură bucată cerută
 * (`Range: bytes=a-b`, ca la reluarea unei descărcări mari), doar acea bucată (206). Un fișier fără fișier privat (o adresă) trimite
 * acolo (302), ca metoda „doar redirecționare” a WooCommerce.
 */
final class Livrare
{
    private const BUCATA = 1048576;

    /**
     * Bucata cerută prin `Range`, ca [început, sfârșit] (inclusiv), null fără una validă (atunci tot fișierul), sau false dacă nu se
     * poate da (416).
     *
     * @return array{0: int, 1: int}|null|false
     */
    public static function bucata(string $antet, int $marime): array|null|false
    {
        if ($antet === '' || $marime <= 0) {
            return null;
        }
        if (preg_match('/^bytes=(\d*)-(\d*)$/D', trim($antet), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null; // mai multe bucăți sau altă unitate: tot fișierul, ca un server care nu le știe
        }
        if ($m[1] === '') {
            $n = (int) $m[2];
            return $n <= 0 ? false : [max(0, $marime - $n), $marime - 1];
        }
        $start = (int) $m[1];
        $sfarsit = $m[2] === '' ? $marime - 1 : min((int) $m[2], $marime - 1);
        return $start >= $marime || $sfarsit < $start ? false : [$start, $sfarsit];
    }

    /** Antetul `Content-Disposition` cu numele fișierului (ASCII pentru browserele vechi, UTF-8 după RFC 6266). */
    public static function dispozitie(string $nume): string
    {
        $ascii = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $nume);
        return 'attachment; filename="' . ($ascii !== '' ? $ascii : 'fisier') . '"; filename*=UTF-8\'\'' . rawurlencode($nume);
    }

    /**
     * Trimite fișierul privat de la `$cale`. `$doarAntete`: o cerere HEAD.
     *
     * @param array{0: int, 1: int}|null $bucata
     */
    public static function trimite(string $cale, string $nume, ?array $bucata, bool $doarAntete): void
    {
        $marime = (int) filesize($cale);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        @set_time_limit(0);
        [$start, $sfarsit] = $bucata ?? [0, $marime - 1];
        $lungime = $marime === 0 ? 0 : $sfarsit - $start + 1;
        http_response_code($bucata !== null ? 206 : 200);
        header('Content-Type: ' . Descarcari::tip($nume));
        header('Content-Disposition: ' . self::dispozitie($nume));
        header('Content-Length: ' . $lungime);
        header('Accept-Ranges: bytes');
        if ($bucata !== null) {
            header('Content-Range: bytes ' . $start . '-' . $sfarsit . '/' . $marime);
        }
        self::anteteComune();
        if ($doarAntete || $lungime === 0) {
            return;
        }
        $h = fopen($cale, 'rb');
        if ($h === false) {
            return;
        }
        if ($start > 0) {
            fseek($h, $start);
        }
        $ramas = $lungime;
        while ($ramas > 0 && !feof($h) && connection_status() === CONNECTION_NORMAL) {
            $bucati = fread($h, min(self::BUCATA, $ramas));
            if ($bucati === false || $bucati === '') {
                break;
            }
            echo $bucati;
            $ramas -= strlen($bucati);
            flush();
        }
        fclose($h);
    }

    /** Trimite spre adresa unui fișier găzduit altundeva. */
    public static function redirectioneaza(string $adresa): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        self::anteteComune();
        header('Location: ' . $adresa, true, 302);
    }

    /** Răspuns 416: bucata cerută nu e în fișier. */
    public static function bucataGresita(int $marime): void
    {
        http_response_code(416);
        header('Content-Range: bytes */' . $marime);
        self::anteteComune();
    }

    private static function anteteComune(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer');
    }
}

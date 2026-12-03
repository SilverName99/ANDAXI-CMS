<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use GdImage;
use Throwable;

/**
 * Blocul „Countdown” al builderului de emailuri (3 dec 2026, cerut de proprietar): o numărătoare inversă (zile : ore : minute :
 * secunde) ca GIF animat, făcut de site în clipa în care se deschide emailul, ca la magazinele mari.
 *
 * - Adresa: `GET /newsletter/numaratoare/{parametri}.{semnatura}.gif`. `parametri` = base64url al setărilor imaginii (sfârșitul,
 *   mărimea, culorile, etichetele, textul de după sfârșit), `semnatura` = semnătura lor cu cheia secretă a newsletterului
 *   (NewsletterService::semneaza, prefixul `numaratoare|`): nimeni nu poate cere site-ului o imagine cu alte setări, iar o
 *   semnătură greșită dă 404. În adresă nu e nicio dată personală.
 * - Imaginea: 60 de cadre de câte o secundă de la momentul cererii (se joacă o dată și rămâne pe ultimul; Outlook pe Windows
 *   arată doar primul cadru), apoi, după sfârșit, un singur cadru cu 00 și textul de după sfârșit. Desenul e al nostru (GD, fără
 *   FreeType: FontLinii), cu o paletă mică (64 de culori), iar cadrele de după primul au doar căsuțele care s-au schimbat.
 * - Cache pe disc (storage/cache/numaratoare): un GIF pe setări și pe secunda cererii (unul singur, după sfârșit), șterse după
 *   câteva minute.
 *
 * Răspunsul pleacă din public/index.php înaintea sesiunii (fără cookie, fără fișier de sesiune), cât pluginul newsletter e pe site.
 */
final class NumaratoareEmail
{
    public const CALE = '/newsletter/numaratoare/';
    /** Lățimile imaginii (px); înălțimea urmează (inaltime()). */
    public const MARIMI = ['mic' => 360, 'mediu' => 480, 'mare' => 600];
    public const CADRE = 60;
    private const FUS = 'Europe/Bucharest';
    /** Desenul se face de atâtea ori mai mare, apoi se micșorează: marginile netede. */
    private const MARIRE = 4;
    /** Cât stă un GIF în cache (secunde) și cât de des se curăță dosarul. */
    private const CACHE_VIATA = 300;
    private const IMPLICITE = ['fundal' => '#ffffff', 'cutie' => '#1f2937', 'cifre' => '#ffffff', 'etichete' => '#4b5563'];

    /** Înălțimea imaginii pentru o lățime. */
    public static function inaltime(int $latime): int
    {
        return (int) round(118 * $latime / 600);
    }

    private static function culoare(string $valoare, string $implicit): string
    {
        $v = strtolower(trim($valoare));
        if (preg_match('/^#[0-9a-f]{3}$/', $v) === 1) {
            $v = '#' . $v[1] . $v[1] . $v[2] . $v[2] . $v[3] . $v[3];
        }
        return preg_match('/^#[0-9a-f]{6}$/', $v) === 1 ? $v : $implicit;
    }

    private static function eticheta(mixed $valoare, string $implicit, int $max = 12): string
    {
        $t = FontLinii::curata(is_scalar($valoare) ? (string) $valoare : '');
        return mb_substr($t !== '' ? $t : FontLinii::curata($implicit), 0, $max);
    }

    /**
     * Setările imaginii dintr-un bloc (normalizat de NewsletterService): mărimea, cele patru culori, etichetele (în literele
     * fontului) și textul de după sfârșit.
     *
     * @return array{latime: int, fundal: string, cutie: string, cifre: string, etichete: string, zile: string, ore: string, min: string, sec: string, final: string}
     */
    public static function setari(array $bloc): array
    {
        return [
            'latime' => self::MARIMI[(string) ($bloc['marime'] ?? 'mare')] ?? 600,
            'fundal' => self::culoare((string) ($bloc['background'] ?? ''), self::IMPLICITE['fundal']),
            'cutie' => self::culoare((string) ($bloc['box_color'] ?? ''), self::IMPLICITE['cutie']),
            'cifre' => self::culoare((string) ($bloc['digit_color'] ?? ''), self::IMPLICITE['cifre']),
            'etichete' => self::culoare((string) ($bloc['label_color'] ?? ''), self::IMPLICITE['etichete']),
            'zile' => self::eticheta($bloc['eticheta_zile'] ?? '', 'zile'),
            'ore' => self::eticheta($bloc['eticheta_ore'] ?? '', 'ore'),
            'min' => self::eticheta($bloc['eticheta_min'] ?? '', 'min'),
            'sec' => self::eticheta($bloc['eticheta_sec'] ?? '', 'sec'),
            'final' => mb_substr(FontLinii::curata((string) ($bloc['text_final'] ?? '')), 0, 40),
        ];
    }

    /**
     * Sfârșitul unei date din builder („2026-12-24T23:59”, ora României) sau dintr-o rulare („2026-12-24 23:59:59”, în fusul
     * aplicației, ca Ceas::sql: `$fus`).
     */
    public static function sfarsit(string $data, ?string $fus = null): ?int
    {
        $data = trim(str_replace('T', ' ', $data));
        foreach (['!Y-m-d H:i:s', '!Y-m-d H:i'] as $format) {
            $d = DateTimeImmutable::createFromFormat($format, $data, new DateTimeZone($fus ?? self::FUS));
            if ($d !== false && $d->format(substr($format, 1)) === $data) {
                return $d->getTimestamp();
            }
        }
        return null;
    }

    /** Data sfârșitului, pe românește („24.12.2026, ora 23:59”), pentru textul alternativ al imaginii. */
    public static function textSfarsit(int $sfarsit): string
    {
        $d = (new DateTimeImmutable('@' . $sfarsit))->setTimezone(new DateTimeZone(self::FUS));
        return $d->format('d.m.Y') . ', ora ' . $d->format('H:i');
    }

    /** Parametrii semnați ai unei imagini: base64url al setărilor cu sfârșitul. */
    public static function parametri(array $setari, int $sfarsit): string
    {
        $parti = ['1', (string) $sfarsit, (string) $setari['latime'], substr($setari['fundal'], 1), substr($setari['cutie'], 1),
            substr($setari['cifre'], 1), substr($setari['etichete'], 1), $setari['zile'], $setari['ore'], $setari['min'], $setari['sec'],
            $setari['final']];
        return rtrim(strtr(base64_encode(implode('|', $parti)), '+/', '-_'), '=');
    }

    /** Adresa întreagă, semnată, a imaginii unui bloc cu sfârșitul dat. */
    public static function url(array $bloc, int $sfarsit): string
    {
        $parametri = self::parametri(self::setari($bloc), $sfarsit);
        return rtrim(NewsletterService::appBaseUrl(), '/') . self::CALE . $parametri . '.' . NewsletterService::semneaza('numaratoare|' . $parametri) . '.gif';
    }

    /**
     * Setările din parametrii unei adrese (după semnătură), verificate din nou (o adresă veche sau o greșeală nu desenează
     * nimic ciudat): null dacă nu se potrivesc.
     *
     * @return array{sfarsit: int, latime: int, fundal: string, cutie: string, cifre: string, etichete: string, zile: string, ore: string, min: string, sec: string, final: string}|null
     */
    public static function decodeaza(string $parametri): ?array
    {
        $text = base64_decode(strtr($parametri, '-_', '+/'), true);
        if ($text === false || !mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $p = explode('|', $text);
        if (count($p) !== 12 || $p[0] !== '1' || !ctype_digit($p[1]) || !in_array((int) $p[2], self::MARIMI, true)) {
            return null;
        }
        foreach ([3, 4, 5, 6] as $i) {
            if (preg_match('/^[0-9a-f]{6}$/', $p[$i]) !== 1) {
                return null;
            }
        }
        $s = ['sfarsit' => (int) $p[1], 'latime' => (int) $p[2], 'fundal' => '#' . $p[3], 'cutie' => '#' . $p[4], 'cifre' => '#' . $p[5],
            'etichete' => '#' . $p[6], 'zile' => self::eticheta($p[7], 'zile'), 'ore' => self::eticheta($p[8], 'ore'),
            'min' => self::eticheta($p[9], 'min'), 'sec' => self::eticheta($p[10], 'sec'), 'final' => mb_substr(FontLinii::curata($p[11]), 0, 40)];
        return $s['sfarsit'] > 0 && $s['sfarsit'] < 4102444800 ? $s : null;
    }

    // ── Răspunsul (GET /newsletter/numaratoare/…) ────────────────────────────────────────────────────────────────────

    /**
     * public/index.php, înaintea sesiunii: dacă cererea e pentru o numărătoare și pluginul newsletter e pe site, răspunde
     * (imaginea sau 404) și întoarce true. Altfel nu face nimic (routerul dă 404, cu garda pluginurilor).
     */
    public static function intercepteaza(): bool
    {
        $metoda = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
        $cale = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
        if (!in_array($metoda, ['GET', 'HEAD'], true) || !str_starts_with($cale, self::CALE)) {
            return false;
        }
        try {
            Plugins::incarca();
            if (!Plugins::vizibil('newsletter')) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }
        self::raspunde(substr($cale, strlen(self::CALE)), $metoda === 'HEAD');
        return true;
    }

    /** Imaginea pentru restul adresei („{parametri}.{semnatura}.gif”), sau 404. */
    public static function raspunde(string $rest, bool $faraCorp = false, ?int $acum = null): void
    {
        $gif = null;
        try {
            if (preg_match('/^([A-Za-z0-9_-]{16,800})\.([A-Za-z0-9_-]{43})\.gif$/', $rest, $m) === 1
                && NewsletterService::semnaturaNoua('numaratoare|' . $m[1], $m[2])) {
                $setari = self::decodeaza($m[1]);
                if ($setari !== null) {
                    $gif = self::dinCache($m[1], $setari, $acum ?? time());
                }
            }
        } catch (Throwable $e) {
            error_log('Numărătoarea din email nu s-a putut face: ' . $e->getMessage());
            $gif = null;
        }
        if (!headers_sent()) {
            header_remove('Set-Cookie');
            header('X-Robots-Tag: noindex');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: 0');
            if ($gif === null) {
                http_response_code(404);
                header('Content-Type: text/plain; charset=utf-8');
            } else {
                http_response_code(200);
                header('Content-Type: image/gif');
                header('Content-Length: ' . strlen($gif));
            }
        }
        if (!$faraCorp) {
            echo $gif ?? 'Not found';
        }
    }

    /** GIF-ul din cache (aceleași setări, aceeași secundă), altfel făcut acum și pus în cache. */
    public static function dinCache(string $parametri, array $setari, int $acum): string
    {
        $gata = $setari['sfarsit'] <= $acum;
        $dosar = Paths::stocareSite('cache/numaratoare');
        $fisier = $dosar . '/' . sha1($parametri) . '-' . ($gata ? 'gata' : (string) $acum) . '.gif';
        if (is_file($fisier)) {
            $din = @file_get_contents($fisier);
            if (is_string($din) && $din !== '') {
                return $din;
            }
        }
        $gif = self::gif($setari, $acum);
        if (is_dir($dosar) && is_writable($dosar)) {
            $temporar = $fisier . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($temporar, $gif) !== false) {
                @rename($temporar, $fisier);
            }
            self::curataCache($dosar, $acum);
        }
        return $gif;
    }

    /** Șterge GIF-urile mai vechi de câteva minute (cel mult o dată pe minut: semnul e data fișierului `.curatat`). */
    private static function curataCache(string $dosar, int $acum): void
    {
        $semn = $dosar . '/.curatat';
        $ultima = @filemtime($semn);
        if ($ultima !== false && $ultima > $acum - 60) {
            return;
        }
        @touch($semn);
        foreach (glob($dosar . '/*.{gif,tmp}', GLOB_BRACE) ?: [] as $f) {
            $m = @filemtime($f);
            if ($m !== false && $m < time() - self::CACHE_VIATA) {
                @unlink($f);
            }
        }
    }

    // ── Desenul ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }

    /**
     * Paleta: cele patru culori și treptele dintre ele (marginile netede: cifră pe căsuță, etichetă pe fundal, căsuță pe fundal),
     * exact 64 de intrări (cele lipsă repetă fundalul), în aceeași ordine la fiecare cadru.
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private static function paleta(array $s): array
    {
        $fundal = self::rgb($s['fundal']);
        $cutie = self::rgb($s['cutie']);
        $cifre = self::rgb($s['cifre']);
        $etichete = self::rgb($s['etichete']);
        $paleta = [$fundal, $cutie, $cifre, $etichete];
        $trepte = static function (array $a, array $b, int $n) use (&$paleta): void {
            for ($i = 1; $i <= $n; $i++) {
                $t = $i / ($n + 1);
                $paleta[] = [(int) round($a[0] + ($b[0] - $a[0]) * $t), (int) round($a[1] + ($b[1] - $a[1]) * $t), (int) round($a[2] + ($b[2] - $a[2]) * $t)];
            }
        };
        $trepte($cutie, $cifre, 24);
        $trepte($fundal, $etichete, 18);
        $trepte($fundal, $cutie, 18);
        $unice = [];
        foreach ($paleta as $c) {
            $unice[implode(',', $c)] = $c;
        }
        $paleta = array_values($unice);
        while (count($paleta) < 64) {
            $paleta[] = $fundal;
        }
        return array_slice($paleta, 0, 64);
    }

    /** O imagine cu paletă (imagecreate) cu paleta dată, în ordine; `$plina` = umplută la 256 (GD alege atunci culoarea cea mai apropiată). */
    private static function cuPaleta(int $w, int $h, array $paleta, bool $plina): GdImage
    {
        $img = imagecreate($w, $h);
        foreach ($paleta as [$r, $g, $b]) {
            imagecolorallocate($img, $r, $g, $b);
        }
        if ($plina) {
            [$r, $g, $b] = $paleta[0];
            for ($i = count($paleta); $i < 256; $i++) {
                imagecolorallocate($img, $r, $g, $b);
            }
        }
        return $img;
    }

    /** Aduce o imagine truecolor la culorile paletei (cea mai apropiată), ca toate cadrele să le aibă exact. */
    private static function laPaleta(GdImage $img, array $paleta): void
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $p = self::cuPaleta($w, $h, $paleta, true);
        imagecopy($p, $img, 0, 0, 0, 0, $w, $h);
        imagecopy($img, $p, 0, 0, 0, 0, $w, $h);
    }

    /** Desenul la scara MARIRE, micșorat la ($w, $h), adus la paletă. */
    private static function micsoreaza(GdImage $mare, int $w, int $h, array $paleta): GdImage
    {
        $mic = imagecreatetruecolor($w, $h);
        imagecopyresampled($mic, $mare, 0, 0, 0, 0, $w, $h, imagesx($mare), imagesy($mare));
        self::laPaleta($mic, $paleta);
        return $mic;
    }

    private static function aloca(GdImage $img, string $hex): int
    {
        [$r, $g, $b] = self::rgb($hex);
        return (int) imagecolorallocate($img, $r, $g, $b);
    }

    private static function dreptunghiRotunjit(GdImage $img, float $x, float $y, float $w, float $h, float $r, int $c): void
    {
        $x1 = (int) round($x);
        $y1 = (int) round($y);
        $x2 = (int) round($x + $w) - 1;
        $y2 = (int) round($y + $h) - 1;
        $r = (int) round($r);
        imagefilledrectangle($img, $x1 + $r, $y1, $x2 - $r, $y2, $c);
        imagefilledrectangle($img, $x1, $y1 + $r, $x2, $y2 - $r, $c);
        foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
            imagefilledellipse($img, $cx, $cy, 2 * $r, 2 * $r, $c);
        }
    }

    /**
     * Așezarea, în pixeli, pentru o lățime: cele patru căsuțe (x, y, w, h), rotunjirea, cifrele (înălțimea, grosimea, spațiul
     * dintre ele), etichetele și textul de după sfârșit.
     */
    private static function asezare(int $latime): array
    {
        $k = $latime / 600;
        $casute = [];
        for ($i = 0; $i < 4; $i++) {
            $casute[] = ['x' => $i * 160 * $k, 'y' => 0.0, 'w' => 120 * $k, 'h' => 82 * $k];
        }
        return ['k' => $k, 'h' => self::inaltime($latime), 'casute' => $casute, 'raza' => 12 * $k,
            'cifra' => 44 * $k, 'grosime' => 6.4 * $k, 'spatiu' => 2.4, 'eticheta' => max(8.0, 11.5 * $k), 'gros_eticheta' => max(1.6, 2.1 * $k),
            'sus_eticheta' => 96 * $k, 'final' => 15 * $k, 'gros_final' => 2.6 * $k, 'sus_final' => 95 * $k, 'punct' => 8.4 * $k];
    }

    /** Stratul fără cifre: fundalul, căsuțele, cele două puncte dintre ele, etichetele (sau textul de după sfârșit). */
    private static function strat(array $s, array $a, array $paleta, bool $gata): GdImage
    {
        $f = self::MARIRE;
        $img = imagecreatetruecolor($s['latime'] * $f, $a['h'] * $f);
        imagefill($img, 0, 0, self::aloca($img, $s['fundal']));
        $cutie = self::aloca($img, $s['cutie']);
        $etichete = self::aloca($img, $s['etichete']);
        foreach ($a['casute'] as $i => $c) {
            self::dreptunghiRotunjit($img, $c['x'] * $f, $c['y'] * $f, $c['w'] * $f, $c['h'] * $f, $a['raza'] * $f, $cutie);
            if ($i < 3) {
                $cx = (int) round(($c['x'] + $c['w'] + 20 * $a['k']) * $f);
                foreach ([-11, 11] as $dy) {
                    $cy = (int) round(($c['h'] / 2 + $dy * $a['k']) * $f);
                    imagefilledellipse($img, $cx, $cy, (int) round($a['punct'] * $f), (int) round($a['punct'] * $f), $cutie);
                }
            }
            if (!$gata || $s['final'] === '') {
                $text = [$s['zile'], $s['ore'], $s['min'], $s['sec']][$i];
                $lat = FontLinii::latime($text, $a['eticheta'], $a['gros_eticheta'], 3.2);
                FontLinii::scrie($img, $text, ($c['x'] + ($c['w'] - $lat) / 2) * $f, $a['sus_eticheta'] * $f, $a['eticheta'] * $f,
                    $a['gros_eticheta'] * $f, $etichete, 3.2);
            }
        }
        if ($gata && $s['final'] !== '') {
            $inalt = $a['final'];
            $gros = $a['gros_final'];
            $lat = FontLinii::latime($s['final'], $inalt, $gros, 2.6);
            if ($lat > $s['latime'] - 8) {
                $inalt *= ($s['latime'] - 8) / $lat;
                $gros *= ($s['latime'] - 8) / $lat;
                $lat = FontLinii::latime($s['final'], $inalt, $gros, 2.6);
            }
            FontLinii::scrie($img, $s['final'], ($s['latime'] - $lat) / 2 * $f, ($a['sus_final'] + ($a['final'] - $inalt) / 2) * $f,
                $inalt * $f, $gros * $f, $etichete, 2.6);
        }
        return self::micsoreaza($img, $s['latime'], $a['h'], $paleta);
    }

    /**
     * Cifrele 0–9, fiecare pe culoarea căsuței, micșorate și aduse la paletă (se lipesc apoi în căsuțe). `$scara` < 1: cifrele
     * mai mici, pentru trei cifre într-o căsuță (zilele peste 99).
     *
     * @return array{cifre: array<int, GdImage>, w: int, h: int, pas: float, margine: float, lat: float, inalt: float}
     */
    private static function cifre(array $s, array $a, array $paleta, float $scara = 1.0): array
    {
        $f = self::MARIRE;
        $inalt = $a['cifra'] * $scara;
        $gros = $a['grosime'] * $scara;
        $latCifra = FontLinii::LATIME_CIFRA * $inalt / 10;
        $margine = $gros / 2 + 1;
        $w = (int) ceil($latCifra + 2 * $margine);
        $h = (int) ceil($inalt + 2 * $margine);
        $rez = [];
        for ($d = 0; $d <= 9; $d++) {
            $mare = imagecreatetruecolor($w * $f, $h * $f);
            imagefill($mare, 0, 0, self::aloca($mare, $s['cutie']));
            FontLinii::scrie($mare, (string) $d, ($margine - $gros / 2) * $f, ($margine - $gros / 2) * $f, $inalt * $f, $gros * $f,
                self::aloca($mare, $s['cifre']));
            $rez[$d] = self::micsoreaza($mare, $w, $h, $paleta);
        }
        return ['cifre' => $rez, 'w' => $w, 'h' => $h, 'pas' => $latCifra + $a['spatiu'] * $inalt / 10, 'margine' => $margine,
            'lat' => $latCifra, 'inalt' => $inalt];
    }

    /** Zilele, orele, minutele și secundele rămase (zilele cel mult 999). @return array{0: int, 1: int, 2: int, 3: int} */
    public static function bucati(int $ramas): array
    {
        $ramas = max(0, $ramas);
        return [min(999, intdiv($ramas, 86400)), intdiv($ramas % 86400, 3600), intdiv($ramas % 3600, 60), $ramas % 60];
    }

    /**
     * Căsuța $i cu numărul $n: fundalul căsuței din strat, apoi cifrele (două; trei, mai mici, la zilele peste 99), la mijloc.
     * Întoarce dreptunghiul cifrelor [x1, y1, x2, y2] (cât s-a schimbat în căsuță).
     *
     * @param callable(int): array $cifre setul de cifre pentru câte cifre are numărul
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private static function puneCasuta(GdImage $panza, GdImage $strat, array $a, callable $cifre, int $i, int $n): array
    {
        $c = $a['casute'][$i];
        $text = str_pad((string) $n, 2, '0', STR_PAD_LEFT);
        $numar = strlen($text);
        $set = $cifre($numar);
        $latime = $numar * $set['lat'] + ($numar - 1) * ($set['pas'] - $set['lat']);
        $x0 = $c['x'] + ($c['w'] - $latime) / 2 - $set['margine'];
        $y0 = (int) round($c['y'] + ($c['h'] - $set['inalt']) / 2 - $set['margine']);
        $x1 = (int) round($x0);
        $x2 = (int) round($x0 + ($numar - 1) * $set['pas']) + $set['w'];
        // Căsuța întreagă, din strat: șterge și cifrele de dinainte (trei cifre → două, la zilele care trec sub 100).
        $cx = (int) floor($c['x']);
        imagecopy($panza, $strat, $cx, (int) floor($c['y']), $cx, (int) floor($c['y']), (int) ceil($c['x'] + $c['w']) - $cx, (int) ceil($c['h']));
        foreach (str_split($text) as $j => $d) {
            imagecopy($panza, $set['cifre'][(int) $d], (int) round($x0 + $j * $set['pas']), $y0, 0, 0, $set['w'], $set['h']);
        }
        return [$x1, $y0, $x2, $y0 + $set['h']];
    }

    /** Un cadru: bucata ($x, $y, $w, $h) din pânză, cu paleta fixă (exact culorile ei, deci același tabel la toate cadrele). */
    private static function cadru(GdImage $panza, array $paleta, int $x, int $y, int $w, int $h): GdImage
    {
        $img = self::cuPaleta($w, $h, $paleta, false);
        imagecopy($img, $panza, 0, 0, $x, $y, $w, $h);
        return $img;
    }

    /** GIF-ul pentru setări, de la secunda `$acum`: 60 de cadre (sau până la 00), ori unul singur după sfârșit. */
    public static function gif(array $s, int $acum): string
    {
        $latime = (int) $s['latime'];
        $a = self::asezare($latime);
        $paleta = self::paleta($s);
        $gata = (int) $s['sfarsit'] <= $acum;
        $strat = self::strat($s, $a, $paleta, $gata);
        // Seturile de cifre, făcute doar când e nevoie de ele (cel mic doar pentru zilele peste 99).
        $seturi = [];
        $cifre = static function (int $numar) use (&$seturi, $s, $a, $paleta): array {
            $cheie = $numar > 2 ? 3 : 2;
            return $seturi[$cheie] ??= self::cifre($s, $a, $paleta, $cheie === 3 ? 0.74 : 1.0);
        };
        $panza = imagecreatetruecolor($latime, $a['h']);
        imagecopy($panza, $strat, 0, 0, 0, 0, $latime, $a['h']);
        $inainte = self::bucati((int) $s['sfarsit'] - $acum);
        $zone = [];
        foreach ($inainte as $i => $n) {
            $zone[$i] = self::puneCasuta($panza, $strat, $a, $cifre, $i, $n);
        }
        $gif = new GifAnimat($latime, $a['h']);
        $gif->adauga(self::cadru($panza, $paleta, 0, 0, $latime, $a['h']), 0, 0, 100);
        if ($gata) {
            return $gif->octeti();
        }
        for ($t = 1; $t < self::CADRE; $t++) {
            $ramas = (int) $s['sfarsit'] - ($acum + $t);
            $acumB = self::bucati($ramas);
            // Bucata care se schimbă: cifrele căsuțelor schimbate (cele vechi și cele noi, dacă s-a schimbat câte cifre sunt).
            $z = null;
            foreach ($acumB as $i => $n) {
                if ($n === $inainte[$i]) {
                    continue;
                }
                $nou = self::puneCasuta($panza, $strat, $a, $cifre, $i, $n);
                $vechi = $zone[$i];
                $zone[$i] = $nou;
                $z = $z === null ? [min($nou[0], $vechi[0]), min($nou[1], $vechi[1]), max($nou[2], $vechi[2]), max($nou[3], $vechi[3])]
                    : [min($z[0], $nou[0], $vechi[0]), min($z[1], $nou[1], $vechi[1]), max($z[2], $nou[2], $vechi[2]), max($z[3], $nou[3], $vechi[3])];
            }
            $inainte = $acumB;
            if ($z === null) {
                continue;
            }
            $gif->adauga(self::cadru($panza, $paleta, $z[0], $z[1], $z[2] - $z[0], $z[3] - $z[1]), $z[0], $z[1], 100);
            if ($ramas <= 0) {
                break;
            }
        }
        return $gif->octeti();
    }
}

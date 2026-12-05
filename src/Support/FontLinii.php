<?php

declare(strict_types=1);

namespace App\Support;

use GdImage;

/**
 * Un font desenat din linii (fără FreeType și fără un fișier de font pe găzduire): cifrele și literele mari, cu diacriticele
 * românești, ca trasee pe o grilă cu înălțimea literelor mari de 10 unități (y în jos, 0 = sus; semnele de deasupra au y
 * negativ, virgula de sub Ș / Ț trece de 10). Fiecare traseu se desenează cu o linie groasă cu capete și colțuri rotunde, deci
 * arată curat la orice mărime; netezirea o face cine desenează (desen mărit, apoi micșorat: NumaratoareEmail).
 *
 * Desenul e făcut aici, de la zero (punctele și arcele de mai jos), pentru numărătoarea din emailuri (blocul „Countdown”).
 * Literele mici se scriu cu cele mari; un semn necunoscut se sare.
 */
final class FontLinii
{
    /** @var array<string, array{trasee: list<list<array{0: float, 1: float}>>, min: float, max: float}>|null */
    private static ?array $glife = null;

    /** Cifrele au toate aceeași lățime (6 unități), ca numărătoarea să nu „joace” când se schimbă o cifră. */
    public const LATIME_CIFRA = 6.0;

    /**
     * Un arc de elipsă, ca listă de puncte: centrul, razele, unghiurile în grade (0 = dreapta, 90 = jos, ca pe ecran), în
     * ordinea dată (de la `$de` la `$pana`, crescător sau descrescător).
     *
     * @return list<array{0: float, 1: float}>
     */
    private static function arc(float $cx, float $cy, float $rx, float $ry, float $de, float $pana): array
    {
        $pasi = max(6, (int) ceil(abs($pana - $de) / 7.5));
        $puncte = [];
        for ($i = 0; $i <= $pasi; $i++) {
            $u = deg2rad($de + ($pana - $de) * $i / $pasi);
            $puncte[] = [$cx + $rx * cos($u), $cy + $ry * sin($u)];
        }
        return $puncte;
    }

    /** Un traseu din bucăți: puncte [x, y] și arce (liste de puncte), lipite în ordine. @return list<array{0: float, 1: float}> */
    private static function traseu(array ...$bucati): array
    {
        $puncte = [];
        foreach ($bucati as $b) {
            if (isset($b[0]) && is_array($b[0])) {
                array_push($puncte, ...$b);
            } else {
                $puncte[] = [(float) $b[0], (float) $b[1]];
            }
        }
        return $puncte;
    }

    /** @return array<string, list<list<array{0: float, 1: float}>>> */
    private static function definitii(): array
    {
        $a = [self::class, 'arc'];
        $t = [self::class, 'traseu'];
        $punct = static fn (float $x, float $y): array => [[$x, $y], [$x, $y]];
        $c = [
            // Cifrele (lățimea 6).
            '0' => [$a(3, 5, 3, 5, 0, 360)],
            '1' => [$t([1.0, 2.4], [3.6, 0], [3.6, 10])],
            '2' => [$t($a(3, 3, 3, 3, 196, 400), [0, 10], [6, 10])],
            '3' => [$t($a(3, 2.65, 2.85, 2.65, 206, 450), $a(3, 7.45, 3, 2.55, 270, 518))],
            '4' => [$t([4.7, 10], [4.7, 0], [0, 7], [6, 7])],
            '5' => [$t([5.6, 0], [1.0, 0], [0.6, 4.7], $a(3, 6.9, 3, 3.1, 228, 512))],
            '6' => [$t($a(3.6, 6.8, 3.6, 6.8, 292, 180), $a(3, 6.8, 3, 3.2, 180, 540))],
            '7' => [$t([0, 0], [6, 0], [2.2, 10])],
            '8' => [$a(3, 2.45, 2.6, 2.45, 90, 450), $a(3, 7.45, 3, 2.55, 270, 630)],
            '9' => [$t($a(3, 3.2, 3, 3.2, 0, 360), $a(2.4, 3.2, 3.6, 6.8, 0, 112))],
            // Literele mari.
            'A' => [$t([0, 10], [3, 0], [6, 10]), $t([1.05, 6.5], [4.95, 6.5])],
            'B' => [$t([0, 4.8], [3.2, 4.8], $a(3.2, 2.4, 2.2, 2.4, 90, -90), [0, 0], [0, 10], [3.4, 10], $a(3.4, 7.4, 2.4, 2.6, 90, -90), [3.2, 4.8])],
            'C' => [$a(3.2, 5, 3.2, 5, 318, 42)],
            'D' => [$t([0, 0], [2.4, 0], $a(2.4, 5, 3.6, 5, -90, 90), [0, 10], [0, 0])],
            'E' => [$t([5, 0], [0, 0], [0, 10], [5, 10]), $t([0, 5], [4.2, 5])],
            'F' => [$t([5, 0], [0, 0], [0, 10]), $t([0, 5], [4.2, 5])],
            'G' => [$t($a(3.3, 5, 3.3, 5, 318, 20), [6.4, 5.4], [3.8, 5.4])],
            'H' => [$t([0, 0], [0, 10]), $t([5.6, 0], [5.6, 10]), $t([0, 5], [5.6, 5])],
            'I' => [$t([0, 0], [0, 10])],
            'J' => [$t([4.4, 0], [4.4, 7.6], $a(2.2, 7.6, 2.2, 2.4, 0, 180))],
            'K' => [$t([0, 0], [0, 10]), $t([5.4, 0], [0, 6.4]), $t([2.0, 4.1], [5.6, 10])],
            'L' => [$t([0, 0], [0, 10], [4.6, 10])],
            'M' => [$t([0, 10], [0, 0], [3.5, 7.4], [7, 0], [7, 10])],
            'N' => [$t([0, 10], [0, 0], [5.6, 10], [5.6, 0])],
            'O' => [$a(3.5, 5, 3.5, 5, 0, 360)],
            'P' => [$t([0, 10], [0, 0], [2.6, 0], $a(2.6, 2.7, 2.6, 2.7, -90, 90), [0, 5.4])],
            'Q' => [$a(3.5, 5, 3.5, 5, 0, 360), $t([4.5, 7.6], [7.2, 10.6])],
            'R' => [$t([0, 10], [0, 0], [2.8, 0], $a(2.8, 2.7, 2.6, 2.7, -90, 90), [0, 5.4]), $t([2.6, 5.4], [5.4, 10])],
            'S' => [$t($a(2.7, 2.55, 2.6, 2.55, 335, 112), $a(2.7, 7.45, 2.7, 2.55, 290, 515))],
            'T' => [$t([0, 0], [6, 0]), $t([3, 0], [3, 10])],
            'U' => [$t([0, 0], [0, 7.2], $a(2.8, 7.2, 2.8, 2.8, 180, 0), [5.6, 0])],
            'V' => [$t([0, 0], [3, 10], [6, 0])],
            'W' => [$t([0, 0], [2.1, 10], [4.2, 2.2], [6.3, 10], [8.4, 0])],
            'X' => [$t([0, 0], [5.8, 10]), $t([5.8, 0], [0, 10])],
            'Y' => [$t([0, 0], [3, 5.2], [6, 0]), $t([3, 5.2], [3, 10])],
            'Z' => [$t([0, 0], [5.6, 0], [0, 10], [5.6, 10])],
            // Semnele.
            '-' => [$t([0, 6], [3.4, 6])],
            '.' => [$punct(0, 10)],
            ',' => [$t([0.7, 9.4], [0, 11.6])],
            '!' => [$t([0, 0], [0, 6.8]), $punct(0, 10)],
            '?' => [$t($a(2.3, 2.4, 2.3, 2.4, 192, 405), [2.3, 5.9], [2.3, 7])],
            ':' => [$punct(0, 3.6), $punct(0, 10)],
            '/' => [$t([4, 0], [0, 10])],
            "'" => [$t([0, 0], [0, 3])],
            '%' => [$a(1.3, 1.6, 1.3, 1.6, 0, 360), $t([5.2, 0], [0.6, 10]), $a(4.6, 8.4, 1.3, 1.6, 0, 360)],
        ];
        $c['?'][] = $punct(2.3, 10);
        // Diacriticele: semnul peste (sau sub) litera de bază.
        $caciula = static fn (float $x): array => $t([$x - 1.5, -1.3], [$x, -2.9], [$x + 1.5, -1.3]);
        $virgula = static fn (float $x): array => $t([$x + 0.4, 11.9], [$x - 0.3, 13.8]);
        $c['Ă'] = array_merge($c['A'], [$a(3, -2.9, 1.5, 1.3, 180, 0)]);
        $c['Â'] = array_merge($c['A'], [$caciula(3)]);
        $c['Î'] = array_merge($c['I'], [$caciula(0)]);
        $c['Ș'] = array_merge($c['S'], [$virgula(2.6)]);
        $c['Ț'] = array_merge($c['T'], [$virgula(3)]);
        return $c;
    }

    /** @return array<string, array{trasee: list<list<array{0: float, 1: float}>>, min: float, max: float}> */
    private static function glife(): array
    {
        if (self::$glife !== null) {
            return self::$glife;
        }
        $glife = [];
        foreach (self::definitii() as $semn => $trasee) {
            $xs = [];
            foreach ($trasee as $tr) {
                foreach ($tr as $p) {
                    $xs[] = $p[0];
                }
            }
            $glife[(string) $semn] = ['trasee' => $trasee, 'min' => min($xs), 'max' => max($xs)];
        }
        return self::$glife = $glife;
    }

    /**
     * Textul cu semnele pe care fontul le are: literele mari (și ș / ț cu sedilă scrise ca cele cu virgulă), spațiile
     * strânse, restul scos.
     */
    public static function curata(string $text): string
    {
        $text = mb_strtoupper(strtr($text, ['ş' => 'ș', 'ţ' => 'ț', 'Ş' => 'Ș', 'Ţ' => 'Ț']), 'UTF-8');
        $glife = self::glife();
        $rez = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $semn) {
            if ($semn === ' ' || isset($glife[$semn])) {
                $rez .= $semn;
            }
        }
        return trim((string) preg_replace('/ {2,}/', ' ', $rez));
    }

    /** Cifra, la lățimea fixă a cifrelor (se centrează în LATIME_CIFRA). */
    private static function avans(string $semn, bool $cifre): float
    {
        if ($semn === ' ') {
            return 3.4;
        }
        $g = self::glife()[$semn] ?? null;
        if ($g === null) {
            return 0.0;
        }
        return $cifre && ctype_digit($semn) ? self::LATIME_CIFRA : $g['max'] - $g['min'];
    }

    /**
     * Lățimea textului în pixeli, la înălțimea literelor mari `$inaltime`, cu `$spatiu` unități între semne și grosimea
     * liniei (capetele rotunde ies cu jumătate de grosime în fiecare parte).
     */
    public static function latime(string $text, float $inaltime, float $grosime, float $spatiu = 2.2): float
    {
        $semne = mb_str_split(self::curata($text), 1, 'UTF-8');
        if ($semne === []) {
            return 0.0;
        }
        $u = 0.0;
        foreach ($semne as $i => $semn) {
            $u += self::avans($semn, true) + ($i > 0 ? $spatiu : 0.0);
        }
        return $u * $inaltime / 10 + $grosime;
    }

    /**
     * Desenează textul: colțul din stânga sus al literelor mari în ($x, $y) (fără jumătatea de grosime: o adaugă desenul),
     * literele mari înalte de `$inaltime` pixeli, linia groasă de `$grosime` pixeli, în culoarea dată a imaginii.
     */
    public static function scrie(GdImage $img, string $text, float $x, float $y, float $inaltime, float $grosime, int $culoare, float $spatiu = 2.2): void
    {
        $s = $inaltime / 10;
        $x += $grosime / 2;
        $y += $grosime / 2;
        $glife = self::glife();
        $primul = true;
        foreach (mb_str_split(self::curata($text), 1, 'UTF-8') as $semn) {
            if (!$primul) {
                $x += $spatiu * $s;
            }
            $primul = false;
            if ($semn === ' ') {
                $x += self::avans(' ', true) * $s;
                continue;
            }
            $g = $glife[$semn];
            $avans = self::avans($semn, true);
            // O cifră stă la mijlocul lățimii fixe; o literă începe la marginea ei din stânga.
            $dx = ctype_digit($semn) ? ($avans - ($g['max'] - $g['min'])) / 2 - $g['min'] : -$g['min'];
            foreach ($g['trasee'] as $tr) {
                $puncte = [];
                foreach ($tr as $p) {
                    $puncte[] = [$x + ($p[0] + $dx) * $s, $y + $p[1] * $s];
                }
                self::linie($img, $puncte, $grosime, $culoare);
            }
            $x += $avans * $s;
        }
    }

    /** O linie frântă groasă, cu capete și colțuri rotunde (un dreptunghi pe fiecare bucată și un cerc în fiecare punct). */
    public static function linie(GdImage $img, array $puncte, float $grosime, int $culoare): void
    {
        $r = $grosime / 2;
        $n = count($puncte);
        for ($i = 0; $i < $n; $i++) {
            [$x, $y] = $puncte[$i];
            imagefilledellipse($img, (int) round($x), (int) round($y), (int) round($grosime), (int) round($grosime), $culoare);
            if ($i + 1 >= $n) {
                continue;
            }
            [$x2, $y2] = $puncte[$i + 1];
            $dx = $x2 - $x;
            $dy = $y2 - $y;
            $l = sqrt($dx * $dx + $dy * $dy);
            if ($l < 0.01) {
                continue;
            }
            $nx = -$dy / $l * $r;
            $ny = $dx / $l * $r;
            imagefilledpolygon($img, [
                (int) round($x + $nx), (int) round($y + $ny), (int) round($x2 + $nx), (int) round($y2 + $ny),
                (int) round($x2 - $nx), (int) round($y2 - $ny), (int) round($x - $nx), (int) round($y - $ny),
            ], $culoare);
        }
    }
}

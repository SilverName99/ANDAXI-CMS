<?php

declare(strict_types=1);

namespace App\Support;

use GdImage;
use RuntimeException;

/**
 * Un GIF animat (GIF89a) din cadre GD. GD scrie doar GIF-uri cu un singur cadru, deci fiecare cadru trece prin imagegif() și
 * de acolo se iau tabelul culorilor și datele LZW ale imaginii; aici se pun cap la cap: antetul cu mărimea întregii imagini,
 * tabelul global de culori (al primului cadru; un cadru cu alt tabel își are tabelul lui), opțional extensia NETSCAPE2.0 a
 * repetării, apoi, pentru fiecare cadru, extensia de control (cât stă cadrul, „nu șterge” cadrul de dedesubt) și imaginea cu
 * poziția ei. Un cadru poate fi doar o bucată din imagine (doar ce s-a schimbat), pusă peste cele de dinainte.
 *
 * Scris aici, de la zero, după specificația GIF89a (fără cod copiat). Folosit de numărătoarea din emailuri (NumaratoareEmail).
 */
final class GifAnimat
{
    /** @var list<array{x: int, y: int, w: int, h: int, culori: string, biti: int, date: string, durata: int}> */
    private array $cadre = [];

    /**
     * @param int $latime lățimea întregii imagini
     * @param int $inaltime înălțimea întregii imagini
     * @param int|null $repetari null = se joacă o singură dată (fără extensia NETSCAPE2.0); 0 = la nesfârșit; n = de n ori în plus
     */
    public function __construct(private int $latime, private int $inaltime, private ?int $repetari = null)
    {
        if ($latime < 1 || $inaltime < 1 || $latime > 65535 || $inaltime > 65535) {
            throw new RuntimeException('GifAnimat: mărime greșită.');
        }
    }

    /**
     * Un cadru: o imagine GD cu paletă (imagecreate), pusă la ($x, $y) în imaginea întreagă, care stă `$durata` sutimi de
     * secundă.
     */
    public function adauga(GdImage $img, int $x = 0, int $y = 0, int $durata = 100): void
    {
        ob_start();
        imagegif($img);
        $gif = (string) ob_get_clean();
        $parti = self::citeste($gif);
        $w = imagesx($img);
        $h = imagesy($img);
        if ($x < 0 || $y < 0 || $x + $w > $this->latime || $y + $h > $this->inaltime) {
            throw new RuntimeException('GifAnimat: cadrul iese din imagine.');
        }
        $this->cadre[] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'culori' => $parti['culori'], 'biti' => $parti['biti'],
            'date' => $parti['date'], 'durata' => max(0, min(65535, $durata))];
    }

    public function numarCadre(): int
    {
        return count($this->cadre);
    }

    /** GIF-ul întreg. */
    public function octeti(): string
    {
        if ($this->cadre === []) {
            throw new RuntimeException('GifAnimat: niciun cadru.');
        }
        $primul = $this->cadre[0];
        $global = $primul['culori'];
        $bitiGlobal = $primul['biti'];
        $gif = 'GIF89a' . pack('vv', $this->latime, $this->inaltime)
            . chr(0x80 | (($bitiGlobal - 1) << 4) | ($bitiGlobal - 1)) . "\x00\x00" . $global;
        if ($this->repetari !== null) {
            $gif .= "\x21\xFF\x0BNETSCAPE2.0\x03\x01" . pack('v', max(0, min(65535, $this->repetari))) . "\x00";
        }
        foreach ($this->cadre as $c) {
            // Extensia de control: dispunerea 1 („nu șterge”: cadrul următor se pune peste), fără culoare transparentă.
            $gif .= "\x21\xF9\x04" . chr(1 << 2) . pack('v', $c['durata']) . "\x00\x00";
            $local = $c['culori'] !== $global;
            $gif .= "\x2C" . pack('vvvv', $c['x'], $c['y'], $c['w'], $c['h'])
                . chr($local ? 0x80 | ($c['biti'] - 1) : 0) . ($local ? $c['culori'] : '') . $c['date'];
        }
        return $gif . "\x3B";
    }

    /**
     * Din GIF-ul unui singur cadru scris de GD: tabelul culorilor (global sau local), câți biți are și datele imaginii (mărimea
     * minimă a codului LZW și blocurile, cu terminatorul).
     *
     * @return array{culori: string, biti: int, date: string}
     */
    public static function citeste(string $gif): array
    {
        if (strlen($gif) < 13 || !in_array(substr($gif, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            throw new RuntimeException('GifAnimat: nu e un GIF.');
        }
        $impachetat = ord($gif[10]);
        $poz = 13;
        $culori = '';
        $biti = 0;
        if ($impachetat & 0x80) {
            $biti = ($impachetat & 0x07) + 1;
            $culori = substr($gif, $poz, 3 << $biti);
            $poz += 3 << $biti;
        }
        $n = strlen($gif);
        while ($poz < $n) {
            $bloc = ord($gif[$poz]);
            if ($bloc === 0x21) {
                // O extensie (de control, comentariu…): eticheta, apoi blocurile ei până la 0.
                $poz += 2;
                $poz = self::pesteBlocuri($gif, $poz);
                continue;
            }
            if ($bloc === 0x2C) {
                $imp = ord($gif[$poz + 9]);
                $poz += 10;
                if ($imp & 0x80) {
                    $biti = ($imp & 0x07) + 1;
                    $culori = substr($gif, $poz, 3 << $biti);
                    $poz += 3 << $biti;
                }
                if ($imp & 0x40) {
                    throw new RuntimeException('GifAnimat: cadru întrețesut.');
                }
                $inceput = $poz;
                $poz = self::pesteBlocuri($gif, $poz + 1);
                if ($culori === '') {
                    throw new RuntimeException('GifAnimat: cadru fără culori.');
                }
                return ['culori' => $culori, 'biti' => $biti, 'date' => substr($gif, $inceput, $poz - $inceput)];
            }
            break;
        }
        throw new RuntimeException('GifAnimat: GIF fără imagine.');
    }

    /** Poziția de după un șir de blocuri (fiecare: lungimea, apoi octeții), cu terminatorul 0. */
    private static function pesteBlocuri(string $gif, int $poz): int
    {
        $n = strlen($gif);
        while ($poz < $n) {
            $lung = ord($gif[$poz]);
            $poz += 1 + $lung;
            if ($lung === 0) {
                return $poz;
            }
        }
        throw new RuntimeException('GifAnimat: blocuri neterminate.');
    }

    /**
     * Câte cadre are un GIF (câte extensii de control urmate de o imagine), pentru teste și verificări: numără descriptorii de
     * imagine mergând bloc cu bloc (nu caută octeți la întâmplare).
     *
     * @return array{cadre: int, controale: int, latime: int, inaltime: int, netscape: bool}
     */
    public static function descrie(string $gif): array
    {
        if (strlen($gif) < 13 || !in_array(substr($gif, 0, 6), ['GIF87a', 'GIF89a'], true) || substr($gif, -1) !== "\x3B") {
            throw new RuntimeException('GifAnimat: nu e un GIF întreg.');
        }
        $rez = ['cadre' => 0, 'controale' => 0, 'latime' => unpack('v', substr($gif, 6, 2))[1], 'inaltime' => unpack('v', substr($gif, 8, 2))[1],
            'netscape' => false];
        $imp = ord($gif[10]);
        $poz = 13 + (($imp & 0x80) ? 3 << (($imp & 0x07) + 1) : 0);
        $n = strlen($gif);
        while ($poz < $n) {
            $bloc = ord($gif[$poz]);
            if ($bloc === 0x3B) {
                return $rez;
            }
            if ($bloc === 0x21) {
                $eticheta = ord($gif[$poz + 1]);
                if ($eticheta === 0xF9) {
                    $rez['controale']++;
                }
                if ($eticheta === 0xFF && substr($gif, $poz + 3, 11) === 'NETSCAPE2.0') {
                    $rez['netscape'] = true;
                }
                $poz = self::pesteBlocuri($gif, $poz + 2);
                continue;
            }
            if ($bloc === 0x2C) {
                $rez['cadre']++;
                $i = ord($gif[$poz + 9]);
                $poz += 10 + (($i & 0x80) ? 3 << (($i & 0x07) + 1) : 0);
                $poz = self::pesteBlocuri($gif, $poz + 1);
                continue;
            }
            throw new RuntimeException('GifAnimat: bloc necunoscut.');
        }
        throw new RuntimeException('GifAnimat: fără sfârșit.');
    }
}

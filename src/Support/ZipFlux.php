<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * O arhivă ZIP scrisă din mers („Descarcă selecția (ZIP)” din Conținut → bunny.net; docs/PLUGINURI.md, „Fișiere în cloud”):
 * fiecare fișier trece în bucăți de 1 MB, deci memoria nu crește cu mărimea arhivei, iar browserul primește primii octeți înainte
 * să fie gata ultimul fișier. Fără bibliotecă: formatul e cel din APPNOTE (PKWARE), cât trebuie aici.
 *
 *  - fiecare intrare: antetul local cu bitul 3 (CRC-ul și mărimile vin după date, în „data descriptor”, fiindcă nu se știu
 *    dinainte) și bitul 11 (numele în UTF-8); datele comprimate cu deflate (zlib, „raw”), sau stocate dacă zlib lipsește;
 *  - la final, directorul central și sfârșitul lui (de unde citesc arhiva Windows Explorer, macOS și `unzip`).
 *
 * Fără ZIP64: cine o folosește ține arhiva sub 4 GB și sub 65 535 de intrări (garda din FisiereCloudController e mult mai
 * jos), altfel `adauga` refuză. Scrierea trece prin `$iesire` (în pagină: `echo` + `flush`), iar numărarea octeților o face
 * clasa, pentru deplasările din directorul central.
 */
final class ZipFlux
{
    private const LIMITA = 0xFFFFFFFF;
    private const BUCATA = 1048576;

    /** @var callable(string): void */
    private $iesire;

    private int $scrisi = 0;

    /** @var list<string> */
    private array $central = [];

    private bool $inchis = false;

    /** @param callable(string): void $iesire */
    public function __construct(callable $iesire)
    {
        $this->iesire = $iesire;
    }

    /** Un folder gol (numele cu „/” la final). */
    public function adaugaFolder(string $nume, int $moment = 0): void
    {
        $nume = rtrim(self::numeCurat($nume), '/') . '/';
        if ($nume === '/') {
            return;
        }
        [$ora, $data] = self::momentDos($moment);
        $offset = $this->scrisi;
        $this->scrie(pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $ora, $data, 0, 0, 0, strlen($nume), 0) . $nume);
        $this->central[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $ora, $data, 0, 0, 0, strlen($nume), 0, 0, 0, 0,
            0x10, $offset) . $nume;
    }

    /**
     * Un fișier citit din `$sursa` (un fișier de pe disc), în bucăți.
     */
    public function adaugaFisier(string $nume, string $sursa, int $moment = 0): void
    {
        $nume = self::numeCurat($nume);
        if ($nume === '' || str_ends_with($nume, '/')) {
            throw new RuntimeException('Numele intrării din arhivă lipsește.');
        }
        $citire = @fopen($sursa, 'rb');
        if ($citire === false) {
            throw new RuntimeException('Nu pot citi fișierul pentru arhivă.');
        }
        if (count($this->central) >= 65535) {
            fclose($citire);
            throw new RuntimeException('Prea multe fișiere pentru o arhivă ZIP fără ZIP64.');
        }

        $deflate = function_exists('deflate_init') ? deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]) : false;
        $metoda = $deflate !== false ? 8 : 0;
        [$ora, $data] = self::momentDos($moment);
        $offset = $this->scrisi;
        // Bitul 3: CRC și mărimile vin după date; bitul 11: nume UTF-8.
        $this->scrie(pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0808, $metoda, $ora, $data, 0, 0, 0, strlen($nume), 0) . $nume);

        $crc = hash_init('crc32b');
        $necomprimat = 0;
        $comprimat = 0;
        try {
            while (!feof($citire)) {
                $bucata = fread($citire, self::BUCATA);
                if ($bucata === false) {
                    throw new RuntimeException('Citirea fișierului pentru arhivă s-a oprit.');
                }
                if ($bucata === '') {
                    continue;
                }
                hash_update($crc, $bucata);
                $necomprimat += strlen($bucata);
                $iesit = $deflate !== false ? (string) deflate_add($deflate, $bucata, ZLIB_NO_FLUSH) : $bucata;
                if ($iesit !== '') {
                    $comprimat += strlen($iesit);
                    $this->scrie($iesit);
                }
            }
            if ($deflate !== false) {
                $iesit = (string) deflate_add($deflate, '', ZLIB_FINISH);
                $comprimat += strlen($iesit);
                $this->scrie($iesit);
            }
        } finally {
            fclose($citire);
        }
        if ($necomprimat > self::LIMITA || $comprimat > self::LIMITA || $this->scrisi > self::LIMITA) {
            throw new RuntimeException('Arhiva a trecut de 4 GB (fără ZIP64).');
        }

        $sumaCrc = (int) (unpack('N', hash_final($crc, true))[1] ?? 0);
        $this->scrie(pack('VVVV', 0x08074b50, $sumaCrc, $comprimat, $necomprimat));
        $this->central[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0808, $metoda, $ora, $data, $sumaCrc, $comprimat, $necomprimat,
            strlen($nume), 0, 0, 0, 0, 0, $offset) . $nume;
    }

    /** Un fișier mic scris din cod (de exemplu lista fișierelor care n-au putut intra). */
    public function adaugaText(string $nume, string $continut): void
    {
        $temporar = BunnyStorage::fisierTemporar('zip-');
        try {
            file_put_contents($temporar, $continut);
            $this->adaugaFisier($nume, $temporar, time());
        } finally {
            @unlink($temporar);
        }
    }

    /** Directorul central și sfârșitul lui. După el nu se mai adaugă nimic. */
    public function inchide(): void
    {
        if ($this->inchis) {
            return;
        }
        $this->inchis = true;
        $inceput = $this->scrisi;
        foreach ($this->central as $intrare) {
            $this->scrie($intrare);
        }
        $marime = $this->scrisi - $inceput;
        $numar = count($this->central);
        $this->scrie(pack('VvvvvVVv', 0x06054b50, 0, 0, $numar, $numar, $marime, $inceput, 0));
    }

    public function octetiScrisi(): int
    {
        return $this->scrisi;
    }

    private function scrie(string $octeti): void
    {
        if ($octeti === '') {
            return;
        }
        $this->scrisi += strlen($octeti);
        ($this->iesire)($octeti);
    }

    /** Fără „..”, „\”, „/” la început și segmente goale: arhiva nu poate scrie în afara folderului în care e dezarhivată. */
    private static function numeCurat(string $nume): string
    {
        $folder = str_ends_with($nume, '/');
        $segmente = [];
        foreach (explode('/', str_replace('\\', '/', $nume)) as $segment) {
            $segment = trim($segment);
            if ($segment === '' || $segment === '.' || $segment === '..') {
                continue;
            }
            $segmente[] = $segment;
        }

        return implode('/', $segmente) . ($folder && $segmente !== [] ? '/' : '');
    }

    /** @return array{0: int, 1: int} ora și data în formatul MS-DOS (ora locală a serverului; 1980 cel mai devreme). */
    private static function momentDos(int $moment): array
    {
        $moment = $moment > 0 ? $moment : time();
        $parti = getdate($moment);
        $an = max(1980, (int) $parti['year']);

        return [
            ((int) $parti['hours'] << 11) | ((int) $parti['minutes'] << 5) | intdiv((int) $parti['seconds'], 2),
            (($an - 1980) << 9) | ((int) $parti['mon'] << 5) | (int) $parti['mday'],
        ];
    }
}

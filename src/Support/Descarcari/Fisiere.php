<?php

declare(strict_types=1);

namespace App\Support\Descarcari;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Fișierele de descărcat ale unui produs (`produse_fisiere`; pluginul `descarcari`): încărcate în panou, în dosarul privat al
 * site-ului (`storage/descarcari/<32 hex>/<numele fișierului>`; `fisier` = calea din dosar), sau o adresă (`cale`, un fișier găzduit
 * altundeva: descărcarea trimite acolo). Fiecare fișier are cheia lui (`wc_download_id`: un uuid; la cele importate, cheia din
 * WooCommerce), aceeași în permisiuni, deci un fișier înlocuit păstrează accesul clienților care l-au cumpărat.
 */
final class Fisiere
{
    /** Extensiile executabile, refuzate și înăuntrul numelui (`x.php.pdf`), ca la import (ImportWordPress\Media). */
    private const EXECUTABILE = '/\.(php[0-9]?|phtml|phar|pht|phps|pl|py|cgi|sh|asp|aspx|jsp|shtml|htaccess|html?|svgz?|js|exe|bat|cmd|com|msi|jar)(\.|$)/i';

    /** @return list<array<string, mixed>> */
    public static function aleProdusului(PDO $db, int $produs): array
    {
        $q = $db->prepare('SELECT * FROM produse_fisiere WHERE product_id = ? ORDER BY ordine, id');
        $q->execute([$produs]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function dupaId(PDO $db, int $id): ?array
    {
        $q = $db->prepare('SELECT * FROM produse_fisiere WHERE id = ?');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    public static function dupaCheie(PDO $db, int $produs, string $cheie): ?array
    {
        $q = $db->prepare('SELECT * FROM produse_fisiere WHERE product_id = ? AND wc_download_id = ?');
        $q->execute([$produs, $cheie]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /**
     * Câte fișiere are fiecare produs dintre cele date (produsele fără fișiere lipsesc).
     *
     * @param list<int> $produse
     * @return array<int, int>
     */
    public static function numarate(PDO $db, array $produse): array
    {
        $produse = array_values(array_unique(array_filter(array_map('intval', $produse), static fn (int $id): bool => $id > 0)));
        if ($produse === []) {
            return [];
        }
        $q = $db->prepare('SELECT product_id, COUNT(*) FROM produse_fisiere WHERE product_id IN (' . implode(',', array_fill(0, count($produse), '?'))
            . ') GROUP BY product_id');
        $q->execute($produse);
        $rez = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$id, $n]) {
            $rez[(int) $id] = (int) $n;
        }
        return $rez;
    }

    /**
     * Calea fișierului privat pe disc, sau null: fără fișier privat (o adresă), cu o cale care iese din dosar, sau care lipsește.
     *
     * @param array<string, mixed> $f
     */
    public static function cale(array $f): ?string
    {
        $rel = (string) ($f['fisier'] ?? '');
        if ($rel === '' || preg_match('#^[a-f0-9]{32}/[^/\\\\]{1,200}$#D', $rel) !== 1) {
            return null;
        }
        $cale = Descarcari::dosar() . '/' . $rel;
        return is_file($cale) && !is_link($cale) ? $cale : null;
    }

    /**
     * Adresa spre care trimite un fișier fără fișier privat (http/https; o cale a site-ului devine absolută), sau null.
     *
     * @param array<string, mixed> $f
     */
    public static function adresa(array $f): ?string
    {
        if ((string) ($f['fisier'] ?? '') !== '') {
            return null;
        }
        $cale = trim((string) ($f['cale'] ?? ''));
        if (preg_match('#^https?://[^\s<>"\\\\]+$#iD', $cale) === 1) {
            return $cale;
        }
        if (preg_match('#^/[^/\s<>"\\\\][^\s<>"\\\\]*$#D', $cale) === 1) {
            return rtrim(\App\Support\AppUrl::base(), '/') . $cale;
        }
        return null;
    }

    /** Numele de pe disc al unui fișier încărcat: litere, cifre, `.-_`, fără puncte la capete; cel mult 120 de caractere. */
    public static function numeSigur(string $nume): string
    {
        $nume = basename(str_replace('\\', '/', $nume));
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nume);
        $nume = is_string($t) && $t !== '' ? $t : $nume;
        $nume = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $nume);
        $nume = trim((string) preg_replace('/-{2,}/', '-', $nume), '.-');
        if (mb_strlen($nume) > 120) {
            $ext = Descarcari::extensie($nume);
            $nume = substr($nume, 0, 110 - strlen($ext)) . ($ext !== '' ? '.' . $ext : '');
        }
        return $nume !== '' ? $nume : 'fisier';
    }

    /**
     * Verifică un fișier încărcat (`$_FILES[...]`): încărcat fără eroare, nevid, cu o extensie din listă și fără una executabilă în nume.
     *
     * @param array<string, mixed> $f
     * @return array{tmp: string, nume: string, marime: int}
     */
    public static function verificaIncarcarea(array $f, bool $doarIncarcat = true): array
    {
        $eroare = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($eroare === UPLOAD_ERR_INI_SIZE || $eroare === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException('Fișierul e mai mare decât primește serverul (cel mult ' . self::limitaServer() . ').');
        }
        if ($eroare === UPLOAD_ERR_NO_FILE) {
            throw new RuntimeException('Alege un fișier.');
        }
        if ($eroare !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Fișierul nu s-a încărcat întreg. Încearcă din nou.');
        }
        $tmp = (string) ($f['tmp_name'] ?? '');
        if ($tmp === '' || ($doarIncarcat && !is_uploaded_file($tmp)) || !is_file($tmp)) {
            throw new RuntimeException('Fișierul nu s-a încărcat. Încearcă din nou.');
        }
        $nume = self::numeSigur((string) ($f['name'] ?? ''));
        $ext = Descarcari::extensie($nume);
        if (!isset(Descarcari::TIPURI[$ext]) || preg_match(self::EXECUTABILE, $nume) === 1) {
            throw new RuntimeException('Tipul fișierului nu e primit (' . ($ext !== '' ? '.' . $ext : 'fără extensie') . '). Se primesc: '
                . implode(', ', array_keys(Descarcari::TIPURI)) . '.');
        }
        $marime = (int) @filesize($tmp);
        if ($marime <= 0) {
            throw new RuntimeException('Fișierul e gol.');
        }
        return ['tmp' => $tmp, 'nume' => $nume, 'marime' => $marime];
    }

    /** Cât primește serverul la o încărcare (cea mai mică dintre `upload_max_filesize` și `post_max_size`), de arătat în panou. */
    public static function limitaServer(): string
    {
        $octeti = static function (string $v): int {
            $v = trim($v);
            $n = (int) $v;
            return match (strtolower(substr($v, -1))) {
                'g' => $n * 1024 * 1024 * 1024,
                'm' => $n * 1024 * 1024,
                'k' => $n * 1024,
                default => $n,
            };
        };
        $limite = array_filter([$octeti((string) ini_get('upload_max_filesize')), $octeti((string) ini_get('post_max_size'))], static fn (int $n): bool => $n > 0);
        return $limite === [] ? 'cât permite serverul' : self::marime(min($limite));
    }

    public static function marime(int $octeti): string
    {
        if ($octeti >= 1024 * 1024 * 1024) {
            return number_format($octeti / (1024 * 1024 * 1024), 1, ',', '.') . ' GB';
        }
        if ($octeti >= 1024 * 1024) {
            return number_format($octeti / (1024 * 1024), 1, ',', '.') . ' MB';
        }
        return number_format(max(1, (int) ceil($octeti / 1024)), 0, ',', '.') . ' KB';
    }

    /**
     * Mută un fișier (încărcat sau adus de import) în dosarul privat. Întoarce calea din dosar (`<32 hex>/<nume>`).
     *
     * @param bool $copiaza true: copiază sursa (importul, care nu atinge WordPress); false: o mută (o încărcare din panou)
     */
    public static function puneInDosar(string $sursa, string $nume, bool $copiaza): string
    {
        $dosar = Descarcari::dosar();
        if (!is_dir($dosar) || !is_writable($dosar)) {
            throw new RuntimeException('Dosarul privat al fișierelor (storage/descarcari) nu se poate scrie pe server.');
        }
        $sub = bin2hex(random_bytes(16));
        if (!@mkdir($dosar . '/' . $sub, 0770)) {
            throw new RuntimeException('Dosarul fișierului nu s-a putut face pe server.');
        }
        $rel = $sub . '/' . self::numeSigur($nume);
        $tinta = $dosar . '/' . $rel;
        $ok = $copiaza ? @copy($sursa, $tinta) : (is_uploaded_file($sursa) ? @move_uploaded_file($sursa, $tinta) : @rename($sursa, $tinta));
        if (!$ok) {
            @rmdir($dosar . '/' . $sub);
            throw new RuntimeException('Fișierul nu s-a putut salva pe server.');
        }
        @chmod($tinta, 0640);
        return $rel;
    }

    /** Șterge un fișier privat (și dosarul lui), dacă niciun rând nu-l mai folosește. */
    public static function stergeDeLaDisc(PDO $db, string $rel): void
    {
        if (preg_match('#^([a-f0-9]{32})/[^/\\\\]{1,200}$#D', $rel, $m) !== 1) {
            return;
        }
        $q = $db->prepare('SELECT COUNT(*) FROM produse_fisiere WHERE fisier = ?');
        $q->execute([$rel]);
        if ((int) $q->fetchColumn() > 0) {
            return;
        }
        $dosar = Descarcari::dosar();
        @unlink($dosar . '/' . $rel);
        @rmdir($dosar . '/' . $m[1]);
    }

    /**
     * Un fișier nou al produsului, din `$_FILES`. Cu `$pentruCumparatori`, clienții care au cumpărat deja produsul îl primesc și ei
     * (ca WooCommerce, care dă fișierele noi și comenzilor vechi).
     *
     * @param array<string, mixed> $upload
     * @return array<string, mixed> rândul nou
     */
    public static function incarca(PDO $db, int $produs, array $upload, string $nume, bool $pentruCumparatori): array
    {
        $v = self::verificaIncarcarea($upload);
        $rel = self::puneInDosar($v['tmp'], $v['nume'], false);
        try {
            return self::adauga($db, $produs, ['nume' => trim($nume) !== '' ? $nume : $v['nume'], 'cale' => '', 'fisier' => $rel, 'marime' => $v['marime']],
                $pentruCumparatori);
        } catch (Throwable $e) {
            self::stergeDeLaDisc($db, $rel);
            throw $e;
        }
    }

    /**
     * Un fișier găzduit altundeva (o adresă https), spre care trimite descărcarea.
     *
     * @return array<string, mixed>
     */
    public static function adaugaAdresa(PDO $db, int $produs, string $adresa, string $nume, bool $pentruCumparatori): array
    {
        $adresa = trim($adresa);
        if (preg_match('#^https://[^\s<>"\\\\]{3,990}$#iD', $adresa) !== 1 || filter_var($adresa, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Adresa trebuie să înceapă cu https:// și să fie întreagă.');
        }
        $implicit = basename((string) parse_url($adresa, PHP_URL_PATH));
        return self::adauga($db, $produs, ['nume' => trim($nume) !== '' ? $nume : ($implicit !== '' ? $implicit : 'Fișier'), 'cale' => $adresa,
            'fisier' => null, 'marime' => null], $pentruCumparatori);
    }

    /**
     * @param array{nume: string, cale: string, fisier: ?string, marime: ?int} $f
     * @return array<string, mixed>
     */
    private static function adauga(PDO $db, int $produs, array $f, bool $pentruCumparatori): array
    {
        $q = $db->prepare('SELECT id FROM products WHERE id = ?');
        $q->execute([$produs]);
        if ($q->fetchColumn() === false) {
            throw new RuntimeException('Produsul nu mai există.');
        }
        $q = $db->prepare('SELECT COALESCE(MAX(ordine), -1) + 1 FROM produse_fisiere WHERE product_id = ?');
        $q->execute([$produs]);
        $ordine = (int) $q->fetchColumn();
        $cheie = self::uuid();
        $db->prepare('INSERT INTO produse_fisiere (product_id, wc_download_id, nume, cale, ordine, created_at, fisier, marime) VALUES (?, ?, ?, ?, ?, NOW(), ?, ?)')
            ->execute([$produs, $cheie, mb_substr(trim($f['nume']), 0, 255), $f['cale'], $ordine, $f['fisier'], $f['marime']]);
        $rand = self::dupaId($db, (int) $db->lastInsertId());
        if ($rand === null) {
            throw new RuntimeException('Fișierul nu s-a salvat.');
        }
        if ($pentruCumparatori) {
            Permisiuni::acordaFisierul($db, $rand);
        }
        return $rand;
    }

    /**
     * Înlocuiește fișierul (privat sau adresa) cu unul încărcat, păstrând cheia: clienții cu acces îl primesc pe cel nou.
     *
     * @param array<string, mixed> $upload
     */
    public static function inlocuieste(PDO $db, int $id, array $upload): void
    {
        $f = self::dupaId($db, $id);
        if ($f === null) {
            throw new RuntimeException('Fișierul nu mai există.');
        }
        $v = self::verificaIncarcarea($upload);
        $rel = self::puneInDosar($v['tmp'], $v['nume'], false);
        $db->prepare('UPDATE produse_fisiere SET fisier = ?, marime = ?, cale = ? WHERE id = ?')->execute([$rel, $v['marime'], '', $id]);
        if ((string) ($f['fisier'] ?? '') !== '') {
            self::stergeDeLaDisc($db, (string) $f['fisier']);
        }
    }

    public static function redenumeste(PDO $db, int $id, string $nume): void
    {
        $nume = trim($nume);
        if ($nume === '') {
            throw new RuntimeException('Numele fișierului nu poate fi gol.');
        }
        $db->prepare('UPDATE produse_fisiere SET nume = ? WHERE id = ?')->execute([mb_substr($nume, 0, 255), $id]);
    }

    /** Scoate fișierul de la produs (și de pe disc). Accesul dat pentru el rămâne în comenzi, dar descărcarea răspunde „nu mai există”. */
    public static function sterge(PDO $db, int $id): void
    {
        $f = self::dupaId($db, $id);
        if ($f === null) {
            return;
        }
        $db->prepare('DELETE FROM produse_fisiere WHERE id = ?')->execute([$id]);
        if ((string) ($f['fisier'] ?? '') !== '') {
            self::stergeDeLaDisc($db, (string) $f['fisier']);
        }
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}

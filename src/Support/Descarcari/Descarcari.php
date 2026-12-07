<?php

declare(strict_types=1);

namespace App\Support\Descarcari;

use App\Support\Paths;
use App\Support\Plugins;
use App\Support\Settings;
use PDO;
use Throwable;

/**
 * Pluginul „Descărcări” (docs/PLUGINURI.md, „Descărcări”; pista I a mutării unui site WooCommerce, docs/MAGAZIN-WC.md): fișierele
 * produselor, date clientului după plată, cu limite și expirare, în orice magazin al CMS-ului (magazinul obișnuit și cel al unui
 * site mutat de pe WooCommerce). Aici: dacă pluginul merge pe site, setările lui, tipurile de fișiere primite și dosarul privat.
 *
 *  - Fișierele (`Fisiere`): încărcate în panou, la produs, în dosarul privat al site-ului (`storage/descarcari/`, cu gardul lui; în
 *    afara docroot-ului), sau o adresă (un fișier găzduit altundeva), spre care descărcarea trimite.
 *  - Accesul (`Permisiuni`): un rând pe fișier și comandă, făcut după plată (punctul `comanda.platita`) sau la comanda finalizată
 *    (`comanda.status`), cu limita produsului înmulțită cu cantitatea și expirarea de la plată, ca WooCommerce.
 *  - Descărcarea (`Livrare`, `DescarcariController`): linkul semnat al CMS-ului (`/descarcare/<id>/<semnătură>`) și, pe un site mutat
 *    de pe WooCommerce, linkurile vechi (`/?download_file=…`).
 */
final class Descarcari
{
    public const PLUGIN = 'descarcari';
    /** Dosarul privat din `storage/`. */
    public const DOSAR = 'descarcari';
    /** Setarea: descărcarea cere intrarea în contul comenzii (ca `woocommerce_downloads_require_login`). */
    public const SETARE_CERE_CONT = 'descarcari_cere_cont';
    /** Secretul cu care se semnează linkurile (Settings::secretGenerat; în CHEI_ASCUNSE). */
    public const CHEIE_SEMNARE = 'descarcari_cheie_semnare';

    /** Extensiile primite la încărcare, cu tipul trimis la descărcare. Nimic executabil, nici HTML sau SVG. */
    public const TIPURI = [
        'pdf' => 'application/pdf', 'epub' => 'application/epub+zip', 'mobi' => 'application/x-mobipocket-ebook',
        'zip' => 'application/zip', 'rar' => 'application/vnd.rar', '7z' => 'application/x-7z-compressed',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'flac' => 'audio/flac',
        'aac' => 'audio/aac', 'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation', 'rtf' => 'application/rtf', 'txt' => 'text/plain', 'csv' => 'text/csv',
    ];

    /** @var array<string, bool> schema verificată, pe conexiune */
    private static array $schema = [];

    /** Pluginul se vede (pornit sau se oprește) și schema lui e la zi (migrările 0075 și 0090). */
    public static function disponibil(?PDO $db): bool
    {
        if (!$db instanceof PDO || !Plugins::vizibil(self::PLUGIN)) {
            return false;
        }
        return self::schema($db);
    }

    /** Doar schema (pentru import și teste, care nu depind de licență). */
    public static function schema(PDO $db): bool
    {
        $k = spl_object_hash($db);
        if (!isset(self::$schema[$k])) {
            try {
                $db->query('SELECT fisier, marime FROM produse_fisiere LIMIT 0');
                $db->query('SELECT descarcari_limita, descarcari_zile FROM products LIMIT 0');
                $db->query('SELECT 1 FROM permisiuni_descarcare LIMIT 0');
                $db->query('SELECT 1 FROM jurnal_descarcari LIMIT 0');
                self::$schema[$k] = true;
            } catch (Throwable) {
                self::$schema[$k] = false;
            }
        }
        return self::$schema[$k];
    }

    /** @param array<string, mixed> $setari */
    public static function cereCont(array $setari): bool
    {
        return (string) ($setari[self::SETARE_CERE_CONT] ?? '0') === '1';
    }

    /** Dosarul privat al fișierelor (făcut la nevoie, cu gardul lui). */
    public static function dosar(): string
    {
        return Paths::stocareSite(self::DOSAR);
    }

    public static function cheieSemnare(PDO $db): string
    {
        return Settings::secretGenerat($db, self::CHEIE_SEMNARE);
    }

    /** Extensia (litere mici) a unui nume de fișier, '' fără una. */
    public static function extensie(string $nume): string
    {
        $p = strrpos($nume, '.');
        return $p === false ? '' : strtolower(substr($nume, $p + 1));
    }

    /** Tipul trimis la descărcare: din listă, altfel `application/octet-stream`. */
    public static function tip(string $nume): string
    {
        return self::TIPURI[self::extensie($nume)] ?? 'application/octet-stream';
    }

    /** Pentru teste: uită schema verificată. */
    public static function reseteaza(): void
    {
        self::$schema = [];
    }
}

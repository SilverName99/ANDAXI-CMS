<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\CadruCapturat;
use App\Support\Tema;
use PDO;

/**
 * Cadrul paginilor clientului ale magazinului WooCommerce mutat (pista L; docs/MAGAZIN-WC.md, „L. Checkout-ul și contul”):
 * documentul capturat al paginii contului (`pagina_cont`, `/my-account/`), servit cu regiunea `wc:cont` pregătită pentru pagina cerută
 * (RandareCont), deci cu antetul, subsolul, stilurile și scripturile site-ului neschimbate; plus mesajele de arătat la pagina
 * următoare (după un formular trimis), ținute în sesiune.
 */
final class Cadru
{
    private const MESAJE = 'wc_mesaje';
    private const ERORI = 'wc_erori_campuri';

    /** Documentul capturat al paginii contului, pe cadrul capturat; altfel null. @return array<string, mixed>|null */
    public static function document(PDO $db): ?array
    {
        if (Tema::cadru() !== 'capturat') {
            return null;
        }
        $q = $db->prepare('SELECT id FROM pages WHERE slug = ? AND is_published = 1 AND deleted_at IS NULL ORDER BY id LIMIT 1');
        $q->execute([trim((string) Setari::get($db, 'pagina_cont'), '/')]);
        $id = $q->fetchColumn();
        return $id === false ? null : CadruCapturat::document($db, pagina: (int) $id);
    }

    /**
     * Răspunde cu pagina dată (vederea RandareCont::pregateste) în cadrul paginii contului. Întoarce false fără document (atunci cine
     * cheamă răspunde 404).
     *
     * @param array<string, mixed> $vedere
     */
    public static function raspunde(PDO $db, array $vedere, int $status = 200): bool
    {
        $doc = self::document($db);
        if ($doc === null) {
            return false;
        }
        $valori = $doc['valori_import'] ?? [];
        if (is_string($valori)) {
            $valori = json_decode($valori, true);
        }
        RandareCont::titluCapturat(is_array($valori) && is_string($valori['titlu'] ?? null) ? $valori['titlu'] : null);
        RandareCont::pregateste($vedere);
        try {
            // Evenimentele magazinului din sesiune (pista F: „purchase” pe pagina de mulțumire), pe aceste pagini fără cache.
            CadruCapturat::raspunde($db, $doc, ['cale' => (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'),
                'nonce' => CadruCapturat::nonceZi(), 'an' => date('Y'), 'seo' => [], 'urmarire_evenimente' => \App\Support\Urmarire::iaEvenimente()],
                $status, null, true);
        } finally {
            RandareCont::pregateste(null);
            RandareCont::titluCapturat(null);
        }
        return true;
    }

    /** Un mesaj de arătat la pagina următoare (`eroare`, `succes`, `info`; text simplu). */
    public static function mesaj(string $fel, string $text): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || !in_array($fel, ['eroare', 'succes', 'info'], true)) {
            return;
        }
        $l = is_array($_SESSION[self::MESAJE] ?? null) ? $_SESSION[self::MESAJE] : [];
        if (!in_array([$fel, $text], $l, true) && count($l) < 10) {
            $l[] = [$fel, $text];
        }
        $_SESSION[self::MESAJE] = $l;
    }

    /** Mesajele puse înainte (scoase din sesiune: se arată o dată). @return list<array{0: string, 1: string}> */
    public static function mesaje(): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return [];
        }
        $l = [];
        foreach (is_array($_SESSION[self::MESAJE] ?? null) ? $_SESSION[self::MESAJE] : [] as $m) {
            if (is_array($m) && count($m) === 2 && is_string($m[0]) && is_string($m[1])) {
                $l[] = [$m[0], $m[1]];
            }
        }
        unset($_SESSION[self::MESAJE]);
        return $l;
    }

    /** Erorile câmpurilor unui formular trimis, pentru pagina următoare. @param array<string, string> $erori */
    public static function eroriCampuri(array $erori): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::ERORI] = $erori;
        }
    }

    /** Erorile câmpurilor puse înainte (o dată). @return array<string, string> */
    public static function iaEroriCampuri(): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return [];
        }
        $e = array_filter(is_array($_SESSION[self::ERORI] ?? null) ? $_SESSION[self::ERORI] : [], static fn (mixed $x, mixed $k): bool => is_string($x) && is_string($k),
            ARRAY_FILTER_USE_BOTH);
        unset($_SESSION[self::ERORI]);
        return $e;
    }

    /** Notificările coșului (HTML scris de cod) ca mesaje text, scoase din coș. @return list<array{0: string, 1: string}> */
    public static function dinNotificari(array &$cos): array
    {
        $l = [];
        foreach ($cos['notificari'] as $n) {
            $l[] = [$n['tip'] === 'error' ? 'eroare' : ($n['tip'] === 'success' ? 'succes' : 'info'), Checkout::text((string) $n['html'])];
        }
        $cos['notificari'] = [];
        return $l;
    }
}

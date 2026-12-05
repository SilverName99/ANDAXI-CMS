<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Recenziile la pachete (cerute de proprietar pe 3 decembrie 2026; docs/PLUGINURI.md, „Recenzii produse” și „Pachete de
 * produse”): bifa „Recenziile se pot da și la pachete” din Produse → „Pachete produse” (setarea `recenzii_la_pachete`, implicit
 * '1' = ca până acum; lipsa ei din `settings` înseamnă tot '1').
 *
 * Cu bifa scoasă, iar pluginurile `recenzii` și `pachete_produse` pe site, un pachet (un produs cu conținut, PacheteProduse::
 * idPachete) nu are recenzii în public: nu apare în formularul de recenzii ({{product_review_form}}), o recenzie trimisă pentru el
 * e refuzată, pagina lui n-are secțiunea, tab-urile, stelele, numărul și datele structurate ale recenziilor, iar cardurile lui
 * (catalogul, categoriile, {{products_by_template:…}}, produsele similare, manechinul, API-urile catalogului) n-au stele. Recenziile
 * lui rămân în bază și în admin (Recenzii, cu o notă); bifa pusă la loc le arată din nou.
 *
 * Fără unul din cele două pluginuri bifa nu contează (nimic de ascuns), iar cu bifa pusă nu se schimbă nimic, deci nici o
 * citire în plus: setarea se citește doar cu ambele pluginuri pe site, iar pachetele doar cu bifa scoasă, o singură dată pe
 * cerere (ținute aici, ca un card să nu facă nicio cerere la bază).
 */
final class RecenziiPachete
{
    /** Cheia setării: '1' (sau lipsă) = recenziile se pot da și la pachete, '0' = nu. */
    public const CHEIE = 'recenzii_la_pachete';

    /** Pachetele fără recenzii în public, pe cerere: id => true. null = încă necitite. */
    private static ?array $ascunse = null;

    private static ?PDO $db = null;

    /** Bifa are sens pe site: amândouă pluginurile sunt pe site (pornite sau „se oprește”). */
    public static function areSens(): bool
    {
        return PacheteProduse::activ() && Plugins::vizibil('recenzii');
    }

    /** Bifa din setări: true = recenziile se pot da și la pachete (implicit, și cu setarea lipsă). */
    public static function permise(array $setari): bool
    {
        return (string) ($setari[self::CHEIE] ?? '1') !== '0';
    }

    /**
     * Pachetele site-ului fără recenzii în public (id => true): toate pachetele cu bifa scoasă și ambele pluginuri pe site,
     * altfel niciunul. Citite o dată pe cerere.
     *
     * @return array<int, true>
     */
    public static function ascunse(?PDO $db = null): array
    {
        if (self::$ascunse !== null) {
            return self::$ascunse;
        }
        if (!self::areSens()) {
            return self::$ascunse = [];
        }
        $db = $db instanceof PDO ? $db : self::db();
        if (!$db instanceof PDO) {
            return self::$ascunse = [];
        }
        try {
            $stmt = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
            $stmt->execute(['k' => self::CHEIE]);
            $valoare = $stmt->fetchColumn();
        } catch (Throwable) {
            $valoare = false;
        }
        if (self::permise([self::CHEIE => is_string($valoare) ? $valoare : '1'])) {
            return self::$ascunse = [];
        }

        return self::$ascunse = PacheteProduse::idPachete($db);
    }

    /** Produsul e un pachet fără recenzii în public? */
    public static function ascuns(int $idProdus, ?PDO $db = null): bool
    {
        return $idProdus > 0 && isset(self::ascunse($db)[$idProdus]);
    }

    /** Măcar un pachet e fără recenzii în public (pentru scripturile care desenează carduri în browser). */
    public static function oricare(?PDO $db = null): bool
    {
        return self::ascunse($db) !== [];
    }

    /** Codurile recenziilor din șablonul paginii produsului (cu „_” sau „:”). */
    private const TOKEN_RECENZII = '/\{\{product[_:](?:reviews?(?:_[a-z_]+)?|review_form)\}\}/i';

    /**
     * Șablonul paginii unui pachet fără recenzii în public (4 dec 2026): codurile recenziilor ies goale, dar textul scris în jurul
     * lor în șablon ar rămâne („( recenzii)”, „★ din 5”). Pleacă deci, pentru fiecare cod, cel mai mare element care îl cuprinde
     * (până la 4 niveluri) și în care, fără codurile recenziilor, rămân cel mult 40 de caractere de text, niciun alt cod `{{…}}`,
     * nicio poză și niciun buton, link spre alt loc decât recenziile sau formular — adică „rândul recenziilor”, nu blocul în care
     * stă. Un cod pus direct într-un bloc cu mult text rămâne doar golit (ca înainte). Doar la un pachet ascuns; altfel nu se
     * cheamă, deci șabloanele celorlalte produse ies octet cu octet ca înainte.
     */
    public static function scoateDinSablon(string $html): string
    {
        if ($html === '' || preg_match(self::TOKEN_RECENZII, $html) !== 1) {
            return $html;
        }
        $semn = "\x00RECENZII\x00";
        // O paranteză cu codul scrisă direct în text („({{product_reviews_count}} recenzii)”), oriunde ar sta.
        $html = (string) preg_replace('/\(\s*(?:' . trim(self::TOKEN_RECENZII, '/i') . '\s*)+[^()<>{}]{0,30}\)/i', $semn, $html);
        $pozitie = 0;
        while (preg_match(self::TOKEN_RECENZII, $html, $m, PREG_OFFSET_CAPTURE, $pozitie) === 1) {
            $start = (int) $m[0][1];
            $ales = null;
            foreach (array_slice(self::stramosi($html, $start), 0, 4) as [$deLa, $panaLa]) {
                if (!self::doarRecenzii(substr($html, $deLa, $panaLa - $deLa))) {
                    break;
                }
                $ales = [$deLa, $panaLa];
            }
            if ($ales === null) {
                $pozitie = $start + strlen((string) $m[0][0]);
                continue;
            }
            $html = substr($html, 0, $ales[0]) . $semn . substr($html, $ales[1]);
            $pozitie = $ales[0] + strlen($semn);
        }

        return (string) preg_replace('/[ \t]*' . preg_quote($semn, '/') . '(?:[ \t]*\r?\n)?/', '', $html);
    }

    /** Un fragment care nu e decât „rândul recenziilor”: puțin text, fără alte coduri, poze, butoane, formulare, linkuri străine. */
    private static function doarRecenzii(string $fragment): bool
    {
        $faraCoduri = (string) preg_replace(self::TOKEN_RECENZII, '', $fragment);
        if (str_contains($faraCoduri, '{{') || preg_match('/<(?:img|picture|video|iframe|button|input|select|textarea|form|script|style)\b/i', $faraCoduri) === 1) {
            return false;
        }
        if (preg_match_all('/<a\b[^>]*>/i', $faraCoduri, $linkuri) > 0) {
            foreach ($linkuri[0] as $link) {
                if (preg_match('/href\s*=\s*(["\'])\s*#[^"\']*(?:review|recenz)[^"\']*\1/i', $link) !== 1) {
                    return false;
                }
            }
        }
        $text = trim(html_entity_decode(strip_tags($faraCoduri), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return mb_strlen((string) preg_replace('/\s+/u', ' ', $text)) <= 40;
    }

    /**
     * Elementele care cuprind poziția, de la cel mai apropiat în afară: [început, sfârșit] (cu etichetele lor). Elementele fără
     * închidere (img, br…) nu cuprind nimic; un element neînchis până la capăt oprește lista (nu ghicim).
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function stramosi(string $html, int $pozitie): array
    {
        $goale = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];
        $stiva = [];
        $cauta = 0;
        while (preg_match('/<(\/?)([a-z][a-z0-9-]*)\b[^>]*>/i', $html, $t, PREG_OFFSET_CAPTURE, $cauta) === 1 && (int) $t[0][1] < $pozitie) {
            $nume = strtolower((string) $t[2][0]);
            $eticheta = (string) $t[0][0];
            $cauta = (int) $t[0][1] + strlen($eticheta);
            if ($t[1][0] === '/') {
                for ($i = count($stiva) - 1; $i >= 0; $i--) {
                    if ($stiva[$i][0] === $nume) {
                        array_splice($stiva, $i);
                        break;
                    }
                }
            } elseif (!in_array($nume, $goale, true) && !str_ends_with(rtrim($eticheta), '/>')) {
                $stiva[] = [$nume, (int) $t[0][1]];
            }
        }
        $rezultat = [];
        foreach (array_reverse($stiva) as [$nume, $deLa]) {
            $adancime = 0;
            $cauta = $deLa;
            $panaLa = null;
            while (preg_match('/<(\/?)' . preg_quote($nume, '/') . '\b[^>]*>/i', $html, $t, PREG_OFFSET_CAPTURE, $cauta) === 1) {
                $adancime += $t[1][0] === '/' ? -1 : 1;
                $cauta = (int) $t[0][1] + strlen((string) $t[0][0]);
                if ($adancime === 0) {
                    $panaLa = $cauta;
                    break;
                }
            }
            if ($panaLa === null) {
                break;
            }
            $rezultat[] = [$deLa, $panaLa];
        }

        return $rezultat;
    }

    /** Uită ce a citit (testele; după salvarea bifei). */
    public static function uita(): void
    {
        self::$ascunse = null;
    }

    private static function db(): ?PDO
    {
        if (self::$db instanceof PDO) {
            return self::$db;
        }
        $config = require __DIR__ . '/../../config/app.php';
        $db = Database::connection((array) ($config['db'] ?? []));

        return self::$db = $db instanceof PDO ? $db : null;
    }
}

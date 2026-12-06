<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use App\Support\CadruCapturat;
use PDO;

/**
 * Arhivele categoriilor fără pagină capturată (una adăugată în panou după import, ori una importată a cărei arhivă n-a fost
 * capturată) pe un site mutat pe cadrul capturat (pista B5; docs/MAGAZIN-WC.md, „B5. Categoriile noi”): documentul-șablon al
 * categoriilor (`sablon:categorie`, arhiva capturată a unei categorii, din `sabloane.categorie`), cu lista categoriei cerute
 * (`blog:lista`, ca orice arhivă), numele ei în corp (regiunea `categorie:nume`) și capul pe jetoanele `categorie.*`: numele din
 * titlu, adresa (canonicalul), legătura spre pagina următoare (doar dacă are), JSON-LD-ul (JsonLdCategorie), clasele corpului
 * (`category-<slug> category-<id>`); fluxul categoriei (care nu există) dispare.
 */
final class CategoriiNoi
{
    /** Documentul-șablon al categoriilor, tăiat cu valorile categoriei lui (jetoanele `categorie.*`), sau null. @return array<string, mixed>|null */
    public static function sablon(PDO $db): ?array
    {
        $doc = CadruCapturat::document($db, cheie: 'sablon:categorie');
        if ($doc === null || ($doc['tip'] ?? '') !== 'sablon_categorie') {
            return null;
        }
        $vi = json_decode((string) ($doc['valori_import'] ?? ''), true);
        // Și doar cu numele din titlu și adresa (canonicalul) pe jetoane: altfel fiecare categorie ar avea titlul sau canonicalul
        // categoriei-șablon.
        return is_array($vi) && is_array($vi['categorie'] ?? null) && is_string($vi['categorie']['site'] ?? null)
            && ($vi['categorie']['complet'] ?? false) === true ? $doc : null;
    }

    /**
     * Categoria (activă) a cărei arhivă o dă șablonul la baza cerută, sau null: doar la adresa ei exactă (`/category/<slug>/`, cu
     * slug-ul scris întocmai, nu altă formă pe care colația bazei o socotește la fel, nici sub altă categorie) și doar fără o arhivă
     * capturată a ei (una sub părintele ei, `/category/<părinte>/<slug>/`, e a ei).
     *
     * @param array{fel: string, baza: string, pagina: int, categorie: ?array<string, mixed>} $lista Liste::dinCale
     * @return array<string, mixed>|null
     */
    public static function categoria(PDO $db, array $lista): ?array
    {
        $c = $lista['categorie'] ?? null;
        if (!is_array($c) || rawurldecode((string) $lista['baza']) !== '/category/' . (string) $c['slug'] . '/'
            || isset(RandareLista::caiCategorii(null, $db)[(string) $c['slug']])) {
            return null;
        }
        return $c;
    }

    /** Adresa arhivei unei categorii (`/category/<slug>/`, codată ca WordPress: litere mici în `%xx`). */
    public static function cale(string $slug): string
    {
        return '/category/' . (string) preg_replace_callback('/%[0-9A-F]{2}/', static fn (array $m): string => strtolower($m[0]), rawurlencode($slug)) . '/';
    }

    /**
     * Valorile cererii pentru documentul-șablon randat pentru o categorie (rândul din `blog_categories`), la pagina `$pagina`.
     *
     * @param array<string, mixed> $doc documentul-șablon
     * @param array<string, mixed> $categorie
     * @return array{categorie: array<string, string>}
     */
    public static function cerere(PDO $db, array $doc, array $categorie, int $pagina = 1): array
    {
        $cale = self::cale((string) $categorie['slug']);
        $vi = json_decode((string) ($doc['valori_import'] ?? ''), true);
        $cap = is_array($vi) && is_array($vi['categorie'] ?? null) ? $vi['categorie'] : [];
        $site = rtrim((string) ($cap['site'] ?? ''), '/');
        $url = $site . $cale;
        $nume = (string) $categorie['name'];
        $slug = (string) $categorie['slug'];
        $s = Liste::setari($db);
        $wp = is_array($s['categorii_wp'] ?? null) ? $s['categorii_wp'] : [];
        $id = isset($wp[$slug]) ? (int) $wp[$slug] : (int) ($s['id_baza_categorii'] ?? 0) + (int) $categorie['id'];
        // Legătura spre pagina următoare (AIOSEO, `rel="next"`): a categoriei, cât mai are pagini după cea cerută (nimic dacă adresa
        // capturată nu se găsește în legătură).
        $urmator = '';
        if (is_string($cap['urmator'] ?? null) && is_string($cap['url_urmator'] ?? null) && $pagina < Liste::pagini($db, (int) $categorie['id'])) {
            $vechi = htmlspecialchars((string) $cap['url_urmator'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
            if ($vechi !== '' && str_contains((string) $cap['urmator'], $vechi)) {
                $urmator = str_replace($vechi, htmlspecialchars($url . 'page/' . ($pagina + 1) . '/', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), (string) $cap['urmator']);
            }
        }
        $json = null;
        if (is_string($cap['jsonld'] ?? null) && ($cap['jsonld_dovedit'] ?? false) === true) {
            $json = JsonLdCategorie::pentru((string) $cap['jsonld'], ['url' => $url, 'nume' => $nume, 'titlu' => $nume . (string) ($cap['sufix_titlu'] ?? '')]);
        }
        return ['categorie' => [
            'nume' => $nume,
            'url' => $url,
            'slug' => RandareLista::clasa('', $slug),
            'id' => (string) $id,
            'urmator' => $urmator,
            // Un „<” din date n-ar mai putea închide sau schimba elementul <script> (wp_json_encode scapă doar „/”).
            // `{{` (un „{{ax:” din nume) nu poate rămâne: ar fi citit ca jeton.
            'jsonld' => str_replace(['<', '{{'], ['\u003C', '{\u007B'], $json ?? '{"@context":"https:\/\/schema.org","@graph":[]}'),
        ]];
    }
}

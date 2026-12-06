<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AccesMembri;
use App\Support\BlogCapturat\Liste;
use App\Support\CadruCapturat;
use App\Support\CadruCapturat\Regiuni;
use App\Support\Plugins;
use App\Support\Tema;
use PDO;

/**
 * Listele de articole ale blogului unui site mutat de pe WordPress, dincolo de prima pagină (mutarea unui site WooCommerce, pista B;
 * docs/MAGAZIN-WC.md, „B. Blogul”): `/blog/page/<n>/` și `/category/<slug>/page/<n>/`. Prima pagină a fiecărei liste e documentul ei
 * capturat (pagina blogului, arhiva categoriei); paginile următoare sunt documentul paginii următoare capturate a listei
 * (`lista:<sha16(bază)>`, cu numărul paginii în `{{ax:pagina}}`), iar fără el chiar documentul primei pagini; în amândouă, regiunea
 * `blog:lista` randează articolele paginii cerute (RandareLista, după calea cererii).
 *
 * Ca WordPress: `page/1/` duce (301) la listă, o adresă fără „/” final la cea cu „/”; o pagină peste ultima, o listă care nu mai
 * există (pagina blogului scoasă din publicare, categoria ștearsă sau oprită) sau blogul oprit dau 404-ul site-ului. Rutele
 * (src/Http/rute.php) au condiția `magazin_wc` (Router::CONDITII): pe orice alt site nu se potrivesc deloc.
 */
final class BlogCapturatController
{
    use PistaNeconstruita;
    use Comun;

    /** `GET /blog/page/{n}`: pagina n a listei articolelor. */
    public function paginaBlog(array $params): void
    {
        $this->pagina();
    }

    /** `GET /category/{slug*}/page/{n}`: pagina n a articolelor unei categorii (și a unei subcategorii). */
    public function paginaCategorie(array $params): void
    {
        $this->pagina();
    }

    private function pagina(): void
    {
        $db = $this->db();
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $cale = parse_url($uri, PHP_URL_PATH);
        if (!$db instanceof PDO || Tema::cadru() !== 'capturat' || !is_string($cale) || !Plugins::vizibil('blog')) {
            $this->paginaNeconstruita();
            return;
        }
        if (str_starts_with($cale, '//') || str_contains($cale, '\\')) {
            $this->paginaNeconstruita();
            return;
        }
        $query = (string) (parse_url($uri, PHP_URL_QUERY) ?? '');
        if (!str_ends_with($cale, '/')) {
            // Ca stratul adreselor WordPress (slash_final): 301 cu „/”; fără el, adresa se citește ca și cum l-ar avea.
            if (\App\Support\WpCompat::slashFinal()) {
                $this->muta($cale . '/', $query);
                return;
            }
            $cale .= '/';
        }
        // `page/1/` duce la listă, doar când lista e o listă (nu `…/page/2/page/1/`).
        if (preg_match('#^(/(?:[^?\#]*/)?)page/1/$#D', $cale, $m) === 1) {
            if (Regiuni::paginaListei($m[1]) === null && ($m[1] === '/blog/' || Regiuni::caleCategorie($m[1]))) {
                $this->muta($m[1], $query);
            } else {
                $this->paginaNeconstruita();
            }
            return;
        }
        $pl = Regiuni::paginaListei($cale);
        if ($pl === null) {
            $this->paginaNeconstruita();
            return;
        }
        [$baza, $n] = $pl;
        if (Regiuni::paginaListei($baza) !== null) {
            $this->paginaNeconstruita();
            return;
        }
        $seo = [];
        $extra = [];
        if (Regiuni::caleCategorie($baza)) {
            $docBaza = CadruCapturat::document($db, cale: $baza);
            $lista = Liste::dinCale($db, $baza);
            if ($lista['categorie'] === null) {
                $this->paginaNeconstruita();
                return;
            }
            // Pista B5: o categorie fără arhivă capturată, în documentul-șablon al categoriilor.
            if (($docBaza['tip'] ?? '') !== 'arhiva') {
                $categoriaNoua = \App\Support\BlogCapturat\CategoriiNoi::categoria($db, $lista);
                $docBaza = $categoriaNoua !== null ? \App\Support\BlogCapturat\CategoriiNoi::sablon($db) : null;
                if ($docBaza === null || $categoriaNoua === null) {
                    $this->paginaNeconstruita();
                    return;
                }
                $extra = \App\Support\BlogCapturat\CategoriiNoi::cerere($db, $docBaza, $categoriaNoua, $n);
            }
            $categorie = (int) $lista['categorie']['id'];
        } else {
            $pagina = $this->paginaPublicata($db, $baza);
            $docBaza = $pagina !== null ? CadruCapturat::document($db, pagina: (int) $pagina['id']) : null;
            if ($docBaza === null || AccesMembri::decizie($db, $pagina) !== AccesMembri::LIBER) {
                $this->paginaNeconstruita();
                return;
            }
            $categorie = null;
            $seo = CadruCapturat::seoPagina($db, (int) $pagina['id']);
        }
        // Doar o listă (documentul cu regiunea `blog:lista`), și doar paginile ei care există.
        if (!$this->areLista($db, (string) $docBaza['cheie']) || $n > Liste::pagini($db, $categorie)) {
            $this->paginaNeconstruita();
            return;
        }
        $doc = CadruCapturat::document($db, cheie: 'lista:' . substr(hash('sha256', $baza), 0, 16));
        if ($doc === null) {
            $doc = $docBaza;
        } else {
            $seo = [];
        }
        CadruCapturat::raspunde($db, $doc, ['cale' => $cale, 'nonce' => CadruCapturat::nonceZi(), 'an' => date('Y'), 'seo' => $seo, 'pagina' => $n] + $extra, 200);
    }

    /** Pagina publicată de la calea dată (o pagină de pe primul nivel, ca pagina blogului), sau null. @return array<string, mixed>|null */
    private function paginaPublicata(PDO $db, string $cale): ?array
    {
        $slug = trim(rawurldecode($cale), '/');
        if ($slug === '' || str_contains($slug, '/')) {
            return null;
        }
        $q = $db->prepare('SELECT * FROM pages WHERE slug = ? AND is_published = 1 AND deleted_at IS NULL ORDER BY id LIMIT 1');
        $q->execute([$slug]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    private function areLista(PDO $db, string $cheie): bool
    {
        $q = $db->prepare("SELECT 1 FROM regiuni_capturate WHERE document = ? AND regiune = 'blog:lista' LIMIT 1");
        $q->execute([$cheie]);
        return $q->fetchColumn() !== false;
    }

    /** 301 la adresa dată, cu query-ul cererii (ca redirect_canonical). */
    private function muta(string $cale, string $query): void
    {
        header('Location: ' . $cale . ($query !== '' ? '?' . $query : ''), true, 301);
        header('Cache-Control: no-store, private');
    }
}

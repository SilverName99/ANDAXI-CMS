<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Blocul „Cod HTML” al builderului de emailuri (11 dec 2026): codul lipit de om (de obicei făcut de un asistent AI, des un
 * document întreg, `<html><head><style>…</style></head><body>…`), curățat pentru email. Nu e HtmlSigur (al site-ului, mai
 * strict: fără `style`, fără tabelele de email); acela rămâne neatins.
 *
 * Două trepte, amândouă deterministe:
 *
 *  - `curata()`: ce se SALVEAZĂ (NewsletterService::normalizeBlock, deci și la fiecare randare). Codul rămâne cum l-a lipit omul,
 *    ca să-l poată schimba: un document rămâne document (`<html><head>` cu stilurile, `<body …>`), o bucată rămâne bucată,
 *    `<style>`-urile rămân unde erau (textul lor neschimbat, dacă n-are nimic nesigur). Pleacă doar ce poate rula sau n-are ce căuta
 *    într-un email: etichetele din `FARA_CONTINUT` (script, iframe, object, embed, form, input, button, select, textarea, meta,
 *    link, base, title, svg, video…) cu tot conținutul lor, orice etichetă necunoscută (textul ei rămâne), comentariile (deci și
 *    comentariile condiționate pentru Outlook din codul lipit), atributele în afara listei `ATRIBUTE` (toate `on…`, `srcdoc`,
 *    `data-…`, `xmlns`, `xml:…`), orice atribut cu `javascript:` / `vbscript:` sau cu „<” în valoare, adresele cu altă schemă decât http(s), mailto, tel sau o cale
 *    (`data:` nu trece nici la poze: Gmail și Outlook nu le arată, iar emailul s-ar face uriaș), iar din CSS (atributul `style`
 *    și `<style>`): `expression()`, `behavior`, `-moz-binding`, `@import`, `url()` care nu e http(s) sau o cale. Idempotentă:
 *    curata(curata(x)) === curata(x). După ea, CodActiv nu mai găsește nicio parte care poate rula.
 *
 *  - `pentruEmail()`: ce intră în EMAIL, la randare. Conținutul lui `<body>` stă într-un `<div class="nl-html-…">` (clasa
 *    blocului); `body` și `html` din CSS înseamnă acest div. Regulile din `<style>` cu selectori simpli (eticheta, .clasa, #id,
 *    [atribut], [atribut=valoare], combinate și înșirate cu spațiu sau „>”, liste cu virgulă) se pun pe elemente, în ordinea
 *    specificității și apoi a scrierii, fără să schimbe ce scrie deja în `style`-ul elementului (doar o regulă `!important`
 *    câștigă peste un stil propriu fără `!important`, ca în browser). `var(--x)` cu variabilele din `:root` / `html` / `body` se
 *    înlocuiește cu valoarea lor (Gmail nu știe variabile). Ce nu se poate pune pe elemente (@media, :hover și alte pseudo-clase,
 *    selectori cu + sau ~, @font-face) rămâne într-un `<style>` pentru `<head>`, cu fiecare selector prefixat cu clasa blocului
 *    (și în @media), deci un `body{}` sau `p{}` lipit nu schimbă restul emailului; declarațiile lor primesc `!important`, ca să
 *    câștige și acum peste stilurile puse pe elemente (altfel o regulă din @media n-ar mai schimba nimic pe telefon).
 *
 * Fără dependențe noi (ext-dom, ca HtmlSigur). Scrierea HTML-ului e a noastră (nu saveHTML): atributele și textul ies mereu
 * scăpate, iar codul nu poate lăsa în email un `</body>`, un `</html>` sau un comentariu.
 */
final class HtmlEmailSigur
{
    /** Codul lipit e citit cel mult până aici (Gmail taie oricum emailurile de peste 102 KB). */
    public const OCTETI_MAXIMI = 300_000;

    /** Câte perechi (element, regulă din <style>) se încearcă cel mult la punerea stilurilor pe elemente (vezi puneStiluri). */
    private const VERIFICARI_MAXIME = 400_000;

    /** Etichetele care rămân (cu atributele din ATRIBUTE). Copia din builder-script.php (HTML_ETICHETE) trebuie să fie aceeași. */
    public const ETICHETE = ['table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'colgroup', 'col', 'div', 'p', 'span',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'a', 'img', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u',
        's', 'strike', 'del', 'ins', 'sup', 'sub', 'small', 'big', 'mark', 'center', 'font', 'blockquote', 'pre', 'code', 'abbr',
        'cite', 'q', 'wbr', 'address', 'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'figure', 'figcaption', 'style'];

    /** Etichetele care pleacă împreună cu tot ce au înăuntru. Copia din builder-script.php (HTML_FARA) trebuie să fie aceeași. */
    public const FARA_CONTINUT = ['script', 'noscript', 'template', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'param', 'portal', 'svg', 'math', 'form', 'input', 'button', 'select', 'option', 'optgroup', 'textarea', 'datalist', 'output',
        'meta', 'link', 'base', 'title', 'head', 'audio', 'video', 'source', 'track', 'canvas', 'xml', 'dialog'];

    /** Atributele care rămân (pe orice etichetă păstrată; `src` doar la img), cu valoarea verificată în atributBun(). */
    public const ATRIBUTE = ['style', 'class', 'id', 'align', 'valign', 'title', 'dir', 'lang', 'width', 'height', 'bgcolor', 'border',
        'role', 'cellpadding', 'cellspacing', 'colspan', 'rowspan', 'nowrap', 'color', 'face', 'size', 'alt', 'src', 'href', 'target',
        'rel', 'name', 'start', 'type', 'scope', 'hspace', 'vspace', 'background', 'aria-label', 'aria-hidden'];

    /** Ce s-a scos, pe înțelesul omului (lista de verificare a newsletterului). */
    private const CATEGORII = [
        'script' => 'scripturi', 'noscript' => 'scripturi',
        'iframe' => 'cadre și obiecte (iframe, object, embed)', 'frame' => 'cadre și obiecte (iframe, object, embed)',
        'frameset' => 'cadre și obiecte (iframe, object, embed)', 'object' => 'cadre și obiecte (iframe, object, embed)',
        'embed' => 'cadre și obiecte (iframe, object, embed)', 'applet' => 'cadre și obiecte (iframe, object, embed)',
        'portal' => 'cadre și obiecte (iframe, object, embed)',
        'svg' => 'desene SVG', 'math' => 'formule (math)',
        'form' => 'formulare (câmpuri și butoane de formular)', 'input' => 'formulare (câmpuri și butoane de formular)',
        'button' => 'formulare (câmpuri și butoane de formular)', 'select' => 'formulare (câmpuri și butoane de formular)',
        'textarea' => 'formulare (câmpuri și butoane de formular)', 'datalist' => 'formulare (câmpuri și butoane de formular)',
        'output' => 'formulare (câmpuri și butoane de formular)',
        'audio' => 'video, audio sau canvas', 'video' => 'video, audio sau canvas', 'canvas' => 'video, audio sau canvas',
        'link' => 'foi de stil externe (<link>): stilurile lor nu ajung în email',
        'base' => 'eticheta <base>', 'template' => 'șabloane <template>', 'dialog' => 'ferestre <dialog>',
    ];
    private const SCOS_ATRIBUTE = 'atribute care pot rula cod (onclick, onload…, srcdoc)';
    private const SCOS_ADRESE = 'adrese javascript:, vbscript: sau data:';
    private const SCOS_CSS = 'stiluri nesigure (@import, expression(), behavior, url() care nu e https)';
    private const SCOS_POZITIE = 'poziționări care pot acoperi restul emailului ori subsolul cu dezabonarea (position, z-index, transform, margini negative)';
    /**
     * Proprietățile cu care un bloc lipit s-ar putea muta peste restul emailului — mai ales peste subsolul obligatoriu, cu
     * dezabonarea — în programele care le respectă (Apple Mail, de pildă): deplasările și stratul. `position` rămâne doar
     * static / relative, iar marginile doar pozitive.
     */
    public const PROPRIETATI_POZITIE = ['z-index', 'transform', 'translate', 'rotate', 'scale', 'inset', 'inset-block', 'inset-inline',
        'inset-block-start', 'inset-block-end', 'inset-inline-start', 'inset-inline-end', 'top', 'right', 'bottom', 'left'];

    private const GOALE = ['br', 'hr', 'img', 'col', 'wbr', 'area', 'input', 'meta', 'link', 'base', 'source', 'track', 'param', 'embed'];
    private const RADACINA = 'ax-radacina-html-email';
    private const MARCA_CORP = 'data-ax-corp-html-email';

    /**
     * Codul curățat, de salvat (vezi mai sus). Gol rămâne gol.
     */
    public static function curata(string $cod): string
    {
        // Codul stricat (un <tr> sau un <td> în afara tabelului) iese din libxml altfel decât intră: încă o trecere, până nu se mai
        // schimbă (de obicei a doua), ca a doua salvare să lase codul exact cum l-a lăsat prima.
        $curat = self::curataOData($cod);
        for ($k = 0; $k < 3; $k++) {
            $din = self::curataOData($curat);
            if ($din === $curat) {
                break;
            }
            $curat = $din;
        }
        return $curat;
    }

    private static function curataOData(string $cod): string
    {
        if (trim($cod) === '') {
            return '';
        }
        $raport = [];
        [$doc, $radacina, $corp] = self::citeste($cod, $raport);
        if (!$radacina instanceof DOMElement) {
            return '';
        }
        foreach (self::elemente($radacina, 'style') as $stil) {
            self::puneText($stil, self::curataCss($stil->textContent, $raport));
        }
        if (!$corp instanceof DOMElement) {
            return trim(self::scrieCopii($radacina));
        }
        $stiluri = '';
        foreach (iterator_to_array($radacina->childNodes) as $nod) {
            if ($nod === $corp) {
                break;
            }
            $stiluri .= self::scrieNod($nod);
        }
        return '<html><head>' . $stiluri . '</head><body' . self::scrieAtribute($corp) . '>' . self::scrieCopii($corp) . '</body></html>';
    }

    /**
     * HTML-ul blocului pentru email și CSS-ul care rămâne pentru `<head>` (gol dacă totul s-a pus pe elemente).
     *
     * @param string $clasa clasa blocului (nl-html-…), aceeași pentru același cod
     * @param string $bazaUrl adresa site-ului: căile din href / src („/uploads/…”) devin adrese complete
     * @return array{html: string, css: string, nepuse: list<string>, scos: list<string>}
     */
    public static function pentruEmail(string $cod, string $clasa, string $bazaUrl = ''): array
    {
        $gol = ['html' => '', 'css' => '', 'nepuse' => [], 'scos' => []];
        if (trim($cod) === '' || preg_match('/^[a-z][a-z0-9-]*$/', $clasa) !== 1) {
            return $gol;
        }
        $raport = [];
        [$doc, $radacina, $corp] = self::citeste($cod, $raport);
        if (!$doc instanceof DOMDocument || !$radacina instanceof DOMElement) {
            return $gol;
        }
        $css = '';
        foreach (self::elemente($radacina, 'style') as $stil) {
            $css .= "\n" . $stil->textContent;
            $stil->parentNode?->removeChild($stil);
        }
        // Învelișul blocului: <body> (cu stilul, clasa și id-ul lui) sau, pentru o bucată, un div nou.
        if ($corp instanceof DOMElement) {
            $invelis = $corp;
            foreach (iterator_to_array($radacina->childNodes) as $nod) {
                if ($nod !== $corp) {
                    $radacina->removeChild($nod);
                }
            }
            $bg = trim($invelis->getAttribute('bgcolor'));
            foreach (iterator_to_array($invelis->attributes) as $atribut) {
                if (!in_array(strtolower($atribut->nodeName), ['style', 'class', 'id', 'dir', 'lang'], true)) {
                    $invelis->removeAttributeNode($atribut);
                }
            }
        } else {
            $bg = '';
            $invelis = $doc->createElement('div');
            while ($radacina->firstChild !== null) {
                $invelis->appendChild($radacina->firstChild);
            }
            $radacina->appendChild($invelis);
        }
        $clasePropri = trim($invelis->getAttribute('class'));
        $invelis->setAttribute('class', $clasa . ($clasePropri !== '' ? ' ' . $clasePropri : ''));

        $reguli = self::parseazaCss($css);
        $variabile = self::variabile($reguli);
        $nepuse = [];
        $ramas = self::puneStiluri($reguli, $invelis, $variabile, $clasa, $nepuse, $raport);
        // bgcolor pe <body>: cel mai slab, ca în browser (orice background din CSS sau din style câștigă).
        if ($bg !== '' && preg_match('/^(#[0-9a-f]{3,8}|[a-z]{3,20})$/i', $bg) === 1
            && preg_match('/(^|;)\s*background(-color)?\s*:/i', $invelis->getAttribute('style')) !== 1) {
            $propriu = trim($invelis->getAttribute('style'));
            $invelis->setAttribute('style', 'background-color:' . $bg . ($propriu !== '' ? ';' . $propriu : ''));
        }
        // Stilurile proprii ale elementelor: și ele fără variabile.
        if ($variabile !== []) {
            foreach (array_merge([$invelis], self::elemente($invelis, '*')) as $el) {
                if ($el->hasAttribute('style') && str_contains($el->getAttribute('style'), 'var(')) {
                    $el->setAttribute('style', self::scrieDeclaratii(self::declaratiiSigure($el->getAttribute('style'), $variabile, $raport)));
                }
            }
        }
        if ($bazaUrl !== '') {
            self::adreseComplete($invelis, rtrim($bazaUrl, '/'));
            $ramas = self::urlCssComplete($ramas, rtrim($bazaUrl, '/'));
        }
        // Fără nimic de arătat (doar un script, doar spații): blocul nu apare în email.
        $areElemente = false;
        foreach ($invelis->childNodes as $copil) {
            $areElemente = $areElemente || $copil instanceof DOMElement;
        }
        return [
            'html' => $areElemente || trim((string) $invelis->textContent) !== '' ? self::scrieNod($invelis) : '',
            'css' => $ramas,
            'nepuse' => array_values(array_unique($nepuse)),
            'scos' => array_values(array_unique($raport)),
        ];
    }

    /**
     * Pentru lista de verificare: ce s-ar scoate din codul lipit și ce stiluri nu se pot pune pe elemente.
     *
     * @return array{scos: list<string>, nepuse: list<string>}
     */
    public static function raport(string $cod): array
    {
        $r = self::pentruEmail($cod, 'nl-html-raport');
        return ['scos' => $r['scos'], 'nepuse' => $r['nepuse']];
    }

    // ------------------------------------------------------------------ citirea și curățarea HTML-ului

    /**
     * Codul citit cu DOMDocument, într-un div rădăcină (altfel libxml pune textul de la început într-un <p>), și curățat.
     * Un document întreg (are <body>): stilurile și restul din <head> înaintea unui div care ține locul lui <body> (cu atributele
     * lui), întors ca al treilea element.
     *
     * @param list<string> $raport
     * @return array{0: ?DOMDocument, 1: ?DOMElement, 2: ?DOMElement}
     */
    private static function citeste(string $cod, array &$raport): array
    {
        if (strlen($cod) > self::OCTETI_MAXIMI) {
            $cod = substr($cod, 0, self::OCTETI_MAXIMI);
        }
        $cod = (string) mb_convert_encoding($cod, 'UTF-8', 'UTF-8');
        $cod = str_replace("\0", '', $cod);
        $document = false;
        $m = self::etichetaCorp($cod);
        if ($m !== null) {
            $document = true;
            [$inceputCorp, $etichetaCorp] = $m;
            $cap = substr($cod, 0, $inceputCorp);
            $rest = substr($cod, $inceputCorp + strlen($etichetaCorp));
            $sfarsit = strripos($rest, '</body');
            $interior = $sfarsit === false ? $rest : substr($rest, 0, $sfarsit);
            $cap = (string) preg_replace('/<!doctype[^>]*>|<\/?(?:html|head)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', '', $cap);
            $fragment = $cap . '<div ' . self::MARCA_CORP . '="1"' . substr($etichetaCorp, 5, -1) . '>' . $interior . '</div>';
        } else {
            $fragment = (string) preg_replace('/<!doctype[^>]*>/i', '', $cod);
        }
        // Etichetele goale din HTML5 pe care libxml nu le știe goale (<embed>, <wbr>, <source>…) ar cuprinde tot ce urmează: închise aici.
        $fragment = (string) preg_replace('/<(embed|wbr|source|track|area|keygen)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i', '<$1$2></$1>', $fragment);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $vechi = libxml_use_internal_errors(true);
        $doc->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="'
            . self::RADACINA . '">' . $fragment . '</div></body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($vechi);
        $radacina = $doc->getElementById(self::RADACINA);
        if (!$radacina instanceof DOMElement) {
            return [null, null, null];
        }
        // Ce a scăpat după rădăcină (un </div> în plus în cod) rămâne în ea.
        for ($nod = $radacina->nextSibling; $nod !== null; $nod = $radacina->nextSibling) {
            $radacina->appendChild($nod);
        }
        $radacina->removeAttribute('id');
        $corp = null;
        if ($document) {
            foreach (self::elemente($radacina, 'div') as $div) {
                if ($div->hasAttribute(self::MARCA_CORP)) {
                    $corp = $div;
                    $div->removeAttribute(self::MARCA_CORP);
                    break;
                }
            }
            // Corpul e un copil al rădăcinii (și dacă un <div> neînchis din <head> l-a cuprins), înainte de curățare.
            if ($corp instanceof DOMElement && $corp->parentNode !== $radacina) {
                $radacina->appendChild($corp);
            }
        }
        self::curataCopii($radacina, $raport);
        if ($corp instanceof DOMElement) {
            // Ce e înaintea corpului (în afara stilurilor) intră la începutul lui, în ordine; ce e după el, la sfârșit.
            $primul = $corp->firstChild;
            $inainte = true;
            foreach (iterator_to_array($radacina->childNodes) as $nod) {
                if ($nod === $corp) {
                    $inainte = false;
                    continue;
                }
                if ($inainte && $nod instanceof DOMElement && strtolower($nod->nodeName) === 'style') {
                    continue;
                }
                if (!$nod instanceof DOMElement && trim((string) $nod->textContent) === '') {
                    $radacina->removeChild($nod);
                    continue;
                }
                if ($inainte) {
                    $corp->insertBefore($nod, $primul);
                } else {
                    $corp->appendChild($nod);
                }
            }
        }
        return [$doc, $radacina, $corp];
    }

    /**
     * Eticheta `<body …>` a codului (poziția și textul ei), sau null pentru o bucată. Doar una adevărată: nu cea dintr-un comentariu
     * („<!-- <body> … -->”), din textul unui `<script>` / `<style>` / `<title>` / `<textarea>`, nici din valoarea unui atribut (un
     * `title="<body>"`); înainte, prima potrivire de oriunde rupea documentul (stilul și culoarea lui `<body>` se pierdeau).
     *
     * @return array{0: int, 1: string}|null
     */
    private static function etichetaCorp(string $cod): ?array
    {
        $atribute = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*';
        $tipar = '/<!--.*?(?:-->|\z)|<(script|style|title|textarea|xmp|noscript|iframe|noembed|noframes|plaintext)\b' . $atribute . '>.*?(?:<\/\1\s*>|\z)'
            . '|<(body)\b' . $atribute . '>|<\/?[a-zA-Z][^\s\/>]*' . $atribute . '>/is';
        $n = strlen($cod);
        for ($poz = 0; $poz < $n; $poz = $m[0][1] + max(1, strlen($m[0][0]))) {
            $gasit = preg_match($tipar, $cod, $m, PREG_OFFSET_CAPTURE, $poz);
            if ($gasit === false) {
                // Codul prea încâlcit pentru expresie (limita PCRE): ca înainte, prima etichetă <body> de oriunde.
                return preg_match('/<body\b' . $atribute . '>/i', $cod, $m, PREG_OFFSET_CAPTURE) === 1 ? [(int) $m[0][1], (string) $m[0][0]] : null;
            }
            if ($gasit !== 1) {
                return null;
            }
            if (isset($m[2]) && $m[2][1] >= 0) {
                return [(int) $m[0][1], (string) $m[0][0]];
            }
        }
        return null;
    }

    /** @param list<string> $raport */
    private static function curataCopii(DOMNode $parinte, array &$raport): void
    {
        foreach (iterator_to_array($parinte->childNodes) as $nod) {
            if ($nod->nodeType === XML_COMMENT_NODE || $nod->nodeType === XML_PI_NODE || $nod->nodeType === XML_CDATA_SECTION_NODE
                || $nod->nodeType === XML_DOCUMENT_TYPE_NODE) {
                $parinte->removeChild($nod);
                continue;
            }
            if (!$nod instanceof DOMElement) {
                continue;
            }
            $eticheta = strtolower($nod->nodeName);
            if (in_array($eticheta, self::FARA_CONTINUT, true) || str_contains($eticheta, ':')) {
                if (isset(self::CATEGORII[$eticheta])) {
                    $raport[] = self::CATEGORII[$eticheta];
                }
                $parinte->removeChild($nod);
                continue;
            }
            if ($eticheta === 'style') {
                // Doar textul (CSS-ul, curățat după aceea); orice etichetă din el pleacă.
                $text = $nod->textContent;
                foreach (iterator_to_array($nod->attributes) as $atribut) {
                    $nod->removeAttributeNode($atribut);
                }
                self::puneText($nod, $text);
                continue;
            }
            self::curataCopii($nod, $raport);
            if (!in_array($eticheta, self::ETICHETE, true)) {
                while ($nod->firstChild !== null) {
                    $parinte->insertBefore($nod->firstChild, $nod);
                }
                $parinte->removeChild($nod);
                continue;
            }
            self::curataAtribute($nod, $eticheta, $raport);
            if ($eticheta === 'img' && !$nod->hasAttribute('src')) {
                // O poză fără adresă (data:, javascript:…) ar fi un chenar gol în email.
                $parinte->removeChild($nod);
            }
        }
    }

    /**
     * Atributele se scot cu removeAttributeNode: removeAttribute(nume) nu scotea `xmlns`, `xmlns:…` și `xml:…` (libxml le
     * caută ca spații de nume), deci treceau de listă, chiar și cu o valoare `javascript:`.
     *
     * @param list<string> $raport
     */
    private static function curataAtribute(DOMElement $el, string $eticheta, array &$raport): void
    {
        foreach (iterator_to_array($el->attributes) as $atribut) {
            $nume = strtolower($atribut->nodeName);
            $valoare = (string) $atribut->nodeValue;
            $compact = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $valoare));
            if (str_starts_with($nume, 'on') || $nume === 'srcdoc' || $nume === 'formaction' || $nume === 'action') {
                $raport[] = self::SCOS_ATRIBUTE;
                $el->removeAttributeNode($atribut);
                continue;
            }
            if (str_contains($compact, 'javascript:') || str_contains($compact, 'vbscript:')) {
                $raport[] = self::SCOS_ADRESE;
                $el->removeAttributeNode($atribut);
                continue;
            }
            // Un „<” într-o valoare (o adresă sau un title cu `<script`): nicio adresă bună nu-l are, iar CodActiv citește valorile
            // și ca HTML (ar găsi „cod” în codul deja curățat).
            if (!in_array($nume, self::ATRIBUTE, true) || str_contains($valoare, '<')) {
                $el->removeAttributeNode($atribut);
                continue;
            }
            if ($nume === 'style') {
                $curat = self::curataDeclaratiiText($valoare, $raport);
                if ($curat === '') {
                    $el->removeAttributeNode($atribut);
                } elseif ($curat !== $valoare) {
                    $el->setAttribute('style', $curat);
                }
                continue;
            }
            if (!self::atributBun($nume, $valoare, $eticheta)) {
                if (in_array($nume, ['href', 'src', 'background'], true) && preg_match('/^\s*[a-z][a-z0-9+.\-]*:/i', $valoare) === 1) {
                    $raport[] = self::SCOS_ADRESE;
                }
                $el->removeAttributeNode($atribut);
            }
        }
        if ($eticheta === 'a' && $el->getAttribute('target') === '_blank') {
            $el->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private static function atributBun(string $nume, string $valoare, string $eticheta): bool
    {
        $v = trim($valoare);
        return match ($nume) {
            'href' => in_array($eticheta, ['a'], true) && self::adresaLinkBuna($v),
            'src' => $eticheta === 'img' && self::adresaPozaBuna($v),
            'background' => in_array($eticheta, ['table', 'td', 'th', 'tr', 'body'], true) && self::adresaPozaBuna($v),
            'target' => $v === '_blank',
            'rel' => preg_match('/^[a-z ]{1,60}$/i', $v) === 1,
            'width', 'height' => preg_match('/^\d{1,4}(\.\d{1,2})?(%|px)?$/i', $v) === 1,
            'border', 'cellpadding', 'cellspacing', 'colspan', 'rowspan', 'hspace', 'vspace', 'start' => preg_match('/^\d{1,4}$/', $v) === 1,
            'size' => preg_match('/^[+-]?\d{1,2}$/', $v) === 1,
            'bgcolor', 'color' => preg_match('/^(#[0-9a-f]{3,8}|[a-z]{3,20})$/i', $v) === 1,
            'align' => in_array(strtolower($v), ['left', 'center', 'right', 'justify', 'top', 'middle', 'bottom'], true),
            'valign' => in_array(strtolower($v), ['top', 'middle', 'bottom', 'baseline'], true),
            'class' => preg_match('/^[A-Za-z0-9 _-]{0,300}$/', $valoare) === 1,
            'id', 'name' => preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,100}$/', $v) === 1,
            'role' => preg_match('/^[a-z]{1,30}$/', $v) === 1,
            'aria-hidden' => in_array($v, ['true', 'false'], true),
            'dir' => in_array(strtolower($v), ['ltr', 'rtl', 'auto'], true),
            'nowrap' => true,
            'type', 'scope', 'lang' => preg_match('/^[A-Za-z0-9 _-]{0,40}$/', $v) === 1,
            default => mb_strlen($valoare) <= 500, // title, alt, face, aria-label: text, ieșit scăpat
        };
    }

    /** Un link: http(s), mailto, tel, o cale („/…”), un fragment („#…”) sau un {{token}}. */
    private static function adresaLinkBuna(string $adresa): bool
    {
        return $adresa !== '' && HtmlSigur::adresaBuna($adresa, ['http', 'https', 'mailto', 'tel']);
    }

    /** O poză: http(s), „//gazdă/…” sau o cale din site („/uploads/…”, devine adresă completă în email). */
    private static function adresaPozaBuna(string $adresa): bool
    {
        $fara = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $adresa);
        return preg_match('#^(https?://|//|/)[^\s"\'<>]*$#i', $fara) === 1 || preg_match('#^\{\{[a-z0-9_]+\}\}$#i', $fara) === 1;
    }

    /** Căile din site („/magazin”, „//gazdă/…”) devin adrese complete: în email nu există „site-ul curent”. */
    private static function adreseComplete(DOMElement $radacina, string $baza): void
    {
        foreach (array_merge([$radacina], self::elemente($radacina, '*')) as $el) {
            foreach (['href', 'src', 'background'] as $atribut) {
                if (!$el->hasAttribute($atribut)) {
                    continue;
                }
                $v = trim($el->getAttribute($atribut));
                if (str_starts_with($v, '//')) {
                    $el->setAttribute($atribut, 'https:' . $v);
                } elseif (str_starts_with($v, '/')) {
                    $el->setAttribute($atribut, $baza . $v);
                }
            }
            if ($el->hasAttribute('style') && str_contains($el->getAttribute('style'), 'url(')) {
                $el->setAttribute('style', self::urlCssComplete($el->getAttribute('style'), $baza));
            }
        }
    }

    /** url(/cale) și url(//gazdă/…) din CSS devin adrese complete. */
    private static function urlCssComplete(string $css, string $baza): string
    {
        return (string) preg_replace_callback('#url\(\s*(["\']?)(//|/)#i', static fn (array $m): string => 'url(' . $m[1] . ($m[2] === '//' ? 'https://' : $baza . '/'), $css);
    }

    // ------------------------------------------------------------------ CSS

    /**
     * Textul unui `<style>` de salvat: neschimbat dacă n-are nimic nesigur; altfel rescris din reguli, fără ce e nesigur.
     *
     * @param list<string> $raport
     */
    private static function curataCss(string $css, array &$raport): string
    {
        $reguli = self::parseazaCss($css);
        $sigur = !str_contains($css, '<');
        $curate = self::filtreazaReguli($reguli, $sigur, $raport);
        return $sigur ? $css : self::scrieReguli($curate);
    }

    /**
     * @param list<array<string, mixed>> $reguli
     * @param list<string> $raport
     * @return list<array<string, mixed>>
     */
    private static function filtreazaReguli(array $reguli, bool &$sigur, array &$raport): array
    {
        $rez = [];
        foreach ($reguli as $r) {
            if ($r['tip'] === 'instr') {
                if (in_array($r['nume'], ['import'], true)) {
                    $raport[] = self::SCOS_CSS;
                }
                $sigur = $sigur && $r['nume'] === 'charset';
                continue;
            }
            if ($r['tip'] === 'grup') {
                if (!self::preludeBun((string) $r['prelude'])) {
                    $sigur = false;
                    continue;
                }
                $r['reguli'] = self::filtreazaReguli($r['reguli'], $sigur, $raport);
                $rez[] = $r;
                continue;
            }
            if ($r['tip'] === 'at') {
                if (!in_array($r['nume'], ['font-face', 'page', 'keyframes', '-webkit-keyframes'], true) || !self::preludeBun((string) $r['prelude'])) {
                    $sigur = false;
                    continue;
                }
                if (in_array($r['nume'], ['font-face', 'page'], true)) {
                    $bune = self::filtreazaDeclaratii($r['decl'], [], $raport);
                    $sigur = $sigur && count($bune) === count($r['decl']);
                    $r['decl'] = $bune;
                } elseif (preg_match('/<|expression\(|javascript:|vbscript:|url\(/i', self::decodeazaCss((string) $r['brut'])) === 1) {
                    $sigur = false;
                    continue;
                }
                $rez[] = $r;
                continue;
            }
            if (str_contains((string) $r['sel'], '<') || trim((string) $r['sel']) === '') {
                $sigur = false;
                continue;
            }
            $bune = self::filtreazaDeclaratii($r['decl'], [], $raport);
            $sigur = $sigur && count($bune) === count($r['decl']);
            $r['decl'] = $bune;
            $rez[] = $r;
        }
        return $rez;
    }

    /** @param list<array<string, mixed>> $reguli */
    private static function scrieReguli(array $reguli): string
    {
        $css = '';
        foreach ($reguli as $r) {
            if ($r['tip'] === 'grup') {
                $interior = self::scrieReguli($r['reguli']);
                if ($interior !== '') {
                    $css .= '@' . $r['nume'] . ' ' . $r['prelude'] . '{' . $interior . '}';
                }
            } elseif ($r['tip'] === 'at') {
                $css .= '@' . $r['nume'] . ($r['prelude'] !== '' ? ' ' . $r['prelude'] : '') . '{'
                    . (in_array($r['nume'], ['font-face', 'page'], true) ? self::scrieDeclaratii($r['decl']) : trim((string) $r['brut'])) . '}';
            } elseif ($r['tip'] === 'regula' && $r['decl'] !== []) {
                $css .= trim((string) $r['sel']) . '{' . self::scrieDeclaratii($r['decl']) . '}';
            }
        }
        return $css;
    }

    /** O condiție de @media / @supports fără nimic ciudat (doar litere, cifre, paranteze pereche, „:”, „,”, „.”, „-”, „/”, „%”). */
    private static function preludeBun(string $prelude): bool
    {
        return preg_match('#^[a-zA-Z0-9\s(),:.\-/%]*$#', $prelude) === 1 && self::echilibrat($prelude);
    }

    /**
     * Ghilimelele închise (pe același rând), parantezele ( ) și [ ] în perechi, fără „\” la sfârșit și fără „/*” în afara unui șir.
     * Altfel browserul ar citi restul CSS-ului (regulile celorlalte blocuri, „}”-urile lor) ca parte din acest șir, din această
     * paranteză sau dintr-un comentariu.
     */
    private static function echilibrat(string $s): bool
    {
        $deschise = '';
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '\\') {
                if (++$i >= $n) {
                    return false;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                for ($i++; $i < $n && $s[$i] !== $c; $i++) {
                    if ($s[$i] === "\n" || $s[$i] === "\r" || $s[$i] === "\f" || ($s[$i] === '\\' && ++$i >= $n)) {
                        return false;
                    }
                }
                if ($i >= $n) {
                    return false;
                }
                continue;
            }
            if ($c === '/' && ($s[$i + 1] ?? '') === '*') {
                return false;
            }
            if ($c === '(' || $c === '[') {
                $deschise .= $c;
            } elseif ($c === ')' || $c === ']') {
                if ($deschise === '' || $deschise[-1] !== ($c === ')' ? '(' : '[')) {
                    return false;
                }
                $deschise = substr($deschise, 0, -1);
            }
        }
        return $deschise === '';
    }

    /**
     * Atributul `style` curățat: neschimbat dacă toate declarațiile sunt sigure, altfel doar cele sigure.
     *
     * @param list<string> $raport
     */
    private static function curataDeclaratiiText(string $text, array &$raport): string
    {
        $toate = self::declaratii(self::faraComentarii($text));
        $bune = self::filtreazaDeclaratii($toate, [], $raport);
        if (count($bune) === count($toate) && !str_contains($text, '/*') && !str_contains($text, '<')) {
            return trim($text);
        }
        return self::scrieDeclaratii($bune);
    }

    /**
     * Declarațiile sigure ale unui text de stil, cu variabilele înlocuite.
     *
     * @param array<string, string> $variabile
     * @param list<string> $raport
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    private static function declaratiiSigure(string $text, array $variabile, array &$raport): array
    {
        return self::filtreazaDeclaratii(self::declaratii(self::faraComentarii($text)), $variabile, $raport);
    }

    /**
     * @param list<array{0: string, 1: string, 2: bool}> $declaratii
     * @param array<string, string> $variabile
     * @param list<string> $raport
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    private static function filtreazaDeclaratii(array $declaratii, array $variabile, array &$raport): array
    {
        $bune = [];
        foreach ($declaratii as [$prop, $valoare, $important]) {
            if ($variabile !== [] && str_contains($valoare, 'var(')) {
                $valoare = self::inlocuiesteVariabile($valoare, $variabile);
            }
            if (self::mutaPesteEmail($prop, $valoare)) {
                $raport[] = self::SCOS_POZITIE;
                continue;
            }
            if (!self::declaratieSigura($prop, $valoare)) {
                if (in_array($prop, ['behavior', '-moz-binding', '-ms-behavior'], true) || preg_match('/expression\(|javascript:|vbscript:|url\(|@import/i',
                    (string) preg_replace('/[\x00-\x20\x7f]+/', '', self::decodeazaCss($valoare))) === 1) {
                    $raport[] = self::SCOS_CSS;
                }
                continue;
            }
            $bune[] = [$prop, $valoare, $important];
        }
        return $bune;
    }

    /** Declarația care ar muta blocul peste restul emailului (vezi `PROPRIETATI_POZITIE`). */
    private static function mutaPesteEmail(string $prop, string $valoare): bool
    {
        $baza = (string) preg_replace('/^-(?:webkit|moz|ms|o)-/', '', $prop);
        $decodat = trim((string) preg_replace('/\s+/', ' ', strtolower(self::decodeazaCss($valoare))));
        if ($baza === 'position') {
            return !in_array($decodat, ['static', 'relative'], true);
        }
        if (in_array($baza, self::PROPRIETATI_POZITIE, true)) {
            return true;
        }
        return str_starts_with($baza, 'margin') && preg_match('/(^|[\s(,])-\s*[\d.]/', $decodat) === 1;
    }

    private static function declaratieSigura(string $prop, string $valoare): bool
    {
        if (self::mutaPesteEmail($prop, $valoare)) {
            return false;
        }
        if (preg_match('/^(-?[a-z][a-z0-9-]*|--[A-Za-z0-9_-]+)$/', $prop) !== 1 || trim($valoare) === '') {
            return false;
        }
        if (in_array($prop, ['behavior', '-moz-binding', '-ms-behavior', 'binding'], true) || strpbrk($valoare, '<{};') !== false
            || !self::echilibrat($valoare)) {
            return false;
        }
        $decodat = strtolower(self::decodeazaCss($valoare));
        $compact = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $decodat);
        foreach (['expression(', 'javascript:', 'vbscript:', '@import', 'image-set(', '-moz-element(', 'element('] as $rau) {
            if (str_contains($compact, $rau)) {
                return false;
            }
        }
        if (str_contains($compact, 'url(')) {
            if (preg_match_all('/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)"\']*))\s*\)/i', $decodat, $m, PREG_SET_ORDER) !== substr_count($compact, 'url(')) {
                return false;
            }
            foreach ($m as $u) {
                $adresa = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $u[1] . ($u[2] ?? '') . ($u[3] ?? ''));
                if (preg_match('#^(https?://|//|/(?!/))#i', $adresa) !== 1) {
                    return false;
                }
            }
        }
        return true;
    }

    /** CSS-ul cu escape-urile („\65 xpression”, „\:”) desfăcute: doar pentru verificare, nu pentru scris. */
    private static function decodeazaCss(string $css): string
    {
        return (string) preg_replace_callback('/\\\\(?:([0-9a-fA-F]{1,6})\s?|(.))/su', static function (array $m): string {
            if (($m[1] ?? '') !== '') {
                $cod = (int) hexdec($m[1]);
                return $cod > 0 && $cod <= 0x10FFFF && ($cod < 0xD800 || $cod > 0xDFFF) ? (string) mb_chr($cod, 'UTF-8') : '';
            }
            return (string) ($m[2] ?? '');
        }, $css);
    }

    /** @param list<array{0: string, 1: string, 2: bool}> $declaratii */
    private static function scrieDeclaratii(array $declaratii): string
    {
        $bucati = [];
        foreach ($declaratii as [$prop, $valoare, $important]) {
            $bucati[] = $prop . ':' . $valoare . ($important ? ' !important' : '');
        }
        return implode(';', $bucati);
    }

    private static function faraComentarii(string $css): string
    {
        if (!str_contains($css, '/*')) {
            return $css;
        }
        $rez = '';
        $n = strlen($css);
        for ($i = 0; $i < $n; $i++) {
            $c = $css[$i];
            if ($c === '\\') {
                // Un caracter scăpat (`\"`, `\/`) nu deschide un șir și nu începe un comentariu, ca în browser.
                $rez .= substr($css, $i, 2);
                $i++;
                continue;
            }
            if ($c === '"' || $c === "'") {
                $capat = self::sfarsitSir($css, $i, $n);
                $rez .= substr($css, $i, $capat - $i + 1);
                $i = $capat;
                continue;
            }
            if ($c === '/' && ($css[$i + 1] ?? '') === '*') {
                $inchis = strpos($css, '*/', $i + 2);
                $i = $inchis === false ? $n : $inchis + 1;
                $rez .= ' ';
                continue;
            }
            $rez .= $c;
        }
        return $rez;
    }

    /** Poziția ghilimelei de închidere a unui șir care începe la $i (sau ultimul caracter, dacă nu se închide). */
    private static function sfarsitSir(string $s, int $i, int $n): int
    {
        $q = $s[$i];
        for ($j = $i + 1; $j < $n; $j++) {
            if ($s[$j] === '\\') {
                $j++;
                continue;
            }
            if ($s[$j] === $q || $s[$j] === "\n") {
                return $j;
            }
        }
        return $n - 1;
    }

    /**
     * Regulile unui text CSS: `regula` (sel, decl), `grup` (@media / @supports: prelude, reguli), `at` (@font-face, @page,
     * @keyframes…: prelude, decl, brut) și `instr` (@import, @charset…).
     *
     * @return list<array<string, mixed>>
     */
    private static function parseazaCss(string $css): array
    {
        $css = str_replace(['<!--', '-->'], ' ', self::faraComentarii($css));
        $i = 0;
        return self::reguli($css, $i, strlen($css), 0);
    }

    /** @return list<array<string, mixed>> */
    private static function reguli(string $s, int &$i, int $n, int $adancime): array
    {
        $rez = [];
        while ($i < $n) {
            $i += strspn($s, " \t\r\n\f", $i);
            if ($i >= $n) {
                break;
            }
            if ($s[$i] === '}') {
                $i++;
                if ($adancime > 0) {
                    return $rez;
                }
                continue;
            }
            if ($s[$i] === '@' && preg_match('/\G@(-?[a-zA-Z][a-zA-Z0-9-]*)/', $s, $m, 0, $i) === 1) {
                $nume = strtolower($m[1]);
                $i += strlen($m[0]);
                $prelude = trim(self::panaLa($s, $i, $n, '{;'));
                if ($i >= $n) {
                    break;
                }
                if ($s[$i] === ';') {
                    $i++;
                    $rez[] = ['tip' => 'instr', 'nume' => $nume, 'prelude' => $prelude];
                    continue;
                }
                $i++;
                if (in_array($nume, ['media', 'supports'], true) && $adancime < 4) {
                    $rez[] = ['tip' => 'grup', 'nume' => $nume, 'prelude' => $prelude, 'reguli' => self::reguli($s, $i, $n, $adancime + 1)];
                } else {
                    $brut = self::bloc($s, $i, $n);
                    $rez[] = ['tip' => 'at', 'nume' => $nume, 'prelude' => $prelude, 'decl' => self::declaratii($brut), 'brut' => $brut];
                }
                continue;
            }
            $selector = self::panaLa($s, $i, $n, '{;}');
            if ($i >= $n) {
                break;
            }
            if ($s[$i] === '}') {
                continue;
            }
            $i++;
            if ($s[$i - 1] === ';') {
                continue;
            }
            $rez[] = ['tip' => 'regula', 'sel' => trim($selector), 'decl' => self::declaratii(self::bloc($s, $i, $n))];
        }
        return $rez;
    }

    /** Textul până la unul dintre caracterele date, în afara șirurilor și a parantezelor; $i rămâne pe acel caracter. */
    private static function panaLa(string $s, int &$i, int $n, string $capete): string
    {
        $start = $i;
        $paranteze = 0;
        for (; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '\\') {
                $i++;
                continue;
            }
            if ($c === '"' || $c === "'") {
                $i = self::sfarsitSir($s, $i, $n);
                continue;
            }
            if ($c === '(' || $c === '[') {
                $paranteze++;
            } elseif (($c === ')' || $c === ']') && $paranteze > 0) {
                $paranteze--;
            } elseif ($paranteze === 0 && str_contains($capete, $c)) {
                break;
            }
        }
        return substr($s, $start, min($i, $n) - $start);
    }

    /** Conținutul unui bloc {…} (de după „{” până la „}”-ul lui); $i rămâne după „}”. */
    private static function bloc(string $s, int &$i, int $n): string
    {
        $start = $i;
        $adancime = 1;
        for (; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '\\') {
                $i++;
                continue;
            }
            if ($c === '"' || $c === "'") {
                $i = self::sfarsitSir($s, $i, $n);
                continue;
            }
            if ($c === '{') {
                $adancime++;
            } elseif ($c === '}' && --$adancime === 0) {
                $text = substr($s, $start, $i - $start);
                $i++;
                return $text;
            }
        }
        return substr($s, $start);
    }

    /**
     * Declarațiile unui bloc: [proprietatea (litere mici), valoarea, !important].
     *
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    private static function declaratii(string $text): array
    {
        $rez = [];
        $n = strlen($text);
        $i = 0;
        while ($i < $n) {
            $bucata = self::panaLa($text, $i, $n, ';');
            $i++;
            $doua = strpos($bucata, ':');
            if ($doua === false) {
                continue;
            }
            $prop = strtolower(trim(substr($bucata, 0, $doua)));
            if (str_starts_with($prop, '--')) {
                $prop = trim(substr($bucata, 0, $doua));
            }
            $valoare = trim(substr($bucata, $doua + 1));
            $important = false;
            if (preg_match('/\s*!\s*important\s*$/i', $valoare, $m) === 1) {
                $important = true;
                $valoare = rtrim(substr($valoare, 0, -strlen($m[0])));
            }
            if ($prop !== '' && $valoare !== '') {
                $rez[] = [$prop, $valoare, $important];
            }
        }
        return $rez;
    }

    /**
     * Variabilele CSS (--nume) din regulile pentru :root, html sau body.
     *
     * @param list<array<string, mixed>> $reguli
     * @return array<string, string>
     */
    private static function variabile(array $reguli): array
    {
        $vars = [];
        foreach ($reguli as $r) {
            if ($r['tip'] !== 'regula') {
                continue;
            }
            $selectori = array_map(static fn (string $s): string => strtolower(trim($s)), self::imparteSelectori((string) $r['sel']));
            if (array_diff($selectori, [':root', 'html', 'body']) !== []) {
                continue;
            }
            foreach ($r['decl'] as [$prop, $valoare]) {
                if (str_starts_with($prop, '--')) {
                    $vars[$prop] = $valoare;
                }
            }
        }
        foreach ($vars as $nume => $valoare) {
            $vars[$nume] = self::inlocuiesteVariabile($valoare, $vars);
        }
        return $vars;
    }

    /** @param array<string, string> $vars */
    private static function inlocuiesteVariabile(string $valoare, array $vars): string
    {
        for ($k = 0; $k < 4 && str_contains($valoare, 'var('); $k++) {
            $valoare = (string) preg_replace_callback('/var\(\s*(--[A-Za-z0-9_-]+)\s*(?:,\s*((?:[^()]|\([^()]*\))*))?\)/', static function (array $m) use ($vars): string {
                return $vars[$m[1]] ?? trim((string) ($m[2] ?? ''));
            }, $valoare);
        }
        return $valoare;
    }

    /** @return list<string> */
    private static function imparteSelectori(string $selectori): array
    {
        $rez = [];
        $n = strlen($selectori);
        $i = 0;
        while ($i < $n) {
            $bucata = trim(self::panaLa($selectori, $i, $n, ','));
            $i++;
            if ($bucata !== '') {
                $rez[] = $bucata;
            }
        }
        return $rez;
    }

    // ------------------------------------------------------------------ stilurile puse pe elemente

    /**
     * Pune regulile simple pe elemente și întoarce CSS-ul care rămâne (prefixat cu clasa blocului).
     *
     * @param list<array<string, mixed>> $reguli
     * @param array<string, string> $variabile
     * @param list<string> $nepuse
     * @param list<string> $raport
     */
    private static function puneStiluri(array $reguli, DOMElement $invelis, array $variabile, string $clasa, array &$nepuse, array &$raport): string
    {
        $intrari = [];
        $ramas = '';
        $ordine = 0;
        foreach ($reguli as $r) {
            if ($r['tip'] === 'instr') {
                if ($r['nume'] === 'import') {
                    $raport[] = self::SCOS_CSS;
                }
                continue;
            }
            if ($r['tip'] === 'grup') {
                if (!self::preludeBun((string) $r['prelude'])) {
                    continue;
                }
                $interior = self::cssRamas($r['reguli'], $clasa, $variabile, $nepuse, $raport, true);
                if ($interior !== '') {
                    $ramas .= '@' . $r['nume'] . ' ' . trim((string) preg_replace('/\s+/', ' ', (string) $r['prelude'])) . '{' . $interior . '}';
                    $nepuse[] = '@' . $r['nume'] . ' ' . trim((string) preg_replace('/\s+/', ' ', (string) $r['prelude']));
                }
                continue;
            }
            if ($r['tip'] === 'at') {
                if ($r['nume'] === 'font-face') {
                    $decl = self::filtreazaDeclaratii($r['decl'], [], $raport);
                    if ($decl !== []) {
                        $ramas .= '@font-face{' . self::scrieDeclaratii($decl) . '}';
                        $nepuse[] = '@font-face';
                    }
                }
                continue;
            }
            $decl = array_values(array_filter(self::filtreazaDeclaratii($r['decl'], $variabile, $raport),
                static fn (array $d): bool => !str_starts_with($d[0], '--')));
            if ($decl === []) {
                continue;
            }
            $nesimpli = [];
            foreach (self::imparteSelectori((string) $r['sel']) as $sel) {
                $citit = self::selectorSimplu($sel);
                if ($citit === false) {
                    continue;
                }
                if ($citit === null) {
                    $nesimpli[] = $sel;
                    continue;
                }
                $intrari[] = ['spec' => $citit['spec'], 'ordine' => $ordine++, 'compuse' => $citit['compuse'], 'comb' => $citit['comb'], 'decl' => $decl];
            }
            if ($nesimpli !== []) {
                $ramas .= self::cssRamas([['tip' => 'regula', 'sel' => implode(',', $nesimpli), 'decl' => $r['decl']]], $clasa, $variabile, $nepuse, $raport);
            }
        }
        if ($intrari !== []) {
            usort($intrari, static fn (array $a, array $b): int => [$a['spec'], $a['ordine']] <=> [$b['spec'], $b['ordine']]);
            // Indexul după ultimul compus (id, clasă, etichetă): fiecare element încearcă doar regulile care i s-ar putea potrivi.
            $index = [];
            foreach ($intrari as $k => $e) {
                $ultim = $e['compuse'][count($e['compuse']) - 1];
                $cheie = $ultim['iduri'] !== [] ? 'id:' . $ultim['iduri'][0]
                    : ($ultim['clase'] !== [] ? 'cl:' . $ultim['clase'][0] : (in_array($ultim['tag'], ['', '*'], true) ? '*' : 'tag:' . $ultim['tag']));
                $index[$cheie][] = $k;
            }
            // Cel mult VERIFICARI_MAXIME perechi (element, regulă): un cod cu mii de reguli pentru mii de elemente (`*{…}` repetat)
            // ar ține randarea minute întregi; peste prag, elementele rămase nu mai primesc stiluri din <style>.
            $verificari = 0;
            foreach (array_merge([$invelis], self::elemente($invelis, '*')) as $el) {
                $chei = ['*', 'tag:' . ($el === $invelis ? 'body' : strtolower($el->nodeName))];
                if ($el->hasAttribute('id')) {
                    $chei[] = 'id:' . $el->getAttribute('id');
                }
                foreach (preg_split('/\s+/', trim($el->getAttribute('class'))) ?: [] as $cl) {
                    $chei[] = 'cl:' . $cl;
                }
                $alese = [];
                foreach (array_unique($chei) as $cheie) {
                    foreach ($index[$cheie] ?? [] as $k) {
                        $alese[$k] = true;
                    }
                }
                $verificari += count($alese);
                if ($verificari > self::VERIFICARI_MAXIME) {
                    break;
                }
                if ($alese !== []) {
                    ksort($alese);
                    self::aplica($el, $invelis, array_map(static fn (int $k): array => $intrari[$k], array_keys($alese)));
                }
            }
        }
        return $ramas;
    }

    /**
     * Regulile care rămân în <style>: fiecare selector prefixat cu clasa blocului, declarațiile cu !important.
     *
     * @param list<array<string, mixed>> $reguli
     * @param array<string, string> $variabile
     * @param list<string> $nepuse
     * @param list<string> $raport
     * @param bool $inGrup într-un @media / @supports (atunci în $nepuse intră doar condiția lui)
     */
    private static function cssRamas(array $reguli, string $clasa, array $variabile, array &$nepuse, array &$raport, bool $inGrup = false): string
    {
        $css = '';
        foreach ($reguli as $r) {
            if ($r['tip'] === 'grup' && self::preludeBun((string) $r['prelude'])) {
                $interior = self::cssRamas($r['reguli'], $clasa, $variabile, $nepuse, $raport, true);
                if ($interior !== '') {
                    $css .= '@' . $r['nume'] . ' ' . trim((string) preg_replace('/\s+/', ' ', (string) $r['prelude'])) . '{' . $interior . '}';
                }
                continue;
            }
            if ($r['tip'] !== 'regula') {
                continue;
            }
            $decl = [];
            foreach (self::filtreazaDeclaratii($r['decl'], $variabile, $raport) as [$prop, $valoare]) {
                if (!str_starts_with($prop, '--')) {
                    $decl[] = [$prop, $valoare, true];
                }
            }
            $selectori = [];
            foreach (self::imparteSelectori((string) $r['sel']) as $sel) {
                $prefixat = self::prefixeaza($sel, $clasa);
                if ($prefixat !== null) {
                    $selectori[] = $prefixat;
                    if (!$inGrup) {
                        $nepuse[] = trim((string) preg_replace('/\s+/', ' ', $sel));
                    }
                }
            }
            if ($decl !== [] && $selectori !== []) {
                $css .= implode(',', $selectori) . '{' . self::scrieDeclaratii($decl) . '}';
            }
        }
        return $css;
    }

    /** Selectorul limitat la bloc: `body` / `html` / `:root` devin clasa blocului, orice alt selector stă în ea. */
    private static function prefixeaza(string $selector, string $clasa): ?string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', $selector));
        if ($s === '' || strpbrk($s, '<{};@') !== false || !self::echilibrat($s)) {
            return null;
        }
        $s = (string) preg_replace('/^:root(?![-\w])/i', 'html', $s);
        if (preg_match('/^html\s*(?:>\s*)?body(?![-\w])/i', $s, $m) === 1 || preg_match('/^(?:html|body)(?![-\w])/i', $s, $m) === 1) {
            return '.' . $clasa . substr($s, strlen($m[0]));
        }
        return '.' . $clasa . ' ' . $s;
    }

    /**
     * Un selector simplu, citit: compușii (eticheta, clasele, id-urile, atributele), combinatorii („ ” sau „>”) și specificitatea.
     * null = nu e simplu (rămâne în <style>); false = nu se potrivește niciodată în bloc (body / html la mijloc).
     *
     * @return array{compuse: list<array{tag: string, clase: list<string>, iduri: list<string>, atribute: list<array{0: string, 1: ?string}>}>, comb: list<string>, spec: int}|false|null
     */
    private static function selectorSimplu(string $selector): array|false|null
    {
        $s = trim((string) preg_replace('/^\s*:root(?![-\w])/i', 'html', $selector));
        $n = strlen($s);
        $compuse = [];
        $comb = [''];
        $curent = null;
        $i = 0;
        $asteptat = '';
        while ($i < $n) {
            $c = $s[$i];
            if (ctype_space($c) || $c === '>') {
                $spatiu = strspn($s, " \t\r\n\f", $i);
                $i += $spatiu;
                $legatura = ' ';
                if ($i < $n && $s[$i] === '>') {
                    $legatura = '>';
                    $i++;
                    $i += strspn($s, " \t\r\n\f", $i);
                }
                if ($curent === null) {
                    return null;
                }
                $compuse[] = $curent;
                $curent = null;
                $asteptat = $legatura;
                continue;
            }
            if ($curent === null) {
                if ($compuse !== []) {
                    $comb[] = $asteptat;
                }
                $curent = ['tag' => '', 'clase' => [], 'iduri' => [], 'atribute' => []];
                if ($c === '*') {
                    $curent['tag'] = '*';
                    $i++;
                    continue;
                }
                if (preg_match('/\G[a-zA-Z][a-zA-Z0-9-]*/', $s, $m, 0, $i) === 1) {
                    $curent['tag'] = strtolower($m[0]);
                    $i += strlen($m[0]);
                    continue;
                }
            }
            if ($c === '.' && preg_match('/\G\.(-?[_a-zA-Z][_a-zA-Z0-9-]*)/', $s, $m, 0, $i) === 1) {
                $curent['clase'][] = $m[1];
                $i += strlen($m[0]);
                continue;
            }
            if ($c === '#' && preg_match('/\G#(-?[_a-zA-Z][_a-zA-Z0-9-]*)/', $s, $m, 0, $i) === 1) {
                $curent['iduri'][] = $m[1];
                $i += strlen($m[0]);
                continue;
            }
            if ($c === '[' && preg_match('/\G\[\s*([a-zA-Z_][-a-zA-Z0-9_]*)\s*(?:=\s*(?:"([^"]*)"|\'([^\']*)\'|([-_a-zA-Z0-9]+))\s*)?\]/', $s, $m, 0, $i) === 1) {
                $valoare = isset($m[2]) ? ($m[2] . ($m[3] ?? '') . ($m[4] ?? '')) : null;
                $curent['atribute'][] = [strtolower($m[1]), $valoare];
                $i += strlen($m[0]);
                continue;
            }
            return null; // pseudo-clase, +, ~, escape-uri, atribute cu ^= *= …
        }
        if ($curent === null) {
            return null;
        }
        $compuse[] = $curent;
        // html body p → body p; html singur = body; body sau html mai încolo nu se potrivesc niciodată în bloc.
        if (count($compuse) > 1 && $compuse[0]['tag'] === 'html' && $compuse[0]['clase'] === [] && $compuse[0]['iduri'] === [] && $compuse[0]['atribute'] === []) {
            array_shift($compuse);
            array_shift($comb);
            $comb[0] = '';
        }
        if ($compuse[0]['tag'] === 'html') {
            $compuse[0]['tag'] = 'body';
        }
        foreach ($compuse as $k => $compus) {
            if ($k > 0 && in_array($compus['tag'], ['html', 'body'], true)) {
                return false;
            }
        }
        $iduri = $clase = $etichete = 0;
        foreach ($compuse as $compus) {
            $iduri += count($compus['iduri']);
            $clase += count($compus['clase']) + count($compus['atribute']);
            $etichete += $compus['tag'] !== '' && $compus['tag'] !== '*' ? 1 : 0;
        }
        return ['compuse' => $compuse, 'comb' => $comb, 'spec' => min(99, $iduri) * 10000 + min(99, $clase) * 100 + min(99, $etichete)];
    }

    /**
     * Stilul unui element: declarațiile regulilor care i se potrivesc, în ordinea cascadei, apoi stilul lui (care câștigă,
     * în afara unei reguli !important), apoi regulile !important.
     *
     * @param list<array<string, mixed>> $intrari
     */
    private static function aplica(DOMElement $el, DOMElement $invelis, array $intrari): void
    {
        $din = [];
        foreach ($intrari as $e) {
            $memo = [];
            if (!self::potriveste($e['compuse'], $e['comb'], count($e['compuse']) - 1, $el, $invelis, $memo)) {
                continue;
            }
            foreach ($e['decl'] as [$prop, $valoare, $important]) {
                if (isset($din[$prop]) && $din[$prop][1] && !$important) {
                    continue;
                }
                unset($din[$prop]);
                $din[$prop] = [$valoare, $important];
            }
        }
        if ($din === []) {
            return;
        }
        $neutil = [];
        $propriu = self::declaratiiSigure($el->getAttribute('style'), [], $neutil);
        $proprii = [];
        foreach ($propriu as [$prop, , $important]) {
            $proprii[$prop] = $important;
        }
        $normale = $importante = $pastrate = [];
        foreach ($din as $prop => [$valoare, $important]) {
            if ($important) {
                if (($proprii[$prop] ?? false) !== true) {
                    $importante[] = [$prop, $valoare, true];
                }
            } elseif (!array_key_exists($prop, $proprii)) {
                $normale[] = [$prop, $valoare, false];
            }
        }
        foreach ($propriu as [$prop, $valoare, $important]) {
            if (!$important && isset($din[$prop]) && $din[$prop][1]) {
                continue;
            }
            $pastrate[] = [$prop, $valoare, $important];
        }
        $el->setAttribute('style', self::scrieDeclaratii(array_merge($normale, $pastrate, $importante)));
    }

    /**
     * Rezultatul pentru (compusul k, elementul) se ține minte ($memo): fără el, un selector cu mulți descendenți („span div div div
     * div div p”) peste câteva zeci de div-uri unul în altul încerca toate combinațiile de strămoși (minute întregi la randare).
     *
     * @param list<array<string, mixed>> $compuse @param list<string> $comb @param array<string, bool> $memo
     */
    private static function potriveste(array $compuse, array $comb, int $k, DOMElement $el, DOMElement $invelis, array &$memo): bool
    {
        $cheie = $k . ':' . spl_object_id($el);
        if (isset($memo[$cheie])) {
            return $memo[$cheie];
        }
        if (!self::compusPotrivit($compuse[$k], $el, $el === $invelis)) {
            return $memo[$cheie] = false;
        }
        if ($k === 0) {
            return $memo[$cheie] = true;
        }
        if ($el === $invelis) {
            return $memo[$cheie] = false;
        }
        $parinte = $el->parentNode;
        if ($comb[$k] === '>') {
            return $memo[$cheie] = $parinte instanceof DOMElement && self::potriveste($compuse, $comb, $k - 1, $parinte, $invelis, $memo);
        }
        for ($a = $parinte; $a instanceof DOMElement; $a = $a->parentNode) {
            if (self::potriveste($compuse, $comb, $k - 1, $a, $invelis, $memo)) {
                return $memo[$cheie] = true;
            }
            if ($a === $invelis) {
                break;
            }
        }
        return $memo[$cheie] = false;
    }

    /** @param array{tag: string, clase: list<string>, iduri: list<string>, atribute: list<array{0: string, 1: ?string}>} $compus */
    private static function compusPotrivit(array $compus, DOMElement $el, bool $eInvelis): bool
    {
        $tag = $eInvelis ? 'body' : strtolower($el->nodeName);
        if ($compus['tag'] !== '' && $compus['tag'] !== '*' && $compus['tag'] !== $tag) {
            return false;
        }
        foreach ($compus['iduri'] as $id) {
            if ($el->getAttribute('id') !== $id) {
                return false;
            }
        }
        if ($compus['clase'] !== []) {
            $clase = preg_split('/\s+/', trim($el->getAttribute('class'))) ?: [];
            foreach ($compus['clase'] as $cl) {
                if (!in_array($cl, $clase, true)) {
                    return false;
                }
            }
        }
        foreach ($compus['atribute'] as [$nume, $valoare]) {
            if (!$el->hasAttribute($nume) || ($valoare !== null && $el->getAttribute($nume) !== $valoare)) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------------ scrierea

    /** @return list<DOMElement> */
    private static function elemente(DOMElement $radacina, string $eticheta): array
    {
        $rez = [];
        foreach ($radacina->getElementsByTagName($eticheta) as $el) {
            $rez[] = $el;
        }
        return $rez;
    }

    private static function puneText(DOMElement $el, string $text): void
    {
        while ($el->firstChild !== null) {
            $el->removeChild($el->firstChild);
        }
        if ($text !== '' && $el->ownerDocument instanceof DOMDocument) {
            $el->appendChild($el->ownerDocument->createTextNode($text));
        }
    }

    private static function scrieCopii(DOMNode $nod): string
    {
        $html = '';
        foreach ($nod->childNodes as $copil) {
            $html .= self::scrieNod($copil);
        }
        return $html;
    }

    private static function scrieNod(DOMNode $nod): string
    {
        if ($nod->nodeType === XML_TEXT_NODE) {
            return str_replace("\u{00A0}", '&nbsp;', htmlspecialchars((string) $nod->nodeValue, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }
        if (!$nod instanceof DOMElement) {
            return '';
        }
        $eticheta = strtolower($nod->nodeName);
        $html = '<' . $eticheta . self::scrieAtribute($nod) . '>';
        if (in_array($eticheta, self::GOALE, true)) {
            // O etichetă goală nu are copii; dacă parserul i-a dat totuși (cod stricat), ei rămân după ea, nu se pierd.
            return $html . self::scrieCopii($nod);
        }
        if ($eticheta === 'style') {
            // CSS-ul curățat nu are „<” (deci nici „</style”).
            return $html . str_replace('<', '\\3c ', $nod->textContent) . '</style>';
        }
        return $html . self::scrieCopii($nod) . '</' . $eticheta . '>';
    }

    private static function scrieAtribute(DOMElement $el): string
    {
        $html = '';
        foreach ($el->attributes as $atribut) {
            $html .= ' ' . strtolower($atribut->nodeName) . '="' . htmlspecialchars((string) $atribut->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        return $html;
    }
}

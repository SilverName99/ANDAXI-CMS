<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\MailPoet;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Corpul unui email al editorului MailPoet (JSON-ul `mailpoet_newsletters.body`: `content` cu containerele și blocurile, `globalStyles`)
 * trecut în blocurile builderului newsletterului (pista J; docs/MAGAZIN-WC.md, „J. Automatizările newsletterului”), ca emailurile
 * automatizărilor să se editeze în admin ca emailurile comenzilor. Blocurile folosite pe site-ul mutat:
 *
 *  - `container`: unul vertical își pune blocurile unul sub altul; unul orizontal cu 2 sau 3 coloane devine un bloc de coloane al
 *    builderului (`columns_2`, `columns_3`), cu o coloană e citit ca unul vertical; fundalul containerului trece pe blocurile lui;
 *  - `text`: paragrafele (cu alinierea lor), titlurile (blocuri text separate, îngroșate, cu mărimea din `globalStyles`), listele
 *    (rânduri cu „•” sau numere), cu etichetele de formatare ale builderului (îngroșat, cursiv, subliniat, tăiat, linkurile, culoarea);
 *  - `image`, `button`, `divider`, `spacer`, `social`: blocurile builderului cu același nume, cu adresele, culorile și mărimile lor;
 *  - `header` și `footer` (linkurile MailPoet „vezi în browser”, dezabonarea, administrarea și adresa firmei): nu se aduc. Subsolul
 *    CMS-ului, cu dezabonarea semnată și datele firmei, e obligatoriu și se pune la trimitere (decizia proprietarului).
 *
 * Codurile scurte cunoscute sunt doar linkurile MailPoet ale abonamentului (`[link:newsletter_view_in_browser_url]`,
 * `[link:subscription_unsubscribe_url]`, `[link:subscription_manage_url]`): un link spre ele dispare cu textul lui. Orice alt bloc
 * (inclusiv `coupon`, decizia proprietarului), orice alt cod scurt și orice etichetă a editorului nou (`[mailpoet/…]`) e NU, cu numele
 * lui: importul nu scrie un email care ar pleca altfel decât pe site-ul de azi.
 */
final class EmailMailPoet
{
    /** Blocurile MailPoet pe care convertorul le știe. */
    public const BLOCURI = ['container', 'text', 'image', 'button', 'divider', 'spacer', 'social', 'header', 'footer'];

    /** Codurile scurte cunoscute: linkurile abonamentului, scoase din email (subsolul CMS-ului le are). */
    public const CODURI = ['link:newsletter_view_in_browser_url', 'link:subscription_unsubscribe_url', 'link:subscription_manage_url'];

    /** Rețelele sociale ale blocului `social` al builderului (NewsletterService::renderBlock). */
    private const RETELE = ['facebook' => 'facebook', 'instagram' => 'instagram', 'twitter' => 'twitter', 'x' => 'twitter', 'linkedin' => 'linkedin',
        'youtube' => 'youtube', 'tiktok' => 'tiktok', 'pinterest' => 'pinterest'];

    /** Lățimea conținutului unui email MailPoet (px), pentru lățimea pozelor în procente. */
    private const LATIME = 660;

    /** @var list<array<string, mixed>> blocurile builderului */
    public array $blocuri = [];
    /** @var list<string> NU-urile: blocurile și codurile necunoscute */
    public array $probleme = [];
    /** @var list<string> ce s-a lăsat deoparte, cu numărul */
    public array $avertismente = [];
    /** Câte blocuri `header` / `footer` ale MailPoet s-au scos. */
    public int $scoase = 0;

    /** @var array<string, mixed> stilurile globale ale emailului (`globalStyles`) */
    private array $stiluri = [];
    /** @var array<string, int> */
    private array $necunoscute = [];
    /** @var array<string, int> */
    private array $coduriNecunoscute = [];
    private int $reteleSarite = 0;
    private int $pozeInText = 0;
    /** @var array<string, int> adresele de link pe care importul nu le aduce, după felul lor (schema, sau „fără schemă”) */
    private array $adreseNesigure = [];

    /** Convertește corpul unui email (textul JSON din `body`); un corp gol dă un email fără blocuri. */
    public static function converteste(mixed $corp): self
    {
        $e = new self();
        $v = is_string($corp) && trim($corp) !== '' ? json_decode($corp, true) : (is_array($corp) ? $corp : null);
        if ($corp !== null && $corp !== '' && !is_array($v)) {
            $e->probleme[] = 'corpul editorului nu e un JSON citibil';
            return $e;
        }
        $v = is_array($v) ? $v : [];
        $e->stiluri = is_array($v['globalStyles'] ?? null) ? $v['globalStyles'] : [];
        $continut = is_array($v['content'] ?? null) ? $v['content'] : null;
        if ($continut !== null) {
            $fundal = self::culoare($e->stiluri['wrapper']['backgroundColor'] ?? null) ?? '#ffffff';
            $e->blocuri = $e->bloc($continut, $fundal, true);
        }
        foreach ($e->necunoscute as $tip => $n) {
            $e->probleme[] = $tip === 'coupon'
                ? 'blocul „coupon” (codul de reducere al MailPoet; ' . $n . '), pe care importul nu-l aduce (decizia proprietarului)'
                : 'blocul MailPoet necunoscut „' . $tip . '” (' . $n . ')';
        }
        if ($e->coduriNecunoscute !== []) {
            $e->probleme[] = 'coduri scurte MailPoet pe care importul nu le aduce: ' . implode(', ', array_keys($e->coduriNecunoscute));
        }
        if ($e->adreseNesigure !== []) {
            // Un link sau un buton care ar pleca altfel decât azi (fără adresă, ori cu una care ar putea rula cod): NU, nu o scoatere în tăcere.
            $e->probleme[] = 'linkuri sau butoane cu o adresă pe care importul nu o aduce (doar http, https, mailto, tel sau o cale a site-ului): '
                . implode(', ', array_map(static fn (string $fel, int $n): string => $fel . ' (' . $n . ')', array_keys($e->adreseNesigure), $e->adreseNesigure));
        }
        if ($e->reteleSarite > 0) {
            $e->avertismente[] = $e->reteleSarite . ' iconițe sociale fără rețeaua lor în builder (email, site, personalizate) nu se aduc';
        }
        if ($e->pozeInText > 0) {
            $e->avertismente[] = $e->pozeInText . ' poze puse în textul unui bloc text nu se aduc (builderul are blocul „Imagine”)';
        }
        return $e;
    }

    /** Codurile scurte MailPoet dintr-un text (subiectul), în afara celor cunoscute; și etichetele editorului nou. @return list<string> */
    public static function coduriNecunoscute(string $text): array
    {
        $rez = [];
        if (preg_match_all('/\[([a-z_]+):([a-z0-9_]+)[^\]\n]*\]/i', $text, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $x) {
                $cod = strtolower($x[1] . ':' . $x[2]);
                if (!in_array($cod, self::CODURI, true)) {
                    $rez[$cod] = true;
                }
            }
        }
        foreach (PlanMailPoet::etichete($text) as $et) {
            $rez[$et] = true;
        }
        return array_keys($rez);
    }

    /**
     * Blocurile builderului dintr-un bloc MailPoet.
     *
     * @param array<string, mixed> $b
     * @return list<array<string, mixed>>
     */
    private function bloc(array $b, string $fundal, bool $coloane): array
    {
        $tip = (string) ($b['type'] ?? '');
        $stil = is_array($b['styles']['block'] ?? null) ? $b['styles']['block'] : [];
        switch ($tip) {
            case 'container':
                $fundal = self::culoare($stil['backgroundColor'] ?? null) ?? $fundal;
                $copii = array_values(array_filter(is_array($b['blocks'] ?? null) ? $b['blocks'] : [], 'is_array'));
                if (($b['orientation'] ?? 'vertical') === 'horizontal' && $coloane && count($copii) >= 2) {
                    if (count($copii) > 3) {
                        $this->necunoscute['container cu ' . count($copii) . ' coloane'] = ($this->necunoscute['container cu ' . count($copii) . ' coloane'] ?? 0) + 1;
                        return [];
                    }
                    $cols = [];
                    foreach ($copii as $c) {
                        $cols[] = $this->bloc($c, $fundal, false);
                    }
                    return [['type' => count($cols) === 3 ? 'columns_3' : 'columns_2', 'background' => $fundal, 'block_background' => $fundal,
                        'columns' => $cols]];
                }
                $rez = [];
                foreach ($copii as $c) {
                    array_push($rez, ...$this->bloc($c, $fundal, $coloane));
                }
                return $rez;
            case 'header':
            case 'footer':
                // Linkurile MailPoet ale abonamentului și adresa firmei: le dă subsolul CMS-ului, la trimitere.
                $this->scoase++;
                return [];
            case 'text':
                return $this->text((string) ($b['text'] ?? ''), $fundal);
            case 'image':
                $src = trim((string) ($b['src'] ?? ''));
                if ($src === '') {
                    return [];
                }
                $latime = !empty($b['fullWidth']) ? 100 : min(100, max(10, (int) round(self::px($b['width'] ?? '') / self::LATIME * 100)));
                return [['type' => 'image', 'image_url' => $src, 'alt' => mb_substr((string) ($b['alt'] ?? ''), 0, 190), 'width' => $latime ?: 100,
                    'align' => self::aliniere($stil['textAlign'] ?? 'center'), 'link_url' => $this->adresa((string) ($b['link'] ?? '')),
                    'background' => $fundal, 'block_background' => $fundal]];
            case 'button':
                $url = trim((string) ($b['url'] ?? ''));
                if ($this->esteCodAbonament($url)) {
                    return [];
                }
                $this->verificaCoduri((string) ($b['text'] ?? ''));
                // Adresa butonului, ca a unui link din text (adresa()): fără ea (gol sau „#”), butonul rămâne fără destinație.
                $url = $url === '' || $url === '#' ? '#' : $this->adresa($url);
                $marime = self::px($stil['fontSize'] ?? '') ?: 16;
                $inaltime = self::px($stil['lineHeight'] ?? '') ?: 40;
                return [['type' => 'button', 'label' => trim(html_entity_decode(strip_tags((string) ($b['text'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                    'url' => $url !== '' ? $url : '#', 'button_color' => self::culoare($stil['backgroundColor'] ?? null) ?? '#2d7d5f',
                    'text_color' => self::culoare($stil['fontColor'] ?? null) ?? '#ffffff', 'border_radius' => self::px($stil['borderRadius'] ?? ''),
                    'font_size' => $marime, 'btn_pad_v' => max(2, min(40, (int) round(($inaltime - $marime) / 2))), 'align' => self::aliniere($stil['textAlign'] ?? 'center'),
                    'font_family' => self::font($stil['fontFamily'] ?? ''), 'background' => $fundal, 'block_background' => $fundal]];
            case 'divider':
                $pad = self::px($stil['padding'] ?? '');
                return [['type' => 'divider', 'color' => self::culoare($stil['borderColor'] ?? null) ?? '#aaaaaa', 'thickness' => max(1, self::px($stil['borderWidth'] ?? '1px')),
                    'width' => 100, 'padding_top' => $pad, 'padding_bottom' => $pad, 'background' => self::culoare($stil['backgroundColor'] ?? null) ?? $fundal,
                    'block_background' => $fundal]];
            case 'spacer':
                return [['type' => 'spacer', 'height' => max(1, self::px($stil['height'] ?? '20px')),
                    'background' => self::culoare($stil['backgroundColor'] ?? null) ?? $fundal, 'block_background' => $fundal]];
            case 'social':
                $linkuri = [];
                foreach (is_array($b['icons'] ?? null) ? $b['icons'] : [] as $i) {
                    $retea = self::RETELE[strtolower((string) ($i['iconType'] ?? ''))] ?? null;
                    $link = is_array($i) ? $this->adresa((string) ($i['link'] ?? '')) : '';
                    if ($retea === null || $link === '') {
                        $this->reteleSarite++;
                        continue;
                    }
                    $linkuri[] = ['platform' => $retea, 'url' => $link];
                }
                return $linkuri === [] ? [] : [['type' => 'social', 'links' => $linkuri, 'icon_size' => 32, 'align' => self::aliniere($stil['textAlign'] ?? 'center'),
                    'background' => $fundal]];
        }
        $cheie = $tip !== '' ? mb_substr($tip, 0, 40) : '(fără tip)';
        $this->necunoscute[$cheie] = ($this->necunoscute[$cheie] ?? 0) + 1;
        return [];
    }

    /**
     * Un bloc text MailPoet (HTML-ul editorului lui) în blocuri text ale builderului: paragrafele cu aceeași aliniere într-un bloc,
     * despărțite de un rând gol; fiecare titlu, un bloc al lui.
     *
     * @return list<array<string, mixed>>
     */
    private function text(string $html, string $fundal): array
    {
        $this->verificaCoduri($html);
        $doc = new DOMDocument();
        $vechi = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="ax-radacina">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($vechi);
        $radacina = $doc->getElementById('ax-radacina') ?? $doc->documentElement;
        $text = is_array($this->stiluri['text'] ?? null) ? $this->stiluri['text'] : [];
        $culoareText = self::culoare($text['fontColor'] ?? null) ?? '#1f2937';
        $marimeText = self::px($text['fontSize'] ?? '') ?: 15;
        $fontText = self::font($text['fontFamily'] ?? '');
        $blocuri = [];
        $bucati = [];
        $aliniere = 'left';
        $inchide = function () use (&$blocuri, &$bucati, &$aliniere, $fundal, $culoareText, $marimeText, $fontText): void {
            $continut = trim(implode("\n\n", array_filter($bucati, static fn (string $b): bool => trim($b) !== '')));
            if ($continut !== '') {
                $blocuri[] = ['type' => 'text', 'content' => $continut, 'align' => $aliniere, 'text_color' => $culoareText, 'font_size' => $marimeText,
                    'font_family' => $fontText, 'background' => $fundal, 'block_background' => $fundal, 'padding_left' => 20, 'padding_right' => 20,
                    'padding_top' => 6, 'padding_bottom' => 6];
            }
            $bucati = [];
        };
        foreach ($radacina !== null ? iterator_to_array($radacina->childNodes) : [] as $nod) {
            if ($nod instanceof DOMElement && preg_match('/^h([1-6])$/', strtolower($nod->tagName), $m) === 1) {
                $inchide();
                $nivel = 'h' . min(3, (int) $m[1]);
                $s = is_array($this->stiluri[$nivel] ?? null) ? $this->stiluri[$nivel] : [];
                $continut = trim($this->inline($nod));
                if ($continut !== '') {
                    $blocuri[] = ['type' => 'text', 'content' => '<strong>' . $continut . '</strong>', 'align' => self::aliniereNod($nod),
                        'text_color' => self::culoare($s['fontColor'] ?? null) ?? $culoareText,
                        'font_size' => self::px($s['fontSize'] ?? '') ?: ['h1' => 30, 'h2' => 24, 'h3' => 20][$nivel], 'font_family' => self::font($s['fontFamily'] ?? '') ?: $fontText,
                        'background' => $fundal, 'block_background' => $fundal, 'padding_left' => 20, 'padding_right' => 20, 'padding_top' => 10, 'padding_bottom' => 4];
                }
                $aliniere = 'left';
                continue;
            }
            $alin = $nod instanceof DOMElement ? self::aliniereNod($nod) : 'left';
            if ($bucati !== [] && $alin !== $aliniere) {
                $inchide();
            }
            $aliniere = $alin;
            $bucati[] = $nod instanceof DOMElement ? $this->paragraf($nod) : $this->inline($nod);
        }
        $inchide();
        return $blocuri;
    }

    /** Un element de nivel bloc (paragraf, listă, citat, tabel) ca text cu etichetele builderului. */
    private function paragraf(DOMElement $el): string
    {
        $tag = strtolower($el->tagName);
        if ($tag === 'ul' || $tag === 'ol') {
            $randuri = [];
            $n = 0;
            foreach ($el->childNodes as $li) {
                if ($li instanceof DOMElement && strtolower($li->tagName) === 'li') {
                    $n++;
                    $randuri[] = ($tag === 'ol' ? $n . '. ' : '• ') . trim($this->inline($li));
                }
            }
            return implode("\n", $randuri);
        }
        if ($tag === 'table') {
            $randuri = [];
            foreach ($el->getElementsByTagName('tr') as $tr) {
                $celule = [];
                foreach ($tr->childNodes as $td) {
                    if ($td instanceof DOMElement) {
                        $celule[] = trim($this->inline($td));
                    }
                }
                $randuri[] = implode(' ', array_filter($celule, static fn (string $c): bool => $c !== ''));
            }
            return implode("\n", $randuri);
        }
        return trim($this->inline($el));
    }

    /** Conținutul unui nod ca text, cu etichetele pe care builderul le păstrează (NewsletterService::allowRichTags). */
    private function inline(DOMNode $nod): string
    {
        $rez = '';
        foreach ($nod->childNodes as $c) {
            if ($c->nodeType === XML_TEXT_NODE || $c->nodeType === XML_CDATA_SECTION_NODE) {
                $rez .= (string) preg_replace('/\s+/u', ' ', (string) $c->nodeValue);
                continue;
            }
            if (!$c instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($c->tagName);
            $interior = $this->inline($c);
            switch ($tag) {
                case 'br':
                    $rez .= "\n";
                    break;
                case 'strong':
                case 'b':
                    $rez .= trim($interior) !== '' ? '<strong>' . $interior . '</strong>' : $interior;
                    break;
                case 'em':
                case 'i':
                    $rez .= trim($interior) !== '' ? '<em>' . $interior . '</em>' : $interior;
                    break;
                case 'u':
                    $rez .= trim($interior) !== '' ? '<u>' . $interior . '</u>' : $interior;
                    break;
                case 's':
                case 'strike':
                case 'del':
                    $rez .= trim($interior) !== '' ? '<s>' . $interior . '</s>' : $interior;
                    break;
                case 'a':
                    $href = trim($c->getAttribute('href'));
                    if ($this->esteCodAbonament($href)) {
                        break; // linkul abonamentului dispare cu textul lui (subsolul CMS-ului îl are)
                    }
                    $adresa = $this->adresa($href);
                    $rez .= $adresa !== '' && trim($interior) !== '' ? '<a href="' . str_replace('"', '%22', $adresa) . '">' . $interior . '</a>' : $interior;
                    break;
                case 'img':
                    $this->pozeInText++;
                    break;
                case 'p':
                case 'div':
                    $rez .= ($rez !== '' && !str_ends_with($rez, "\n") ? "\n" : '') . trim($interior) . "\n";
                    break;
                default:
                    $culoare = $tag === 'span' || $tag === 'font' ? self::culoareStil($c) : null;
                    $rez .= $culoare !== null && trim($interior) !== '' ? '<span style="color:' . $culoare . '">' . $interior . '</span>' : $interior;
            }
        }
        return $rez;
    }

    private function esteCodAbonament(string $url): bool
    {
        return preg_match('/^\[(link:[a-z_]+)\]$/i', trim($url), $m) === 1 && in_array(strtolower($m[1]), self::CODURI, true);
    }

    /**
     * O adresă de link păstrată: http(s), mailto, tel sau o cale a site-ului; altfel gol: un cod scurt necunoscut e NU (coduriNecunoscute),
     * iar orice alt fel de adresă (fără schemă, `javascript:`, `data:`, `[postLink]`…) e NU cu felul ei (adreseNesigure). Gol și „#”
     * (un link fără destinație) nu sunt NU.
     */
    private function adresa(string $url): string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || $url === '#' || $this->esteCodAbonament($url)) {
            return '';
        }
        if (preg_match('#^(https?://|mailto:|tel:|/(?!/))#i', $url) === 1 && !str_contains($url, '[')) {
            return $url;
        }
        $inainte = count($this->coduriNecunoscute);
        $this->verificaCoduri($url);
        if (count($this->coduriNecunoscute) === $inainte) {
            $fel = preg_match('/^([a-z][a-z0-9+.\-]{0,19}):/i', $url, $m) === 1 ? strtolower($m[1]) . ':' : 'fără schemă';
            $this->adreseNesigure[$fel] = ($this->adreseNesigure[$fel] ?? 0) + 1;
        }
        return '';
    }

    private function verificaCoduri(string $text): void
    {
        foreach (self::coduriNecunoscute($text) as $cod) {
            $this->coduriNecunoscute[mb_substr($cod, 0, 60)] = true;
        }
    }

    /** Un număr de pixeli („18px”, „18”), altfel 0. */
    private static function px(mixed $v): int
    {
        return is_numeric($v) ? (int) round((float) $v) : (preg_match('/^\s*(\d+(?:\.\d+)?)\s*px\s*$/i', (string) $v, $m) === 1 ? (int) round((float) $m[1]) : 0);
    }

    /** O culoare #rgb / #rrggbb, altfel null (și „transparent”). */
    private static function culoare(mixed $v): ?string
    {
        $v = strtolower(trim((string) $v));
        return preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $v) === 1 ? $v : null;
    }

    private static function aliniere(mixed $v): string
    {
        $v = strtolower(trim((string) $v));
        return in_array($v, ['left', 'center', 'right'], true) ? $v : 'left';
    }

    private static function aliniereNod(DOMElement $el): string
    {
        return preg_match('/text-align\s*:\s*(left|center|right)/i', $el->getAttribute('style'), $m) === 1 ? strtolower($m[1]) : 'left';
    }

    /** Culoarea unui `<span style="color:…">` (sau `<font color>`), ca #rrggbb, altfel null. */
    private static function culoareStil(DOMElement $el): ?string
    {
        if (preg_match('/(?:^|;)\s*color\s*:\s*(#[0-9a-f]{3,6})\b/i', $el->getAttribute('style'), $m) === 1) {
            return self::culoare($m[1]);
        }
        if (preg_match('/(?:^|;)\s*color\s*:\s*rgb\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/i', $el->getAttribute('style'), $m) === 1) {
            return sprintf('#%02x%02x%02x', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
        }
        return strtolower($el->tagName) === 'font' ? self::culoare($el->getAttribute('color')) : null;
    }

    /** Fontul MailPoet („Arial”, „Trebuchet MS”…) ca cheia builderului (NewsletterService::fontStack), altfel gol (fontul implicit). */
    private static function font(mixed $v): string
    {
        $v = strtolower(trim((string) $v));
        foreach (['arial' => 'arial', 'helvetica' => 'helvetica', 'verdana' => 'verdana', 'tahoma' => 'tahoma', 'trebuchet' => 'trebuchet', 'georgia' => 'georgia',
            'times' => 'times', 'palatino' => 'palatino', 'courier' => 'courier', 'lucida' => 'lucida'] as $cheie => $font) {
            if (str_contains($v, $cheie)) {
                return $font;
            }
        }
        return '';
    }
}

<?php

declare(strict_types=1);

namespace App\Support\BlogCapturat;

use App\Support\CadruCapturat\ContextRegiune;
use App\Support\CadruCapturat\Randator;
use App\Support\Paths;
use PDO;

/**
 * Regiunile paginii unui articol importat (pista B; docs/MAGAZIN-WC.md, „B. Blogul”), din articolul lui din panou (`blog_posts`,
 * după documentul `articol:<id WordPress>`), toate cu cache `pagina` (nu citesc sesiunea):
 *
 *  - `articol:titlu`: titlul: cel capturat cât titlul din panou e același (Articole::formaSimpla), altfel ca `get_the_title`
 *    (Articole::titlu);
 *  - `articol:continut`: conținutul articolului, întocmai (HTML-ul scris în panou; la import, cel capturat);
 *  - `articol:imagine`: poza principală: cea capturată cât poza articolului e aceeași, altfel poza nouă (fără mărimile ei
 *    WordPress), iar fără poză nimic;
 *  - `articol:meta`: octeții capturați (rândul autor–dată nu se schimbă).
 *
 * Un document al unui articol care nu mai e publicat nu ajunge aici (SiteController îl dă 404); fără articol, octeții capturați. Pe
 * documentul-șablon al articolelor (`sablon:articol`, pista B5), articolul scris în panou de la calea cererii (ArticoleNoi).
 */
final class RandareArticol implements Randator
{
    public function randeaza(ContextRegiune $ctx): string
    {
        $db = $ctx->db;
        $a = $db instanceof PDO ? (Articole::dinDocument($db, $ctx->document) ?? ($ctx->document === 'sablon:articol' ? self::dinSablon($db, $ctx) : null)) : null;
        if ($a === null) {
            return $ctx->capturat();
        }
        return match ($ctx->regiune()) {
            'articol:titlu' => Articole::formaSimpla((string) $a['title']) === Articole::formaSimpla(strip_tags($ctx->capturat())) && $ctx->capturat() !== ''
                ? $ctx->capturat() : Articole::titlu((string) $a['title']),
            'articol:continut' => (string) $a['content'],
            'articol:imagine' => $this->imagine($ctx, (string) ($a['featured_image_url'] ?? '')),
            default => $ctx->capturat(),
        };
    }

    public function normalizari(): array
    {
        return [];
    }

    /**
     * Articolul documentului-șablon (pista B5): cel scris în panou de la calea cererii (ArticoleNoi::dupaCale), altfel (dovada, P1)
     * articolul importat al cărui pagină capturată e la calea aceea (șablonul e pagina lui).
     *
     * @return array<string, mixed>|null
     */
    private static function dinSablon(PDO $db, ContextRegiune $ctx): ?array
    {
        $a = ArticoleNoi::dupaCale($db, $ctx->cale);
        if ($a !== null) {
            return $a;
        }
        $doc = \App\Support\CadruCapturat::document($db, cale: $ctx->cale);
        return $doc !== null && ($doc['tip'] ?? '') === 'articol' ? Articole::dinDocument($db, (string) $doc['cheie']) : null;
    }

    private function imagine(ContextRegiune $ctx, string $url): string
    {
        $capturat = $ctx->capturat();
        if ($url === '') {
            return '';
        }
        // Poza capturată, cât e aceeași: calea ei fără origine, cu sau fără mărimea WordPress din nume (`-<L>x<Î>`, o variantă a
        // aceluiași fișier).
        $fara = static fn (string $u): string => (string) preg_replace('/-\d{1,5}x\d{1,5}(?=\.[A-Za-z0-9]{2,5}$)/', '',
            rawurldecode((string) preg_replace('#^https?://[^/]+#i', '', html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        if (preg_match('/<img\b[^>]*\ssrc="([^"]*)"/', $capturat, $m) === 1 && $fara($m[1]) === $fara($url)) {
            return $capturat;
        }
        $dim = '';
        $cale = rawurldecode($url);
        if (str_starts_with($cale, '/') && !str_contains($cale, '..') && !str_contains($cale, "\0")) {
            $f = Paths::public(ltrim($cale, '/'));
            if (is_file($f) && ($d = @getimagesize($f)) !== false) {
                $dim = ' width="' . (int) $d[0] . '" height="' . (int) $d[1] . '"';
            }
        }
        return '<span class="et_pb_image_wrap"><img decoding="async"' . $dim . ' src="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" alt="" /></span>';
    }
}

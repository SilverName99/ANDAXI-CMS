<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\CadruCapturat\ContextRegiune;
use App\Support\CadruCapturat\Randator;
use App\Support\Paths;
use App\Support\Tema;

/**
 * Regiunea `wc:cont` (pista L; docs/MAGAZIN-WC.md, „L. Checkout-ul și contul”): conținutul paginii capturate a contului
 * (`/my-account/`, regula publică pe `div.et-l--post > div.et_builder_inner_content`: tot conținutul paginii, între antetul și subsolul site-ului, care rămân cele capturate) devine pagina
 * cerută de controller, în forma paginilor CMS-ului: finalizarea comenzii, comanda primită, plata unei comenzi, intrarea în cont și
 * contul (views/magazin-wc/). Titlul paginii și clasele corpului le pune pagina (`{{ax:titlu}}`, `{{ax:clase_body}}`: de pildă
 * `woocommerce-checkout` în locul lui `woocommerce-account`, `logged-in`).
 *
 * La dovadă (importul), octeții capturați: pagina e alta decât cea capturată prin decizie (proprietarul a ales paginile CMS-ului
 * pentru checkout, mulțumire și cont, cu antetul, subsolul și stilul site-ului neschimbate), deci dovada e a cadrului (documentul se
 * taie și se reface), nu a conținutului. La o cerere fără vedere pregătită (nicio rută a pistei L), tot octeții capturați.
 */
final class RandareCont implements Randator
{
    /** Vederea cererii curente (pusă de controller înaintea randării). @var array<string, mixed>|null */
    private static ?array $vedere = null;

    /**
     * @param array{sablon: string, titlu: string, clase?: array{adauga?: list<string>, scoate?: list<string>}, date: array<string, mixed>}|null $vedere
     *   `sablon`: fișierul din views/magazin-wc/ (fără .php); `titlu`: titlul paginii (fără numele site-ului, pus după el ca în cel capturat)
     */
    public static function pregateste(?array $vedere): void
    {
        self::$vedere = $vedere;
    }

    public function randeaza(ContextRegiune $ctx): string
    {
        $v = self::$vedere;
        if ($ctx->laDovada() || $v === null) {
            return $ctx->capturat();
        }
        foreach ((array) ($v['clase']['scoate'] ?? []) as $cl) {
            $ctx->scoateClasaBody((string) $cl);
        }
        foreach ((array) ($v['clase']['adauga'] ?? []) as $cl) {
            $ctx->adaugaClasaBody((string) $cl);
        }
        $ctx->titlu((string) $v['titlu'] . self::sufixTitlu());
        return "\n" . self::randeazaSablon('stil', ['culori' => self::culori(Tema::culoarePrincipala())])
            . '<div class="ax-wc">' . "\n" . self::randeazaSablon((string) $v['sablon'], (array) $v['date']) . "</div>\n";
    }

    public function normalizari(): array
    {
        return [];
    }

    /** Un șablon din views/magazin-wc/, cu variabilele date. @param array<string, mixed> $date */
    public static function randeazaSablon(string $sablon, array $date): string
    {
        if (preg_match('/^[a-z][a-z-]{1,40}$/', $sablon) !== 1) {
            throw new \InvalidArgumentException('șablonul paginii „' . $sablon . '” nu e unul al pistei L');
        }
        $fisier = Paths::radacina() . '/views/magazin-wc/' . $sablon . '.php';
        $randeaza = static function (string $__fisier, array $__date): string {
            extract($__date, EXTR_SKIP);
            ob_start();
            try {
                require $__fisier;
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
            return (string) ob_get_clean();
        };
        return $randeaza($fisier, $date);
    }

    /**
     * Partea titlului capturat de după numele paginii („My account | Site” → „ | Site”), ca titlul paginii noi să aibă numele
     * site-ului la fel ca celelalte pagini. Fără un separator cunoscut, nimic.
     */
    private static function sufixTitlu(): string
    {
        $capturat = html_entity_decode(self::$titluCapturat ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach ([' | ', ' – ', ' - ', ' — '] as $sep) {
            $p = strrpos($capturat, $sep);
            if ($p !== false) {
                return substr($capturat, $p);
            }
        }
        return '';
    }

    /** Titlul capturat al documentului cadrului (pus de controller, din `valori_import.titlu` al documentului). */
    private static ?string $titluCapturat = null;

    public static function titluCapturat(?string $titlu): void
    {
        self::$titluCapturat = $titlu;
    }

    /**
     * Nuanțele culorii principale a temei: culoarea, una mai închisă (butonul la hover, gradientul), una foarte deschisă (fundalurile)
     * și umbra (inelul câmpului ales). O culoare care nu e `#rrggbb`/`#rgb` devine cea implicită a temei.
     *
     * @return array{accent: string, inchis: string, deschis: string, umbra: string}
     */
    public static function culori(string $hex): array
    {
        $hex = strtolower(trim($hex));
        if (preg_match('/^#([0-9a-f]{3})$/', $hex, $m) === 1) {
            $hex = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        }
        if (preg_match('/^#[0-9a-f]{6}$/', $hex) !== 1) {
            $hex = '#2f8d5b';
        }
        $rgb = [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
        $amestec = static fn (array $catre, float $cat): string => sprintf('#%02x%02x%02x', ...array_map(
            static fn (int $a, int $b): int => (int) round($a + ($b - $a) * $cat), $rgb, $catre));
        return ['accent' => $hex, 'inchis' => $amestec([0, 0, 0], 0.18), 'deschis' => $amestec([255, 255, 255], 0.9),
            'umbra' => sprintf('rgba(%d,%d,%d,.16)', ...$rgb)];
    }
}

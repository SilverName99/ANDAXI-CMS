<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\CheckoutCalculator;
use App\Support\Paths;
use PDO;

/**
 * Produsele magazinului în forma WooCommerce (pista G): căutate după id-ul lor WooCommerce (`products.wc_id`, cel din markupul
 * capturat: butonul „add-to-cart”, `data-product_id`) sau după slug, cu prețul plătit acum (reducerea și perioadele ei, ca
 * coșul CMS-ului: CheckoutCalculator), starea stocului și miniatura WooCommerce a pozei.
 *
 * Un produs se poate cumpăra când e activ (publicat în WooCommerce) și are preț; e pe stoc când nu e marcat epuizat; stocul e
 * gestionat când `stock` > 0 (importul pune 0 la un stoc negestionat), și atunci cantitatea din coș nu-l poate depăși.
 */
final class Produse
{
    private const COLOANE = 'id, wc_id, name, slug, price, sale_price, sale_price_periods_json, stock, out_of_stock, is_active, hidden_in_catalog, image_url, '
        . 'sku, wc_virtual, wc_descarcabil, category_id, sort_position, created_at, deleted_at, vat_percent, vat_included';

    /** @var array<int, array<string, mixed>|null> */
    private static array $dupaWc = [];

    /** Produsul cu id-ul WooCommerce dat (activ sau nu; nu cele șterse), sau null. @return array<string, mixed>|null */
    public static function dupaWc(PDO $db, int $wcId): ?array
    {
        if ($wcId <= 0) {
            return null;
        }
        if (!array_key_exists($wcId, self::$dupaWc)) {
            $q = $db->prepare('SELECT ' . self::COLOANE . ' FROM products WHERE wc_id = ? AND deleted_at IS NULL LIMIT 1');
            $q->execute([$wcId]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            self::$dupaWc[$wcId] = is_array($r) ? $r : null;
        }
        return self::$dupaWc[$wcId];
    }

    /** Produsul cu slug-ul dat (al adresei `/product/<slug>/`), sau null. @return array<string, mixed>|null */
    public static function dupaSlug(PDO $db, string $slug): ?array
    {
        $q = $db->prepare('SELECT ' . self::COLOANE . ' FROM products WHERE slug = ? AND wc_id IS NOT NULL AND deleted_at IS NULL LIMIT 1');
        $q->execute([$slug]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /** Uită produsele citite (testele, după o schimbare în bază). */
    public static function reseteaza(): void
    {
        self::$dupaWc = [];
    }

    public static function cumparabil(array $p): bool
    {
        return (int) ($p['is_active'] ?? 0) === 1 && $p['price'] !== null && $p['deleted_at'] === null;
    }

    public static function peStoc(array $p): bool
    {
        return (int) ($p['out_of_stock'] ?? 0) !== 1;
    }

    /** Cât se poate avea în coș dintr-un produs: stocul gestionat, sau null (fără limită). */
    public static function maxim(array $p): ?int
    {
        return (int) ($p['stock'] ?? 0) > 0 ? (int) $p['stock'] : null;
    }

    /** Prețul plătit acum (reducerea în perioada ei), ca în coșul CMS-ului. */
    public static function pret(array $p, ?int $acum = null): float
    {
        return CheckoutCalculator::pretEfectiv($p, $acum ?? time());
    }

    /** E redus acum (prețul plătit e sub prețul de listă)? */
    public static function redus(array $p, ?int $acum = null): bool
    {
        return self::pret($p, $acum) < (float) $p['price'];
    }

    /** Adresa paginii produsului (`/product/<slug>/`, baza WooCommerce implicită). */
    public static function adresa(array $p): string
    {
        return '/product/' . rawurlencode((string) $p['slug']) . '/';
    }

    /**
     * Miniatura WooCommerce a pozei produsului (`woocommerce_thumbnail`): fișierul decupat al WordPress (`<nume>-<L>x<Î>.<ext>`)
     * dacă există în docroot, altfel poza întreagă; cu dimensiunile citite din fișier. Null fără poză.
     *
     * @return array{url: string, latime: int, inaltime: int}|null
     */
    public static function miniatura(?PDO $db, array $p): ?array
    {
        $url = (string) ($p['image_url'] ?? '');
        if ($url === '' || !str_starts_with($url, '/') || str_contains($url, '..')) {
            return null;
        }
        $s = Setari::toate($db);
        $l = (int) $s['miniatura_latime'];
        $info = pathinfo($url);
        $baza = ($info['dirname'] ?? '') . '/' . ($info['filename'] ?? '');
        $ext = isset($info['extension']) ? '.' . $info['extension'] : '';
        $candidati = [];
        if ($s['miniatura_decupare'] === '1:1') {
            $candidati[] = $baza . '-' . $l . 'x' . $l . $ext;
        } elseif ($s['miniatura_decupare'] === 'custom') {
            [$rl, $ri] = $s['miniatura_raport'];
            $candidati[] = $baza . '-' . $l . 'x' . (int) round($l * $ri / $rl) . $ext;
        } else {
            foreach (glob(Paths::public(ltrim($baza, '/')) . '-' . $l . 'x*' . $ext) ?: [] as $f) {
                $candidati[] = $baza . substr($f, strlen(Paths::public(ltrim($baza, '/'))));
            }
        }
        $candidati[] = $url;
        foreach ($candidati as $c) {
            $f = Paths::public(ltrim($c, '/'));
            if (is_file($f) && ($dim = @getimagesize($f)) !== false) {
                return ['url' => $c, 'latime' => (int) $dim[0], 'inaltime' => (int) $dim[1]];
            }
        }
        return null;
    }
}

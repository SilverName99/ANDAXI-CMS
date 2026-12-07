<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use PDO;

/**
 * Cupoanele în coșul magazinului în forma WooCommerce (pista G; checkout-ul, pista L, le validează din nou cu adresa clientului):
 * regulile unui cupon WooCommerce importat (coloanele `wc_*`, cupoane/0080) și ale unui cupon făcut în panoul CMS-ului pe același
 * site (fără `wc_tip`: tipul, valoarea, produsele, numărul de bucăți, intervalul, limita, clienții), cu mesajele WooCommerce.
 *
 *  - `percent`: procentul din rândurile eligibile (cel mult `wc_limita_articole` bucăți, cele mai scumpe întâi), rotunjit în jos la
 *    zecimalele site-ului pe total, ca WooCommerce;
 *  - `fixed_product`: suma pe fiecare bucată eligibilă (cel mult prețul ei);
 *  - `fixed_cart` (și `fixed` fără `wc_tip`): suma o dată pe coș, cel mult subtotalul rândurilor eligibile.
 *
 * Eligibile: rândurile din produsele / categoriile cuponului (fără ele, toate), minus cele excluse și, cu „fără produsele reduse”,
 * cele reduse acum. Un cupon de coș (`fixed_cart`) cu un produs exclus sau redus în coș nu se aplică deloc, ca în WooCommerce.
 */
final class Cupon
{
    /** Cuponul activ sau nu, după cod (fără majuscule, ca WooCommerce: `wc_format_coupon_code` + căutarea pe cod). @return array<string, mixed>|null */
    public static function dupaCod(PDO $db, string $cod): ?array
    {
        $cod = trim($cod);
        if ($cod === '' || mb_strlen($cod) > 100) {
            return null;
        }
        $q = $db->prepare('SELECT * FROM coupons WHERE code = ? LIMIT 1');
        $q->execute([$cod]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    public static function mesajInexistent(string $cod): string
    {
        return 'Cuponul &bdquo;' . Pret::e($cod) . '&rdquo; nu există!';
    }

    /**
     * Motivul pentru care cuponul nu se poate aplica coșului (HTML scăpat), sau null dacă se poate.
     *
     * @param list<array<string, mixed>> $linii Cos::linii
     * @param list<string> $altele codurile aplicate înaintea lui
     */
    public static function valideaza(PDO $db, array $c, array $linii, float $subtotal, ?int $contId, array $altele = []): ?string
    {
        $cod = (string) $c['code'];
        if ((int) ($c['is_active'] ?? 0) !== 1) {
            return self::mesajInexistent($cod);
        }
        $acum = date('Y-m-d H:i:s');
        if (!empty($c['starts_at']) && (string) $c['starts_at'] > $acum) {
            return 'Acest cupon nu este încă valabil.';
        }
        if (!empty($c['ends_at']) && (string) $c['ends_at'] < $acum) {
            return 'Acest cupon a expirat.';
        }
        if ((int) ($c['is_unique'] ?? 0) === 1 && !empty($c['used_at'])) {
            return 'Limita de utilizare a cuponului a fost atinsă.';
        }
        $folosiri = self::folosiri($db, (int) $c['id']);
        if ((int) ($c['max_uses_total'] ?? 0) > 0 && (int) ($c['wc_utilizari'] ?? 0) + $folosiri['toate'] >= (int) $c['max_uses_total']) {
            return 'Limita de utilizare a cuponului a fost atinsă.';
        }
        if ($contId !== null && (int) ($c['wc_limita_per_client'] ?? 0) > 0 && self::folosiriCont($db, (int) $c['id'], $contId) >= (int) $c['wc_limita_per_client']) {
            return 'Limita de utilizare a cuponului a fost atinsă.';
        }
        // Clienții permiși (un cupon făcut în panou): fără cont știut aici, îi verifică checkout-ul (pista L), ca adresele permise.
        $permisi = self::lista($c['allowed_user_ids_json'] ?? null);
        if ($permisi !== [] && $contId !== null && !in_array($contId, $permisi, true)) {
            return 'Ne pare rău, se pare că acest cupon nu este al tău.';
        }
        if ($linii === []) {
            return 'Coșul este gol.';
        }
        if ($c['wc_minim'] !== null && $c['wc_minim'] !== '' && $subtotal < (float) $c['wc_minim']) {
            return 'Cheltuiala minimă pentru acest cupon este ' . Pret::html($db, (float) $c['wc_minim']) . '.';
        }
        if ($c['wc_maxim'] !== null && $c['wc_maxim'] !== '' && (float) $c['wc_maxim'] > 0 && $subtotal > (float) $c['wc_maxim']) {
            return 'Cheltuiala maximă pentru acest cupon este ' . Pret::html($db, (float) $c['wc_maxim']) . '.';
        }
        $bucati = array_sum(array_column($linii, 'cant'));
        if ((int) ($c['min_items_count'] ?? 0) > 0 && $bucati < (int) $c['min_items_count']) {
            return 'Cuponul cere cel puțin ' . (int) $c['min_items_count'] . ' produse în coș.';
        }
        if ((int) ($c['max_items_count'] ?? 0) > 0 && $bucati > (int) $c['max_items_count']) {
            return 'Cuponul se aplică pentru cel mult ' . (int) $c['max_items_count'] . ' produse în coș.';
        }
        if (self::eligibile($db, $c, $linii) === []) {
            return 'Ne pare rău, acest cupon nu este aplicabil pentru produsele selectate.';
        }
        if (self::deCos($c)) {
            foreach ($linii as $l) {
                if (self::exclus($db, $c, $l)) {
                    return 'Ne pare rău, acest cupon nu este aplicabil pentru produsele selectate.';
                }
                if ((int) ($c['wc_exclude_reduse'] ?? 0) === 1 && $l['redus']) {
                    return 'Ne pare rău, acest cupon nu este valabil pentru produsele reduse.';
                }
            }
        }
        foreach ($altele as $alt) {
            $a = self::dupaCod($db, $alt);
            if ($a !== null && (int) ($a['wc_individual'] ?? 0) === 1) {
                return 'Ne pare rău, cuponul &bdquo;' . Pret::e((string) $a['code']) . '&rdquo; a fost deja aplicat și nu poate fi folosit împreună cu alte cupoane.';
            }
        }
        return null;
    }

    /** Reducerea cuponului pe coș (fără s-o plafoneze la ce au lăsat cupoanele de dinainte: o face Cos::totaluri). @param list<array<string, mixed>> $linii */
    public static function reducere(PDO $db, array $c, array $linii, float $subtotal): float
    {
        $z = (int) Setari::get($db, 'zecimale');
        $eligibile = self::eligibile($db, $c, $linii);
        $tip = self::tip($c);
        $valoare = max(0.0, (float) $c['value']);
        if ($tip === 'fixed_cart') {
            return round(min($valoare, array_sum(array_column($eligibile, 'subtotal'))), $z);
        }
        // Rândurile eligibile, cele mai scumpe întâi (ca WC_Discounts), cu cel mult `wc_limita_articole` bucăți în total.
        usort($eligibile, static fn (array $a, array $b): int => (float) $b['pret'] <=> (float) $a['pret']);
        $limita = (int) ($c['wc_limita_articole'] ?? 0);
        $unitate = 10 ** $z;
        $aplicate = 0;
        $suma = 0.0;
        $baza = 0;
        foreach ($eligibile as $l) {
            $cant = (int) $l['cant'];
            if ($limita > 0) {
                $cant = min($cant, max(0, $limita - $aplicate));
            }
            if ($cant <= 0) {
                continue;
            }
            $aplicate += $cant;
            if ($tip === 'percent') {
                // În unitatea cea mai mică a monedei (zecimalele site-ului), ca wc_add_number_precision.
                $baza += (int) round((float) $l['pret'] * $cant * $unitate);
            } else {
                $suma += min((float) $l['pret'], $valoare) * $cant;
            }
        }
        if ($tip === 'percent') {
            // WooCommerce rotunjește în jos fiecare rând și împarte restul până la reducerea întregului (tot în jos): totalul e
            // partea întreagă a procentului din suma rândurilor.
            return floor(round($baza * min(100.0, $valoare) / 100, 6)) / $unitate;
        }
        return round($suma, $z);
    }

    /** `percent`, `fixed_product` sau `fixed_cart` (un cupon CMS: `percent` sau `fixed_cart`). */
    public static function tip(array $c): string
    {
        $wc = (string) ($c['wc_tip'] ?? '');
        if (in_array($wc, ['percent', 'fixed_product', 'fixed_cart'], true)) {
            return $wc;
        }
        return (string) $c['type'] === 'percent' ? 'percent' : 'fixed_cart';
    }

    private static function deCos(array $c): bool
    {
        return self::tip($c) === 'fixed_cart';
    }

    /**
     * Rândurile eligibile ale cuponului: în produsele sau categoriile lui (fără ele, toate), fără cele excluse și, cu „fără produsele
     * reduse”, fără cele reduse acum.
     *
     * @param list<array<string, mixed>> $linii
     * @return list<array<string, mixed>>
     */
    public static function eligibile(PDO $db, array $c, array $linii): array
    {
        $produse = self::lista($c['product_ids_json'] ?? null);
        $categorii = self::lista($c['category_ids_json'] ?? null);
        $r = [];
        foreach ($linii as $l) {
            $id = (int) $l['produs']['id'];
            $inLista = ($produse === [] && $categorii === []) || in_array($id, $produse, true) || array_intersect(self::categoriiProdus($db, $id), $categorii) !== [];
            if (!$inLista || self::exclus($db, $c, $l) || ((int) ($c['wc_exclude_reduse'] ?? 0) === 1 && $l['redus'])) {
                continue;
            }
            $r[] = $l;
        }
        return $r;
    }

    private static function exclus(PDO $db, array $c, array $l): bool
    {
        $id = (int) $l['produs']['id'];
        return in_array($id, self::lista($c['wc_exclude_produse_json'] ?? null), true)
            || array_intersect(self::categoriiProdus($db, $id), self::lista($c['wc_exclude_categorii_json'] ?? null)) !== [];
    }

    /** @return list<int> */
    private static function categoriiProdus(PDO $db, int $produs): array
    {
        static $cache = [];
        if (!isset($cache[$produs])) {
            $q = $db->prepare('SELECT category_id FROM product_category_links WHERE product_id = ? UNION SELECT category_id FROM products WHERE id = ? AND category_id IS NOT NULL');
            $q->execute([$produs, $produs]);
            $cache[$produs] = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        }
        return $cache[$produs];
    }

    /**
     * Condiția SQL a unei folosiri care contează (alias `f` pe `cupoane_folosiri`): cele importate (fără comandă: le numără
     * `wc_utilizari` la limita totală, rândul lor la limita pe client) și ale comenzilor plasate aici, afară de cele anulate, eșuate
     * sau lăsate neplătite mai mult de o oră (ca stocul ținut de WooCommerce pentru o comandă în așteptarea plății; pista L).
     */
    public static function folosireActiva(): string
    {
        return "(f.order_id IS NULL OR EXISTS (SELECT 1 FROM orders o WHERE o.id = f.order_id AND o.status NOT IN ('cancelled', 'failed')"
            . " AND NOT (o.status = 'pending_payment' AND o.created_at < '" . date('Y-m-d H:i:s', time() - 3600) . "')))";
    }

    /** @return array{toate: int} */
    private static function folosiri(PDO $db, int $cupon): array
    {
        try {
            $q = $db->prepare('SELECT COUNT(*) FROM cupoane_folosiri f WHERE f.coupon_id = ? AND f.order_id IS NOT NULL AND ' . self::folosireActiva());
            $q->execute([$cupon]);
            return ['toate' => (int) $q->fetchColumn()];
        } catch (\Throwable) {
            return ['toate' => 0];
        }
    }

    private static function folosiriCont(PDO $db, int $cupon, int $cont): int
    {
        try {
            $q = $db->prepare('SELECT COUNT(*) FROM cupoane_folosiri f WHERE f.coupon_id = ? AND f.user_id = ? AND ' . self::folosireActiva());
            $q->execute([$cupon, $cont]);
            return (int) $q->fetchColumn();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return list<int> */
    private static function lista(mixed $json): array
    {
        $v = is_string($json) ? json_decode($json, true) : null;
        return is_array($v) ? array_values(array_filter(array_map('intval', $v), static fn (int $x): bool => $x > 0)) : [];
    }
}

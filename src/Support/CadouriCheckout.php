<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Pluginul `cadouri_checkout` (cerut de proprietar pe 2 dec 2026; docs/PLUGINURI.md, „Cadouri în Checkout”): cadouri pe care
 * clientul le alege singur în coș sau în checkout.
 *
 *  - **Un cadou** are un nume, o poză, o descriere scurtă, un **prag** (lei), bifa „Activ”, o perioadă opțională (ora României),
 *    o ordine și un conținut: produse din catalog (și ascunse sau inactive: se dau doar cadou) sau coduri din ERP scrise de
 *    mână (cu un nume), fiecare cu cantitatea lui.
 *  - **Baza pragului** (`bazaPrag`): valoarea produselor din coș cu TVA, după cupon și reduceri (oferta campaniei e deja în
 *    prețuri, punctele de fidelitate se scad), fără transport: `subtotal − cupon − puncte + TVA-ul adăugat` din sumarul coșului.
 *  - **Un singur cadou pe comandă**, ținut în sesiunea coșului (`$_SESSION['cart']['cadou']`, doar id-ul). Se poate schimba;
 *    dacă valoarea coșului scade sub pragul lui, dacă a fost oprit, a ieșit din perioadă, a fost șters sau un produs al lui nu
 *    mai are stoc, alegerea se scoate singură, cu o notă scurtă (`stare`).
 *  - **Stocul** (hotărârea proprietarului din 2 dec): un cadou cu un produs fără stoc **nu apare deloc** (nici gri). Produsul
 *    de pe site: stocul din ERP când site-ul e legat de ERP și ERP-ul îl știe (cât cere cadoul plus cât e deja în coș din același
 *    produs), altfel bifa „epuizat” a produsului. Codul din ERP: doar stocul din ERP (`ErpStock::availability`); necunoscut
 *    (fără legătura de stoc, ERP-ul nu răspunde sau nu știe codul) = fără stoc, deci cadoul nu apare. Editorul spune asta.
 *  - **Pe comandă** (`pentruComanda`, `scrieComanda`): totul se verifică din nou pe server la plasare (pluginul, cadoul activ și
 *    în perioadă, pragul, stocul, un singur cadou); fiecare produs al cadoului devine o linie în `order_items` cu prețul 0 și
 *    „(Cadou)” în nume (`cadou_id`, `cadou_cod_erp`), după ce totalurile s-au socotit: subtotalul, TVA-ul, totalul și suma
 *    plătită (card, OP, ramburs) nu se schimbă.
 *
 * Fără niciun cadou de arătat (sau cu pluginul oprit, ori „se oprește”: nu începe nimic nou) coșul, checkout-ul, comanda și
 * ERP-ul sunt octet cu octet cele de dinainte; pe o bază fără tabelele migrării `cadouri_checkout/0087` nimic nu se arată.
 */
final class CadouriCheckout
{
    public const PLUGIN = 'cadouri_checkout';

    /** Cheia din sesiunea coșului (`$_SESSION['cart']`) cu id-ul cadoului ales. */
    public const CHEIE_SESIUNE = 'cadou';

    /** Jetonul formularului de alegere (sesiunea vizitatorului). */
    public const CHEIE_JETON = 'cadouri_jeton';

    public const MAX_CONTINUT = 12;
    public const MAX_NUME = 160;
    public const MAX_DESCRIERE = 300;

    public const MESAJ_SUB_PRAG = 'Cadoul „%s” a fost scos: valoarea produselor din coș a scăzut sub %s.';
    public const MESAJ_INDISPONIBIL = 'Cadoul ales nu mai este disponibil și a fost scos din comandă.';
    public const MESAJ_BLOCAT = 'Cadoul ales nu este încă deblocat pentru acest coș.';
    public const MESAJ_UNUL = 'Poți alege un singur cadou pe comandă.';
    public const MESAJ_JETON = 'Pagina a expirat. Reîncarcă și alege din nou cadoul.';
    public const MESAJ_OPRIT = 'Cadourile nu mai pot fi alese acum.';

    // ── Starea pluginului și tabelele ────────────────────────────────────────────────────────────────────────────────

    /** Pluginul permite alegerea unui cadou nou (pornit; „se oprește” = nimic nou). */
    public static function activ(): bool
    {
        return Plugins::permiteInceput(self::PLUGIN);
    }

    /** Tabelele migrării `cadouri_checkout/0087` există? */
    public static function disponibil(?PDO $db): bool
    {
        if (!$db instanceof PDO) {
            return false;
        }
        try {
            $db->query('SELECT 1 FROM cadouri LIMIT 1');
            $db->query('SELECT 1 FROM cadouri_continut LIMIT 1');
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    // ── Sesiunea ───────────────────────────────────────────────────────────────────────────────────────────────────

    public static function ales(): int
    {
        $id = $_SESSION['cart'][self::CHEIE_SESIUNE] ?? 0;
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? max(0, (int) $id) : 0;
    }

    public static function alege(int $id): void
    {
        if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
            Cart::items();
        }
        $_SESSION['cart'][self::CHEIE_SESIUNE] = max(0, $id);
    }

    public static function renunta(): void
    {
        if (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) {
            unset($_SESSION['cart'][self::CHEIE_SESIUNE]);
        }
    }

    /** Jetonul formularului de alegere (anti-CSRF): unul pe sesiune, făcut la prima afișare. */
    public static function jeton(): string
    {
        $jeton = $_SESSION[self::CHEIE_JETON] ?? '';
        if (!is_string($jeton) || strlen($jeton) !== 32) {
            $jeton = bin2hex(random_bytes(16));
            $_SESSION[self::CHEIE_JETON] = $jeton;
        }
        return $jeton;
    }

    public static function jetonValid(mixed $primit): bool
    {
        $jeton = $_SESSION[self::CHEIE_JETON] ?? '';
        return is_string($primit) && is_string($jeton) && strlen($jeton) === 32 && hash_equals($jeton, $primit);
    }

    // ── Calculul ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Baza pragului: valoarea produselor din coș cu TVA, după cupon, oferta campaniei (deja în prețuri) și puncte, fără
     * transport. Exact totalul sumarului minus transportul.
     *
     * @param array<string, mixed> $summary
     */
    public static function bazaPrag(array $summary): float
    {
        $baza = (float) ($summary['subtotal'] ?? 0)
            - (float) ($summary['discount'] ?? 0)
            - (float) ($summary['points_discount'] ?? 0)
            + (float) ($summary['vat_additional'] ?? 0);
        return round(max(0.0, $baza), 2);
    }

    /** Pragul atins? (în bani întregi, ca 99,995 să nu treacă drept 100) */
    public static function deblocat(float $baza, float $prag): bool
    {
        return (int) round($baza * 100) >= (int) round($prag * 100);
    }

    public static function lei(float $suma): string
    {
        return number_format($suma, 2, ',', '.') . ' lei';
    }

    /** Momentul de acum, ora site-ului (ca perioadele scrise în admin). */
    public static function acum(): string
    {
        return date('Y-m-d H:i:s');
    }

    // ── Citirea cadourilor ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Cadourile care se pot arăta acum (active, în perioadă), în ordinea lor, fiecare cu conținutul citit (numele, poza și
     * starea produselor de pe site). Fără stoc; `cuStoc` filtrează.
     *
     * @return list<array<string, mixed>>
     */
    public static function deArata(PDO $db, ?string $acum = null): array
    {
        $acum ??= self::acum();
        try {
            $stmt = $db->prepare(
                'SELECT id, nume, imagine, descriere, prag, activ, valabil_de, valabil_pana, ordine FROM cadouri
                 WHERE activ = 1 AND (valabil_de IS NULL OR valabil_de <= :a1) AND (valabil_pana IS NULL OR valabil_pana >= :a2)
                 ORDER BY ordine ASC, id ASC'
            );
            $stmt->execute(['a1' => $acum, 'a2' => $acum]);
            $cadouri = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
        if ($cadouri === []) {
            return [];
        }
        return self::cuContinut($db, $cadouri);
    }

    /**
     * Toate cadourile (adminul), cu conținutul.
     *
     * @return list<array<string, mixed>>
     */
    public static function lista(PDO $db): array
    {
        try {
            $cadouri = $db->query('SELECT id, nume, imagine, descriere, prag, activ, valabil_de, valabil_pana, ordine FROM cadouri
                ORDER BY ordine ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
        return self::cuContinut($db, $cadouri);
    }

    public static function citeste(PDO $db, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            $stmt = $db->prepare('SELECT id, nume, imagine, descriere, prag, activ, valabil_de, valabil_pana, ordine FROM cadouri WHERE id = :id');
            $stmt->execute(['id' => $id]);
            $rand = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($rand)) {
            return null;
        }
        return self::cuContinut($db, [$rand])[0] ?? null;
    }

    /**
     * @param list<array<string, mixed>> $cadouri
     * @return list<array<string, mixed>>
     */
    private static function cuContinut(PDO $db, array $cadouri): array
    {
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $cadouri);
        $semne = implode(',', array_fill(0, count($ids), '?'));
        $continut = [];
        try {
            $stmt = $db->prepare(
                "SELECT cc.id, cc.cadou_id, cc.product_id, cc.cod_erp, cc.nume, cc.cantitate, cc.ordine,
                        p.id AS p_id, p.name AS p_name, p.sku AS p_sku, p.image_url AS p_image_url, p.out_of_stock AS p_out_of_stock,
                        p.is_active AS p_is_active, p.deleted_at AS p_deleted_at
                 FROM cadouri_continut cc
                 LEFT JOIN products p ON p.id = cc.product_id
                 WHERE cc.cadou_id IN ($semne)
                 ORDER BY cc.cadou_id ASC, cc.ordine ASC, cc.id ASC"
            );
            $stmt->execute($ids);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $continut[(int) $r['cadou_id']][] = self::articol($r);
            }
        } catch (Throwable) {
            $continut = [];
        }
        foreach ($cadouri as &$c) {
            $c['id'] = (int) $c['id'];
            $c['prag'] = round((float) $c['prag'], 2);
            $c['activ'] = (int) $c['activ'];
            $c['ordine'] = (int) $c['ordine'];
            $c['continut'] = $continut[(int) $c['id']] ?? [];
        }
        unset($c);
        return $cadouri;
    }

    /** Un rând al conținutului, cu produsul de pe site citit (sau codul din ERP). */
    private static function articol(array $r): array
    {
        $idProdus = (int) ($r['product_id'] ?? 0);
        $codErp = trim((string) ($r['cod_erp'] ?? ''));
        $deSite = $idProdus > 0;
        $produsBun = $deSite && (int) ($r['p_id'] ?? 0) > 0 && ($r['p_deleted_at'] ?? null) === null;
        return [
            'id' => (int) $r['id'],
            'tip' => $deSite ? 'produs' : 'erp',
            'product_id' => $deSite ? $idProdus : null,
            'cod_erp' => $deSite ? null : $codErp,
            'nume' => $deSite ? trim((string) ($r['p_name'] ?? '')) : trim((string) ($r['nume'] ?? '')),
            'nume_scris' => trim((string) ($r['nume'] ?? '')),
            'sku' => $deSite ? trim((string) ($r['p_sku'] ?? '')) : $codErp,
            'imagine' => $deSite ? trim((string) ($r['p_image_url'] ?? '')) : '',
            'cantitate' => max(1, (int) ($r['cantitate'] ?? 1)),
            'exista' => $deSite ? $produsBun : $codErp !== '',
            'epuizat' => $deSite ? (int) ($r['p_out_of_stock'] ?? 0) === 1 : false,
            'inactiv' => $deSite && (int) ($r['p_is_active'] ?? 1) !== 1,
        ];
    }

    // ── Stocul ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Ce cadouri au stoc pentru tot conținutul lor (hotărârea din 2 dec: celelalte nu se arată deloc).
     *
     * @param list<array<string, mixed>> $cadouri
     * @param list<array<string, mixed>> $liniiCos liniile sumarului coșului (cantitatea din coș a aceluiași produs se adună)
     * @return list<array<string, mixed>>
     */
    public static function cuStoc(?PDO $db, array $cadouri, array $liniiCos = []): array
    {
        if ($cadouri === []) {
            return [];
        }
        $stocuri = self::stocuri($db, $cadouri, $liniiCos);
        return array_values(array_filter($cadouri, static fn (array $c): bool => self::areStoc($c, $stocuri)));
    }

    /**
     * Stocul fiecărui articol, pentru editor și pentru filtrare: `true` (are stoc), `false` (fără stoc) sau `null` (stoc
     * necunoscut: un cod din ERP fără răspuns). Cheia: id-ul rândului din conținut.
     *
     * Un produs al cadoului care e un **pachet cu „Stoc din produsele componente”** (pluginul pachete_produse) urmează regula
     * pachetului: nu stocul sau bifa „epuizat” din fișa lui, ci produsele lui. Are stoc când fiecare produs din pachet ajunge
     * (disponibilul lui, ca la pachet: din ERP după SKU, altfel stocul de pe site) pentru cât cere cadoul (bucățile de pachet ×
     * cantitatea din pachet) plus cât ia deja coșul din același produs. Tot așa, un pachet bifat aflat în coș ia din stoc
     * produsele lui, nu pachetul: ele se adună la „cât e deja în coș” al oricărui produs sau cod din ERP al cadoului. Fără
     * pachete bifate (sau fără plugin), exact regula de dinainte.
     *
     * @param list<array<string, mixed>> $cadouri
     * @param list<array<string, mixed>> $liniiCos
     * @return array<int, ?bool>
     */
    public static function stocuri(?PDO $db, array $cadouri, array $liniiCos = []): array
    {
        // Pachetele cu stoc din produsele componente: id pachet => [[id, qty], …].
        $pachete = $db instanceof PDO && PacheteProduse::activ() ? PacheteProduse::pacheteCuStocDinComponente($db) : [];

        $inCosProdus = [];
        $inCosSku = [];
        foreach ($liniiCos as $l) {
            if (!is_array($l)) {
                continue;
            }
            $idP = (int) ($l['id'] ?? 0);
            $bucati = max(0, (int) ($l['quantity'] ?? 0));
            if (isset($pachete[$idP])) {
                // Pachetul bifat din coș: ies produsele lui.
                foreach ($pachete[$idP] as $element) {
                    $inCosProdus[$element['id']] = ($inCosProdus[$element['id']] ?? 0) + $bucati * $element['qty'];
                }
                continue;
            }
            $inCosProdus[$idP] = ($inCosProdus[$idP] ?? 0) + $bucati;
        }
        $skuPeProdus = [];
        if ($inCosProdus !== [] && $db instanceof PDO) {
            try {
                $ids = array_keys($inCosProdus);
                $stmt = $db->prepare('SELECT id, sku FROM products WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
                $stmt->execute($ids);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                    $sku = strtoupper(trim((string) ($r['sku'] ?? '')));
                    if ($sku !== '') {
                        $skuPeProdus[(int) $r['id']] = $sku;
                        $inCosSku[$sku] = ($inCosSku[$sku] ?? 0) + $inCosProdus[(int) $r['id']];
                    }
                }
            } catch (Throwable) {
            }
        }

        $erpPornit = ErpStock::enabled($db);
        $skuuri = [];
        $componente = [];
        foreach ($cadouri as $c) {
            foreach ((array) ($c['continut'] ?? []) as $a) {
                if ($a['tip'] === 'produs' && isset($pachete[(int) $a['product_id']])) {
                    foreach ($pachete[(int) $a['product_id']] as $element) {
                        $componente[$element['id']] = $element['id'];
                    }
                    continue;
                }
                $sku = trim((string) ($a['sku'] ?? ''));
                if ($sku !== '') {
                    $skuuri[strtoupper($sku)] = $sku;
                }
            }
        }
        $disponibil = $erpPornit && $skuuri !== [] ? ErpStock::availability($db, array_values($skuuri)) : [];
        // Disponibilul produselor pachetelor bifate din cadouri, socotit ca la pachet (ERP, altfel stocul de pe site).
        $disponibilComponente = $componente !== [] && $db instanceof PDO
            ? PacheteProduse::disponibilProduse($db, array_values($componente)) : [];

        $rezultat = [];
        foreach ($cadouri as $c) {
            // Același produs de două ori în același cadou se adună; un pachet bifat cere produsele lui.
            $cerut = [];
            foreach ((array) ($c['continut'] ?? []) as $a) {
                if ($a['tip'] === 'produs' && isset($pachete[(int) $a['product_id']])) {
                    foreach ($pachete[(int) $a['product_id']] as $element) {
                        $cerut['p' . $element['id']] = ($cerut['p' . $element['id']] ?? 0) + (int) $a['cantitate'] * $element['qty'];
                    }
                    continue;
                }
                $cheie = $a['tip'] === 'produs' ? 'p' . (int) $a['product_id'] : 'e' . strtoupper((string) $a['cod_erp']);
                $cerut[$cheie] = ($cerut[$cheie] ?? 0) + (int) $a['cantitate'];
            }
            foreach ((array) ($c['continut'] ?? []) as $a) {
                if (!$a['exista']) {
                    $rezultat[(int) $a['id']] = false;
                    continue;
                }
                $sku = strtoupper(trim((string) ($a['sku'] ?? '')));
                if ($a['tip'] === 'produs' && isset($pachete[(int) $a['product_id']])) {
                    // Pachetul bifat: fiecare produs al lui ajunge (un pachet bifat fără conținut n-are stoc).
                    $ajunge = $pachete[(int) $a['product_id']] !== [];
                    foreach ($pachete[(int) $a['product_id']] as $element) {
                        $nevoie = ($cerut['p' . $element['id']] ?? 0) + ($inCosProdus[$element['id']] ?? 0);
                        if (($disponibilComponente[$element['id']] ?? 0.0) + 0.00001 < $nevoie) {
                            $ajunge = false;
                        }
                    }
                    $rezultat[(int) $a['id']] = $ajunge;
                    continue;
                }
                if ($a['tip'] === 'produs') {
                    $nevoie = $cerut['p' . (int) $a['product_id']] + ($inCosProdus[(int) $a['product_id']] ?? 0);
                    if ($sku !== '' && array_key_exists($sku, $disponibil)) {
                        $rezultat[(int) $a['id']] = $disponibil[$sku] + 0.00001 >= $nevoie;
                    } else {
                        $rezultat[(int) $a['id']] = !$a['epuizat'];
                    }
                    continue;
                }
                // Cod din ERP: doar stocul din ERP; fără el, necunoscut (= nu se arată).
                if ($sku === '' || !array_key_exists($sku, $disponibil)) {
                    $rezultat[(int) $a['id']] = null;
                    continue;
                }
                $nevoie = $cerut['e' . $sku] + ($inCosSku[$sku] ?? 0);
                $rezultat[(int) $a['id']] = $disponibil[$sku] + 0.00001 >= $nevoie;
            }
        }
        return $rezultat;
    }

    /** @param array<int, ?bool> $stocuri */
    private static function areStoc(array $cadou, array $stocuri): bool
    {
        $continut = (array) ($cadou['continut'] ?? []);
        if ($continut === []) {
            return false;
        }
        foreach ($continut as $a) {
            if (($stocuri[(int) $a['id']] ?? null) !== true) {
                return false;
            }
        }
        return true;
    }

    // ── Starea din coș și din checkout ───────────────────────────────────────────────────────────────────────────────

    /**
     * Ce arată coșul și checkout-ul. `null` = nimic de arătat (pluginul nu permite lucruri noi, baza fără tabele, coșul gol,
     * niciun cadou activ cu stoc): pagina e cea de dinainte. Verifică și alegerea din sesiune: un cadou ales care nu mai e de
     * arătat sau nu mai e deblocat se scoate, iar `mesaj` spune de ce (fără bloc de cadouri, mesajul pleacă prin Flash).
     *
     * @param array<string, mixed> $summary sumarul coșului (CheckoutCalculator::buildSummary)
     * @return array{baza: float, cadouri: list<array<string, mixed>>, ales: int, mesaj: ?string, jeton: string}|null
     */
    public static function stare(?PDO $db, array $summary): ?array
    {
        if (!self::activ() || !$db instanceof PDO) {
            if (self::ales() > 0) {
                self::renunta();
            }
            return null;
        }
        $linii = is_array($summary['lines'] ?? null) ? $summary['lines'] : [];
        $cadouri = $linii === [] ? [] : self::cuStoc($db, self::deArata($db), $linii);
        $baza = self::bazaPrag($summary);
        $ales = self::ales();
        $mesaj = null;
        if ($ales > 0) {
            $gasit = null;
            foreach ($cadouri as $c) {
                if ((int) $c['id'] === $ales) {
                    $gasit = $c;
                }
            }
            if ($gasit === null) {
                self::renunta();
                $ales = 0;
                $mesaj = $linii === [] ? null : self::MESAJ_INDISPONIBIL;
            } elseif (!self::deblocat($baza, (float) $gasit['prag'])) {
                self::renunta();
                $ales = 0;
                $mesaj = sprintf(self::MESAJ_SUB_PRAG, (string) $gasit['nume'], self::lei((float) $gasit['prag']));
            }
        }
        if ($cadouri === []) {
            if ($mesaj !== null) {
                Flash::set('error', $mesaj);
            }
            return null;
        }
        foreach ($cadouri as &$c) {
            $c['deblocat'] = self::deblocat($baza, (float) $c['prag']);
            $c['lipsa'] = $c['deblocat'] ? 0.0 : round(max(0.0, (float) $c['prag'] - $baza), 2);
        }
        unset($c);
        return ['baza' => $baza, 'cadouri' => $cadouri, 'ales' => $ales, 'mesaj' => $mesaj, 'jeton' => self::jeton()];
    }

    /**
     * Alegerea unui cadou (POST /cos/cadou), verificată pe server: pluginul, un singur id, cadoul de arătat acum (activ, în
     * perioadă, cu stoc) și deblocat de coșul de acum. 0 = renunț.
     *
     * @param array<string, mixed> $summary
     * @return array{ok: bool, mesaj: string}
     */
    public static function alegeDinCerere(?PDO $db, mixed $valoare, array $summary): array
    {
        if (!self::activ() || !$db instanceof PDO) {
            return ['ok' => false, 'mesaj' => self::MESAJ_OPRIT];
        }
        if (!is_string($valoare) && !is_int($valoare)) {
            // cadou[]=1&cadou[]=2: mai multe cadouri odată.
            return ['ok' => false, 'mesaj' => self::MESAJ_UNUL];
        }
        $valoare = trim((string) $valoare);
        if ($valoare === '' || !ctype_digit($valoare) || strlen($valoare) > 9) {
            return ['ok' => false, 'mesaj' => self::MESAJ_INDISPONIBIL];
        }
        $id = (int) $valoare;
        if ($id === 0) {
            self::renunta();
            return ['ok' => true, 'mesaj' => 'Ai renunțat la cadou.'];
        }
        $linii = is_array($summary['lines'] ?? null) ? $summary['lines'] : [];
        $cadou = null;
        foreach ($linii === [] ? [] : self::cuStoc($db, self::deArata($db), $linii) as $c) {
            if ((int) $c['id'] === $id) {
                $cadou = $c;
            }
        }
        if ($cadou === null) {
            return ['ok' => false, 'mesaj' => self::MESAJ_INDISPONIBIL];
        }
        if (!self::deblocat(self::bazaPrag($summary), (float) $cadou['prag'])) {
            return ['ok' => false, 'mesaj' => self::MESAJ_BLOCAT];
        }
        self::alege($id);
        return ['ok' => true, 'mesaj' => 'Ai ales cadoul „' . (string) $cadou['nume'] . '”.'];
    }

    // ── Comanda ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * La plasarea comenzii: cadoul ales, verificat din nou (pluginul, activ, perioada, pragul pe sumarul final, stocul), cu
     * liniile de scris. `ok = false` = comanda nu se plasează (clientul e întors în coș cu `mesaj`; alegerea e scoasă).
     * Fără alegere sau cu pluginul care nu mai permite lucruri noi: `ok`, fără cadou (alegerea rămasă se scoate în tăcere).
     *
     * @param array<string, mixed> $summary
     * @return array{ok: bool, mesaj: ?string, cadou: ?array<string, mixed>}
     */
    public static function pentruComanda(?PDO $db, array $summary): array
    {
        $id = self::ales();
        if ($id <= 0) {
            return ['ok' => true, 'mesaj' => null, 'cadou' => null];
        }
        if (!self::activ() || !$db instanceof PDO) {
            self::renunta();
            return ['ok' => true, 'mesaj' => null, 'cadou' => null];
        }
        $linii = is_array($summary['lines'] ?? null) ? $summary['lines'] : [];
        $cadou = null;
        foreach (self::cuStoc($db, self::deArata($db), $linii) as $c) {
            if ((int) $c['id'] === $id) {
                $cadou = $c;
            }
        }
        if ($cadou === null) {
            self::renunta();
            return ['ok' => false, 'mesaj' => self::MESAJ_INDISPONIBIL . ' Poți alege alt cadou sau plasa comanda fără.', 'cadou' => null];
        }
        if (!self::deblocat(self::bazaPrag($summary), (float) $cadou['prag'])) {
            self::renunta();
            return ['ok' => false, 'mesaj' => sprintf(self::MESAJ_SUB_PRAG, (string) $cadou['nume'], self::lei((float) $cadou['prag'])),
                'cadou' => null];
        }
        return ['ok' => true, 'mesaj' => null, 'cadou' => $cadou];
    }

    /**
     * Liniile cadoului pe comandă (în tranzacția comenzii, după liniile cumpărate): prețul 0, „(Cadou)” în nume, produsul de
     * pe site sau codul din ERP. Plus cadoul pe rândul comenzii. Totalurile comenzii nu se ating.
     *
     * @param array<string, mixed> $cadou
     */
    public static function scrieComanda(PDO $db, int $orderId, array $cadou): void
    {
        $db->prepare('UPDATE orders SET cadou_id = :c, cadou_nume = :n WHERE id = :id')
            ->execute(['c' => (int) $cadou['id'], 'n' => mb_substr((string) $cadou['nume'], 0, self::MAX_NUME), 'id' => $orderId]);
        $ins = $db->prepare(
            'INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, line_total, cadou_id, cadou_cod_erp)
             VALUES (:order_id, :product_id, :product_name, :quantity, 0, 0, :cadou_id, :cod_erp)'
        );
        foreach ((array) $cadou['continut'] as $a) {
            $nume = trim((string) $a['nume']);
            if ($nume === '') {
                $nume = $a['tip'] === 'erp' ? (string) $a['cod_erp'] : 'Produs';
            }
            $ins->execute([
                'order_id' => $orderId,
                'product_id' => $a['tip'] === 'produs' ? (int) $a['product_id'] : null,
                'product_name' => self::numeLinie($nume),
                'quantity' => (int) $a['cantitate'],
                'cadou_id' => (int) $cadou['id'],
                'cod_erp' => $a['tip'] === 'erp' ? mb_substr((string) $a['cod_erp'], 0, 64) : null,
            ]);
        }
    }

    /** Numele liniei de cadou: „<produs> (Cadou)”, în cele 190 de caractere ale coloanei. */
    public static function numeLinie(string $nume): string
    {
        return mb_substr(trim($nume), 0, 180) . ' (Cadou)';
    }

    /**
     * Liniile de cadou ale unei comenzi (id-urile din `order_items` => codul din ERP sau ''). [] fără cadou sau pe o bază
     * fără migrare. Pentru ERP (`ErpSync::buildLines`), emailuri și Admin → Comenzi.
     *
     * @return array<int, string>
     */
    public static function liniiComanda(PDO $db, int $orderId): array
    {
        try {
            $stmt = $db->prepare('SELECT id, cadou_cod_erp FROM order_items WHERE order_id = :id AND cadou_id IS NOT NULL');
            $stmt->execute(['id' => $orderId]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[(int) $r['id']] = trim((string) ($r['cadou_cod_erp'] ?? ''));
            }
            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Condiția SQL care scoate liniile de cadou (prețul 0) din numărătorile de vânzări: „cele mai vândute” din magazin și
     * din newslettere, declanșatorul automatizărilor „a cumpărat”. Doar pe o bază la zi cu migrările (coloana există);
     * altfel '' (o bază încă nemigrată n-are linii de cadou). Fără linii de cadou, rezultatul e același.
     */
    public static function faraLiniiCadou(?PDO $db, string $alias = 'oi'): string
    {
        if (!$db instanceof PDO || Migrari\Garda::stare($db) !== 'la_zi') {
            return '';
        }
        return ' AND ' . $alias . '.cadou_id IS NULL';
    }

    /**
     * Contul clientului: `cadou_nume` și liniile cadoului (`cadou_linii`: „1 × Ceai Demo”) pe comenzile cu cadou; celelalte
     * rânduri rămân neatinse. Pe o bază fără migrare, lista e cea primită.
     *
     * @param list<array<string, mixed>> $comenzi
     * @return list<array<string, mixed>>
     */
    public static function cuNumeCadou(PDO $db, array $comenzi): array
    {
        $ids = array_values(array_filter(array_map(static fn (array $o): int => (int) ($o['id'] ?? 0), $comenzi)));
        if ($ids === []) {
            return $comenzi;
        }
        try {
            $semne = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $db->prepare("SELECT id, cadou_nume FROM orders WHERE cadou_id IS NOT NULL AND id IN ($semne)");
            $stmt->execute($ids);
            $nume = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $nume[(int) $r['id']] = (string) ($r['cadou_nume'] ?? '');
            }
            if ($nume === []) {
                return $comenzi;
            }
            $stmt = $db->prepare('SELECT order_id, product_name, quantity FROM order_items WHERE cadou_id IS NOT NULL AND order_id IN ('
                . implode(',', array_fill(0, count($nume), '?')) . ') ORDER BY id');
            $stmt->execute(array_keys($nume));
            $linii = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $linii[(int) $r['order_id']][] = (int) $r['quantity'] . ' × ' . (string) $r['product_name'];
            }
        } catch (Throwable) {
            return $comenzi;
        }
        foreach ($comenzi as &$o) {
            $id = (int) ($o['id'] ?? 0);
            if (isset($nume[$id])) {
                $o['cadou_nume'] = $nume[$id];
                $o['cadou_linii'] = $linii[$id] ?? [];
            }
        }
        unset($o);
        return $comenzi;
    }

    /** Comanda are un cadou? (Admin → Comenzi: produsele ei nu se editează pe site.) */
    public static function comandaAreCadou(PDO $db, int $orderId): bool
    {
        try {
            $stmt = $db->prepare('SELECT cadou_id FROM orders WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $orderId]);
            return (int) $stmt->fetchColumn() > 0;
        } catch (Throwable) {
            return false;
        }
    }

    // ── Adminul ────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Un cadou nou (formularul gol). */
    public static function nou(): array
    {
        return ['id' => 0, 'nume' => '', 'imagine' => '', 'descriere' => '', 'prag' => 0.0, 'activ' => 1, 'valabil_de' => null,
            'valabil_pana' => null, 'ordine' => 0, 'continut' => []];
    }

    /**
     * Cadoul din formularul adminului, verificat. Conținutul: `continut_tip[]` (produs | erp), `continut_produs[]`,
     * `continut_cod[]`, `continut_nume[]`, `continut_cantitate[]`, în ordinea din formular.
     *
     * @param array<string, mixed> $post
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public static function dinFormular(PDO $db, array $post, int $id): array
    {
        $erori = [];
        $nume = self::text($post['nume'] ?? '', self::MAX_NUME);
        if ($nume === '') {
            $erori[] = 'Scrie numele cadoului.';
        }
        $descriere = self::text($post['descriere'] ?? '', self::MAX_DESCRIERE);
        $pragText = str_replace([' ', ','], ['', '.'], trim((string) ($post['prag'] ?? '')));
        $prag = is_numeric($pragText) ? round((float) $pragText, 2) : -1.0;
        if ($prag < 0 || $prag > 1000000) {
            $erori[] = 'Pragul trebuie să fie o sumă în lei (0 sau mai mult).';
            $prag = 0.0;
        }
        $de = self::dinCamp($post['valabil_de'] ?? '');
        $pana = self::dinCamp($post['valabil_pana'] ?? '');
        if (trim((string) ($post['valabil_de'] ?? '')) !== '' && $de === null) {
            $erori[] = 'Data de început nu e o dată.';
        }
        if (trim((string) ($post['valabil_pana'] ?? '')) !== '' && $pana === null) {
            $erori[] = 'Data de sfârșit nu e o dată.';
        }
        if ($de !== null && $pana !== null && $pana < $de) {
            $erori[] = 'Perioada se termină înainte să înceapă.';
        }
        $ordineText = trim((string) ($post['ordine'] ?? '0'));
        $ordine = preg_match('/^-?\d{1,6}$/', $ordineText) === 1 ? (int) $ordineText : 0;

        $imagine = trim((string) ($post['imagine'] ?? ''));
        if ($imagine !== '' && !self::imagineDinGalerie($db, $imagine)) {
            $erori[] = 'Poza aleasă nu e în galerie. Încarc-o sau alege-o din galerie.';
            $imagine = '';
        }

        $tipuri = is_array($post['continut_tip'] ?? null) ? array_values($post['continut_tip']) : [];
        $produse = is_array($post['continut_produs'] ?? null) ? array_values($post['continut_produs']) : [];
        $coduri = is_array($post['continut_cod'] ?? null) ? array_values($post['continut_cod']) : [];
        $numeErp = is_array($post['continut_nume'] ?? null) ? array_values($post['continut_nume']) : [];
        $cantitati = is_array($post['continut_cantitate'] ?? null) ? array_values($post['continut_cantitate']) : [];
        $continut = [];
        $idProduse = [];
        foreach ($tipuri as $i => $tip) {
            $tip = is_string($tip) ? $tip : '';
            $cantText = trim((string) (is_scalar($cantitati[$i] ?? null) ? $cantitati[$i] : '1'));
            $cant = ctype_digit($cantText) ? (int) $cantText : 0;
            if ($tip === 'produs') {
                $idP = ctype_digit(trim((string) (is_scalar($produse[$i] ?? null) ? $produse[$i] : ''))) ? (int) $produse[$i] : 0;
                if ($idP <= 0) {
                    continue; // rând gol
                }
                if ($cant < 1 || $cant > 99) {
                    $erori[] = 'Cantitatea fiecărui produs e între 1 și 99.';
                    $cant = 1;
                }
                $continut[] = ['tip' => 'produs', 'product_id' => $idP, 'cod_erp' => null, 'nume' => null, 'cantitate' => $cant];
                $idProduse[$idP] = $idP;
            } elseif ($tip === 'erp') {
                $cod = self::text(is_scalar($coduri[$i] ?? null) ? $coduri[$i] : '', 64);
                $numeA = self::text(is_scalar($numeErp[$i] ?? null) ? $numeErp[$i] : '', 180);
                if ($cod === '' && $numeA === '') {
                    continue; // rând gol
                }
                if ($cod === '' || preg_match('/^[\p{L}\p{N}._\/ -]{1,64}$/u', $cod) !== 1) {
                    $erori[] = 'Codul din ERP lipsește sau are caractere nepermise (litere, cifre, . _ / - și spații).';
                }
                if ($numeA === '') {
                    $erori[] = 'Scrie numele produsului cu codul „' . $cod . '” (apare pe comandă și pe factură).';
                }
                if ($cant < 1 || $cant > 99) {
                    $erori[] = 'Cantitatea fiecărui produs e între 1 și 99.';
                    $cant = 1;
                }
                $continut[] = ['tip' => 'erp', 'product_id' => null, 'cod_erp' => $cod, 'nume' => $numeA, 'cantitate' => $cant];
            }
        }
        if ($continut === []) {
            $erori[] = 'Adaugă cel puțin un produs în cadou (din magazin sau un cod din ERP).';
        }
        if (count($continut) > self::MAX_CONTINUT) {
            $erori[] = 'Un cadou are cel mult ' . self::MAX_CONTINUT . ' produse.';
        }
        if ($idProduse !== []) {
            $stmt = $db->prepare('SELECT id FROM products WHERE deleted_at IS NULL AND id IN (' . implode(',', array_fill(0, count($idProduse), '?')) . ')');
            $stmt->execute(array_values($idProduse));
            $gasite = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if (count($gasite) !== count($idProduse)) {
                $erori[] = 'Un produs ales nu mai există în magazin.';
            }
        }
        $cadou = [
            'id' => $id, 'nume' => $nume, 'imagine' => $imagine, 'descriere' => $descriere, 'prag' => $prag,
            'activ' => isset($post['activ']) ? 1 : 0, 'valabil_de' => $de, 'valabil_pana' => $pana, 'ordine' => $ordine,
            'continut' => $continut,
        ];
        return [$cadou, array_values(array_unique($erori))];
    }

    /** Salvează (nou sau existent) într-o tranzacție; conținutul se rescrie întreg. Întoarce id-ul. */
    public static function salveaza(PDO $db, array $cadou): int
    {
        $db->beginTransaction();
        try {
            $date = ['nume' => $cadou['nume'], 'imagine' => $cadou['imagine'] !== '' ? $cadou['imagine'] : null,
                'descriere' => $cadou['descriere'] !== '' ? $cadou['descriere'] : null, 'prag' => $cadou['prag'],
                'activ' => (int) $cadou['activ'], 'de' => $cadou['valabil_de'], 'pana' => $cadou['valabil_pana'],
                'ordine' => (int) $cadou['ordine']];
            $id = (int) $cadou['id'];
            if ($id > 0) {
                $db->prepare('UPDATE cadouri SET nume = :nume, imagine = :imagine, descriere = :descriere, prag = :prag, activ = :activ,
                    valabil_de = :de, valabil_pana = :pana, ordine = :ordine WHERE id = :id')->execute($date + ['id' => $id]);
                $db->prepare('DELETE FROM cadouri_continut WHERE cadou_id = :id')->execute(['id' => $id]);
            } else {
                $db->prepare('INSERT INTO cadouri (nume, imagine, descriere, prag, activ, valabil_de, valabil_pana, ordine)
                    VALUES (:nume, :imagine, :descriere, :prag, :activ, :de, :pana, :ordine)')->execute($date);
                $id = (int) $db->lastInsertId();
            }
            $ins = $db->prepare('INSERT INTO cadouri_continut (cadou_id, product_id, cod_erp, nume, cantitate, ordine)
                VALUES (:c, :p, :cod, :nume, :cant, :ord)');
            foreach (array_values((array) $cadou['continut']) as $i => $a) {
                $ins->execute(['c' => $id, 'p' => $a['product_id'], 'cod' => $a['cod_erp'], 'nume' => $a['nume'],
                    'cant' => (int) $a['cantitate'], 'ord' => $i]);
            }
            $db->commit();
            return $id;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function sterge(PDO $db, int $id): bool
    {
        if ($id <= 0 || self::citeste($db, $id) === null) {
            return false;
        }
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM cadouri_continut WHERE cadou_id = :id')->execute(['id' => $id]);
            $db->prepare('DELETE FROM cadouri WHERE id = :id')->execute(['id' => $id]);
            $db->commit();
            return true;
        } catch (Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return false;
        }
    }

    /** Starea unui cadou în listă: „activ”, „programat”, „încheiat”, „oprit”. */
    public static function stareAdmin(array $c, ?string $acum = null): string
    {
        $acum ??= self::acum();
        if ((int) ($c['activ'] ?? 0) !== 1) {
            return 'oprit';
        }
        if (($c['valabil_de'] ?? null) !== null && (string) $c['valabil_de'] > $acum) {
            return 'programat';
        }
        if (($c['valabil_pana'] ?? null) !== null && (string) $c['valabil_pana'] < $acum) {
            return 'incheiat';
        }
        return 'activ';
    }

    public const STARI = ['activ' => 'Activ acum', 'programat' => 'Programat', 'incheiat' => 'Încheiat', 'oprit' => 'Oprit'];

    /** Perioada, pentru listă: „oricând”, „din 1.12.2026 10:00”, „1.12.2026 10:00 – 24.12.2026 23:59”. */
    public static function perioada(array $c): string
    {
        $f = static fn (?string $v): string => $v === null ? '' : date('j.m.Y H:i', (int) strtotime($v));
        $de = $c['valabil_de'] ?? null;
        $pana = $c['valabil_pana'] ?? null;
        if ($de === null && $pana === null) {
            return 'oricând';
        }
        if ($pana === null) {
            return 'din ' . $f($de);
        }
        if ($de === null) {
            return 'până la ' . $f($pana);
        }
        return $f($de) . ' – ' . $f($pana);
    }

    public static function pentruCamp(mixed $valoare): string
    {
        if (!is_string($valoare) || trim($valoare) === '') {
            return '';
        }
        $t = strtotime($valoare);
        return $t === false ? '' : date('Y-m-d\TH:i', $t);
    }

    /** Un câmp `datetime-local` (sau gol) → `Y-m-d H:i:s`; altfel null. */
    public static function dinCamp(mixed $valoare): ?string
    {
        $valoare = is_string($valoare) ? trim($valoare) : '';
        if ($valoare === '' || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $valoare) !== 1) {
            return null;
        }
        $t = strtotime(str_replace('T', ' ', $valoare));
        return $t === false ? null : date('Y-m-d H:i:s', $t);
    }

    /** Poza e una din galerie (sau încărcată acum, deci tot în galerie). Nimic altceva nu ajunge în `src` pe site. */
    public static function imagineDinGalerie(PDO $db, string $url): bool
    {
        if ($url === '' || strlen($url) > 500) {
            return false;
        }
        try {
            $stmt = $db->prepare('SELECT 1 FROM gallery_images WHERE image_url = :u LIMIT 1');
            $stmt->execute(['u' => $url]);
            return $stmt->fetchColumn() !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Pozele din galerie pentru alegere (cele mai noi întâi).
     *
     * @return list<array{image_url: string, title: string}>
     */
    public static function pozeGalerie(PDO $db, int $limita = 120): array
    {
        try {
            $stmt = $db->query("SELECT image_url, title FROM gallery_images
                WHERE (media_type IS NULL OR media_type = '' OR media_type = 'image') AND image_url <> ''
                ORDER BY id DESC LIMIT " . max(1, min(500, $limita)));
            return array_map(static fn (array $r): array => ['image_url' => (string) $r['image_url'], 'title' => (string) ($r['title'] ?? '')],
                $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Produsele pentru alegerea conținutului: toate cele neșterse, și ascunse sau inactive (marcate).
     *
     * @return list<array<string, mixed>>
     */
    public static function produsePentruEditor(PDO $db): array
    {
        try {
            return $db->query('SELECT id, name, sku, is_active, out_of_stock FROM products WHERE deleted_at IS NULL ORDER BY name, id')
                ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
    }

    /** Un text de o linie, fără caractere de control, tăiat. */
    public static function text(mixed $valoare, int $max): string
    {
        $valoare = is_string($valoare) ? $valoare : (is_scalar($valoare) ? (string) $valoare : '');
        $valoare = (string) preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}]+/u', ' ', $valoare);
        $valoare = trim((string) preg_replace('/\s+/u', ' ', $valoare));
        return mb_substr($valoare, 0, $max);
    }

    /** Poza unui card: a cadoului, altfel a primului produs de pe site, altfel imaginea de rezervă. */
    public static function pozaCard(array $c): string
    {
        $poza = trim((string) ($c['imagine'] ?? ''));
        if ($poza === '') {
            foreach ((array) ($c['continut'] ?? []) as $a) {
                if (trim((string) ($a['imagine'] ?? '')) !== '') {
                    $poza = trim((string) $a['imagine']);
                    break;
                }
            }
        }
        return $poza !== '' ? $poza : '/assets/img/product-placeholder.svg';
    }

    /** „1 × Ceai Demo, 2 × Mostră demo”: ce primește clientul. */
    public static function rezumatContinut(array $c): string
    {
        $parti = [];
        foreach ((array) ($c['continut'] ?? []) as $a) {
            $nume = trim((string) ($a['nume'] ?? ''));
            if ($nume === '') {
                $nume = (string) ($a['cod_erp'] ?? 'Produs');
            }
            $parti[] = (int) $a['cantitate'] . ' × ' . $nume;
        }
        return implode(', ', $parti);
    }
}

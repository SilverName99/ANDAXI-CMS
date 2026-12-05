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
 *  - **Mărimile** (hotărârea proprietarului din 2 dec: un cadou își are mărimile în el; `cadouri_checkout/0089`): un rând din
 *    conținut poate avea o etichetă de variantă (`varianta`, de exemplu „23-26”). Rândurile fără etichetă intră mereu în cadou;
 *    cele cu etichetă sunt alternative: clientul alege exact o etichetă și primește toate rândurile ei. Se oferă doar variantele
 *    cu stoc pe toate rândurile lor (aceeași regulă a stocului); fără nicio variantă cu stoc, cadoul nu apare. Varianta aleasă
 *    stă lângă id în sesiune (`cadou_varianta`) și se verifică din nou la fiecare afișare și la plasare.
 *  - **Pe comandă** (`pentruComanda`, `scrieComanda`): totul se verifică din nou pe server la plasare (pluginul, cadoul activ și
 *    în perioadă, pragul, stocul, un singur cadou, varianta); fiecare produs al cadoului (al variantei alese) devine o linie în
 *    `order_items` cu prețul 0 și „(Cadou)” în nume (`cadou_id`, `cadou_cod_erp`), după ce totalurile s-au socotit: subtotalul,
 *    TVA-ul, totalul și suma plătită (card, OP, ramburs) nu se schimbă.
 *  - **Textele** blocului (titlul, subtitlul, mesajul alegerii, butoanele checkout-ului) se scriu în admin (`texte`, în
 *    `settings`, cheile `cadouri_text_*`); gol = textul de azi.
 *
 * Fără niciun cadou de arătat (sau cu pluginul oprit, ori „se oprește”: nu începe nimic nou) coșul, checkout-ul, comanda și
 * ERP-ul sunt octet cu octet cele de dinainte; pe o bază fără tabelele migrării `cadouri_checkout/0087` nimic nu se arată.
 */
final class CadouriCheckout
{
    public const PLUGIN = 'cadouri_checkout';

    /** Cheia din sesiunea coșului (`$_SESSION['cart']`) cu id-ul cadoului ales. */
    public const CHEIE_SESIUNE = 'cadou';

    /** Cheia din sesiunea coșului cu varianta (mărimea) aleasă a cadoului; lipsă = fără variantă. */
    public const CHEIE_SESIUNE_VARIANTA = 'cadou_varianta';

    /** Jetonul formularului de alegere (sesiunea vizitatorului). */
    public const CHEIE_JETON = 'cadouri_jeton';

    public const MAX_CONTINUT = 12;
    public const MAX_NUME = 160;
    public const MAX_DESCRIERE = 300;
    public const MAX_VARIANTA = 40;

    public const MESAJ_SUB_PRAG = 'Cadoul „%s” a fost scos: valoarea produselor din coș a scăzut sub %s.';
    public const MESAJ_INDISPONIBIL = 'Cadoul ales nu mai este disponibil și a fost scos din comandă.';
    public const MESAJ_BLOCAT = 'Cadoul ales nu este încă deblocat pentru acest coș.';
    public const MESAJ_UNUL = 'Poți alege un singur cadou pe comandă.';
    public const MESAJ_JETON = 'Pagina a expirat. Reîncarcă și alege din nou cadoul.';
    public const MESAJ_OPRIT = 'Cadourile nu mai pot fi alese acum.';
    public const MESAJ_MARIME = 'Alege mărimea cadoului.';
    public const MESAJ_MARIME_FARA_STOC = 'Mărimea aleasă nu mai este pe stoc. Alege altă mărime.';
    public const MESAJ_MARIME_SCOASA = 'Cadoul „%s” a fost scos: mărimea %s nu mai este pe stoc. Îl poți alege din nou, cu altă mărime.';

    /**
     * Textele blocului de cadouri, editabile în Marketing → Cadouri → „Texte” (cheile din `settings`): textul de azi când
     * setarea lipsește sau e goală; lungimea maximă. `{cadou}` = numele cadoului (cu mărimea), `{suma}` = cât mai lipsește.
     */
    public const TEXTE = [
        'cadouri_text_titlu' => ['Alege un cadou', 120],
        'cadouri_text_subtitlu' => ['Un singur cadou pe comandă. Se deblochează după valoarea produselor din coș (cu reducerile, fără transport).', 300],
        'cadouri_text_ales' => ['Ai ales: {cadou}. Primești cadoul în colet, la preț 0.', 300],
        'cadouri_text_alege' => ['Alege cadoul', 60],
        'cadouri_text_modifica' => ['Modifică', 60],
        'cadouri_text_mai_adauga' => ['Mai adaugă {suma} ca să primești un cadou', 200],
    ];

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

    /** Varianta (mărimea) aleasă, '' fără variantă. Doar un text scurt, fără caractere de control (oricum verificat la folosire). */
    public static function alesVarianta(): string
    {
        $v = $_SESSION['cart'][self::CHEIE_SESIUNE_VARIANTA] ?? '';
        return is_string($v) ? self::eticheta($v) : '';
    }

    public static function alege(int $id, string $varianta = ''): void
    {
        if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
            Cart::items();
        }
        $_SESSION['cart'][self::CHEIE_SESIUNE] = max(0, $id);
        $varianta = self::eticheta($varianta);
        if ($varianta !== '') {
            $_SESSION['cart'][self::CHEIE_SESIUNE_VARIANTA] = $varianta;
        } else {
            unset($_SESSION['cart'][self::CHEIE_SESIUNE_VARIANTA]);
        }
    }

    public static function renunta(): void
    {
        if (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) {
            unset($_SESSION['cart'][self::CHEIE_SESIUNE], $_SESSION['cart'][self::CHEIE_SESIUNE_VARIANTA]);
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
        // Varianta (cadouri_checkout/0089); pe o bază încă fără coloană (codul urcat, migrarea nerulată) rândurile se citesc
        // fără ea, deci fără mărimi, ca înainte.
        foreach (['cc.varianta', 'NULL AS varianta'] as $coloanaVarianta) {
            try {
                $stmt = $db->prepare(
                    "SELECT cc.id, cc.cadou_id, cc.product_id, cc.cod_erp, cc.nume, cc.cantitate, cc.ordine, $coloanaVarianta,
                            p.id AS p_id, p.name AS p_name, p.sku AS p_sku, p.image_url AS p_image_url, p.out_of_stock AS p_out_of_stock,
                            p.is_active AS p_is_active, p.deleted_at AS p_deleted_at
                     FROM cadouri_continut cc
                     LEFT JOIN products p ON p.id = cc.product_id
                     WHERE cc.cadou_id IN ($semne)
                     ORDER BY cc.cadou_id ASC, cc.ordine ASC, cc.id ASC"
                );
                $stmt->execute($ids);
                $continut = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                    $continut[(int) $r['cadou_id']][] = self::articol($r);
                }
                break;
            } catch (Throwable $e) {
                $continut = [];
                // A doua citire (fără coloană) doar când lipsește coloana `varianta` (MySQL/MariaDB 1054, SQLSTATE 42S22).
                // Orice altă eroare lasă cadourile fără conținut (nu se mai oferă), ca un cadou cu mărimi să nu treacă drept
                // unul fără mărimi și să pună pe comandă toate mărimile.
                $info = $e instanceof \PDOException ? $e->errorInfo : null;
                $coloanaLipsa = (is_array($info) && (int) ($info[1] ?? 0) === 1054) || ($e instanceof \PDOException && (string) $e->getCode() === '42S22');
                if (!$coloanaLipsa) {
                    break;
                }
            }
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
            'varianta' => self::eticheta($r['varianta'] ?? ''),
        ];
    }

    // ── Mărimile (variantele) ─────────────────────────────────────────────────────────────────────────────────────────

    /** O etichetă de variantă: un text de o linie, cel mult MAX_VARIANTA caractere ('' = fără variantă). */
    public static function eticheta(mixed $valoare): string
    {
        return self::text($valoare, self::MAX_VARIANTA);
    }

    /**
     * Etichetele variantelor unui cadou, în ordinea primului rând (fără duplicate). [] = cadoul n-are mărimi.
     *
     * @return list<string>
     */
    public static function variante(array $cadou): array
    {
        $out = [];
        foreach ((array) ($cadou['continut'] ?? []) as $a) {
            $v = (string) ($a['varianta'] ?? '');
            if ($v !== '' && !in_array($v, $out, true)) {
                $out[] = $v;
            }
        }
        return $out;
    }

    /**
     * Rândurile pe care le primește clientul cu varianta $v: cele fără etichetă (mereu) și cele cu eticheta $v. Fără variantă
     * (''), doar cele fără etichetă (un cadou fără mărimi: tot conținutul).
     *
     * @return list<array<string, mixed>>
     */
    public static function continutVarianta(array $cadou, string $v): array
    {
        return array_values(array_filter((array) ($cadou['continut'] ?? []), static function (array $a) use ($v): bool {
            $eticheta = (string) ($a['varianta'] ?? '');
            return $eticheta === '' || $eticheta === $v;
        }));
    }

    /** Numele cadoului cu mărimea: „Șosete demo, mărimea 23-26” (pe comandă, în mesaje). */
    public static function numeCuVarianta(array $cadou, string $v): string
    {
        $nume = (string) ($cadou['nume'] ?? '');
        return $v === '' ? $nume : $nume . ', mărimea ' . $v;
    }

    /**
     * Cadourile „virtuale” pentru stoc: unul pe variantă (rândurile mereu + ale variantei), sau cadoul însuși fără mărimi.
     *
     * @param list<array<string, mixed>> $cadouri
     * @return list<array{index: int, varianta: string, cadou: array<string, mixed>}>
     */
    private static function peVariante(array $cadouri): array
    {
        $out = [];
        foreach (array_values($cadouri) as $i => $c) {
            $variante = self::variante($c);
            if ($variante === []) {
                $out[] = ['index' => $i, 'varianta' => '', 'cadou' => $c];
                continue;
            }
            foreach ($variante as $v) {
                $out[] = ['index' => $i, 'varianta' => $v, 'cadou' => ['continut' => self::continutVarianta($c, $v)] + $c];
            }
        }
        return $out;
    }

    // ── Stocul ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Ce cadouri au stoc pentru tot conținutul lor (hotărârea din 2 dec: celelalte nu se arată deloc). Un cadou cu mărimi are
     * stoc când cel puțin o mărime are stoc pe toate rândurile ei (cele fără etichetă plus ale ei); fiecare cadou primit înapoi
     * are `variante_stoc`: mărimile cu stoc, în ordinea lor ([] la un cadou fără mărimi).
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
        $cadouri = array_values($cadouri);
        $virtuale = self::peVariante($cadouri);
        $stocuri = self::stocuriPeCadou($db, array_column($virtuale, 'cadou'), $liniiCos);
        $cuStoc = [];
        foreach ($virtuale as $k => $v) {
            if (self::areStoc($v['cadou'], $stocuri[$k] ?? [])) {
                $cuStoc[$v['index']][] = $v['varianta'];
            }
        }
        $out = [];
        foreach ($cadouri as $i => $c) {
            if (!isset($cuStoc[$i])) {
                continue;
            }
            $c['variante_stoc'] = array_values(array_filter($cuStoc[$i], static fn (string $v): bool => $v !== ''));
            $out[] = $c;
        }
        return $out;
    }

    /**
     * Stocul fiecărui articol, pentru editor și pentru filtrare: `true` (are stoc), `false` (fără stoc) sau `null` (stoc
     * necunoscut: un cod din ERP fără răspuns). Cheia: id-ul rândului din conținut. La un cadou cu mărimi, un rând al unei mărimi
     * se socotește cu rândurile mereu prezente ale aceleiași mărimi; un rând fără etichetă are stoc dacă are în cel puțin o mărime.
     *
     * @param list<array<string, mixed>> $cadouri
     * @param list<array<string, mixed>> $liniiCos
     * @return array<int, ?bool>
     */
    public static function stocuri(?PDO $db, array $cadouri, array $liniiCos = []): array
    {
        $virtuale = self::peVariante(array_values($cadouri));
        $stocuri = self::stocuriPeCadou($db, array_column($virtuale, 'cadou'), $liniiCos);
        $rezultat = [];
        $comune = [];
        foreach ($virtuale as $k => $v) {
            foreach ((array) $v['cadou']['continut'] as $a) {
                $idRand = (int) $a['id'];
                $stare = $stocuri[$k][$idRand] ?? null;
                if ((string) ($a['varianta'] ?? '') !== '') {
                    $rezultat[$idRand] = $stare;
                } else {
                    $comune[$idRand][] = $stare;
                }
            }
        }
        foreach ($comune as $idRand => $stari) {
            $rezultat[$idRand] = in_array(true, $stari, true) ? true : (in_array(null, $stari, true) ? null : false);
        }
        return $rezultat;
    }

    /**
     * Stocul rândurilor fiecărui cadou dat (fiecare socotit singur: cât cere el plus ce ia coșul), în ordinea cadourilor.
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
     * @return list<array<int, ?bool>>
     */
    private static function stocuriPeCadou(?PDO $db, array $cadouri, array $liniiCos = []): array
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

        $toate = [];
        foreach (array_values($cadouri) as $c) {
            $rezultat = [];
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
            $toate[] = $rezultat;
        }
        return $toate;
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
     * Cu mărimi: `varianta` e mărimea aleasă (verificată: una cu stoc, altfel alegerea se scoate cu nota ei). `texte` sunt textele
     * blocului (setările site-ului), `deschide` = id-ul cadoului a cărui fereastră de mărimi se deschide la încărcare și
     * `alegeDeschis` = fereastra de alegere din checkout deschisă (doar fără JavaScript: `?cadou_marimi=<id>`, `?cadouri=alege`).
     *
     * @param array<string, mixed> $summary sumarul coșului (CheckoutCalculator::buildSummary)
     * @return array{baza: float, cadouri: list<array<string, mixed>>, ales: int, varianta: string, mesaj: ?string, jeton: string,
     *     texte: array<string, string>, deschide: int, alegeDeschis: bool}|null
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
        $varianta = $ales > 0 ? self::alesVarianta() : '';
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
                $mesaj = sprintf(self::MESAJ_SUB_PRAG, self::numeCuVarianta($gasit, $varianta), self::lei((float) $gasit['prag']));
            } elseif (self::variante($gasit) !== [] && !in_array($varianta, (array) $gasit['variante_stoc'], true)) {
                // Mărimea aleasă nu mai are stoc (sau lipsește): alegerea se scoate, cadoul rămâne de ales cu altă mărime.
                self::renunta();
                $ales = 0;
                $mesaj = $varianta === '' ? self::MESAJ_MARIME : sprintf(self::MESAJ_MARIME_SCOASA, (string) $gasit['nume'], $varianta);
            } elseif (self::variante($gasit) === [] && $varianta !== '') {
                // Cadoul nu (mai) are mărimi: varianta rămasă în sesiune nu mai înseamnă nimic.
                self::alege($ales);
                $varianta = '';
            }
        }
        if ($ales === 0) {
            $varianta = '';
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
        // Doar un text (o adresă scrisă de mână cu ?cadou_marimi[]=… e o listă: nicio fereastră, niciun avertisment).
        $deschide = is_string($_GET['cadou_marimi'] ?? null) ? $_GET['cadou_marimi'] : '';
        return ['baza' => $baza, 'cadouri' => $cadouri, 'ales' => $ales, 'varianta' => $varianta, 'mesaj' => $mesaj,
            'jeton' => self::jeton(), 'texte' => self::texte($db),
            'deschide' => ctype_digit($deschide) && strlen($deschide) <= 9 ? (int) $deschide : 0,
            'alegeDeschis' => ($_GET['cadouri'] ?? '') === 'alege'];
    }

    /**
     * Cât mai lipsește până la cel mai apropiat prag (checkout-ul, fără niciun cadou deblocat): cea mai mică lipsă a cadourilor
     * blocate; 0 când unul e deblocat.
     *
     * @param list<array<string, mixed>> $cadouri cu `deblocat` și `lipsa` (din `stare`)
     */
    public static function lipsaMinima(array $cadouri): float
    {
        $min = null;
        foreach ($cadouri as $c) {
            if (!empty($c['deblocat'])) {
                return 0.0;
            }
            $lipsa = (float) ($c['lipsa'] ?? 0);
            $min = $min === null ? $lipsa : min($min, $lipsa);
        }
        return round((float) $min, 2);
    }

    // ── Textele ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @var array<string, string>|null textele citite în cererea de acum */
    private static ?array $texte = null;

    /**
     * Textele blocului de cadouri: setarea site-ului (`cadouri_text_*`), altfel (lipsă sau goală) textul de azi. Netrecute prin
     * htmlspecialchars: le scapă vederea.
     *
     * @return array<string, string> cheia din TEXTE => textul
     */
    public static function texte(?PDO $db): array
    {
        if (self::$texte !== null) {
            return self::$texte;
        }
        $setari = [];
        if ($db instanceof PDO) {
            try {
                $chei = array_keys(self::TEXTE);
                $stmt = $db->prepare('SELECT `key`, `value` FROM settings WHERE `key` IN (' . implode(',', array_fill(0, count($chei), '?')) . ')');
                $stmt->execute($chei);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                    $setari[(string) $r['key']] = (string) $r['value'];
                }
            } catch (Throwable) {
                $setari = [];
            }
        }
        return self::$texte = self::texteDin($setari);
    }

    /** Uită textele citite (după salvarea lor din admin, în aceeași cerere). */
    public static function uitaTexte(): void
    {
        self::$texte = null;
    }

    /**
     * Textele din setările date (cheie => valoare), cu textul de azi pentru cele lipsă sau goale; curățate și tăiate.
     *
     * @param array<string, mixed> $setari
     * @return array<string, string>
     */
    public static function texteDin(array $setari): array
    {
        $out = [];
        foreach (self::TEXTE as $cheie => [$implicit, $max]) {
            $valoare = self::text($setari[$cheie] ?? '', $max);
            $out[$cheie] = $valoare !== '' ? $valoare : $implicit;
        }
        return $out;
    }

    /**
     * Un text al blocului, scăpat pentru HTML, cu locurile `{cadou}` / `{suma}` înlocuite cu valorile date (scăpate și ele,
     * în <strong>). Orice alt text dintre acolade rămâne cum e scris.
     *
     * @param array<string, string> $valori numele locului (fără acolade) => textul (nescăpat)
     */
    public static function textHtml(string $text, array $valori = []): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $inlocuiri = [];
        foreach ($valori as $loc => $valoare) {
            $inlocuiri['{' . $loc . '}'] = '<strong>' . htmlspecialchars($valoare, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>';
        }
        return strtr($html, $inlocuiri);
    }

    /**
     * Alegerea unui cadou (POST /cos/cadou), verificată pe server: pluginul, un singur id, cadoul de arătat acum (activ, în
     * perioadă, cu stoc) și deblocat de coșul de acum; la un cadou cu mărimi, `varianta` = una dintre mărimile lui cu stoc (fără
     * ea: refuz, cu `marime` = id-ul cadoului, ca formularul fără JavaScript să deschidă alegerea mărimii). 0 = renunț.
     *
     * @param array<string, mixed> $summary
     * @return array{ok: bool, mesaj: string, marime?: int}
     */
    public static function alegeDinCerere(?PDO $db, mixed $valoare, array $summary, mixed $varianta = null): array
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
        $eticheta = '';
        if (self::variante($cadou) !== []) {
            if ($varianta !== null && !is_string($varianta)) {
                return ['ok' => false, 'mesaj' => self::MESAJ_MARIME, 'marime' => $id]; // varianta[]=…: o singură mărime
            }
            $eticheta = self::eticheta($varianta ?? '');
            if ($eticheta === '') {
                return ['ok' => false, 'mesaj' => self::MESAJ_MARIME, 'marime' => $id];
            }
            if (!in_array($eticheta, (array) $cadou['variante_stoc'], true)) {
                return ['ok' => false, 'mesaj' => self::MESAJ_MARIME_FARA_STOC, 'marime' => $id];
            }
        }
        self::alege($id, $eticheta);
        return ['ok' => true, 'mesaj' => 'Ai ales cadoul „' . self::numeCuVarianta($cadou, $eticheta) . '”.'];
    }

    // ── Comanda ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * La plasarea comenzii: cadoul ales, verificat din nou (pluginul, activ, perioada, pragul pe sumarul final, stocul și, la un
     * cadou cu mărimi, mărimea aleasă, cu stoc), cu liniile de scris: `continut` = doar rândurile mărimii alese (și cele fără
     * etichetă), `varianta` = mărimea ('' fără). `ok = false` = comanda nu se plasează (clientul e întors în coș cu `mesaj`; alegerea e scoasă).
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
        $varianta = self::alesVarianta();
        if (!self::deblocat(self::bazaPrag($summary), (float) $cadou['prag'])) {
            self::renunta();
            return ['ok' => false, 'mesaj' => sprintf(self::MESAJ_SUB_PRAG, self::numeCuVarianta($cadou, $varianta),
                self::lei((float) $cadou['prag'])), 'cadou' => null];
        }
        if (self::variante($cadou) === []) {
            $varianta = '';
        } elseif (!in_array($varianta, (array) $cadou['variante_stoc'], true)) {
            self::renunta();
            return ['ok' => false, 'mesaj' => $varianta === '' ? self::MESAJ_MARIME
                : sprintf(self::MESAJ_MARIME_SCOASA, (string) $cadou['nume'], $varianta), 'cadou' => null];
        }
        $cadou['continut'] = self::continutVarianta($cadou, $varianta);
        $cadou['varianta'] = $varianta;
        return ['ok' => true, 'mesaj' => null, 'cadou' => $cadou];
    }

    /**
     * Liniile cadoului pe comandă (în tranzacția comenzii, după liniile cumpărate): prețul 0, „(Cadou)” în nume, produsul de
     * pe site sau codul din ERP. Plus cadoul pe rândul comenzii. Totalurile comenzii nu se ating. Cu o mărime (`varianta`, din
     * `pentruComanda`: `continut` are doar rândurile ei): `cadou_nume` = „<cadou>, mărimea <X>”, `cadou_varianta` = X, iar liniile
     * mărimii au „mărimea X” în nume, înainte de „(Cadou)”.
     *
     * @param array<string, mixed> $cadou
     */
    public static function scrieComanda(PDO $db, int $orderId, array $cadou): void
    {
        $varianta = self::eticheta($cadou['varianta'] ?? '');
        $nume = mb_substr(self::numeCuVarianta($cadou, $varianta), 0, self::MAX_NUME);
        if ($varianta === '') {
            // Fără mărime: exact ca înainte (și pe o bază încă fără coloana cadouri_checkout/0089).
            $db->prepare('UPDATE orders SET cadou_id = :c, cadou_nume = :n WHERE id = :id')
                ->execute(['c' => (int) $cadou['id'], 'n' => $nume, 'id' => $orderId]);
        } else {
            $db->prepare('UPDATE orders SET cadou_id = :c, cadou_nume = :n, cadou_varianta = :v WHERE id = :id')
                ->execute(['c' => (int) $cadou['id'], 'n' => $nume, 'v' => $varianta, 'id' => $orderId]);
        }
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
                'product_name' => self::numeLinie($nume, (string) ($a['varianta'] ?? '')),
                'quantity' => (int) $a['cantitate'],
                'cadou_id' => (int) $cadou['id'],
                'cod_erp' => $a['tip'] === 'erp' ? mb_substr((string) $a['cod_erp'], 0, 64) : null,
            ]);
        }
    }

    /**
     * Numele liniei de cadou: „<produs> (Cadou)” sau, pe un rând al unei mărimi, „<produs> mărimea 23-26 (Cadou)”, în cele 190
     * de caractere ale coloanei (se scurtează numele produsului, nu mărimea).
     */
    public static function numeLinie(string $nume, string $varianta = ''): string
    {
        $varianta = self::eticheta($varianta);
        $marime = $varianta !== '' ? ' mărimea ' . $varianta : '';
        return mb_substr(trim($nume), 0, 180 - mb_strlen($marime)) . $marime . ' (Cadou)';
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
     * `continut_cod[]`, `continut_nume[]`, `continut_cantitate[]`, `continut_varianta[]` (mărimea; gol = rândul intră mereu), în
     * ordinea din formular.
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
        $variante = is_array($post['continut_varianta'] ?? null) ? array_values($post['continut_varianta']) : [];
        $continut = [];
        $idProduse = [];
        foreach ($tipuri as $i => $tip) {
            $tip = is_string($tip) ? $tip : '';
            $cantText = trim((string) (is_scalar($cantitati[$i] ?? null) ? $cantitati[$i] : '1'));
            $cant = ctype_digit($cantText) ? (int) $cantText : 0;
            $varianta = self::text(is_scalar($variante[$i] ?? null) ? $variante[$i] : '', 200);
            $areRand = ($tip === 'produs' && ctype_digit(trim((string) (is_scalar($produse[$i] ?? null) ? $produse[$i] : '')))
                && (int) $produse[$i] > 0) || ($tip === 'erp' && (self::text(is_scalar($coduri[$i] ?? null) ? $coduri[$i] : '', 64) !== ''
                || self::text(is_scalar($numeErp[$i] ?? null) ? $numeErp[$i] : '', 180) !== ''));
            if ($areRand && $varianta !== '' && preg_match('/^[\p{L}\p{N} .,_\/+()-]{1,' . self::MAX_VARIANTA . '}$/u', $varianta) !== 1) {
                $erori[] = 'Mărimea „' . mb_substr($varianta, 0, 60) . '” e prea lungă sau are caractere nepermise (cel mult '
                    . self::MAX_VARIANTA . ': litere, cifre, spații și . , _ / + ( ) -).';
                $varianta = self::eticheta($varianta);
            }
            if ($tip === 'produs') {
                $idP = ctype_digit(trim((string) (is_scalar($produse[$i] ?? null) ? $produse[$i] : ''))) ? (int) $produse[$i] : 0;
                if ($idP <= 0) {
                    continue; // rând gol
                }
                if ($cant < 1 || $cant > 99) {
                    $erori[] = 'Cantitatea fiecărui produs e între 1 și 99.';
                    $cant = 1;
                }
                $continut[] = ['tip' => 'produs', 'product_id' => $idP, 'cod_erp' => null, 'nume' => null, 'cantitate' => $cant,
                    'varianta' => $varianta];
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
                $continut[] = ['tip' => 'erp', 'product_id' => null, 'cod_erp' => $cod, 'nume' => $numeA, 'cantitate' => $cant,
                    'varianta' => $varianta];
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
            // Coloana mărimii (cadouri_checkout/0089) doar când un rând are mărime: fără mărimi, cadoul se salvează ca înainte (și pe
            // o bază încă fără coloană).
            $cuMarimi = self::variante($cadou) !== [];
            $ins = $db->prepare('INSERT INTO cadouri_continut (cadou_id, product_id, cod_erp, nume, cantitate, ordine'
                . ($cuMarimi ? ', varianta' : '') . ') VALUES (:c, :p, :cod, :nume, :cant, :ord' . ($cuMarimi ? ', :v' : '') . ')');
            foreach (array_values((array) $cadou['continut']) as $i => $a) {
                $valori = ['c' => $id, 'p' => $a['product_id'], 'cod' => $a['cod_erp'], 'nume' => $a['nume'],
                    'cant' => (int) $a['cantitate'], 'ord' => $i];
                if ($cuMarimi) {
                    $valori['v'] = ((string) ($a['varianta'] ?? '')) !== '' ? (string) $a['varianta'] : null;
                }
                $ins->execute($valori);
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

    /**
     * „1 × Ceai Demo, 2 × Mostră demo”: ce primește clientul. Un rând al unei mărimi are mărimea în paranteză („1 × Șosete
     * demo (23-26)”); cu `$varianta` dată, doar rândurile ei și cele fără mărime, fără paranteză.
     */
    public static function rezumatContinut(array $c, ?string $varianta = null): string
    {
        $parti = [];
        $randuri = $varianta === null ? (array) ($c['continut'] ?? []) : self::continutVarianta($c, $varianta);
        foreach ($randuri as $a) {
            $nume = trim((string) ($a['nume'] ?? ''));
            if ($nume === '') {
                $nume = (string) ($a['cod_erp'] ?? 'Produs');
            }
            $eticheta = (string) ($a['varianta'] ?? '');
            $parti[] = (int) $a['cantitate'] . ' × ' . $nume . ($varianta === null && $eticheta !== '' ? ' (' . $eticheta . ')' : '');
        }
        return implode(', ', $parti);
    }
}

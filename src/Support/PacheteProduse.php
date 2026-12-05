<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Pachetele de produse (pluginul `pachete_produse`, din Biovitality 90afd46, 83067d3, afc6fd7, 7391226; docs/PLUGINURI.md,
 * „Pachete de produse”). Un pachet e un produs ca oricare altul: prețul, reducerea, TVA-ul, stocul, transportul gratuit, linia
 * comenzii și ce pleacă în ERP sunt ale lui, deci coșul, checkout-ul și comanda îl socotesc exact ca pe orice produs. În plus
 * știe din ce produse ale magazinului e făcut: `products.bundle_items_json` (migrarea pachete_produse/0055), lista
 * `[{"id", "qty", "desc"}]` în ordinea din editor. Pluginul folosește lista în trei locuri:
 *
 *  - pagina pachetului: sloturile {{bundle_item_N_name|image|image_url|desc|qty|url}} (N = 1…12) și {{bundle_items_count}} din
 *    șablonul produsului (SiteController::buildProductTemplateRender); numele, poza și descrierea scurtă se citesc din produsul
 *    ales la fiecare afișare, iar sloturile goale ies goale (un șablon cu patru carduri nu rămâne cu „{{bundle_item_4_name}}”);
 *  - coșul: pe linia unui produs care intră în pachete, toate pachetele lui active și cu stoc, de la cel mai ieftin, fără cele
 *    aflate deja în coș (`bundle_hints` în liniile lui CheckoutCalculator::buildSummary; pagina coșului și coșul flotant), cu
 *    „Schimbă în pachet” (PacheteProduseController);
 *  - adminul: Produse → „Pachete produse” (PacheteProduseAdminController), lista pachetelor și editorul lor, independent de
 *    șablon (din 2 dec 2026; până atunci, caseta din editorul produsului, arătată doar cu un șablon cu sloturi).
 *
 * Plus, din 2 dec 2026: stocul unui pachet socotit din produsele lui (bifa „Stoc din produsele componente”, oprită implicit),
 * cu conținutul fixat pe comandă și trimis în ERP sub linia pachetului; „Ce conține pachetul” pe pagina unui pachet al cărui
 * șablon nu folosește sloturile; {{product_bundles_section}}, pachetele din care face parte un produs.
 *
 * Fără plugin pe site nimic din toate acestea (coloana rămâne, neatinsă); sloturile unui șablon ies goale. Regulile sunt cele ale
 * codului Biovitality (`ProductBundles`, `loadProductBundleItemsForSite`, `normalizeProductBundleItems`), una câte una.
 */
final class PacheteProduse
{
    /** Câte produse încap într-un pachet (sloturile {{bundle_item_N_*}}). */
    public const MAX_ELEMENTE = 12;

    /** Câte pachete arată {{product_bundles_section}} și câte sloturi {{product_bundle_N_*}} are șablonul. */
    public const MAX_PACHETE_PRODUS = 6;

    /** Pachetele din care face parte fiecare produs, pe cerere (buildSummary e chemat de mai multe ori pe pagină). */
    private static ?array $memo = null;

    /**
     * Pachetele cu bifa „Stoc din produsele componente” (pachete_produse/0088), pe cerere: id => [[id, qty], …]. null = încă
     * necitite.
     *
     * @var array<int, list<array{id:int, qty:float}>>|null
     */
    private static ?array $cuStocDinComponente = null;

    /** Pluginul e pe site (pornit sau „se oprește”: ca pornit, nu începe nimic cu bani). */
    public static function activ(): bool
    {
        return Plugins::vizibil('pachete_produse');
    }

    /** Uită ce a citit (testele; o cerere nouă pornește oricum curat). */
    public static function uita(): void
    {
        self::$memo = null;
        self::$cuStocDinComponente = null;
    }

    /**
     * Pachetele propuse pe fiecare linie a coșului (`bundle_hints`): toate pachetele din care face parte produsul liniei, de la
     * cel mai ieftin, fără pachetul însuși și fără cele aflate deja în coș. O linie fără propuneri rămâne neatinsă (fără cheie).
     *
     * @param list<array<string, mixed>> $linii liniile lui CheckoutCalculator::buildSummary (cu `id` = produsul)
     * @return list<array<string, mixed>>
     */
    public static function cuPropuneri(?PDO $db, array $linii): array
    {
        if (!self::activ() || $linii === []) {
            return $linii;
        }
        $pachete = self::pentruProduse($db, array_column($linii, 'id'));
        if ($pachete === []) {
            return $linii;
        }
        $inCos = array_fill_keys(array_map('intval', array_column($linii, 'id')), true);
        foreach ($linii as &$linie) {
            $idLinie = (int) ($linie['id'] ?? 0);
            // Pachetele deja aflate în coș nu se propun: omul le-a pus deja.
            $propuneri = array_values(array_filter(
                $pachete[$idLinie] ?? [],
                static fn (array $p): bool => (int) $p['id'] !== $idLinie && !isset($inCos[(int) $p['id']])
            ));
            if ($propuneri !== []) {
                $linie['bundle_hints'] = $propuneri;
            }
        }
        unset($linie);

        return $linii;
    }

    /**
     * Adresa foii de stil a casetei din coș (`public/assets/css/pachete-produse.css`, cu versiunea fișierului), doar dacă vreo
     * linie are pachete propuse; altfel ''. Coșul flotant o primește în răspuns (`pachete_css`) și o încarcă atunci.
     *
     * @param list<array<string, mixed>> $linii
     */
    public static function adresaStiluri(array $linii): string
    {
        foreach ($linii as $linie) {
            if (is_array($linie) && is_array($linie['bundle_hints'] ?? null) && $linie['bundle_hints'] !== []) {
                return '/assets/css/pachete-produse.css?v=' . (int) (@filemtime(Paths::public('assets/css/pachete-produse.css')) ?: 1);
            }
        }

        return '';
    }

    /**
     * Legătura spre foaia de stil a casetei, pentru pagina coșului (cu newline), sau '' fără pachete propuse: pagina rămâne
     * octet cu octet cea de dinainte.
     *
     * @param list<array<string, mixed>> $linii
     */
    public static function linkStiluri(array $linii): string
    {
        $adresa = self::adresaStiluri($linii);

        return $adresa === '' ? '' : '<link rel="stylesheet" href="' . htmlspecialchars($adresa, ENT_QUOTES) . '" data-pachete-css="1">' . "\n";
    }

    /**
     * Pachetele din care face parte fiecare produs cerut, de la cel mai ieftin: produsul => listă de pachete. Legătura e ținută
     * invers în bază (pachetul știe ce conține), deci pachetele (puține) se citesc o dată pe cerere și legătura se întoarce.
     *
     * @param list<int|string> $idProduse
     * @return array<int, list<array{id:int,name:string,slug:string,url:string,price:float,image_url:string}>>
     */
    public static function pentruProduse(?PDO $db, array $idProduse): array
    {
        $idProduse = array_values(array_unique(array_filter(
            array_map('intval', $idProduse),
            static fn (int $id): bool => $id > 0
        )));
        if ($idProduse === [] || !$db instanceof PDO) {
            return [];
        }
        $harta = self::hartaComponentaCatrePachet($db);
        $rezultat = [];
        foreach ($idProduse as $id) {
            if (isset($harta[$id])) {
                $rezultat[$id] = $harta[$id];
            }
        }

        return $rezultat;
    }

    /**
     * Produsul chiar face parte din pachetul ăsta (activ, neșters)? Verificarea dinaintea schimbării produsului cu pachetul în
     * coș: altfel oricine ar putea trimite ce pereche vrea. Citește pachetul cerut, nu harta propunerilor (aceea sare peste
     * pachetele epuizate, iar un pachet fără stoc trebuie refuzat cu motivul lui).
     */
    public static function esteComponenta(?PDO $db, int $idProdus, int $idPachet): bool
    {
        if ($idProdus <= 0 || $idPachet <= 0 || !$db instanceof PDO) {
            return false;
        }
        try {
            $stmt = $db->prepare('SELECT bundle_items_json FROM products WHERE id = :id AND deleted_at IS NULL AND is_active = 1 LIMIT 1');
            $stmt->execute(['id' => $idPachet]);
            $brut = $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
        if (!is_string($brut) || trim($brut) === '') {
            return false;
        }
        $elemente = json_decode($brut, true);
        if (!is_array($elemente)) {
            return false;
        }
        foreach ($elemente as $element) {
            if (is_array($element) && (int) ($element['id'] ?? 0) === $idProdus) {
                return true;
            }
        }

        return false;
    }

    /**
     * Produsele pachetului, pentru pagina lui: în ordinea din editor, cel mult MAX_ELEMENTE, fiecare cu numele, slug-ul, poza și
     * descrierea scurtă ale produsului de acum (descrierea proprie din pachet, dacă e scrisă, o înlocuiește); un produs șters
     * între timp e sărit. Fără plugin pe site: nimic.
     *
     * @return list<array{qty:string,name:string,desc:string,image_url:string,url:string}>
     */
    public static function pentruPagina(?PDO $db, mixed $brut): array
    {
        return self::pentruPagini($db, [0 => $brut])[0] ?? [];
    }

    /**
     * Ca pentruPagina, pentru mai multe pachete deodată, cu o singură interogare pentru toate produsele lor (secțiunile de
     * produse cu design `pachet` și `comparatie`, DesignuriProduse: altfel o interogare pe pachet). Cheile rămân ale listei
     * date; un pachet fără produse (sau fără plugin pe site) dă o listă goală.
     *
     * @param array<int|string, mixed> $brutePeCheie conținutul fiecărui pachet (JSON-ul din bundle_items_json sau lista lui)
     * @return array<int|string, list<array{qty:string,name:string,desc:string,image_url:string,url:string}>>
     */
    public static function pentruPagini(?PDO $db, array $brutePeCheie): array
    {
        $gol = array_map(static fn (): array => [], $brutePeCheie);
        if (!self::activ() || !$db instanceof PDO) {
            return $gol;
        }
        $intrariPeCheie = [];
        $ids = [];
        foreach ($brutePeCheie as $cheie => $brut) {
            if (is_string($brut)) {
                $decodat = json_decode($brut, true);
                $brut = is_array($decodat) ? $decodat : [];
            }
            if (!is_array($brut) || $brut === []) {
                continue;
            }
            $intrari = [];
            foreach ($brut as $intrare) {
                if (!is_array($intrare)) {
                    continue;
                }
                $id = (int) ($intrare['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $intrari[] = [
                    'id' => $id,
                    'qty' => trim((string) ($intrare['qty'] ?? '')),
                    'desc' => trim((string) ($intrare['desc'] ?? '')),
                ];
                $ids[$id] = $id;
                if (count($intrari) >= self::MAX_ELEMENTE) {
                    break;
                }
            }
            if ($intrari !== []) {
                $intrariPeCheie[$cheie] = $intrari;
            }
        }
        if ($ids === []) {
            return $gol;
        }
        $ids = array_values($ids);
        try {
            $stmt = $db->prepare('SELECT id, name, slug, short_description, image_url FROM products
                WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND deleted_at IS NULL');
            $stmt->execute($ids);
            $randuri = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return $gol;
        }
        $dupaId = [];
        foreach ($randuri as $rand) {
            if (is_array($rand)) {
                $dupaId[(int) ($rand['id'] ?? 0)] = $rand;
            }
        }
        $rezultat = $gol;
        foreach ($intrariPeCheie as $cheie => $intrari) {
            foreach ($intrari as $intrare) {
                $produs = $dupaId[$intrare['id']] ?? null;
                if (!is_array($produs)) {
                    continue;
                }
                $slug = trim((string) ($produs['slug'] ?? ''));
                $rezultat[$cheie][] = [
                    'qty' => $intrare['qty'],
                    'name' => (string) ($produs['name'] ?? ''),
                    'desc' => $intrare['desc'] !== '' ? $intrare['desc'] : trim((string) ($produs['short_description'] ?? '')),
                    'image_url' => trim((string) ($produs['image_url'] ?? '')),
                    'url' => $slug !== '' ? '/produs/' . rawurlencode($slug) : '',
                ];
            }
        }

        return $rezultat;
    }

    /**
     * Sloturile șablonului de produs: {{bundle_item_N_name|desc|qty|url|image_url|image}} pentru N = 1…MAX_ELEMENTE (și cele
     * necompletate, goale) și {{bundle_items_count}}. `image` e un `<img>` gata făcut (se pune ca markup, în $brute), restul se
     * escapează ca orice text al șablonului.
     *
     * @param list<array<string, string>> $elemente din pentruPagina()
     * @param array<string, string> $harta valorile șablonului (se adaugă sloturile)
     * @param array<string, bool> $brute codurile puse ca markup (se adaugă imaginile)
     */
    public static function sloturi(array $elemente, array &$harta, array &$brute): void
    {
        for ($i = 1; $i <= self::MAX_ELEMENTE; $i++) {
            $element = $elemente[$i - 1] ?? null;
            $urlImagine = is_array($element) ? trim((string) ($element['image_url'] ?? '')) : '';
            $nume = is_array($element) ? (string) ($element['name'] ?? '') : '';
            $harta['bundle_item_' . $i . '_name'] = $nume;
            $harta['bundle_item_' . $i . '_desc'] = is_array($element) ? (string) ($element['desc'] ?? '') : '';
            $harta['bundle_item_' . $i . '_qty'] = is_array($element) ? (string) ($element['qty'] ?? '') : '';
            $harta['bundle_item_' . $i . '_url'] = is_array($element) ? (string) ($element['url'] ?? '') : '';
            $harta['bundle_item_' . $i . '_image_url'] = $urlImagine;
            $harta['bundle_item_' . $i . '_image'] = $urlImagine !== ''
                ? '<img src="' . htmlspecialchars($urlImagine, ENT_QUOTES) . '" alt="' . htmlspecialchars($nume, ENT_QUOTES) . '" loading="lazy">'
                : '';
            $brute['bundle_item_' . $i . '_image'] = true;
        }
        $harta['bundle_items_count'] = (string) count($elemente);
    }

    /**
     * Conținutul pachetului din formularul produsului, curățat: doar produse (id > 0), fiecare o dată, cel mult MAX_ELEMENTE,
     * cantitatea (text, cel mult 24 de caractere) și descrierea proprie (cel mult 400).
     *
     * @return list<array{id:int,qty:string,desc:string}>
     */
    public static function normalizeaza(mixed $brut): array
    {
        if (is_string($brut)) {
            $decodat = json_decode($brut, true);
            $brut = is_array($decodat) ? $decodat : [];
        }
        if (!is_array($brut)) {
            return [];
        }
        $elemente = [];
        $vazute = [];
        foreach ($brut as $intrare) {
            if (!is_array($intrare)) {
                continue;
            }
            $id = (int) ($intrare['id'] ?? 0);
            // Același produs de două ori într-un pachet n-are sens.
            if ($id <= 0 || isset($vazute[$id])) {
                continue;
            }
            $vazute[$id] = true;
            $elemente[] = [
                'id' => $id,
                'qty' => mb_substr(trim((string) ($intrare['qty'] ?? '')), 0, 24),
                'desc' => mb_substr(trim((string) ($intrare['desc'] ?? '')), 0, 400),
            ];
            if (count($elemente) >= self::MAX_ELEMENTE) {
                break;
            }
        }

        return $elemente;
    }

    /**
     * Salvarea din editorul produsului, într-o instrucțiune separată: doar cu pluginul pe site și doar când formularul a trimis
     * câmpul (`bundle_items_json`); altfel conținutul din bază rămâne (alt formular, pluginul oprit). Fără migrare: nimic.
     */
    public static function salveazaDinFormular(PDO $db, int $idProdus): void
    {
        if ($idProdus > 0 && self::activ() && array_key_exists('bundle_stock_trimis', $_POST)) {
            // Bifa „Stoc din produsele componente” (editorul pachetelor), doar când formularul a trimis-o (marcajul).
            try {
                $db->prepare('UPDATE products SET bundle_stock_from_components = :bifa WHERE id = :id')
                    ->execute(['bifa' => isset($_POST['bundle_stock_from_components']) ? 1 : 0, 'id' => $idProdus]);
            } catch (Throwable) {
                // Fără pachete_produse/0088: produsul e salvat, bifa vine după migrare.
            }
        }
        if ($idProdus <= 0 || !self::activ() || !array_key_exists('bundle_items_json', $_POST)) {
            return;
        }
        $elemente = self::normalizeaza($_POST['bundle_items_json']);
        $json = json_encode($elemente, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        try {
            // Un produs care n-a fost niciodată pachet (NULL) și rămâne fără conținut nu se atinge: o salvare neatinsă lasă rândul
            // exact cum era (ca editorul de dinainte, tools/dev/test-admin-faza-d.php).
            $db->prepare('UPDATE products SET bundle_items_json = :pachet WHERE id = :id' . ($elemente === [] ? ' AND bundle_items_json IS NOT NULL' : ''))
                ->execute(['pachet' => $json, 'id' => $idProdus]);
        } catch (Throwable) {
            // Fără pachete_produse/0055 încă: produsul e salvat, conținutul pachetului vine după migrare.
        }
        self::uita();
    }

    /**
     * Pachetele site-ului: id => true pentru fiecare produs neșters cu conținut (măcar un produs în `bundle_items_json`). Fără
     * plugin pe site: niciunul (produsele-pachet sunt atunci produse obișnuite, în lista Produse).
     *
     * @return array<int, true>
     */
    public static function idPachete(?PDO $db): array
    {
        if (!$db instanceof PDO || !self::activ()) {
            return [];
        }
        try {
            $randuri = $db->query("SELECT id, bundle_items_json FROM products WHERE deleted_at IS NULL AND bundle_items_json IS NOT NULL
                AND bundle_items_json <> '' AND bundle_items_json <> '[]'")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
        $ids = [];
        foreach ($randuri as $rand) {
            if (self::normalizeaza($rand['bundle_items_json'] ?? '[]') !== []) {
                $ids[(int) $rand['id']] = true;
            }
        }

        return $ids;
    }

    /** Produsul e un pachet (are conținut), cu pluginul pe site? */
    public static function estePachet(?PDO $db, int $id): bool
    {
        if ($id <= 0 || !$db instanceof PDO || !self::activ()) {
            return false;
        }
        try {
            $stmt = $db->prepare('SELECT bundle_items_json FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1');
            $stmt->execute(['id' => $id]);
            $brut = $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }

        return is_string($brut) && self::normalizeaza($brut) !== [];
    }

    /**
     * Codurile pachetului în lista codurilor șablonului de produs (AdminController, `availablePlaceholders`), ca în codul
     * Biovitality.
     *
     * @return list<array{code:string,label:string}>
     */
    public static function coduriSablon(): array
    {
        return [
            ['code' => '{{bundle_items_count}}', 'label' => 'Pachet: câte produse conține'],
            ['code' => '{{bundle_item_1_name}}', 'label' => 'Pachet, produsul 1: denumire (schimbă 1 cu 2…' . self::MAX_ELEMENTE . ')'],
            ['code' => '{{bundle_item_1_image}}', 'label' => 'Pachet, produsul 1: imaginea gata pusă în <img>'],
            ['code' => '{{bundle_item_1_image_url}}', 'label' => 'Pachet, produsul 1: doar adresa imaginii'],
            ['code' => '{{bundle_item_1_desc}}', 'label' => 'Pachet, produsul 1: descriere'],
            ['code' => '{{bundle_item_1_qty}}', 'label' => 'Pachet, produsul 1: cantitate'],
            ['code' => '{{bundle_item_1_url}}', 'label' => 'Pachet, produsul 1: link către pagina lui'],
            ...array_map(static fn (array $c): array => ['code' => $c['token'], 'label' => $c['label']], self::coduriPacheteProdus()),
        ];
    }

    // ── Stocul din produsele componente (bifa „Stoc din produsele componente”, pachete_produse/0088) ──

    /**
     * Cantitatea unui produs într-un pachet, ca număr (cantitatea se scrie ca text în editor: „2 cutii” = 2, „1,5” = 1.5);
     * fără niciun număr, sau 0, e 1 (un produs pus în pachet e măcar o bucată).
     */
    public static function cantitateNumerica(mixed $qty): float
    {
        if (is_int($qty) || is_float($qty)) {
            $numar = (float) $qty;
        } else {
            $numar = preg_match('/\d+(?:[.,]\d+)?/', (string) $qty, $m) === 1 ? (float) str_replace(',', '.', $m[0]) : 0.0;
        }

        return $numar > 0 ? $numar : 1.0;
    }

    /**
     * Pachetele cu bifa „Stoc din produsele componente”, citite o dată pe cerere: id pachet => produsele lui cu cantitatea
     * numerică (un pachet bifat fără conținut are lista goală: stoc 0). Fără coloană (bază nemigrată): niciunul.
     *
     * @return array<int, list<array{id:int, qty:float}>>
     */
    public static function pacheteCuStocDinComponente(?PDO $db): array
    {
        if (!$db instanceof PDO) {
            return [];
        }
        if (self::$cuStocDinComponente !== null) {
            return self::$cuStocDinComponente;
        }
        try {
            $randuri = $db->query("SELECT id, bundle_items_json FROM products WHERE bundle_stock_from_components = 1 AND deleted_at IS NULL")
                ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return self::$cuStocDinComponente = [];
        }
        $harta = [];
        foreach ($randuri as $rand) {
            $idPachet = (int) ($rand['id'] ?? 0);
            $elemente = [];
            foreach (self::normalizeaza($rand['bundle_items_json'] ?? '[]') as $element) {
                if ($element['id'] !== $idPachet) {
                    $elemente[] = ['id' => $element['id'], 'qty' => self::cantitateNumerica($element['qty'])];
                }
            }
            $harta[$idPachet] = $elemente;
        }

        return self::$cuStocDinComponente = $harta;
    }

    /**
     * Stocul pachetelor bifate, pus peste rândurile date (ErpStock::applyToProducts îl cheamă după ERP, deci peste tot unde
     * se citește stocul: pagina produsului, cardurile, adăugarea în coș, plafonul din coș, „Schimbă în pachet”, checkout-ul și
     * verificarea de la plasare). `stock` = câte pachete se pot face acum, `out_of_stock` = 1 la 0 bucăți. Plafonul din coș
     * și de la plasare se aplică doar produselor cu `stock_from_erp` (stocul scris pe site nu e de încredere, ErpStock), deci
     * un pachet bifat îl primește și el: cifra lui e socotită, nu scrisă de mână. Fără plugin, fără pachete bifate sau fără
     * niciun pachet bifat printre rânduri: nimic (rândurile rămân exact cum erau).
     *
     * @param array<int, array<string, mixed>> $produse
     */
    public static function stocDinComponente(?PDO $db, array &$produse): void
    {
        if ($produse === [] || !$db instanceof PDO || !self::activ()) {
            return;
        }
        $cuBifa = self::pacheteCuStocDinComponente($db);
        if ($cuBifa === []) {
            return;
        }
        $deSocotit = [];
        foreach ($produse as $produs) {
            $id = is_array($produs) ? (int) ($produs['id'] ?? 0) : 0;
            if (isset($cuBifa[$id])) {
                $deSocotit[$id] = $id;
            }
        }
        if ($deSocotit === []) {
            return;
        }
        $stoc = self::stocPachete($db, array_values($deSocotit));
        foreach ($produse as &$produs) {
            $id = is_array($produs) ? (int) ($produs['id'] ?? 0) : 0;
            if (!isset($stoc[$id])) {
                continue;
            }
            $produs['stock'] = $stoc[$id];
            $produs['out_of_stock'] = $stoc[$id] > 0 ? 0 : 1;
            $produs['stock_from_erp'] = 1;
            $produs['stock_from_components'] = 1;
        }
        unset($produs);
    }

    /**
     * Câte bucăți din fiecare pachet bifat se pot face acum: id pachet => bucăți (0 = indisponibil). Pentru fiecare produs din
     * pachet, disponibilul lui (din ERP după SKU, când ERP-ul îl știe; altfel stocul de pe site, 0 dacă e marcat „Fără stoc”,
     * șters sau inactiv) împărțit la cantitatea din pachet, rotunjit în jos; pachetul are cât cel mai „sărac” produs al lui.
     * Pachetele nebifate lipsesc din rezultat.
     *
     * @param list<int> $idPachete
     * @return array<int, int>
     */
    public static function stocPachete(PDO $db, array $idPachete): array
    {
        $cuBifa = self::pacheteCuStocDinComponente($db);
        $componente = [];
        foreach ($idPachete as $idPachet) {
            foreach ($cuBifa[(int) $idPachet] ?? [] as $element) {
                $componente[$element['id']] = $element['id'];
            }
        }
        $disponibil = self::disponibilProduse($db, array_values($componente));
        $rezultat = [];
        foreach ($idPachete as $idPachet) {
            $idPachet = (int) $idPachet;
            if (!isset($cuBifa[$idPachet])) {
                continue;
            }
            $minim = null;
            foreach ($cuBifa[$idPachet] as $element) {
                // 1e-9: 0.3 / 0.1 = 2.9999999999999996, nu 2.
                $bucati = (int) floor(($disponibil[$element['id']] ?? 0.0) / $element['qty'] + 1e-9);
                $minim = $minim === null ? $bucati : min($minim, $bucati);
            }
            $rezultat[$idPachet] = max(0, (int) ($minim ?? 0));
        }

        return $rezultat;
    }

    /**
     * Disponibilul produselor din pachete: din ERP (doar ERP-ul: un produs din pachet care e el însuși un pachet bifat se
     * socotește după stocul lui, fără recursivitate), altfel de pe site. Îl folosesc și cadourile (CadouriCheckout::stocuri),
     * pentru un pachet bifat dat cadou: aceeași regulă ca la pachet.
     *
     * @param list<int> $ids
     * @return array<int, float>
     */
    public static function disponibilProduse(PDO $db, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            $stmt = $db->prepare('SELECT id, sku, stock, out_of_stock FROM products WHERE id IN (' . implode(',', array_fill(0, count($ids), '?'))
                . ') AND deleted_at IS NULL AND is_active = 1');
            $stmt->execute($ids);
            $randuri = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
        ErpStock::aplicaDinErp($db, $randuri);
        $rezultat = [];
        foreach ($randuri as $rand) {
            $rezultat[(int) $rand['id']] = (int) ($rand['out_of_stock'] ?? 0) === 1 ? 0.0 : max(0.0, (float) ($rand['stock'] ?? 0));
        }

        return $rezultat;
    }

    /**
     * La plasarea comenzii (și după ce adminul îi rescrie liniile): conținutul fiecărui pachet bifat de pe comandă, fixat pe
     * linia lui (`order_items.bundle_components_json`: id, SKU, nume, cantitatea pe un pachet). ERP-ul primește din el
     * produsele care ies din stoc (ErpSync::buildLines → liniiErp), chiar dacă pachetul se schimbă până la trimitere. O linie
     * care îl are deja nu se atinge; fără plugin, fără pachete bifate sau fără migrare: nimic.
     */
    public static function ingheataPeComanda(PDO $db, int $idComanda): void
    {
        if ($idComanda <= 0 || !self::activ()) {
            return;
        }
        $cuBifa = self::pacheteCuStocDinComponente($db);
        if ($cuBifa === []) {
            return;
        }
        try {
            $stmt = $db->prepare('SELECT id, product_id FROM order_items WHERE order_id = :comanda AND bundle_components_json IS NULL');
            $stmt->execute(['comanda' => $idComanda]);
            $linii = array_values(array_filter(
                $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
                static fn (array $l): bool => ($cuBifa[(int) ($l['product_id'] ?? 0)] ?? []) !== []
            ));
            if ($linii === []) {
                return;
            }
            $ids = [];
            foreach ($linii as $linie) {
                foreach ($cuBifa[(int) $linie['product_id']] as $element) {
                    $ids[$element['id']] = $element['id'];
                }
            }
            $stmtProduse = $db->prepare('SELECT id, sku, name FROM products WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmtProduse->execute(array_values($ids));
            $produse = [];
            foreach ($stmtProduse->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rand) {
                $produse[(int) $rand['id']] = $rand;
            }
            $scrie = $db->prepare('UPDATE order_items SET bundle_components_json = :continut WHERE id = :id AND bundle_components_json IS NULL');
            foreach ($linii as $linie) {
                $continut = [];
                foreach ($cuBifa[(int) $linie['product_id']] as $element) {
                    $produs = $produse[$element['id']] ?? null;
                    if (!is_array($produs)) {
                        continue;
                    }
                    $continut[] = ['id' => $element['id'], 'sku' => trim((string) ($produs['sku'] ?? '')),
                        'name' => (string) ($produs['name'] ?? ''), 'qty' => $element['qty']];
                }
                if ($continut !== []) {
                    $scrie->execute(['continut' => json_encode($continut, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'id' => (int) $linie['id']]);
                }
            }
        } catch (Throwable) {
            // Fără pachete_produse/0088: comanda e plasată, pachetul pleacă în ERP ca orice produs.
        }
    }

    /**
     * Liniile comenzii spre ERP, cu conținutul pachetelor bifate (ErpSync::buildLines): linia pachetului rămâne cum era (prețul
     * și SKU-ul lui, o singură linie pe factură) și primește `faraMiscareStoc` (pachetul nu iese din stoc), iar imediat sub ea
     * vin produsele lui, „conținut pachet”: SKU-ul, numele, cantitatea totală (cantitatea pe un pachet × pachetele comandate),
     * prețul 0 și `parinteLinie` = numărul liniei pachetului în listă (1, 2, …). Ele ies din stoc în ERP. Liniile fără conținut
     * fixat (orice comandă de azi): exact cum erau. Un pachet bifat dat cadou (pluginul cadouri_checkout: linia lui are deja
     * `cadou: true` și prețul 0) primește la fel `faraMiscareStoc`, iar produsele lui poartă și ele `cadou: true`.
     *
     * @param list<array<string, mixed>> $randuri rândurile order_items (cu `id`), în ordinea liniilor
     * @param list<array<string, mixed>> $linii liniile ERP făcute din ele, în aceeași ordine
     * @return list<array<string, mixed>>
     */
    public static function liniiErp(PDO $db, int $idComanda, array $randuri, array $linii): array
    {
        try {
            $stmt = $db->prepare("SELECT id, bundle_components_json FROM order_items WHERE order_id = :comanda
                AND bundle_components_json IS NOT NULL AND bundle_components_json <> ''");
            $stmt->execute(['comanda' => $idComanda]);
            $continut = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rand) {
                $lista = json_decode((string) $rand['bundle_components_json'], true);
                if (is_array($lista) && $lista !== []) {
                    $continut[(int) $rand['id']] = $lista;
                }
            }
        } catch (Throwable) {
            return $linii;
        }
        if ($continut === []) {
            return $linii;
        }
        $idsComponente = [];
        foreach ($continut as $lista) {
            foreach ($lista as $c) {
                if (is_array($c) && (int) ($c['id'] ?? 0) > 0) {
                    $idsComponente[(int) $c['id']] = (int) $c['id'];
                }
            }
        }
        $cote = [];
        if ($idsComponente !== []) {
            try {
                $stmtCote = $db->prepare('SELECT id, vat_percent FROM products WHERE id IN (' . implode(',', array_fill(0, count($idsComponente), '?')) . ')');
                $stmtCote->execute(array_values($idsComponente));
                foreach ($stmtCote->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rand) {
                    $cote[(int) $rand['id']] = round((float) $rand['vat_percent'], 2);
                }
            } catch (Throwable) {
                $cote = [];
            }
        }
        $rezultat = [];
        foreach (array_values($linii) as $i => $linie) {
            $lista = $continut[(int) ($randuri[$i]['id'] ?? 0)] ?? null;
            if (!is_array($lista)) {
                $rezultat[] = $linie;
                continue;
            }
            $linie['faraMiscareStoc'] = true;
            $rezultat[] = $linie;
            $pozitiePachet = count($rezultat);
            foreach ($lista as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $idComponenta = (int) ($c['id'] ?? 0);
                $sku = trim((string) ($c['sku'] ?? ''));
                $rezultat[] = [
                    'sku' => $sku !== '' ? $sku : 'SITE-' . $idComponenta,
                    'denumire' => trim((string) ($c['name'] ?? '')) !== '' ? (string) $c['name'] : 'Produs',
                    'cantitate' => round(self::cantitateNumerica($c['qty'] ?? 1) * (float) ($linie['cantitate'] ?? 1), 4),
                    'pretUnitar' => 0.0,
                    'tvaInclus' => (bool) ($linie['tvaInclus'] ?? true),
                    'cotaTva' => $cote[$idComponenta] ?? (float) ($linie['cotaTva'] ?? 0),
                    'parinteLinie' => $pozitiePachet,
                ] + (($linie['cadou'] ?? false) === true ? ['cadou' => true] : []);
            }
        }

        return $rezultat;
    }

    /**
     * Rândurile pachetelor din harta propunerilor din coș, cu regula bifei: un pachet bifat se propune după stocul socotit din
     * produsele lui (nu după „Fără stoc” din fișa lui). Fără pachete bifate: rândurile, neatinse.
     *
     * @param list<array<string, mixed>> $randuri pachetele active cu `out_of_stock = 0`
     * @return list<array<string, mixed>>
     */
    private static function cuRegulaStocului(PDO $db, array $randuri): array
    {
        $cuBifa = self::pacheteCuStocDinComponente($db);
        if ($cuBifa === []) {
            return $randuri;
        }
        try {
            $ids = array_keys($cuBifa);
            $stmt = $db->prepare('SELECT id, name, slug, price, sale_price, image_url, bundle_items_json FROM products
                WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND deleted_at IS NULL AND is_active = 1 AND out_of_stock = 1');
            $stmt->execute($ids);
            $randuri = array_merge($randuri, $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
        } catch (Throwable) {
            // Rămân cele citite.
        }
        $stoc = self::stocPachete($db, array_values(array_filter(
            array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $randuri),
            static fn (int $id): bool => isset($cuBifa[$id])
        )));

        return array_values(array_filter($randuri, static fn (array $r): bool => !isset($stoc[(int) ($r['id'] ?? 0)])
            || $stoc[(int) $r['id']] > 0));
    }

    // ── Pagina pachetului: „Ce conține pachetul” (șabloanele fără sloturi) ──

    /** Șablonul folosește sloturile pachetului ({{bundle_item_…}}) în HTML, CSS sau JS? */
    public static function sablonCuSloturi(?array $sablon): bool
    {
        if (!is_array($sablon)) {
            return false;
        }

        return str_contains((string) ($sablon['html_content'] ?? '') . "\n" . (string) ($sablon['css_content'] ?? '') . "\n"
            . (string) ($sablon['js_content'] ?? ''), '{{bundle_item_');
    }

    /**
     * Secțiunea „Ce conține pachetul” de pe pagina unui pachet al cărui șablon nu folosește sloturile (aspectul implicit al
     * paginii de produs sau un șablon fără {{bundle_item_…}}): fiecare produs, în ordinea din editor, cu poza, numele, cantitatea
     * și linkul spre pagina lui (doar la un produs activ; unul șters e sărit). Cu foaia de stil a pluginului, doar aici. Fără
     * plugin, fără conținut sau cu un șablon cu sloturi: '' (pagina rămâne octet cu octet cea de dinainte).
     */
    public static function sectiuneContinut(?PDO $db, array $produs, ?array $sablon): string
    {
        if (!self::activ() || !$db instanceof PDO || self::sablonCuSloturi($sablon)) {
            return '';
        }
        $intrari = self::normalizeaza($produs['bundle_items_json'] ?? '[]');
        if ($intrari === []) {
            return '';
        }
        $ids = array_column($intrari, 'id');
        try {
            $stmt = $db->prepare('SELECT id, name, slug, image_url, is_active FROM products WHERE id IN (' . implode(',', array_fill(0, count($ids), '?'))
                . ') AND deleted_at IS NULL');
            $stmt->execute($ids);
            $dupaId = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rand) {
                $dupaId[(int) $rand['id']] = $rand;
            }
        } catch (Throwable) {
            return '';
        }
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);
        $randuri = '';
        foreach ($intrari as $intrare) {
            $p = $dupaId[$intrare['id']] ?? null;
            if (!is_array($p)) {
                continue;
            }
            $nume = (string) ($p['name'] ?? '');
            $slug = trim((string) ($p['slug'] ?? ''));
            $url = $slug !== '' && (int) ($p['is_active'] ?? 0) === 1 ? '/produs/' . rawurlencode($slug) : '';
            $imagine = trim((string) ($p['image_url'] ?? ''));
            $imagine = PozeOptimizate::src($imagine !== '' ? $imagine : '/assets/img/product-placeholder.svg');
            $poza = '<img class="pachet-continut__img" src="' . $e($imagine) . '" alt="' . $e($nume) . '"' . PozeOptimizate::dimensiuni($imagine)
                . ' loading="lazy" decoding="async" onerror="this.onerror=null;this.src=\'/assets/img/product-placeholder.svg\';">';
            $randuri .= '<li class="pachet-continut__produs">'
                . ($url !== '' ? '<a class="pachet-continut__media" href="' . $e($url) . '" tabindex="-1" aria-hidden="true">' . $poza . '</a>'
                    : '<span class="pachet-continut__media">' . $poza . '</span>')
                . '<span class="pachet-continut__text">'
                . ($url !== '' ? '<a class="pachet-continut__nume" href="' . $e($url) . '">' . $e($nume) . '</a>'
                    : '<span class="pachet-continut__nume">' . $e($nume) . '</span>')
                . ($intrare['qty'] !== '' ? '<span class="pachet-continut__cant">Cantitate: ' . $e($intrare['qty']) . '</span>' : '')
                . ($intrare['desc'] !== '' ? '<span class="pachet-continut__desc">' . $e($intrare['desc']) . '</span>' : '')
                . '</span></li>';
        }
        if ($randuri === '') {
            return '';
        }

        return self::linkFoaie()
            . '<section class="pachet-continut" aria-labelledby="pachet-continut-titlu">'
            . '<h2 class="pachet-continut__titlu" id="pachet-continut-titlu">Ce conține pachetul</h2>'
            . '<ul class="pachet-continut__lista">' . $randuri . '</ul></section>' . "\n";
    }

    // ── {{product_bundles_section}}: pachetele din care face parte produsul ──

    /**
     * Pachetele active care conțin produsul (id-urile; ordinea și stocul le pune cine le arată). Fără plugin: niciunul.
     *
     * @return list<int>
     */
    public static function idPacheteCareContin(?PDO $db, int $idProdus): array
    {
        if ($idProdus <= 0 || !$db instanceof PDO || !self::activ()) {
            return [];
        }
        try {
            $randuri = $db->query("SELECT id, bundle_items_json FROM products WHERE deleted_at IS NULL AND is_active = 1
                AND bundle_items_json IS NOT NULL AND bundle_items_json <> '' AND bundle_items_json <> '[]'")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
        $ids = [];
        foreach ($randuri as $rand) {
            $idPachet = (int) ($rand['id'] ?? 0);
            if ($idPachet === $idProdus) {
                continue;
            }
            foreach (self::normalizeaza($rand['bundle_items_json'] ?? '[]') as $element) {
                if ($element['id'] === $idProdus) {
                    $ids[] = $idPachet;
                    break;
                }
            }
        }

        return $ids;
    }

    /**
     * Secțiunea {{product_bundles_section}}: „Face parte din pachetele:”, cu cardul produselor similare (ProduseSimilare::cardHtml:
     * poza, numele, prețul cu cel vechi tăiat, linkul, „Adaugă în coș”), cu foaia de stil a pluginului doar aici. Fără carduri: ''.
     *
     * @param list<array<string, mixed>> $carduri elementele cardurilor (SiteController::pacheteProdusului), deja ordonate
     */
    public static function sectiunePacheteProdus(array $carduri, string $descriereImplicita = ''): string
    {
        if ($carduri === []) {
            return '';
        }
        $html = '';
        foreach ($carduri as $card) {
            $html .= ProduseSimilare::cardHtml($card, $descriereImplicita);
        }

        return self::linkFoaie()
            . '<section class="pachete-produs" data-pachete-produs="1" aria-labelledby="pachete-produs-titlu">'
            . '<div class="similar-products__head"><h3 id="pachete-produs-titlu">Face parte din pachetele:</h3></div>'
            . '<div class="pachete-produs__grila">' . $html . '</div></section>';
    }

    /**
     * Codurile {{product_bundles_section}}, {{product_bundles_count}} și {{product_bundle_N_name|url|image_url|price}} (N = 1…6)
     * din șablonul produsului; goale fără pachete (și fără plugin), ca un șablon să nu rămână cu codul pe ecran. Secțiunea e
     * markup (în $brute), restul se escapează ca orice text al șablonului.
     *
     * @param list<array<string, mixed>> $carduri
     * @param array<string, string> $harta
     * @param array<string, bool> $brute
     */
    public static function sloturiPacheteProdus(array $carduri, string $sectiune, array &$harta, array &$brute): void
    {
        $harta['product_bundles_section'] = $sectiune;
        $brute['product_bundles_section'] = true;
        $harta['product_bundles_count'] = $carduri === [] ? '' : (string) count($carduri);
        for ($i = 1; $i <= self::MAX_PACHETE_PRODUS; $i++) {
            $card = $carduri[$i - 1] ?? null;
            $harta['product_bundle_' . $i . '_name'] = is_array($card) ? (string) ($card['name'] ?? '') : '';
            $harta['product_bundle_' . $i . '_url'] = is_array($card) ? (string) ($card['url'] ?? '') : '';
            $harta['product_bundle_' . $i . '_image_url'] = is_array($card) ? (string) ($card['image_url'] ?? '') : '';
            $harta['product_bundle_' . $i . '_price'] = is_array($card) ? (string) ($card['price_label'] ?? '') : '';
        }
    }

    /**
     * Codurile pachetelor produsului în lista „Coduri disponibile pentru template” (tab-ul „Coduri generale produse”), doar cu
     * pluginul pe site.
     *
     * @return list<array{label:string, token:string}>
     */
    public static function coduriPacheteProdus(): array
    {
        if (!self::activ()) {
            return [];
        }

        return [
            ['label' => 'Pachete din care face parte produsul', 'token' => '{{product_bundles_section}}'],
            ['label' => 'Pachete din care face parte: câte sunt', 'token' => '{{product_bundles_count}}'],
            ['label' => 'Pachetul 1 al produsului: denumire (schimbă 1 cu 2…' . self::MAX_PACHETE_PRODUS . ')', 'token' => '{{product_bundle_1_name}}'],
            ['label' => 'Pachetul 1 al produsului: link', 'token' => '{{product_bundle_1_url}}'],
            ['label' => 'Pachetul 1 al produsului: adresa imaginii', 'token' => '{{product_bundle_1_image_url}}'],
            ['label' => 'Pachetul 1 al produsului: preț (redus, dacă are)', 'token' => '{{product_bundle_1_price}}'],
        ];
    }

    /** Foaia de stil a pluginului pe pagina produsului (secțiunile de mai sus), cu versiunea fișierului. */
    private static function linkFoaie(): string
    {
        return '<link rel="stylesheet" href="/assets/css/pachete-produse.css?v=' . (int) (@filemtime(Paths::public('assets/css/pachete-produse.css')) ?: 1)
            . '" data-pachete-css="1">';
    }

    /**
     * @return array<int, list<array{id:int,name:string,slug:string,url:string,price:float,image_url:string}>>
     */
    private static function hartaComponentaCatrePachet(PDO $db): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }
        try {
            $randuri = $db->query("SELECT id, name, slug, price, sale_price, image_url, bundle_items_json FROM products
                WHERE deleted_at IS NULL AND is_active = 1 AND out_of_stock = 0 AND bundle_items_json IS NOT NULL
                AND bundle_items_json <> '' AND bundle_items_json <> '[]'")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return self::$memo = [];
        }
        // Pachetele cu „Stoc din produsele componente” se propun după stocul socotit din produsele lor.
        $randuri = self::cuRegulaStocului($db, $randuri);
        $harta = [];
        foreach ($randuri as $rand) {
            if (!is_array($rand)) {
                continue;
            }
            $idPachet = (int) ($rand['id'] ?? 0);
            $slug = trim((string) ($rand['slug'] ?? ''));
            if ($idPachet <= 0 || $slug === '') {
                continue;
            }
            $elemente = json_decode((string) ($rand['bundle_items_json'] ?? ''), true);
            if (!is_array($elemente)) {
                continue;
            }
            $redus = (float) ($rand['sale_price'] ?? 0);
            $imagine = trim((string) ($rand['image_url'] ?? ''));
            $pachet = [
                'id' => $idPachet,
                'name' => (string) ($rand['name'] ?? ''),
                'slug' => $slug,
                'url' => '/produs/' . rawurlencode($slug),
                'price' => $redus > 0 ? $redus : (float) ($rand['price'] ?? 0),
                'image_url' => $imagine !== '' ? $imagine : '/assets/img/product-placeholder.svg',
            ];
            $vazuteAici = [];
            foreach ($elemente as $element) {
                if (!is_array($element)) {
                    continue;
                }
                $idComponenta = (int) ($element['id'] ?? 0);
                // Același produs de două ori în același pachet n-are voie să ducă la două propuneri identice.
                if ($idComponenta <= 0 || $idComponenta === $idPachet || isset($vazuteAici[$idComponenta])) {
                    continue;
                }
                $vazuteAici[$idComponenta] = true;
                $harta[$idComponenta][] = $pachet;
            }
        }
        foreach ($harta as &$listaPachete) {
            usort($listaPachete, static fn (array $a, array $b): int => $a['price'] <=> $b['price']);
        }
        unset($listaPachete);

        return self::$memo = $harta;
    }
}

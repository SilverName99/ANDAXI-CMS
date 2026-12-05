<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AdminActivityLog;
use App\Support\AdminCsrf;
use App\Support\ErpStock;
use App\Support\Flash;
use App\Support\PacheteProduse;
use App\Support\Plugins;
use App\Support\ProductCategories;
use App\Support\RecenziiPachete;
use App\Support\ResponseCache;
use App\Support\Settings;
use App\Support\View;
use PDO;
use Throwable;

/**
 * Produse → „Pachete produse” (pluginul `pachete_produse`, 2 dec 2026; docs/PLUGINURI.md, „Pachete de produse”): lista tuturor
 * pachetelor (produsele cu conținut, `products.bundle_items_json`) și editorul lor, independent de șablonul paginii.
 *
 * Un pachet rămâne un produs: editorul trimite același formular ca editorul produsului, pe aceleași rute (`POST /admin/products`
 * la un pachet nou, `POST /admin/products/{id}/update`, `POST /admin/products/{id}/delete`), deci salvarea, coșul, cupoanele,
 * punctele, comenzile și ERP-ul îl tratează exact ca înainte. Câmpurile produsului pe care editorul nu le arată (marca,
 * etichetele, insignele, produsele similare, câmpurile suplimentare, ofertele BBD, precomanda, categoriile în plus, canonicalul…)
 * pleacă ascunse, cu valoarea din bază, ca salvarea să nu le golească; cele pe care AdminController le scrie doar când sunt în
 * formular (EAN, poziția în liste, transportul gratuit, avertismentul) lipsesc, deci rămân neatinse. `pachet_editor=1` întoarce
 * omul aici după salvare (AdminController::adresaDupaProdus).
 *
 * Tot aici (3 dec 2026), bifa „Recenziile se pot da și la pachete” (App\Support\RecenziiPachete, setarea `recenzii_la_pachete`):
 * `POST /admin/products/pachete/recenzii`, cu jetonul formularului, un rând în Jurnal activitate (`pachete_recenzii_salvat`) și
 * cache-ul paginilor golit (cardurile din cache au stelele).
 */
final class PacheteProduseAdminController
{
    use Comun;

    /** `GET /admin/products/pachete`: lista pachetelor, cu căutarea după nume sau SKU. */
    public function lista(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $toate = $db instanceof PDO ? self::pachete($db) : [];
        $cautare = trim((string) (is_scalar($_GET['q'] ?? null) ? $_GET['q'] : ''));
        $pachete = $cautare === '' ? $toate : array_values(array_filter($toate, static function (array $p) use ($cautare): bool {
            $text = self::faraDiacritice($p['name'] . ' ' . $p['sku']);
            foreach (preg_split('/\s+/u', self::faraDiacritice($cautare)) ?: [] as $cuvant) {
                if ($cuvant !== '' && !str_contains($text, $cuvant)) {
                    return false;
                }
            }
            return true;
        }));
        View::render('admin/pachete-produse', [
            'title' => 'Pachete produse',
            'pachete' => $pachete,
            'total' => count($toate),
            'cautare' => $cautare,
            'areErp' => Plugins::vizibil('erp'),
            'recenzii' => [
                'are_sens' => Plugins::vizibil('recenzii'),
                'permise' => RecenziiPachete::permise($db instanceof PDO ? Settings::all($db) : []),
                'aprobate' => $db instanceof PDO ? self::recenziiAprobate($db, array_column($toate, 'id')) : 0,
            ],
        ], 'admin/layout');
    }

    /**
     * `POST /admin/products/pachete/recenzii`: bifa „Recenziile se pot da și la pachete” (bifată = ca până acum). Doar cu pluginul
     * recenzii pe site (altfel bifa n-are ce face și formularul nu se arată).
     */
    public function salveazaRecenzii(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        if (!AdminCsrf::valid()) {
            Flash::set('error', 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.');
            header('Location: /admin/products/pachete');
            return;
        }
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea la baza de date nu este disponibilă.');
            header('Location: /admin/products/pachete');
            return;
        }
        if (!Plugins::vizibil('recenzii')) {
            Flash::set('error', 'Recenziile nu sunt pe site (pluginul Recenzii produse), deci bifa nu are efect.');
            header('Location: /admin/products/pachete');
            return;
        }
        $permise = isset($_POST[RecenziiPachete::CHEIE]);
        Settings::save($db, [RecenziiPachete::CHEIE => $permise ? '1' : '0']);
        RecenziiPachete::uita();
        ResponseCache::purgePageCache();
        AdminActivityLog::log($db, 'pachete_recenzii_salvat', ['permise' => $permise ? 1 : 0]);
        Flash::set('success', $permise ? 'Recenziile se pot da și la pachete.' : 'Pachetele nu mai au recenzii pe site.');
        header('Location: /admin/products/pachete#pachete-recenzii');
    }

    /** Câte recenzii aprobate au pachetele (pentru nota de lângă bifă). @param list<int> $ids */
    private static function recenziiAprobate(PDO $db, array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return 0;
        }
        try {
            $stmt = $db->prepare('SELECT COUNT(*) FROM product_reviews WHERE is_approved = 1 AND product_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            return (int) $stmt->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    /** `GET /admin/products/pachete/nou`: editorul unui pachet nou, cu șablonul ales automat. */
    public function nou(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea DB nu este disponibilă.');
            header('Location: /admin/products/pachete');
            return;
        }
        $setari = Settings::all($db);
        $produs = [
            'id' => 0, 'name' => '', 'slug' => '', 'sku' => '', 'price' => '', 'sale_price' => '', 'sale_price_periods_json' => '[]',
            'vat_percent' => Settings::cotaTvaImplicita($setari), 'vat_included' => 1, 'stock' => 0, 'out_of_stock' => 0,
            'weight_grams' => '', 'image_url' => '', 'gallery_images_json' => '[]', 'short_description' => '', 'description' => '',
            'is_active' => 1, 'hidden_in_catalog' => 0, 'category_id' => null, 'product_template_id' => self::sablonPachet($db),
            'bundle_items_json' => '[]', 'bundle_stock_from_components' => 0, 'discount_badge_mode' => 'percent',
        ];
        $this->randeazaEditor($db, $produs, true);
    }

    /** `GET /admin/products/pachete/{id}`: editorul unui pachet (sau al unui produs care devine pachet: „Transformă în pachet”). */
    public function editor(array $params): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $id = (int) ($params['id'] ?? 0);
        $produs = null;
        if ($db instanceof PDO && $id > 0) {
            try {
                $stmt = $db->prepare('SELECT * FROM products WHERE id = :id AND deleted_at IS NULL LIMIT 1');
                $stmt->execute(['id' => $id]);
                $produs = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable) {
                $produs = null;
            }
        }
        if (!is_array($produs) || !$db instanceof PDO) {
            Flash::set('error', 'Pachetul nu a fost găsit (poate a fost șters).');
            header('Location: /admin/products/pachete');
            return;
        }
        $this->randeazaEditor($db, $produs, false);
    }

    /**
     * Toate pachetele (produsele neșterse cu conținut), cele mai noi întâi, cu stocul pus ca peste tot (stocul lor, cel din ERP
     * după SKU sau cel socotit din produsele lor) și prețul redus de azi.
     *
     * @return list<array{id:int, name:string, sku:string, slug:string, image_url:string, price:float, pret_redus:?float,
     *                    stock:int, din_erp:bool, din_componente:bool, out_of_stock:bool, is_active:bool, ascuns:bool, produse:int}>
     */
    public static function pachete(PDO $db): array
    {
        $ids = PacheteProduse::idPachete($db);
        if ($ids === []) {
            return [];
        }
        $lista = array_keys($ids);
        try {
            $stmt = $db->prepare('SELECT * FROM products WHERE id IN (' . implode(',', array_fill(0, count($lista), '?')) . ') ORDER BY id DESC');
            $stmt->execute($lista);
            $randuri = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return [];
        }
        ErpStock::applyToProducts($db, $randuri);
        $azi = date('Y-m-d');
        $rezultat = [];
        foreach ($randuri as $r) {
            $pret = (float) ($r['price'] ?? 0);
            $rezultat[] = [
                'id' => (int) $r['id'],
                'name' => (string) ($r['name'] ?? ''),
                'sku' => trim((string) ($r['sku'] ?? '')),
                'slug' => (string) ($r['slug'] ?? ''),
                'image_url' => trim((string) ($r['image_url'] ?? '')),
                'price' => $pret,
                'pret_redus' => self::pretRedusAzi($pret, $r['sale_price'] ?? null, (string) ($r['sale_price_periods_json'] ?? ''), $azi),
                'stock' => (int) ($r['stock'] ?? 0),
                'din_erp' => (int) ($r['stock_from_erp'] ?? 0) === 1 && (int) ($r['stock_from_components'] ?? 0) !== 1,
                'din_componente' => (int) ($r['stock_from_components'] ?? 0) === 1,
                'out_of_stock' => (int) ($r['out_of_stock'] ?? 0) === 1,
                'is_active' => (int) ($r['is_active'] ?? 0) === 1,
                'ascuns' => (int) ($r['hidden_in_catalog'] ?? 0) === 1,
                'produse' => count(PacheteProduse::normalizeaza($r['bundle_items_json'] ?? '[]')),
            ];
        }

        return $rezultat;
    }

    /**
     * Șablonul unui pachet nou: șablonul de produs activ folosit de cele mai multe pachete dintre cele care folosesc sloturile
     * pachetului ({{bundle_item_…}}; la egalitate, cel mai vechi), altfel primul activ cu sloturi; fără niciunul, șablonul implicit
     * al produselor (null). Editorul îl arată, iar omul îl poate schimba.
     */
    public static function sablonPachet(PDO $db): ?int
    {
        try {
            $sabloane = $db->query('SELECT id, html_content, css_content, js_content FROM product_templates WHERE is_active = 1 ORDER BY id ASC')
                ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            return null;
        }
        $cuSloturi = [];
        foreach ($sabloane as $sablon) {
            if (PacheteProduse::sablonCuSloturi($sablon)) {
                $cuSloturi[(int) $sablon['id']] = 0;
            }
        }
        if ($cuSloturi === []) {
            return null;
        }
        $ids = PacheteProduse::idPachete($db);
        if ($ids !== []) {
            try {
                $lista = array_keys($ids);
                $stmt = $db->prepare('SELECT product_template_id FROM products WHERE id IN (' . implode(',', array_fill(0, count($lista), '?')) . ')');
                $stmt->execute($lista);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $idSablon) {
                    if (isset($cuSloturi[(int) $idSablon])) {
                        $cuSloturi[(int) $idSablon]++;
                    }
                }
            } catch (Throwable) {
                // Rămâne ordinea id-urilor.
            }
        }
        $maxim = max($cuSloturi);
        foreach ($cuSloturi as $idSablon => $folosit) {
            if ($folosit === $maxim) {
                return $idSablon;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $produs rândul din `products` (sau valorile unui pachet nou) */
    private function randeazaEditor(PDO $db, array $produs, bool $nou): void
    {
        $id = (int) ($produs['id'] ?? 0);
        $stoc = $produs;
        if (!$nou) {
            $randuri = [$produs];
            ErpStock::applyToProducts($db, $randuri);
            $stoc = $randuri[0];
        }
        $seo = $nou ? \App\Support\Seo::gol() : \App\Support\Seo::citeste($db, 'product', (string) $id);
        $campuri = [];
        $categoriiInPlus = [];
        if (!$nou) {
            try {
                $stmt = $db->prepare('SELECT field_id, `value` FROM product_extra_field_values WHERE product_id = :id');
                $stmt->execute(['id' => $id]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rand) {
                    $campuri[(int) $rand['field_id']] = (string) ($rand['value'] ?? '');
                }
            } catch (Throwable) {
                $campuri = [];
            }
            $categoriiInPlus = ProductCategories::idsForProducts($db, [$id])[$id] ?? [];
        }
        $categorii = [];
        $sabloane = [];
        $galerie = [];
        $candidate = [];
        try {
            $categorii = $db->query('SELECT id, name FROM product_categories ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $sabloane = $db->query('SELECT id, name, slug, is_active, html_content, css_content, js_content FROM product_templates ORDER BY id DESC')
                ->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $galerie = $db->query("SELECT title, image_url FROM gallery_images WHERE media_type = 'image' ORDER BY id DESC LIMIT 300")
                ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            // O listă lipsă rămâne goală; editorul merge mai departe.
        }
        try {
            // Produsele care se pot pune în pachet: toate cele neșterse, și cele ascunse din catalog sau inactive (marcate).
            foreach ($db->query('SELECT id, name, sku, image_url, is_active, hidden_in_catalog FROM products WHERE deleted_at IS NULL ORDER BY name, id')
                ->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rand) {
                if ((int) $rand['id'] === $id) {
                    continue;
                }
                $candidate[] = ['id' => (int) $rand['id'], 'nume' => (string) $rand['name'], 'sku' => trim((string) ($rand['sku'] ?? '')),
                    'imagine' => trim((string) ($rand['image_url'] ?? '')), 'activ' => (int) $rand['is_active'] === 1,
                    'ascuns' => (int) ($rand['hidden_in_catalog'] ?? 0) === 1];
            }
        } catch (Throwable) {
            $candidate = [];
        }
        View::render('admin/pachete-editor', [
            'title' => $nou ? 'Pachet nou' : 'Pachet: ' . (string) ($produs['name'] ?? ''),
            'nou' => $nou,
            'produs' => $produs,
            'stoc' => $stoc,
            'seoPachet' => $seo,
            'campuriSuplimentare' => $campuri,
            'categoriiInPlus' => $categoriiInPlus,
            'categorii' => $categorii,
            'sabloane' => $sabloane,
            'galerie' => $galerie,
            'candidate' => $candidate,
            'continut' => PacheteProduse::normalizeaza($produs['bundle_items_json'] ?? '[]'),
            'esteDejaPachet' => PacheteProduse::normalizeaza($produs['bundle_items_json'] ?? '[]') !== [],
            'csrf' => AdminCsrf::token(),
            'numeMagazinSeo' => \App\Support\SeoMeta::numeMagazin(Settings::all($db)),
        ], 'admin/layout');
    }

    /** Prețul redus valabil azi: o perioadă programată care cuprinde ziua, altfel prețul redus simplu (sub preț); altfel null. */
    private static function pretRedusAzi(float $pret, mixed $redus, string $perioade, string $azi): ?float
    {
        $lista = json_decode($perioade, true);
        foreach (is_array($lista) ? $lista : [] as $perioada) {
            if (!is_array($perioada)) {
                continue;
            }
            $de = substr((string) ($perioada['start_date'] ?? ''), 0, 10);
            $pana = substr((string) ($perioada['end_date'] ?? ''), 0, 10);
            $valoare = (float) ($perioada['sale_price'] ?? 0);
            if ($de !== '' && $pana !== '' && $de <= $azi && $azi <= $pana && $valoare > 0 && $valoare < $pret) {
                return $valoare;
            }
        }
        $valoare = is_numeric($redus) ? (float) $redus : 0.0;

        return $valoare > 0 && $valoare < $pret ? $valoare : null;
    }

    private static function faraDiacritice(string $text): string
    {
        $text = mb_strtolower(trim($text));

        return strtr($text, ['ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't']);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AdminActivityLog;
use App\Support\AdminCsrf;
use App\Support\DesignuriProduse;
use App\Support\Flash;
use App\Support\ResponseCache;
use App\Support\Settings;
use App\Support\Tema;
use App\Support\View;
use PDO;

/**
 * Produse → „Cutii de promoție” (pluginul catalog, decembrie 2026; docs/PLUGINURI.md, „Designurile listelor de produse”): cutiile
 * pe care grila magazinului în designul `mixt` ({{shop_catalog|design=mixt}}) le pune printre produse. Fără cod: textul, subtextul,
 * linkul, culoarea, o poză, după al câtelea produs și lățimea (una sau două coloane). Se țin în setarea `magazin_cutii_promo`
 * (JSON, DesignuriProduse::cutiiPromo), deci fără tabel nou; fără nicio cutie, grila nu are cutii.
 */
final class CutiiPromoAdminController
{
    use Comun;

    /** `GET /admin/products/cutii-promo`: cutiile de acum și un rând gol pentru una nouă. */
    public function pagina(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        $setari = $db instanceof PDO ? Settings::all($db) : [];
        View::render('admin/cutii-promo', [
            'title' => 'Cutii de promoție',
            'cutii' => DesignuriProduse::cutiiPromo($setari, false),
            'culoareTema' => Tema::culoarePrincipala(),
            'csrf' => AdminCsrf::token(),
        ], 'admin/layout');
    }

    /** `POST /admin/products/cutii-promo`: salvează toate cutiile (cele fără text sau bifate „Șterge” pleacă). */
    public function salveaza(): void
    {
        if (!$this->guard()) {
            return;
        }
        if (!AdminCsrf::valid()) {
            Flash::set('error', 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.');
            header('Location: /admin/products/cutii-promo');
            return;
        }
        $db = $this->db();
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea DB nu este disponibilă.');
            header('Location: /admin/products/cutii-promo');
            return;
        }
        $cutii = [];
        $randuri = is_array($_POST['cutii'] ?? null) ? $_POST['cutii'] : [];
        foreach ($randuri as $rand) {
            if (!is_array($rand) || !empty($rand['sterge'])) {
                continue;
            }
            $cutie = DesignuriProduse::cutie([
                'text' => is_scalar($rand['text'] ?? null) ? (string) $rand['text'] : '',
                'subtext' => is_scalar($rand['subtext'] ?? null) ? (string) $rand['subtext'] : '',
                'link' => is_scalar($rand['link'] ?? null) ? (string) $rand['link'] : '',
                // Culoarea temei (bifa „culoarea site-ului”) se ține ca gol: urmează tema dacă se schimbă.
                'culoare' => !empty($rand['culoare_tema']) ? '' : (is_scalar($rand['culoare'] ?? null) ? (string) $rand['culoare'] : ''),
                'imagine' => is_scalar($rand['imagine'] ?? null) ? (string) $rand['imagine'] : '',
                'pozitie' => is_scalar($rand['pozitie'] ?? null) ? (string) $rand['pozitie'] : '',
                'latime' => (int) ($rand['latime'] ?? 1),
                'activa' => !empty($rand['activa']),
            ]);
            if ($cutie !== null) {
                $cutii[] = $cutie;
            }
            if (count($cutii) >= DesignuriProduse::CUTII_MAXIM) {
                break;
            }
        }
        usort($cutii, static fn (array $a, array $b): int => $a['pozitie'] <=> $b['pozitie']);
        Settings::save($db, [DesignuriProduse::CHEIE_CUTII => $cutii === [] ? '' : (string) json_encode($cutii, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        // Grila magazinului se schimbă: paginile din cache se refac.
        ResponseCache::purgePageCache();
        AdminActivityLog::log($db, 'cutii_promo_salvate', ['cutii' => count($cutii)]);
        Flash::set('success', $cutii === [] ? 'Nu mai e nicio cutie de promoție în magazin.' : 'Cutiile de promoție au fost salvate.');
        header('Location: /admin/products/cutii-promo');
    }
}

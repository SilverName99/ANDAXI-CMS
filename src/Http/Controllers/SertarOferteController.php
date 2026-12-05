<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AdminActivityLog;
use App\Support\AdminCsrf;
use App\Support\Flash;
use App\Support\Plugins;
use App\Support\ResponseCache;
use App\Support\SertarOferte;
use App\Support\Settings;
use App\Support\View;
use PDO;

/**
 * Pluginul `sertar_oferte` (docs/PLUGINURI.md, „Sertar lateral „Oferte””; App\Support\SertarOferte): Produse → „Sertar oferte”
 * (`/admin/products/sertar-oferte`): pornit sau oprit, conținutul („Oferte” sau „Cadouri pe praguri”, al doilea doar cu pluginul
 * cadouri_checkout), titlul, textul butonului și numărul maxim de produse. Cine are voie la produse (administratorul general și
 * rolul magazin); salvarea cu jetonul formularului și un rând în Jurnal activitate (`sertar_oferte_salvat`).
 */
final class SertarOferteController
{
    use Comun;

    public function pagina(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        View::render('admin/sertar-oferte', [
            'title' => 'Sertar oferte',
            'sertar' => SertarOferte::setari(Settings::all($db)),
            'cadouriDisponibile' => SertarOferte::cadouriDisponibile(),
            'cuBbd' => Plugins::vizibil('oferte_bbd'),
            'oferteAcum' => $db instanceof PDO ? count(SertarOferte::oferte($db, SertarOferte::MAX_PRODUSE)) : 0,
        ], 'admin/layout');
    }

    public function salveaza(): void
    {
        if (!$this->guard()) {
            return;
        }
        $db = $this->db();
        if (!AdminCsrf::valid()) {
            Flash::set('error', 'Sesiunea formularului a expirat. Reîncarcă pagina și încearcă din nou.');
            header('Location: /admin/products/sertar-oferte');
            return;
        }
        if (!$db instanceof PDO) {
            Flash::set('error', 'Conexiunea la baza de date nu este disponibilă.');
            header('Location: /admin/products/sertar-oferte');
            return;
        }
        $mod = is_string($_POST['mod'] ?? null) ? $_POST['mod'] : 'oferte';
        $mod = isset(SertarOferte::MODURI[$mod]) ? $mod : 'oferte';
        if ($mod === 'cadouri' && !SertarOferte::cadouriDisponibile()) {
            Flash::set('error', '„Cadouri pe praguri” se poate alege doar cu pluginul Cadouri în Checkout pornit.');
            header('Location: /admin/products/sertar-oferte');
            return;
        }
        $maxText = trim((string) (is_scalar($_POST['max'] ?? null) ? $_POST['max'] : ''));
        $max = ctype_digit($maxText) ? max(1, min(SertarOferte::MAX_PRODUSE, (int) $maxText)) : SertarOferte::MAX_IMPLICIT;
        $titlu = \App\Support\CadouriCheckout::text($_POST['titlu'] ?? '', SertarOferte::MAX_TITLU);
        $buton = \App\Support\CadouriCheckout::text($_POST['buton'] ?? '', SertarOferte::MAX_BUTON);
        // Textele cadourilor pe praguri: un text scris exact ca implicitul (sau gol) rămâne gol.
        $texte = [];
        foreach (SertarOferte::TEXTE_CADOURI as $cheie => [, $implicit]) {
            $t = \App\Support\CadouriCheckout::text($_POST['text_' . $cheie] ?? '', SertarOferte::MAX_TEXT);
            $texte['sertar_oferte_text_' . $cheie] = $t === $implicit ? '' : $t;
        }
        // Culorile: doar #rrggbb sau #rgb; altceva, gol sau exact culoarea implicită rămâne gol (culoarea de până acum).
        foreach (SertarOferte::CULORI as $cheie => [, $implicit]) {
            $c = SertarOferte::culoare($_POST['culoare_' . $cheie] ?? '');
            $texte['sertar_oferte_culoare_' . $cheie] = $c === $implicit ? '' : $c;
        }
        $inaltimeDesktop = SertarOferte::inaltime($_POST['inaltime_desktop'] ?? '');
        $inaltimeTelefon = SertarOferte::inaltime($_POST['inaltime_telefon'] ?? '');
        // Un text scris exact ca implicitul modului (sau gol) rămâne gol: urmează implicitul și la schimbarea modului.
        Settings::save($db, $texte + [
            'sertar_oferte_inaltime_desktop' => $inaltimeDesktop > 0 ? (string) $inaltimeDesktop : '',
            'sertar_oferte_inaltime_telefon' => $inaltimeTelefon > 0 ? (string) $inaltimeTelefon : '',
            'sertar_oferte_activ' => isset($_POST['activ']) ? '1' : '0',
            'sertar_oferte_mod' => $mod,
            'sertar_oferte_titlu' => $titlu === SertarOferte::TITLU_IMPLICIT[$mod] ? '' : $titlu,
            'sertar_oferte_buton' => $buton === SertarOferte::BUTON_IMPLICIT[$mod] ? '' : $buton,
            'sertar_oferte_max' => $max === SertarOferte::MAX_IMPLICIT ? '' : (string) $max,
        ]);
        ResponseCache::purgePageCache();
        AdminActivityLog::log($db, 'sertar_oferte_salvat', ['activ' => isset($_POST['activ']) ? 1 : 0, 'mod' => $mod]);
        Flash::set('success', 'Sertarul a fost salvat.');
        header('Location: /admin/products/sertar-oferte');
    }
}

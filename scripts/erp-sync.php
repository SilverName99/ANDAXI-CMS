<?php

declare(strict_types=1);

/**
 * Reîncearcă trimiterea în ERP a comenzilor rămase în urmă.
 *
 * De rulat din cron, la câteva minute:
 *   *\/5 * * * * php /cale/catre/site/scripts/erp-sync.php >/dev/null 2>&1
 *
 * Trimite doar comenzile al căror termen de reîncercare a venit, deci poate fi
 * rulat oricât de des fără să bombardeze ERP-ul. Ține la zi și starea
 * modulului „Magazin online” din ERP (bannerul din admin).
 */

require_once __DIR__ . '/../bootstrap.php';

use App\Http\Controllers\AdminController;
use App\Support\Database;
use App\Support\ErpClient;
use App\Support\ErpModul;
use App\Support\ErpSync;
use App\Support\Settings;

// Cronul e al unui plugin (config/plugins.php). Dacă licența site-ului nu-l
// are (sau, la cronurile care pornesc ceva nou, dacă pluginul se oprește),
// nu face nimic.
if (!\App\Support\Plugins::cronPermis(__FILE__)) {
    // Ieșire 0 când licența oprește pluginul; 2 când site-ul n-are licență (de văzut în monitorizare).
    [$mesajCron, $codCron] = \App\Support\Plugins::cronOprit(__FILE__);
    echo $mesajCron . "\n";
    exit($codCron);
}

$config = require __DIR__ . '/../config/app.php';
$db = Database::connection((array) ($config['db'] ?? []));

if (!$db instanceof PDO) {
    fwrite(STDERR, "Nu am putut deschide conexiunea la baza de date.\n");
    exit(1);
}

// Pașii de activare (config/activari.php) înaintea oricărei trimiteri: o licență care pornește ERP-ul
// fără nicio cerere web după (din linia de comandă, noaptea) scrie întâi pragul comenzilor trimise,
// ca istoricul de dinainte să nu plece în ERP (WP-12 E1 îl citește). Doar pe o bază la zi cu
// migrările: pe una neadoptată sau în urma codului nu scrie nimic și așteaptă `migreaza.php --aplica`.
\App\Support\Activari::ruleaza($db);

$settings = Settings::all($db);
if ((string) ($settings['erp_enabled'] ?? '0') !== '1') {
    echo "Integrarea cu ERP-ul este dezactivată; nu fac nimic.\n";
    exit(0);
}

$limit = isset($argv[1]) ? max(1, min(200, (int) $argv[1])) : 25;
$client = ErpClient::fromSettings($settings);

// 0) Starea modulului „Magazin online” din ERP. Ține la zi bannerul din admin
//    și, când modulul a fost pornit din nou, scoate din pauză comenzile ținute
//    aici cât a fost oprit, ca să plece chiar la pasul următor.
$stareModul = null;
if ($client !== null) {
    try {
        $stareModul = ErpModul::dinPing($client->ping());
        if ($stareModul !== null) {
            ErpModul::noteaza($db, $stareModul);
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Nu am putut întreba ERP-ul de starea modulului: ' . $exception->getMessage() . "\n");
    }
}

// 1) Comenzile care n-au ajuns încă în ERP.
$rezultat = ErpSync::retryPending($db, $limit);

printf(
    "[%s] Comenzi încercate: %d — trimise: %d, eșuate: %d, ținute (modulul oprit în ERP): %d\n",
    date('Y-m-d H:i:s'),
    $rezultat['incercate'],
    $rezultat['reusite'],
    $rezultat['esuate'],
    $rezultat['tinute']
);
// Pragul trimiterii (erp_trimite_din, WP-12 E1): fără prag nimic de spus (ca până acum).
if ($rezultat['prag'] === 'data') {
    echo 'Comenzile plasate înainte de ', $rezultat['prag_din'], " (legarea cu ERP-ul) pe care ERP-ul nu le-a primit niciodată nu se trimit automat.\n";
} elseif ($rezultat['prag'] !== 'fara') {
    echo 'Pragul trimiterii (erp_trimite_din) ', $rezultat['prag'] === 'lipsa' ? 'lipsește' : 'nu e o dată',
        ": nicio comandă nu se trimite automat până nu-l scrie pasul de activare al ERP-ului (docs/MIGRARI.md).\n";
}

// 1b) Plățile linkurilor de plată pe facturi pe care ERP-ul nu le-a primit încă (ERP oprit atunci): reluate pe rând.
$facturi = \App\Support\LinkPlataFactura::reiaAnunturile($db, $limit);
if ($facturi['incercate'] > 0) {
    printf("[%s] Plăți de facturi anunțate ERP-ului: %d din %d\n", date('Y-m-d H:i:s'), $facturi['reusite'], $facturi['incercate']);
}

// 2) Anulările și retururile care n-au apucat să ajungă în ERP (ERP oprit în
//    acel moment). Fiecare pe ruta ei.
$anulari = ErpSync::retryCancels($db, $limit);

if ($anulari['incercate'] > 0) {
    printf(
        "[%s] Anulări și retururi reluate: %d — duse la capăt: %d, eșuate: %d\n",
        date('Y-m-d H:i:s'),
        $anulari['incercate'],
        $anulari['reusite'],
        $anulari['esuate']
    );
}

// 3) Notificările pe care ERP-ul n-a reușit să ni le livreze (site jos în
//    momentul aprobării). Le luăm noi și le confirmăm după ce le aplicăm.
$notificari = ['preluate' => 0, 'aplicate' => 0, 'esuate' => 0];

if ($client !== null) {
    try {
        $pending = $client->pendingNotifications();
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Nu am putut citi notificările din ERP: ' . $exception->getMessage() . "\n");
        $pending = [];
    }

    $controller = new AdminController();
    $confirmate = [];

    foreach ($pending as $notificare) {
        $notificari['preluate']++;
        $payload = $notificare['payload'] ?? null;
        if (!is_array($payload)) {
            // Fără payload nu avem ce aplica; o confirmăm ca să nu se repete.
            $confirmate[] = (int) ($notificare['id'] ?? 0);
            continue;
        }

        try {
            $aplicat = $controller->handleErpEvent($payload);
        } catch (Throwable $exception) {
            $notificari['esuate']++;
            fwrite(STDERR, 'Notificare eșuată: ' . $exception->getMessage() . "\n");
            continue;
        }

        if (($aplicat['ok'] ?? false) !== true) {
            $notificari['esuate']++;
            fwrite(STDERR, 'Notificare respinsă: ' . (string) ($aplicat['message'] ?? '') . "\n");
            continue;
        }

        $notificari['aplicate']++;
        $confirmate[] = (int) ($notificare['id'] ?? 0);

        // AWB-ul generat aici trebuie să ajungă și în ERP.
        $awb = trim((string) ($aplicat['awb'] ?? ''));
        if ($awb !== '') {
            try {
                $client->reportAwb(
                    (string) ($payload['numarSite'] ?? ''),
                    $awb,
                    (string) ($aplicat['trackingUrl'] ?? '')
                );
            } catch (Throwable $exception) {
                fwrite(STDERR, 'Nu am putut raporta AWB-ul în ERP: ' . $exception->getMessage() . "\n");
            }
        }
    }

    $confirmate = array_values(array_filter($confirmate, static fn (int $id): bool => $id > 0));
    if ($confirmate !== []) {
        try {
            $client->confirmNotifications($confirmate);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Nu am putut confirma notificările: ' . $exception->getMessage() . "\n");
        }
    }
}

printf(
    "[%s] Notificări din ERP: preluate %d — aplicate %d, eșuate %d\n",
    date('Y-m-d H:i:s'),
    $notificari['preluate'],
    $notificari['aplicate'],
    $notificari['esuate']
);

// 4) Greutățile produselor, ținute în ERP (ambalajele se schimbă, iar cine le
//    cântărește lucrează acolo). Fără ele, AWB-ul pleacă cu greutatea implicită
//    din setări și FAN taxează diferența după recântărire.
$greutati = ['primite' => 0, 'actualizate' => 0, 'negasite' => 0];
// Cu modulul oprit, ERP-ul nu mai dă greutățile (403); rămân cele de pe site.
if ($client !== null && $stareModul !== ErpModul::OPRIT) {
    try {
        $dinErp = $client->productWeights();
        $greutati['primite'] = count($dinErp);
        if ($dinErp !== []) {
            $citeste = $db->prepare('SELECT id, weight_grams FROM products WHERE UPPER(sku) = :sku AND deleted_at IS NULL LIMIT 1');
            $scrie = $db->prepare('UPDATE products SET weight_grams = :greutate WHERE id = :id');
            foreach ($dinErp as $sku => $grame) {
                $citeste->execute(['sku' => $sku]);
                $produs = $citeste->fetch() ?: null;
                if (!is_array($produs)) {
                    // Cod din ERP fara pereche pe site: cel mai des, SKU scris altfel.
                    $greutati['negasite']++;
                    continue;
                }
                if ((int) ($produs['weight_grams'] ?? 0) === $grame) {
                    continue;
                }
                $scrie->execute(['greutate' => $grame, 'id' => (int) $produs['id']]);
                $greutati['actualizate']++;
            }
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Nu am putut citi greutățile din ERP: ' . $exception->getMessage() . "\n");
    }
}

if ($greutati['actualizate'] > 0 || $greutati['negasite'] > 0) {
    printf(
        "[%s] Greutăți din ERP: primite %d — actualizate %d, fără pereche pe site %d\n",
        date('Y-m-d H:i:s'),
        $greutati['primite'],
        $greutati['actualizate'],
        $greutati['negasite']
    );
}

exit(($rezultat['esuate'] > 0 || $anulari['esuate'] > 0 || $notificari['esuate'] > 0) ? 1 : 0);

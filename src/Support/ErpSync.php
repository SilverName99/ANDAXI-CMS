<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * Trimiterea comenzilor către ERP-ul ANDAXI.
 *
 * Comanda rămâne întotdeauna pe site: dacă ERP-ul nu răspunde, comanda se
 * salvează normal și se marchează pentru reîncercare. Reîncercările se fac
 * automat (cron: scripts/erp-sync.php) sau manual, din butonul „Retrimite în
 * ERP" din lista de comenzi.
 */
final class ErpSync
{
    /** Nu s-a încercat încă / așteaptă condiția de trimitere (ex. plata). */
    public const STATUS_PENDING = 'pending';
    /** Trimisă cu succes; ERP-ul a confirmat preluarea. */
    public const STATUS_SENT = 'sent';
    /** Ultima încercare a eșuat; se reîncearcă după `erp_next_retry_at`. */
    public const STATUS_FAILED = 'failed';
    /** Nu se trimite (comandă anulată, plată eșuată). */
    public const STATUS_SKIPPED = 'skipped';
    /** Trimisă în ERP, apoi anulată pe site; anularea n-a ajuns încă acolo. */
    public const STATUS_CANCEL_PENDING = 'cancel_pending';
    /** Trimisă în ERP și anulată și acolo. */
    public const STATUS_CANCELLED = 'cancelled';
    /** Trimisă în ERP, apoi returnată pe site; returul n-a ajuns încă acolo. */
    public const STATUS_RETUR_PENDING = 'retur_pending';

    /** Pauzele dintre reîncercări, în secunde. Ultima se repetă. */
    private const BACKOFF = [60, 300, 900, 3600, 21600, 43200];

    private const MAX_ATTEMPTS = 12;

    /**
     * Cât stă deoparte o comandă refuzată fiindcă modulul „Magazin online” e
     * oprit în ERP. Pauza nu consumă din încercări: oprirea poate ține oricât,
     * iar comanda trebuie să plece singură la repornire.
     */
    private const PAUZA_MODUL_OPRIT = 3600;

    /** Licența site-ului nu mai are pluginul „Legătura cu ERP-ul”. */
    private const MESAJ_PLUGIN_OPRIT = 'Legătura cu ERP-ul nu este inclusă în abonament; comanda rămâne doar pe site.';

    /** Pluginul „Legătura cu ERP-ul” se oprește pe acest site. */
    private const MESAJ_PLUGIN_SE_OPRESTE = 'Legătura cu ERP-ul se oprește pe acest site: comenzile noi nu mai pleacă în ERP, '
        . 'cele trimise deja se lucrează normal. Comanda rămâne aici și pleacă singură dacă legătura e pornită din nou.';

    /**
     * Trimite comanda dacă e cazul.
     *
     * @param bool $force Ignoră fereastra de retry (folosit de butonul manual).
     * @return array{ok: bool, message: string, tinuta?: bool, dupa_facturare?: bool}
     */
    public static function push(PDO $db, int $orderId, bool $force = false): array
    {
        if ($orderId <= 0) {
            return ['ok' => false, 'message' => 'Comandă inexistentă.'];
        }

        self::ensureSchema($db);

        try {
            $settings = Settings::all($db);
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'Nu am putut citi setările.'];
        }

        if ((string) ($settings['erp_enabled'] ?? '0') !== '1') {
            return ['ok' => false, 'message' => 'Integrarea cu ERP-ul este dezactivată.'];
        }
        // Pluginul „Legătura cu ERP-ul” lipsește din licență: comanda rămâne pe
        // site, neatinsă (fără marcaj), ca la integrarea dezactivată din setări.
        if (!Plugins::vizibil('erp')) {
            return ['ok' => false, 'message' => self::MESAJ_PLUGIN_OPRIT];
        }

        $order = self::loadOrder($db, $orderId);
        if ($order === null) {
            return ['ok' => false, 'message' => 'Comanda nu a fost găsită.'];
        }

        if ((string) ($order['erp_status'] ?? '') === self::STATUS_SENT && !$force) {
            return ['ok' => true, 'message' => 'Comanda era deja trimisă în ERP.'];
        }

        // Pluginul „se oprește”: comenzile trimise deja se lucrează mai departe
        // (modificări, anulări, retururi, AWB), la fel cele plasate înainte de
        // oprire (plătite sau confirmate abia acum); doar comenzile plasate după
        // oprire nu mai pleacă. Comanda stă aici „în așteptare” și pleacă singură
        // dacă pluginul e pornit din nou; nu consumă din încercări.
        if (!Plugins::permiteInceput('erp') && !self::aAjunsInErp($order) && self::plasataDupaOprireaErp($order)) {
            self::mark($db, $orderId, self::STATUS_PENDING, [
                'error' => self::MESAJ_PLUGIN_SE_OPRESTE,
                'retry_in' => self::PAUZA_MODUL_OPRIT,
            ]);
            return ['ok' => false, 'message' => self::MESAJ_PLUGIN_SE_OPRESTE, 'tinuta' => true];
        }

        $blocker = self::blockingReason($order);
        if ($blocker !== null) {
            // „În așteptare” e doar pentru comenzile care n-au plecat. Pe una
            // trimisă, sau cu anularea ori returul pe drum, marcajul ar șterge
            // ce mai are sincronizarea de făcut: 🔄 apăsat pe o comandă anulată
            // transforma „anulare în curs” în „în așteptare”, iar anularea nu
            // mai ajungea niciodată în ERP.
            $erpStatus = strtolower(trim((string) ($order['erp_status'] ?? '')));
            if (in_array($erpStatus, ['', self::STATUS_PENDING, self::STATUS_FAILED, self::STATUS_SKIPPED], true)) {
                self::mark($db, $orderId, self::STATUS_PENDING, ['error' => $blocker]);
            }
            return ['ok' => false, 'message' => $blocker];
        }

        if (!$force && !self::isDue($order)) {
            return ['ok' => false, 'message' => 'Reîncercarea e programată mai târziu.'];
        }

        $client = ErpClient::fromSettings($settings);
        if ($client === null) {
            $message = 'Adresa ERP-ului sau cheia de integrare lipsesc din Setări → ERP ANDAXI.';
            self::mark($db, $orderId, self::STATUS_FAILED, ['error' => $message, 'attempt' => true]);
            return ['ok' => false, 'message' => $message];
        }

        try {
            $payload = self::buildPayload($db, $order);
            $response = $client->pushOrder($payload);
        } catch (ErpModulOpritException $exception) {
            // ERP-ul nu mai primește comenzi noi de pe site: modulul „Magazin
            // online” e oprit sau se oprește. Nu e o pană de reîncercat des și
            // nici una care să ardă din cele 12 încercări — comanda stă aici,
            // „în așteptare”, și se mai întreabă o dată pe oră. La repornire,
            // cron-ul o scoate din pauză (ErpModul::noteaza). O comandă ajunsă
            // deja acolo își primește refuzul la modificare, nu la intrare.
            ErpModul::noteaza($db, $exception->stare);
            $message = ErpModul::mesaj($exception->stare, self::aAjunsInErp($order));
            self::mark($db, $orderId, self::STATUS_PENDING, [
                'error' => $message,
                'retry_in' => self::PAUZA_MODUL_OPRIT,
            ]);
            return ['ok' => false, 'message' => $message, 'tinuta' => true];
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
            self::mark($db, $orderId, self::STATUS_FAILED, ['error' => $message, 'attempt' => true]);
            return ['ok' => false, 'message' => $message];
        }

        $probleme = [];
        foreach ((array) ($response['probleme'] ?? []) as $problema) {
            $text = trim((string) $problema);
            if ($text !== '') {
                $probleme[] = $text;
            }
        }

        // Modificarea unei comenzi facturate/anulate în ERP e refuzată acolo;
        // reținem motivul ca problemă vizibilă, nu ca eroare de reîncercat
        // (un retry ar primi exact același refuz).
        $motivRespins = trim((string) ($response['motivRespins'] ?? ''));
        // Comanda e vie aici, dar în ERP e anulată: fie readusă în lucru pe
        // site după ce anularea ajunsese acolo, fie anulată în ERP chiar acum,
        // cu vestea încă pe drum. ERP-ul n-o reînvie singur, iar când datele
        // n-au apucat să se schimbe nici nu spune că a refuzat ceva: comanda
        // trecea drept „trimisă”.
        if ((string) ($response['status'] ?? '') === 'anulata') {
            $motivRespins = 'Comanda e anulată în ERP, deși aici e în lucru. '
                . 'Dacă a fost anulată acolo intenționat, anularea ajunge și aici la următoarea sincronizare. '
                . 'Dacă ai readus-o tu în lucru pe site, restaureaz-o în ERP (Comenzi site → comanda → „Restaurează comanda”; '
                . 'merge doar cât modulul „Magazin online” e pornit), apoi retrimite-o de aici cu 🔄.';
        }
        if ($motivRespins !== '') {
            $probleme[] = $motivRespins;
        }

        // Aprobarea venită cât comanda era închisă aici e înghițită: comanda nu
        // trece în procesare și nu primește AWB (AdminController::applyErpApproval).
        // Readusă în lucru înainte ca anularea să plece, comanda se retrimite și
        // primește „aprobata”, fără nicio problemă — iar ERP-ul nu mai trimite
        // aprobarea a doua oară. Nota de pe comandă se ștergea la „trimisă”, deci
        // nu mai rămânea nimic care să spună că lipsește AWB-ul.
        // Ridicarea de la sediu n-are AWB niciodată: acolo lipsa lui nu spune nimic (o comandă facturată și ridicată, corectată
        // apoi din admin, primea nota la fiecare trimitere).
        $facturaErp = trim((string) ($order['erp_factura_numar'] ?? ''));
        if ((string) ($response['status'] ?? '') === 'aprobata'
            && $facturaErp !== ''
            && trim((string) ($order['fan_awb'] ?? '')) === ''
            && !RidicarePersonala::esteComanda($order)
        ) {
            $probleme[] = 'Comanda e aprobată în ERP (factura ' . $facturaErp . '), dar aici n-are încă AWB. '
                . 'Dacă aprobarea a sosit cât comanda era închisă pe site, n-a trecut-o în procesare și n-a generat AWB-ul: '
                . 'fă-le din comandă.';
        }

        self::mark($db, $orderId, self::STATUS_SENT, [
            'attempt' => true,
            'erp_order_id' => (string) ($response['comandaId'] ?? ''),
            'problems' => $probleme,
        ]);

        self::noteazaClientAgresiv($db, $orderId, $response);

        // ERP-ul a primit o comandă nouă: modulul „Magazin online” e deschis.
        // Bannerul nu mai așteaptă ping-ul cron-ului, iar comenzile ținute
        // pleacă la rularea următoare.
        $stareModul = ErpModul::stare($settings);
        if (!(bool) ($response['duplicat'] ?? false) && $stareModul !== '' && $stareModul !== ErpModul::PORNIT) {
            ErpModul::noteaza($db, ErpModul::PORNIT);
        }

        if ($motivRespins !== '') {
            return ['ok' => false, 'message' => $motivRespins];
        }

        $duplicat = (bool) ($response['duplicat'] ?? false);
        $actualizat = (bool) ($response['actualizat'] ?? false);
        // Comanda era deja facturată în ERP (decembrie 2026): ERP-ul și-a pus la zi comanda din „Comenzi site” (produse,
        // reducere, transport, total), dar factura lui NU se schimbă singură. Omul care a corectat comanda aici trebuie să
        // afle chiar acum că factura se corectează separat, din Facturare. Un ERP mai vechi refuză în locul ăsta
        // (`motivRespins`, mai sus), ca înainte.
        if ($actualizat && (bool) ($response['actualizatDupaFacturare'] ?? false)) {
            $nrFactura = trim((string) ($response['facturaNumar'] ?? ''));
            if ($nrFactura === '') {
                $nrFactura = $facturaErp;
            }
            return [
                'ok' => true,
                'dupa_facturare' => true,
                'message' => 'Comanda din ERP a fost actualizată. Factura' . ($nrFactura !== '' ? ' ' . $nrFactura : '')
                    . ' din ERP NU se schimbă singură: corecteaz-o din Facturare.',
            ];
        }
        return [
            'ok' => true,
            'message' => $actualizat
                ? 'Modificarea comenzii a fost propagată în ERP.'
                : ($duplicat
                    ? 'Comanda exista deja în ERP; am actualizat referința.'
                    : 'Comanda a fost trimisă în ERP.'),
        ];
    }

    /**
     * „Client agresiv” din răspunsul ERP-ului la trimiterea comenzii.
     *
     * Răspunsul n-are versiune, deci valoarea lui intră doar cât comanda n-a
     * primit încă niciun eveniment `client_agresiv` (versiunea e NULL): după
     * aceea decid evenimentele, care vin cu versiune și ajung oricum la fiecare
     * schimbare din ERP. Un ERP mai vechi nu trimite câmpul — atunci nu știm
     * nimic și lăsăm ce era, nu scriem „nu”.
     *
     * @param array<mixed> $response
     */
    private static function noteazaClientAgresiv(PDO $db, int $orderId, array $response): void
    {
        if (!array_key_exists('clientAgresiv', $response)) {
            return;
        }
        $valoare = filter_var($response['clientAgresiv'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($valoare === null) {
            return;
        }
        try {
            $db->prepare(
                'UPDATE orders SET erp_client_agresiv = :v
                 WHERE id = :id AND erp_client_agresiv_versiune IS NULL'
            )->execute(['v' => $valoare ? 1 : 0, 'id' => $orderId]);
        } catch (Throwable) {
            // Coloana lipsește (ALTER refuzat): comanda a plecat oricum, doar
            // culoarea din admin nu se vede.
        }
    }

    /**
     * Pragul trimiterii automate în ERP (planul Etapei 1, WP-12 E1; G-M8): setarea `erp_trimite_din`.
     *
     *  - `fara`: cheia există și e goală: fără prag, ca până acum (înghețarea Bioscem, un site legat
     *    de mult de ERP);
     *  - `data`: o dată (`Y-m-d H:i:s`, scrisă de pasul de activare al pluginului `erp` când pornește pe
     *    un site care nu l-a avut): istoricul pe care ERP-ul nu l-a văzut niciodată (comenzile plasate
     *    înainte, netrimise și neîncercate de atunci; filtruPrag) nu se trimite automat; una anume se poate
     *    trimite din admin (🔄 în Comenzi). O comandă de dinainte care a ajuns în ERP, sau a cărei trimitere
     *    a pornit de la prag (🔄, plata, o modificare din admin), e în fluxul obișnuit: o trimitere eșuată a
     *    ei se reîncearcă automat, ca la oricare alta;
     *  - `lipsa`: cheia lipsește cu totul: pasul de activare n-a rulat încă (baza nu e la zi cu migrările,
     *    `docs/MIGRARI.md`, „Pașii de activare”), deci pragul nu se știe și istoricul nu pleacă încă;
     *  - `gresit`: altă valoare (scrisă de mână): ca `lipsa`, până se corectează.
     *
     * Setarea nu e în `Settings::DEFAULTS`: lipsa ei are un înțeles al ei (pasul de activare o scrie doar
     * dacă lipsește), pe care o valoare implicită l-ar șterge; se citește deci rândul însuși.
     *
     * @return array{stare: 'fara'|'data'|'lipsa'|'gresit', din: ?string}
     */
    public static function pragTrimitere(PDO $db): array
    {
        try {
            $stmt = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
            $stmt->execute(['k' => 'erp_trimite_din']);
            $valoare = $stmt->fetchColumn();
        } catch (Throwable) {
            return ['stare' => 'lipsa', 'din' => null];
        }
        if ($valoare === false || $valoare === null) {
            return ['stare' => 'lipsa', 'din' => null];
        }
        $valoare = trim((string) $valoare);
        if ($valoare === '') {
            return ['stare' => 'fara', 'din' => null];
        }
        $data = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $valoare);
        if ($data === false || $data->format('Y-m-d H:i:s') !== $valoare) {
            return ['stare' => 'gresit', 'din' => null];
        }
        return ['stare' => 'data', 'din' => $valoare];
    }

    /**
     * Condiția pragului pentru o interogare pe `orders` (WP-12 E1): același filtru în `retryPending`, în
     * numărătorile din Setări → ERP ANDAXI și în contorul `erp` al `LucruriInCurs` (WP-27, Etapa 2), ca
     * cifrele să spună exact ce va pleca. Fără prag: nimic; cu pragul încă nescris sau greșit: nicio comandă;
     * cu o dată: comenzile plasate de atunci și cele de dinainte care sunt deja în fluxul ERP-ului: ERP-ul le are
     * (referința lui sau ora trimiterii), trimiterea lor a fost încercată de la prag ori le ține modulul „Magazin
     * online” oprit în ERP.
     * Pragul ține deoparte doar istoricul pe care ERP-ul nu l-a văzut niciodată: o comandă de dinainte trimisă
     * de mână (🔄) sau la un eveniment al ei (plata, confirmarea OP, o modificare din admin) și căreia i-a eșuat
     * apoi o trimitere se reîncearcă automat, cum îi promite mesajul din fereastra comenzii („se reîncearcă
     * automat”), iar ERP-ul nu rămâne cu o adresă sau o plată veche.
     *
     * @param array{stare: string, din: ?string} $prag din pragTrimitere()
     * @param string $tabel aliasul tabelului `orders` din interogare (gol: fără alias)
     * @return array{0: string, 1: array<string, string>} fragmentul SQL (începe cu „ AND ”) și parametrii lui
     */
    public static function filtruPrag(array $prag, string $tabel = ''): array
    {
        $c = $tabel !== '' ? $tabel . '.' : '';
        return match ($prag['stare'] ?? 'lipsa') {
            'fara' => ['', []],
            'data' => [
                ' AND (' . $c . 'created_at >= :erp_trimite_din'
                    // ERP-ul o are: referința lui (scrisă la prima trimitere reușită, nu se mai șterge) sau ora trimiterii.
                    . " OR COALESCE(" . $c . "erp_order_id, '') <> '' OR " . $c . 'erp_synced_at IS NOT NULL'
                    // Trimiterea ei a fost încercată de la prag (o eroare a ERP-ului, adresa sau cheia lipsă).
                    . ' OR ' . $c . 'erp_last_attempt_at >= :erp_trimite_din_incercare'
                    // Ținută de modulul „Magazin online” oprit în ERP: pleacă singură la repornire (ErpModul::mesaj).
                    . ' OR (' . $c . "erp_status = 'pending' AND " . $c . 'erp_last_error LIKE :erp_tinuta_de_modul))',
                [
                    'erp_trimite_din' => (string) $prag['din'],
                    'erp_trimite_din_incercare' => (string) $prag['din'],
                    'erp_tinuta_de_modul' => ErpModul::PREFIX . '%',
                ],
            ],
            default => [' AND 1 = 0', []],
        };
    }

    /**
     * Comenzile pe care pragul trimiterii le ține deoparte (WP-12 E1), dintre cele date: doar cu un prag dat, cele
     * „în așteptare” sau „eșuate” pe care filtruPrag nu le lasă să plece (de dinainte, nevăzute niciodată de ERP).
     * Admin → Comenzi le arată cu „ERP: înainte de legare”; una se poate trimite de mână (🔄). Regula e chiar
     * filtrul cronului, deci eticheta spune exact ce nu pleacă automat.
     *
     * @param array{stare: string, din: ?string} $prag din pragTrimitere()
     * @param list<int> $ids
     * @return array<int, true> id => true
     */
    public static function comenziTinuteDePrag(PDO $db, array $prag, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if (($prag['stare'] ?? '') !== 'data' || $ids === []) {
            return [];
        }
        [$sqlPrag, $parametriPrag] = self::filtruPrag($prag);
        $tinute = [];
        try {
            // COALESCE: o condiție necunoscută (NULL) a filtrului înseamnă „nu pleacă”, ca în retryPending.
            $stmt = $db->prepare(
                'SELECT id FROM orders WHERE id IN (' . implode(', ', $ids) . ") AND erp_status IN ('pending', 'failed')
                   AND COALESCE((1 = 1" . $sqlPrag . '), 0) = 0'
            );
            $stmt->execute($parametriPrag);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $tinute[(int) $id] = true;
            }
        } catch (Throwable) {
            // Eticheta e informativă; lista comenzilor se afișează oricum.
        }
        return $tinute;
    }

    /**
     * Reîncearcă comenzile eșuate al căror termen a venit. Rulează din cron.
     *
     * `tinute` sunt comenzile refuzate fiindcă modulul „Magazin online” e
     * oprit în ERP: nu sunt eșecuri, așteaptă repornirea. Pragul trimiterii
     * (`erp_trimite_din`, pragTrimitere, filtruPrag): istoricul de dinainte pe care
     * ERP-ul nu l-a văzut niciodată nu pleacă automat; fără prag scris încă,
     * nicio comandă (`prag` spune care e cazul).
     *
     * @return array{incercate: int, reusite: int, esuate: int, tinute: int, prag: string, prag_din: ?string}
     */
    public static function retryPending(PDO $db, int $limit = 25): array
    {
        self::ensureSchema($db);
        // Coloana de precomandă lipsește pe o bază care n-a mai fost atinsă;
        // fără ea, interogarea de mai jos ar cădea și cronul n-ar mai trimite
        // nimic — nici comenzile obișnuite.
        Precomanda::ensureSchema($db);

        $prag = self::pragTrimitere($db);
        [$sqlPrag, $parametriPrag] = self::filtruPrag($prag);
        $stmt = $db->prepare(
            "SELECT id FROM orders
             WHERE deleted_at IS NULL
               AND erp_status IN ('pending', 'failed')
               -- Precomenzile așteaptă butonul, nu cronul de reîncercare.
               AND (preorder_status IS NULL OR preorder_status <> 'asteptare')
               AND erp_attempts < :max_attempts
               AND (erp_next_retry_at IS NULL OR erp_next_retry_at <= NOW())
               AND status NOT IN ('cancelled', 'refunded', 'failed', 'returned')
               AND (payment_method NOT IN (" . PaymentMethods::cardSql() . ") OR payment_status = 'paid')"
               . $sqlPrag . "
             ORDER BY id ASC
             LIMIT " . max(1, min(200, $limit))
        );
        $stmt->execute(['max_attempts' => self::MAX_ATTEMPTS] + $parametriPrag);

        $rezultat = ['incercate' => 0, 'reusite' => 0, 'esuate' => 0, 'tinute' => 0, 'prag' => $prag['stare'], 'prag_din' => $prag['din']];
        foreach (($stmt->fetchAll() ?: []) as $row) {
            $rezultat['incercate']++;
            $push = self::push($db, (int) $row['id']);
            $rezultat[$push['ok'] ? 'reusite' : (($push['tinuta'] ?? false) === true ? 'tinute' : 'esuate')]++;
        }
        return $rezultat;
    }

    /** Marchează o comandă ca netrimisă (anulare, plată eșuată). */
    public static function skip(PDO $db, int $orderId, string $motiv = ''): void
    {
        self::ensureSchema($db);
        self::mark($db, $orderId, self::STATUS_SKIPPED, ['error' => $motiv]);
    }

    /**
     * Comanda nu mai are ce căuta în ERP (anulată, eșuată, rambursată).
     * O marcăm netrimisă doar dacă chiar nu a plecat încă — dacă ERP-ul o are
     * deja, referința rămâne, iar anularea se face acolo.
     */
    public static function skipDacaNetrimisa(PDO $db, int $orderId, string $motiv = ''): void
    {
        if ($orderId <= 0) {
            return;
        }
        try {
            self::ensureSchema($db);
            $stmt = $db->prepare('SELECT erp_status FROM orders WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $orderId]);
            $status = strtolower(trim((string) ($stmt->fetchColumn() ?: self::STATUS_PENDING)));
            if ($status === self::STATUS_SENT || $status === self::STATUS_SKIPPED) {
                return;
            }
            self::skip($db, $orderId, $motiv);
        } catch (Throwable) {
            // Marcajul e informativ; o eroare aici nu trebuie să oprească anularea.
        }
    }

    /**
     * Anularea comenzii, dusă până la capăt în ERP.
     *
     * Dacă în ERP comanda n-a ajuns încă, doar o scoatem din coada de
     * trimitere (comportamentul vechi). Dacă a ajuns, cerem ERP-ului să o
     * anuleze, ca să dispară din lista „Comenzi site". Când ERP-ul nu
     * răspunde, comanda rămâne pe `cancel_pending` și cron-ul reia anularea.
     *
     * @return array{ok: bool, message: string}
     */
    public static function anuleaza(PDO $db, int $orderId, string $motiv = ''): array
    {
        if ($orderId <= 0) {
            return ['ok' => false, 'message' => 'Comandă inexistentă.'];
        }

        try {
            self::ensureSchema($db);
            $stmt = $db->prepare(
                'SELECT id, order_number, erp_status, erp_order_id FROM orders WHERE id = :id LIMIT 1'
            );
            $stmt->execute(['id' => $orderId]);
            $order = $stmt->fetch();
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        if (!is_array($order)) {
            return ['ok' => false, 'message' => 'Comanda nu a fost găsită.'];
        }

        $status = strtolower(trim((string) ($order['erp_status'] ?? '')));
        if ($status === self::STATUS_CANCELLED) {
            return ['ok' => true, 'message' => 'Comanda era deja anulată în ERP.'];
        }
        if (!self::aAjunsInErp($order)) {
            // N-a plecat niciodată: nu are ce anula acolo.
            self::skipDacaNetrimisa($db, $orderId, $motiv);
            return ['ok' => true, 'message' => 'Comanda nu ajunsese în ERP; am oprit trimiterea.'];
        }

        return self::trimiteAnularea($db, $orderId, (string) ($order['order_number'] ?? ''), $motiv);
    }

    /**
     * Marfa s-a întors de la client: marchează returul în ERP.
     *
     * Merge pe același drum ca anularea — aceleași stări, aceeași idempotență
     * — dar cheamă poarta de retur a ERP-ului, ca acolo comanda să fie numărată
     * ca retur la clientul respectiv. Clientul nu primește niciun email: nici
     * de aici, nici din ERP.
     *
     * @return array{ok: bool, message: string}
     */
    public static function marcheazaRetur(PDO $db, int $orderId, string $motiv = ''): array
    {
        if ($orderId <= 0) {
            return ['ok' => false, 'message' => 'Comandă inexistentă.'];
        }

        try {
            self::ensureSchema($db);
            $stmt = $db->prepare(
                'SELECT id, order_number, erp_status, erp_order_id FROM orders WHERE id = :id LIMIT 1'
            );
            $stmt->execute(['id' => $orderId]);
            $order = $stmt->fetch();
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        if (!is_array($order)) {
            return ['ok' => false, 'message' => 'Comanda nu a fost găsită.'];
        }

        // Comanda închisă deja în ERP trebuie totuși marcată ca retur acolo.
        // Se opreau aici două cazuri reale: comenzile anulate întâi din ERP și
        // apoi marcate retur în magazin, și cele marcate retur înainte ca
        // ERP-ul să știe de retururi. În amândouă, comanda rămânea anulată în
        // ERP dar fără marcaj de retur, deci nenumărată la clientul respectiv.
        // Ruta de retur din ERP e idempotentă: pe o comandă deja marcată nu
        // face nimic.
        if (!self::aAjunsInErp($order)) {
            // N-a ajuns niciodată în ERP: nu are ce marca acolo. O scoatem din
            // coada de trimitere, ca la anulare.
            self::skipDacaNetrimisa($db, $orderId, $motiv);
            return ['ok' => true, 'message' => 'Comanda nu ajunsese în ERP; am oprit trimiterea.'];
        }

        return self::trimiteReturul($db, $orderId, (string) ($order['order_number'] ?? ''), $motiv);
    }

    /**
     * Cererea propriu-zisă de retur către ERP, cu marcarea rezultatului.
     *
     * Când nu ajunge, returul așteaptă pe starea lui, nu pe „anulare în curs”.
     * Reluat ca anulare, pleca pe ruta greșită: în ERP comanda se închidea
     * fără marcajul de retur, deci nenumărată la client, iar vestea „anulată”
     * întoarsă spre site rescria aici statusul „Returnată” și îi trimitea
     * clientului emailul de anulare.
     *
     * @return array{ok: bool, message: string}
     */
    private static function trimiteReturul(PDO $db, int $orderId, string $numarSite, string $motiv): array
    {
        $numar = trim($numarSite);
        if ($numar === '') {
            return ['ok' => false, 'message' => 'Comanda nu are număr; nu o pot marca în ERP.'];
        }

        $client = ErpClient::fromDb($db);
        if ($client === null) {
            $message = 'Integrarea cu ERP-ul e oprită sau neconfigurată; returul nu a fost trimis.';
            self::mark($db, $orderId, self::STATUS_RETUR_PENDING, ['error' => $message]);
            return ['ok' => false, 'message' => $message];
        }

        try {
            $raspuns = $client->returnOrder($numar, $motiv);
        } catch (Throwable $exception) {
            $message = 'Returul nu a ajuns în ERP: ' . $exception->getMessage();
            self::mark($db, $orderId, self::STATUS_RETUR_PENDING, ['error' => $message]);
            return ['ok' => false, 'message' => $message];
        }

        $avertisment = (string) ($raspuns['avertisment'] ?? '');
        $nota = $avertisment !== ''
            ? 'Retur marcat în ERP, dar factura de acolo trebuie verificată: ' . $avertisment
            : (trim($motiv) !== '' ? $motiv : 'Comandă returnată; marcată și în ERP.');

        self::mark($db, $orderId, self::STATUS_CANCELLED, ['error' => $nota]);

        return ['ok' => true, 'message' => $nota];
    }

    /**
     * Reia anulările și retururile care n-au ajuns în ERP (ERP oprit în
     * momentul lor). Rulează din cron, imediat după `retryPending()`.
     *
     * Fiecare pleacă pe ruta ei: returul pe cea de retur, ca în ERP comanda să
     * se numere la retururile clientului. Comenzile „Returnată” rămase pe
     * „anulare în curs” de dinaintea stării de retur iau tot ruta de retur.
     *
     * @return array{incercate: int, reusite: int, esuate: int}
     */
    public static function retryCancels(PDO $db, int $limit = 25): array
    {
        self::ensureSchema($db);

        $stmt = $db->prepare(
            "SELECT id, order_number, status, erp_status FROM orders
             WHERE erp_status IN (:anulare, :retur)
             ORDER BY id ASC
             LIMIT " . max(1, min(200, $limit))
        );
        $stmt->execute([
            'anulare' => self::STATUS_CANCEL_PENDING,
            'retur' => self::STATUS_RETUR_PENDING,
        ]);

        $rezultat = ['incercate' => 0, 'reusite' => 0, 'esuate' => 0];
        foreach (($stmt->fetchAll() ?: []) as $row) {
            $rezultat['incercate']++;
            $esteRetur = (string) ($row['erp_status'] ?? '') === self::STATUS_RETUR_PENDING
                || (string) ($row['status'] ?? '') === 'returned';
            $trimis = $esteRetur
                ? self::trimiteReturul($db, (int) $row['id'], (string) ($row['order_number'] ?? ''), 'Comandă returnată pe site.')
                : self::trimiteAnularea($db, (int) $row['id'], (string) ($row['order_number'] ?? ''), 'Comandă anulată pe site.');
            $rezultat[$trimis['ok'] ? 'reusite' : 'esuate']++;
        }
        return $rezultat;
    }

    /**
     * Comanda a fost readusă în lucru pe site: anularea sau returul care
     * așteptau să plece spre ERP nu mai au de ce să plece. Altfel cron-ul ar
     * fi anulat în ERP, la prima rulare, tocmai comanda readusă — chiar și
     * peste zile, dacă integrarea era oprită în acel moment.
     *
     * Comanda trece înapoi pe „trimisă”: anularea n-a ajuns, deci de regulă
     * ERP-ul o are tot vie. Retrimiterea care urmează îi duce modificările, iar
     * dacă totuși ERP-ul apucase s-o anuleze, `push` o spune pe comandă.
     */
    public static function renuntaLaAnulare(PDO $db, int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }
        try {
            self::ensureSchema($db);
            $db->prepare(
                'UPDATE orders SET erp_status = :trimisa
                  WHERE id = :id AND erp_status IN (:anulare, :retur)'
            )->execute([
                'trimisa' => self::STATUS_SENT,
                'id' => $orderId,
                'anulare' => self::STATUS_CANCEL_PENDING,
                'retur' => self::STATUS_RETUR_PENDING,
            ]);
        } catch (Throwable) {
            // Marcajul e auxiliar; retrimiterea de după îl rescrie oricum.
        }
    }

    /** Cererea propriu-zisă de anulare către ERP, cu marcarea rezultatului. */
    private static function trimiteAnularea(PDO $db, int $orderId, string $numarSite, string $motiv): array
    {
        $numar = trim($numarSite);
        if ($numar === '') {
            return ['ok' => false, 'message' => 'Comanda nu are număr; nu o pot anula în ERP.'];
        }

        $client = ErpClient::fromDb($db);
        if ($client === null) {
            $message = 'Integrarea cu ERP-ul e oprită sau neconfigurată; anularea nu a fost trimisă.';
            self::mark($db, $orderId, self::STATUS_CANCEL_PENDING, ['error' => $message]);
            return ['ok' => false, 'message' => $message];
        }

        try {
            $raspuns = $client->cancelOrder($numar, $motiv);
        } catch (Throwable $exception) {
            $message = 'Anularea nu a ajuns în ERP: ' . $exception->getMessage();
            self::mark($db, $orderId, self::STATUS_CANCEL_PENDING, ['error' => $message]);
            return ['ok' => false, 'message' => $message];
        }

        // Comanda e anulată în ERP; dacă factura de acolo a rămas de verificat,
        // ERP-ul ne spune de ce, iar noi păstrăm motivul pe comandă.
        $avertisment = (string) ($raspuns['avertisment'] ?? '');
        $nota = $avertisment !== ''
            ? 'Anulată în ERP, dar factura de acolo trebuie verificată: ' . $avertisment
            : (trim($motiv) !== '' ? $motiv : 'Comandă anulată pe site și în ERP.');

        self::mark($db, $orderId, self::STATUS_CANCELLED, ['error' => $nota]);
        return [
            'ok' => true,
            'message' => $avertisment !== '' ? $nota : 'Comanda a fost anulată și în ERP.',
        ];
    }

    // ───────────────────────────────────────────────────────────
    // Payload
    // ───────────────────────────────────────────────────────────

    /** Construiește corpul cererii de ingestie din comanda de pe site. */
    public static function buildPayload(PDO $db, array $order): array
    {
        $orderId = (int) $order['id'];
        $sameAsBilling = ((int) ($order['shipping_same_as_billing'] ?? 1)) === 1;

        $livrareNume = $sameAsBilling
            ? trim((string) $order['billing_first_name'] . ' ' . (string) $order['billing_last_name'])
            : trim((string) ($order['shipping_first_name'] ?? '') . ' ' . (string) ($order['shipping_last_name'] ?? ''));

        // Bloc, scară, apartament, etaj intră în adresă: ERP-ul o folosește și
        // pe factură, iar fără bucata a doua clientul de la bloc rămâne cu o
        // adresă la care nu se poate livra.
        $cuBloc = static function (string $strada, string $bloc): string {
            $strada = trim($strada);
            $bloc = trim($bloc);
            if ($bloc === '') {
                return $strada;
            }
            return $strada === '' ? $bloc : $strada . ', ' . $bloc;
        };
        $adresa = $sameAsBilling
            ? $cuBloc((string) ($order['billing_address_line1'] ?? ''), (string) ($order['billing_address_line2'] ?? ''))
            : $cuBloc((string) ($order['shipping_address_line1'] ?? ''), (string) ($order['shipping_address_line2'] ?? ''));

        $esteFirma = ((int) ($order['billing_is_company'] ?? 0)) === 1;
        $metoda = strtolower((string) ($order['payment_method'] ?? 'cod'));

        // Conturile create doar cu email + parolă au numele generic „Client Nou".
        // Trimis așa în ERP, partenerul apărea acolo tot „Client Nou". Pentru
        // persoanele fizice fără nume real folosim adresa de email — singurul
        // identificator pe care îl avem.
        $clientNume = CustomerDisplay::nume(
            (string) ($order['billing_first_name'] ?? ''),
            (string) ($order['billing_last_name'] ?? ''),
            (string) ($order['billing_email'] ?? ''),
        );

        $payload = [
            'numarSite' => (string) $order['order_number'],
            'dataComanda' => self::iso((string) ($order['created_at'] ?? '')),

            'clientNume' => $clientNume,
            'clientEmail' => (string) ($order['billing_email'] ?? ''),
            'clientTelefon' => (string) ($order['billing_phone'] ?? ''),
            'esteFirma' => $esteFirma,
            'firmaDenumire' => $esteFirma ? (string) ($order['billing_company_name'] ?? '') : '',
            'firmaCui' => $esteFirma ? (string) ($order['billing_company_tax_id'] ?? '') : '',
            'firmaRegCom' => $esteFirma ? (string) ($order['billing_company_registration_no'] ?? '') : '',

            // Adresa fiscală a clientului (sediul social), separată de cea de
            // livrare. Pe factură trebuie asta, nu locul unde ajunge coletul.
            'facturareAdresa' => $cuBloc(
                (string) ($order['billing_address_line1'] ?? ''),
                (string) ($order['billing_address_line2'] ?? ''),
            ),
            'facturareOras' => (string) ($order['billing_city'] ?? ''),
            'facturareJudet' => (string) ($order['billing_county'] ?? ''),
            'facturareCodPostal' => (string) ($order['billing_postcode'] ?? ''),

            'livrareNume' => $livrareNume,
            'livrareAdresa' => $adresa,
            'livrareOras' => (string) ($sameAsBilling ? ($order['billing_city'] ?? '') : ($order['shipping_city'] ?? '')),
            'livrareJudet' => (string) ($sameAsBilling ? ($order['billing_county'] ?? '') : ($order['shipping_county'] ?? '')),
            'livrareCodPostal' => (string) ($sameAsBilling ? ($order['billing_postcode'] ?? '') : ($order['shipping_postcode'] ?? '')),
            'livrareTara' => 'RO',

            'transport' => round((float) ($order['shipping_cost'] ?? 0), 2),
            'cuponCod' => (string) ($order['coupon_code'] ?? ''),
            'discountCupon' => round((float) ($order['discount_total'] ?? 0), 2),
            // Reducere negociată după plasarea comenzii; pe factură apare
            // ca linie distinctă, separat de cupon și de puncte.
            'discountManual' => round((float) ($order['manual_discount'] ?? 0), 2),
            'motivDiscountManual' => trim((string) ($order['manual_discount_reason'] ?? '')) ?: null,
            'puncteFolosite' => (float) ($order['loyalty_points_used'] ?? 0),
            'discountPuncte' => round((float) ($order['loyalty_points_discount'] ?? 0), 2),
            'total' => round((float) ($order['total'] ?? 0), 2),

            'metodaPlata' => $metoda === 'cod'
                ? 'ramburs'
                : ($metoda === 'bank_transfer' ? 'op' : 'card'),
            'platit' => strtolower((string) ($order['payment_status'] ?? '')) === 'paid',
            // Cât s-a încasat efectiv. Dacă operatorul a adăugat produse după
            // plată, e mai mic decât totalul, iar diferența rămâne de încasat.
            'sumaIncasata' => self::sumaIncasata($order),
            'observatii' => (string) ($order['notes'] ?? ''),
            // Nota internă merge în câmpul intern al comenzii din ERP, iar de
            // acolo pe factură. Rămâne între noi, nu ajunge la client.
            'observatiiInterne' => self::notaPentruErp($order),

            'linii' => self::buildLines($db, $orderId),
        ];

        // Regula după care site-ul socotește coletele AWB-ului. ERP-ul arată pe
        // comandă același număr, din liniile lui, și îl lasă schimbat înainte de
        // aprobare: greutatea nu știe că 10 produse ușoare au plecat în două
        // cutii. E a livrării FAN: fără pluginul ei pe site nu se face niciun
        // AWB, deci cheia lipsește (ERP-ul o tratează ca la un magazin vechi).
        if (Plugins::vizibil('livrare_fan')) {
            $payload['coleteCalcul'] = self::coleteCalcul(Settings::all($db));
        }

        // Ridicare personală de la sediu (portul 807058e; ERP-ul o știe din ANDAXI-ERP 2fd1c0e): marfa nu pleacă
        // nicăieri, deci „livrarea” e chiar sediul (ERP-ul alege după ea depozitul). Factura rămâne pe adresa de
        // facturare, ca la orice comandă. Cheile pleacă doar pe comenzile cu ridicare: o comandă obișnuită, retrimisă
        // după actualizare, ajunge în ERP octet cu octet ca înainte (acolo o retrimitere identică nu rescrie nimic).
        if (RidicarePersonala::esteComanda($order)) {
            $setariRidicare = Settings::all($db);
            $adresaRidicare = mb_substr(RidicarePersonala::adresaComenzii($order, $setariRidicare), 0, 255);
            $sediu = RidicarePersonala::localitateSediu($setariRidicare);
            $payload['ridicarePersonala'] = true;
            $payload['ridicareAdresa'] = $adresaRidicare;
            $payload['livrareAdresa'] = $adresaRidicare;
            // Județul și localitatea sediului: ale expeditorului FAN (codul vechi le avea scrise în cod); fără
            // ele, rămân cele de facturare de mai sus.
            // Localitatea: cea din adresa de ridicare („…, București”), ca în codul vechi; altfel a expeditorului.
            $localitate = RidicarePersonala::localitateComenzii($order, $setariRidicare);
            if ($sediu['judet'] !== '' && $localitate !== '') {
                $payload['livrareOras'] = $localitate;
                $payload['livrareJudet'] = $sediu['judet'];
            }
            $payload['livrareCodPostal'] = '';
            // Nicio comandă ridicată de la sediu n-are transport, orice ar scrie pe rând.
            $payload['transport'] = 0.0;
        }

        return $payload;
    }

    /**
     * Setările din care se calculează numărul de colete al AWB-ului, trimise
     * ERP-ului ca să ajungă la același număr ca site-ul.
     *
     * Aceleași valori implicite și aceleași conversii ca la emiterea AWB-ului
     * (AdminController::buildFanShipmentPayload și fanNumarColete): dacă ar
     * diferi, ERP-ul ar arăta alt număr decât pleacă pe AWB.
     *
     * @return array{tip: string, kgMaxColet: float, coleteMinim: int, greutateImplicitaKg: float, unSingurAwb: bool}
     */
    public static function coleteCalcul(array $settings): array
    {
        $tip = trim((string) ($settings['fan_shipment_type'] ?? 'parcel'));

        $greutateImplicita = (float) ($settings['fan_default_weight_kg'] ?? 1);
        if ($greutateImplicita <= 0) {
            $greutateImplicita = 1.0;
        }

        return [
            'tip' => $tip === 'envelope' ? 'plic' : 'colet',
            // 0 = fără împărțire după greutate.
            'kgMaxColet' => max(0.0, (float) str_replace(',', '.', (string) ($settings['fan_kg_max_colet'] ?? '13'))),
            'coleteMinim' => max(1, (int) ($settings['fan_parcel_count'] ?? 1)),
            'greutateImplicitaKg' => $greutateImplicita,
            'unSingurAwb' => (string) ($settings['fan_awb_single'] ?? '1') === '1',
        ];
    }

    /**
     * Nota internă trimisă în ERP, cu mențiunea precomenzii dacă e cazul.
     *
     * O precomandă ajunge în ERP cu data la care clientul a plasat-o — aia e
     * data comenzii, n-are de ce să se schimbe. Dar lista de comenzi site se
     * sortează după ea, așa că o comandă eliberată peste o lună apare la
     * mijlocul listei, printre cele vechi, și pare rătăcită acolo. Mențiunea
     * asta spune de ce, chiar pe comandă.
     */
    public static function notaPentruErp(array $order): string
    {
        $nota = trim((string) ($order['admin_notes'] ?? ''));
        if (trim((string) ($order['preorder_status'] ?? '')) === '') {
            return $nota;
        }

        $eliberata = trim((string) ($order['preorder_released_at'] ?? ''));
        $cand = $eliberata !== '' ? strtotime($eliberata) : false;
        $mentiune = 'Precomandă' . ($cand !== false ? ', eliberată la ' . date('d.m.Y', $cand) : '')
            . '. Data comenzii e cea în care a plasat-o clientul, nu cea în care a ajuns aici.';

        return $nota !== '' ? $mentiune . "\n" . $nota : $mentiune;
    }

    /**
     * Suma încasată prin card pentru o comandă.
     *
     * `paid_amount` se scrie la confirmarea plății și nu se mai schimbă. Pentru
     * comenzile plătite înainte de introducerea coloanei, cădem pe totalul
     * comenzii — ele nu fuseseră modificate după plată, fiindcă propagarea
     * modificărilor a apărut odată cu această coloană.
     */
    private static function sumaIncasata(array $order): float
    {
        $platit = strtolower((string) ($order['payment_status'] ?? '')) === 'paid';
        if (!$platit) {
            return 0.0;
        }
        $incasat = $order['paid_amount'] ?? null;
        if ($incasat === null || $incasat === '') {
            return round((float) ($order['total'] ?? 0), 2);
        }
        return round((float) $incasat, 2);
    }

    /** Liniile comenzii, cu SKU-ul și cota de TVA luate din fișa produsului. */
    private static function buildLines(PDO $db, int $orderId): array
    {
        $cotaImplicita = round((float) Settings::cotaTvaImplicita(Settings::all($db)), 2);

        try {
            $stmt = $db->prepare(
                'SELECT oi.id, oi.product_id, oi.product_name, oi.quantity, oi.unit_price, oi.line_total,
                        p.sku, p.vat_percent, p.vat_included
                 FROM order_items oi
                 LEFT JOIN products p ON p.id = oi.product_id
                 WHERE oi.order_id = :order_id
                 ORDER BY oi.id ASC'
            );
            $stmt->execute(['order_id' => $orderId]);
            $rows = $stmt->fetchAll() ?: [];
        } catch (Throwable) {
            // Schemă fără coloanele de TVA pe produs: cădem pe cota implicită
            // configurată în Setări magazin, nu pe una scrisă în cod.
            $stmt = $db->prepare(
                'SELECT oi.id, oi.product_id, oi.product_name, oi.quantity, oi.unit_price, oi.line_total,
                        p.sku, :cota_implicita AS vat_percent, 1 AS vat_included
                 FROM order_items oi
                 LEFT JOIN products p ON p.id = oi.product_id
                 WHERE oi.order_id = :order_id
                 ORDER BY oi.id ASC'
            );
            $stmt->execute(['order_id' => $orderId, 'cota_implicita' => $cotaImplicita]);
            $rows = $stmt->fetchAll() ?: [];
        }

        // Pluginul campanii: liniile reduse de oferta campaniei (order_items.campanie_reducere, campanii/0058). Prețul lor pe
        // comandă e media bucăților, la cent; în ERP pleacă totalul exact al liniei împărțit la cantitate (4 zecimale, cât
        // ține și ERP-ul), ca factura să aibă prețul plătit și TVA-ul liniei. Celelalte linii: exact ca înainte.
        $reduseOferta = [];
        try {
            $stmtOferta = $db->prepare('SELECT id FROM order_items WHERE order_id = :order_id AND campanie_reducere > 0');
            $stmtOferta->execute(['order_id' => $orderId]);
            $reduseOferta = array_fill_keys(array_map('intval', $stmtOferta->fetchAll(PDO::FETCH_COLUMN) ?: []), true);
        } catch (Throwable) {
            // O bază fără migrarea campanii/0058: nicio linie cu ofertă.
        }

        // Pluginul cadouri_checkout: liniile cadoului (order_items.cadou_id, cadouri_checkout/0087) pleacă la prețul 0, cu
        // `cadou: true` și codul din ERP scris în cadou (pentru un produs care nu e pe site), ca ERP-ul să le scadă din stoc la
        // cost, fără să le judece ca vânzări (pragul de adaos). Celelalte linii: exact ca înainte (fără cheia `cadou`).
        $liniiCadou = CadouriCheckout::liniiComanda($db, $orderId);

        $lines = [];
        foreach ($rows as $row) {
            $idLinie = (int) ($row['id'] ?? 0);
            if (isset($liniiCadou[$idLinie])) {
                $skuCadou = $liniiCadou[$idLinie] !== '' ? $liniiCadou[$idLinie] : trim((string) ($row['sku'] ?? ''));
                $lines[] = [
                    'sku' => $skuCadou !== '' ? $skuCadou : 'SITE-' . (int) ($row['product_id'] ?? 0),
                    'denumire' => (string) ($row['product_name'] ?? 'Cadou'),
                    'cantitate' => max(1, (int) ($row['quantity'] ?? 1)),
                    'pretUnitar' => 0.0,
                    'tvaInclus' => ((int) ($row['vat_included'] ?? 1)) === 1,
                    'cotaTva' => round((float) ($row['vat_percent'] ?? $cotaImplicita), 2),
                    'cadou' => true,
                ];
                continue;
            }
            $sku = trim((string) ($row['sku'] ?? ''));
            if ($sku === '') {
                // Fără SKU nu se poate mapa în ERP, dar nici nu blocăm comanda:
                // linia ajunge acolo „nemapată" și se rezolvă din interfața ERP.
                $sku = 'SITE-' . (int) ($row['product_id'] ?? 0);
            }
            $lines[] = [
                'sku' => $sku,
                'denumire' => (string) ($row['product_name'] ?? 'Produs'),
                'cantitate' => max(1, (int) ($row['quantity'] ?? 1)),
                'pretUnitar' => isset($reduseOferta[(int) ($row['id'] ?? 0)])
                    ? round((float) ($row['line_total'] ?? 0) / max(1, (int) ($row['quantity'] ?? 1)), 4)
                    : round((float) ($row['unit_price'] ?? 0), 4),
                'tvaInclus' => ((int) ($row['vat_included'] ?? 1)) === 1,
                'cotaTva' => round((float) ($row['vat_percent'] ?? $cotaImplicita), 2),
            ];
        }
        // Pluginul pachete_produse: sub linia unui pachet cu „Stoc din produsele componente”, produsele lui (conținutul fixat la
        // plasare), care ies din stoc în ERP; pachetul, cu `faraMiscareStoc`. Fără astfel de linii, liniile de mai sus neatinse.
        return \App\Support\PacheteProduse::liniiErp($db, $orderId, $rows, $lines);
    }

    // ───────────────────────────────────────────────────────────
    // Stare
    // ───────────────────────────────────────────────────────────

    /** Motivul pentru care comanda nu are voie să plece încă, sau null. */
    /**
     * De ce nu pleacă o comandă în ERP, dacă nu pleacă.
     *
     * Aceeași regulă pe care o aplică `push`, dar fără să trimită nimic: o
     * poate întreba și un ecran, și un script de verificare, fără să creeze un
     * document în ERP doar ca să afle răspunsul.
     */
    public static function motivBlocare(PDO $db, int $orderId): ?string
    {
        $order = self::loadOrder($db, $orderId);
        return $order === null ? 'Comanda nu a fost găsită.' : self::blockingReason($order);
    }

    private static function blockingReason(array $order): ?string
    {
        // Precomanda nu e o comandă obișnuită: marfa încă nu există. Trimisă
        // acum, ERP-ul ar rezerva stoc inexistent și ar cere o factură pe care
        // n-o poate emite nimeni. Pleacă abia când cineva apasă butonul din
        // tabul „Precomenzi" al listei de comenzi.
        if (Precomanda::esteInAsteptare($order)) {
            return 'Comanda e în precomandă: pleacă în ERP după ce o eliberezi din tabul „Precomenzi” al listei de comenzi.';
        }
        $status = strtolower((string) ($order['status'] ?? ''));
        if (in_array($status, ['cancelled', 'refunded', 'failed', 'returned'], true)) {
            return 'Comanda e anulată/returnată/eșuată, nu se trimite în ERP.';
        }
        $metoda = strtolower((string) ($order['payment_method'] ?? ''));
        $platit = strtolower((string) ($order['payment_status'] ?? '')) === 'paid';
        if (PaymentMethods::esteCard($metoda) && !$platit) {
            return 'Comanda cu plata prin card se trimite după confirmarea plății.';
        }
        // Aceeași regulă la OP: comanda pleacă spre ERP abia când banii sunt
        // în extras și cineva confirmă plata din admin.
        if ($metoda === 'bank_transfer' && !$platit) {
            return 'Comanda cu plata prin OP se trimite după confirmarea plății în admin.';
        }
        return null;
    }

    /**
     * A plecat comanda vreodată în ERP?
     *
     * Nu ajunge `erp_status`: o comandă trimisă căreia i-a eșuat apoi o
     * modificare (ERP căzut, modulul oprit) trece pe „eșuată” sau „în
     * așteptare”, deși ERP-ul o are. Anularea ei era sărită ca la o comandă
     * care n-a plecat niciodată și rămânea vie în ERP. Referința din ERP se
     * scrie la prima trimitere reușită și nu se mai șterge.
     */
    /**
     * Comanda a fost plasată după ce legătura cu ERP-ul a intrat în „se oprește”?
     * Dacă ERP-ul se oprește doar pentru că se oprește magazinul (licența îl are
     * „pornit”), checkout-ul e închis: tot ce e pe site s-a plasat înainte și pleacă.
     */
    private static function plasataDupaOprireaErp(array $order): bool
    {
        if (!Plugins::seOprestePrinLicenta('erp')) {
            return false;
        }
        $din = Plugins::seOpresteDin('erp');
        $plasata = strtotime((string) ($order['created_at'] ?? ''));
        return $din === null || $plasata === false || $plasata >= $din;
    }

    /**
     * A plecat vreodată în ERP comanda cu id-ul dat (`aAjunsInErp`, citind rândul)? Corectura unei comenzi procesate
     * (AdminController: produse, reducere, transport) pleacă în ERP doar atunci: o comandă procesată pe care ERP-ul n-a
     * văzut-o niciodată (de pildă una veche, de dinainte de legare) ar intra acolo ca o comandă nouă, cu stoc rezervat.
     */
    public static function aAjunsInErpId(PDO $db, int $orderId): bool
    {
        $order = self::loadOrder($db, $orderId);
        return $order !== null && self::aAjunsInErp($order);
    }

    private static function aAjunsInErp(array $order): bool
    {
        $status = strtolower(trim((string) ($order['erp_status'] ?? '')));
        if (in_array($status, [
            self::STATUS_SENT,
            self::STATUS_CANCEL_PENDING,
            self::STATUS_RETUR_PENDING,
            self::STATUS_CANCELLED,
        ], true)) {
            return true;
        }
        return trim((string) ($order['erp_order_id'] ?? '')) !== '';
    }

    /** A venit momentul reîncercării? */
    private static function isDue(array $order): bool
    {
        if ((int) ($order['erp_attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
            return false;
        }
        $next = trim((string) ($order['erp_next_retry_at'] ?? ''));
        if ($next === '') {
            return true;
        }
        return strtotime($next) <= time();
    }

    /**
     * @param array{error?: string, attempt?: bool, erp_order_id?: string, problems?: string[], retry_in?: int} $extra
     */
    private static function mark(PDO $db, int $orderId, string $status, array $extra = []): void
    {
        $sets = ['erp_status = :status'];
        $params = ['status' => $status, 'id' => $orderId];

        if (($extra['attempt'] ?? false) === true) {
            $sets[] = 'erp_attempts = erp_attempts + 1';
            $sets[] = 'erp_last_attempt_at = NOW()';
        }

        if ($status === self::STATUS_SENT) {
            $sets[] = 'erp_synced_at = NOW()';
            $sets[] = 'erp_next_retry_at = NULL';
            $sets[] = 'erp_last_error = NULL';
            $sets[] = 'erp_order_id = :erp_order_id';
            $params['erp_order_id'] = ($extra['erp_order_id'] ?? '') !== '' ? $extra['erp_order_id'] : null;
            $sets[] = 'erp_problems = :problems';
            $problems = $extra['problems'] ?? [];
            $params['problems'] = $problems === [] ? null : implode("\n", $problems);
        } else {
            if (isset($extra['error'])) {
                $sets[] = 'erp_last_error = :error';
                $params['error'] = mb_substr((string) $extra['error'], 0, 1000);
            }
            if ($status === self::STATUS_FAILED) {
                $sets[] = 'erp_next_retry_at = :next_retry';
                $params['next_retry'] = self::nextRetryAt($db, $orderId);
            } elseif (isset($extra['retry_in'])) {
                // Pauză fixă, fără încercare consumată (modulul oprit în ERP).
                $sets[] = 'erp_next_retry_at = :next_retry';
                $params['next_retry'] = (new DateTimeImmutable('now'))
                    ->modify('+' . max(60, (int) $extra['retry_in']) . ' seconds')
                    ->format('Y-m-d H:i:s');
            }
        }

        try {
            $db->prepare('UPDATE orders SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
        } catch (Throwable) {
            // Marcarea e auxiliară; nu are voie să pice fluxul de checkout.
        }
    }

    /** Momentul următoarei reîncercări, cu backoff exponențial. */
    private static function nextRetryAt(PDO $db, int $orderId): string
    {
        $attempts = 0;
        try {
            $stmt = $db->prepare('SELECT erp_attempts FROM orders WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $orderId]);
            $attempts = (int) ($stmt->fetchColumn() ?: 0);
        } catch (Throwable) {
        }

        // `mark()` incrementează în același UPDATE, deci încercarea curentă e
        // cea de la indexul `attempts`.
        $index = min($attempts, count(self::BACKOFF) - 1);
        $delay = self::BACKOFF[max(0, $index)];

        return (new DateTimeImmutable('now'))
            ->modify('+' . $delay . ' seconds')
            ->format('Y-m-d H:i:s');
    }

    private static function loadOrder(PDO $db, int $orderId): ?array
    {
        try {
            $stmt = $db->prepare('SELECT * FROM orders WHERE id = :id AND deleted_at IS NULL LIMIT 1');
            $stmt->execute(['id' => $orderId]);
            $order = $stmt->fetch();
        } catch (Throwable) {
            return null;
        }
        return is_array($order) ? $order : null;
    }

    private static function iso(string $value): string
    {
        $ts = $value !== '' ? strtotime($value) : false;
        return date('c', $ts !== false ? $ts : time());
    }

    // ───────────────────────────────────────────────────────────
    // Schemă
    // ───────────────────────────────────────────────────────────

    /** Adaugă coloanele de sincronizare pe `orders`, dacă lipsesc. */
    public static function ensureSchema(PDO $db): void
    {
        if (\App\Support\Migrari\Garda::stare($db) === 'la_zi') { return; } // R1: schema o fac migrările (docs/MIGRARI.md)
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $columns = [
            'erp_status' => "VARCHAR(20) NOT NULL DEFAULT 'pending'",
            'erp_order_id' => 'VARCHAR(32) DEFAULT NULL',
            'erp_attempts' => 'INT NOT NULL DEFAULT 0',
            'erp_last_error' => 'TEXT DEFAULT NULL',
            'erp_last_attempt_at' => 'DATETIME DEFAULT NULL',
            'erp_next_retry_at' => 'DATETIME DEFAULT NULL',
            'erp_synced_at' => 'DATETIME DEFAULT NULL',
            'erp_problems' => 'TEXT DEFAULT NULL',
            'erp_factura_numar' => 'VARCHAR(40) DEFAULT NULL',
            // Toate AWB-urile comenzii (JSON), când pleacă în mai multe colete
            // din depozite diferite; `fan_awb` rămâne primul colet.
            'fan_awb_list' => 'TEXT DEFAULT NULL',
            // Suma chiar încasată prin card. Rămâne cea de la plată chiar dacă
            // totalul comenzii crește ulterior (produse adăugate de operator),
            // ca ERP-ul să nu înregistreze o încasare mai mare decât cea reală.
            'paid_amount' => 'DECIMAL(10,2) DEFAULT NULL',
            // Deblocarea pentru corecție: după facturare comanda e închisă, dar
            // se întâmplă să iasă un produs din stoc după emitere. Cine o
            // redeschide lasă în urmă motivul, ora și numele — corectura pe o
            // comandă deja facturată trebuie să fie explicabilă peste un an.
            'edit_unlocked_at' => 'DATETIME DEFAULT NULL',
            'edit_unlock_reason' => 'VARCHAR(500) DEFAULT NULL',
            'edit_unlocked_by' => 'VARCHAR(190) DEFAULT NULL',
            // Ce s-a vorbit cu clientul la telefon: „a confirmat", „aşteaptă
            // marfa", „sună joi". Nu ajunge la client pe niciun drum — nici pe
            // factură, nici în emailuri — dar pleacă în ERP, ca să nu fie
            // sunat a doua oară pentru acelaşi lucru.
            'admin_notes' => 'TEXT DEFAULT NULL',
            // „Client agresiv” din ERP: clientul legat de comandă are semnul pe
            // fișă. NULL = ERP-ul n-a spus nimic. Versiunea (milisecunde, din
            // evenimentul `client_agresiv`) ține cea mai nouă valoare când
            // apelul direct și cron-ul se încrucișează; NULL = niciun eveniment
            // aplicat încă, deci răspunsul de la trimitere mai are voie s-o scrie.
            'erp_client_agresiv' => 'TINYINT(1) DEFAULT NULL',
            'erp_client_agresiv_versiune' => 'BIGINT DEFAULT NULL',
        ];

        // Reducerea pusă de operator din ERP pe o linie. Prețul din
        // `order_items` e deja cel redus — coloana asta există doar ca să se
        // vadă în admin de ce s-a schimbat, și prețul dinainte.
        foreach ([
            'erp_discount_percent' => 'DECIMAL(5,2) DEFAULT NULL',
            'erp_price_before' => 'DECIMAL(10,2) DEFAULT NULL',
        ] as $nume => $definitie) {
            try {
                $db->exec('ALTER TABLE order_items ADD COLUMN ' . $nume . ' ' . $definitie);
            } catch (Throwable) {
                // Coloana există deja.
            }
        }

        foreach ($columns as $name => $definition) {
            try {
                $db->exec('ALTER TABLE orders ADD COLUMN ' . $name . ' ' . $definition);
            } catch (Throwable) {
                // Coloana există deja.
            }
        }

        try {
            $db->exec('CREATE INDEX idx_orders_erp_status ON orders (erp_status, erp_next_retry_at)');
        } catch (Throwable) {
            // Indexul există deja.
        }
    }
}

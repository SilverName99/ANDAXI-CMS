<?php

declare(strict_types=1);

namespace App\Support;

use Throwable;

/**
 * Prețurile pluginurilor și abonamentul site-ului, de la CRM, și cererea unui plugin (pagina „Pluginuri” din admin;
 * docs/PLUGINURI.md, „Pagina Pluginuri”). Cu aceeași adresă și aceeași cheie ca licența (`LICENTA_URL`, `LICENTA_CHEIE`):
 * din `https://crm.andaxi.ro/api/site/licenta` (calea se termină în `/licenta`; „/” final și parametrii nu contează) se
 * fac `…/api/site/abonament` și `…/api/site/cerere-plugin`. O adresă care nu se termină în `/licenta` = neconfigurat
 * pentru aceste cereri (licența merge mai departe ca până acum).
 *
 *  - `sincronizeaza()`: `GET …/abonament` (cronul licenței, imediat după licență, și „Verifică acum”). Răspunsul trece prin
 *    `valideaza()` (doar `format` 1; câmpurile necunoscute se lasă deoparte); unul bun se scrie în `crm-abonament.json`, în
 *    dosarul licenței (fișier temporar + rename, 0660): `{"preluat_la": "…", "date": {…}}`. Unul respins, un CRM căzut sau unul
 *    vechi (404) lasă fișierul de până acum. Rândurile din `storage/logs/licenta-sincronizare.log` încep cu „abonament:” și se
 *    scriu doar când rezultatul se schimbă sau, pentru același eșec, cel mult o dată pe oră (`crm-abonament-stare.json`).
 *  - `date()`: ce e în fișier, validat din nou la citire (o dată pe cerere).
 *  - `paginaActiva()`: comutatorul din CRM „Pagina «Pluginuri» în adminul site-ului” (câmpul opțional `pagina_pluginuri`):
 *    pagina se vede doar cu `true` în datele primite; fără date, de la un CRM vechi (câmpul lipsă) sau cu `false`, e ascunsă.
 *  - `trimiteCerere()`: `POST …/cerere-plugin` (butonul „Vreau acest plugin”). O cerere primită (sau una deja deschisă în
 *    CRM) se notează în `cereri-pluginuri.json` (dosarul licenței): 7 zile pluginul apare „Cerut” și nu se mai trimite nimic.
 *
 * Pe copia de verificare (`Verificare::activ()`) nu pleacă nicio cerere. Nu aruncă niciodată: un eșec aici nu atinge
 * licența și nici restul adminului. Cheia nu ajunge în pagini, jurnale sau fișiere.
 */
final class AbonamentCrm
{
    public const FISIER = 'crm-abonament.json';
    public const FISIER_STARE = 'crm-abonament-stare.json';
    public const FISIER_CERERI = 'cereri-pluginuri.json';

    /** Rezultatele lui sincronizeaza(). */
    public const OK = 'ok';
    public const LA_ZI = 'la_zi';
    public const LIPSA = 'lipsa';
    public const RESPINS = 'respins';
    public const EROARE = 'eroare';
    public const NECONFIGURAT = 'neconfigurat';
    public const VERIFICARE = 'verificare';

    /** Rezultatele lui trimiteCerere(). */
    public const CERERE_TRIMISA = 'trimisa';
    public const CERERE_DEJA_CERUTA = 'deja_cerut';
    public const CERERE_DEJA_ACTIV = 'deja_activ';
    public const CERERE_LIMITA = 'limita';

    public const PERIOADE = ['lunar' => 1, 'sase_luni' => 6, 'anual' => 12];
    public const STARI_ABONAMENT = ['activ', 'suspendat', 'anulat'];
    /** O cerere notată pe site ține pluginul „Cerut” (și oprește o a doua cerere) atâtea zile. */
    public const ZILE_CERERE = 7;
    public const MESAJ_MAXIM = 1000;

    private const JURNAL_REPETARE_SECUNDE = 3600;
    private const VALOARE_MAXIMA = 100000;

    private static ?array $date = null;
    private static bool $dateCitite = false;
    /** @var array<string, array{la: int, tip: string, cerut_la: ?string}>|null cererile notate, citite o dată pe cerere */
    private static ?array $cereri = null;

    /** Uită ce s-a citit (fișierele se citesc din nou la următoarea întrebare): după o scriere și în teste. */
    public static function reseteaza(): void
    {
        self::$date = null;
        self::$dateCitite = false;
        self::$cereri = null;
    }

    /** Se pot cere prețurile și abonamentul (preluarea licenței configurată și adresa ei terminată în `/licenta`)? */
    public static function configurat(): bool
    {
        return LicentaSincronizare::configurata() && LicentaSincronizare::problemaConfigurare() === null
            && self::adresa('abonament') !== null;
    }

    /**
     * Adresa unui capăt al CRM-ului (`abonament`, `cerere-plugin`), din `LICENTA_URL`: ultimul segment, `licenta`, înlocuit;
     * fără parametri. Null dacă `LICENTA_URL` nu se termină în `/licenta`.
     */
    public static function adresa(string $capat): ?string
    {
        if (preg_match('/^[a-z][a-z-]{0,39}$/', $capat) !== 1) {
            return null;
        }
        $url = LicentaSincronizare::adresaSiCheie()['url'];
        $parti = parse_url($url);
        if (!is_array($parti) || !isset($parti['scheme'], $parti['host'])) {
            return null;
        }
        $cale = rtrim((string) ($parti['path'] ?? ''), '/');
        if (preg_match('#^(.*)/licenta$#', $cale, $m) !== 1) {
            return null;
        }
        $gazda = (string) $parti['host'];
        if (str_contains($gazda, ':') && !str_starts_with($gazda, '[')) {
            $gazda = '[' . $gazda . ']';
        }
        return strtolower((string) $parti['scheme']) . '://' . $gazda . (isset($parti['port']) ? ':' . (int) $parti['port'] : '')
            . $m[1] . '/' . $capat;
    }

    /**
     * Cere prețurile și abonamentul de la CRM și le pune în `crm-abonament.json` dacă trec verificările. Nu aruncă.
     *
     * @param string $sursa `cron` sau `admin` (în jurnal)
     * @return string ok | la_zi | lipsa | respins | eroare | neconfigurat | verificare
     */
    public static function sincronizeaza(string $sursa): string
    {
        try {
            [$rezultat, $mesaj] = self::sincronizeazaIntern();
        } catch (Throwable $e) {
            [$rezultat, $mesaj] = [self::EROARE, 'eroare neașteptată: ' . $e->getMessage()];
        }
        try {
            self::noteaza($sursa, $rezultat, $mesaj);
        } catch (Throwable) {
            // Jurnalul nu oprește nimic.
        }
        return $rezultat;
    }

    /**
     * Datele de la CRM, așa cum au fost primite ultima dată (validate din nou la citire), sau null (niciodată primite,
     * fișier stricat).
     *
     * @return array{preluat_la: string, date: array}|null
     */
    public static function date(): ?array
    {
        if (self::$dateCitite) {
            return self::$date;
        }
        self::$dateCitite = true;
        self::$date = null;
        $fisier = Licenta::dosar() . '/' . self::FISIER;
        if (!is_file($fisier)) {
            return null;
        }
        $text = @file_get_contents($fisier, false, null, 0, CrmClient::MARIME_MAXIMA * 2);
        $continut = is_string($text) ? json_decode($text, true) : null;
        if (!is_array($continut) || !is_string($continut['preluat_la'] ?? null) || !is_array($continut['date'] ?? null)) {
            return null;
        }
        $date = self::valideaza($continut['date']);
        if ($date === null || strtotime($continut['preluat_la']) === false) {
            return null;
        }
        self::$date = ['preluat_la' => $continut['preluat_la'], 'date' => $date];
        return self::$date;
    }

    /**
     * Se vede pagina „Pluginuri” în admin? Doar dacă ultimele date primite de la CRM au `pagina_pluginuri: true` (comutatorul
     * site-ului din CRM, oprit implicit). Fără date (niciodată primite, fișier stricat), de la un CRM fără comutator sau cu el
     * oprit: nu (fără link, fără intrare în căutare, 404 pe toate adresele ei).
     */
    public static function paginaActiva(): bool
    {
        return (self::date()['date']['pagina_pluginuri'] ?? false) === true;
    }

    /**
     * Verifică un răspuns al CRM-ului (`GET …/abonament`) și întoarce doar câmpurile cunoscute, curățate; null dacă e
     * respins (de exemplu alt site, o valoare în afara limitelor, o stare necunoscută).
     */
    public static function valideaza(mixed $date, ?string &$motiv = null): ?array
    {
        $motiv = null;
        $respins = static function (string $text) use (&$motiv): ?array {
            $motiv = $text;
            return null;
        };
        if (!is_array($date)) {
            return $respins('răspunsul nu e un obiect JSON');
        }
        // Doar formatul 1, ca andaxi.ro și manifestul pozelor: un format nou poate schimba înțelesul câmpurilor (de exemplu
        // prețuri în cenți), deci se respinge și rămân datele de până acum, până la o versiune a site-ului care îl știe.
        if (($date['format'] ?? null) !== 1) {
            return $respins('„format” lipsește sau nu e 1');
        }
        $site = Licenta::site();
        if (!is_string($date['site'] ?? null) || $site === '' || !hash_equals($site, $date['site'])) {
            return $respins('răspunsul nu e pentru acest site (LICENTA_SITE)');
        }
        $generat = $date['generat_la'] ?? null;
        $preturi = $date['preturi'] ?? null;
        if (!is_array($preturi)) {
            return $respins('„preturi” lipsește');
        }
        if (($preturi['moneda'] ?? 'EUR') !== 'EUR') {
            return $respins('moneda prețurilor nu e EUR');
        }
        $baza = $preturi['baza_lunar'] ?? null;
        if ($baza !== null && (!is_int($baza) || $baza < 0 || $baza > self::VALOARE_MAXIMA)) {
            return $respins('„baza_lunar” nu e un număr întreg între 0 și ' . self::VALOARE_MAXIMA);
        }
        $reduceri = null;
        if (($preturi['reduceri'] ?? null) !== null) {
            if (!is_array($preturi['reduceri'])) {
                return $respins('„reduceri” nu e un obiect');
            }
            $reduceri = [];
            foreach (array_keys(self::PERIOADE) as $perioada) {
                $r = $preturi['reduceri'][$perioada] ?? null;
                if ($r === null) {
                    $reduceri[$perioada] = null;
                    continue;
                }
                if ((!is_int($r) && !is_float($r)) || !is_finite((float) $r) || $r < 0 || $r > 90) {
                    return $respins('reducerea „' . $perioada . '” nu e un număr între 0 și 90');
                }
                $reduceri[$perioada] = self::numar($r);
            }
        }
        $pluginuri = [];
        $lista = $preturi['pluginuri'] ?? [];
        if (!is_array($lista)) {
            return $respins('„pluginuri” nu e un obiect');
        }
        foreach ($lista as $cheie => $pret) {
            if (!is_string($cheie) || preg_match('/^[a-z0-9_]{1,40}$/', $cheie) !== 1) {
                return $respins('o cheie de plugin din prețuri nu are forma așteptată');
            }
            if (!is_int($pret) || $pret < 0 || $pret > self::VALOARE_MAXIMA) {
                return $respins('prețul pluginului „' . $cheie . '” nu e un număr întreg între 0 și ' . self::VALOARE_MAXIMA);
            }
            $pluginuri[$cheie] = $pret;
        }
        $actualizat = $preturi['actualizat_la'] ?? null;

        $abonament = null;
        if (($date['abonament'] ?? null) !== null) {
            $a = $date['abonament'];
            if (!is_array($a)) {
                return $respins('„abonament” nu e un obiect');
            }
            $denumire = $a['denumire'] ?? null;
            if (!is_string($denumire) || trim($denumire) === '' || mb_strlen($denumire) > 200 || preg_match('//u', $denumire) !== 1) {
                return $respins('„abonament.denumire” lipsește sau are peste 200 de caractere');
            }
            $perioada = $a['perioada'] ?? null;
            if (!is_string($perioada) || !isset(self::PERIOADE[$perioada])) {
                return $respins('„abonament.perioada” necunoscută');
            }
            if (($a['luni'] ?? null) !== self::PERIOADE[$perioada]) {
                return $respins('„abonament.luni” nu se potrivește cu perioada');
            }
            foreach (['valoare', 'echivalent_lunar'] as $camp) {
                $v = $a[$camp] ?? null;
                if ((!is_int($v) && !is_float($v)) || !is_finite((float) $v) || $v < 0 || $v > self::VALOARE_MAXIMA * 12) {
                    return $respins('„abonament.' . $camp . '” nu e o sumă');
                }
            }
            $plata = $a['urmatoarea_plata'] ?? null;
            if ($plata !== null && (!is_string($plata) || self::dataZi($plata) === null)) {
                return $respins('„abonament.urmatoarea_plata” nu e o dată AAAA-LL-ZZ');
            }
            $stare = $a['stare'] ?? null;
            if (!is_string($stare) || !in_array($stare, self::STARI_ABONAMENT, true)) {
                return $respins('„abonament.stare” necunoscută');
            }
            $abonament = [
                'denumire' => trim($denumire),
                'valoare' => self::numar($a['valoare']),
                'perioada' => $perioada,
                'luni' => self::PERIOADE[$perioada],
                'echivalent_lunar' => self::numar($a['echivalent_lunar']),
                'urmatoarea_plata' => $plata,
                'stare' => $stare,
            ];
        }

        $email = $date['contact_email'] ?? null;
        if (!is_string($email) || strlen($email) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $email = null;
        }

        return [
            'format' => $date['format'],
            'site' => $date['site'],
            'generat_la' => self::textScurt($generat),
            // Comutatorul paginii „Pluginuri” (opțional, în același format 1): doar `true` o arată; lipsa (un CRM de dinainte
            // de comutator), `false` sau orice altă valoare o țin ascunsă. Nu respinge răspunsul: prețurile se păstrează oricum.
            'pagina_pluginuri' => ($date['pagina_pluginuri'] ?? false) === true,
            'preturi' => [
                'moneda' => 'EUR',
                'fara_tva' => true,
                'baza_lunar' => $baza,
                'reduceri' => $reduceri,
                'pluginuri' => $pluginuri,
                'actualizat_la' => self::textScurt($actualizat),
            ],
            'abonament' => $abonament,
            'contact_email' => $email,
        ];
    }

    /**
     * Trimite cererea unui plugin la CRM. Nu aruncă.
     *
     * @param array{nume?: string, email?: string} $cerutDe
     * @return array{rezultat: string, cerut_la?: string}
     */
    public static function trimiteCerere(string $cheie, string $tip, string $mesaj, array $cerutDe): array
    {
        if (Verificare::activ()) {
            return ['rezultat' => self::VERIFICARE];
        }
        if (!self::configurat() || preg_match('/^[a-z0-9_]{1,40}$/', $cheie) !== 1 || !in_array($tip, ['activare', 'pastrare'], true)) {
            return ['rezultat' => self::NECONFIGURAT];
        }
        try {
            $adresa = (string) self::adresa('cerere-plugin');
            $config = LicentaSincronizare::adresaSiCheie();
            $corp = [
                'plugin' => $cheie,
                'tip' => $tip,
                'mesaj' => mb_substr($mesaj, 0, self::MESAJ_MAXIM),
                'cerut_de' => [
                    'nume' => mb_substr((string) ($cerutDe['nume'] ?? ''), 0, 120),
                    'email' => mb_substr((string) ($cerutDe['email'] ?? ''), 0, 200),
                ],
            ];
            $raspuns = (new CrmClient($config['cheie']))->postJson($adresa, $corp, 'andaxi-cms/cerere-plugin');
            if ($raspuns['eroare'] !== '') {
                self::jurnal('admin cerere ' . $cheie . ' eroare: ' . $raspuns['eroare']);
                return ['rezultat' => self::EROARE];
            }
            $json = json_decode($raspuns['corp'], true);
            $stare = is_array($json) && is_string($json['stare'] ?? null) ? $json['stare'] : '';
            $cerutLa = is_array($json) && is_string($json['cerut_la'] ?? null) && self::dataZi($json['cerut_la']) !== null
                ? $json['cerut_la'] : date('Y-m-d');
            $rezultat = match (true) {
                $raspuns['cod'] === 201 && $stare === 'trimisa' => ['rezultat' => self::CERERE_TRIMISA, 'cerut_la' => $cerutLa],
                $raspuns['cod'] === 200 && $stare === 'deja_cerut' => ['rezultat' => self::CERERE_DEJA_CERUTA, 'cerut_la' => $cerutLa],
                $raspuns['cod'] === 200 && $stare === 'deja_activ' => ['rezultat' => self::CERERE_DEJA_ACTIV],
                $raspuns['cod'] === 429 => ['rezultat' => self::CERERE_LIMITA],
                default => ['rezultat' => self::EROARE],
            };
            if ($rezultat['rezultat'] === self::EROARE) {
                self::jurnal('admin cerere ' . $cheie . ' eroare: CRM-ul a răspuns cu HTTP ' . $raspuns['cod']
                    . ($raspuns['cod'] === 404 ? ' (CRM-ul nu are încă cererile de pluginuri)' : ''));
            }
            if (in_array($rezultat['rezultat'], [self::CERERE_TRIMISA, self::CERERE_DEJA_CERUTA], true)) {
                self::noteazaCerere($cheie, $tip, (string) $rezultat['cerut_la']);
            }
            return $rezultat;
        } catch (Throwable $e) {
            self::jurnal('admin cerere ' . $cheie . ' eroare neașteptată: ' . $e->getMessage());
            return ['rezultat' => self::EROARE];
        }
    }

    /**
     * Cererile notate pe site în ultimele 7 zile: cheia pluginului => momentul (`la`, timestamp), tipul și ziua din CRM
     * (`cerut_la`, AAAA-LL-ZZ, dacă a răspuns cu ea).
     *
     * @return array<string, array{la: int, tip: string, cerut_la: ?string}>
     */
    public static function cereri(?int $acum = null): array
    {
        $acum ??= time();
        $rezultat = [];
        foreach (self::citesteCereri() as $cheie => $cerere) {
            if ($acum - $cerere['la'] < self::ZILE_CERERE * 86400 && $cerere['la'] <= $acum + 300) {
                $rezultat[$cheie] = $cerere;
            }
        }
        return $rezultat;
    }

    // ---------------------------------------------------------------- intern

    /** @return array{0: string, 1: string} rezultatul și mesajul pentru jurnal */
    private static function sincronizeazaIntern(): array
    {
        if (Verificare::activ()) {
            return [self::VERIFICARE, 'copia de verificare nu cere nimic de la CRM'];
        }
        if (!self::configurat()) {
            return [self::NECONFIGURAT, LicentaSincronizare::problemaConfigurare()
                ?? 'LICENTA_URL nu se termină în /licenta (prețurile și abonamentul nu se pot cere)'];
        }
        $config = LicentaSincronizare::adresaSiCheie();
        $raspuns = (new CrmClient($config['cheie']))->get((string) self::adresa('abonament'), 'andaxi-cms/abonament');
        if ($raspuns['eroare'] !== '') {
            return [self::EROARE, $raspuns['eroare'] . '; datele de până acum rămân'];
        }
        $cod = $raspuns['cod'];
        if ($cod === 404) {
            return [self::LIPSA, 'CRM-ul nu are încă prețurile și abonamentul (HTTP 404)'];
        }
        if ($cod !== 200) {
            $motiv = match ($cod) {
                401 => ' (cheia site-ului e greșită: LICENTA_CHEIE)',
                403 => ' (cererea a fost refuzată)',
                429 => ' (prea multe cereri; se reia singur)',
                default => '',
            };
            return [self::EROARE, 'CRM-ul a răspuns cu HTTP ' . $cod . $motiv . '; datele de până acum rămân'];
        }
        $json = json_decode($raspuns['corp'], true);
        if (!is_array($json)) {
            return [self::RESPINS, 'răspunsul nu e JSON; datele de până acum rămân'];
        }
        $date = self::valideaza($json, $motiv);
        if ($date === null) {
            return [self::RESPINS, 'răspuns respins: ' . (string) $motiv . '; datele de până acum rămân'];
        }
        $vechi = self::date();
        if ($vechi !== null && self::faraMoment($vechi['date']) === self::faraMoment($date)) {
            return [self::LA_ZI, 'prețurile și abonamentul sunt la zi'];
        }
        $dosar = Licenta::dosar();
        if (!is_dir($dosar)) {
            @mkdir($dosar, 0770, true);
        }
        $text = json_encode(['preluat_la' => date('c'), 'date' => $date], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($text === false || !Licenta::scrieAtomic($dosar . '/' . self::FISIER, $text)) {
            return [self::EROARE, 'nu pot scrie în ' . $dosar . ' (drepturi de scriere?); datele de până acum rămân'];
        }
        self::reseteaza();
        return [self::OK, 'prețuri și abonament noi primite (' . count($date['preturi']['pluginuri']) . ' prețuri, '
            . ($date['abonament'] === null ? 'fără abonament ales' : 'abonament ' . $date['abonament']['perioada'])
            . '; pagina Pluginuri ' . ($date['pagina_pluginuri'] ? 'arătată' : 'ascunsă') . ')'];
    }

    /** Conținutul de comparat: fără momentul în care l-a făcut CRM-ul (se schimbă la fiecare cerere). */
    private static function faraMoment(array $date): string
    {
        unset($date['generat_la']);
        return (string) json_encode($date, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Un număr din JSON: întreg dacă n-are zecimale. */
    private static function numar(int|float $n): int|float
    {
        return is_float($n) && floor($n) === $n && abs($n) < PHP_INT_MAX ? (int) $n : $n;
    }

    private static function textScurt(mixed $text): ?string
    {
        return is_string($text) && $text !== '' && strlen($text) <= 64 && preg_match('/^[0-9A-Za-z:.+\-]+$/', $text) === 1 ? $text : null;
    }

    /** O zi AAAA-LL-ZZ validă, ca timestamp la miezul nopții (ora site-ului), sau null. */
    public static function dataZi(string $text): ?int
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $moment = mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
        return $moment === false ? null : $moment;
    }

    /** Fișierul de stare și jurnalul: o schimbare de rezultat, sau același eșec cel mult o dată pe oră. */
    private static function noteaza(string $sursa, string $rezultat, string $mesaj): void
    {
        $dosar = Licenta::dosar();
        $fisier = $dosar . '/' . self::FISIER_STARE;
        $vechi = is_file($fisier) ? json_decode((string) @file_get_contents($fisier), true) : null;
        $vechi = is_array($vechi) ? $vechi : [];
        $acum = time();
        $jurnalizatLa = (int) ($vechi['jurnalizat_la'] ?? 0);
        $reusit = in_array($rezultat, [self::OK, self::LA_ZI], true);
        $schimbat = ($vechi['rezultat'] ?? null) !== $rezultat || ($vechi['mesaj'] ?? null) !== $mesaj;
        if ($schimbat || $rezultat === self::OK || (!$reusit && $acum - $jurnalizatLa >= self::JURNAL_REPETARE_SECUNDE)) {
            self::jurnal($sursa . ' ' . $rezultat . ': ' . $mesaj);
            $jurnalizatLa = $acum;
        }
        if (!$schimbat && $jurnalizatLa === (int) ($vechi['jurnalizat_la'] ?? 0)) {
            return; // nimic nou de scris
        }
        if (is_dir($dosar)) {
            Licenta::scrieAtomic($fisier, (string) json_encode(['la' => date('c', $acum), 'sursa' => $sursa, 'rezultat' => $rezultat,
                'mesaj' => $mesaj, 'jurnalizat_la' => $jurnalizatLa], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    private static function jurnal(string $mesaj): void
    {
        LicentaSincronizare::jurnalizeaza('abonament: ' . $mesaj);
    }

    /** @return array<string, array{la: int, tip: string, cerut_la: ?string}> */
    private static function citesteCereri(): array
    {
        if (self::$cereri !== null) {
            return self::$cereri;
        }
        self::$cereri = self::citesteFisierCereri();
        return self::$cereri;
    }

    /** @return array<string, array{la: int, tip: string, cerut_la: ?string}> */
    private static function citesteFisierCereri(): array
    {
        $fisier = Licenta::dosar() . '/' . self::FISIER_CERERI;
        $date = is_file($fisier) ? json_decode((string) @file_get_contents($fisier, false, null, 0, 262144), true) : null;
        if (!is_array($date) || ($date['format'] ?? null) !== 1 || !is_array($date['cereri'] ?? null)) {
            return [];
        }
        $cereri = [];
        foreach ($date['cereri'] as $cheie => $cerere) {
            if (!is_string($cheie) || preg_match('/^[a-z0-9_]{1,40}$/', $cheie) !== 1 || !is_array($cerere)) {
                continue;
            }
            $la = is_string($cerere['la'] ?? null) ? strtotime($cerere['la']) : false;
            $tip = $cerere['tip'] ?? null;
            if ($la === false || !in_array($tip, ['activare', 'pastrare'], true)) {
                continue;
            }
            $cerutLa = is_string($cerere['cerut_la'] ?? null) && self::dataZi($cerere['cerut_la']) !== null ? $cerere['cerut_la'] : null;
            $cereri[$cheie] = ['la' => $la, 'tip' => $tip, 'cerut_la' => $cerutLa];
        }
        return $cereri;
    }

    /** Notează pe site o cerere primită de CRM (cele mai vechi de 7 zile se scot). */
    private static function noteazaCerere(string $cheie, string $tip, string $cerutLa): void
    {
        $acum = time();
        $cereri = [];
        foreach (self::cereri($acum) as $k => $c) {
            $cereri[$k] = ['la' => date('c', $c['la']), 'tip' => $c['tip']] + ($c['cerut_la'] !== null ? ['cerut_la' => $c['cerut_la']] : []);
        }
        $cereri[$cheie] = ['la' => date('c', $acum), 'tip' => $tip, 'cerut_la' => $cerutLa];
        $dosar = Licenta::dosar();
        if (!is_dir($dosar)) {
            @mkdir($dosar, 0770, true);
        }
        Licenta::scrieAtomic($dosar . '/' . self::FISIER_CERERI, (string) json_encode(['format' => 1, 'cereri' => $cereri],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        self::$cereri = null;
    }
}

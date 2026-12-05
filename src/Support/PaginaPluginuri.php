<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Ce arată pagina „Pluginuri” din admin (`/admin/pluginuri`, `/admin/pluginuri/{cheie}`; docs/PLUGINURI.md, „Pagina
 * Pluginuri”). Singura excepție de la regula „clientul nu vede nimic despre pluginurile pe care nu le are”: aici
 * administratorul general vede toate pluginurile de vânzare, cu prețul și starea lor. Niciodată uneltele interne
 * (`'intern' => true`) și nici pluginurile încă neportate (`'portat' => false`). Pagina se vede doar cu comutatorul ei pornit
 * în CRM (`AbonamentCrm::paginaActiva`; altfel 404, fără link și fără intrare în căutare).
 *
 *  - Categoriile, în ordinea din catalog (`categorii`); pluginurile, în ordinea catalogului.
 *  - Starea: din `Plugins::stari()` (pornit = activ, se_opreste, oprit = disponibil); „cerut” dacă pe site e notată o
 *    cerere din ultimele 7 zile (`AbonamentCrm::cereri`) și pluginul nu e activ.
 *  - Prețul și abonamentul: din ce a trimis CRM-ul (`AbonamentCrm::date`); fără ele, „Preț la cerere”.
 *  - Ce mai trebuie (detaliile): dependențele pe care site-ul nu le are, cu ale lor (`inchidere`).
 *  - Pozele: din `config/pluginuri-imagini.json` (format 1); o intrare greșită sau cu fișierul lipsă se sare.
 *  - Sumele pe perioade: regula R (aceeași în CMS, CRM și pe andaxi.ro; `sumaPerioada`).
 */
final class PaginaPluginuri
{
    /** Adresa agenției, când CRM-ul n-a trimis una (sau încă nimic). */
    public const EMAIL_ANDAXI = 'contact@andaxi.ro';
    public const STARI = ['activ', 'se_opreste', 'disponibil', 'cerut'];
    public const LUNI = AbonamentCrm::PERIOADE;
    private const LUNI_RO = [1 => 'ianuarie', 'februarie', 'martie', 'aprilie', 'mai', 'iunie', 'iulie', 'august', 'septembrie',
        'octombrie', 'noiembrie', 'decembrie'];

    /** Titlul unei poze: cel mult atâtea caractere (manifestul, docs/ui/pluginuri-imagini.md); unul mai lung = intrare greșită. */
    public const TITLU_POZA_MAXIM = 90;

    private static ?string $manifest = null;
    private static ?string $dosarPoze = null;
    private static ?array $imagini = null;

    /**
     * Doar pentru teste: alt manifest al pozelor (null = `config/pluginuri-imagini.json`) și alt dosar al fișierelor (null =
     * `public/assets/img/pluginuri`).
     */
    public static function folosesteManifest(?string $cale, ?string $dosarPoze = null): void
    {
        self::$manifest = $cale;
        self::$dosarPoze = $dosarPoze;
        self::$imagini = null;
    }

    /** Apare pluginul pe pagină? (există, nu e unealtă internă, e portat) */
    public static function arata(string $cheie): bool
    {
        $definitie = Plugins::catalog()['pluginuri'][$cheie] ?? null;
        return is_array($definitie) && empty($definitie['intern']) && ($definitie['portat'] ?? true) !== false;
    }

    /** @return list<string> cheile pluginurilor de pe pagină, în ordinea catalogului */
    public static function chei(): array
    {
        return array_values(array_filter(Plugins::chei(), [self::class, 'arata']));
    }

    /**
     * Starea unui plugin pe pagină: `activ`, `se_opreste` (cu `din`), `disponibil` sau `cerut` (cu `cerut_la`).
     * `baza` e starea fără cerere (pentru verificarea cererii).
     *
     * @return array{stare: string, baza: string, din: ?int, cerut_la: ?int}
     */
    public static function stare(string $cheie): array
    {
        $stare = Plugins::stari()[$cheie] ?? Plugins::OPRIT;
        $baza = match ($stare) {
            Plugins::PORNIT => 'activ',
            Plugins::SE_OPRESTE => 'se_opreste',
            default => 'disponibil',
        };
        $rezultat = ['stare' => $baza, 'baza' => $baza, 'din' => $baza === 'se_opreste' ? Plugins::seOpresteDin($cheie) : null, 'cerut_la' => null];
        $cerere = AbonamentCrm::cereri()[$cheie] ?? null;
        if ($cerere !== null && $baza !== 'activ') {
            $rezultat['stare'] = 'cerut';
            $rezultat['cerut_la'] = $cerere['cerut_la'] !== null ? AbonamentCrm::dataZi($cerere['cerut_la']) : $cerere['la'];
        }
        return $rezultat;
    }

    /** Prețul pe lună (euro, întreg) din datele CRM-ului, sau null (necunoscut). */
    public static function pret(string $cheie): ?int
    {
        $pret = AbonamentCrm::date()['date']['preturi']['pluginuri'][$cheie] ?? null;
        return is_int($pret) ? $pret : null;
    }

    /**
     * Un plugin, pentru card și pentru detalii.
     *
     * @return array{cheie: string, nume: string, scurt: string, ce_poti_face: list<string>, categorie: string,
     *               categorie_nume: string, stare: string, baza: string, din: ?int, cerut_la: ?int, pret: ?int}|null
     */
    public static function plugin(string $cheie): ?array
    {
        if (!self::arata($cheie)) {
            return null;
        }
        $definitie = (array) Plugins::definitie($cheie);
        $categorie = (string) ($definitie['categorie'] ?? '');
        return [
            'cheie' => $cheie,
            'nume' => (string) ($definitie['nume'] ?? $cheie),
            'scurt' => (string) ($definitie['scurt'] ?? ''),
            'ce_poti_face' => array_values(array_map('strval', (array) ($definitie['ce_poti_face'] ?? []))),
            'categorie' => $categorie,
            'categorie_nume' => (string) (Plugins::categorii()[$categorie] ?? ''),
            'pret' => self::pret($cheie),
        ] + self::stare($cheie);
    }

    /**
     * Categoriile cu pluginurile lor (doar cele cu cel puțin un plugin pe pagină).
     *
     * @return list<array{cheie: string, nume: string, pluginuri: list<array>, active: int}>
     */
    public static function categorii(): array
    {
        $grupuri = [];
        foreach (Plugins::categorii() as $cheie => $nume) {
            $grupuri[$cheie] = ['cheie' => $cheie, 'nume' => $nume, 'pluginuri' => [], 'active' => 0];
        }
        foreach (self::chei() as $cheie) {
            $plugin = self::plugin($cheie);
            if ($plugin === null || !isset($grupuri[$plugin['categorie']])) {
                continue;
            }
            $grupuri[$plugin['categorie']]['pluginuri'][] = $plugin;
            if ($plugin['baza'] === 'activ') {
                $grupuri[$plugin['categorie']]['active']++;
            }
        }
        return array_values(array_filter($grupuri, static fn (array $g): bool => $g['pluginuri'] !== []));
    }

    /**
     * Ce mai trebuie pe site ca pluginul să meargă: dependențele pe care site-ul nu le are (nu sunt vizibile), cu ale lor.
     * Un șir din `necesita` neîndeplinit se adaugă (și se merge mai departe în el); o listă („cel puțin unul dintre”) fără
     * niciun membru pe site adaugă membrul cel mai ieftin (la preț egal sau fără prețuri, primul din listă), arătat ca
     * „una dintre …”. Un plugin deja adăugat contează ca îndeplinit.
     *
     * @return list<array{tip: string, cheie: string, nume: string, pret: ?int, variante?: list<array{cheie: string, nume: string, pret: ?int}>}>
     */
    public static function inchidere(string $radacina): array
    {
        $adaugate = [$radacina => true];
        $rezultat = [];
        $viziteaza = static function (string $cheie) use (&$viziteaza, &$adaugate, &$rezultat): void {
            foreach ((array) (Plugins::definitie($cheie)['necesita'] ?? []) as $nevoie) {
                if (is_string($nevoie)) {
                    if (!self::arata($nevoie) || isset($adaugate[$nevoie]) || Plugins::vizibil($nevoie)) {
                        continue;
                    }
                    $adaugate[$nevoie] = true;
                    $rezultat[] = ['tip' => 'plugin', 'cheie' => $nevoie, 'nume' => self::nume($nevoie), 'pret' => self::pret($nevoie)];
                    $viziteaza($nevoie);
                    continue;
                }
                $membri = array_values(array_filter(array_map('strval', (array) $nevoie), [self::class, 'arata']));
                if ($membri === []) {
                    continue;
                }
                $gasit = false;
                foreach ($membri as $membru) {
                    if (isset($adaugate[$membru]) || Plugins::vizibil($membru)) {
                        $gasit = true;
                        break;
                    }
                }
                if ($gasit) {
                    continue;
                }
                $ales = $membri[0];
                foreach ($membri as $membru) {
                    $pret = self::pret($membru);
                    $pretAles = self::pret($ales);
                    if ($pret !== null && ($pretAles === null || $pret < $pretAles)) {
                        $ales = $membru;
                    }
                }
                $adaugate[$ales] = true;
                $rezultat[] = ['tip' => 'una_dintre', 'cheie' => $ales, 'nume' => self::nume($ales), 'pret' => self::pret($ales),
                    'variante' => array_map(static fn (string $m): array => ['cheie' => $m, 'nume' => self::nume($m), 'pret' => self::pret($m)], $membri)];
                $viziteaza($ales);
            }
        };
        $viziteaza($radacina);
        return $rezultat;
    }

    /**
     * Pozele unui plugin din manifest (`config/pluginuri-imagini.json`, format 1): cel mult 4, doar fișiere de forma
     * `<cheie>-<1…4>.webp` care chiar există în `public/assets/img/pluginuri/`, cu un titlu de cel mult 90 de caractere.
     * O intrare care nu respectă regulile se sare (nu se taie); fără manifest sau cu unul stricat: nicio poză.
     *
     * @return list<array{url: string, titlu: string}>
     */
    public static function imagini(string $cheie): array
    {
        if (self::$imagini === null) {
            self::$imagini = self::citesteManifest();
        }
        $dosar = self::$dosarPoze ?? Paths::public('assets/img/pluginuri');
        $poze = [];
        foreach (self::$imagini[$cheie] ?? [] as $poza) {
            // Doar fișierele urcate: o poză din manifest care lipsește de pe disc nu lasă o imagine stricată în pagină.
            if (is_file($dosar . '/' . $poza['fisier'])) {
                $poze[] = ['url' => $poza['url'], 'titlu' => $poza['titlu']];
            }
        }
        return $poze;
    }

    /**
     * Regula R: suma pe o perioadă cu reducere, în cenți. b = round((100 − r) × 100); total = round(lunar × luni × b / 100)
     * (cenți, rotunjit în sus de la jumătate); echivalentul lunar = round(total / luni) (cenți).
     *
     * @return array{total: int, lunar: int} cenți
     */
    public static function sumaPerioada(int $lunar, int $luni, int|float $reducere): array
    {
        $b = (int) round((100 - (float) $reducere) * 100);
        $produs = $lunar * $luni * $b;
        $total = intdiv($produs + 50, 100);
        $echivalent = intdiv(2 * $total + $luni, 2 * $luni);
        return ['total' => $total, 'lunar' => $echivalent];
    }

    /** Bani în euro, din cenți: „1.404 €”, „123,50 €”, „5 €” (zecimalele doar când nu sunt zero). */
    public static function bani(int $centi): string
    {
        $semn = $centi < 0 ? '-' : '';
        $centi = abs($centi);
        $euro = number_format(intdiv($centi, 100), 0, ',', '.');
        $rest = $centi % 100;
        return $semn . $euro . ($rest !== 0 ? ',' . str_pad((string) $rest, 2, '0', STR_PAD_LEFT) : '') . ' €';
    }

    /** O sumă în euro (din JSON: 1404, 123.5) ca text. */
    public static function euro(int|float $suma): string
    {
        return self::bani((int) round($suma * 100));
    }

    /** Un procent: „10%”, „2,5%”. */
    public static function procent(int|float $p): string
    {
        $text = rtrim(rtrim(number_format((float) $p, 2, ',', ''), '0'), ',');
        return $text . '%';
    }

    /**
     * Reducerile, într-o propoziție: „Plătind la 6 luni ai 5% reducere, iar plătind anual ai 10% reducere.” O reducere de 0% (sau
     * lipsă) nu se pomenește; fără nicio reducere, textul e gol (ca `frazaReduceri` de pe andaxi.ro).
     *
     * @param array<string, int|float|null>|null $reduceri
     */
    public static function frazaReduceri(?array $reduceri): string
    {
        $sase = $reduceri['sase_luni'] ?? null;
        $an = $reduceri['anual'] ?? null;
        $sase = (is_int($sase) || is_float($sase)) && $sase > 0 ? self::procent($sase) : null;
        $an = (is_int($an) || is_float($an)) && $an > 0 ? self::procent($an) : null;
        if ($sase !== null && $an !== null) {
            return 'Plătind la 6 luni ai ' . $sase . ' reducere, iar plătind anual ai ' . $an . ' reducere.';
        }
        if ($sase !== null) {
            return 'Plătind la 6 luni ai ' . $sase . ' reducere.';
        }
        return $an !== null ? 'Plătind anual ai ' . $an . ' reducere.' : '';
    }

    /** O zi: „1 martie 2027”. */
    public static function data(int $moment): string
    {
        return (int) date('j', $moment) . ' ' . self::LUNI_RO[(int) date('n', $moment)] . ' ' . date('Y', $moment);
    }

    /** O zi și ora: „30 noiembrie 2026, 10:05”. */
    public static function dataOra(int $moment): string
    {
        return self::data($moment) . ', ' . date('H:i', $moment);
    }

    /** Adresa la care scrie clientul: cea trimisă de CRM, altfel a agenției. */
    public static function emailContact(): string
    {
        $email = AbonamentCrm::date()['date']['contact_email'] ?? null;
        return is_string($email) && $email !== '' ? $email : self::EMAIL_ANDAXI;
    }

    /** „1 plugin activ”, „3 pluginuri active”, „21 de pluginuri active”. */
    public static function numar(int $n, string $unu, string $multe): string
    {
        $rest = $n % 100;
        return $n . ' ' . ($n === 1 ? $unu : (($n >= 20 && ($rest === 0 || $rest >= 20)) ? 'de ' . $multe : $multe));
    }

    // ---------------------------------------------------------------- intern

    private static function nume(string $cheie): string
    {
        return (string) (Plugins::definitie($cheie)['nume'] ?? $cheie);
    }

    /** @return array<string, list<array{fisier: string, url: string, titlu: string}>> */
    private static function citesteManifest(): array
    {
        $cale = self::$manifest ?? (__DIR__ . '/../../config/pluginuri-imagini.json');
        $text = is_file($cale) ? @file_get_contents($cale, false, null, 0, 1048576) : false;
        $date = is_string($text) ? json_decode($text, true) : null;
        if (!is_array($date) || ($date['format'] ?? null) !== 1 || !is_array($date['pluginuri'] ?? null)) {
            return [];
        }
        $versiune = preg_replace('/\D+/', '', is_string($date['generat_la'] ?? null) ? $date['generat_la'] : '');
        $sufix = is_string($versiune) && $versiune !== '' ? '?v=' . substr($versiune, 0, 20) : '';
        $rezultat = [];
        foreach ($date['pluginuri'] as $cheie => $lista) {
            if (!is_string($cheie) || !self::arata($cheie) || !is_array($lista)) {
                continue;
            }
            $vazute = [];
            foreach ($lista as $intrare) {
                if (!is_array($intrare) || !is_string($intrare['fisier'] ?? null) || !is_string($intrare['titlu'] ?? null)) {
                    continue;
                }
                $fisier = $intrare['fisier'];
                $titlu = trim((string) preg_replace('/\s+/u', ' ', $intrare['titlu']));
                if (preg_match('/^' . preg_quote($cheie, '/') . '-[1-4]\.webp$/D', $fisier) !== 1 || isset($vazute[$fisier]) || $titlu === ''
                    || preg_match('//u', $titlu) !== 1 || mb_strlen($titlu) > self::TITLU_POZA_MAXIM) {
                    continue;
                }
                $vazute[$fisier] = true;
                $rezultat[$cheie][] = ['fisier' => $fisier, 'url' => '/assets/img/pluginuri/' . $fisier . $sufix, 'titlu' => $titlu];
                if (count($rezultat[$cheie]) >= 4) {
                    break;
                }
            }
        }
        return $rezultat;
    }
}

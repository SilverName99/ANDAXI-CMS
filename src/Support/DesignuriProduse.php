<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Designurile listelor de produse (decembrie 2026; docs/PLUGINURI.md, „Catalog produse” → „Designurile listelor de
 * produse”): regulile fără bază și fără HTML ale celor două coduri cu `design=`.
 *
 *  - `{{produse:SURSA|param=…}}` (și `{{products_by_template:slug|design=…}}`): o secțiune de produse pusă într-o pagină.
 *    Sursa: `sablon=slug`, `categorie=slug`, `reduse`, `noi`, `populare`, `alese=12,18,25`. Parametrii: `design`, `limit`,
 *    `titlu`, `subtitlu`, `link`, `text`, `ordine`, plus `prag_stoc` și `pana` (oferta) și `recomandat` (comparația).
 *  - `{{shop_catalog|design=…}}`: înfățișarea catalogului (filtrele, sortarea și adresele rămân cele de azi).
 *
 * Tot ce vine din pagină trece pe aici: numele designului doar din lista albă (altfel aspectul de azi), numerele în
 * limite, legăturile doar spre o adresă a site-ului sau `http(s)://`, culorile doar `#rrggbb`. Textele rămân text: vederile
 * le escapează la afișare. Fără `design=` nimic nu trece pe aici, deci paginile de azi ies octet cu octet la fel.
 */
final class DesignuriProduse
{
    /** Designurile secțiunilor de produse (`{{produse:…}}`, `{{products_by_template:…}}`); fără design: grila de azi. */
    public const DESIGNURI_SECTIUNE = ['carusel', 'evidentiat', 'carduri-late', 'oferta', 'comparatie', 'pachet'];

    /** Designurile catalogului (`{{shop_catalog|design=…}}`); fără design: catalogul de azi. */
    public const DESIGNURI_MAGAZIN = ['coloana', 'pastile', 'vitrina', 'banner-categorie', 'ghid', 'mixt'];

    /** Sursele lui `{{produse:…}}`: cele cu valoare (`sablon=slug`) și cele fără (`reduse`). */
    public const SURSE = ['sablon', 'categorie', 'reduse', 'noi', 'populare', 'alese'];

    /** `ordine=`: cheia din pagină → sortarea. */
    public const ORDINI = ['pret-crescator', 'pret-descrescator', 'noi', 'nume'];

    /** Câte produse arată o secțiune fără `limit=` (comparația și produsul evidențiat au forma lor). */
    public const LIMITA_IMPLICITA = 8;
    public const LIMITA_MAXIMA = 48;

    /** `prag_stoc=` implicit al ofertei: „Mai sunt X bucăți” doar sub acest stoc. */
    public const PRAG_STOC_IMPLICIT = 15;

    /** Cutiile de promoție din grila magazinului (design `mixt`): setarea și câte pot fi. */
    public const CHEIE_CUTII = 'magazin_cutii_promo';
    public const CUTII_MAXIM = 12;

    /** Stilurile și scripturile puse deja în pagina cererii de acum (o secțiune a doua nu le mai repetă). */
    private static array $puse = [];

    /** Adevărat doar prima dată în cerere pentru cheia dată (stilurile comune ale designurilor, o singură dată pe pagină). */
    public static function primaData(string $cheie): bool
    {
        if (isset(self::$puse[$cheie])) {
            return false;
        }
        self::$puse[$cheie] = true;
        return true;
    }

    /** Id-urile date deja secțiunilor din pagina cererii de acum (idUnic). */
    private static array $iduri = [];

    /** Uită ce s-a pus în pagină (testele randează mai multe pagini în același proces). */
    public static function uita(): void
    {
        self::$puse = [];
        self::$iduri = [];
    }

    /**
     * Un id unic în pagină: $baza prima dată, apoi $baza-2, $baza-3… (două secțiuni scrise la fel în aceeași pagină ar avea
     * altfel același id, iar butoanele caruselului ar arăta, prin aria-controls, spre pista primei secțiuni).
     */
    public static function idUnic(string $baza): string
    {
        $n = (self::$iduri[$baza] ?? 0) + 1;
        self::$iduri[$baza] = $n;
        return $n === 1 ? $baza : $baza . '-' . $n;
    }

    /**
     * Opțiunile scrise după „|”: `|limit=4|titlu=Oferte` → ['limit' => '4', 'titlu' => 'Oferte']. Cheile cu litere mici,
     * valorile fără spațiile de la capete; o bucată fără „=” se ignoră. Ultima valoare a unei chei câștigă.
     *
     * @return array<string, string>
     */
    public static function parseazaOptiuni(string $sir): array
    {
        $optiuni = [];
        foreach (explode('|', $sir) as $bucata) {
            $bucata = trim($bucata);
            if ($bucata === '' || !str_contains($bucata, '=')) {
                continue;
            }
            [$cheie, $valoare] = explode('=', $bucata, 2);
            $cheie = strtolower(trim($cheie));
            if ($cheie === '' || preg_match('/^[a-z_]{1,20}$/', $cheie) !== 1) {
                continue;
            }
            // Textele din pagină pot avea entități (editorul scrie &amp; în loc de &): se citesc ca text.
            $optiuni[$cheie] = mb_substr(trim(html_entity_decode($valoare, ENT_QUOTES | ENT_HTML5, 'UTF-8')), 0, 300);
        }
        return $optiuni;
    }

    /**
     * Interiorul lui `{{produse:…}}` (fără acolade și fără „produse:”): sursa (prima bucată) și opțiunile. O sursă
     * necunoscută dă `null` (codul dispare din pagină, ca un șablon inexistent la products_by_template).
     *
     * @return array{sursa: array{tip: string, valoare: string, iduri: list<int>}, optiuni: array<string, string>}|null
     */
    public static function parseazaCod(string $interior): ?array
    {
        $bucati = explode('|', $interior, 2);
        $prima = trim(html_entity_decode($bucati[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $tip = strtolower(trim(str_contains($prima, '=') ? explode('=', $prima, 2)[0] : $prima));
        $valoare = str_contains($prima, '=') ? trim(explode('=', $prima, 2)[1]) : '';
        if (!in_array($tip, self::SURSE, true)) {
            return null;
        }
        $iduri = [];
        if ($tip === 'alese') {
            foreach (preg_split('/[\s,;]+/', $valoare) ?: [] as $id) {
                $id = (int) $id;
                if ($id > 0 && !in_array($id, $iduri, true)) {
                    $iduri[] = $id;
                }
            }
            if ($iduri === []) {
                return null;
            }
            $valoare = implode(',', $iduri);
        } elseif (in_array($tip, ['sablon', 'categorie'], true)) {
            // Un slug: litere, cifre, cratimă și „_” (ce scrie adminul la șabloane și categorii).
            $valoare = mb_strtolower($valoare);
            if ($valoare === '' || preg_match('/^[\p{L}\p{N}_-]{1,140}$/u', $valoare) !== 1) {
                return null;
            }
        } else {
            $valoare = '';
        }
        return [
            'sursa' => ['tip' => $tip, 'valoare' => $valoare, 'iduri' => $iduri],
            'optiuni' => self::parseazaOptiuni($bucati[1] ?? ''),
        ];
    }

    /** Numele designului dacă e în lista albă, altfel gol (aspectul de azi). */
    public static function design(string $cerut, array $lista): string
    {
        $cerut = strtolower(trim($cerut));
        return in_array($cerut, $lista, true) ? $cerut : '';
    }

    /**
     * O legătură doar spre o adresă a site-ului („/…”, nu „//…”) sau http(s)://; altfel gol (ca la products_by_template). Fără
     * „\” și fără caractere de control: browserele citesc „/\gazda” ca „//gazda”, adică alt site.
     */
    public static function linkSigur(string $link): string
    {
        $link = trim($link);
        return $link !== '' && preg_match('#^(/(?!/)|https?://)#i', $link) === 1 && preg_match('/[\s"\'<>`\\\\\x00-\x1f\x7f]/', $link) !== 1
            ? $link : '';
    }

    /** O culoare `#rgb` sau `#rrggbb` (cu litere mici); altfel cea dată ca implicit. */
    public static function culoareSigura(string $culoare, string $implicit): string
    {
        $culoare = strtolower(trim($culoare));
        return preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $culoare) === 1 ? $culoare : $implicit;
    }

    /** Un număr întreg între limite; gol sau altceva decât cifre dă implicitul. */
    public static function intreg(string $valoare, int $implicit, int $minim, int $maxim): int
    {
        $valoare = trim($valoare);
        if ($valoare === '' || preg_match('/^\d{1,9}$/', $valoare) !== 1) {
            return $implicit;
        }
        return max($minim, min($maxim, (int) $valoare));
    }

    /**
     * `pana=AAAA-LL-ZZ HH:MM` (ora României) → momentul Unix; altfel null (fără numărătoare). Și cu „T” între dată și oră.
     */
    public static function pana(string $valoare): ?int
    {
        $valoare = trim(str_replace('T', ' ', $valoare));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $valoare) !== 1) {
            return null;
        }
        $data = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $valoare, new DateTimeZone('Europe/Bucharest'));
        if (!$data instanceof DateTimeImmutable || $data->format('Y-m-d H:i') !== $valoare) {
            return null;
        }
        return $data->getTimestamp();
    }

    /**
     * Opțiunile unei secțiuni de produse, curățate. `limit` lipsă: LIMITA_IMPLICITA (5 la „evidentiat”: unul mare și patru
     * mici; 4 la „comparatie”); `$dinSablon` (products_by_template): fără limită, ca azi.
     *
     * @param array<string, string> $brut
     * @return array{design: string, limit: int, titlu: string, subtitlu: string, link: string, text: string, ordine: string,
     *     prag_stoc: int, pana: ?int, recomandat: int}
     */
    public static function optiuniSectiune(array $brut, bool $dinSablon = false): array
    {
        $design = self::design((string) ($brut['design'] ?? ''), self::DESIGNURI_SECTIUNE);
        $implicit = match ($design) {
            'evidentiat' => 5,
            'comparatie' => 4,
            default => $dinSablon ? 0 : self::LIMITA_IMPLICITA,
        };
        $ordine = strtolower(trim((string) ($brut['ordine'] ?? '')));
        return [
            'design' => $design,
            'limit' => self::intreg((string) ($brut['limit'] ?? ''), $implicit, 1, self::LIMITA_MAXIMA),
            'titlu' => (string) ($brut['titlu'] ?? ''),
            'subtitlu' => (string) ($brut['subtitlu'] ?? ''),
            'link' => self::linkSigur((string) ($brut['link'] ?? '')),
            'text' => (string) ($brut['text'] ?? ''),
            'ordine' => in_array($ordine, self::ORDINI, true) ? $ordine : '',
            'prag_stoc' => self::intreg((string) ($brut['prag_stoc'] ?? ''), self::PRAG_STOC_IMPLICIT, 1, 1000),
            'pana' => self::pana((string) ($brut['pana'] ?? '')),
            'recomandat' => self::intreg((string) ($brut['recomandat'] ?? ''), 0, 0, PHP_INT_MAX),
        ];
    }

    /**
     * Opțiunile catalogului cu design, curățate: `titlu`, `subtitlu` (bannerul fără categorie), `intrebare` (ghidul),
     * `categorii` (ghidul: `slug:Eticheta,slug2`, în ordinea dorită; fără ele, toate categoriile).
     *
     * @param array<string, string> $brut
     * @return array{design: string, titlu: string, subtitlu: string, intrebare: string, categorii: list<array{slug: string, eticheta: string}>}
     */
    public static function optiuniMagazin(array $brut): array
    {
        $categorii = [];
        foreach (explode(',', (string) ($brut['categorii'] ?? '')) as $bucata) {
            $bucata = trim($bucata);
            if ($bucata === '') {
                continue;
            }
            [$slug, $eticheta] = array_pad(explode(':', $bucata, 2), 2, '');
            $slug = mb_strtolower(trim($slug));
            if (preg_match('/^[\p{L}\p{N}_-]{1,140}$/u', $slug) !== 1) {
                continue;
            }
            $categorii[] = ['slug' => $slug, 'eticheta' => mb_substr(trim($eticheta), 0, 60)];
            if (count($categorii) >= 12) {
                break;
            }
        }
        return [
            'design' => self::design((string) ($brut['design'] ?? ''), self::DESIGNURI_MAGAZIN),
            'titlu' => (string) ($brut['titlu'] ?? ''),
            'subtitlu' => (string) ($brut['subtitlu'] ?? ''),
            'intrebare' => (string) ($brut['intrebare'] ?? ''),
            'categorii' => $categorii,
        ];
    }

    /**
     * Produsele unei secțiuni, din lista dată (rândurile normalizate ale catalogului, în ordinea lui), după sursă, ordine și
     * limită:
     *  - `sablon`: cele cu șablonul dat (`$context['id_sablon']`), în ordinea listelor (ca products_by_template);
     *  - `categorie`: cele din categoria cu numele `$context['nume_categorie']` (principală sau suplimentară);
     *  - `reduse`: cele cu preț redus acum (prețul de azi sub prețul de bază);
     *  - `noi`: cele mai noi întâi (id-ul descrescător);
     *  - `populare`: cele mai vândute întâi (cantitatea din comenzile finalizate, apoi insignele „cel mai vândut” și
     *    „popular”, apoi numărul de recenzii: sortarea „Popularitate” a catalogului, `$context['sorteaza_populare']`);
     *  - `alese`: exact produsele cu id-urile date, în ordinea scrisă (un id inexistent sau inactiv se sare).
     * La `categorie`, `reduse`, `noi` și `populare` lipsesc și produsele ascunse din lista magazinului (ca în catalog);
     * `sablon` le păstrează (ca products_by_template), iar `alese` arată ce s-a ales. `ordine=` sortează lista: la `noi` și
     * `populare` după ce s-au ales primele (cele mai noi / mai vândute N, apoi așezate), la celelalte înaintea limitei.
     *
     * @param list<array<string, mixed>> $produse
     * @param array{tip: string, valoare: string, iduri: list<int>} $sursa
     * @param array{limit: int, ordine: string} $optiuni
     * @param array{id_sablon?: int, nume_categorie?: string, sorteaza_populare?: callable} $context
     * @return list<array<string, mixed>>
     */
    public static function selecteaza(array $produse, array $sursa, array $optiuni, array $context = []): array
    {
        $tip = (string) ($sursa['tip'] ?? '');
        $faraAscunse = static fn (array $p): bool => (int) ($p['hidden_in_catalog'] ?? 0) !== 1;
        switch ($tip) {
            case 'sablon':
                $id = (int) ($context['id_sablon'] ?? 0);
                $lista = $id > 0 ? array_filter($produse, static fn (array $p): bool => (int) ($p['product_template_id'] ?? 0) === $id) : [];
                break;
            case 'categorie':
                $nume = (string) ($context['nume_categorie'] ?? '');
                $lista = $nume !== '' ? array_filter($produse, static fn (array $p): bool
                    => $faraAscunse($p) && ProductCategories::matchesName($p, $nume)) : [];
                break;
            case 'reduse':
                $lista = array_filter($produse, static fn (array $p): bool => $faraAscunse($p)
                    && (float) ($p['base_price'] ?? 0) > 0 && (float) ($p['price'] ?? 0) < (float) ($p['base_price'] ?? 0) - 0.0001);
                break;
            case 'noi':
                $lista = array_filter($produse, $faraAscunse);
                usort($lista, static fn (array $a, array $b): int => (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));
                break;
            case 'populare':
                $lista = array_values(array_filter($produse, $faraAscunse));
                $sorteaza = $context['sorteaza_populare'] ?? null;
                $lista = is_callable($sorteaza) ? $sorteaza($lista) : $lista;
                break;
            case 'alese':
                $dupaId = [];
                foreach ($produse as $p) {
                    $dupaId[(int) ($p['id'] ?? 0)] = $p;
                }
                $lista = [];
                foreach ((array) ($sursa['iduri'] ?? []) as $id) {
                    if (isset($dupaId[(int) $id])) {
                        $lista[] = $dupaId[(int) $id];
                    }
                }
                break;
            default:
                return [];
        }
        $lista = array_values($lista);
        $limita = max(0, (int) ($optiuni['limit'] ?? 0));
        $ordine = (string) ($optiuni['ordine'] ?? '');
        if (in_array($tip, ['noi', 'populare'], true)) {
            $lista = $limita > 0 ? array_slice($lista, 0, $limita) : $lista;
            return self::ordoneaza($lista, $ordine);
        }
        $lista = self::ordoneaza($lista, $ordine);
        return $limita > 0 ? array_slice($lista, 0, $limita) : $lista;
    }

    /**
     * @param list<array<string, mixed>> $lista
     * @return list<array<string, mixed>>
     */
    public static function ordoneaza(array $lista, string $ordine): array
    {
        if ($ordine === '') {
            return $lista;
        }
        // Sortare stabilă: la egalitate rămâne ordinea dinainte (a catalogului).
        $cuLoc = [];
        foreach (array_values($lista) as $i => $p) {
            $cuLoc[] = [$i, $p];
        }
        usort($cuLoc, static function (array $a, array $b) use ($ordine): int {
            [$ia, $pa] = $a;
            [$ib, $pb] = $b;
            $cmp = match ($ordine) {
                'pret-crescator' => (float) ($pa['price'] ?? 0) <=> (float) ($pb['price'] ?? 0),
                'pret-descrescator' => (float) ($pb['price'] ?? 0) <=> (float) ($pa['price'] ?? 0),
                'noi' => (int) ($pb['id'] ?? 0) <=> (int) ($pa['id'] ?? 0),
                'nume' => strcasecmp(trim((string) ($pa['name'] ?? '')), trim((string) ($pb['name'] ?? ''))),
                default => 0,
            };
            return $cmp !== 0 ? $cmp : ($ia <=> $ib);
        });
        return array_map(static fn (array $x): array => $x[1], $cuLoc);
    }

    /**
     * Reducerea unui produs: [procent, valoare în lei] (0 fără reducere). Aceeași regulă ca bulina cardului din catalog.
     *
     * @return array{0: int, 1: float}
     */
    public static function reducere(array $produs): array
    {
        $pret = (float) ($produs['price'] ?? 0);
        $baza = (float) ($produs['base_price'] ?? $pret);
        if ($baza <= 0 || $pret >= $baza) {
            return [0, 0.0];
        }
        return [(int) round((($baza - $pret) / $baza) * 100), $baza - $pret];
    }

    /** Stocul cunoscut al unui produs (din ERP sau socotit din componentele unui pachet), altfel null: nu se ghicește. */
    public static function stocCunoscut(array $produs): ?int
    {
        if ((int) ($produs['stock_from_erp'] ?? 0) !== 1 || Precomanda::estePrecomanda($produs)) {
            return null;
        }
        return max(0, (int) ($produs['stock'] ?? 0));
    }

    /** „Mai sunt X bucăți”: doar cu stocul cunoscut, peste zero și cel mult pragul. */
    public static function aratStocRamas(array $produs, int $prag): ?int
    {
        $stoc = self::stocCunoscut($produs);
        return $stoc !== null && $stoc > 0 && $stoc <= $prag ? $stoc : null;
    }

    /** Timpul rămas până la $pana, ca text („1 zi 14 h 22 min”); gol dacă a trecut. */
    public static function timpRamas(int $pana, ?int $acum = null): string
    {
        $rest = $pana - ($acum ?? time());
        if ($rest <= 0) {
            return '';
        }
        $zile = intdiv($rest, 86400);
        $ore = intdiv($rest % 86400, 3600);
        $minute = intdiv($rest % 3600, 60);
        $bucati = [];
        if ($zile > 0) {
            $bucati[] = $zile . ($zile === 1 ? ' zi' : ' zile');
        }
        if ($zile > 0 || $ore > 0) {
            $bucati[] = $ore . ' h';
        }
        $bucati[] = $minute . ' min';
        return implode(' ', $bucati);
    }

    /**
     * Economia unui pachet: suma prețurilor de azi ale produselor lui (cantitatea numerică din editor) față de prețul
     * pachetului. Null dacă vreun produs lipsește din listă (inactiv, șters) sau suma nu e peste preț.
     *
     * @param list<array{id: int, qty: string}> $elemente
     * @param array<int, array<string, mixed>> $produseDupaId
     * @return array{suma: float, economie: float}|null
     */
    public static function economiePachet(array $elemente, array $produseDupaId, float $pretPachet): ?array
    {
        if ($elemente === []) {
            return null;
        }
        $suma = 0.0;
        foreach ($elemente as $element) {
            $produs = $produseDupaId[(int) ($element['id'] ?? 0)] ?? null;
            if (!is_array($produs)) {
                return null;
            }
            $suma += (float) ($produs['price'] ?? 0) * PacheteProduse::cantitateNumerica($element['qty'] ?? '');
        }
        $suma = round($suma, 2);
        return $suma > $pretPachet + 0.004 ? ['suma' => $suma, 'economie' => round($suma - $pretPachet, 2)] : null;
    }

    /**
     * Cutiile de promoție ale grilei `mixt`, din setarea `magazin_cutii_promo` (JSON), curățate și în ordinea poziției:
     * text (obligatoriu), subtext, link, culoare (`#rrggbb`; gol = culoarea temei), imagine (o adresă a site-ului sau
     * http(s)), poziție (după al câtelea produs: 0 = înaintea primului), lățime (1 sau 2 coloane), activă.
     *
     * @param array<string, mixed> $setari
     * @return list<array{text: string, subtext: string, link: string, culoare: string, imagine: string, pozitie: int, latime: int, activa: bool}>
     */
    public static function cutiiPromo(array $setari, bool $doarActive = true): array
    {
        $brut = json_decode((string) ($setari[self::CHEIE_CUTII] ?? ''), true);
        if (!is_array($brut)) {
            return [];
        }
        $cutii = [];
        foreach ($brut as $c) {
            if (!is_array($c)) {
                continue;
            }
            $cutie = self::cutie($c);
            if ($cutie === null || ($doarActive && !$cutie['activa'])) {
                continue;
            }
            $cutii[] = $cutie;
            if (count($cutii) >= self::CUTII_MAXIM) {
                break;
            }
        }
        usort($cutii, static fn (array $a, array $b): int => $a['pozitie'] <=> $b['pozitie']);
        return $cutii;
    }

    /**
     * O cutie de promoție curățată (din setare sau din formularul adminului); null fără text.
     *
     * @param array<string, mixed> $c
     * @return array{text: string, subtext: string, link: string, culoare: string, imagine: string, pozitie: int, latime: int, activa: bool}|null
     */
    public static function cutie(array $c): ?array
    {
        $text = mb_substr(trim((string) ($c['text'] ?? '')), 0, 80);
        if ($text === '') {
            return null;
        }
        return [
            'text' => $text,
            'subtext' => mb_substr(trim((string) ($c['subtext'] ?? '')), 0, 160),
            'link' => self::linkSigur((string) ($c['link'] ?? '')),
            'culoare' => self::culoareSigura((string) ($c['culoare'] ?? ''), ''),
            'imagine' => self::linkSigur((string) ($c['imagine'] ?? '')),
            'pozitie' => self::intreg((string) ($c['pozitie'] ?? ''), 4, 0, 500),
            'latime' => (int) ($c['latime'] ?? 1) === 2 ? 2 : 1,
            'activa' => !array_key_exists('activa', $c) || (bool) $c['activa'],
        ];
    }

    /**
     * Grila `mixt`: produsele cu cutiile puse după poziția lor (după al N-lea produs). O cutie cu poziția peste numărul
     * produselor afișate nu apare (o categorie cu puține produse nu se umple cu reclame).
     *
     * @param list<array<string, mixed>> $produse
     * @param list<array<string, mixed>> $cutii din cutiiPromo()
     * @return list<array{tip: string, date: array<string, mixed>}>
     */
    public static function grilaMixta(array $produse, array $cutii): array
    {
        $dupaPozitie = [];
        foreach ($cutii as $cutie) {
            if ((int) $cutie['pozitie'] <= count($produse)) {
                $dupaPozitie[(int) $cutie['pozitie']][] = $cutie;
            }
        }
        $rezultat = [];
        foreach ($dupaPozitie[0] ?? [] as $cutie) {
            $rezultat[] = ['tip' => 'cutie', 'date' => $cutie];
        }
        foreach (array_values($produse) as $i => $produs) {
            $rezultat[] = ['tip' => 'produs', 'date' => $produs];
            foreach ($dupaPozitie[$i + 1] ?? [] as $cutie) {
                $rezultat[] = ['tip' => 'cutie', 'date' => $cutie];
            }
        }
        return $rezultat;
    }

    /** Prețul ca pe cardul catalogului („34.90 lei”). */
    public static function pret(float $valoare): string
    {
        return number_format($valoare, 2) . ' lei';
    }
}

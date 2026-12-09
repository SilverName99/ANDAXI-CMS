<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Datele structurate (JSON-LD, schema.org) pe care Google le citește din pagină:
 * produs + ofertă, firimituri, firma și site-ul.
 *
 * Reguli (cerințele Google pentru fragmente de produs și listări de comerciant):
 *  - doar date care se văd în pagină: prețul afișat (cu reducerea), stocul,
 *    marca, codul; adrese absolute;
 *  - un Product trebuie să aibă cel puțin una dintre offers, review sau
 *    aggregateRating (altfel Google îl raportează ca eroare și nu-l folosește):
 *    fără ofertă (site fără magazin, deci fără preț afișat) și fără recenzii,
 *    nu se scrie deloc Product;
 *  - fără stele inventate: aggregateRating/review apar doar dacă produsul are
 *    recenzii reale aprobate, afișate pe pagină;
 *  - livrarea (shippingDetails, cu termenul de livrare când site-ul îl are) și
 *    returul (hasMerchantReturnPolicy) doar cu condițiile confirmate pentru site
 *    (seo.json → livrare_retur, vezi PoliticaLivrare): doar ce e sigur pentru
 *    produsul comandat singur;
 *  - un bloc <script> pentru fiecare tip.
 */
final class JsonLd
{
    public const DISPONIBILITATI = ['InStock', 'OutOfStock', 'PreOrder'];

    /** Tipurile de firmă acceptate în seo.json → organizatie.tip (subtipuri schema.org ale Organization). */
    public const TIPURI_ORGANIZATIE = ['Organization', 'NGO', 'Corporation', 'OnlineStore', 'LocalBusiness', 'MedicalOrganization',
        'EducationalOrganization'];

    /**
     * Adresa firmei pentru Google (9 decembrie 2026; Setări → SEO și Google → „Adresa firmei pentru Google”): setarea → câmpul
     * PostalAddress. Goale pe orice site până le scrie adminul; fără strada și localitatea, firma nu primește adresă.
     */
    public const SETARI_ADRESA = [
        'seo_adresa_strada' => 'streetAddress',
        'seo_adresa_localitate' => 'addressLocality',
        'seo_adresa_judet' => 'addressRegion',
        'seo_adresa_cod_postal' => 'postalCode',
        'seo_adresa_tara' => 'addressCountry',
    ];

    /** Tipul firmei ales în admin (unul din TIPURI_ORGANIZATIE); gol = cel din seo.json → organizatie.tip, altfel Organization. */
    public const SETARE_TIP = 'seo_organizatie_tip';

    /** Lungimea maximă a fiecărui câmp al adresei (caractere), la salvare și în JSON-LD. */
    public const LUNGIMI_ADRESA = ['streetAddress' => 200, 'addressLocality' => 100, 'addressRegion' => 100, 'postalCode' => 12, 'addressCountry' => 2];

    /** Țara implicită a adresei (ISO 3166-1 alpha-2), când câmpul țării e gol. */
    public const TARA_IMPLICITA = 'RO';

    /** Eticheta <script> gata de pus în <head>; gol dacă nodul nu se poate scrie. */
    public static function script(array $nod): string
    {
        if ($nod === []) {
            return '';
        }
        try {
            $json = json_encode(
                ['@context' => 'https://schema.org'] + $nod,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
                | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            );
        } catch (\Throwable) {
            return '';
        }
        return '<script type="application/ld+json">' . $json . '</script>';
    }

    /**
     * Nodul Product, cu Offer doar când `oferta` e adevărat (pe site se vede
     * prețul și produsul se poate cumpăra). Gol dacă n-ar avea nici ofertă,
     * nici recenzii (Google cere cel puțin una dintre offers, review,
     * aggregateRating).
     *
     * @param array{
     *   url: string, name: string, images: list<string>, description: string, sku: string, gtin?: string,
     *   brand: string, oferta?: bool, price?: float, availability?: string, priceValidUntil?: string,
     *   reviews?: array{count: int, average: float, items: list<array<string, mixed>>},
     *   shipping?: list<array{serviciu: string, pret: float}>, returnPolicy?: array<string, mixed>
     * } $p
     */
    public static function produs(array $p): array
    {
        $nume = self::text((string) ($p['name'] ?? ''), 300);
        if ($nume === '') {
            return [];
        }
        $url = (string) ($p['url'] ?? '');
        $oferta = null;
        $pret = (float) ($p['price'] ?? 0);
        if (($p['oferta'] ?? true) === true && $pret > 0) {
            $disponibil = in_array($p['availability'] ?? '', self::DISPONIBILITATI, true) ? (string) $p['availability'] : 'InStock';
            $oferta = [
                '@type' => 'Offer',
                'url' => $url,
                'price' => number_format($pret, 2, '.', ''),
                'priceCurrency' => 'RON',
                'availability' => 'https://schema.org/' . $disponibil,
                'itemCondition' => 'https://schema.org/NewCondition',
            ];
            $pana = trim((string) ($p['priceValidUntil'] ?? ''));
            if ($pana !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $pana) === 1) {
                $oferta['priceValidUntil'] = $pana;
            }
            // Livrarea și returul stau în ofertă: fără ofertă (fără magazin), nici ele.
            $livrare = self::livrare((array) ($p['shipping'] ?? []));
            if ($livrare !== []) {
                // O opțiune: un obiect (ca în exemplele Google); mai multe: o listă.
                $oferta['shippingDetails'] = count($livrare) === 1 ? $livrare[0] : $livrare;
            }
            $retur = (array) ($p['returnPolicy'] ?? []);
            if ($retur !== []) {
                $oferta['hasMerchantReturnPolicy'] = $retur;
            }
        }

        $nod = ['@type' => 'Product', '@id' => $url . '#product', 'name' => $nume, 'url' => $url];
        $imagini = array_values(array_unique(array_filter(array_map('strval', (array) ($p['images'] ?? [])))));
        if ($imagini !== []) {
            $nod['image'] = array_slice($imagini, 0, 10);
        }
        $descriere = self::text((string) ($p['description'] ?? ''), 5000);
        if ($descriere !== '') {
            $nod['description'] = $descriere;
        }
        $sku = trim((string) ($p['sku'] ?? ''));
        if ($sku !== '') {
            $nod['sku'] = $sku;
        }
        // WP-39 (B4): codul EAN al produsului (catalog/0048), doar valid: gtin8, gtin12, gtin13 sau gtin14, după lungime.
        $gtin = (string) preg_replace('/\D+/', '', (string) ($p['gtin'] ?? ''));
        if ($gtin !== '' && FluxGoogleMerchant::gtinValid($gtin)) {
            $nod['gtin' . strlen($gtin)] = $gtin;
        }
        $marca = self::text((string) ($p['brand'] ?? ''), 200);
        if ($marca !== '') {
            $nod['brand'] = ['@type' => 'Brand', 'name' => $marca];
        }
        if ($oferta !== null) {
            $nod['offers'] = $oferta;
        }

        $recenzii = (array) ($p['reviews'] ?? []);
        $numar = (int) ($recenzii['count'] ?? 0);
        if ($numar > 0) {
            $nod['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => number_format(max(1.0, min(5.0, (float) ($recenzii['average'] ?? 0))), 1, '.', ''),
                'reviewCount' => $numar,
                'bestRating' => 5,
                'worstRating' => 1,
            ];
            $lista = [];
            foreach (array_slice((array) ($recenzii['items'] ?? []), 0, 5) as $r) {
                $autor = self::text((string) ($r['user_name'] ?? ''), 100);
                if ($autor === '') {
                    continue;
                }
                $recenzie = [
                    '@type' => 'Review',
                    'author' => ['@type' => 'Person', 'name' => $autor],
                    'reviewRating' => [
                        '@type' => 'Rating',
                        'ratingValue' => max(1, min(5, (int) ($r['rating'] ?? 5))),
                        'bestRating' => 5,
                        'worstRating' => 1,
                    ],
                ];
                $data = strtotime((string) ($r['created_at'] ?? ''));
                if ($data !== false) {
                    $recenzie['datePublished'] = date('Y-m-d', $data);
                }
                $text = self::text((string) ($r['review_text'] ?? ''), 2000);
                if ($text !== '') {
                    $recenzie['reviewBody'] = $text;
                }
                $lista[] = $recenzie;
            }
            if ($lista !== []) {
                $nod['review'] = $lista;
            }
        }

        // Fără ofertă și fără recenzii, Google nu acceptă nodul (eroare în Search Console).
        if (!isset($nod['offers']) && !isset($nod['aggregateRating'])) {
            return [];
        }
        return $nod;
    }

    /**
     * Câte un OfferShippingDetails pentru fiecare opțiune de livrare din
     * PoliticaLivrare::optiuni (azi una singură, livrarea la adresă): costul în
     * RON, destinația România și termenul de livrare (când opțiunea îl are).
     *
     * Termenul (deliveryTime) e obligatoriu pentru Google din 8 sep 2026 („Missing
     * field deliveryTime” în Search Console): ShippingDeliveryTime cu handlingTime
     * (pregătirea) și transitTime (transportul), fiecare QuantitativeValue cu
     * minValue/maxValue întregi și unitCode DAY, plus businessDays: zilele
     * lucrătoare luni–vineri, ca OpeningHoursSpecification (forma din schema.org).
     *
     * @param list<array{serviciu: string, pret: float, termen?: array{pregatire: array{0: int, 1: int}, transport: array{0: int, 1: int}}}> $optiuni
     * @return list<array<string, mixed>>
     */
    public static function livrare(array $optiuni): array
    {
        $lista = [];
        foreach ($optiuni as $optiune) {
            if (!is_array($optiune) || !isset($optiune['pret']) || (float) $optiune['pret'] < 0) {
                continue;
            }
            $nod = [
                '@type' => 'OfferShippingDetails',
                'shippingRate' => [
                    '@type' => 'MonetaryAmount',
                    'value' => number_format((float) $optiune['pret'], 2, '.', ''),
                    'currency' => 'RON',
                ],
                'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'RO'],
            ];
            $termen = self::termenValid($optiune['termen'] ?? null);
            if ($termen !== null) {
                $zile = static fn (array $interval): array => [
                    '@type' => 'QuantitativeValue', 'minValue' => $interval[0], 'maxValue' => $interval[1], 'unitCode' => 'DAY',
                ];
                $nod['deliveryTime'] = [
                    '@type' => 'ShippingDeliveryTime',
                    'handlingTime' => $zile($termen['pregatire']),
                    'transitTime' => $zile($termen['transport']),
                    'businessDays' => [
                        '@type' => 'OpeningHoursSpecification',
                        'dayOfWeek' => array_map(
                            static fn (string $zi): string => 'https://schema.org/' . $zi,
                            PoliticaLivrare::ZILE_LUCRATOARE
                        ),
                    ],
                ];
            }
            $lista[] = $nod;
        }
        return $lista;
    }

    /**
     * Termenul unei opțiuni, dacă are forma din PoliticaLivrare::termen (două
     * perechi de întregi ≥ 0, minim ≤ maxim); altfel null (fără deliveryTime).
     *
     * @return array{pregatire: array{0: int, 1: int}, transport: array{0: int, 1: int}}|null
     */
    public static function termenValid(mixed $termen): ?array
    {
        if (!is_array($termen)) {
            return null;
        }
        $rezultat = [];
        foreach (['pregatire', 'transport'] as $parte) {
            $interval = $termen[$parte] ?? null;
            if (!is_array($interval) || !is_int($interval[0] ?? null) || !is_int($interval[1] ?? null)
                || $interval[0] < 0 || $interval[0] > $interval[1]) {
                return null;
            }
            $rezultat[$parte] = [$interval[0], $interval[1]];
        }
        return $rezultat;
    }

    /**
     * Politica de retur (aceeași pe produs și la firmă), din condițiile site-ului
     * (PoliticaLivrare::retur(): zilele, pagina în care e scrisă, cine plătește
     * transportul înapoi): România, fereastră de retur finită, prin curier. Gol
     * dacă site-ul n-a confirmat o politică de retur (atunci nu se scrie nimic).
     */
    public static function politicaRetur(string $baseUrl, array $setari = []): array
    {
        $retur = PoliticaLivrare::retur($setari);
        if ($retur === []) {
            return [];
        }
        return [
            '@type' => 'MerchantReturnPolicy',
            'applicableCountry' => 'RO',
            'returnPolicyCountry' => 'RO',
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays' => $retur['zile'],
            'returnMethod' => 'https://schema.org/ReturnByMail',
            'returnFees' => $retur['taxe'] === 'gratuit'
                ? 'https://schema.org/FreeReturn'
                : 'https://schema.org/ReturnFeesCustomerResponsibility',
            'merchantReturnLink' => PoliticaLivrare::linkRetur($baseUrl, $setari),
        ];
    }

    /**
     * Firimiturile: [['name' => 'Acasă', 'url' => 'https://…/'], …]; ultimul
     * element poate fi fără adresă (pagina curentă).
     *
     * @param list<array{name: string, url?: string}> $elemente
     */
    public static function firimituri(array $elemente): array
    {
        $lista = [];
        $pozitie = 1;
        foreach ($elemente as $element) {
            $nume = self::text((string) ($element['name'] ?? ''), 200);
            if ($nume === '') {
                continue;
            }
            $item = ['@type' => 'ListItem', 'position' => $pozitie++, 'name' => $nume];
            $url = trim((string) ($element['url'] ?? ''));
            if ($url !== '') {
                $item['item'] = $url;
            }
            $lista[] = $item;
        }
        if (count($lista) < 2) {
            return [];
        }
        return ['@type' => 'BreadcrumbList', 'itemListElement' => $lista];
    }

    /**
     * Firma, pe prima pagină. Doar ce e completat în setări; sameAs doar cu
     * profiluri reale (o adresă de rețea socială fără cont după domeniu nu intră).
     *
     * Adresa (`address`, un PostalAddress; vezi adresa()) doar cu strada și localitatea; fără ele, nodul e cel de dinainte.
     *
     * @param array{name: string, url: string, tip?: string, logo?: string, email?: string, telephone?: string,
     *              address?: array<string, string>, sameAs?: list<string>, returnPolicy?: array<string, mixed>} $f
     */
    public static function organizatie(array $f): array
    {
        $baza = rtrim((string) ($f['url'] ?? ''), '/');
        $nod = [
            // WP-39 (VT-S1): tipul firmei din seo.json → organizatie.tip (de exemplu „NGO” la o asociație); implicit Organization.
            '@type' => in_array((string) ($f['tip'] ?? ''), self::TIPURI_ORGANIZATIE, true) ? (string) $f['tip'] : 'Organization',
            '@id' => $baza . '/#organization',
            'name' => self::text((string) ($f['name'] ?? ''), 200),
            'url' => $baza . '/',
        ];
        foreach (['logo', 'email', 'telephone'] as $camp) {
            $valoare = trim((string) ($f[$camp] ?? ''));
            if ($valoare !== '') {
                $nod[$camp] = $valoare;
            }
        }
        $adresa = self::adresa((array) ($f['address'] ?? []));
        if ($adresa !== []) {
            $nod['address'] = $adresa;
        }
        $profiluri = array_values(array_unique(array_filter(array_map('strval', (array) ($f['sameAs'] ?? [])))));
        if ($profiluri !== []) {
            $nod['sameAs'] = $profiluri;
        }
        // Politica de retur a magazinului (Google o ia pentru toate produsele
        // care n-au una proprie; produsele o au oricum și în Offer).
        $retur = (array) ($f['returnPolicy'] ?? []);
        if ($retur !== []) {
            $nod['hasMerchantReturnPolicy'] = $retur;
        }
        return $nod;
    }

    /**
     * Adresa poștală a firmei (9 decembrie 2026): PostalAddress cu streetAddress, addressLocality, addressRegion, postalCode,
     * addressCountry, din câmpurile date (cheile schema.org). Fiecare câmp e text simplu (fără HTML, spații strânse), tăiat la
     * LUNGIMI_ADRESA; un câmp gol lipsește; un cod poștal care nu e doar litere, cifre, spații și „-” lipsește; o țară care nu e
     * un cod de două litere devine TARA_IMPLICITA. Gol fără strada sau fără localitate (Google n-ar avea o adresă).
     *
     * @param array<string, mixed> $campuri
     * @return array<string, string>
     */
    public static function adresa(array $campuri): array
    {
        $nod = ['@type' => 'PostalAddress'];
        foreach (array_keys(self::LUNGIMI_ADRESA) as $camp) {
            $valoare = self::campAdresa($camp, (string) ($campuri[$camp] ?? ''));
            if ($camp === 'addressCountry' && $valoare === '') {
                $valoare = self::TARA_IMPLICITA;
            }
            if ($valoare !== '') {
                $nod[$camp] = $valoare;
            }
        }
        if (!isset($nod['streetAddress'], $nod['addressLocality'])) {
            return [];
        }
        return $nod;
    }

    /**
     * Un câmp al adresei, curățat ca în JSON-LD (aceeași regulă la salvarea din admin): text simplu, tăiat la lungimea lui; codul
     * poștal doar litere, cifre, spații și „-”; țara un cod de două litere, cu majuscule. Gol = nevalid sau necompletat.
     */
    public static function campAdresa(string $camp, string $valoare): string
    {
        $maxim = self::LUNGIMI_ADRESA[$camp] ?? 0;
        if ($maxim === 0) {
            return '';
        }
        if ($camp === 'addressCountry') {
            $tara = strtoupper(trim($valoare));
            return preg_match('/^[A-Z]{2}$/', $tara) === 1 ? $tara : '';
        }
        if ($camp === 'postalCode') {
            $cod = trim((string) preg_replace('/\s+/u', ' ', $valoare));
            return preg_match('/^[A-Za-z0-9][A-Za-z0-9 -]{0,11}$/', $cod) === 1 ? $cod : '';
        }
        return self::text($valoare, $maxim);
    }

    /** Câmpurile adresei din setări (SETARI_ADRESA), pentru adresa() / organizatie(). @return array<string, string> */
    public static function adresaDinSetari(array $setari): array
    {
        return [
            'streetAddress' => (string) ($setari['seo_adresa_strada'] ?? ''),
            'addressLocality' => (string) ($setari['seo_adresa_localitate'] ?? ''),
            'addressRegion' => (string) ($setari['seo_adresa_judet'] ?? ''),
            'postalCode' => (string) ($setari['seo_adresa_cod_postal'] ?? ''),
            'addressCountry' => (string) ($setari['seo_adresa_tara'] ?? ''),
        ];
    }

    /**
     * Tipul firmei pentru Google: cel ales în admin (SETARE_TIP, unul din TIPURI_ORGANIZATIE), altfel cel din pachet
     * (seo.json → organizatie.tip, dat aici), altfel Organization (organizatie() îl pune pe orice tip necunoscut).
     */
    public static function tipOrganizatie(array $setari, string $tipPachet): string
    {
        $ales = trim((string) ($setari['seo_organizatie_tip'] ?? ''));
        return in_array($ales, self::TIPURI_ORGANIZATIE, true) ? $ales : $tipPachet;
    }

    /**
     * Un articol de blog (WP-39, BV-B5): BlogPosting cu titlul, data publicării și a ultimei schimbări (ISO 8601, cu fusul
     * orar), autorul (persoana din Blog → Autori, altfel firma), poza (absolută), descrierea și firma care publică (numele,
     * logo-ul dacă există). Gol fără titlu sau fără dată de publicare.
     *
     * @param array{url: string, titlu: string, publicat: string, modificat?: string, autor?: string, autor_url?: string,
     *              imagini?: list<string>, descriere?: string, firma: string, logo?: string} $a
     */
    public static function articol(array $a): array
    {
        $titlu = self::text((string) ($a['titlu'] ?? ''), 110);
        $publicat = self::dataIso((string) ($a['publicat'] ?? ''));
        if ($titlu === '' || $publicat === '') {
            return [];
        }
        $url = (string) ($a['url'] ?? '');
        $firma = self::text((string) ($a['firma'] ?? ''), 200);
        $nod = [
            '@type' => 'BlogPosting',
            '@id' => $url . '#article',
            'mainEntityOfPage' => $url,
            'headline' => $titlu,
            'datePublished' => $publicat,
            'dateModified' => self::dataIso((string) ($a['modificat'] ?? '')) ?: $publicat,
        ];
        $autor = self::text((string) ($a['autor'] ?? ''), 200);
        if ($autor !== '') {
            $nod['author'] = ['@type' => 'Person', 'name' => $autor];
            if (trim((string) ($a['autor_url'] ?? '')) !== '') {
                $nod['author']['url'] = trim((string) $a['autor_url']);
            }
        } elseif ($firma !== '') {
            $nod['author'] = ['@type' => 'Organization', 'name' => $firma];
        }
        $imagini = array_values(array_unique(array_filter(array_map('strval', (array) ($a['imagini'] ?? [])))));
        if ($imagini !== []) {
            $nod['image'] = array_slice($imagini, 0, 5);
        }
        $descriere = self::text((string) ($a['descriere'] ?? ''), 300);
        if ($descriere !== '') {
            $nod['description'] = $descriere;
        }
        if ($firma !== '') {
            $nod['publisher'] = ['@type' => 'Organization', 'name' => $firma];
            if (trim((string) ($a['logo'] ?? '')) !== '') {
                $nod['publisher']['logo'] = ['@type' => 'ImageObject', 'url' => trim((string) $a['logo'])];
            }
        }
        return $nod;
    }

    /**
     * Un eveniment (WP-39, VT-S1: articolele cu dată de eveniment): Event cu numele, începutul (și sfârșitul), locul (un
     * Place cu adresa scrisă în articol, ca text), pagina, poza, descrierea și, cu preț, oferta (RON, linkul biletelor).
     * Google cere locul: fără loc, nimic. Un articol doar pentru membri nu ajunge aici (pagina lui nu are date structurate).
     *
     * @param array{url: string, nume: string, inceput: string, sfarsit?: string, loc?: string, imagini?: list<string>,
     *              descriere?: string, pret?: ?float, bilete?: string, organizator?: string} $e
     */
    public static function eveniment(array $e): array
    {
        $nume = self::text((string) ($e['nume'] ?? ''), 200);
        $inceput = self::dataIso((string) ($e['inceput'] ?? ''));
        $loc = self::text((string) ($e['loc'] ?? ''), 300);
        if ($nume === '' || $inceput === '' || $loc === '') {
            return [];
        }
        $url = (string) ($e['url'] ?? '');
        $nod = [
            '@type' => 'Event',
            '@id' => $url . '#event',
            'name' => $nume,
            'startDate' => $inceput,
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'eventStatus' => 'https://schema.org/EventScheduled',
            'location' => ['@type' => 'Place', 'name' => $loc, 'address' => $loc],
            'url' => $url,
        ];
        $sfarsit = self::dataIso((string) ($e['sfarsit'] ?? ''));
        if ($sfarsit !== '' && $sfarsit >= $inceput) {
            $nod['endDate'] = $sfarsit;
        }
        $imagini = array_values(array_unique(array_filter(array_map('strval', (array) ($e['imagini'] ?? [])))));
        if ($imagini !== []) {
            $nod['image'] = array_slice($imagini, 0, 5);
        }
        $descriere = self::text((string) ($e['descriere'] ?? ''), 300);
        if ($descriere !== '') {
            $nod['description'] = $descriere;
        }
        $organizator = self::text((string) ($e['organizator'] ?? ''), 200);
        if ($organizator !== '') {
            $nod['organizer'] = ['@type' => 'Organization', 'name' => $organizator];
        }
        $pret = $e['pret'] ?? null;
        if ($pret !== null && is_numeric($pret) && (float) $pret >= 0) {
            $nod['offers'] = [
                '@type' => 'Offer',
                'price' => number_format((float) $pret, 2, '.', ''),
                'priceCurrency' => 'RON',
                'url' => trim((string) ($e['bilete'] ?? '')) !== '' ? trim((string) $e['bilete']) : $url,
                'availability' => 'https://schema.org/InStock',
            ];
        }
        return $nod;
    }

    /**
     * O listă de pagini (WP-39, B4): ItemList cu adresele elementelor afișate (produsele unei categorii, ale magazinului,
     * ale unei mărci sau etichete; articolele blogului), în ordinea din pagină, cel mult 50. Gol fără elemente.
     *
     * @param list<string> $adrese
     */
    public static function lista(array $adrese, string $nume = ''): array
    {
        $elemente = [];
        $pozitie = 1;
        foreach (array_slice(array_values(array_unique(array_filter(array_map('strval', $adrese)))), 0, 50) as $adresa) {
            $elemente[] = ['@type' => 'ListItem', 'position' => $pozitie++, 'url' => $adresa];
        }
        if ($elemente === []) {
            return [];
        }
        $nod = ['@type' => 'ItemList', 'itemListElement' => $elemente, 'numberOfItems' => count($elemente)];
        $nume = self::text($nume, 200);
        if ($nume !== '') {
            $nod = ['@type' => 'ItemList', 'name' => $nume] + $nod;
        }
        return $nod;
    }

    /** O dată din bază („2026-10-31 09:00:00”) ca ISO 8601 cu fusul orar al aplicației; gol dacă nu e o dată. */
    public static function dataIso(string $data): string
    {
        $data = trim($data);
        if ($data === '' || str_starts_with($data, '0000')) {
            return '';
        }
        // Doar ziua (o coloană DATE, de exemplu începutul unui eveniment): rămâne doar ziua, fără oră inventată.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) === 1) {
            return $data;
        }
        $ts = strtotime($data);
        return $ts === false ? '' : date('c', $ts);
    }

    public static function site(string $nume, string $baseUrl): array
    {
        $baza = rtrim($baseUrl, '/');
        return [
            '@type' => 'WebSite',
            '@id' => $baza . '/#website',
            'name' => self::text($nume, 200),
            'url' => $baza . '/',
            'inLanguage' => 'ro-RO',
            'publisher' => ['@id' => $baza . '/#organization'],
        ];
    }

    /**
     * Profilurile sociale reale din HTML-ul antetului și subsolului (linkuri
     * spre Facebook, Instagram etc. cu un cont după domeniu).
     *
     * @return list<string>
     */
    public static function profiluriSociale(string $html): array
    {
        $profiluri = [];
        if (preg_match_all('#href\s*=\s*["\'](https?://[^"\'\s]+)["\']#i', $html, $m) < 1) {
            return [];
        }
        foreach ($m[1] as $href) {
            $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $parti = parse_url($href);
            if (!is_array($parti)) {
                continue;
            }
            $gazda = strtolower((string) ($parti['host'] ?? ''));
            $gazda = (string) preg_replace('/^(www\.|m\.)/', '', $gazda);
            if (!in_array($gazda, ['facebook.com', 'instagram.com', 'tiktok.com', 'youtube.com', 'x.com', 'twitter.com', 'linkedin.com', 'pinterest.com'], true)) {
                continue;
            }
            $cale = trim((string) ($parti['path'] ?? ''), '/');
            // „facebook.com/”, „facebook.com/sharer…” sau „x.com/intent…” nu sunt profiluri.
            if ($cale === '' || preg_match('#^(sharer|share|intent|home|login|watch|hashtag|search|explore|plugins|dialog)\b#i', $cale) === 1) {
                continue;
            }
            $profiluri[] = $href;
        }
        return array_values(array_unique($profiluri));
    }

    /** HTML → text simplu: fără etichete, entități decodate, spații strânse, tăiat la cuvânt. */
    public static function text(string $html, int $maxim): string
    {
        $text = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html);
        $text = (string) preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', ' ', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) > $maxim) {
            $text = mb_substr($text, 0, $maxim);
            $spatiu = mb_strrpos($text, ' ');
            if ($spatiu !== false && $spatiu > $maxim * 0.6) {
                $text = mb_substr($text, 0, $spatiu);
            }
            $text = rtrim($text, " ,;:-–—|") . '…';
        }
        return $text;
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Refuzurile de validare ale ERP-ului (400), spuse în română, cu numele câmpului din comandă.
 *
 * ERP-ul (NestJS, class-validator) răspunde la o comandă cu date greșite cu o listă de mesaje în engleză, cu
 * numele tehnic al câmpului: „firmaRegCom must be shorter than or equal to 40 characters”. Până în decembrie 2026
 * mesajul ajungea așa în Admin → Comenzi, iar cine lucra comenzile nu știa ce să corecteze (o comandă Bioscem
 * plătită cu cardul a rămas pe dinafară). Acum fiecare mesaj cunoscut devine „Reg. Comerțului (J): prea lung, cel
 * mult 40 de caractere”; unul necunoscut rămâne cum a venit, ca nimic să nu se piardă.
 *
 * Formele sunt cele ale class-validator 0.14 (versiunea din ERP), luate din răspunsurile reale ale ERP-ului:
 * `tools/dev/test-erp-mesaje.php` le are pe toate, cu răspunsul ERP-ului copiat.
 */
final class ErpMesajeValidare
{
    /** Câmpurile comenzii trimise în ERP (`ErpSync`), cu numele din adminul magazinului. */
    private const CAMPURI = [
        'numarSite' => 'Numărul comenzii',
        'dataComanda' => 'Data comenzii',
        'clientNume' => 'Numele clientului',
        'clientEmail' => 'Emailul clientului',
        'clientTelefon' => 'Telefonul clientului',
        'esteFirma' => 'Bifa „Persoană juridică”',
        'firmaDenumire' => 'Denumirea firmei',
        'firmaCui' => 'CUI / Cod fiscal',
        'firmaRegCom' => 'Reg. Comerțului (J)',
        'facturareAdresa' => 'Adresa de facturare',
        'facturareOras' => 'Localitatea de facturare',
        'facturareJudet' => 'Județul de facturare',
        'facturareCodPostal' => 'Codul poștal de facturare',
        'livrareNume' => 'Numele de pe livrare',
        'livrareAdresa' => 'Adresa de livrare',
        'livrareOras' => 'Localitatea de livrare',
        'livrareJudet' => 'Județul de livrare',
        'livrareCodPostal' => 'Codul poștal de livrare',
        'livrareTara' => 'Țara de livrare',
        'transport' => 'Transportul',
        'cuponCod' => 'Codul cuponului',
        'discountCupon' => 'Reducerea din cupon',
        'discountManual' => 'Reducerea manuală',
        'motivDiscountManual' => 'Motivul reducerii manuale',
        'puncteFolosite' => 'Punctele folosite',
        'discountPuncte' => 'Reducerea din puncte',
        'total' => 'Totalul comenzii',
        'metodaPlata' => 'Metoda de plată',
        'platit' => 'Starea plății',
        'sumaIncasata' => 'Suma încasată',
        'observatii' => 'Observațiile clientului',
        'observatiiInterne' => 'Nota internă',
        'ridicarePersonala' => 'Ridicarea de la sediu',
        'ridicareAdresa' => 'Adresa de ridicare',
        'linii' => 'Produsele comenzii',
        'motiv' => 'Motivul',
        'awb' => 'AWB-ul',
    ];

    /** Câmpurile unui produs din comandă (`linii.N.…`). */
    private const CAMPURI_LINIE = [
        'sku' => 'codul (SKU)',
        'denumire' => 'denumirea',
        'cantitate' => 'cantitatea',
        'pretUnitar' => 'prețul',
        'tvaInclus' => 'bifa „cu TVA”',
        'cotaTva' => 'cota de TVA',
        'cadou' => 'bifa „cadou”',
        'faraMiscareStoc' => 'bifa „pachet cu stoc din produsele lui”',
        'parinteLinie' => 'legătura cu pachetul',
    ];

    /**
     * Toate mesajele unui refuz, traduse, fără repetări, despărțite prin „; ”.
     *
     * @param list<mixed> $mesaje
     */
    public static function traduceToate(array $mesaje): string
    {
        $traduse = [];
        foreach ($mesaje as $mesaj) {
            $text = self::traduce(is_scalar($mesaj) ? (string) $mesaj : '');
            if ($text !== '' && !in_array($text, $traduse, true)) {
                $traduse[] = $text;
            }
        }
        return implode('; ', $traduse);
    }

    /** Un singur mesaj: tradus, dacă forma lui e cunoscută; altfel, cum a venit. */
    public static function traduce(string $mesaj): string
    {
        $mesaj = trim($mesaj);
        if ($mesaj === '') {
            return '';
        }

        // „each value in nested property linii must be either object or array”: lista produselor stricată.
        if (preg_match('/^each value in nested property (\S+) must be either object or array$/', $mesaj, $m) === 1) {
            return self::eticheta($m[1]) . ': lista nu e bună';
        }
        // „property foo should not exist” (doar cu forbidNonWhitelisted, pe care ERP-ul nu-l pornește azi).
        if (preg_match('/^property (\S+) should not exist$/', $mesaj, $m) === 1) {
            return self::eticheta($m[1]) . ': ERP-ul nu cunoaște câmpul';
        }

        // Restul încep cu numele câmpului („linii.0.pretUnitar must not be less than 0”). Un câmp cunoscut își ia
        // eticheta și când forma regulii e necunoscută (atunci restul rămâne în engleză, dar se știe ce câmp e).
        $areCamp = preg_match('/^([A-Za-z_][A-Za-z0-9_]*(?:\.\d+\.[A-Za-z_][A-Za-z0-9_]*)?) (.+)$/s', $mesaj, $m) === 1;
        if ($areCamp && self::campCunoscut($m[1])) {
            return self::cuEticheta(self::eticheta($m[1]), self::regula($m[2]) ?? (': ' . $m[2]));
        }

        // Un câmp pe care nu-l știm, cu o regulă cunoscută: „Câmpul „foo”: trebuie să fie text”.
        if ($areCamp && ($tradus = self::regula($m[2])) !== null) {
            return self::cuEticheta(self::eticheta($m[1]), $tradus);
        }

        // Mesaj scris de ERP în română pe o linie a comenzii: „linii.0.SKU-ul liniei este obligatoriu”.
        if (preg_match('/^linii\.(\d+)\.(.+)$/su', $mesaj, $n) === 1) {
            return 'Produsul ' . ((int) $n[1] + 1) . ': ' . $n[2];
        }

        // Orice altceva (un mesaj al ERP-ului scris în română, o formă nouă): cum a venit.
        return $mesaj;
    }

    private static function campCunoscut(string $camp): bool
    {
        if (preg_match('/^linii\.\d+\.([A-Za-z_][A-Za-z0-9_]*)$/', $camp, $m) === 1) {
            return isset(self::CAMPURI_LINIE[$m[1]]);
        }
        return isset(self::CAMPURI[$camp]);
    }

    /**
     * Partea de după numele câmpului, tradusă; null pentru o formă necunoscută. Începe cu „:” (o explicație) sau
     * cu un verb („lipsește”), ca eticheta să se lege firesc de ea (vezi cuEticheta).
     */
    private static function regula(string $rest): ?string
    {
        if (preg_match('/^must be shorter than or equal to (\d+) characters?$/', $rest, $m) === 1) {
            return ': prea lung, cel mult ' . self::cate((int) $m[1], 'caracter', 'caractere');
        }
        if (preg_match('/^must be longer than or equal to (\d+) characters?$/', $rest, $m) === 1) {
            return (int) $m[1] <= 1 ? 'lipsește' : ': prea scurt, cel puțin ' . self::cate((int) $m[1], 'caracter', 'caractere');
        }
        if ($rest === 'should not be empty') {
            return 'lipsește';
        }
        if ($rest === 'must be a string') {
            return ': trebuie să fie text';
        }
        if ($rest === 'must be a boolean value') {
            return ': trebuie să fie „da” sau „nu”';
        }
        if ($rest === 'must be a number conforming to the specified constraints') {
            return ': trebuie să fie un număr';
        }
        if ($rest === 'must be an integer number') {
            return ': trebuie să fie un număr întreg';
        }
        // „sub” și „peste”, nu „mai mic de”: eticheta poate fi și la feminin („Suma încasată”, „cota de TVA”).
        if (preg_match('/^must not be less than (-?[\d.]+)$/', $rest, $m) === 1) {
            return ': nu poate fi sub ' . self::numar($m[1]);
        }
        if (preg_match('/^must not be greater than (-?[\d.]+)$/', $rest, $m) === 1) {
            return ': nu poate fi peste ' . self::numar($m[1]);
        }
        if (preg_match('/^must be one of the following values: (.*)$/s', $rest, $m) === 1) {
            return ': valoare necunoscută pentru ERP (acceptă: ' . trim($m[1]) . ')';
        }
        if ($rest === 'must be an array') {
            return ': lipsesc sau nu sunt o listă';
        }
        if ($rest === 'must be an email') {
            return ': nu e o adresă de email';
        }
        if ($rest === 'must be a valid ISO 8601 date string') {
            return ': nu e o dată';
        }
        return null;
    }

    private static function cuEticheta(string $eticheta, string $tradus): string
    {
        return str_starts_with($tradus, ':') ? $eticheta . $tradus : $eticheta . ' ' . $tradus;
    }

    /** „firmaRegCom” → „Reg. Comerțului (J)”; „linii.0.pretUnitar” → „Produsul 1, prețul”. */
    private static function eticheta(string $camp): string
    {
        if (preg_match('/^linii\.(\d+)\.([A-Za-z_][A-Za-z0-9_]*)$/', $camp, $m) === 1) {
            $campLinie = self::CAMPURI_LINIE[$m[2]] ?? ('câmpul „' . $m[2] . '”');
            return 'Produsul ' . ((int) $m[1] + 1) . ', ' . $campLinie;
        }
        return self::CAMPURI[$camp] ?? ('Câmpul „' . $camp . '”');
    }

    /** „40 de caractere”, „12 caractere”, „1 caracter”: cu „de” de la 20 în sus (și la sute întregi). */
    private static function cate(int $n, string $unu, string $multe): string
    {
        if ($n === 1) {
            return '1 ' . $unu;
        }
        $rest = $n % 100;
        return $n . (($rest >= 20 || ($rest === 0 && $n > 0)) ? ' de ' : ' ') . $multe;
    }

    /** „0.0001” → „0,0001”: virgula românească. */
    private static function numar(string $valoare): string
    {
        return str_replace('.', ',', $valoare);
    }
}

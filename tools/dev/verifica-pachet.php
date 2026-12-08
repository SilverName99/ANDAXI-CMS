<?php

declare(strict_types=1);

/**
 * Verificarea pachetelor de date ale site-urilor (formatul: docs/PACHETE.md; WP-13, DB-01). Rulează în testul de fum
 * (tools/dev/smoke.sh, pasul 1) și deci în porțile G-smoke și G-php: un pachet greșit nu ajunge pe un server.
 *
 *   tools/dev/php.sh tools/dev/verifica-pachet.php                         # toate: site-uri/*, tools/dev/site-demo, tools/dev/site-demo-tema
 *   tools/dev/php.sh tools/dev/verifica-pachet.php site-uri/bioscem        # doar unele
 *   tools/dev/php.sh tools/dev/verifica-pachet.php --actualizeaza-manifest # după o schimbare într-un pachet: rescrie pachet.json
 *   tools/dev/php.sh tools/dev/verifica-pachet.php --autotest              # verificarea însăși: fiecare greșeală plantată e prinsă
 *
 * Ce verifică, în fiecare pachet:
 *  1. Fișierele, după locul lor (docs/PACHETE.md, „Ce poate conține un pachet”): în rădăcină doar .json și .md (unul
 *     necunoscut doar ATENȚIE); în tema/ doar tema.json și blocuri .css; în tema/public/ imagini (svg, png, jpg, jpeg,
 *     webp, gif, avif, ico), fonturi woff2, .css și doar scripturile declarate în tema.json → js_final; în public/
 *     (fișiere la o adresă fixă, copiate peste public/ la adoptare) doar imagini, niciuna peste un fișier al nucleului,
 *     în uploads/ sau în tema/; continut/ (GR-20) încă nu face parte din format; privat/ (ignorat de git) doar .json.
 *     Nicăieri PHP (.php, .phtml, .phar …), .htaccess, fișiere ascunse, legături simbolice sau fișiere peste 1 MB.
 *  2. Conținutul: fiecare .json e un obiect JSON valid; .md și .css sunt UTF-8; un .css nu are „</style”, niciun @import
 *     și nicio adresă spre alt server în url(), src() sau într-un șir (image-set), citit ca de browser: fără comentarii,
 *     cu escape-urile decodate (adresa IP a vizitatorului ar pleca la un terț; css_incarcare_externa), și nici
 *     „javascript:”/expression();
 *     fiecare .svg trece de lista albă din App\Support\SvgSigur.
 *     setari-inghetate.json (și corecturile -<N>) se citește ca la runner-ul migrărilor (App\Support\Migrari\Inghetare)
 *     și e a site-ului pachetului; conținutul îl verifică tools/inghetare/verifica-inghetare.php.
 *  3. tema/tema.json: App\Support\Tema::valideaza (cheile, tipurile, adresele, fișierele lor din pachet, iconițele prin
 *     SvgSigur::fragment, blocurile css_inline fără „</style”); un bloc .css din tema/ nefolosit e ATENȚIE.
 *  4. pachet.json (App\Support\PachetSite::verifica): formatul 1, site-ul (numele dosarului pentru site-uri/<site>),
 *     exact fișierele pachetului cu sha256-ul lor, fișierele obligatorii prezente.
 *  5. site-uri/<site>/ce-se-schimba.md există (ce vede altfel clientul la trecerea pe codul comun; G-m4).
 *
 * Cod de ieșire: 0 = niciun pachet cu probleme; 1 = probleme (listate); 2 = argument greșit.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$radacina = (string) realpath(dirname(__DIR__, 2));
require_once $radacina . '/bootstrap.php';

use App\Support\ImportWordPress\ImportWordPress;
use App\Support\Migrari\Eroare;
use App\Support\Migrari\Inghetare;
use App\Support\PachetSite;
use App\Support\PozeOptimizate;
use App\Support\SvgSigur;
use App\Support\Tema;

const MARIME_MAXIMA = 1048576;
const IMAGINI = ['svg', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'avif', 'ico'];
const FISIERE_RADACINA = [
    'README.md' => 'notele pachetului (nu le citește codul)',
    'ce-se-schimba.md' => 'ce vede altfel clientul la trecerea pe codul comun',
    'redirecturi.json' => 'adresele vechi ale site-ului (SeoRedirects)',
    'seo.json' => 'regulile SEO ale site-ului (DateSite::seo)',
    'site.json' => 'constantele tehnice ale site-ului (DateSite::site)',
    'setari-inghetate.json' => 'înghețarea setărilor, aplicată o dată la adoptare',
    'migrari.json' => 'parametrii migrărilor știuți doar de site',
    'pluginuri.json' => 'copia contractului (doar pentru unelte)',
    'seo-texte.json' => 'textele Google scrise de mână (scripts/seo-texte.php)',
    'avertismente-produse.json' => 'avertismentele produselor (scripts/avertisment-produse.php)',
    'seo-continut.json' => 'conținutul schimbat o dată: produse redenumite, linkuri din texte (scripts/seo-continut.php)',
    'poze-optimizate.json' => 'pozele mari afișate din fișiere noi (PozeOptimizate; fișierele în public/)',
    'import-wordpress.json' => 'regulile importului WordPress (App\\Support\\ImportWordPress, ImportWordPress::valideazaReguli)',
    'wp-compat.json' => 'stratul de adrese al unui site mutat de pe WordPress (App\\Support\\WpCompat, WpCompat::valideaza)',
    'stripe-aspect.json' => 'opțiunile Stripe.js ale checkout-ului unui site WooCommerce mutat: appearance și fonts (pista H, docs/MAGAZIN-WC.md)',
    'paritate.exemplu.json' => 'forma lui privat/paritate.json, cu valori inventate (comparația site vechi – site nou, pista N; nu-l citește codul)',
];

$argumente = array_slice($argv, 1);
$actualizeaza = in_array('--actualizeaza-manifest', $argumente, true);
$autotest = in_array('--autotest', $argumente, true);
$dosare = [];
foreach ($argumente as $argument) {
    if (str_starts_with($argument, '--')) {
        if (!in_array($argument, ['--actualizeaza-manifest', '--autotest'], true)) {
            fwrite(STDERR, "argument necunoscut: $argument (vezi începutul fișierului)\n");
            exit(2);
        }
        continue;
    }
    $cale = $argument[0] === '/' ? $argument : $radacina . '/' . $argument;
    if (!is_dir($cale)) {
        fwrite(STDERR, "nu e un dosar: $argument\n");
        exit(2);
    }
    $dosare[] = rtrim((string) realpath($cale), '/');
}
if ($dosare === [] && !$autotest) {
    foreach (glob($radacina . '/site-uri/*', GLOB_ONLYDIR) ?: [] as $dosar) {
        $dosare[] = $dosar;
    }
    $dosare[] = $radacina . '/tools/dev/site-demo';
    $dosare[] = $radacina . '/tools/dev/site-demo-tema';
}

/** Fișierele nucleului din public/ (din git): un fișier al unui pachet nu are voie să le acopere. */
$fisiereNucleuPublic = (static function () use ($radacina): array {
    exec('git -C ' . escapeshellarg($radacina) . ' ls-files -z public 2>/dev/null', $iesire, $cod);
    $lista = [];
    foreach (explode("\0", implode("\n", $iesire)) as $fisier) {
        if (str_starts_with($fisier, 'public/')) {
            $lista[substr($fisier, strlen('public/'))] = true;
        }
    }
    return $lista;
})();

/**
 * Ce ar face o foaie de stil să ceară ceva de la alt server (adresa IP a vizitatorului ar pleca la un terț înaintea
 * acordului pentru cookie-uri): prima problemă găsită, sau null. Foaia se citește cum o citește browserul (CSS Syntax,
 * doar cât trebuie aici): comentariile se sar, iar escape-urile (`\68ttps`, `u\72l(`, `\` la capăt de rând) se decodează
 * în nume, în șiruri și în url(), deci o adresă nu se poate ascunde după ele. Se refuză:
 *  - orice `@import` (o foaie a temei se declară în tema.json → css; un `@import` al unui `data:text/css` ar putea
 *    aduce el ceva de pe alt server, nevăzut aici);
 *  - în `url(…)` și `src(…)`: o adresă cu schemă (alta decât `data:`) sau care începe cu `//`;
 *  - orice șir care începe cu `http:`, `https:` sau `//` (`image-set("https://…" 1x)` și celelalte funcții de imagine
 *    cer și șiruri simple).
 * Înainte de verificare, adresa se curăță ca la browser: fără tab-uri și linii noi, fără spațiile și caracterele de
 * control de la capete, „\” citit ca „/” (`url(\\exemplu.test/a.png)` e tot o adresă fără schemă spre alt server).
 */
function css_incarcare_externa(string $css): ?string
{
    $lungime = strlen($css);
    $i = 0;
    $hex = static fn (string $c): bool => $c !== '' && ctype_xdigit($c);
    // Un escape care începe la $i (pe „\”): caracterul lui și poziția de după el.
    $escape = static function (int $i) use ($css, $lungime, $hex): array {
        $j = $i + 1;
        if ($j >= $lungime) {
            return ['', $j];
        }
        if ($hex($css[$j])) {
            $cifre = '';
            while ($j < $lungime && strlen($cifre) < 6 && $hex($css[$j])) {
                $cifre .= $css[$j++];
            }
            if ($j < $lungime && $css[$j] === "\r" && ($css[$j + 1] ?? '') === "\n") {
                $j += 2;
            } elseif ($j < $lungime && strpbrk($css[$j], " \t\n\r\f") !== false) {
                $j++;
            }
            $cod = (int) hexdec($cifre);
            return [($cod === 0 || $cod > 0x10FFFF || ($cod >= 0xD800 && $cod <= 0xDFFF)) ? "\u{FFFD}" : mb_chr($cod, 'UTF-8'), $j];
        }
        // Orice alt caracter (întreg, chiar dacă e UTF-8 pe mai mulți octeți).
        $lung = ord($css[$j]) >= 0xF0 ? 4 : (ord($css[$j]) >= 0xE0 ? 3 : (ord($css[$j]) >= 0xC0 ? 2 : 1));
        return [substr($css, $j, $lung), $j + $lung];
    };
    $escapeValid = static fn (int $i): bool => $css[$i] === '\\' && $i + 1 < $lungime && strpbrk($css[$i + 1], "\n\r\f") === false;
    // Un nume (identificator, cuvântul de după „@”) de la $i: textul decodat și poziția de după el.
    $nume = static function (int $i) use ($css, $lungime, $escape, $escapeValid): array {
        $text = '';
        while ($i < $lungime) {
            $c = $css[$i];
            if (ctype_alnum($c) || $c === '-' || $c === '_' || ord($c) >= 0x80) {
                $text .= $c;
                $i++;
            } elseif ($escapeValid($i)) {
                [$caracter, $i] = $escape($i);
                $text .= $caracter;
            } else {
                break;
            }
        }
        return [$text, $i];
    };
    // Un șir care începe la $i (pe ghilimea): conținutul decodat și poziția de după el.
    $sir = static function (int $i) use ($css, $lungime, $escape): array {
        $ghilimea = $css[$i++];
        $text = '';
        while ($i < $lungime) {
            $c = $css[$i];
            if ($c === $ghilimea) {
                return [$text, $i + 1];
            }
            if ($c === "\n") {
                // Șir neînchis pe rând: browserul îl aruncă.
                return [$text, $i];
            }
            if ($c === '\\') {
                if ($i + 1 < $lungime && $css[$i + 1] === "\n") {
                    $i += 2;
                    continue;
                }
                if ($i + 2 < $lungime && $css[$i + 1] === "\r" && $css[$i + 2] === "\n") {
                    $i += 3;
                    continue;
                }
                [$caracter, $i] = $escape($i);
                $text .= $caracter;
                continue;
            }
            $text .= $c;
            $i++;
        }
        return [$text, $i];
    };
    $curata = static fn (string $adresa): string => str_replace('\\', '/', trim(str_replace(["\t", "\n", "\r"], '', $adresa), " \x00..\x1F"));
    $inUrl = static function (string $adresa) use ($curata): ?string {
        $adresa = $curata($adresa);
        return preg_match('#^(//|(?!data:)[a-z][a-z0-9+.\-]*:)#i', $adresa) === 1 ? 'url() spre „' . $adresa . '”' : null;
    };
    while ($i < $lungime) {
        $c = $css[$i];
        if ($c === '/' && ($css[$i + 1] ?? '') === '*') {
            $sfarsit = strpos($css, '*/', $i + 2);
            $i = $sfarsit === false ? $lungime : $sfarsit + 2;
            continue;
        }
        if ($c === '"' || $c === "'") {
            [$text, $i] = $sir($i);
            if (preg_match('#^(//|https?:)#i', $curata($text)) === 1) {
                return 'șirul „' . $curata($text) . '” (o adresă de pe alt server)';
            }
            continue;
        }
        if ($c === '@') {
            [$text, $i] = $nume($i + 1);
            if (strtolower($text) === 'import') {
                return '@import (o foaie a temei se declară în tema.json → css)';
            }
            continue;
        }
        if (ctype_alnum($c) || $c === '-' || $c === '_' || ord($c) >= 0x80 || $escapeValid($i)) {
            [$text, $dupa] = $nume($i);
            // Mereu înainte (un nume citește cel puțin un caracter; altfel bucla n-ar mai ieși).
            $i = max($dupa, $i + 1);
            if (($css[$i] ?? '') !== '(' || !in_array(strtolower($text), ['url', 'src'], true)) {
                continue;
            }
            $i++;
            while ($i < $lungime && strpbrk($css[$i], " \t\n\r\f") !== false) {
                $i++;
            }
            if ($i < $lungime && ($css[$i] === '"' || $css[$i] === "'")) {
                [$adresa, $i] = $sir($i);
            } else {
                // Adresa fără ghilimele: până la „)” sau un spațiu, cu escape-urile decodate.
                $adresa = '';
                while ($i < $lungime && $css[$i] !== ')' && strpbrk($css[$i], " \t\n\r\f") === false) {
                    if ($escapeValid($i)) {
                        [$caracter, $i] = $escape($i);
                        $adresa .= $caracter;
                    } else {
                        $adresa .= $css[$i++];
                    }
                }
            }
            $problema = $inUrl($adresa);
            if ($problema !== null) {
                return $problema;
            }
            continue;
        }
        $i++;
    }
    return null;
}

/**
 * Problemele din poze-optimizate.json al unui pachet (gol = bun): „marimi_de_pe” = „disc”, „poze” un obiect nevid; fiecare
 * cheie o poză din /uploads/ (cale din site, cu extensie de imagine), fiecare „noua” un .webp din public/ al pachetului (un
 * WebP adevărat, mai mic decât poza veche, folosit o singură dată), fiecare „octeti” un întreg pozitiv.
 *
 * @return list<string>
 */
function problemePozeOptimizate(string $dosar): array
{
    $date = json_decode((string) @file_get_contents($dosar . '/' . PozeOptimizate::FISIER), true);
    if (!is_array($date)) {
        return ['nu e un obiect JSON valid'];
    }
    $probleme = [];
    if (($date['marimi_de_pe'] ?? null) !== 'disc') {
        $probleme[] = '„marimi_de_pe” trebuie să fie „disc”: mărimea fiecărei poze vechi se ia pe server, cu stat -c %s, '
            . 'niciodată dintr-o descărcare (CDN-ul trimite alți octeți și atunci nicio poză nu trece pe WebP; Bioscem 070e1af)';
    }
    $poze = $date['poze'] ?? null;
    if (!is_array($poze) || $poze === [] || array_is_list($poze)) {
        return array_merge($probleme, ['„poze” trebuie să fie un obiect nevid: {"/uploads/…": {"noua": "/assets/img/…webp", "octeti": N}}']);
    }
    $folosite = [];
    foreach ($poze as $veche => $rand) {
        $veche = (string) $veche;
        $noua = is_array($rand) ? ($rand['noua'] ?? null) : null;
        $octeti = is_array($rand) ? ($rand['octeti'] ?? null) : null;
        if (!PozeOptimizate::caleBuna($veche) || !str_starts_with($veche, '/uploads/')
            || !in_array(strtolower(pathinfo($veche, PATHINFO_EXTENSION)), IMAGINI, true)) {
            $probleme[] = $veche . ': poza veche trebuie să fie o imagine din /uploads/ (cale din site, fără parametri)';
            continue;
        }
        if (!is_int($octeti) || $octeti < 1) {
            $probleme[] = $veche . ': „octeti” trebuie să fie mărimea pozei de pe disc, un număr întreg pozitiv';
        }
        if (!is_string($noua) || !PozeOptimizate::caleBuna($noua) || strtolower(pathinfo($noua, PATHINFO_EXTENSION)) !== 'webp') {
            $probleme[] = $veche . ': „noua” trebuie să fie calea unui .webp al pachetului (de exemplu /assets/img/optimizate/<nume>.webp)';
            continue;
        }
        if (isset($folosite[$noua])) {
            $probleme[] = $veche . ': ' . $noua . ' e deja poza nouă a lui ' . $folosite[$noua];
        }
        $folosite[$noua] = $veche;
        $fisier = $dosar . '/public' . $noua;
        if (!is_file($fisier)) {
            $probleme[] = $veche . ': fișierul nou lipsește din pachet (public' . $noua . ')';
            continue;
        }
        $info = @getimagesize($fisier);
        if (!is_array($info) || ($info[2] ?? null) !== IMAGETYPE_WEBP) {
            $probleme[] = $veche . ': public' . $noua . ' nu e o poză WebP';
        }
        if (is_int($octeti) && $octeti > 0 && (int) filesize($fisier) >= $octeti) {
            $probleme[] = $veche . ': public' . $noua . ' (' . (int) filesize($fisier) . ' octeți) nu e mai mic decât poza veche (' . $octeti . ')';
        }
    }
    return $probleme;
}

/** Al cui site e pachetul: numele dosarului pentru site-uri/<site>, null (oricare) pentru pachetele de dezvoltare. */
$siteAsteptat = static function (string $dosar) use ($radacina): ?string {
    return str_starts_with($dosar, $radacina . '/site-uri/') ? basename($dosar) : null;
};

/**
 * @return array{probleme: list<string>, atentionari: list<string>, fisiere: int}
 */
$verificaPachet = static function (string $dosar, ?string $site, bool $alUnuiClient) use ($fisiereNucleuPublic): array {
    $probleme = [];
    $atentionari = [];
    $fisiere = PachetSite::fisiere($dosar);
    $utf8 = static fn (string $text): bool => preg_match('//u', $text) === 1;

    // 3. tema.json întâi: lista js_final spune ce scripturi sunt voie în tema/public/.
    $scripturiDeclarate = [];
    $blocuriFolosite = [];
    if (is_file($dosar . '/' . Tema::FISIER)) {
        $brut = json_decode((string) file_get_contents($dosar . '/' . Tema::FISIER), true);
        if (!is_array($brut)) {
            $probleme[] = Tema::FISIER . ': nu e JSON valid';
        } else {
            [$valori, $problemeTema] = Tema::valideaza($brut, $dosar, true);
            foreach ($problemeTema as $problema) {
                $probleme[] = Tema::FISIER . ': ' . $problema;
            }
            foreach ((array) ($brut['js_final'] ?? []) as $adresa) {
                $relativ = is_string($adresa) ? Tema::relativTema($adresa, 'js') : null;
                if ($relativ !== null) {
                    $scripturiDeclarate['tema/public/' . $relativ] = true;
                }
            }
            $blocuriFolosite = array_flip(array_map(static fn ($f): string => 'tema/' . $f, array_values((array) $valori['css_inline'])));
        }
    }

    // 1, 2. Fiecare fișier, după locul lui.
    foreach ($fisiere as $relativ) {
        $cale = $dosar . '/' . $relativ;
        $parti = explode('/', $relativ);
        $extensie = strtolower(pathinfo($relativ, PATHINFO_EXTENSION));
        if (is_link($cale)) {
            $probleme[] = $relativ . ': legătură simbolică (un pachet are doar fișiere adevărate)';
            continue;
        }
        if (preg_match('/\.(php\d?|phtml|phar|phps|pht|inc|cgi|pl|py|sh)$/i', $relativ) === 1 || preg_match('/(^|\/)\.?htaccess$|\.user\.ini$/i', $relativ) === 1) {
            $probleme[] = $relativ . ': cod executabil pe server (PHP, .htaccess, scripturi): un pachet nu are voie să conțină';
            continue;
        }
        foreach ($parti as $parte) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $parte) !== 1) {
                $probleme[] = $relativ . ': nume nepermis (fișier ascuns, spațiu sau alt semn; doar litere, cifre, „.”, „-”, „_”)';
                continue 2;
            }
        }
        $marime = (int) filesize($cale);
        if ($marime > MARIME_MAXIMA) {
            $probleme[] = $relativ . ': ' . $marime . ' octeți, peste limita de 1 MB';
            continue;
        }
        $permis = false;
        if (count($parti) === 1) {
            $permis = in_array($extensie, ['json', 'md'], true);
            if ($permis && !array_key_exists($relativ, FISIERE_RADACINA) && preg_match(Inghetare::TIPAR_FISIER, $relativ) !== 1) {
                $atentionari[] = $relativ . ': fișier necunoscut în rădăcina pachetului (docs/PACHETE.md)';
            }
        } elseif ($parti[0] === 'tema' && count($parti) === 2) {
            $permis = $relativ === Tema::FISIER || $extensie === 'css';
            if ($permis && $extensie === 'css' && !isset($blocuriFolosite[$relativ])) {
                $atentionari[] = $relativ . ': bloc CSS pe care tema.json → css_inline nu-l folosește';
            }
        } elseif ($parti[0] === 'tema' && $parti[1] === 'public') {
            if ($extensie === 'js') {
                $permis = isset($scripturiDeclarate[$relativ]);
                if (!$permis) {
                    $probleme[] = $relativ . ': JavaScript nedeclarat în tema.json → js_final';
                    continue;
                }
            } else {
                $permis = in_array($extensie, array_merge(IMAGINI, ['woff2', 'css']), true);
            }
        } elseif ($parti[0] === 'public') {
            $tinta = substr($relativ, strlen('public/'));
            $permis = in_array($extensie, IMAGINI, true);
            if ($permis && (str_starts_with($tinta, 'uploads/') || str_starts_with($tinta, 'tema/'))) {
                $probleme[] = $relativ . ': public/' . $tinta . ' e locul pozelor clientului sau al temei, nu al unui fișier al pachetului';
                continue;
            }
            if ($permis && isset($fisiereNucleuPublic[$tinta])) {
                $probleme[] = $relativ . ': ar acoperi fișierul nucleului public/' . $tinta;
                continue;
            }
        } elseif ($parti[0] === PachetSite::DOSAR_PRIVAT) {
            $permis = $extensie === 'json';
        } elseif ($parti[0] === 'continut') {
            $probleme[] = $relativ . ': continut/ (conținutul de pornire al unui site nou, GR-20) încă nu face parte din format';
            continue;
        }
        if (!$permis) {
            $probleme[] = $relativ . ': tip de fișier nepermis aici (docs/PACHETE.md, „Ce poate conține un pachet”)';
            continue;
        }
        $continut = (string) file_get_contents($cale);
        if ($extensie === 'json') {
            $date = json_decode($continut, true);
            if (!is_array($date) || ($date !== [] && array_is_list($date))) {
                $probleme[] = $relativ . ': nu e un obiect JSON valid (' . json_last_error_msg() . ')';
            }
        } elseif (in_array($extensie, ['md', 'css', 'js'], true) && !$utf8($continut)) {
            $probleme[] = $relativ . ': nu e text UTF-8';
        }
        if ($extensie === 'css') {
            if (preg_match('#</style#i', $continut) === 1) {
                $probleme[] = $relativ . ': conține „</style”';
            }
            $externa = css_incarcare_externa($continut);
            if ($externa !== null) {
                $probleme[] = $relativ . ': poate încărca ceva de pe alt server: ' . $externa;
            }
            // `behavior:` e proprietatea IE care încarcă un .htc; `scroll-behavior:` (derularea lină) e CSS obișnuit.
            if (preg_match('/javascript:|expression\s*\(|(?<![\w-])behavior\s*:/i', $continut) === 1) {
                $probleme[] = $relativ . ': conține „javascript:”, expression() sau behavior';
            }
        }
        if ($extensie === 'svg') {
            $problema = SvgSigur::problemaFisier($continut);
            if ($problema !== null) {
                $probleme[] = $relativ . ': SVG nesigur (' . $problema . ')';
            }
        }
    }

    // Pozele refăcute (poze-optimizate.json, PozeOptimizate): fiecare poză veche din /uploads/ are fișierul nou al pachetului
    // (public/…, un WebP adevărat, mai mic decât ea) și mărimea ei în octeți. Mărimea se ia pe server, de pe disc (stat -c %s),
    // niciodată dintr-o descărcare: CDN-ul trimite pozele refăcute, cu alți octeți, și cu o asemenea mărime nicio poză nu trece pe
    // WebP (lecția Bioscem 070e1af). De aceea fișierul trebuie să spună „marimi_de_pe”: „disc”; pe server, scripts/diagnostic.php
    // --pachet compară fiecare mărime cu fișierul de pe disc.
    if (in_array(PozeOptimizate::FISIER, $fisiere, true)) {
        foreach (problemePozeOptimizate($dosar) as $problema) {
            $probleme[] = PozeOptimizate::FISIER . ': ' . $problema;
        }
    }

    // Recenzia 2, R3-6: referința parității unui site real stă doar în privat/paritate.json.
    if (in_array('paritate.json', $fisiere, true)) {
        $probleme[] = 'paritate.json: configurația parității unui site stă doar în privat/paritate.json (git-ignorat), nu în pachetul public';
    }

    // Regulile importului WordPress: cheile și valorile știute (ImportWordPress::REGULI), drumul capturat cu dialectul lui.
    if (in_array('import-wordpress.json', $fisiere, true)) {
        $regulileImportului = json_decode((string) @file_get_contents($dosar . '/import-wordpress.json'), true);
        foreach (ImportWordPress::valideazaReguli($regulileImportului) as $problema) {
            $probleme[] = 'import-wordpress.json: ' . $problema;
        }
        // Recenzia 2, R3-7: ce e derivat din site-ul real stă doar în privat/.
        foreach (ImportWordPress::doarPrivate(is_array($regulileImportului) ? $regulileImportului : []) as $cheie) {
            $probleme[] = 'import-wordpress.json: „' . $cheie . '” stă doar în privat/ (git-ignorat), nu în pachetul public';
        }
    }

    // Stratul de adrese WordPress: doar cheile știute, cu tipurile lor (WpCompat::valideaza); pe server un fișier stricat
    // oprește tot stratul, deci nu ajunge acolo.
    if (in_array(\App\Support\WpCompat::FISIER, $fisiere, true)) {
        $wpCompat = json_decode((string) @file_get_contents($dosar . '/' . \App\Support\WpCompat::FISIER), true);
        foreach (\App\Support\WpCompat::valideaza($wpCompat) as $problema) {
            $probleme[] = \App\Support\WpCompat::FISIER . ': ' . $problema;
        }
    }

    // Opțiunile Stripe.js ale checkout-ului (mutarea unui site WooCommerce; locul l-a pus pista A, valorile le scrie pista H): un obiect
    // cu `format` 1, `appearance` (obiect) și `fonts` (o listă de {cssSrc: https://…}); altceva nu.
    if (in_array('stripe-aspect.json', $fisiere, true)) {
        $aspect = json_decode((string) @file_get_contents($dosar . '/stripe-aspect.json'), true);
        if (!is_array($aspect) || array_is_list($aspect) && $aspect !== []) {
            $probleme[] = 'stripe-aspect.json: trebuie să fie un obiect JSON';
        } else {
            foreach (array_diff(array_keys($aspect), ['format', 'appearance', 'fonts']) as $cheie) {
                $probleme[] = 'stripe-aspect.json: cheie necunoscută „' . $cheie . '” (doar format, appearance, fonts)';
            }
            if (($aspect['format'] ?? null) !== 1) {
                $probleme[] = 'stripe-aspect.json: „format” trebuie să fie 1';
            }
            if (isset($aspect['appearance']) && (!is_array($aspect['appearance']) || array_is_list($aspect['appearance']) && $aspect['appearance'] !== [])) {
                $probleme[] = 'stripe-aspect.json: „appearance” trebuie să fie un obiect';
            }
            foreach (isset($aspect['fonts']) ? (is_array($aspect['fonts']) && array_is_list($aspect['fonts']) ? $aspect['fonts'] : [null]) : [] as $i => $font) {
                if (!is_array($font) || array_keys($font) !== ['cssSrc'] || !is_string($font['cssSrc'])
                    || preg_match('#^https://[a-z0-9.-]+/[^\s"\'<>]*$#D', $font['cssSrc']) !== 1) {
                    $probleme[] = 'stripe-aspect.json: fonts[' . $i . '] trebuie să fie {"cssSrc": "https://…"}';
                }
            }
        }
    }

    // Înghețarea setărilor (și corecturile ei, setari-inghetate-<N>.json): se citește exact ca la runner-ul migrărilor și e
    // a site-ului pachetului. Conținutul (completitudinea, datele private) îl verifică tools/inghetare/verifica-inghetare.php.
    foreach ($fisiere as $relativ) {
        if (preg_match(Inghetare::TIPAR_FISIER, $relativ) !== 1 || is_link($dosar . '/' . $relativ)) {
            continue;
        }
        try {
            $inghetare = Inghetare::dinFisier($dosar . '/' . $relativ);
            if ($site !== null && $inghetare->site() !== $site) {
                $probleme[] = $relativ . ': e înghețarea site-ului „' . $inghetare->site() . '”, nu a lui „' . $site . '”';
            }
        } catch (Eroare $e) {
            $probleme[] = $relativ . ': runner-ul migrărilor n-o citește (' . $e->getMessage() . ')';
        }
    }

    // privat/ (valorile private ale înghețării, ignorate de git, OD-49): nu intră în manifest, dar tot doar JSON, plus lista neagră
    // a igienei (`lista-neagra.txt`, text, tools/dev/lib/lista-neagra.php).
    $dosarPrivat = $dosar . '/' . PachetSite::DOSAR_PRIVAT;
    if (is_dir($dosarPrivat)) {
        foreach (PachetSite::fisiere($dosarPrivat) as $privat) {
            $cale = $dosarPrivat . '/' . $privat;
            // Recenzia 2, R3-9: fișierele private cunoscute, pe schema lor, nu doar ca JSON.
            if (!is_link($cale) && in_array($privat, ['import-wordpress.json', 'captura-structura.json', 'paritate.json'], true)) {
                foreach (problemePrivat($privat, (string) file_get_contents($cale)) as $pb) {
                    $probleme[] = PachetSite::DOSAR_PRIVAT . '/' . $privat . ': ' . $pb;
                }
                continue;
            }
            if ($privat === 'lista-neagra.txt' && !is_link($cale)) {
                if (!mb_check_encoding((string) file_get_contents($cale), 'UTF-8')) {
                    $probleme[] = PachetSite::DOSAR_PRIVAT . '/' . $privat . ': nu e UTF-8';
                }
                continue;
            }
            if (is_link($cale) || str_contains($privat, '/') || strtolower(pathinfo($privat, PATHINFO_EXTENSION)) !== 'json') {
                $probleme[] = PachetSite::DOSAR_PRIVAT . '/' . $privat . ': în privat/ stau doar fișiere .json (și lista-neagra.txt)';
            } elseif (!is_array(json_decode((string) file_get_contents($cale), true))) {
                $probleme[] = PachetSite::DOSAR_PRIVAT . '/' . $privat . ': nu e JSON valid';
            }
        }
    }

    // 4. Manifestul.
    foreach (PachetSite::verifica($dosar, $site) as $problema) {
        $probleme[] = $problema;
    }
    // 5. Ce se schimbă pentru client.
    if ($alUnuiClient && !is_file($dosar . '/ce-se-schimba.md')) {
        $probleme[] = 'ce-se-schimba.md lipsește (fiecare site existent are lista schimbărilor pe care le vede la trecerea pe codul comun)';
    }
    return ['probleme' => $probleme, 'atentionari' => $atentionari, 'fisiere' => count($fisiere)];
};

$relativ = static fn (string $dosar): string => str_starts_with($dosar, $radacina . '/') ? substr($dosar, strlen($radacina) + 1) : $dosar;

// ---------------------------------------------------------------------
// --actualizeaza-manifest
// ---------------------------------------------------------------------
if ($actualizeaza) {
    foreach ($dosare as $dosar) {
        $existent = PachetSite::manifest($dosar);
        $site = $siteAsteptat($dosar) ?? (is_string($existent['site'] ?? null) ? (string) $existent['site'] : 'demo');
        $text = PachetSite::text(PachetSite::calculeaza($dosar, $site));
        $cale = $dosar . '/' . PachetSite::MANIFEST;
        if (is_file($cale) && file_get_contents($cale) === $text) {
            echo '  la zi   ', $relativ($dosar), '/', PachetSite::MANIFEST, "\n";
            continue;
        }
        file_put_contents($cale, $text);
        echo '  scris   ', $relativ($dosar), '/', PachetSite::MANIFEST, "\n";
    }
    exit(0);
}

// ---------------------------------------------------------------------
// --autotest: fiecare greșeală plantată într-o copie a pachetului temei demo trebuie prinsă
// ---------------------------------------------------------------------
if ($autotest) {
    $temp = sys_get_temp_dir() . '/cms-verifica-pachet-' . getmypid();
    $esuate = 0;
    $trecute = 0;
    $copie = static function (string $nume) use ($temp, $radacina): string {
        $dosar = $temp . '/' . $nume;
        exec('mkdir -p ' . escapeshellarg($dosar) . ' && cp -R ' . escapeshellarg($radacina . '/tools/dev/site-demo-tema') . '/. ' . escapeshellarg($dosar));
        @unlink($dosar . '/' . PachetSite::MANIFEST);
        return $dosar;
    };
    $manifest = static function (string $dosar): void {
        file_put_contents($dosar . '/' . PachetSite::MANIFEST, PachetSite::text(PachetSite::calculeaza($dosar, 'demo')));
    };
    $caz = static function (string $eticheta, callable $planteaza, ?string $asteptat, bool $client = false, bool $faraManifest = false)
        use ($copie, $manifest, $verificaPachet, &$esuate, &$trecute): void {
        static $n = 0;
        $dosar = $copie('caz-' . (++$n));
        $planteaza($dosar);
        if (!$faraManifest) {
            $manifest($dosar);
        }
        $rez = $verificaPachet($dosar, null, $client);
        $toate = implode(' | ', $rez['probleme']);
        $ok = $asteptat === null ? $rez['probleme'] === [] : ($rez['probleme'] !== [] && str_contains($toate, $asteptat));
        if ($ok) {
            $trecute++;
            echo '  OK    ', $eticheta, $asteptat !== null ? ' → „' . $asteptat . '”' : '', "\n";
        } else {
            $esuate++;
            echo '  EȘEC  ', $eticheta, ': ', $toate !== '' ? $toate : 'nicio problemă găsită', "\n";
        }
    };
    $tema = static function (string $dosar, callable $schimba): void {
        $date = json_decode((string) file_get_contents($dosar . '/' . Tema::FISIER), true);
        $date = $schimba($date);
        file_put_contents($dosar . '/' . Tema::FISIER, json_encode($date, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    };
    echo "Autotestul verificării pachetelor (pe copii ale tools/dev/site-demo-tema)\n";
    $caz('pachetul temei demo, neatins', static fn (string $d) => null, null);
    $caz('un fișier PHP în tema/public/', static fn (string $d) => file_put_contents($d . '/tema/public/js/rau.php', "<?php echo 1;\n"), 'cod executabil');
    $caz('un .phtml în rădăcină', static fn (string $d) => file_put_contents($d . '/pagina.phtml', "<?= 1 ?>\n"), 'cod executabil');
    $caz('un .htaccess în tema/public/', static fn (string $d) => file_put_contents($d . '/tema/public/.htaccess', "Allow from all\n"), 'cod executabil');
    $caz('o legătură simbolică', static fn (string $d) => symlink('/etc/hostname', $d . '/tema/public/img/legatura.svg'), 'legătură simbolică');
    $caz('un SVG cu <script>', static fn (string $d) => file_put_contents($d . '/tema/public/img/rau.svg',
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'SVG nesigur');
    $caz('un SVG cu onload', static fn (string $d) => file_put_contents($d . '/tema/public/img/rau.svg',
        '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><path d="M0 0h1"/></svg>'), 'SVG nesigur');
    $caz('un SVG cu o imagine de pe alt server', static fn (string $d) => file_put_contents($d . '/tema/public/img/rau.svg',
        '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><use xlink:href="https://exemplu.test/a.svg#x"/></svg>'), 'SVG nesigur');
    $caz('un SVG cu DOCTYPE și entități', static fn (string $d) => file_put_contents($d . '/tema/public/img/rau.svg',
        '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>'), 'SVG nesigur');
    $caz('un script nedeclarat în js_final', static fn (string $d) => file_put_contents($d . '/tema/public/js/nedeclarat.js', "void 0;\n"), 'nedeclarat');
    $caz('un fișier peste 1 MB', static fn (string $d) => file_put_contents($d . '/tema/public/img/mare.png', str_repeat('x', MARIME_MAXIMA + 1)), 'peste limita');
    $caz('o iconiță cu <script> în iconite_categorii', static fn (string $d) => $tema($d, static function (array $t): array {
        $t['iconite_categorii'][] = ['rau', '<script>alert(1)</script>'];
        return $t;
    }), 'element nepermis în iconiță');
    $caz('o iconiță cu un atribut on…', static fn (string $d) => $tema($d, static function (array $t): array {
        $t['iconite_categorii'][] = ['rau', '<path d="M0 0" onclick="alert(1)"/>'];
        return $t;
    }), 'atribut nepermis în iconiță');
    $caz('blocul css_inline cu „</style”', static fn (string $d) => file_put_contents($d . '/tema/pagina-succes.css', ".a{}</style><script>alert(1)</script>\n"), '</style');
    $caz('CSS-ul temei cu un font de la Google', static fn (string $d) => file_put_contents($d . '/tema/public/css/tema-demo.css',
        "@import url('https://fonts.googleapis.com/css2?family=Rubik');\n", FILE_APPEND), 'alt server');
    // Același lucru, ascuns: fiecare formă o citește browserul ca o cerere spre alt server.
    $cssExtern = static fn (string $regula): callable => static fn (string $d) => file_put_contents($d . '/tema/public/css/tema-demo.css',
        $regula . "\n", FILE_APPEND);
    $caz('CSS: image-set() cu un șir de pe alt server', $cssExtern('.a{background-image:image-set("https://exemplu.test/a.png" 1x)}'), 'alt server');
    $caz('CSS: url() cu escape (\\68ttps)', $cssExtern('.b{background:url(\\68ttps://exemplu.test/b.png)}'), 'alt server');
    $caz('CSS: u\\72l() cu numele scris cu escape', $cssExtern('.c{background:u\\72l("https://exemplu.test/c.png")}'), 'alt server');
    $caz('CSS: url() fără schemă (//)', $cssExtern('.d{background:url( //exemplu.test/d.png )}'), 'alt server');
    $caz('CSS: url() cu „\\/” (citit „//”)', $cssExtern(".e{background:url('/\\/exemplu.test/e.png')}"), 'alt server');
    $caz('CSS: url() cu „\\\\” (browserul îl citește „//”)', $cssExtern('.l{background:url("\\\\\\\\exemplu.test/l.png")}'), 'alt server');
    $caz('CSS: url() cu http: fără „//”', $cssExtern('.f{background:url(http:exemplu.test/f.png)}'), 'alt server');
    $caz('CSS: url() cu un tab în schemă', $cssExtern(".g{background:url('ht\\9 tps://exemplu.test/g.png')}"), 'alt server');
    $caz('CSS: @import scris cu escape, spre un fișier local', $cssExtern('@\\69mport "/tema/css/alta.css";'), '@import');
    $caz('CSS: @import al unui data:text/css', $cssExtern('@import url("data:text/css,@import%20url(https%3A//exemplu.test/h.css)");'), '@import');
    $caz('CSS: un comentariu cu apostrof înaintea unui image-set()', $cssExtern("/* it's */ .i{background-image:image-set(\"https://exemplu.test/i.png\" 1x)}"),
        'alt server');
    $caz('CSS: adrese locale, un SVG data: (cu xmlns http) și un șir obișnuit: trece', $cssExtern(".j{background:url(/tema/img/logo-demo.svg) no-repeat,"
        . " url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg'/%3E\")}\n.k::before{content:\"Tel: 0700 000 000\"}"
        . "\n/* url(https://exemplu.test/comentariu.png) */"), null);
    $caz('CSS: behavior: (fișier .htc, IE)', $cssExtern('.m{behavior:url(/tema/x.htc)}'), 'behavior');
    $caz('CSS: scroll-behavior (derularea lină): trece', $cssExtern('html{scroll-behavior:smooth}'), null);
    $caz('un SVG cu vector-effect (linii de grosime fixă): trece', static fn (string $d) => file_put_contents($d . '/tema/public/img/linii.svg',
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><g fill="none" stroke="#000" vector-effect="non-scaling-stroke"><path d="M0 0 10 10"/></g></svg>'), null);
    $caz('o cheie necunoscută în tema.json', static fn (string $d) => $tema($d, static function (array $t): array {
        $t['culoare'] = '#000';
        return $t;
    }), 'cheie necunoscută');
    $caz('o foaie de stil a temei care lipsește', static fn (string $d) => $tema($d, static function (array $t): array {
        $t['css'][] = '/tema/css/lipsa.css';
        return $t;
    }), 'lipsește din tema/public/');
    $caz('un fișier schimbat după manifest', static function (string $d) use ($manifest): void {
        $manifest($d);
        file_put_contents($d . '/tema/public/css/tema-demo.css', "/* schimbat */\n", FILE_APPEND);
    }, 'sha256', false, true);
    $caz('un fișier care nu e în manifest', static function (string $d) use ($manifest): void {
        $manifest($d);
        file_put_contents($d . '/tema/public/img/nou.png', 'png');
    }, 'nu e în pachet.json', false, true);
    $caz('fără pachet.json', static fn (string $d) => null, 'pachet.json lipsește', false, true);
    $caz('un pachet de client fără ce-se-schimba.md', static fn (string $d) => null, 'ce-se-schimba.md lipsește', true);
    $caz('un fișier public/ peste unul al nucleului', static fn (string $d) => @mkdir($d . '/public/assets/img', 0770, true)
        && file_put_contents($d . '/public/assets/img/product-placeholder.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'), 'acoperi fișierul nucleului');
    $caz('un fișier public/ în uploads/', static fn (string $d) => @mkdir($d . '/public/uploads/gallery', 0770, true)
        && file_put_contents($d . '/public/uploads/gallery/x.png', 'png'), 'locul pozelor');
    $caz('un fișier în continut/ (încă nu e în format)', static fn (string $d) => @mkdir($d . '/continut', 0770, true)
        && file_put_contents($d . '/continut/pagina.html', '<p>x</p>'), 'continut/');
    $caz('un fișier ascuns', static fn (string $d) => file_put_contents($d . '/tema/public/img/.ascuns.png', 'png'), 'nume nepermis');
    $caz('un JSON stricat în rădăcină', static fn (string $d) => file_put_contents($d . '/seo.json', '{"a": '), 'nu e un obiect JSON');
    $caz('altceva decât JSON în privat/', static fn (string $d) => @mkdir($d . '/privat', 0770, true)
        && file_put_contents($d . '/privat/note.txt', 'x'), 'doar fișiere .json');
    // Recenzia 3, R3-9: fișierele private cunoscute, pe schema lor; cheile private în pachetul public; paritate.json public.
    $privatCaz = static fn (string $nume, string $text): callable => static fn (string $d) => @mkdir($d . '/privat', 0770, true)
        && file_put_contents($d . '/privat/' . $nume, $text);
    $caz('privat/import-wordpress.json cu o cheie nepermisă', $privatCaz('import-wordpress.json', '{"pagini": {}}'), 'cheie nepermisă');
    $caz('privat/import-wordpress.json cu o cheie dublată', $privatCaz('import-wordpress.json', '{"scripturi_aruncate": [], "scripturi_aruncate": []}'), 'nu e JSON strict');
    $caz('privat/import-wordpress.json cu un sha256 greșit', $privatCaz('import-wordpress.json', '{"scripturi_aruncate": [{"sha256": "abc", "motiv": "x"}]}'), 'scripturi_aruncate[0]');
    $caz('privat/import-wordpress.json cu captura.nonce care nu e o listă', $privatCaz('import-wordpress.json', '{"captura": {"nonce": "x"}}'), 'captura: doar');
    $caz('privat/captura-structura.json cu un selector nepermis', $privatCaz('captura-structura.json', '{"/camere/": {"et-last-child": ["div > *"]}}'), 'captura.structura');
    $caz('privat/paritate.json fără secțiunea captura', $privatCaz('paritate.json', '{"felii": {}}'), 'secțiunea „captura”');
    $caz('paritate.json în pachetul public', static fn (string $d) => file_put_contents($d . '/paritate.json', '{"captura": {}}'), 'doar în privat/paritate.json');
    $caz('scripturi_aruncate în import-wordpress.json public', static fn (string $d) => file_put_contents($d . '/import-wordpress.json',
        '{"continut": "capturat", "dialect": "divi4", "scripturi_aruncate": []}'), 'stă doar în privat/');
    $caz('o înghețare a setărilor pe care runner-ul n-o citește', static fn (string $d) => file_put_contents($d . '/' . Inghetare::FISIER,
        '{"format": 2, "site": "demo", "altceva": 1}'), 'runner-ul migrărilor n-o citește');
    // Pozele refăcute: un pachet cu o poză bună trece; fără „marimi_de_pe”: „disc”, fără fișierul nou sau cu o mărime care nu e număr, nu.
    $pozeOptimizate = static function (array $schimba = [], bool $cuFisier = true): callable {
        return static function (string $d) use ($schimba, $cuFisier): void {
            @mkdir($d . '/public/assets/img/optimizate', 0770, true);
            if ($cuFisier) {
                $imagine = imagecreatetruecolor(8, 8);
                imagewebp($imagine, $d . '/public/assets/img/optimizate/demo.webp');
            }
            file_put_contents($d . '/' . PozeOptimizate::FISIER, (string) json_encode(array_replace([
                'marimi_de_pe' => 'disc',
                'poze' => ['/uploads/gallery/demo.png' => ['noua' => '/assets/img/optimizate/demo.webp', 'octeti' => 50000]],
            ], $schimba)));
        };
    };
    // Regulile importului WordPress (corectura 1.15): drumul capturat cere un dialect știut; o cheie necunoscută pică.
    $importWp = static fn (array $reguli): callable => static fn (string $d) => file_put_contents($d . '/import-wordpress.json',
        (string) json_encode($reguli, JSON_UNESCAPED_UNICODE));
    $caz('import-wordpress.json pe drumul capturat, cu dialectul divi4: trece', $importWp(['continut' => 'capturat', 'dialect' => 'divi4']), null);
    $caz('import-wordpress.json pe drumul capturat fără dialect', $importWp(['continut' => 'capturat']), 'dialect: pe drumul capturat');
    $caz('import-wordpress.json cu un dialect fără drumul capturat', $importWp(['continut' => 'divi', 'dialect' => 'divi4']), 'dialect: doar cu');
    $caz('import-wordpress.json cu stiluri_comune din pagina „/”: trece', $importWp(['continut' => 'capturat', 'dialect' => 'divi4', 'stiluri_comune' => ['_tb_footer' => '/']]), null);
    $caz('import-wordpress.json cu stiluri_comune pe un marcaj necunoscut', $importWp(['continut' => 'capturat', 'dialect' => 'divi4', 'stiluri_comune' => ['body' => '/']]), 'stiluri_comune.body');
    $caz('import-wordpress.json cu stiluri_comune spre o adresă care nu e o cale', $importWp(['continut' => 'capturat', 'dialect' => 'divi4', 'stiluri_comune' => ['_tb_footer' => 'https://x/']]), 'stiluri_comune._tb_footer');
    $caz('import-wordpress.json cu stiluri_dupa_model (o secțiune după alta): trece', $importWp(['continut' => 'capturat', 'dialect' => 'divi4',
        'stiluri_dupa_model' => ['/obiective/' => [['et_pb_blurb_14' => 'et_pb_blurb_10', 'et_pb_row_inner_15' => 'et_pb_row_inner_11']]]]), null);
    $caz('import-wordpress.json cu stiluri_dupa_model între feluri diferite de module', $importWp(['continut' => 'capturat', 'dialect' => 'divi4',
        'stiluri_dupa_model' => ['/obiective/' => [['et_pb_blurb_14' => 'et_pb_image_5']]]]), 'stiluri_dupa_model./obiective/[0].et_pb_blurb_14');
    $caz('import-wordpress.json cu legaturi spre https: trece', $importWp(['continut' => 'capturat', 'dialect' => 'divi4',
        'legaturi' => [['modul' => 'et_pb_text_8_tb_footer', 'text' => 'Powered by Proba', 'href' => 'https://proba.test']]]), null);
    $caz('import-wordpress.json cu legaturi spre javascript:', $importWp(['continut' => 'capturat', 'dialect' => 'divi4',
        'legaturi' => [['modul' => 'et_pb_text_8_tb_footer', 'text' => 'x', 'href' => 'javascript:alert(1)']]]), 'legaturi[0].href');
    $caz('import-wordpress.json cu o cheie necunoscută', $importWp(['altceva' => 1]), 'cheie necunoscută');
    // Stratul de adrese WordPress: exemplul din docs/SEO.md trece; o cheie necunoscută, un tip greșit sau o cale cu „..” pică.
    $wpCompat = static fn (array $date): callable => static fn (string $d) => file_put_contents($d . '/wp-compat.json',
        (string) json_encode($date, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $caz('wp-compat.json cu toate cheile: trece', $wpCompat(['slash_final' => true, 'majuscule' => '200', 'ghicire' => true, 'harta_id' => true,
        'atasamente_la_fisier' => true, 'cautare_wp' => true, 'sitemap_302' => ['/wp-sitemap.xml'], 'resturi_410' => ['/wp-json/', '/xmlrpc.php'],
        'compatibile' => [['metoda' => 'POST', 'cale' => '/wp-admin/admin-ajax.php', 'actiune' => 'galerie_proba']], 'antete_404' => 'wordpress']), null);
    $caz('wp-compat.json cu o cheie necunoscută', $wpCompat(['slash_finale' => true]), 'cheie necunoscută');
    $caz('wp-compat.json cu „slash_final” scris ca text', $wpCompat(['slash_final' => 'da']), 'true sau false');
    $caz('wp-compat.json cu o cale cu „..” în resturi_410', $wpCompat(['resturi_410' => ['/wp-admin/../admin/']]), 'cale nevalidă');
    $caz('wp-compat.json cu un endpoint compatibil fără metodă', $wpCompat(['compatibile' => [['cale' => '/wp-json/proba/']]]), 'metoda GET, POST sau HEAD');
    // Opțiunile Stripe.js ale checkout-ului (stripe-aspect.json): scheletul trece; o cheie necunoscută sau un font fără https pică.
    $aspectStripe = static fn (string $text): callable => static fn (string $d) => file_put_contents($d . '/stripe-aspect.json', $text);
    $caz('stripe-aspect.json, scheletul: trece', $aspectStripe('{"format": 1, "appearance": {}, "fonts": []}'), null);
    $caz('stripe-aspect.json cu un font: trece', $aspectStripe('{"format": 1, "appearance": {"theme": "stripe"}, "fonts": [{"cssSrc": "https://fonturi.example.test/css?f=Proba"}]}'), null);
    $caz('stripe-aspect.json cu o cheie necunoscută', $aspectStripe('{"format": 1, "cheie": "x"}'), 'cheie necunoscută');
    $caz('stripe-aspect.json cu un font pe http', $aspectStripe('{"format": 1, "fonts": [{"cssSrc": "http://fonturi.example.test/x.css"}]}'), 'fonts[0]');
    $caz('stripe-aspect.json care nu e un obiect', $aspectStripe('[1, 2]'), 'un obiect JSON');
    $caz('poze-optimizate.json cu o poză și fișierul ei WebP: trece', $pozeOptimizate(), null);
    $caz('poze-optimizate.json fără „marimi_de_pe”: „disc” (mărimi luate prin CDN?)', $pozeOptimizate(['marimi_de_pe' => 'cdn']), 'stat -c %s');
    $caz('poze-optimizate.json fără fișierul nou în public/', $pozeOptimizate([], false), 'fișierul nou lipsește');
    $caz('poze-optimizate.json cu mărimea scrisă ca text', $pozeOptimizate(['poze' => ['/uploads/gallery/demo.png'
        => ['noua' => '/assets/img/optimizate/demo.webp', 'octeti' => '50000']]]), 'număr întreg pozitiv');
    exec('rm -rf ' . escapeshellarg($temp));
    echo 'verifica-pachet --autotest: ', $trecute, ' cazuri trecute, ', $esuate, " eșuate\n";
    exit($esuate === 0 ? 0 : 1);
}

// ---------------------------------------------------------------------
// Verificarea pachetelor
// ---------------------------------------------------------------------
$total = 0;
$cuProbleme = 0;
$fisiereTotal = 0;
foreach ($dosare as $dosar) {
    $total++;
    $rez = $verificaPachet($dosar, $siteAsteptat($dosar), $siteAsteptat($dosar) !== null);
    $fisiereTotal += $rez['fisiere'];
    foreach ($rez['atentionari'] as $atentionare) {
        echo '  ATENȚIE  ', $relativ($dosar), ': ', $atentionare, "\n";
    }
    if ($rez['probleme'] === []) {
        echo '  OK    ', $relativ($dosar), ': ', $rez['fisiere'], ' fișiere, manifestul la zi', "\n";
        continue;
    }
    $cuProbleme++;
    foreach ($rez['probleme'] as $problema) {
        echo '  EȘEC  ', $relativ($dosar), ': ', $problema, "\n";
    }
}
if ($cuProbleme > 0) {
    echo "  (după o schimbare voită într-un pachet: tools/dev/php.sh tools/dev/verifica-pachet.php --actualizeaza-manifest)\n";
}
echo 'verifica-pachet: ', $total, ' pachete, ', $fisiereTotal, ' fișiere, ', $cuProbleme, " cu probleme\n";
exit($cuProbleme === 0 ? 0 : 1);

/**
 * Problemele unui fișier privat cunoscut, pe schema lui (recenzia 2, R3-9).
 *
 * @return list<string>
 */
function problemePrivat(string $nume, string $text): array
{
    if (strlen($text) > ImportWordPress::PRIVAT_MAX) {
        return ['prea mare (peste ' . ImportWordPress::PRIVAT_MAX . ' octeți)'];
    }
    try {
        $strict = \App\Support\HtmlCapturat\SchemaDivi4::jsonStrict($text);
    } catch (\InvalidArgumentException $e) {
        return ['nu e JSON strict: ' . $e->getMessage()];
    }
    $j = json_decode($text, true);
    if (!$strict instanceof \stdClass || !is_array($j)) {
        return ['nu e un obiect JSON'];
    }
    $p = [];
    if ($nume === 'import-wordpress.json') {
        foreach (array_keys($j) as $k) {
            if (!in_array($k, ['_despre', 'scripturi_aruncate', 'captura', 'regiuni', 'sabloane'], true)) {
                $p[] = 'cheie nepermisă „' . $k . '” (doar scripturi_aruncate, captura.nonce, regiuni și sabloane)';
            }
        }
        if (isset($j['captura']) && (!is_array($j['captura']) || array_keys($j['captura']) !== ['nonce'] || !is_array($j['captura']['nonce'])
            || !array_is_list($j['captura']['nonce']))) {
            $p[] = 'captura: doar {"nonce": ["<nume>", …]}';
        }
        foreach (ImportWordPress::valideazaReguli(['continut' => 'capturat', 'dialect' => 'divi4'] + array_diff_key($j, ['_despre' => 1])) as $pb) {
            $p[] = $pb;
        }
    } elseif ($nume === 'captura-structura.json') {
        $st = array_diff_key($j, ['_despre' => 1]);
        foreach (ImportWordPress::valideazaReguli(['continut' => 'capturat', 'dialect' => 'divi4', 'captura' => ['structura' => $st]]) as $pb) {
            $p[] = $pb;
        }
    } elseif ($nume === 'paritate.json') {
        if (!isset($j['captura']) || !is_array($j['captura'])) {
            $p[] = 'lipsește secțiunea „captura” a harness-ului';
        }
    }
    return $p;
}

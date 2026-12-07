<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Punctele de legătură dintre nucleu și pluginuri (WP-24: VT-X2, port-vertij §4.2). Nucleul cheamă un punct
 * (`ruleaza`, `html`, `oricare`); un plugin se agață de el dintr-un singur loc, `config/hooks.php` (fără dosare de
 * plugin încă, ANALIZA §6). O agățare contează doar cât pluginul ei e vizibil (`Plugins::vizibil`: pornit sau se
 * oprește) sau, cu `'stare' => 'activ'`, doar cât e pornit (de exemplu ce începe ceva nou, cum e o înregistrare).
 * Fără nicio agățare, fiecare punct întoarce valoarea „nimic”, deci nucleul se poartă exact ca înainte.
 *
 * Punctele (cine le cheamă → cine se agață, în Etapa 4):
 *  - `inregistrare.formular` (HTML): panoul de înregistrare din contul clientului și `{{auth_form}}` → `membri`
 *    (alegerea profesiei și câmpurile ei);
 *  - `inregistrare.valideaza($db, $setari)` → `['error' => ?string, 'data' => array, 'cere_campuri' => list<string>]`:
 *    înainte de crearea contului → `membri`;
 *  - `inregistrare.cont_existent($db, $email, $date)` → adresa unei redirecționări sau null: adresa are deja cont
 *    (de exemplu reluarea unei înregistrări neconfirmate) → `membri`;
 *  - `inregistrare.dupa_creare($db, $idUtilizator, $date)` → adresa unei redirecționări sau null (cu o adresă, fără
 *    logare automată) → `membri`;
 *  - `cont.taburi($db, $utilizator)` → listă de `{cheie, eticheta, icon, insigna, render}`: tab-urile contului (WP-25)
 *    → `donatii`, `membri`;
 *  - `cont.antet($db, $utilizator)` → statistici în antetul contului (WP-25; opțional cu `cheie`, de exemplu `cod_membru`)
 *    → `membri`;
 *  - `cont.stare($db, $utilizator)` → `{insigna, ton, card}` sau null: starea contului în pagina contului cu antet (tema →
 *    `pagina_cont: antet`): insigna de sub nume și cardul de stare din „Profilul meu” → `membri`;
 *  - `abonare.confirmata($db, int $abonatId, int $listaId, string $sursa)`: un abonat activ tocmai a devenit abonat pe o listă (o
 *    confirmare din email, o listă nouă a unui abonat activ, reabonarea din pagina de gestionare MailPoet, un cont nou pe lista
 *    utilizatorilor; NewsletterService::abonareConfirmata) → automatizările (pista J);
 *  - `continut.membru_activ($db, $utilizator)` → bool: are cont activ? (App\Support\AccesMembri) → `membri`;
 *  - `continut.nota($db, $utilizator, $titlu)` → HTML-ul paginii „acces restricționat” (AccesMembri) → `membri`;
 *  - `editor.pagina.campuri`, `editor.articol.campuri` (HTML, cu rândul editat): câmpuri în editorul paginii și al
 *    articolului; „Doar cont activ” trimite și `requires_active_account_present=1` → `membri`;
 *  - `utilizator.sters($db, int[] $iduri, 'admin'|'cont')`: conturi șterse din admin sau de client → `membri`
 *    (documente, rânduri, poza de profil), `donatii` (abonamentele active oprite, `user_id` dezlegat), `automatizari`
 *    (rulările în curs ale fluxurilor de serviciu ale contului ies cu `cont_sters`);
 *  - `layout.final_body` (HTML): înainte de `</body>` pe paginile publice → `donatii` (fereastra și scripturile ei);
 *  - `layout.inceput_body` (HTML): imediat după `<body>` pe paginile publice → `campanii` (bannerul de sus al campaniei
 *    active; pe pagina campaniei, bara cu butonul „Înapoi în site-ul principal”; config/hooks.php);
 *  - `plugin.lucruri_in_curs($db)` → int: ce are pluginul în curs (codul lucrurilor în curs, WP-27, Etapa 2);
 *  - `acasa.de_facut($db, $setari)` → listă de `{numar, text, href, actiune, ton?}`: intrările listei „De făcut” de pe
 *    pagina Acasă a adminului (WP-32, App\Support\AcasaAdmin::deFacut; una cu `numar` 0 nu se arată) → `magazin`,
 *    `livrare_fan`, `erp`, `recenzii`, `precomenzi`, `link_plata` (config/hooks.php, din Etapa 1);
 *  - `acasa.sanatate($db, $setari)` → listă de `{text, ton?, href?}`: bucățile rândului de sănătate de pe Acasă (WP-32)
 *    → `erp`, `livrare_fan`;
 *  - Etapa 4 (`membri`, din vertij): `inregistrare.campuri($db)` → câmpurile contului cerute (`first_name` … `password_confirm`
 *    => bool) peste cele din setări; `inregistrare.inlocuieste_campurile()` → bool: câmpurile contului le randează pluginul
 *    (formularul primește și `enctype="multipart/form-data"`); `confirmare.link_plugin($db, $token)` → bool și
 *    `confirmare.foloseste_plugin($db, $token, $parola)` → `{location, flash: [tip, text]}` sau null: un link de confirmare
 *    al pluginului pe `/cont/confirmare/{token}`; `confirmare.dupa($db, $idUtilizator)`: adresa a fost dovedită (orice dovadă: un link, resetarea parolei, Google; din ConfirmareEmail::marcheazaConfirmat);
 *    `logare.blocata($db, $idUtilizator)` → bool (cu confirmarea cerută la înregistrare); `cont.profil($utilizator)` (HTML,
 *    în „Profilul meu”); `continut.nota_titlu($db)` → titlul notei; `admin.utilizatori.coloane($randuri)` →
 *    `{cap, celule: id => HTML, numar}` (Admin → Utilizatori).
 *  - Evenimentele pentru automatizări (26 nov 2026, pluginul `automatizari`, doar pornit): `newsletter.abonare_confirmata($db,
 *    $idAbonat, $email, $inainte)` (NewsletterService::confirmaAbonare, după dubla confirmare; `$inainte`: rândul abonatului
 *    chiar înaintea clicului, `{status, confirmed_at, suprimat}`), `newsletter.eticheta_adaugata($db,
 *    $idAbonat, $idEticheta)` (NewsletterEtichete::adauga), `cont.creat($db, $idUtilizator, $email)` (înregistrarea din cont și
 *    prima intrare cu Google), `comanda.plasata($db, $idComanda)` (checkout-ul, după tranzacția comenzii), `comanda.status($db,
 *    $idComanda, $din, $in)` (fiecare schimbare de status din admin, AWB și ERP). Agățarea nu are voie să arunce: o greșeală a
 *    pluginului nu oprește niciodată o comandă, o abonare sau o înregistrare.
 *  - Evenimentele membrilor pentru automatizări (30 nov 2026, pluginul `automatizari`, doar pornit; App\Support\Automatizari\
 *    DeclansatoareServicii), fiecare chemat o singură dată pe o schimbare reală de stare și învelit la chemare într-un
 *    try/catch: `membri.decizie($db, $idCerere, $idUtilizator, $decizie)` (MembriController::decizie, după ce cererea a trecut
 *    din „pending” în decizie), `membri.cotizatie($db, $idActivare, $idUtilizator, 'platita'|'gratuita')` (plata cotizației
 *    notată o dată, din webhook sau din întoarcerea de la Stripe; „Prelungește fără plată” din admin);
 *    `donatii.platita($db, $idDonatie)` (DonatiiController: o donație trecută în „paid”, prima lună sau una din lunile
 *    următoare, o singură dată pe rând), `donatii.luna_esuata($db, $idDonatie, $urlFactura)` (`invoice.payment_failed`, doar
 *    pe un rând nou), `donatii.abonament_oprit($db, $idAbonament, 'cerere'|'plata')` (oprirea din cont sau încheierea în
 *    Stripe, doar când abonamentul trece în „oprit”; nu și la ștergerea contului).
 *  - `comanda.platita($db, $idComanda, $sursa)` (pluginul `descarcari`, pista I; App\Support\ComandaPlatita::anunta): o comandă tocmai
 *    a fost plătită, chemat o dată pe plată din fiecare drum al ei (checkout-ul cu cardul: EuPlătesc, BT, Stripe; linkul de plată;
 *    „Marchează plătită”; plata Stripe a magazinului WooCommerce și comanda fără nimic de plătit, prin MagazinWc\DupaPlata),
 *    înaintea emailului de confirmare (ca el să aibă deja fișierele). Învelit la chemare într-un try/catch.
 */
final class Hooks
{
    /** Punctele cunoscute; un punct necunoscut într-o agățare e o greșeală de scriere (refuzată). */
    public const PUNCTE = [
        'inregistrare.formular', 'inregistrare.valideaza', 'inregistrare.cont_existent', 'inregistrare.dupa_creare',
        'cont.taburi', 'cont.antet', 'continut.membru_activ', 'continut.nota', 'editor.pagina.campuri',
        'editor.articol.campuri', 'utilizator.sters', 'layout.final_body', 'plugin.lucruri_in_curs',
        // WP-32: pagina Acasă a adminului.
        'acasa.de_facut', 'acasa.sanatate',
        // Pluginul campanii (5 nov 2026): începutul paginilor publice.
        'layout.inceput_body',
        // Etapa 4 (din vertij, pluginul membri): câmpurile contului la înscriere, linkul de confirmare al cererii, logarea
        // unui cont neconfirmat, poza de profil, titlul notei, coloanele listei de utilizatori.
        'inregistrare.campuri', 'inregistrare.inlocuieste_campurile', 'confirmare.link_plugin', 'confirmare.foloseste_plugin',
        'confirmare.dupa', 'logare.blocata', 'cont.profil', 'continut.nota_titlu', 'admin.utilizatori.coloane',
        // Pagina contului cu antet (tema vertij, `pagina_cont: antet`): starea membrului sub nume și în „Profilul meu”.
        'cont.stare',
        // Pluginul automatizari (26 nov 2026): evenimentele care pornesc un flux.
        'newsletter.abonare_confirmata', 'newsletter.eticheta_adaugata', 'cont.creat', 'comanda.plasata', 'comanda.status',
        // Pluginul automatizari (30 nov 2026): evenimentele membrilor și ale donațiilor care pornesc un flux de serviciu.
        'membri.decizie', 'membri.cotizatie', 'donatii.platita', 'donatii.luna_esuata', 'donatii.abonament_oprit',
        // Newsletterul (pista E a mutării unui site WooCommerce): o abonare confirmată pe o listă (NewsletterService::abonareConfirmata).
        'abonare.confirmata',
        // Pluginul descarcari (pista I): o comandă tocmai a fost plătită (ComandaPlatita::anunta).
        'comanda.platita',
    ];

    /** @var array<string, list<array{plugin: string, fn: callable, stare: string}>>|null */
    private static ?array $agatari = null;

    /** Agață `$fn` de `$punct`, pentru pluginul `$plugin`. `$stare`: „vizibil” (implicit) sau „activ”. */
    public static function adauga(string $punct, string $plugin, callable $fn, string $stare = 'vizibil'): void
    {
        if (!in_array($punct, self::PUNCTE, true)) {
            throw new \InvalidArgumentException('Hooks: punctul „' . $punct . '” nu există (Hooks::PUNCTE).');
        }
        if (Plugins::definitie($plugin) === null) {
            throw new \InvalidArgumentException('Hooks: pluginul „' . $plugin . '” nu e în catalog.');
        }
        self::incarca();
        self::$agatari[$punct][] = ['plugin' => $plugin, 'fn' => $fn, 'stare' => $stare === 'activ' ? 'activ' : 'vizibil'];
    }

    /**
     * Rezultatul fiecărei agățări care contează acum, în ordinea agățării, cu cheia pluginului.
     *
     * @return array<string, mixed>
     */
    public static function ruleaza(string $punct, mixed ...$argumente): array
    {
        $rezultate = [];
        foreach (self::active($punct) as $agatare) {
            $rezultate[$agatare['plugin']] = ($agatare['fn'])(...$argumente);
        }
        return $rezultate;
    }

    /** HTML-ul tuturor agățărilor (lipite); fără niciuna, gol. */
    public static function html(string $punct, mixed ...$argumente): string
    {
        $html = '';
        foreach (self::ruleaza($punct, ...$argumente) as $bucata) {
            if (is_string($bucata)) {
                $html .= $bucata;
            }
        }
        return $html;
    }

    /** Măcar o agățare a întors true? (De exemplu `continut.membru_activ`.) */
    public static function oricare(string $punct, mixed ...$argumente): bool
    {
        foreach (self::ruleaza($punct, ...$argumente) as $rezultat) {
            if ($rezultat === true) {
                return true;
            }
        }
        return false;
    }

    /** Prima valoare care nu e null (de exemplu o redirecționare din `inregistrare.dupa_creare`), altfel null. */
    public static function primul(string $punct, mixed ...$argumente): mixed
    {
        foreach (self::active($punct) as $agatare) {
            $rezultat = ($agatare['fn'])(...$argumente);
            if ($rezultat !== null) {
                return $rezultat;
            }
        }
        return null;
    }

    /** Are punctul vreo agățare care contează acum? */
    public static function are(string $punct): bool
    {
        return self::active($punct) !== [];
    }

    /** Doar pentru teste: agățările din config/hooks.php se citesc din nou la următoarea întrebare. */
    public static function reseteaza(): void
    {
        self::$agatari = null;
    }

    /** @return list<array{plugin: string, fn: callable, stare: string}> */
    private static function active(string $punct): array
    {
        self::incarca();
        $active = [];
        foreach (self::$agatari[$punct] ?? [] as $agatare) {
            $merge = $agatare['stare'] === 'activ' ? Plugins::activ($agatare['plugin']) : Plugins::vizibil($agatare['plugin']);
            if ($merge) {
                $active[] = $agatare;
            }
        }
        return $active;
    }

    private static function incarca(): void
    {
        if (self::$agatari !== null) {
            return;
        }
        self::$agatari = [];
        $fisiere = [Paths::radacina() . '/config/hooks.php'];
        // Doar în dezvoltare (APP_ENV=local): agățările de probă ale unui test (tools/dev/test-porturi-vt-gr.php),
        // dintr-un fișier dat de CMS_DEV_HOOKS; pe un site nu se citește nimic în afară de config/hooks.php.
        $deProba = trim((string) Env::get('CMS_DEV_HOOKS', ''));
        if ($deProba !== '' && (string) Env::get('APP_ENV', '') === 'local') {
            $fisiere[] = $deProba;
        }
        foreach ($fisiere as $fisier) {
            if (!is_file($fisier)) {
                continue;
            }
            $lista = require $fisier;
            foreach (is_array($lista) ? $lista : [] as $agatare) {
                if (!is_array($agatare) || !isset($agatare['punct'], $agatare['plugin'], $agatare['fn']) || !is_callable($agatare['fn'])) {
                    throw new \InvalidArgumentException(basename($fisier) . ': fiecare agățare are „punct”, „plugin” și „fn” (o funcție).');
                }
                self::adauga((string) $agatare['punct'], (string) $agatare['plugin'], $agatare['fn'], (string) ($agatare['stare'] ?? 'vizibil'));
            }
        }
    }
}

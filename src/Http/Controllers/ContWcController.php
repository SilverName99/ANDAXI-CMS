<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\CustomerAuth;
use App\Support\GardaOrigine;
use App\Support\LimitaCereri;
use App\Support\MagazinWc\Cadru;
use App\Support\MagazinWc\Checkout;
use App\Support\MagazinWc\Comenzi;
use App\Support\MagazinWc\Conturi;
use App\Support\MagazinWc\Jeton;
use App\Support\MagazinWc\Setari;
use App\Support\MagazinWc\Tari;
use App\Support\SesiuneLaNevoie;
use PDO;

/**
 * Contul clientului al magazinului WooCommerce mutat (`/my-account/…`; docs/MAGAZIN-WC.md, „L. Checkout-ul și contul”), în forma
 * contului CMS-ului, în cadrul paginii capturate a contului (Cadru, RandareCont), la adresele WooCommerce:
 *
 *  - fără logare: intrarea (`/my-account/`, cu emailul sau numele de utilizator), contul nou (`?inregistrare`), „Ai uitat parola?”
 *    (`/lost-password/`) și parola nouă din linkul primit (`/lost-password/?key=…&id=…`);
 *  - cu logare: panoul, comenzile (`/orders/`, `/orders/<n>/`), o comandă (`/view-order/<n>/`), adresa de facturare
 *    (`/edit-address/`, `/edit-address/billing/`), detaliile contului (`/edit-account/`), ieșirea (`/customer-logout/`: cu jetonul,
 *    altfel confirmată), descărcările (`/downloads/`, pista I: doar cu pluginul `descarcari`, altfel 404). Metodele de plată salvate
 *    nu se folosesc (decizia pistei H): 404.
 *
 * Formularele (POST, cu jetonul paginii și originea site-ului) întorc la o pagină (PRG), cu mesajul lor. Logarea și „Ai uitat
 * parola?” au limite pe adresă; contul nou are capcana pentru roboți. Rutele lui sunt condiționate de `wp-compat.json` → `magazin_wc`.
 */
final class ContWcController
{
    use PistaNeconstruita;
    use Comun;

    /** Endpointurile cu pagină (cu logare, afară de cele de intrare). */
    private const ENDPOINTURI = ['', 'orders', 'view-order', 'downloads', 'edit-address', 'edit-account', 'lost-password', 'customer-logout'];

    /** `GET /my-account` și `GET /my-account/{endpoint*}`. */
    public function cont(array $params = []): void
    {
        $db = $this->db();
        [$endpoint, $arg] = self::endpoint((string) ($params['endpoint'] ?? ''));
        if (!$db instanceof PDO || $endpoint === null || Cadru::document($db) === null
            || ($endpoint === 'downloads' && !\App\Support\Descarcari\Descarcari::disponibil($db))) {
            $this->paginaNeconstruita();
            return;
        }
        SesiuneLaNevoie::porneste();
        $contId = CustomerAuth::id();
        $cont = $contId !== null ? Conturi::dupaId($db, $contId) : null;
        $c = rtrim((string) Setari::get($db, 'pagina_cont'), '/') . '/';
        if ($endpoint === 'lost-password') {
            if (isset($_GET['key'], $_GET['id']) && is_string($_GET['key'])) {
                $valid = Conturi::jetonValid($db, (int) $_GET['id'], $_GET['key']) !== null;
                $this->intrare($db, $valid ? 'parola_noua' : 'link_invalid', ['cheie' => $valid ? $_GET['key'] : '', 'id' => (int) $_GET['id']], 'woocommerce-lost-password');
                return;
            }
            $this->intrare($db, isset($_GET['trimis']) ? 'parola_trimisa' : 'parola_uitata', [], 'woocommerce-lost-password');
            return;
        }
        if ($cont === null) {
            if ($endpoint !== '') {
                // O pagină a contului fără logare: la intrare (după logare, la panou), ca WooCommerce.
                $this->redirect($c);
                return;
            }
            $this->intrare($db, isset($_GET['inregistrare']) ? 'inregistrare' : 'logare', [], null);
            return;
        }
        if ($endpoint === 'customer-logout') {
            if (Jeton::verificaWp('customer-logout', $_GET['_wpnonce'] ?? null)) {
                CustomerAuth::logout();
                Cadru::mesaj('succes', 'Ai ieșit din cont.');
                $this->redirect($c);
                return;
            }
            $this->intrare($db, 'iesire', [], 'woocommerce-customer-logout', true);
            return;
        }
        $o = ['paginaCont' => $c, 'jeton' => Jeton::wp('cont')];
        $panou = match ($endpoint) {
            '' => 'panou', 'orders' => 'comenzi', 'view-order' => 'comanda', 'downloads' => 'descarcari', 'edit-address' => 'adresa',
            'edit-account' => 'detalii',
        };
        $titlu = ['panou' => 'Contul meu', 'comenzi' => 'Comenzile mele', 'comanda' => 'Comanda', 'descarcari' => 'Descărcări', 'adresa' => 'Adresa de facturare',
            'detalii' => 'Detaliile contului'][$panou];
        $clasa = ['comenzi' => 'woocommerce-orders', 'comanda' => 'woocommerce-view-order', 'descarcari' => 'woocommerce-downloads', 'adresa' => 'woocommerce-edit-address',
            'detalii' => 'woocommerce-edit-account'][$panou] ?? null;
        if ($panou === 'panou' || $panou === 'comenzi') {
            $pagina = $panou === 'comenzi' && $arg !== '' ? (int) $arg : 1;
            $l = Comenzi::aleContului($db, (int) $cont['id'], $pagina, $panou === 'panou' ? 3 : 10);
            if ($panou === 'comenzi' && $arg !== '' && ($pagina < 2 || $pagina > $l['pagini'])) {
                $this->paginaNeconstruita();
                return;
            }
            $o += ['comenzi' => $l['comenzi'], 'total' => $l['total'], 'pagini' => $l['pagini'], 'pagina' => max(1, $pagina),
                'bucati' => Comenzi::bucati($db, array_map(static fn (array $x): int => (int) $x['id'], $l['comenzi'])), 'adresa' => Conturi::adresa($db, (int) $cont['id'])];
        } elseif ($panou === 'comanda') {
            $comanda = Comenzi::aContului($db, (int) $cont['id'], $arg);
            if ($comanda === null) {
                $this->paginaNeconstruita();
                return;
            }
            $titlu = 'Comanda ' . $comanda['order_number'];
            $o += ['comanda' => $comanda, 'liniiComanda' => Comenzi::linii($db, (int) $comanda['id'])];
        } elseif ($panou === 'descarcari') {
            $o += ['descarcari' => \App\Support\Descarcari\Permisiuni::aleContului($db, (int) $cont['id'])];
        } elseif ($panou === 'adresa') {
            $o += ['valori' => self::valoriAdresa($db, $cont), 'erori' => Cadru::iaEroriCampuri()];
        } else {
            $o += ['erori' => Cadru::iaEroriCampuri()];
        }
        Cadru::raspunde($db, ['sablon' => 'cont', 'titlu' => $titlu,
            'clase' => ['adauga' => array_merge(['logged-in'], $clasa !== null ? [$clasa] : [])],
            'date' => ['db' => $db, 'panou' => $panou, 'cont' => $cont, 'mesaje' => Cadru::mesaje(), 'o' => $o]]);
    }

    /** `POST /my-account` și `POST /my-account/{endpoint*}`: formularele contului (câmpul `actiune`). */
    public function contTrimis(array $params = []): void
    {
        $db = $this->db();
        [$endpoint] = self::endpoint((string) ($params['endpoint'] ?? ''));
        if (!$db instanceof PDO || $endpoint === null || Cadru::document($db) === null) {
            $this->paginaNeconstruita();
            return;
        }
        SesiuneLaNevoie::porneste();
        $c = rtrim((string) Setari::get($db, 'pagina_cont'), '/') . '/';
        $actiune = (string) ($_POST['actiune'] ?? '');
        $jetonBun = Jeton::verificaWp(in_array($actiune, ['logare', 'inregistrare', 'parola_uitata', 'parola_noua'], true) ? 'cont-intrare' : 'cont', $_POST['_jeton'] ?? null);
        if (GardaOrigine::aceeasiOrigine($_SERVER, $this->appUrl()) !== null || !$jetonBun) {
            Cadru::mesaj('eroare', 'Sesiunea ta a expirat. Te rog încearcă din nou.');
            $this->redirect($c);
            return;
        }
        $contId = CustomerAuth::id();
        switch ($actiune) {
            case 'logare':
                $this->logare($db, $c);
                return;
            case 'inregistrare':
                $this->inregistrare($db, $c);
                return;
            case 'parola_uitata':
                $this->parolaUitata($db, $c);
                return;
            case 'parola_noua':
                $this->parolaNoua($db, $c);
                return;
            case 'iesire':
                CustomerAuth::logout();
                Cadru::mesaj('succes', 'Ai ieșit din cont.');
                $this->redirect($c);
                return;
            case 'adresa':
                if ($contId !== null) {
                    $this->adresa($db, $c, $contId);
                    return;
                }
                break;
            case 'detalii':
                if ($contId !== null) {
                    $this->detalii($db, $c, $contId);
                    return;
                }
                break;
        }
        $this->redirect($c);
    }

    // ───────────────────────────────────────────────────────────

    private function logare(PDO $db, string $c): void
    {
        $login = trim((string) ($_POST['username'] ?? ''));
        $dupa = ($_POST['redirect'] ?? '') === 'checkout' ? (string) Setari::get($db, 'pagina_checkout') : $c;
        if (!LimitaCereri::incearca($db, 'logare_wc', 10, 15)) {
            Cadru::mesaj('eroare', 'Prea multe încercări de intrare. Așteaptă câteva minute și încearcă din nou.');
            $this->redirect($c);
            return;
        }
        $cont = $login !== '' ? Conturi::verifica($db, $login, (string) ($_POST['password'] ?? '')) : null;
        if ($cont === null) {
            $_SESSION['wc_login'] = mb_substr($login, 0, 190);
            Cadru::mesaj('eroare', 'Datele de intrare nu sunt corecte. Verifică adresa (sau numele de utilizator) și parola.');
            $this->redirect($c . (($_POST['redirect'] ?? '') === 'checkout' ? '?redirect=checkout' : ''));
            return;
        }
        CustomerAuth::login((int) $cont['id']);
        Cadru::mesaj('succes', 'Bine ai revenit' . (trim((string) $cont['first_name']) !== '' ? ', ' . trim((string) $cont['first_name']) : '') . '!');
        $this->redirect($dupa);
    }

    private function inregistrare(PDO $db, string $c): void
    {
        $r = ['prenume' => mb_substr(trim((string) ($_POST['first_name'] ?? '')), 0, 100), 'nume' => mb_substr(trim((string) ($_POST['last_name'] ?? '')), 0, 100),
            'email' => mb_strtolower(trim((string) ($_POST['email'] ?? ''))), 'telefon' => mb_substr(trim((string) ($_POST['phone'] ?? '')), 0, 30)];
        $parola = (string) ($_POST['password'] ?? '');
        $eroare = null;
        if (trim((string) ($_POST['site_web'] ?? '')) !== '') {
            // Capcana: un robot o completează; nimic făcut, același răspuns ca la succes, fără logare.
            $this->redirect($c);
            return;
        }
        if ($r['prenume'] === '' || $r['nume'] === '') {
            $eroare = 'Scrie prenumele și numele.';
        } elseif (filter_var($r['email'], FILTER_VALIDATE_EMAIL) === false || mb_strlen($r['email']) > 190) {
            $eroare = 'Adresa de email nu este validă.';
        } elseif (strlen($parola) < Conturi::PAROLA_MINIM) {
            $eroare = 'Parola trebuie să aibă cel puțin ' . Conturi::PAROLA_MINIM . ' caractere.';
        } elseif ($parola !== (string) ($_POST['password_confirm'] ?? '')) {
            $eroare = 'Parolele nu coincid.';
        } elseif ($r['telefon'] !== '' && preg_match('/^\+?[0-9 ().\/-]{6,30}$/', $r['telefon']) !== 1) {
            $eroare = 'Numărul de telefon nu este valid.';
        } elseif (!LimitaCereri::incearca($db, 'inregistrare_wc', 5, 60)) {
            $eroare = 'Prea multe conturi noi de pe această adresă. Încearcă mai târziu.';
        } elseif (Conturi::dupaEmail($db, $r['email']) !== null) {
            $eroare = 'Există deja un cont cu această adresă. Intră în cont sau folosește „Ai uitat parola?”.';
        }
        $dupa = ($_POST['redirect'] ?? '') === 'checkout' ? '&redirect=checkout' : '';
        if ($eroare !== null) {
            $_SESSION['wc_inregistrare'] = ['email' => mb_substr($r['email'], 0, 190)] + $r;
            Cadru::mesaj('eroare', $eroare);
            $this->redirect($c . '?inregistrare' . $dupa);
            return;
        }
        $id = Conturi::creeaza($db, $r['email'], $r['prenume'], $r['nume'], $r['telefon'], $parola, \App\Support\IpClient::adresa());
        // Contul nou, anunțat pluginurilor (automatizările „Cont nou creat”, pista J), ca înregistrarea din contul CMS-ului.
        try {
            \App\Support\Hooks::ruleaza('cont.creat', $db, $id, mb_strtolower(trim($r['email'])));
        } catch (\Throwable $e) {
            error_log('ANDAXI-CMS: contul nou: cont.creat (' . get_class($e) . ')');
        }
        CustomerAuth::login($id);
        Cadru::mesaj('succes', 'Contul tău a fost creat. Bine ai venit!');
        $this->redirect($dupa !== '' ? (string) Setari::get($db, 'pagina_checkout') : $c);
    }

    private function parolaUitata(PDO $db, string $c): void
    {
        $login = trim((string) ($_POST['user_login'] ?? ''));
        if ($login === '') {
            Cadru::mesaj('eroare', 'Scrie adresa de email sau numele de utilizator.');
            $this->redirect($c . 'lost-password/');
            return;
        }
        // Același răspuns cu cont sau fără (adresa nu se poate ghici de aici); emailul doar cât limitele o permit.
        if (LimitaCereri::incearca($db, 'parola_wc', 5, 60)) {
            $cont = Conturi::dupaLogin($db, $login);
            if ($cont !== null) {
                Conturi::emailParola($db, $cont, Conturi::jetonNou($db, (int) $cont['id'], Conturi::ORE_RESETARE), false);
            }
        }
        $this->redirect($c . 'lost-password/?trimis');
    }

    private function parolaNoua(PDO $db, string $c): void
    {
        $id = (int) ($_POST['id'] ?? 0);
        $cheie = (string) ($_POST['key'] ?? '');
        $p1 = (string) ($_POST['password_1'] ?? '');
        $inapoi = $c . 'lost-password/?key=' . rawurlencode($cheie) . '&id=' . $id;
        if (strlen($p1) < Conturi::PAROLA_MINIM) {
            Cadru::mesaj('eroare', 'Parola trebuie să aibă cel puțin ' . Conturi::PAROLA_MINIM . ' caractere.');
            $this->redirect($inapoi);
            return;
        }
        if ($p1 !== (string) ($_POST['password_2'] ?? '')) {
            Cadru::mesaj('eroare', 'Parolele nu coincid.');
            $this->redirect($inapoi);
            return;
        }
        if (!LimitaCereri::incearca($db, 'parola_noua_wc', 10, 15) || !Conturi::parolaDinLink($db, $id, $cheie, $p1)) {
            $this->redirect($inapoi);
            return;
        }
        CustomerAuth::login($id);
        Cadru::mesaj('succes', 'Parola a fost salvată. Ești în cont.');
        $this->redirect($c);
    }

    private function adresa(PDO $db, string $c, int $contId): void
    {
        $v = Checkout::dinCerere($_POST);
        // În cont, emailul e al contului (nu se scrie aici); restul se verifică la fel ca la finalizarea comenzii.
        $v['email'] = '';
        $erori = array_diff_key(Checkout::erori(array_merge($v, ['email' => 'cont@exemplu.ro'])), ['email' => 1]);
        if ($erori !== []) {
            Cadru::eroriCampuri($erori);
            Cadru::mesaj('eroare', 'Verifică datele marcate.');
            $this->redirect($c . 'edit-address/billing/');
            return;
        }
        Conturi::scrieAdresa($db, $contId, $v);
        Cadru::mesaj('succes', 'Adresa a fost salvată.');
        $this->redirect($c . 'edit-address/');
    }

    private function detalii(PDO $db, string $c, int $contId): void
    {
        $prenume = mb_substr(trim((string) ($_POST['account_first_name'] ?? '')), 0, 100);
        $nume = mb_substr(trim((string) ($_POST['account_last_name'] ?? '')), 0, 100);
        $telefon = mb_substr(trim((string) ($_POST['account_phone'] ?? '')), 0, 30);
        $actuala = (string) ($_POST['password_current'] ?? '');
        $p1 = (string) ($_POST['password_1'] ?? '');
        $erori = [];
        if ($prenume === '') {
            $erori['prenume'] = 'Prenumele este obligatoriu.';
        }
        if ($nume === '') {
            $erori['nume'] = 'Numele este obligatoriu.';
        }
        $schimbaParola = $actuala !== '' || $p1 !== '' || (string) ($_POST['password_2'] ?? '') !== '';
        if ($schimbaParola) {
            if (strlen($p1) < Conturi::PAROLA_MINIM) {
                $erori['parola'] = 'Parola nouă trebuie să aibă cel puțin ' . Conturi::PAROLA_MINIM . ' caractere.';
            } elseif ($p1 !== (string) ($_POST['password_2'] ?? '')) {
                $erori['parola'] = 'Parolele noi nu coincid.';
            } elseif ($actuala === '') {
                $erori['parola_actuala'] = 'Scrie parola de acum.';
            }
        }
        if ($erori === [] && $schimbaParola && (!LimitaCereri::incearca($db, 'parola_cont_wc', 10, 15) || !Conturi::schimbaParola($db, $contId, $actuala, $p1))) {
            $erori['parola_actuala'] = 'Parola de acum nu este corectă.';
        }
        if ($erori !== []) {
            Cadru::eroriCampuri($erori);
            Cadru::mesaj('eroare', 'Verifică datele marcate.');
            $this->redirect($c . 'edit-account/');
            return;
        }
        $db->prepare('UPDATE users SET first_name = ?, last_name = ?, phone = ? WHERE id = ?')->execute([$prenume, $nume, $telefon !== '' ? $telefon : null, $contId]);
        Cadru::mesaj('succes', $schimbaParola ? 'Datele și parola au fost salvate.' : 'Datele au fost salvate.');
        $this->redirect($c . 'edit-account/');
    }

    /**
     * Pagina de intrare (fără logare) cu vederea dată.
     *
     * @param array<string, mixed> $extra
     */
    private function intrare(PDO $db, string $vedere, array $extra, ?string $clasa, bool $logat = false): void
    {
        $login = is_string($_SESSION['wc_login'] ?? null) ? $_SESSION['wc_login'] : '';
        $inreg = is_array($_SESSION['wc_inregistrare'] ?? null) ? $_SESSION['wc_inregistrare'] : [];
        unset($_SESSION['wc_login'], $_SESSION['wc_inregistrare']);
        $titlu = ['parola_uitata' => 'Ai uitat parola?', 'parola_trimisa' => 'Ai uitat parola?', 'parola_noua' => 'Parolă nouă', 'link_invalid' => 'Parolă nouă',
            'iesire' => 'Ieșire din cont'][$vedere] ?? 'Contul meu';
        $redirect = ($_GET['redirect'] ?? '') === 'checkout' ? 'checkout' : '';
        Cadru::raspunde($db, ['sablon' => 'cont-intrare', 'titlu' => $titlu,
            'clase' => ['adauga' => array_merge($logat ? ['logged-in'] : [], $clasa !== null ? [$clasa] : [])],
            'date' => ['vedere' => $vedere, 'mesaje' => Cadru::mesaje(), 'o' => $extra + ['paginaCont' => (string) Setari::get($db, 'pagina_cont'),
                'jeton' => Jeton::wp($vedere === 'iesire' ? 'cont' : 'cont-intrare'), 'login' => $login, 'redirect' => $redirect, 'inregistrare' => $inreg,
                'cheie' => '', 'id' => 0]]]);
    }

    /** Valorile formularului adresei: adresa de facturare a contului, cu numele contului dacă lipsește. @return array<string, string> */
    private static function valoriAdresa(PDO $db, array $cont): array
    {
        $v = Checkout::gol();
        $v['prenume'] = (string) $cont['first_name'];
        $v['nume'] = (string) $cont['last_name'];
        $v['telefon'] = (string) ($cont['phone'] ?? '');
        $a = Conturi::adresa($db, (int) $cont['id']);
        if ($a !== null) {
            [$v['tara'], $v['judet']] = Tari::dinJudet((string) $a['county']);
            $v['strada'] = (string) $a['address_line1'];
            $v['apartament'] = (string) ($a['address_line2'] ?? '');
            $v['localitate'] = (string) $a['city'];
            $v['cod_postal'] = (string) ($a['postcode'] ?? '');
            $v['telefon'] = (string) ($a['phone'] ?? '') !== '' ? (string) $a['phone'] : $v['telefon'];
            $parti = preg_split('/\s+/u', trim((string) $a['full_name']), 2) ?: [];
            if (count($parti) === 2) {
                [$v['prenume'], $v['nume']] = $parti;
            }
        }
        return $v;
    }

    /**
     * Endpointul din adresă și argumentul lui (`orders/2` → [orders, 2]; `view-order/1001` → [view-order, 1001];
     * `edit-address/billing` → [edit-address, billing]); null pentru o adresă care nu e a contului.
     *
     * @return array{0: ?string, 1: string}
     */
    private static function endpoint(string $cale): array
    {
        $parti = array_values(array_filter(explode('/', trim($cale, '/')), static fn (string $p): bool => $p !== ''));
        $e = $parti[0] ?? '';
        $arg = isset($parti[1]) ? rawurldecode($parti[1]) : '';
        if (!in_array($e, self::ENDPOINTURI, true) || count($parti) > 2) {
            return [null, ''];
        }
        $bun = match ($e) {
            '', 'edit-account', 'customer-logout', 'lost-password', 'downloads' => count($parti) <= 1,
            'orders' => $arg === '' || preg_match('/^[1-9][0-9]{0,5}$/', $arg) === 1,
            'view-order' => preg_match('/^[A-Za-z0-9_-]{1,50}$/', $arg) === 1,
            'edit-address' => $arg === '' || $arg === 'billing',
            default => false,
        };
        return $bun ? [$e, $arg] : [null, ''];
    }

    private function redirect(string $catre): void
    {
        header('Cache-Control: no-store, private');
        header('Location: ' . $catre, true, 302);
    }
}

<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use App\Support\CustomerAuth;
use App\Support\DateEvenimente\Alegere;
use App\Support\Hooks;
use App\Support\IpClient;
use App\Support\MailPoetCompat\Sincronizare;
use App\Support\OrderNumber;
use App\Support\Settings;
use App\Support\Statistici;
use App\Support\SursaComenzii;
use PDO;
use Throwable;

/**
 * Finalizarea comenzii magazinului WooCommerce mutat (pista L; docs/MAGAZIN-WC.md, „L. Checkout-ul și contul”), în pagina nouă,
 * în forma checkout-ului CMS-ului, pe coșul pistei G (Cos, aceleași prețuri, cupoane și totaluri ca în coș):
 *
 *  - câmpurile de facturare ale site-ului (cele ale checkout-ului WooCommerce de dinainte): prenumele, numele, firma și CUI-ul
 *    (opțional), țara, strada, apartamentul (opțional), localitatea, județul, codul poștal, telefonul, emailul; notele comenzii;
 *    „Creezi un cont?” (doar fără cont); bifa newsletterului (MailPoet, dacă e pornită); acordul cu termenii;
 *  - plasarea: coșul citit din nou (produsele, stocul, cupoanele cu adresa și contul clientului), contul nou dacă a fost cerut,
 *    comanda scrisă într-o tranzacție, în forma comenzilor importate (pista D), apoi coșul golit. O comandă fără nimic de plătit e
 *    plătită pe loc (DupaPlata); una de plătit așteaptă plata (pagina plății comenzii; plata cu cardul o aduce pista H).
 */
final class Checkout
{
    /** Câmpurile formularului: numele câmpului (`billing_…`, ca WooCommerce) => cheia valorii. */
    public const CAMPURI = [
        'billing_first_name' => 'prenume', 'billing_last_name' => 'nume', 'billing_company' => 'firma', 'billing_country' => 'tara',
        'billing_address_1' => 'strada', 'billing_address_2' => 'apartament', 'billing_city' => 'localitate', 'billing_state' => 'judet',
        'billing_postcode' => 'cod_postal', 'billing_phone' => 'telefon', 'billing_email' => 'email', 'order_comments' => 'note',
    ];

    /** Lungimile maxime (ale coloanelor comenzii). */
    private const MAXIM = ['prenume' => 100, 'nume' => 100, 'firma' => 255, 'tara' => 2, 'strada' => 255, 'apartament' => 255, 'localitate' => 120,
        'judet' => 100, 'cod_postal' => 20, 'telefon' => 30, 'email' => 190, 'note' => 2000];

    private const SESIUNE_VECHI = 'wc_checkout_valori';

    /** Valorile goale ale formularului. @return array<string, string> */
    public static function gol(): array
    {
        return array_merge(array_fill_keys(array_values(self::CAMPURI), ''), ['tara' => 'RO']);
    }

    /**
     * Valorile cu care se deschide formularul: cele trimise înainte (după o eroare, din sesiune, o dată), altfel ale contului logat
     * (numele și telefonul lui, adresa lui de facturare, firma din ultima lui comandă), altfel goale.
     *
     * @return array<string, string>
     */
    public static function valoriInitiale(PDO $db, ?int $contId): array
    {
        $v = self::gol();
        if (session_status() === PHP_SESSION_ACTIVE && is_array($_SESSION[self::SESIUNE_VECHI] ?? null)) {
            foreach ($_SESSION[self::SESIUNE_VECHI] as $k => $x) {
                if (is_string($k) && array_key_exists($k, $v) && is_string($x)) {
                    $v[$k] = $x;
                }
            }
            unset($_SESSION[self::SESIUNE_VECHI]);
            return $v;
        }
        if ($contId === null) {
            return $v;
        }
        $cont = Conturi::dupaId($db, $contId);
        if ($cont !== null) {
            $v['prenume'] = (string) $cont['first_name'];
            $v['nume'] = (string) $cont['last_name'];
            $v['telefon'] = (string) ($cont['phone'] ?? '');
            $v['email'] = (string) $cont['email'];
        }
        $a = Conturi::adresa($db, $contId);
        if ($a !== null) {
            [$tara, $judet] = Tari::dinJudet((string) $a['county']);
            $v['tara'] = $tara;
            $v['judet'] = $judet;
            $v['strada'] = (string) $a['address_line1'];
            $v['apartament'] = (string) ($a['address_line2'] ?? '');
            $v['localitate'] = (string) $a['city'];
            $v['cod_postal'] = (string) ($a['postcode'] ?? '');
            if ((string) ($a['phone'] ?? '') !== '') {
                $v['telefon'] = (string) $a['phone'];
            }
        }
        $q = $db->prepare('SELECT billing_company_name FROM orders WHERE user_id = ? AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 1');
        $q->execute([$contId]);
        $v['firma'] = (string) ($q->fetchColumn() ?: '');
        return $v;
    }

    /** Ține valorile trimise pentru formularul de după o eroare (fără parolă: formularul n-are). @param array<string, string> $v */
    public static function tineValori(array $v): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::SESIUNE_VECHI] = array_intersect_key($v, self::gol());
        }
    }

    /** Valorile trimise (POST), curățate și tăiate la lungimea coloanei. @return array<string, string> */
    public static function dinCerere(array $post): array
    {
        $v = self::gol();
        foreach (self::CAMPURI as $camp => $cheie) {
            $x = $post[$camp] ?? '';
            if (!is_string($x)) {
                continue;
            }
            $x = $cheie === 'note' ? trim(str_replace("\r\n", "\n", $x)) : trim((string) preg_replace('/\s+/u', ' ', $x));
            $x = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $x);
            $v[$cheie] = mb_substr($x, 0, self::MAXIM[$cheie]);
        }
        $v['tara'] = strtoupper($v['tara']);
        $v['email'] = mb_strtolower($v['email']);
        return $v;
    }

    /**
     * Erorile câmpurilor (câmpul => mesajul), goale dacă formularul e bun. Ca WooCommerce: câmpurile obligatorii, adresa de email,
     * telefonul, codul poștal românesc (6 cifre), județul României din listă.
     *
     * @param array<string, string> $v
     * @return array<string, string>
     */
    public static function erori(array $v): array
    {
        $e = [];
        $obligatorii = ['prenume' => 'Prenumele', 'nume' => 'Numele', 'tara' => 'Țara', 'strada' => 'Strada', 'localitate' => 'Localitatea',
            'cod_postal' => 'Codul poștal', 'telefon' => 'Telefonul', 'email' => 'Adresa de email'];
        if ($v['tara'] === 'RO') {
            $obligatorii['judet'] = 'Județul';
        }
        foreach ($obligatorii as $k => $nume) {
            if ($v[$k] === '') {
                $e[$k] = $nume . ' este obligatoriu.';
            }
        }
        if (!isset($e['tara']) && !Tari::exista($v['tara'])) {
            $e['tara'] = 'Alege o țară din listă.';
        }
        if ($v['tara'] === 'RO' && !isset($e['judet']) && !isset(Tari::judete()[$v['judet']])) {
            $e['judet'] = 'Alege județul din listă.';
        }
        if (!isset($e['email']) && filter_var($v['email'], FILTER_VALIDATE_EMAIL) === false) {
            $e['email'] = 'Adresa de email nu este validă.';
        }
        if (!isset($e['telefon']) && preg_match('/^\+?[0-9 ().\/-]{6,30}$/', $v['telefon']) !== 1) {
            $e['telefon'] = 'Numărul de telefon nu este valid.';
        }
        if (!isset($e['cod_postal']) && $v['tara'] === 'RO' && preg_match('/^[0-9]{6}$/', str_replace(' ', '', $v['cod_postal'])) !== 1) {
            $e['cod_postal'] = 'Codul poștal are 6 cifre.';
        }
        return $e;
    }

    /**
     * Plasează comanda: coșul citit din nou, stocul, cupoanele (cu adresa și contul clientului), contul nou dacă a fost cerut, comanda
     * într-o tranzacție; apoi coșul golit, comanda ținută minte în sesiune, emailul contului nou, newsletterul, iar o comandă fără
     * nimic de plătit, plătită (DupaPlata).
     *
     * @param array<string, mixed> $cos coșul (modificat: cupoanele scoase, golit la succes)
     * @param array<string, string> $v valorile formularului (valide)
     * @param array{cont_nou: bool, newsletter: bool} $optiuni
     * @return array{ok: true, comanda: array<string, mixed>}|array{ok: false, erori: list<string>, campuri?: array<string, string>}
     */
    public static function plaseaza(PDO $db, array &$cos, array $v, ?int $contId, array $optiuni): array
    {
        $l = Cos::linii($db, $cos);
        $linii = $l['linii'];
        if ($l['scoase'] !== [] || $linii === []) {
            return ['ok' => false, 'erori' => $l['scoase'] !== [] ? array_map([self::class, 'text'], $l['scoase']) : ['Coșul tău este gol.']];
        }
        // Stocul gestionat, față de toate rândurile produsului (Cos::linii îl spune, dar lasă rândurile: aici nu trece).
        $peProdus = [];
        foreach ($linii as $x) {
            $id = (int) $x['produs']['wc_id'];
            $peProdus[$id] = ['produs' => $x['produs'], 'cant' => ($peProdus[$id]['cant'] ?? 0) + (int) $x['cant']];
        }
        foreach ($peProdus as $x) {
            $max = Produse::maxim($x['produs']);
            if ($max !== null && $x['cant'] > $max) {
                return ['ok' => false, 'erori' => [self::text(Cos::mesajStoc((string) $x['produs']['name'], $max))]];
            }
        }
        // Contul: unul nou cerut cu o adresă deja a unui cont nu se face (se intră în cel existent), ca WooCommerce.
        $contNou = $contId === null && $optiuni['cont_nou'];
        if ($contNou && Conturi::dupaEmail($db, $v['email']) !== null) {
            return ['ok' => false, 'erori' => ['Există deja un cont cu adresa ' . $v['email'] . '. Autentifică-te ca să plasezi comanda din contul tău.'],
                'campuri' => ['email' => 'Adresa are deja un cont.']];
        }
        $inainte = $cos['cupoane'];
        $t = Cos::totaluri($db, $cos, $linii, $contId);
        $erori = array_map([self::class, 'text'], $t['scoase']);
        foreach ($t['cupoane'] as $a) {
            $m = self::cuponPentruAdresa($db, $a['cupon'], $v['email'], $contId);
            if ($m !== null) {
                $erori[] = $m;
                $cos['cupoane'] = array_values(array_filter($cos['cupoane'], static fn (string $c): bool => mb_strtolower($c) !== mb_strtolower((string) $a['cod'])));
            }
        }
        if ($erori !== [] || $cos['cupoane'] !== $inainte) {
            // Totalul s-ar schimba: clientul îl vede întâi.
            return ['ok' => false, 'erori' => $erori !== [] ? $erori : ['Cupoanele coșului s-au schimbat. Verifică totalul și plasează din nou comanda.']];
        }

        $setari = Settings::all($db);
        // Numărul se rezervă înaintea tranzacției (contorul lui nu ține lacătul cât se scrie comanda); un număr rămas nefolosit
        // după un refuz din tranzacție e doar un gol în numerotare.
        $numar = OrderNumber::urmatorul($db, $setari);
        $cheie = 'wc_order_' . self::aleator(13);
        $acum = date('Y-m-d H:i:s');
        $gratuita = $t['total'] <= 0.0;
        $ip = IpClient::adresa();
        $db->beginTransaction();
        try {
            self::verificaSubLacat($db, $linii, $t, $v['email'], $contId);
            if ($contNou) {
                $contId = Conturi::creeaza($db, $v['email'], $v['prenume'], $v['nume'], $v['telefon'], null, $ip, false);
            }
            $judet = Tari::judetComanda($v['tara'], $v['judet']);
            $coloane = [
                'order_number' => $numar, 'user_id' => $contId, 'status' => $gratuita ? 'processing' : 'pending_payment',
                'payment_status' => $gratuita ? 'paid' : 'unpaid', 'payment_method' => $gratuita ? 'fara_plata' : 'stripe',
                'paid_at' => $gratuita ? $acum : null, 'paid_amount' => $gratuita ? 0 : null,
                'shipping_method' => 'fara', 'shipping_cost' => 0, 'discount_total' => $t['reducere'], 'subtotal' => $t['subtotal'], 'total' => $t['total'],
                'coupon_code' => $t['cupoane'] !== [] ? mb_substr(implode(', ', array_column($t['cupoane'], 'cod')), 0, 100) : null,
                'notes' => $v['note'] !== '' ? $v['note'] : null,
                'billing_first_name' => $v['prenume'], 'billing_last_name' => $v['nume'], 'billing_email' => $v['email'], 'billing_phone' => $v['telefon'],
                'billing_address_line1' => $v['strada'], 'billing_address_line2' => $v['apartament'] !== '' ? $v['apartament'] : null,
                'billing_city' => $v['localitate'], 'billing_county' => mb_substr($judet, 0, 120), 'billing_postcode' => $v['cod_postal'],
                'billing_is_company' => $v['firma'] !== '' ? 1 : 0, 'billing_company_name' => $v['firma'] !== '' ? $v['firma'] : null,
                'shipping_same_as_billing' => 1, 'shipping_first_name' => $v['prenume'], 'shipping_last_name' => $v['nume'], 'shipping_phone' => $v['telefon'],
                'shipping_address_line1' => $v['strada'], 'shipping_address_line2' => $v['apartament'] !== '' ? $v['apartament'] : null,
                'shipping_city' => $v['localitate'], 'shipping_county' => mb_substr($judet, 0, 120), 'shipping_postcode' => $v['cod_postal'] !== '' ? $v['cod_postal'] : null,
                'terms_accepted_at' => $acum, 'created_at' => $acum, 'updated_at' => $acum,
                'wc_order_key' => $cheie, 'wc_status' => $gratuita ? 'wc-processing' : 'wc-pending', 'wc_rambursat' => 0,
            ];
            $db->prepare('INSERT INTO orders (`' . implode('`, `', array_keys($coloane)) . '`) VALUES (' . implode(', ', array_fill(0, count($coloane), '?')) . ')')
                ->execute(array_values($coloane));
            $id = (int) $db->lastInsertId();
            $rand = $db->prepare('INSERT INTO order_items (order_id, product_id, product_name, quantity, unit_price, line_total, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $meta = $db->prepare('INSERT INTO order_item_meta (order_item_id, cheie, valoare) VALUES (?, ?, ?)');
            foreach ($linii as $x) {
                $rand->execute([$id, (int) $x['produs']['id'], mb_substr((string) $x['produs']['name'], 0, 255), (int) $x['cant'], round((float) $x['pret'], 2),
                    round((float) $x['subtotal'], 2), $acum]);
                $idRand = (int) $db->lastInsertId();
                foreach ($x['date'] as [$eticheta, $valoare]) {
                    $meta->execute([$idRand, mb_substr($eticheta, 0, 255), $valoare]);
                }
                // Pista K: data aleasă a unui produs-eveniment, și în cheile ascunse (id-ul și ziua ei: lista participanților).
                if (is_array($x['data'] ?? null)) {
                    foreach (Alegere::meta($x['data']) as [$cheieAscunsa, $valoare]) {
                        $meta->execute([$idRand, $cheieAscunsa, $valoare]);
                    }
                }
            }
            // Folosirile cupoanelor (ca WooCommerce la o comandă în așteptare sau plătită): limita lor de acum încolo le numără.
            $folosire = $db->prepare('INSERT INTO cupoane_folosiri (coupon_id, user_id, email_hash, order_id, created_at) VALUES (?, ?, ?, ?, ?)');
            foreach ($t['cupoane'] as $a) {
                $folosire->execute([(int) $a['cupon']['id'], $contId, hash('sha256', $v['email']), $id, $acum]);
                // Un cupon unic (făcut în panou sau de o automatizare) se folosește o singură dată, ca la checkout-ul CMS-ului.
                if ((int) ($a['cupon']['is_unique'] ?? 0) === 1) {
                    $u = $db->prepare('UPDATE coupons SET used_at = ? WHERE id = ? AND is_unique = 1 AND used_at IS NULL');
                    $u->execute([$acum, (int) $a['cupon']['id']]);
                    if ($u->rowCount() !== 1) {
                        throw new \DomainException('Cuponul „' . $a['cod'] . '” a fost deja folosit.');
                    }
                }
            }
            if ($gratuita) {
                $db->prepare('INSERT INTO order_notes (order_id, nota, pentru_client, autor, created_at) VALUES (?, ?, 0, ?, ?)')
                    ->execute([$id, 'Comanda nu are nimic de plătit: a trecut direct în procesare.', 'sistem', $acum]);
            }
            if ($contId !== null) {
                Conturi::scrieAdresa($db, $contId, $v);
            }
            $db->commit();
        } catch (\DomainException $e) {
            // Un refuz verificat sub lacăt (cuponul, stocul): nimic scris, clientul vede motivul.
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'erori' => [$e->getMessage()]];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('ANDAXI-CMS: checkout: comanda nu s-a putut scrie (' . get_class($e) . ': ' . $e->getMessage() . ')');
            return ['ok' => false, 'erori' => ['Comanda nu a putut fi plasată. Încearcă din nou peste câteva momente.']];
        }

        Cos::goleste($cos);
        Comenzi::tineMinte($id);
        if ($contNou && $contId !== null) {
            CustomerAuth::login($contId);
            $cont = Conturi::dupaId($db, $contId);
            if ($cont !== null) {
                Conturi::emailParola($db, $cont, Conturi::jetonNou($db, $contId, Conturi::ORE_CONT_NOU), true);
            }
        }
        foreach ([
            // Contul nou în lista utilizatorilor WordPress (MailPoet), după tranzacție: poate trimite un email, iar un eșec nu strică comanda.
            static fn () => $contNou && $contId !== null ? Sincronizare::contCreat($db, $contId, $v['email'], $v['prenume'], $v['nume'], $ip) : null,
            static fn () => Sincronizare::optinCheckout($db, $v['email'], $v['prenume'], $v['nume'], $optiuni['newsletter'], $ip, $setari, $contId),
            // Contul nou, anunțat pluginurilor (automatizările „Cont nou creat”, pista J), după lista lui MailPoet și bifa newsletterului.
            static fn () => $contNou && $contId !== null ? Hooks::ruleaza('cont.creat', $db, $contId, $v['email']) : null,
            static fn () => SursaComenzii::salveaza($db, $id, $setari),
            static fn () => Statistici::laComanda($db, $id),
            static fn () => Hooks::ruleaza('comanda.plasata', $db, $id),
        ] as $pas) {
            try {
                $pas();
            } catch (Throwable $e) {
                error_log('ANDAXI-CMS: checkout: după comanda ' . $numar . ' (' . get_class($e) . ')');
            }
        }
        if ($gratuita) {
            DupaPlata::ruleaza($db, $id, 'checkout');
        }
        return ['ok' => true, 'comanda' => (array) Comenzi::dupaId($db, $id)];
    }

    /**
     * Verificările care trebuie să fie adevărate în clipa scrierii (în tranzacție, sub lacăt pe rândurile cupoanelor și ale produselor,
     * ca două plasări simultane să nu treacă amândouă): fiecare cupon din nou (limitele, perioada, cel unic, restricțiile față de
     * client) și stocul gestionat al fiecărui produs, minus ce țin comenzile încă neplătite ale altora (rezervat()). Un refuz e o
     * \DomainException cu mesajul clientului.
     *
     * @param list<array<string, mixed>> $linii
     * @param array<string, mixed> $t totalurile
     */
    private static function verificaSubLacat(PDO $db, array $linii, array $t, string $email, ?int $contId): void
    {
        // Pista K: data aleasă a fiecărui produs-eveniment, sub lacăt (o dată ascunsă, ștearsă sau trecută între timp oprește plasarea).
        $azi = Alegere::azi();
        foreach ($linii as $l) {
            if (!is_array($l['data'] ?? null)) {
                continue;
            }
            $q = $db->prepare('SELECT product_id, data_inceput, activ FROM produse_date WHERE id = ? FOR UPDATE');
            $q->execute([(int) $l['data']['id']]);
            $d = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($d) || (int) $d['product_id'] !== (int) $l['produs']['id'] || (int) $d['activ'] !== 1 || substr((string) $d['data_inceput'], 0, 10) < $azi) {
                throw new \DomainException('Data aleasă pentru „' . (string) $l['produs']['name'] . '” nu mai este disponibilă. Scoate produsul din coș și alege altă dată.');
            }
        }
        foreach ($t['cupoane'] as $a) {
            $q = $db->prepare('SELECT * FROM coupons WHERE id = ? FOR UPDATE');
            $q->execute([(int) $a['cupon']['id']]);
            $c = $q->fetch(PDO::FETCH_ASSOC);
            $m = !is_array($c) ? Cupon::mesajInexistent((string) $a['cod'])
                : (Cupon::valideaza($db, $c, $linii, (float) $t['subtotal'], $contId, []) ?? self::cuponPentruAdresa($db, $c, $email, $contId));
            if ($m !== null) {
                throw new \DomainException(self::text($m));
            }
        }
        $cantitati = [];
        $nume = [];
        foreach ($linii as $l) {
            $id = (int) $l['produs']['id'];
            $cantitati[$id] = ($cantitati[$id] ?? 0) + (int) $l['cant'];
            $nume[$id] = (string) $l['produs']['name'];
        }
        if ($cantitati === []) {
            return;
        }
        $semne = implode(',', array_fill(0, count($cantitati), '?'));
        $q = $db->prepare('SELECT id, stock, out_of_stock FROM products WHERE id IN (' . $semne . ') ORDER BY id FOR UPDATE');
        $q->execute(array_keys($cantitati));
        $rezervat = self::rezervat($db, array_keys($cantitati));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $id = (int) $p['id'];
            if ((int) $p['out_of_stock'] === 1) {
                throw new \DomainException('„' . $nume[$id] . '” nu mai este în stoc. Scoate-l din coș și încearcă din nou.');
            }
            if ((int) $p['stock'] > 0) {
                $liber = (int) $p['stock'] - ($rezervat[$id] ?? 0);
                if ($cantitati[$id] > $liber) {
                    throw new \DomainException(self::text(Cos::mesajStoc($nume[$id], max(0, $liber))));
                }
            }
        }
    }

    /**
     * Cât din stocul fiecărui produs țin comenzile plasate aici al căror stoc n-a scăzut încă: cele în așteptarea plății din ultima oră
     * (ca stocul ținut de WooCommerce) și cele plătite fără nota stocului (DupaPlata încă nerulată, din ultimele două zile).
     *
     * @param list<int> $produse
     * @return array<int, int>
     */
    public static function rezervat(PDO $db, array $produse): array
    {
        if ($produse === []) {
            return [];
        }
        $q = $db->prepare('SELECT i.product_id, SUM(i.quantity) FROM order_items i JOIN orders o ON o.id = i.order_id
            WHERE i.product_id IN (' . implode(',', array_fill(0, count($produse), '?')) . ') AND o.wc_id IS NULL AND o.deleted_at IS NULL AND (
                (o.status = \'pending_payment\' AND o.created_at >= ?)
                OR (o.payment_status = \'paid\' AND o.created_at >= ? AND NOT EXISTS (SELECT 1 FROM order_notes n WHERE n.order_id = o.id AND n.autor = \'sistem:stoc\')))
            GROUP BY i.product_id');
        $q->execute([...$produse, date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() - 172800)]);
        $r = [];
        foreach ($q->fetchAll(PDO::FETCH_NUM) as [$id, $n]) {
            $r[(int) $id] = (int) $n;
        }
        return $r;
    }

    /**
     * Restricțiile unui cupon față de client (ca WooCommerce la checkout): adresele permise (`wc_emailuri_json`, cu `*` ca orice
     * șir), clienții permiși ai unui cupon din panou (fără cont: nu e al lui), limita pe client a unui oaspete (după amprenta adresei).
     * Mesajul, sau null dacă se poate folosi.
     */
    public static function cuponPentruAdresa(PDO $db, array $c, string $email, ?int $contId): ?string
    {
        $cod = (string) $c['code'];
        $adrese = json_decode((string) ($c['wc_emailuri_json'] ?? ''), true);
        if (is_array($adrese) && $adrese !== []) {
            $permis = false;
            foreach ($adrese as $a) {
                if (is_string($a) && $a !== '' && preg_match('/^' . str_replace('\*', '.*', preg_quote(mb_strtolower(trim($a)), '/')) . '$/u', $email) === 1) {
                    $permis = true;
                    break;
                }
            }
            if (!$permis) {
                return 'Ne pare rău, cuponul „' . $cod . '” nu este valabil pentru adresa ta de email.';
            }
        }
        $clienti = json_decode((string) ($c['allowed_user_ids_json'] ?? ''), true);
        if (is_array($clienti) && array_filter($clienti, 'is_numeric') !== [] && ($contId === null || !in_array($contId, array_map('intval', $clienti), true))) {
            return 'Ne pare rău, cuponul „' . $cod . '” nu este al tău.';
        }
        $limita = (int) ($c['wc_limita_per_client'] ?? 0);
        if ($limita > 0) {
            $q = $db->prepare('SELECT COUNT(*) FROM cupoane_folosiri f WHERE f.coupon_id = ? AND (f.email_hash = ?' . ($contId !== null ? ' OR f.user_id = ?' : '') . ') AND '
                . Cupon::folosireActiva());
            $q->execute($contId !== null ? [(int) $c['id'], hash('sha256', $email), $contId] : [(int) $c['id'], hash('sha256', $email)]);
            if ((int) $q->fetchColumn() >= $limita) {
                return 'Limita de utilizare a cuponului „' . $cod . '” a fost atinsă pentru adresa ta.';
            }
        }
        return null;
    }

    /** Un mesaj HTML al coșului (scris de cod, cu numele scăpate) ca text simplu. */
    public static function text(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Un șir aleator de litere și cifre (cheia comenzii, ca `wc_order_<13>` al WooCommerce). */
    private static function aleator(int $n): string
    {
        $alfabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $s = '';
        for ($i = 0; $i < $n; $i++) {
            $s .= $alfabet[random_int(0, 61)];
        }
        return $s;
    }
}

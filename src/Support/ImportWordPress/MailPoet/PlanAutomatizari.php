<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\MailPoet;

use App\Support\Automatizari\Catalog;

/**
 * Planul automatizărilor MailPoet (motorul nou al MailPoet: `mailpoet_automations`, versiunile, rulările) în pluginul `automatizari`
 * (pista J; docs/MAGAZIN-WC.md, „J. Automatizările newsletterului”), doar citit din baza WordPress (SursaMailPoet), fără nicio scriere:
 *
 *  - fluxurile din coș nu; celelalte cu pașii versiunii curente: `mailpoet:someone-subscribes` → „Abonat nou (confirmat)” cu listele
 *    (după `mailpoet_id`), `mailpoet:wp-user-registered` (fără roluri) → „Cont nou creat”, `woocommerce:buys-a-product` cu `to` =
 *    `wc-completed` → „Comanda e livrată” cu produsele (după `products.wc_id`), `core:delay` → „Așteaptă”, `mailpoet:send-email` →
 *    „Trimite email” (`automation` = marketing, `automation_transactional` = email de serviciu după cumpărare); meta
 *    `mailpoet:run-once-per-subscriber` → fără reintrare (altfel cu reintrare, ca MailPoet). Un flux activ în MailPoet e activ și pe
 *    site-ul nou (decizia proprietarului), cât trece de verificarea fluxului; o ciornă rămâne ciornă;
 *  - emailurile pașilor (și cele cu cozi trimise ale acelorași fluxuri), cu corpul editorului trecut în blocurile builderului
 *    (EmailMailPoet) și randarea MailPoet din export, păstrată doar pentru „vezi în browser” al trimiterilor vechi;
 *  - rulările (cu pasul lor, cele în curs de la pasul programat), jurnalul lor și trimiterile din cozile vechi, cu deschiderile și
 *    clicurile; „o singură dată pe persoană” rămâne adevărat (cheia rulării importate e cea a motorului).
 *
 * NU (importul nu pornește): un declanșator, un pas sau un argument necunoscut, filtrele unui pas, `core:if-else`, mai mulți
 * declanșatori sau un flux ramificat, o listă sau un produs al declanșatorului care nu se importă, un email lipsă, șters sau gol
 * folosit de un flux activ, un email tranzacțional care nu stă imediat după declanșatorul unei comenzi, un bloc sau un cod scurt
 * necunoscut (EmailMailPoet: și blocul „coupon”). Doar numere și id-uri în ieșire.
 */
final class PlanAutomatizari
{
    /** Declanșatorii MailPoet → declanșatorii motorului. */
    public const DECLANSATOARE = ['mailpoet:someone-subscribes' => 'abonat_confirmat', 'mailpoet:wp-user-registered' => 'cont_creat',
        'woocommerce:buys-a-product' => 'comanda_finalizata'];

    /** Unitățile pasului `core:delay` → unitățile pasului „Așteaptă”. */
    public const UNITATI = ['MINUTES' => 'minute', 'HOURS' => 'ore', 'DAYS' => 'zile', 'WEEKS' => 'saptamani'];

    /**
     * Argumentele știute ale fiecărui declanșator și pas MailPoet importat. Unul în plus e NU (un argument necunoscut ar schimba
     * fluxul pe site-ul de azi, iar importul l-ar lăsa deoparte fără să spună). La `mailpoet:send-email`, în afară de `email_id` și
     * `name`, argumentele sunt copia câmpurilor emailului (subiectul, expeditorul, preheader-ul, campania GA), citite din email;
     * `email_wp_post_id` (editorul nou) doar gol.
     */
    public const ARGUMENTE = [
        'mailpoet:someone-subscribes' => ['segment_ids'],
        'mailpoet:wp-user-registered' => ['roles'],
        'woocommerce:buys-a-product' => ['product_ids', 'to'],
        'core:delay' => ['delay', 'delay_type'],
        'mailpoet:send-email' => ['email_id', 'name', 'subject', 'preheader', 'sender_name', 'sender_address', 'reply_to_name', 'reply_to_address',
            'ga_campaign', 'email_wp_post_id'],
    ];

    /** Cel mult atâtea liste sau produse într-un declanșator (cât citește motorul din setări: Catalog::iduri). */
    public const MAX_IDURI = 50;

    /** @var list<string> */
    public array $probleme = [];
    /** @var list<string> */
    public array $avertismente = [];
    /** @var list<string> */
    public array $info = [];
    /** @var array<int, array<string, mixed>> mailpoet_id → fluxul */
    public array $fluxuri = [];
    /** @var array<int, array<string, mixed>> mailpoet_id → emailul */
    public array $emailuri = [];
    /** @var array<int, array<string, mixed>> mailpoet_id → rularea */
    public array $rulari = [];
    /** @var list<array<string, mixed>> trimiterile din cozile vechi */
    public array $trimiteri = [];
    /** @var array<int, int> coada → emailul MailPoet al ei (toate cozile emailurilor importate) */
    public array $coziEmail = [];
    /** @var list<int> produsele WooCommerce (wc_id) cerute de declanșatori */
    public array $produseCerute = [];

    /** Cheia pasului în motor, după id-ul MailPoet (aceeași la fiecare aplicare). */
    public static function cheie(string $idMailPoet): string
    {
        return preg_match('/^[a-z0-9_]{1,17}$/D', $idMailPoet) === 1 ? 'mp' . $idMailPoet : 'mp' . substr(hash('sha256', $idMailPoet), 0, 16);
    }

    /**
     * @param array<int, true>|null $produseWc produsele WooCommerce ale planului magazinului (wc_id), sau null fără el (atunci se
     *                                         verifică la scriere, după `products.wc_id`)
     */
    public static function fa(SursaMailPoet $m, PlanMailPoet $p, ?array $produseWc): self
    {
        $pa = new self();
        $emailuriMp = [];
        foreach ($m->emailuriAutomatizari() as $e) {
            $emailuriMp[(int) $e['id']] = $e;
        }
        foreach ($m->automatizari() as $a) {
            $pa->planificaFlux($a, $p, $emailuriMp, $produseWc);
        }
        $pa->planificaEmailuri($m, $emailuriMp);
        $pa->planificaRulari($m, $p);
        $pa->planificaTrimiteri($m, $p, $emailuriMp);
        $active = count(array_filter($pa->fluxuri, static fn (array $f): bool => $f['stare'] === 'activa'));
        $pa->info[] = sprintf('automatizări %d (active %d), pași %d, emailuri %d, rulări %d (în curs %d), trimiteri %d, cozi legate de emailuri %d',
            count($pa->fluxuri), $active, array_sum(array_map(static fn (array $f): int => count($f['pasi']), $pa->fluxuri)), count($pa->emailuri),
            count($pa->rulari), count(array_filter($pa->rulari, static fn (array $r): bool => $r['stare'] === 'activa')), count($pa->trimiteri), count($pa->coziEmail));
        return $pa;
    }

    /** Ce se raportează (doar numere). @return array<string, int> */
    public function raport(): array
    {
        return ['automatizari' => count($this->fluxuri), 'emailuri' => count($this->emailuri), 'rulari' => count($this->rulari), 'trimiteri' => count($this->trimiteri),
            'cozi' => count($this->coziEmail)];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<int, array<string, mixed>> $emailuriMp
     * @param array<int, true>|null $produseWc
     */
    private function planificaFlux(array $a, PlanMailPoet $p, array $emailuriMp, ?array $produseWc): void
    {
        $id = (int) $a['id'];
        $ce = 'automatizarea MailPoet ' . $id;
        $pasi = $a['pasi'];
        if (!is_array($pasi) || !is_array($pasi['root'] ?? null)) {
            $this->probleme[] = $ce . ' n-are pașii citibili (versiunea curentă)';
            return;
        }
        $nu = [];
        $root = $pasi['root'];
        $urmatori = self::urmatori($root);
        if (count($urmatori) !== 1) {
            $this->probleme[] = $ce . (count($urmatori) === 0 ? ' n-are declanșator' : ' are ' . count($urmatori) . ' declanșatori (motorul are unul pe flux)');
            return;
        }
        $declansator = $pasi[$urmatori[0]] ?? null;
        $cheieMp = is_array($declansator) ? (string) ($declansator['key'] ?? '') : '';
        if (!isset(self::DECLANSATOARE[$cheieMp])) {
            $this->probleme[] = $ce . ' are declanșatorul MailPoet necunoscut „' . mb_substr($cheieMp, 0, 60) . '”';
            return;
        }
        if (self::areFiltre($declansator)) {
            $nu[] = 'declanșatorul are filtre (motorul nu le are)';
        }
        $args = is_array($declansator['args'] ?? null) ? $declansator['args'] : [];
        array_push($nu, ...self::argumenteNecunoscute($cheieMp, $declansator['args'] ?? null));
        $setari = [];
        switch ($cheieMp) {
            case 'mailpoet:someone-subscribes':
                // O listă goală (sau lipsă) = oricare listă, ca la MailPoet; altfel doar id-uri, fără nimic lăsat deoparte în tăcere.
                $liste = Catalog::iduri($args['segment_ids'] ?? [], self::MAX_IDURI);
                if (!self::listaIduri($args['segment_ids'] ?? [], self::MAX_IDURI)) {
                    $nu[] = 'listele declanșatorului „abonat nou” (segment_ids) nu sunt o listă de cel mult ' . self::MAX_IDURI . ' id-uri';
                }
                foreach ($liste as $l) {
                    if (!isset($p->liste[$l])) {
                        $nu[] = 'lista MailPoet ' . $l . ' a declanșatorului nu se importă (ștearsă, dinamică sau necunoscută)';
                    }
                }
                $setari = ['liste_mp' => $liste, 'doar_noi' => false];
                break;
            case 'mailpoet:wp-user-registered':
                if ((array) ($args['roles'] ?? []) !== []) {
                    $nu[] = 'declanșatorul „cont nou” are roluri WordPress (' . count((array) $args['roles']) . '), pe care site-ul nou nu le are';
                }
                break;
            case 'woocommerce:buys-a-product':
                $to = is_string($args['to'] ?? null) ? $args['to'] : '';
                if ($to !== 'wc-completed') {
                    $nu[] = 'declanșatorul „cumpără un produs” pornește la starea „' . mb_substr($to, 0, 30) . '” a comenzii (motorul are doar comanda finalizată, '
                        . 'wc-completed)';
                }
                // Măcar un produs: în motor, un declanșator fără produse pornește la orice comandă (și emailul de serviciu ar pleca la
                // orice cumpărător), nu doar la produsele alese în MailPoet.
                $produse = Catalog::iduri($args['product_ids'] ?? [], self::MAX_IDURI);
                if ($produse === [] || !self::listaIduri($args['product_ids'] ?? null, self::MAX_IDURI)) {
                    $nu[] = 'produsele declanșatorului „cumpără un produs” (product_ids) nu sunt o listă de 1–' . self::MAX_IDURI . ' id-uri';
                }
                if ($produseWc !== null && ($lipsa = array_values(array_filter($produse, static fn (int $x): bool => !isset($produseWc[$x])))) !== []) {
                    $nu[] = 'produsele WooCommerce ' . implode(', ', $lipsa) . ' ale declanșatorului nu sunt în importul magazinului';
                }
                $this->produseCerute = array_values(array_unique(array_merge($this->produseCerute, $produse)));
                $setari = ['produse_wc' => $produse, 'doar_prima' => false];
                break;
        }
        // Pașii, unul după altul, de la declanșator.
        $lista = [];
        $vazute = [];
        $urm = self::urmatori($declansator);
        if (count($urm) > 1) {
            $nu[] = 'fluxul se ramifică după declanșator';
        }
        $idPas = $urm[0] ?? null;
        while ($idPas !== null) {
            if (isset($vazute[$idPas])) {
                $nu[] = 'pașii fac o buclă';
                break;
            }
            $vazute[$idPas] = true;
            $pas = $pasi[$idPas] ?? null;
            if (!is_array($pas)) {
                $nu[] = 'un pas lipsește din versiune';
                break;
            }
            $cheiePas = (string) ($pas['key'] ?? '');
            if (self::areFiltre($pas)) {
                $nu[] = 'pasul „' . mb_substr($cheiePas, 0, 60) . '” are filtre (motorul nu le are)';
            }
            $ap = is_array($pas['args'] ?? null) ? $pas['args'] : [];
            if (isset(self::ARGUMENTE[$cheiePas])) {
                array_push($nu, ...self::argumenteNecunoscute($cheiePas, $pas['args'] ?? null));
            }
            if ($cheiePas === 'core:delay') {
                $unitate = is_string($ap['delay_type'] ?? null) ? (self::UNITATI[strtoupper($ap['delay_type'])] ?? null) : null;
                // Doar un număr întreg (o așteptare de 1,5 ore nu devine în tăcere una de o oră).
                $d = $ap['delay'] ?? null;
                $cat = is_int($d) || (is_string($d) && preg_match('/^\d{1,4}$/D', $d) === 1) ? (int) $d : 0;
                if ($unitate === null || $cat < 1 || $cat > 1000) {
                    $nu[] = 'pasul „core:delay” are o așteptare pe care motorul n-o are (' . mb_substr((string) ($ap['delay'] ?? ''), 0, 10) . ' '
                        . mb_substr((string) ($ap['delay_type'] ?? ''), 0, 20) . ')';
                }
                $lista[] = ['cheie' => self::cheie((string) $idPas), 'mailpoet_pas' => (string) $idPas, 'tip' => 'asteapta',
                    'setari' => ['cat' => max(1, min(1000, $cat)), 'unitate' => $unitate ?? 'zile']];
            } elseif ($cheiePas === 'mailpoet:send-email') {
                $emailId = is_int($ap['email_id'] ?? null) || (is_string($ap['email_id'] ?? null) && ctype_digit($ap['email_id'])) ? (int) $ap['email_id'] : 0;
                if (!empty($ap['email_wp_post_id'])) {
                    $nu[] = 'emailul pasului „mailpoet:send-email” e făcut cu editorul nou (email_wp_post_id), pe care importul nu-l aduce';
                }
                $e = $emailuriMp[$emailId] ?? null;
                if ($e === null || $e['deleted_at'] !== null) {
                    $nu[] = 'emailul MailPoet ' . $emailId . ' al unui pas lipsește sau e șters';
                }
                $serviciu = is_array($e) && (string) $e['type'] === 'automation_transactional';
                $lista[] = ['cheie' => self::cheie((string) $idPas), 'mailpoet_pas' => (string) $idPas, 'tip' => 'email',
                    'setari' => ['email_mp' => $emailId] + ($serviciu ? ['serviciu' => true] : []), 'nume_email' => trim((string) ($ap['name'] ?? ''))];
            } elseif ($cheiePas === 'core:if-else') {
                $nu[] = 'pasul „core:if-else” (ramurile Dacă / altfel ale MailPoet), pe care importul nu-l aduce';
            } else {
                $nu[] = 'pasul MailPoet necunoscut „' . mb_substr($cheiePas, 0, 60) . '”';
            }
            $urm = self::urmatori($pas);
            if (count($urm) > 1) {
                $nu[] = 'fluxul se ramifică după pasul „' . mb_substr($cheiePas, 0, 60) . '”';
            }
            $idPas = $urm[0] ?? null;
        }
        // Emailul tranzacțional: doar la declanșatorul comenzii, imediat după el (ca la MailPoet; Flux::problemePornire).
        $inainte = true;
        foreach ($lista as $pas) {
            $serv = !empty($pas['setari']['serviciu']);
            if ($serv && (self::DECLANSATOARE[$cheieMp] !== 'comanda_finalizata' || !$inainte)) {
                $nu[] = 'emailul tranzacțional MailPoet ' . (int) $pas['setari']['email_mp'] . ' nu stă imediat după declanșatorul unei comenzi';
            }
            $inainte = $inainte && $serv;
        }
        $stare = match ((string) $a['status']) {
            'active' => 'activa',
            'deactivating' => 'oprita',
            default => 'ciorna',
        };
        if ((string) $a['status'] === 'deactivating') {
            $this->avertismente[] = $ce . ' se oprea în MailPoet (deactivating): pe site-ul nou e oprită, iar rulările ei în curs așteaptă pornirea ei';
        }
        if ($stare === 'activa' && $lista === []) {
            $nu[] = 'fluxul activ n-are niciun pas';
        }
        foreach (array_unique($nu) as $t) {
            $this->probleme[] = $ce . ': ' . $t;
        }
        $this->fluxuri[$id] = ['mailpoet_id' => $id, 'nume' => mb_substr(trim((string) $a['nume']) !== '' ? trim((string) $a['nume']) : 'Automatizare MailPoet ' . $id, 0, 190),
            'stare' => $stare, 'declansator' => self::DECLANSATOARE[$cheieMp], 'declansator_mp' => (string) $urmatori[0], 'setari' => $setari,
            'permite_reintrarea' => empty($a['meta']['mailpoet:run-once-per-subscriber']), 'pasi' => $lista, 'versiune' => (int) $a['versiune']];
    }

    /**
     * Emailurile: cele ale pașilor și cele cu cozi trimise ale acelorași fluxuri (după opțiunea `automationId`; un pas șters din flux
     * care a trimis ceva), cu blocurile builderului și randarea MailPoet. Unul nefolosit și fără nicio coadă nu se aduce.
     *
     * @param array<int, array<string, mixed>> $emailuriMp
     */
    private function planificaEmailuri(SursaMailPoet $m, array $emailuriMp): void
    {
        $folosite = [];
        foreach ($this->fluxuri as $f) {
            foreach ($f['pasi'] as $pas) {
                if ($pas['tip'] === 'email') {
                    $e = (int) $pas['setari']['email_mp'];
                    if (isset($folosite[$e]) && $folosite[$e]['flux'] !== $f['mailpoet_id']) {
                        $this->probleme[] = 'emailul MailPoet ' . $e . ' e folosit de două automatizări (' . $folosite[$e]['flux'] . ', ' . $f['mailpoet_id'] . ')';
                    }
                    $folosite[$e] = ['flux' => (int) $f['mailpoet_id'], 'nume' => (string) ($pas['nume_email'] ?? ''), 'activ' => $f['stare'] === 'activa'];
                }
            }
        }
        $optiuni = $m->optiuniEmail();
        $cozi = $m->cozi();
        $cuCozi = [];
        foreach ($cozi as $q) {
            $cuCozi[(int) $q['newsletter_id']] = true;
        }
        $nefolosite = 0;
        $preheader = 0;
        $ga = 0;
        $faraRandare = 0;
        foreach ($emailuriMp as $id => $e) {
            $flux = isset($folosite[$id]) ? $folosite[$id]['flux'] : (int) ($optiuni[$id]['automationId'] ?? 0);
            if (!isset($this->fluxuri[$flux]) || (!isset($folosite[$id]) && !isset($cuCozi[$id]))) {
                $nefolosite++;
                continue;
            }
            $ce = 'emailul MailPoet ' . $id . ' al automatizării ' . $flux;
            if (!empty($e['wp_post_id'])) {
                $this->probleme[] = $ce . ' e făcut cu editorul nou (o postare WordPress), pe care importul nu-l aduce';
                continue;
            }
            $conv = EmailMailPoet::converteste($e['body'] ?? null);
            foreach ($conv->probleme as $t) {
                $this->probleme[] = $ce . ': ' . $t;
            }
            foreach ($conv->avertismente as $t) {
                $this->avertismente[] = $ce . ': ' . $t;
            }
            if (isset($folosite[$id]) && $folosite[$id]['activ'] && $conv->blocuri === [] && $conv->probleme === []) {
                $this->probleme[] = $ce . ' e folosit de un flux activ, dar n-are niciun bloc';
            }
            $subiect = (string) $e['subject'];
            if (($coduri = EmailMailPoet::coduriNecunoscute($subiect)) !== []) {
                $this->probleme[] = $ce . ': subiectul are coduri scurte MailPoet pe care importul nu le aduce: ' . implode(', ', $coduri);
            }
            $preheader += trim((string) ($e['preheader'] ?? '')) !== '' ? 1 : 0;
            $ga += trim((string) ($e['ga_campaign'] ?? '')) !== '' ? 1 : 0;
            $randare = $m->randare($id);
            if ($randare === null) {
                foreach (array_reverse($cozi) as $q) {
                    if ((int) $q['newsletter_id'] === $id) {
                        [$h, $t] = PlanMailPoet::corp($q['newsletter_rendered_body']);
                        if ($h !== null) {
                            $randare = ['html' => $h, 'text' => $t];
                            break;
                        }
                    }
                }
            }
            $faraRandare += $randare === null && isset($cuCozi[$id]) ? 1 : 0;
            $nume = isset($folosite[$id]) && $folosite[$id]['nume'] !== '' ? $folosite[$id]['nume'] : $subiect;
            $this->emailuri[$id] = ['mailpoet_id' => $id, 'automatizare_mp' => $flux, 'nume' => mb_substr($nume !== '' ? $nume : 'Email', 0, 190),
                'subiect' => mb_substr($subiect, 0, 255), 'blocuri' => $conv->blocuri, 'hash' => (string) ($e['hash'] ?? ''), 'html' => $randare['html'] ?? null,
                'text' => $randare['text'] ?? null, 'tip' => (string) $e['type'], 'folosit' => isset($folosite[$id])];
        }
        foreach ($folosite as $id => $f) {
            if (!isset($this->emailuri[$id]) && isset($emailuriMp[$id]) && $emailuriMp[$id]['deleted_at'] === null) {
                $this->probleme[] = 'emailul MailPoet ' . $id . ' al automatizării ' . $f['flux'] . ' nu se poate aduce';
            }
        }
        if ($nefolosite > 0) {
            $this->info[] = $nefolosite . ' emailuri ale automatizărilor MailPoet nefolosite de un flux importat și fără nicio trimitere nu se importă';
        }
        if ($preheader > 0) {
            $this->avertismente[] = $preheader . ' emailuri ale automatizărilor au un text de previzualizare (preheader), pe care builderul nu-l are: nu se aduce';
        }
        if ($ga > 0) {
            $this->avertismente[] = $ga . ' emailuri ale automatizărilor aveau o campanie Google Analytics pe linkuri: linkurile noi n-o mai au';
        }
        if ($faraRandare > 0) {
            $this->avertismente[] = $faraRandare . ' emailuri trimise ale automatizărilor n-au randarea MailPoet (export sau coadă): „vezi în browser” al trimiterilor '
                . 'vechi arată emailul din builder';
        }
    }

    /** Rulările fluxurilor importate, cu jurnalul lor și pasul de acum (cele în curs). */
    private function planificaRulari(SursaMailPoet $m, PlanMailPoet $p): void
    {
        $subiecte = $m->subiecteRulari();
        $jurnale = $m->jurnaleRulari();
        $programati = $m->pasiProgramati();
        $faraAbonat = 0;
        foreach ($m->rulari() as $r) {
            $id = (int) $r['id'];
            $flux = $this->fluxuri[(int) $r['automation_id']] ?? null;
            if ($flux === null) {
                continue;
            }
            $abonat = null;
            $lista = null;
            $comanda = null;
            foreach ($subiecte[$id] ?? [] as $s) {
                match ($s['key']) {
                    'mailpoet:subscriber' => $abonat = (int) ($s['args']['subscriber_id'] ?? 0),
                    'mailpoet:segment' => $lista = (int) ($s['args']['segment_id'] ?? 0),
                    'woocommerce:order' => $comanda = (int) ($s['args']['order_id'] ?? 0),
                    default => null,
                };
            }
            if ($abonat === null || !isset($p->abonati[$abonat])) {
                $faraAbonat++;
                continue;
            }
            $intrata = SursaMailPoet::utc($r['created_at']) ?? date('Y-m-d H:i:s');
            $actualizata = SursaMailPoet::utc($r['updated_at']) ?? $intrata;
            $jurnal = [];
            $ultima = $intrata;
            foreach ($jurnale[$id] ?? [] as $l) {
                $la = SursaMailPoet::utc($l['started_at']) ?? $ultima;
                if ((string) $l['step_type'] === 'trigger') {
                    $jurnal[] = ['pas' => null, 'eveniment' => 'intrat', 'detalii' => $flux['declansator'], 'la' => $la];
                } else {
                    $jurnal[] = ['pas' => self::cheie((string) $l['step_id']), 'eveniment' => 'pas', 'detalii' => '', 'la' => $la];
                }
                $ultima = SursaMailPoet::utc($l['updated_at']) ?? $la;
            }
            if ($jurnal === [] || $jurnal[0]['eveniment'] !== 'intrat') {
                array_unshift($jurnal, ['pas' => null, 'eveniment' => 'intrat', 'detalii' => $flux['declansator'], 'la' => $intrata]);
            }
            $status = (string) $r['status'];
            $stare = match ($status) {
                'complete' => 'terminata',
                'running' => 'activa',
                default => 'iesita',
            };
            $motiv = match ($status) {
                'complete' => 'terminat',
                'running' => null,
                'cancelled' => 'anulata_mailpoet',
                default => 'eroare_mailpoet',
            };
            $pas = null;
            $urmatoarea = $actualizata;
            if ($stare === 'activa') {
                $next = trim((string) ($r['next_step_id'] ?? ''));
                $pas = $next !== '' ? self::cheie($next) : null;
                // O rulare în curs continuă de la pasul ei, care trebuie să fie un pas al fluxului importat (versiunea curentă): altfel
                // motorul ar scoate-o la prima trecere a cronului („pas_sters”), fără emailul ei. Pasul lipsă (o rulare a altei
                // versiuni, sau fără pasul următor) e NU: rularea se termină sau se anulează întâi în MailPoet.
                if ($pas === null || !in_array($pas, array_column($flux['pasi'], 'cheie'), true)) {
                    $this->probleme[] = 'rularea în curs ' . $id . ' a automatizării MailPoet ' . (int) $r['automation_id'] . ' e la un pas care nu e în versiunea '
                        . 'curentă a fluxului (' . ($next !== '' ? mb_substr($next, 0, 40) : 'fără pasul următor') . '); termin-o sau anuleaz-o în MailPoet înainte de import';
                }
                $urmatoarea = $programati[$id]['la'] ?? date('Y-m-d H:i:s');
                if ($pas !== null) {
                    $jurnal[] = ['pas' => $pas, 'eveniment' => 'pas', 'detalii' => '', 'la' => $ultima];
                }
            } else {
                $jurnal[] = ['pas' => null, 'eveniment' => 'iesit', 'detalii' => (string) $motiv, 'la' => $actualizata];
            }
            $this->rulari[$id] = ['mailpoet_id' => $id, 'automatizare_mp' => (int) $r['automation_id'], 'abonat_mp' => $abonat, 'lista_mp' => $lista,
                'comanda_wc' => $comanda, 'stare' => $stare, 'motiv' => $motiv, 'pas_curent' => $pas, 'pas_inceput_la' => $ultima, 'urmatoarea_la' => $urmatoarea,
                'intrata_la' => $intrata, 'terminata_la' => $stare === 'activa' ? null : $actualizata, 'jurnal' => $jurnal,
                'cu_abonat' => $flux['declansator'] !== 'comanda_finalizata'];
        }
        if ($faraAbonat > 0) {
            $this->info[] = $faraAbonat . ' rulări ale automatizărilor MailPoet fără abonatul lor (din coș sau șters) nu se importă';
        }
    }

    /**
     * Trimiterile din cozile emailurilor automatizărilor (sarcina are rularea și pasul în meta), cu deschiderile și clicurile; fiecare
     * coadă a unui email importat se leagă de emailul ei (și fără trimitere: „vezi în browser”, dezabonarea).
     *
     * @param array<int, array<string, mixed>> $emailuriMp
     */
    private function planificaTrimiteri(SursaMailPoet $m, PlanMailPoet $p, array $emailuriMp): void
    {
        $meta = $m->metaSarcini();
        $destinatari = [];
        foreach ($m->destinatari() as $d) {
            if ((int) $d['processed'] === 1) {
                $destinatari[(int) $d['task_id']][] = $d;
            }
        }
        $trimise = [];
        foreach ($m->trimise() as $t) {
            $trimise[(int) $t['queue_id']][(int) $t['subscriber_id']] = SursaMailPoet::utc($t['sent_at']);
        }
        $deschideri = [];
        foreach ($m->deschideri() as $o) {
            $deschideri[(int) $o['queue_id']][] = SursaMailPoet::utc($o['created_at']);
        }
        $clicuri = [];
        foreach ($m->clicuri() as $c) {
            $clicuri[(int) $c['queue_id']][] = ['la' => SursaMailPoet::utc($c['created_at']), 'numar' => max(1, (int) $c['count'])];
        }
        $peRularePas = [];
        $faraRulare = 0;
        $duble = 0;
        foreach ($m->cozi() as $q) {
            $qid = (int) $q['id'];
            $nl = (int) $q['newsletter_id'];
            if (!isset($emailuriMp[$nl]) || !isset($p->cozi[$qid])) {
                continue;
            }
            if (isset($this->emailuri[$nl])) {
                $this->coziEmail[$qid] = $nl;
            }
            $a = $meta[(int) $q['task_id']]['automation'] ?? null;
            $rulare = is_array($a) ? (int) ($a['run_id'] ?? 0) : 0;
            $procesati = $destinatari[(int) $q['task_id']] ?? [];
            if (!isset($this->rulari[$rulare]) || !isset($this->emailuri[$nl]) || count($procesati) !== 1) {
                $faraRulare++;
                continue;
            }
            $pas = self::cheie((string) ($a['step_id'] ?? ''));
            $d = $procesati[0];
            $ab = (int) $d['subscriber_id'];
            $o = array_values(array_filter($deschideri[$qid] ?? []));
            $c = $clicuri[$qid] ?? [];
            $laClic = array_values(array_filter(array_column($c, 'la')));
            $marketing = (string) $emailuriMp[$nl]['type'] === 'automation';
            $t = ['coada' => $qid, 'rulare_mp' => $rulare, 'pas_cheie' => $pas, 'email_mp' => $nl, 'abonat_mp' => isset($p->abonati[$ab]) ? $ab : null,
                'stare' => (int) $d['failed'] === 1 ? 'failed' : 'sent', 'eroare' => (int) $d['failed'] === 1 ? mb_substr((string) ($d['error'] ?? ''), 0, 1000) : null,
                'trimis_la' => $trimise[$qid][$ab] ?? SursaMailPoet::utc($q['processed_at']), 'deschis_la' => $o !== [] ? min($o) : null, 'deschideri' => count($o),
                'clic_la' => $laClic !== [] ? min($laClic) : null, 'clicuri' => (int) array_sum(array_column($c, 'numar')),
                'creat' => SursaMailPoet::utc($q['created_at']) ?? SursaMailPoet::utc($q['processed_at']) ?? date('Y-m-d H:i:s'), 'marketing' => $marketing];
            $k = $rulare . '|' . $pas;
            if (isset($peRularePas[$k])) {
                $duble++;
                $this->trimiteri[$peRularePas[$k]] = $t; // a doua coadă a aceluiași pas (o reîncercare): cea mai nouă
                continue;
            }
            $peRularePas[$k] = count($this->trimiteri);
            $this->trimiteri[] = $t;
            if ($marketing && $t['stare'] === 'sent') {
                $this->rulari[$rulare]['cu_abonat'] = true;
            }
        }
        if ($faraRulare > 0) {
            $this->info[] = $faraRulare . ' cozi ale emailurilor automatizărilor fără rularea lor importată: linkurile lor merg, statisticile lor rămân în MailPoet';
        }
        if ($duble > 0) {
            $this->info[] = $duble . ' cozi repetate ale aceluiași pas al unei rulări: se ia cea mai nouă';
        }
    }

    /** Id-urile pașilor de după un pas (`next_steps`). @param array<string, mixed> $pas @return list<string> */
    private static function urmatori(array $pas): array
    {
        $rez = [];
        foreach (is_array($pas['next_steps'] ?? null) ? $pas['next_steps'] : [] as $n) {
            if (is_array($n) && is_string($n['id'] ?? null) && $n['id'] !== '') {
                $rez[] = (string) $n['id'];
            }
        }
        return $rez;
    }

    /**
     * NU-urile argumentelor unui declanșator sau pas: argumentele nu sunt un obiect, ori au o cheie pe care importul n-o știe (ARGUMENTE).
     *
     * @return list<string>
     */
    private static function argumenteNecunoscute(string $cheie, mixed $args): array
    {
        if ($args === null || $args === []) {
            return [];
        }
        if (!is_array($args) || array_is_list($args)) {
            return ['argumentele lui „' . mb_substr($cheie, 0, 60) . '” nu sunt un obiect'];
        }
        $necunoscute = array_diff(array_map('strval', array_keys($args)), self::ARGUMENTE[$cheie] ?? []);
        return $necunoscute === [] ? [] : ['„' . mb_substr($cheie, 0, 60) . '” are argumente pe care importul nu le știe: '
            . implode(', ', array_map(static fn (string $k): string => mb_substr($k, 0, 40), array_slice(array_values($necunoscute), 0, 5)))];
    }

    /** O listă (JSON) de cel mult `$max` id-uri pozitive, fără nimic altceva (Catalog::iduri ar lăsa deoparte restul în tăcere)? */
    private static function listaIduri(mixed $v, int $max): bool
    {
        if (!is_array($v) || !array_is_list($v) || count($v) > $max) {
            return false;
        }
        foreach ($v as $x) {
            if (!(is_int($x) && $x > 0) && !(is_string($x) && preg_match('/^[1-9]\d{0,9}$/D', $x) === 1)) {
                return false;
            }
        }
        return true;
    }

    /** Pasul are filtre (`filters.groups` cu cel puțin un filtru)? @param array<string, mixed> $pas */
    private static function areFiltre(array $pas): bool
    {
        $f = $pas['filters'] ?? null;
        if (!is_array($f)) {
            return false;
        }
        foreach (is_array($f['groups'] ?? null) ? $f['groups'] : [] as $g) {
            if (!is_array($g) || (is_array($g['filters'] ?? null) ? $g['filters'] : []) !== []) {
                return true;
            }
        }
        return false;
    }
}

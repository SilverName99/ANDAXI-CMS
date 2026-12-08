<?php

declare(strict_types=1);

namespace App\Support\Automatizari;

use App\Support\Plugins;

/**
 * Ce poate face o automatizare (docs/PLUGINURI.md, „Automatizări newsletter”): declanșatoarele, pașii și condițiile pașului
 * „Dacă / altfel”, cu numele lor în română și curățarea setărilor venite din editor. Orice setare care ajunge în bază trece
 * pe aici: un tip necunoscut e refuzat, un număr e adus între limitele lui, o listă de id-uri rămâne doar cu numere.
 */
final class Catalog
{
    /**
     * Declanșatoarele, în ordinea din editor (macheta). `pluginuri`: ce trebuie să fie pe site ca declanșatorul să se poată
     * alege (fără magazin, nicio comandă; fără conturi de clienți, niciun cont nou). `public`: cine primește emailurile
     * fluxului: `abonati` = doar abonații activi ai newsletterului (marketing, ca până acum); `serviciu` = toți cei în cauză,
     * abonați sau nu (amintirile membrilor, ale donațiilor, ale conturilor; Servicii), cu linkul „Nu mai vreau aceste emailuri”
     * în locul dezabonării de la newsletter. `grup`: grupul din lista declanșatorilor din editor.
     */
    public const DECLANSATOARE = [
        'comanda_finalizata' => ['eticheta' => 'Comanda e livrată', 'lung' => 'Comanda e livrată / finalizată', 'pluginuri' => ['magazin'],
            'public' => 'abonati', 'grup' => 'Magazin'],
        'comanda_plasata' => ['eticheta' => 'Comandă plasată', 'lung' => 'Comandă plasată', 'pluginuri' => ['magazin'], 'public' => 'abonati',
            'grup' => 'Magazin'],
        'abonat_confirmat' => ['eticheta' => 'Abonat nou (confirmat)', 'lung' => 'Abonat nou, după confirmarea adresei', 'pluginuri' => [],
            'public' => 'abonati', 'grup' => 'Newsletter'],
        'cos_abandonat' => ['eticheta' => 'Coș abandonat', 'lung' => 'Coș abandonat', 'pluginuri' => ['magazin'], 'public' => 'abonati',
            'grup' => 'Magazin'],
        'client_inactiv' => ['eticheta' => 'Client inactiv de X zile', 'lung' => 'Client fără comandă de X zile', 'pluginuri' => ['magazin'],
            'public' => 'abonati', 'grup' => 'Magazin'],
        'cont_creat' => ['eticheta' => 'Cont nou creat', 'lung' => 'Cont nou de client', 'pluginuri' => ['conturi_clienti'], 'public' => 'abonati',
            'grup' => 'Conturi clienți'],
        'eticheta_primita' => ['eticheta' => 'Primește o etichetă', 'lung' => 'Abonatul primește o etichetă', 'pluginuri' => [], 'public' => 'abonati',
            'grup' => 'Newsletter'],
        // Pluginul membri (30 nov 2026; DeclansatoareServicii): emailuri de serviciu.
        'cerere_aprobata' => ['eticheta' => 'Cerere de membru aprobată', 'lung' => 'Adminul aprobă cererea de membru', 'pluginuri' => ['membri'],
            'public' => 'serviciu', 'grup' => 'Membri'],
        'cotizatie_expira' => ['eticheta' => 'Cotizația expiră curând', 'lung' => 'Cu câteva zile înainte să expire cotizația', 'pluginuri' => ['membri'],
            'public' => 'serviciu', 'grup' => 'Membri'],
        'cotizatie_expirata' => ['eticheta' => 'Cotizația a expirat', 'lung' => 'Cotizația a expirat și nu e plătită', 'pluginuri' => ['membri'],
            'public' => 'serviciu', 'grup' => 'Membri'],
        'cotizatie_platita' => ['eticheta' => 'Cotizație plătită', 'lung' => 'Membrul plătește cotizația', 'pluginuri' => ['membri'],
            'public' => 'serviciu', 'grup' => 'Membri'],
        // Pluginul donatii (30 nov 2026): emailuri de serviciu, în afară de donatorul inactiv (marketing, doar abonații).
        'donatie_noua' => ['eticheta' => 'Donație nouă', 'lung' => 'O donație e plătită', 'pluginuri' => ['donatii'], 'public' => 'serviciu',
            'grup' => 'Donații'],
        'donatie_oprita' => ['eticheta' => 'Donație lunară oprită', 'lung' => 'O donație lunară se oprește', 'pluginuri' => ['donatii'],
            'public' => 'serviciu', 'grup' => 'Donații'],
        'donatie_esuata' => ['eticheta' => 'Plata lunară a eșuat', 'lung' => 'Plata unei luni din donația lunară nu a trecut',
            'pluginuri' => ['donatii'], 'public' => 'serviciu', 'grup' => 'Donații'],
        'donator_inactiv' => ['eticheta' => 'Donator inactiv de X zile', 'lung' => 'Donator fără donație de X zile', 'pluginuri' => ['donatii'],
            'public' => 'abonati', 'grup' => 'Donații'],
        // Conturile de clienți (30 nov 2026): adresa neconfirmată (serviciu), fără logare (marketing).
        'adresa_neconfirmata' => ['eticheta' => 'Adresă neconfirmată', 'lung' => 'Contul nu are adresa confirmată după X zile',
            'pluginuri' => ['conturi_clienti'], 'public' => 'serviciu', 'grup' => 'Conturi clienți'],
        'fara_logare' => ['eticheta' => 'Fără logare de X zile', 'lung' => 'Clientul nu a mai intrat în cont de X zile', 'pluginuri' => ['conturi_clienti'],
            'public' => 'abonati', 'grup' => 'Conturi clienți'],
    ];

    /** Ordinea grupurilor în lista declanșatorilor din editor. */
    public const GRUPURI_DECLANSATOARE = ['Newsletter', 'Magazin', 'Conturi clienți', 'Membri', 'Donații'];

    /**
     * Declanșatorii la care fiecare eveniment (o cotizație, o donație, o expirare) pornește fluxul din nou, oricum ar fi bifa
     * „O singură dată pe persoană”: cheia rulării are mereu evenimentul (altfel „o singură dată” ar însemna o singură amintire
     * a cotizației pe viață). Același eveniment tot nu intră de două ori.
     */
    public const REINTRARE_MEREU = ['cotizatie_expira', 'cotizatie_expirata', 'cotizatie_platita', 'donatie_noua', 'donatie_oprita',
        'donatie_esuata'];

    /**
     * Declanșatorii la care un pas „Trimite email” poate fi un email de serviciu după cumpărare (pista J, decembrie 2026: emailurile
     * `automation_transactional` ale MailPoet): îl primește orice cumpărător, abonat sau nu, cu subsolul de serviciu și linkul „Nu mai
     * vreau aceste emailuri”; celelalte emailuri ale aceluiași flux rămân de marketing (doar abonații activi). Fluxul care are un
     * asemenea pas primește orice cumpărător (Rulari::intra), iar emailul de serviciu stă imediat după declanșator, înaintea oricărei
     * așteptări sau condiții (Flux::problemePornire), ca la MailPoet.
     */
    public const DECLANSATOARE_EMAIL_SERVICIU = ['comanda_finalizata', 'comanda_plasata'];

    /** Declanșatorii veniți odată cu emailurile de serviciu (30 nov 2026): înaintea fiecărui pas, Servicii::motivIesire. */
    public const NOI = ['cerere_aprobata', 'cotizatie_expira', 'cotizatie_expirata', 'cotizatie_platita', 'donatie_noua', 'donatie_oprita',
        'donatie_esuata', 'donator_inactiv', 'adresa_neconfirmata', 'fara_logare'];


    /** Pașii, pe grupurile ferestrei „+” (macheta: Timp și condiții, Mesaje, Abonat). */
    public const PASI = [
        'asteapta' => ['eticheta' => 'Așteaptă', 'grup' => 'timp'],
        'daca' => ['eticheta' => 'Dacă / altfel', 'grup' => 'timp'],
        'email' => ['eticheta' => 'Trimite email', 'grup' => 'mesaje'],
        'anunta' => ['eticheta' => 'Anunță-mă pe email', 'grup' => 'mesaje'],
        'cod_reducere' => ['eticheta' => 'Cod unic de reducere', 'grup' => 'mesaje'],
        'eticheta_adauga' => ['eticheta' => 'Adaugă etichetă', 'grup' => 'abonat'],
        'eticheta_scoate' => ['eticheta' => 'Scoate eticheta', 'grup' => 'abonat'],
        'lista_muta' => ['eticheta' => 'Mută în listă', 'grup' => 'abonat'],
        'lista_adauga' => ['eticheta' => 'Adaugă în listă', 'grup' => 'abonat'],
    ];

    public const GRUPURI = [
        'timp' => 'Timp și condiții',
        'mesaje' => 'Mesaje',
        'abonat' => 'Abonat',
    ];

    /** Condițiile pașului „Dacă / altfel” (puține, ca fiecare să fie testată). */
    public const CONDITII = [
        'a_deschis' => 'A deschis emailul anterior',
        'a_dat_clic' => 'A apăsat un link din email',
        'a_cumparat' => 'A cumpărat',
        'total_minim' => 'Valoarea comenzii cel puțin…',
        'are_eticheta' => 'Are eticheta…',
        'in_lista' => 'E în lista…',
        'membru_activ' => 'E membru cu cotizația la zi',
        'categorie_membru' => 'Categoria de membru este…',
        'a_donat' => 'A donat…',
        'are_cont' => 'Are cont pe site',
        // Din 3 dec 2026 (cerut de proprietar): codul făcut mai sus în flux de pasul „Cod unic de reducere” a fost folosit la o comandă.
        'a_folosit_codul' => 'A folosit codul de reducere',
    ];

    /** Condițiile care cer un plugin pe site: fără el nu se oferă, iar una rămasă într-un flux e „Nu” (și fluxul nu pornește). */
    public const CONDITII_PLUGINURI = ['membru_activ' => ['membri'], 'categorie_membru' => ['membri'], 'a_donat' => ['donatii'],
        'are_cont' => ['conturi_clienti'], 'a_folosit_codul' => ['cupoane']];

    /**
     * Condițiile doar pentru fluxurile de marketing: ca pasul „Cod unic de reducere” (pasiDisponibili), „A folosit codul de
     * reducere” nu are sens într-un flux de serviciu (acolo nu se dau coduri). Editorul nu le oferă acolo, iar un flux de
     * serviciu care o are tot nu pornește (Flux::problemePornire).
     */
    public const CONDITII_MARKETING = ['a_folosit_codul'];


    public const UNITATI = ['minute' => 60, 'ore' => 3600, 'zile' => 86400, 'saptamani' => 604800];

    /**
     * Codurile care se pot pune în subiectul și în textul unui email al fluxului (Trimitere::inlocuiesteCodurile). Un cod
     * necunoscut sau fără valoare iese gol (nu rămâne „{{…}}” în email). Ce coduri arată builderul pentru un flux: coduriPentru().
     */
    public const CODURI_EMAIL = [
        '{{prenume}}' => 'prenumele (sau „acolo”, dacă nu-l știm)',
        '{{nume}}' => 'numele de familie',
        '{{email}}' => 'adresa abonatului',
        '{{cod_reducere}}' => 'codul de reducere generat mai sus în flux',
        '{{cod_reducere_valoare}}' => 'reducerea codului (ex. 10% sau 20 lei)',
        '{{cod_reducere_expira}}' => 'data până la care e valabil codul',
        '{{numar_comanda}}' => 'numărul comenzii care a pornit fluxul',
        '{{total_comanda}}' => 'totalul comenzii',
        '{{magazin}}' => 'numele magazinului',
        '{{cod_membru}}' => 'codul de membru',
        '{{categoria}}' => 'categoria de membru',
        '{{data_expirarii}}' => 'data până la care e plătită cotizația',
        '{{zile_ramase}}' => 'câte zile mai are cotizația',
        '{{link_cotizatie}}' => 'pagina din cont unde se plătește cotizația',
        '{{suma_donatiei}}' => 'suma donației (ex. 50,00 lei)',
        '{{destinatia}}' => 'destinația donației',
        '{{link_doneaza}}' => 'prima pagină a site-ului (cu butonul de donație)',
        '{{link_donatii_cont}}' => 'donațiile din contul donatorului',
        '{{link_plata_lunii}}' => 'pagina Stripe unde se plătește luna neîncasată',
        '{{link_confirmare}}' => 'pagina de intrare în cont, unde se cere un link nou de confirmare',
    ];

    /** Codurile pe feluri de fluxuri (coduriPentru). */
    private const CODURI_DE_BAZA = ['{{prenume}}', '{{nume}}', '{{email}}', '{{magazin}}'];
    private const CODURI_CUPON = ['{{cod_reducere}}', '{{cod_reducere_valoare}}', '{{cod_reducere_expira}}'];
    private const CODURI_COMANDA = ['{{numar_comanda}}', '{{total_comanda}}'];
    private const CODURI_MEMBRI = ['{{cod_membru}}', '{{categoria}}', '{{data_expirarii}}', '{{zile_ramase}}', '{{link_cotizatie}}'];
    private const CODURI_DONATII = ['{{suma_donatiei}}', '{{destinatia}}', '{{link_doneaza}}', '{{link_donatii_cont}}'];


    public const MAX_PASI = 100;
    public const MAX_ADANCIME = 12;

    /** Declanșatoarele care se pot alege acum pe site (pluginurile lor sunt pe site). @return array<string, array> */
    public static function declansatoareDisponibile(): array
    {
        $disponibile = [];
        foreach (self::DECLANSATOARE as $cheie => $definitie) {
            $ok = true;
            foreach ($definitie['pluginuri'] as $plugin) {
                if (!Plugins::vizibil($plugin)) {
                    $ok = false;
                }
            }
            if ($ok) {
                $disponibile[$cheie] = $definitie;
            }
        }
        return $disponibile;
    }

    /**
     * Declanșatorul cu setările lui, pe scurt (lista automatizărilor și pagina „Statistici”): „Coș abandonat, după 60 min”,
     * „Client fără comandă de 90 de zile”, „Abonat nou (confirmat) (doar abonați noi)”.
     */
    public static function descriereDeclansator(string $declansator, array $s): string
    {
        // „N zile” / „N de zile”: „de” după 20 (și după 100, 120…), ca în română.
        $zile = static fn (int $n): string => $n . ($n >= 20 && ($n % 100 === 0 || $n % 100 >= 20) ? ' de zile' : ($n === 1 ? ' zi' : ' zile'));
        $text = self::DECLANSATOARE[$declansator]['eticheta'] ?? $declansator;
        return match ($declansator) {
            'cos_abandonat' => $text . ', după ' . (int) ($s['dupa'] ?? 60) . (($s['unitate'] ?? 'minute') === 'ore' ? ' h' : ' min'),
            'client_inactiv' => 'Client fără comandă de ' . (int) ($s['zile'] ?? 90) . ' de zile',
            'abonat_confirmat' => $text . (count(self::iduri($s['liste'] ?? [])) > 1 ? ' (' . count(self::iduri($s['liste'] ?? [])) . ' liste)' : '')
                . (!empty($s['doar_noi']) ? ' (doar abonați noi)' : ''),
            'comanda_finalizata' => $text . (!empty($s['doar_prima']) ? ' (doar prima comandă)' : ''),
            'cotizatie_expira' => 'Cotizația expiră în ' . $zile((int) ($s['zile'] ?? 14)),
            'cotizatie_expirata' => 'Cotizația a expirat de ' . $zile((int) ($s['zile'] ?? 3)),
            'cotizatie_platita' => $text . (!empty($s['doar_prima']) ? ' (doar prima cotizație)' : ''),
            'donatie_noua' => $text . (!empty($s['doar_prima']) ? ' (doar prima donație)' : ''),
            'donator_inactiv' => 'Donator fără donație de ' . $zile((int) ($s['zile'] ?? 365)),
            'adresa_neconfirmata' => 'Adresă neconfirmată după ' . $zile((int) ($s['zile'] ?? 2)),
            'fara_logare' => 'Fără logare de ' . $zile((int) ($s['zile'] ?? 90)),
            default => $text,
        };
    }

    /** Un flux de serviciu (trimis tuturor celor în cauză, și celor neabonați)? Altfel, de marketing (doar abonații activi). */
    public static function eServiciu(string $declansator): bool
    {
        return (self::DECLANSATOARE[$declansator]['public'] ?? 'abonati') === 'serviciu';
    }

    /** Un pas „Trimite email” al acestui declanșator poate fi un email de serviciu după cumpărare (DECLANSATOARE_EMAIL_SERVICIU)? */
    public static function emailServiciuPermis(string $declansator): bool
    {
        return in_array($declansator, self::DECLANSATOARE_EMAIL_SERVICIU, true);
    }

    /**
     * Pasul de email e unul de serviciu: tot fluxul e de serviciu sau pasul e un email de serviciu după cumpărare (bifa pasului, doar
     * la declanșatorii DECLANSATOARE_EMAIL_SERVICIU).
     *
     * @param array<string, mixed> $setariPas
     */
    public static function emailDeServiciu(string $declansator, array $setariPas): bool
    {
        return self::eServiciu($declansator) || (!empty($setariPas['serviciu']) && self::emailServiciuPermis($declansator));
    }

    /** Un link „Nu mai vreau aceste emailuri” se poate face pentru acest declanșator (fluxurile de serviciu și emailurile după cumpărare)? */
    public static function areOprire(string $declansator): bool
    {
        return array_key_exists($declansator, self::DECLANSATOARE) && (self::eServiciu($declansator) || self::emailServiciuPermis($declansator));
    }

    /** Un declanșator venit cu emailurile de serviciu (ieșirile lui se verifică înaintea fiecărui pas: Servicii::motivIesire)? */
    public static function eNou(string $declansator): bool
    {
        return in_array($declansator, self::NOI, true);
    }

    /** Fiecare eveniment pornește fluxul din nou, oricum ar fi bifa (REINTRARE_MEREU)? */
    public static function reintrareMereu(string $declansator): bool
    {
        return in_array($declansator, self::REINTRARE_MEREU, true);
    }

    /** Pluginul de care ține un declanșator nou (membri, donatii, conturi_clienti), sau null. */
    public static function pluginSursa(string $declansator): ?string
    {
        return self::eNou($declansator) ? (self::DECLANSATOARE[$declansator]['pluginuri'][0] ?? null) : null;
    }

    /**
     * Pașii care se pot alege acum: codul de reducere doar cu pluginul cupoanelor și niciodată într-un flux de serviciu (un
     * flux trimis și celor neabonați nu dă coduri de reducere). @return array<string, array>
     */
    public static function pasiDisponibili(?string $declansator = null): array
    {
        $pasi = self::PASI;
        if (!Plugins::vizibil('cupoane') || ($declansator !== null && self::eServiciu($declansator))) {
            unset($pasi['cod_reducere']);
        }
        return $pasi;
    }

    /**
     * Condițiile care se pot alege acum (cele ale unui plugin doar cu pluginul pe site; cu un declanșator de serviciu, fără cele
     * de marketing). @return array<string, string>
     */
    public static function conditiiDisponibile(?string $declansator = null): array
    {
        $serviciu = $declansator !== null && self::eServiciu($declansator);
        return array_filter(self::CONDITII, static fn (string $cheie): bool => self::conditieDisponibila($cheie)
            && !($serviciu && in_array($cheie, self::CONDITII_MARKETING, true)), ARRAY_FILTER_USE_KEY);
    }

    public static function conditieDisponibila(string $conditie): bool
    {
        foreach (self::CONDITII_PLUGINURI[$conditie] ?? [] as $plugin) {
            if (!Plugins::vizibil($plugin)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Codurile pe care builderul le arată pentru un declanșator: cele de bază peste tot; cele ale comenzii doar la comenzi;
     * cele ale codului de reducere doar în fluxurile de marketing; ale membrilor și ale donațiilor la declanșatorii lor (linkul
     * plății lunii doar la „Plata lunară a eșuat”).
     *
     * @return list<string>
     */
    public static function coduriPentru(string $declansator): array
    {
        $coduri = self::CODURI_DE_BAZA;
        if (!self::eServiciu($declansator)) {
            $coduri = array_merge($coduri, self::CODURI_CUPON);
        }
        if (!self::eNou($declansator)) {
            $coduri = array_merge($coduri, self::CODURI_COMANDA);
        }
        $plugin = self::pluginSursa($declansator);
        if ($plugin === 'membri') {
            $coduri = array_merge($coduri, self::CODURI_MEMBRI);
        }
        if ($plugin === 'donatii') {
            $coduri = array_merge($coduri, self::CODURI_DONATII, $declansator === 'donatie_esuata' ? ['{{link_plata_lunii}}'] : []);
        }
        if ($declansator === 'adresa_neconfirmata') {
            $coduri[] = '{{link_confirmare}}';
        }
        return array_values(array_filter(array_keys(self::CODURI_EMAIL), static fn (string $c): bool => in_array($c, $coduri, true)));
    }


    /** @return list<int> numere pozitive, fără dubluri, cel mult `$max` */
    public static function iduri(mixed $valoare, int $max = 50): array
    {
        if (is_string($valoare)) {
            $valoare = preg_split('/[\s,]+/', $valoare) ?: [];
        }
        if (!is_array($valoare)) {
            return [];
        }
        $iduri = [];
        foreach ($valoare as $v) {
            if (is_int($v) || (is_string($v) && ctype_digit($v))) {
                $n = (int) $v;
                if ($n > 0 && !in_array($n, $iduri, true)) {
                    $iduri[] = $n;
                }
            }
            if (count($iduri) >= $max) {
                break;
            }
        }
        return $iduri;
    }

    private static function intre(mixed $valoare, int $min, int $max, int $implicit): int
    {
        if (!is_numeric($valoare)) {
            return $implicit;
        }
        return max($min, min($max, (int) $valoare));
    }

    private static function text(mixed $valoare, int $max): string
    {
        $text = is_scalar($valoare) ? (string) $valoare : '';
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $text) ?? '';
        return mb_substr(trim($text), 0, $max);
    }

    /** @return list<string> texte nevide, fără dubluri, cel mult `$max`, fiecare cel mult `$lungime` caractere */
    public static function texte(mixed $valoare, int $max = 20, int $lungime = 190): array
    {
        if (!is_array($valoare)) {
            return [];
        }
        $texte = [];
        foreach ($valoare as $v) {
            $t = self::text($v, $lungime);
            if ($t !== '' && !in_array($t, $texte, true)) {
                $texte[] = $t;
            }
            if (count($texte) >= $max) {
                break;
            }
        }
        return $texte;
    }

    private static function bifa(mixed $valoare): bool
    {
        return $valoare === true || $valoare === 1 || $valoare === '1' || $valoare === 'on' || $valoare === 'true';
    }

    /** Setările unui declanșator, curățate. */
    public static function setariDeclansator(string $declansator, array $cfg): array
    {
        return match ($declansator) {
            // `liste`: listele pe care o abonare pornește fluxul (gol = oricare; pista J, decembrie 2026: în locul unei singure liste,
            // ca `segment_ids` al MailPoet). O setare salvată înainte, cu `lista_id`, se citește ca lista ei. `doar_noi`: doar adresele
            // care n-au mai fost niciodată abonate (Declansatoare::abonareAnterioara).
            'abonat_confirmat' => ['liste' => self::iduri(array_merge(self::iduri($cfg['liste'] ?? []),
                [self::intre($cfg['lista_id'] ?? 0, 0, PHP_INT_MAX, 0)])), 'doar_noi' => self::bifa($cfg['doar_noi'] ?? false)],
            'comanda_plasata' => [
                'produse' => self::iduri($cfg['produse'] ?? []),
                'categorii' => self::iduri($cfg['categorii'] ?? []),
            ],
            'comanda_finalizata' => [
                'produse' => self::iduri($cfg['produse'] ?? []),
                'categorii' => self::iduri($cfg['categorii'] ?? []),
                'doar_prima' => self::bifa($cfg['doar_prima'] ?? false),
            ],
            'cos_abandonat' => (static function () use ($cfg): array {
                $unitate = in_array($cfg['unitate'] ?? '', ['minute', 'ore'], true) ? (string) $cfg['unitate'] : 'minute';
                $max = $unitate === 'ore' ? 168 : 10080;
                return ['dupa' => self::intre($cfg['dupa'] ?? 60, $unitate === 'ore' ? 1 : 15, $max, $unitate === 'ore' ? 1 : 60),
                    'unitate' => $unitate];
            })(),
            'client_inactiv' => ['zile' => self::intre($cfg['zile'] ?? 90, 7, 730, 90)],
            'cont_creat' => [],
            'eticheta_primita' => ['eticheta_id' => self::intre($cfg['eticheta_id'] ?? 0, 0, PHP_INT_MAX, 0)],
            'cerere_aprobata' => ['categorii' => self::iduri($cfg['categorii'] ?? [])],
            'cotizatie_expira' => ['zile' => self::intre($cfg['zile'] ?? 14, 1, 90, 14), 'categorii' => self::iduri($cfg['categorii'] ?? [])],
            'cotizatie_expirata' => ['zile' => self::intre($cfg['zile'] ?? 3, 1, 365, 3), 'categorii' => self::iduri($cfg['categorii'] ?? [])],
            'cotizatie_platita' => ['si_gratuita' => self::bifa($cfg['si_gratuita'] ?? false), 'doar_prima' => self::bifa($cfg['doar_prima'] ?? false),
                'categorii' => self::iduri($cfg['categorii'] ?? [])],
            // Destinațiile: doar cele din setările donațiilor (Flux::salveaza le filtrează, are baza).
            'donatie_noua' => [
                'frecventa' => in_array($cfg['frecventa'] ?? '', ['oricare', 'unica', 'lunara'], true) ? (string) $cfg['frecventa'] : 'oricare',
                'lunile_urmatoare' => self::bifa($cfg['lunile_urmatoare'] ?? false),
                'suma_minima' => self::intre($cfg['suma_minima'] ?? 0, 0, 100000, 0),
                'destinatii' => self::texte($cfg['destinatii'] ?? []),
                'doar_prima' => self::bifa($cfg['doar_prima'] ?? false),
            ],
            'donatie_oprita' => ['de_cine' => in_array($cfg['de_cine'] ?? '', ['oricine', 'cerere', 'plata'], true) ? (string) $cfg['de_cine'] : 'oricine'],
            'donatie_esuata' => [],
            'donator_inactiv' => ['zile' => self::intre($cfg['zile'] ?? 365, 30, 1095, 365)],
            'adresa_neconfirmata' => ['zile' => self::intre($cfg['zile'] ?? 2, 1, 30, 2)],
            // Cel puțin 30 de zile: o sesiune ține până la 30 de zile, deci ziua ultimei logări poate fi veche de atât.
            'fara_logare' => ['zile' => self::intre($cfg['zile'] ?? 90, 30, 730, 90)],
            default => [],
        };
    }

    /** Minutele după care un coș e „abandonat” (setările declanșatorului). */
    public static function minuteCos(array $cfg): int
    {
        $dupa = (int) ($cfg['dupa'] ?? 60);
        return ($cfg['unitate'] ?? 'minute') === 'ore' ? $dupa * 60 : $dupa;
    }

    /**
     * Setările unui pas, curățate (tipul e deja verificat).
     *
     * @return array<string, mixed>
     */
    public static function setariPas(string $tip, array $cfg): array
    {
        switch ($tip) {
            case 'asteapta':
                $unitate = array_key_exists((string) ($cfg['unitate'] ?? ''), self::UNITATI) ? (string) $cfg['unitate'] : 'zile';
                $de = self::intre($cfg['ora_de'] ?? 9, 0, 23, 9);
                $pana = self::intre($cfg['ora_pana'] ?? 20, 1, 24, 20);
                if ($pana <= $de) {
                    [$de, $pana] = [9, 20];
                }
                return ['cat' => self::intre($cfg['cat'] ?? 1, 1, 1000, 1), 'unitate' => $unitate,
                    'doar_ziua' => self::bifa($cfg['doar_ziua'] ?? false), 'ora_de' => $de, 'ora_pana' => $pana];
            case 'daca':
                $conditie = array_key_exists((string) ($cfg['conditie'] ?? ''), self::CONDITII) ? (string) $cfg['conditie'] : 'a_deschis';
                $curat = ['conditie' => $conditie];
                if (in_array($conditie, ['a_deschis', 'a_dat_clic'], true)) {
                    $pas = (string) ($cfg['email_pas'] ?? '');
                    $curat['email_pas'] = preg_match('/^[a-z0-9_]{1,20}$/', $pas) === 1 ? $pas : '';
                } elseif ($conditie === 'a_cumparat') {
                    $curat['produse'] = self::iduri($cfg['produse'] ?? []);
                    $curat['categorii'] = self::iduri($cfg['categorii'] ?? []);
                    $curat['de_la_intrare'] = self::bifa($cfg['de_la_intrare'] ?? true);
                } elseif ($conditie === 'total_minim') {
                    $valoare = is_numeric($cfg['valoare'] ?? null) ? round((float) $cfg['valoare'], 2) : 0.0;
                    $curat['valoare'] = max(0.0, min(1000000.0, $valoare));
                } elseif ($conditie === 'are_eticheta') {
                    $curat['eticheta_id'] = self::intre($cfg['eticheta_id'] ?? 0, 0, PHP_INT_MAX, 0);
                } elseif ($conditie === 'in_lista') {
                    $curat['lista_id'] = self::intre($cfg['lista_id'] ?? 0, 0, PHP_INT_MAX, 0);
                } elseif ($conditie === 'categorie_membru') {
                    $curat['categorii'] = self::iduri($cfg['categorii'] ?? []);
                } elseif ($conditie === 'a_donat') {
                    $curat['perioada'] = ($cfg['perioada'] ?? '') === 'zile' ? 'zile' : 'oricand';
                    $curat['zile'] = self::intre($cfg['zile'] ?? 30, 1, 3650, 30);
                }
                return $curat;
            case 'email':
                // `serviciu`: email de serviciu după cumpărare (DECLANSATOARE_EMAIL_SERVICIU), doar când e bifat (altfel setările
                // rămân cele de dinainte).
                return ['email_id' => self::intre($cfg['email_id'] ?? 0, 0, PHP_INT_MAX, 0)] + (self::bifa($cfg['serviciu'] ?? false) ? ['serviciu' => true] : []);
            case 'anunta':
                $adrese = [];
                foreach (preg_split('/[\s,;]+/', self::text($cfg['destinatari'] ?? '', 500)) ?: [] as $adresa) {
                    if ($adresa !== '' && filter_var($adresa, FILTER_VALIDATE_EMAIL) && count($adrese) < 5) {
                        $adrese[] = strtolower($adresa);
                    }
                }
                return ['destinatari' => implode(', ', array_unique($adrese)),
                    'subiect' => self::text($cfg['subiect'] ?? '', 190),
                    'mesaj' => self::text($cfg['mesaj'] ?? '', 2000)];
            case 'cod_reducere':
                $tipCod = in_array($cfg['tip'] ?? '', ['percent', 'fixed'], true) ? (string) $cfg['tip'] : 'percent';
                $valoare = is_numeric($cfg['valoare'] ?? null) ? round((float) $cfg['valoare'], 2) : 10.0;
                $valoare = $tipCod === 'percent' ? max(1.0, min(90.0, $valoare)) : max(1.0, min(10000.0, $valoare));
                $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($cfg['prefix'] ?? '')) ?? '');
                return ['tip' => $tipCod, 'valoare' => $valoare, 'zile' => self::intre($cfg['zile'] ?? 14, 1, 365, 14),
                    'prefix' => substr($prefix, 0, 8), 'cumulabil' => self::bifa($cfg['cumulabil'] ?? false)];
            case 'eticheta_adauga':
            case 'eticheta_scoate':
                return ['eticheta_id' => self::intre($cfg['eticheta_id'] ?? 0, 0, PHP_INT_MAX, 0)];
            case 'lista_adauga':
                return ['lista_id' => self::intre($cfg['lista_id'] ?? 0, 0, PHP_INT_MAX, 0)];
            case 'lista_muta':
                return ['lista_id' => self::intre($cfg['lista_id'] ?? 0, 0, PHP_INT_MAX, 0),
                    'din_lista_id' => self::intre($cfg['din_lista_id'] ?? 0, 0, PHP_INT_MAX, 0)];
        }
        return [];
    }

    /** Câte secunde are o așteptare. */
    public static function secundeAsteptare(array $cfg): int
    {
        return max(60, (int) ($cfg['cat'] ?? 1) * (self::UNITATI[(string) ($cfg['unitate'] ?? 'zile')] ?? 86400));
    }

    /** Textul scurt al unei reduceri („10%”, „20 lei”). */
    public static function textReducere(string $tip, float $valoare): string
    {
        $numar = rtrim(rtrim(number_format($valoare, 2, ',', '.'), '0'), ',');
        return $tip === 'percent' ? $numar . '%' : $numar . ' lei';
    }
}

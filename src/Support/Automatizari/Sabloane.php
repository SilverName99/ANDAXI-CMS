<?php

declare(strict_types=1);

namespace App\Support\Automatizari;

use App\Support\Brand;
use App\Support\Plugins;
use App\Support\Tema;
use PDO;

/**
 * Șabloanele automatizărilor (fereastra „Automatizare nouă”): fluxurile obișnuite, gata făcute, cu emailurile lor scrise
 * (texte de pornire, de schimbat), în culorile temei site-ului. O automatizare făcută dintr-un șablon e o ciornă: se
 * citește, se schimbă și abia apoi se pornește.
 *
 * Emailurile au cheia lor locală (`e1`, `e2`): Flux::creeaza le face și pune id-urile adevărate în pașii „Trimite email”.
 */
final class Sabloane
{
    /** @return array<string, array{titlu: string, descriere: string, declansator: string}> */
    public static function lista(): array
    {
        $toate = [
            'gol' => ['titlu' => 'Flux gol', 'descriere' => 'Alegi tu declanșatorul și pașii.', 'declansator' => 'abonat_confirmat'],
            'bun_venit' => ['titlu' => 'Bun venit', 'descriere' => 'Abonat nou confirmat → email de bun venit → după 3 zile, un al doilea email.',
                'declansator' => 'abonat_confirmat'],
            'cos_abandonat' => ['titlu' => 'Coș abandonat', 'descriere' => 'După o oră: amintirea coșului; după o zi, dacă n-a cumpărat, un cod unic de reducere.',
                'declansator' => 'cos_abandonat'],
            'multumire' => ['titlu' => 'Mulțumire după prima comandă', 'descriere' => 'Prima comandă finalizată → după 3 zile, mulțumire și un cod unic pentru următoarea.',
                'declansator' => 'comanda_finalizata'],
            'recastigare' => ['titlu' => 'Recâștigă clienții inactivi', 'descriere' => '90 de zile fără comandă → cod unic de reducere; după 7 zile, dacă nu a apăsat, încă o amintire.',
                'declansator' => 'client_inactiv'],
            // Din 3 dec 2026 (cerut de proprietar): doar cu pluginul cupoane (`cupoane`), fiindcă fluxul e despre cod.
            'cod_amintire' => ['titlu' => 'Cod de bun venit cu amintire',
                'descriere' => 'Abonat nou → cod unic de reducere pe email; după 13 zile, dacă nu l-a folosit, amintirea că expiră mâine.',
                'declansator' => 'abonat_confirmat', 'cupoane' => true],
            // Emailurile de serviciu (30 nov 2026): fiecare doar cu pluginul lui pe site.
            'bun_venit_membru' => ['titlu' => 'Bun venit membru', 'descriere' => 'Prima cotizație plătită → după o zi, un email de bun venit cu codul de membru.',
                'declansator' => 'cotizatie_platita'],
            'reamintire_cotizatie' => ['titlu' => 'Reamintire cotizație', 'descriere' => 'Cu 14 zile înainte de expirare → amintire; după 7 zile, încă una (iese dacă plătește).',
                'declansator' => 'cotizatie_expira'],
            'multumire_donatie' => ['titlu' => 'Mulțumire donație', 'descriere' => 'Prima donație → după 2 zile, un mulțumesc personal (pe lângă chitanță).',
                'declansator' => 'donatie_noua'],
            'plata_donatie_esuata' => ['titlu' => 'Plata donației a eșuat',
                'descriere' => 'Plata unei luni nu trece → după o zi, linkul de plată cu alt card (iese dacă plata trece).', 'declansator' => 'donatie_esuata'],
            'confirma_adresa' => ['titlu' => 'Confirmă adresa', 'descriere' => 'Cont neconfirmat după 2 zile → amintire; după 5 zile, încă una (iese la confirmare).',
                'declansator' => 'adresa_neconfirmata'],
        ];
        $disponibile = Catalog::declansatoareDisponibile();
        return array_filter($toate, static fn (array $s): bool => array_key_exists($s['declansator'], $disponibile)
            && (empty($s['cupoane']) || Plugins::vizibil('cupoane')));
    }

    private static function culoare(string $nume): string
    {
        return (string) (Tema::newsletter()['culori'][$nume] ?? Tema::CULORI_NEWSLETTER[$nume]);
    }

    /** Blocurile unui email simplu: logo, titlu, text, (cod de reducere), buton. */
    public static function blocuriEmail(?PDO $db, array $setari, string $titlu, string $text, string $buton, string $adresa, bool $cuCod = false): array
    {
        $blocuri = [
            ['type' => 'logo', 'image_url' => '', 'width' => 180, 'align' => 'center', 'link_url' => '/', 'background' => '#ffffff',
                'text_color' => self::culoare('principala'), 'font_size' => 26, 'padding_top' => 20, 'padding_bottom' => 16],
            ['type' => 'header', 'content' => $titlu, 'align' => 'center', 'background' => self::culoare('principala'), 'text_color' => '#ffffff',
                'font_size' => 28, 'font_size_mobile' => 22, 'padding_top' => 26, 'padding_bottom' => 26, 'padding_left' => 20, 'padding_right' => 20],
            ['type' => 'text', 'content' => $text, 'align' => 'left', 'background' => '#ffffff', 'text_color' => self::culoare('text'),
                'font_size' => 16, 'font_size_mobile' => 15, 'padding_top' => 20, 'padding_bottom' => 12, 'padding_left' => 28, 'padding_right' => 28],
        ];
        if ($cuCod) {
            $blocuri[] = ['type' => 'coupon', 'code' => '{{cod_reducere}}', 'content' => 'Codul tău de reducere ({{cod_reducere_valoare}}):',
                'note' => 'Valabil o singură dată, până la {{cod_reducere_expira}}.', 'align' => 'center', 'background' => '#ffffff',
                'text_color' => self::culoare('text'), 'font_size' => 24, 'border_color' => self::culoare('principala'),
                'code_background' => self::culoare('fundal_deschis'), 'code_color' => self::culoare('inchisa'), 'padding_top' => 8, 'padding_bottom' => 18];
        }
        $blocuri[] = ['type' => 'button', 'label' => $buton, 'url' => $adresa, 'align' => 'center', 'background' => '#ffffff',
            'button_color' => self::culoare('principala'), 'text_color' => '#ffffff', 'border_radius' => 6, 'font_size' => 16,
            'btn_pad_v' => 13, 'btn_pad_h' => 28, 'padding_top' => 16, 'padding_bottom' => 26];
        return $blocuri;
    }

    /**
     * Un șablon, gata de pus în bază: nume, declanșator, setări, pașii (arborele editorului), emailurile și, la șabloanele
     * emailurilor de serviciu, `permite_reintrarea` (fiecare cotizație, donație sau cont pornește fluxul).
     *
     * @return array{nume: string, declansator: string, setari: array, pasi: list<array>, emailuri: array<string, array>, permite_reintrarea?: bool}|null
     */
    public static function sablon(string $cheie, ?PDO $db, array $setari): ?array
    {
        if (!array_key_exists($cheie, self::lista())) {
            return null;
        }
        $magazin = Brand::numeSite($setari);
        $spreMagazin = Plugins::vizibil('catalog') ? '/magazin' : '/';
        $email = static fn (string $nume, string $subiect, string $titlu, string $text, string $buton, string $adresa, bool $cod = false): array
            => ['nume' => $nume, 'subiect' => $subiect, 'blocuri' => self::blocuriEmail($db, $setari, $titlu, $text, $buton, $adresa, $cod)];
        $ziua = ['doar_ziua' => true, 'ora_de' => 9, 'ora_pana' => 20];
        switch ($cheie) {
            case 'bun_venit_membru':
                return [
                    'nume' => 'Bun venit membru', 'declansator' => 'cotizatie_platita', 'setari' => ['doar_prima' => true], 'permite_reintrarea' => true,
                    'emailuri' => [
                        'e1' => $email('Bun venit membru', 'Bine ai venit, {{prenume}}!', 'Bine ai venit!',
                            "Salut, {{prenume}}!\n\nCotizația ta e plătită și ești membru {{magazin}}. Codul tău de membru este {{cod_membru}}, iar contul e activ până la {{data_expirarii}}.\n\nÎn cont găsești tot ce e doar pentru membri.",
                            'Intră în cont', '/contul-meu'),
                    ],
                    'pasi' => [
                        ['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile'] + $ziua],
                        ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']],
                    ],
                ];
            case 'reamintire_cotizatie':
                return [
                    'nume' => 'Reamintire cotizație', 'declansator' => 'cotizatie_expira', 'setari' => ['zile' => 14], 'permite_reintrarea' => true,
                    'emailuri' => [
                        'e1' => $email('Cotizația expiră curând', 'Cotizația ta expiră pe {{data_expirarii}}', 'Cotizația expiră curând',
                            "Salut, {{prenume}}!\n\nCotizația ta de membru expiră pe {{data_expirarii}}, peste {{zile_ramase}} zile. Ca să rămâi membru, o poți plăti din contul tău.",
                            'Vezi cotizația', '{{link_cotizatie}}'),
                        'e2' => $email('Cotizația expiră curând — a doua amintire', 'Mai sunt {{zile_ramase}} zile până expiră cotizația', 'Cotizația expiră curând',
                            "Salut, {{prenume}}!\n\nÎți amintim că cotizația expiră pe {{data_expirarii}}. Dacă ai plătit între timp, nu mai primești aceste emailuri.",
                            'Vezi cotizația', '{{link_cotizatie}}'),
                    ],
                    'pasi' => [
                        ['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']],
                        ['cheie' => 'p2', 'tip' => 'asteapta', 'setari' => ['cat' => 7, 'unitate' => 'zile'] + $ziua],
                        ['cheie' => 'p3', 'tip' => 'email', 'setari' => ['email' => 'e2']],
                    ],
                ];
            case 'multumire_donatie':
                return [
                    'nume' => 'Mulțumire donație', 'declansator' => 'donatie_noua', 'setari' => ['doar_prima' => true, 'frecventa' => 'oricare'],
                    'permite_reintrarea' => true,
                    'emailuri' => [
                        'e1' => $email('Mulțumire donație', 'Mulțumim, {{prenume}}!', 'Mulțumim pentru sprijin',
                            "Salut, {{prenume}}!\n\nÎți mulțumim încă o dată pentru donația de {{suma_donatiei}}. Datorită oamenilor ca tine putem continua ce facem.",
                            'Vizitează site-ul', '{{link_doneaza}}'),
                    ],
                    'pasi' => [
                        ['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 2, 'unitate' => 'zile'] + $ziua],
                        ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']],
                    ],
                ];
            case 'plata_donatie_esuata':
                return [
                    'nume' => 'Plata donației a eșuat', 'declansator' => 'donatie_esuata', 'setari' => [], 'permite_reintrarea' => true,
                    'emailuri' => [
                        'e1' => $email('Plata donației a eșuat', 'Plata donației tale lunare nu a trecut', 'Plata nu a trecut',
                            "Salut, {{prenume}}!\n\nPlata de {{suma_donatiei}} pentru donația ta lunară nu a trecut. Poate cardul a expirat sau nu au fost destui bani în cont.\n\nPoți plăti luna aceasta cu alt card, pe pagina de mai jos. Dacă plata trece între timp, nu mai primești alte emailuri despre ea.",
                            'Plătește luna aceasta', '{{link_plata_lunii}}'),
                    ],
                    'pasi' => [
                        ['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']],
                        ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']],
                    ],
                ];
            case 'confirma_adresa':
                $textConfirmare = "Salut, {{prenume}}!\n\nȚi-ai făcut cont pe {{magazin}}, dar adresa de email nu e încă confirmată. Intră pe pagina de mai jos cu adresa și parola ta: acolo poți cere un link nou de confirmare.";
                return [
                    'nume' => 'Confirmă adresa', 'declansator' => 'adresa_neconfirmata', 'setari' => ['zile' => 2], 'permite_reintrarea' => true,
                    'emailuri' => [
                        'e1' => $email('Confirmă adresa', 'Confirmă adresa de email', 'Confirmă adresa ta', $textConfirmare, 'Cere un link nou', '{{link_confirmare}}'),
                        'e2' => $email('Confirmă adresa — ultima amintire', 'Confirmă adresa de email', 'Confirmă adresa ta',
                            'Ultima amintire: ' . $textConfirmare, 'Cere un link nou', '{{link_confirmare}}'),
                    ],
                    'pasi' => [
                        ['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']],
                        ['cheie' => 'p2', 'tip' => 'asteapta', 'setari' => ['cat' => 5, 'unitate' => 'zile']],
                        ['cheie' => 'p3', 'tip' => 'email', 'setari' => ['email' => 'e2']],
                    ],
                ];
            case 'gol':
                return ['nume' => 'Automatizare nouă', 'declansator' => 'abonat_confirmat', 'setari' => [], 'pasi' => [], 'emailuri' => []];
            case 'bun_venit':
                return [
                    'nume' => 'Bun venit abonaților noi', 'declansator' => 'abonat_confirmat', 'setari' => ['lista_id' => 0],
                    'emailuri' => [
                        'e1' => $email('Bun venit', 'Bine ai venit, {{prenume}}!', 'Bine ai venit!',
                            "Salut, {{prenume}}!\n\nMulțumim că te-ai abonat la noutățile {{magazin}}. Îți scriem rar și doar cu lucruri utile: produse noi, sfaturi și oferte pentru abonați.",
                            'Vezi magazinul', $spreMagazin),
                        'e2' => $email('Bun venit — al doilea email', 'Ce îți recomandăm, {{prenume}}', 'Câteva recomandări',
                            "Salut din nou, {{prenume}}!\n\nAm pregătit pentru tine câteva dintre produsele preferate ale clienților noștri.",
                            'Descoperă produsele', $spreMagazin),
                    ],
                    'pasi' => [
                        ['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']],
                        ['cheie' => 'p2', 'tip' => 'asteapta', 'setari' => ['cat' => 3, 'unitate' => 'zile', 'doar_ziua' => true, 'ora_de' => 9, 'ora_pana' => 20]],
                        ['cheie' => 'p3', 'tip' => 'email', 'setari' => ['email' => 'e2']],
                    ],
                ];
            case 'cos_abandonat':
                $cuCod = Plugins::vizibil('cupoane');
                $pasiNu = $cuCod
                    ? [['cheie' => 'p5', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 10, 'zile' => 3, 'prefix' => 'COS']],
                        ['cheie' => 'p6', 'tip' => 'email', 'setari' => ['email' => 'e2']]]
                    : [['cheie' => 'p6', 'tip' => 'email', 'setari' => ['email' => 'e2']]];
                return [
                    'nume' => 'Coș abandonat', 'declansator' => 'cos_abandonat', 'setari' => ['dupa' => 1, 'unitate' => 'ore'],
                    'emailuri' => [
                        'e1' => $email('Amintirea coșului', 'Ai uitat ceva în coș, {{prenume}}?', 'Produsele te așteaptă',
                            "Salut, {{prenume}}!\n\nAi lăsat câteva produse în coș. Le-am păstrat pentru tine: termini comanda în câteva clicuri.",
                            'Înapoi la coș', '/cos'),
                        'e2' => $email('Coș abandonat — cu reducere', $cuCod ? 'O reducere pentru coșul tău' : 'Coșul tău încă te așteaptă',
                            $cuCod ? '{{cod_reducere_valoare}} reducere pentru tine' : 'Coșul tău încă te așteaptă',
                            "Salut, {{prenume}}!\n\nCoșul tău e încă aici." . ($cuCod ? ' Ca să-ți fie mai ușor, ai o reducere valabilă câteva zile.' : ''),
                            'Termină comanda', '/cos', $cuCod),
                    ],
                    'pasi' => [
                        ['cheie' => 'p1', 'tip' => 'email', 'setari' => ['email' => 'e1']],
                        ['cheie' => 'p2', 'tip' => 'asteapta', 'setari' => ['cat' => 1, 'unitate' => 'zile']],
                        ['cheie' => 'p3', 'tip' => 'daca', 'setari' => ['conditie' => 'a_cumparat', 'de_la_intrare' => true],
                            'da' => [], 'nu' => $pasiNu],
                    ],
                ];
            case 'cod_amintire':
                // Cod unic → emailul cu codul → 13 zile → „A folosit codul de reducere”? Nu: amintirea (codul e valabil 14 zile), cu un
                // „Countdown” până expiră codul abonatului (NumaratoareEmail, modul `cod`), sub text.
                $amintire = $email('Amintire: codul expiră mâine', 'Codul tău {{cod_reducere}} expiră mâine', 'Codul tău expiră mâine',
                    "Salut, {{prenume}}!\n\nÎți amintim că reducerea ta de {{cod_reducere_valoare}} e valabilă doar până pe {{cod_reducere_expira}}. Scrie codul în coș, la „Cod de reducere”.",
                    'Folosește codul', $spreMagazin, true);
                array_splice($amintire['blocuri'], 3, 0, [['type' => 'numaratoare', 'mod' => 'cod', 'content' => 'Timp rămas:',
                    'text_final' => 'Codul a expirat', 'marime' => 'mare', 'align' => 'center', 'background' => '#ffffff',
                    'box_color' => self::culoare('inchisa'), 'digit_color' => '#ffffff', 'label_color' => self::culoare('text'),
                    'text_color' => self::culoare('inchisa'), 'link_url' => $spreMagazin, 'padding_top' => 4, 'padding_bottom' => 12,
                    'padding_left' => 16, 'padding_right' => 16]]);
                return [
                    'nume' => 'Cod de bun venit cu amintire', 'declansator' => 'abonat_confirmat', 'setari' => ['lista_id' => 0, 'doar_noi' => true],
                    'emailuri' => [
                        'e1' => $email('Codul de bun venit', '{{cod_reducere_valoare}} reducere pentru tine, {{prenume}}', 'Bine ai venit!',
                            "Salut, {{prenume}}!\n\nMulțumim că te-ai abonat la noutățile {{magazin}}. Ca să începi cu dreptul, ai o reducere doar pentru tine, valabilă la o comandă.",
                            'Vezi magazinul', $spreMagazin, true),
                        'e2' => $amintire,
                    ],
                    'pasi' => [
                        ['cheie' => 'p1', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 10, 'zile' => 14, 'prefix' => 'BUNVENIT']],
                        ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']],
                        ['cheie' => 'p3', 'tip' => 'asteapta', 'setari' => ['cat' => 13, 'unitate' => 'zile', 'doar_ziua' => true, 'ora_de' => 9, 'ora_pana' => 20]],
                        ['cheie' => 'p4', 'tip' => 'daca', 'setari' => ['conditie' => 'a_folosit_codul'],
                            'da' => [], 'nu' => [['cheie' => 'p5', 'tip' => 'email', 'setari' => ['email' => 'e2']]]],
                    ],
                ];
            case 'multumire':
                $cuCod = Plugins::vizibil('cupoane');
                $pasi = [['cheie' => 'p1', 'tip' => 'asteapta', 'setari' => ['cat' => 3, 'unitate' => 'zile', 'doar_ziua' => true, 'ora_de' => 9, 'ora_pana' => 20]]];
                if ($cuCod) {
                    $pasi[] = ['cheie' => 'p2', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 10, 'zile' => 30, 'prefix' => 'MULTUMIM']];
                }
                $pasi[] = ['cheie' => 'p3', 'tip' => 'email', 'setari' => ['email' => 'e1']];
                return [
                    'nume' => 'Mulțumire după prima comandă', 'declansator' => 'comanda_finalizata', 'setari' => ['doar_prima' => true],
                    'emailuri' => [
                        'e1' => $email('Mulțumire', 'Mulțumim pentru prima comandă, {{prenume}}!', 'Mulțumim!',
                            "Salut, {{prenume}}!\n\nÎți mulțumim pentru prima comandă la {{magazin}}. Sperăm că te bucuri de produse."
                            . ($cuCod ? ' Pentru următoarea comandă ai o reducere doar pentru tine.' : ''),
                            'Vezi magazinul', $spreMagazin, $cuCod),
                    ],
                    'pasi' => $pasi,
                ];
            case 'recastigare':
                $cuCod = Plugins::vizibil('cupoane');
                $pasi = [];
                if ($cuCod) {
                    $pasi[] = ['cheie' => 'p1', 'tip' => 'cod_reducere', 'setari' => ['tip' => 'percent', 'valoare' => 15, 'zile' => 14, 'prefix' => 'REVINO']];
                }
                $pasi[] = ['cheie' => 'p2', 'tip' => 'email', 'setari' => ['email' => 'e1']];
                $pasi[] = ['cheie' => 'p3', 'tip' => 'asteapta', 'setari' => ['cat' => 7, 'unitate' => 'zile']];
                $pasi[] = ['cheie' => 'p4', 'tip' => 'daca', 'setari' => ['conditie' => 'a_dat_clic', 'email_pas' => 'p2'],
                    'da' => [['cheie' => 'p5', 'tip' => 'eticheta_adauga', 'setari' => ['eticheta_id' => $db instanceof PDO
                        && \App\Support\NewsletterEtichete::disponibil($db) ? \App\Support\NewsletterEtichete::idDupaNume($db, 'Reactivat') : 0]]],
                    'nu' => [['cheie' => 'p6', 'tip' => 'email', 'setari' => ['email' => 'e2']]]];
                return [
                    'nume' => 'Recâștigă clienții inactivi', 'declansator' => 'client_inactiv', 'setari' => ['zile' => 90],
                    'emailuri' => [
                        'e1' => $email('Ne e dor de tine', 'Ne e dor de tine, {{prenume}}', 'Ne e dor de tine!',
                            "Salut, {{prenume}}!\n\nA trecut ceva vreme de la ultima ta comandă. Avem produse noi pe care credem că le-ai plăcea."
                            . ($cuCod ? ' Și o reducere, ca să revii mai ușor.' : ''),
                            'Vezi noutățile', $spreMagazin, $cuCod),
                        'e2' => $email('Ultima amintire', $cuCod ? 'Reducerea ta expiră curând' : 'Te așteptăm înapoi', 'Te așteptăm înapoi',
                            "Salut, {{prenume}}!\n\n" . ($cuCod ? 'Codul tău {{cod_reducere}} e valabil până la {{cod_reducere_expira}}.' : 'Ne-ar plăcea să te revedem.'),
                            'Mergi la magazin', $spreMagazin),
                    ],
                    'pasi' => $pasi,
                ];
        }
        return null;
    }
}

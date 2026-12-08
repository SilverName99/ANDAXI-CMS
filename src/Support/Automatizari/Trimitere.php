<?php

declare(strict_types=1);

namespace App\Support\Automatizari;

use App\Support\Brand;
use App\Support\LimitaSmtp;
use App\Support\NewsletterService;
use App\Support\OrderMailer;
use App\Support\Settings;
use PDO;
use RuntimeException;

/**
 * Emailurile automatizărilor: conținutul din builder (aceleași blocuri și același randat ca newsletterul), codurile
 * („{{prenume}}”, „{{cod_reducere}}” …), subsolul de dezabonare semnat al abonatului (obligatoriu, ca la campanii), antetele
 * de dezabonare „cu un clic” și urmărirea (pixelul de deschidere și linkurile de clic, semnate). Un abonat cu
 * `fara_urmarire` = 1 primește emailul fără pixel și fără linkuri rescrise; testul nu e urmărit niciodată.
 *
 * Totul pleacă prin OrderMailer::sendCustom (același furnizor, istoricul „Emailuri trimise”, tipul `newsletter_automatizare`).
 */
final class Trimitere
{
    public const TIP_ISTORIC = 'newsletter_automatizare';
    /** Tipul în „Emailuri trimise” al unui email de serviciu (membri, donații, conturi; trimis și celor neabonați). */
    public const TIP_ISTORIC_SERVICIU = 'automatizare_serviciu';

    /** Valorile codurilor pentru o rulare (sau, la test, exemple). @return array<string, string> */
    public static function valoriCoduri(array $context, string $email, array $setari): array
    {
        $cod = is_array($context['cod_reducere'] ?? null) ? $context['cod_reducere'] : [];
        $prenume = trim((string) ($context['prenume'] ?? ''));
        $total = $context['total_comanda'] ?? null;
        return [
            '{{prenume}}' => $prenume !== '' ? $prenume : 'acolo',
            '{{email}}' => $email,
            '{{cod_reducere}}' => (string) ($cod['cod'] ?? ''),
            '{{cod_reducere_valoare}}' => (string) ($cod['valoare_text'] ?? ''),
            '{{cod_reducere_expira}}' => (string) ($cod['expira_text'] ?? ''),
            '{{numar_comanda}}' => (string) ($context['numar_comanda'] ?? ''),
            '{{total_comanda}}' => is_numeric($total) ? number_format((float) $total, 2, ',', '.') . ' lei' : '',
            '{{magazin}}' => Brand::numeSite($setari),
            // Codurile calculate la trimitere (Servicii::valoriCoduri) sau păstrate la intrare; fără valoare, gol.
            '{{nume}}' => (string) ($context['nume'] ?? ''),
            '{{cod_membru}}' => (string) ($context['cod_membru'] ?? ''),
            '{{categoria}}' => (string) ($context['categoria'] ?? ''),
            '{{data_expirarii}}' => (string) ($context['data_expirarii'] ?? ''),
            '{{zile_ramase}}' => (string) ($context['zile_ramase'] ?? ''),
            '{{link_cotizatie}}' => (string) ($context['link_cotizatie'] ?? ''),
            '{{suma_donatiei}}' => (string) ($context['suma_donatiei'] ?? ''),
            '{{destinatia}}' => (string) ($context['destinatia'] ?? ''),
            '{{link_doneaza}}' => (string) ($context['link_doneaza'] ?? ''),
            '{{link_donatii_cont}}' => (string) ($context['link_donatii_cont'] ?? ''),
            '{{link_plata_lunii}}' => (string) ($context['link_plata_lunii'] ?? ''),
            '{{link_confirmare}}' => (string) ($context['link_confirmare'] ?? ''),
        ];
    }

    /**
     * Codurile rămase după înlocuire (necunoscute, scrise greșit, ale altui fel de flux) ies goale: în email nu rămâne niciun
     * „{{…}}”. Doar forma unui cod (litere mici, cifre, „_”), deci acoladele scrise altfel rămân.
     */
    public static function faraCoduriRamase(string $text): string
    {
        return str_contains($text, '{{') ? (preg_replace('/\{\{[a-z][a-z0-9_]{1,39}\}\}/', '', $text) ?? $text) : $text;
    }

    /** Codurile din HTML (valorile scăpate) și din subiect (text simplu). */
    public static function inlocuiesteCodurile(string $text, array $valori, bool $html): string
    {
        if (!str_contains($text, '{{')) {
            return $text;
        }
        // „{{COD_REDUCERE}}”, „{{ Prenume }}”: un cod cunoscut scris cu litere mari sau cu spații devine forma lui (din 3 dec
        // 2026; câmpul codului din blocul „Cod reducere” arată literele mari, deci așa se scria ușor). Restul rămâne neatins.
        $text = (string) (preg_replace_callback('/\{\{\s*([A-Za-z][A-Za-z0-9_]{1,39})\s*\}\}/', static function (array $m) use ($valori): string {
            $forma = '{{' . strtolower($m[1]) . '}}';
            return array_key_exists($forma, $valori) ? $forma : $m[0];
        }, $text) ?? $text);
        $inlocuiri = [];
        foreach ($valori as $cod => $valoare) {
            $inlocuiri[$cod] = $html ? htmlspecialchars($valoare, ENT_QUOTES, 'UTF-8') : $valoare;
        }
        return strtr($text, $inlocuiri);
    }

    /**
     * HTML-ul emailului pentru un abonat: blocurile randate ca la trimiterea unei campanii (produsele „recomandate” și cele „din
     * ultima comandă” alese pentru adresa lui), codurile, subsolul cu linkul lui de dezabonare. `$comandaId` = comanda rulării
     * (declanșatorii comenzilor): blocul „Produsele din ultima comandă” arată produsele ei, nu ale celei mai noi comenzi a adresei.
     * Blocul „Produsele din coș” arată produsele coșului rulării (`cos_id` din context, pus de Declansatoare::scaneazaCosuri).
     *
     * @return array{subiect: string, html: string, dezabonare: string}
     */
    public static function compune(array $email, array $abonat, array $context, array $setari, bool $test = false, ?string $declansator = null,
        int $comandaId = 0, bool $serviciu = false): array
    {
        // Un email de serviciu: al unui flux de serviciu sau un email după cumpărare (pista J; Catalog::emailDeServiciu).
        $serviciu = $declansator !== null && ($serviciu || Catalog::eServiciu($declansator));
        $blocuri = json_decode((string) ($email['blocks_json'] ?? ''), true);
        $subiect = (string) ($email['subiect'] ?? '');
        $html = is_array($blocuri) && $blocuri !== []
            ? NewsletterService::renderHtmlFromBlocks($blocuri, $subiect, true, true)
            : (string) ($email['html_content'] ?? '');
        $html = NewsletterService::produseAbonat($html, (string) $abonat['email'], $comandaId > 0 ? $comandaId : null, $test,
            max(0, (int) ($context['cos_id'] ?? 0)));
        // „Countdown” până expiră codul unic (3 dec 2026): sfârșitul acestui abonat, din codul rulării (testul: codul de exemplu);
        // fără cod în rulare, blocul nu apare.
        $codRulare = is_array($context['cod_reducere'] ?? null) ? $context['cod_reducere'] : [];
        $html = NewsletterService::numaratoareAbonat($html, isset($codRulare['expira']) ? (string) $codRulare['expira'] : null);
        $valori = self::valoriCoduri($context, (string) $abonat['email'], $setari);
        $html = self::faraCoduriRamase(self::inlocuiesteCodurile($html, $valori, true));
        $subiect = self::faraCoduriRamase(self::inlocuiesteCodurile($subiect, $valori, false));
        if ($serviciu) {
            // Emailul de serviciu: subsolul cu „de ce primești” și linkul „Nu mai trimite” (oprirea acestui fel de email pentru
            // adresa asta), nu dezabonarea de la newsletter.
            $oprire = $test ? '#' : Servicii::urlOprire((string) $declansator, (string) $abonat['email']);
            $eticheta = (string) (Catalog::DECLANSATOARE[(string) $declansator]['eticheta'] ?? '');
            $html = NewsletterService::withServiceFooter($html, Servicii::deCe((string) $declansator), $test ? null : $oprire, $test, $eticheta);
            return ['subiect' => $subiect !== '' ? $subiect : 'Email', 'html' => $html, 'dezabonare' => $oprire];
        }
        $dezabonare = $test ? '#' : NewsletterService::unsubscribeUrlForSubscriber(['id' => $abonat['id'], 'email' => $abonat['email']]);
        $html = NewsletterService::withNewsletterFooter($html, $test ? null : $dezabonare, $test);
        return ['subiect' => $subiect !== '' ? $subiect : 'Email', 'html' => $html, 'dezabonare' => $dezabonare];
    }

    /**
     * Emailul e al unui pas de serviciu: al unui flux de serviciu sau al unui pas „Trimite email” bifat ca email după cumpărare (pista J).
     * Pentru previzualizare și test (subsolul de serviciu în locul celui de dezabonare).
     *
     * @param array<string, mixed> $email
     * @param array<string, mixed>|null $automatizare
     */
    public static function emailDeServiciu(PDO $db, array $email, ?array $automatizare): bool
    {
        if ($automatizare === null) {
            return false;
        }
        $declansator = (string) $automatizare['declansator'];
        if (Catalog::eServiciu($declansator)) {
            return true;
        }
        foreach (Flux::pasi($db, (int) $automatizare['id']) as $pas) {
            if ($pas['tip'] === 'email' && (int) ($pas['setari']['email_id'] ?? 0) === (int) ($email['id'] ?? 0)
                && Catalog::emailDeServiciu($declansator, $pas['setari'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Fără urmărire pentru abonatul acesta, pe un site mutat de pe MailPoet: a refuzat-o acolo sau nivelul urmăririi importat e „basic”
     * (NewsletterService::faraUrmarireMailPoet, ca la campanii; pista J). Pe orice alt site, false, fără nicio interogare.
     */
    public static function faraUrmarire(PDO $db, int $abonatId): bool
    {
        if (!\App\Support\WpCompat::mailpoet()) {
            return false;
        }
        try {
            return NewsletterService::faraUrmarireMailPoet($db, [$abonatId]) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /** Pixelul și linkurile de clic, semnate cu id-ul trimiterii. */
    public static function cuUrmarire(string $html, int $trimitereId): string
    {
        $baza = rtrim(NewsletterService::appBaseUrl(), '/');
        if ($baza === '' || $trimitereId <= 0) {
            return $html;
        }
        $html = (string) (preg_replace_callback(
            '/<a\s+([^>]*?)href=["\']([^"\']+)["\']([^>]*?)>/si',
            static function (array $m) use ($baza, $trimitereId): string {
                $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (str_starts_with($url, '#') || str_starts_with($url, 'mailto:') || str_starts_with($url, 'tel:')
                    || str_contains($url, '/newsletter/unsubscribe/') || str_contains($url, '/automatizari/c/')
                    || str_contains($url, '/automatizari/oprire/')) {
                    return $m[0];
                }
                $token = NewsletterService::semneaza('automatizare|c|' . $trimitereId . '|' . $url);
                $nou = $baza . '/automatizari/c/' . $trimitereId . '/' . $token . '?u=' . rawurlencode($url);
                return '<a ' . $m[1] . 'href="' . htmlspecialchars($nou, ENT_QUOTES, 'UTF-8') . '"' . $m[3] . '>';
            },
            $html
        ) ?? $html);
        $src = $baza . '/automatizari/d/' . $trimitereId . '/' . NewsletterService::semneaza('automatizare|d|' . $trimitereId);
        $pixel = '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" width="1" height="1" style="display:block;width:1px;height:1px;border:none;opacity:0;" alt="">';
        $poz = strripos($html, '</body>');
        return $poz !== false ? substr($html, 0, $poz) . $pixel . substr($html, $poz) : $html . $pixel;
    }

    /**
     * Trimite emailul unui pas către abonat (aruncă la eșec, ca OrderMailer). `$rezervat`: locul din limita zilnică a
     * SMTP-ului e deja luat (Motor, BugetTrimitere::rezerva), deci emailul nu se mai numără o dată. Cu un declanșator de
     * serviciu, `$abonat` e destinatarul din Servicii::destinatar: subsolul și antetele duc la linkul de oprire, urmărirea doar
     * dacă `urmarit`, tipul în istoric `automatizare_serviciu`.
     */
    public static function trimite(PDO $db, array $email, array $abonat, array $rulare, string $pas, int $trimitereId, array $setari,
        bool $rezervat = false, ?string $declansator = null, bool $serviciu = false): void
    {
        if (NewsletterService::appBaseUrl() === '') {
            // Fără adresa site-ului linkul de dezabonare ar fi mort: nu pleacă nimic (ca la campanii).
            throw new RuntimeException('Adresa site-ului (APP_URL) lipsește, deci linkul de dezabonare n-ar funcționa.');
        }
        if ($declansator !== null && ($serviciu || Catalog::eServiciu($declansator))) {
            $compus = self::compune($email, $abonat, (array) $rulare['context'], $setari, false, $declansator, (int) ($rulare['comanda_id'] ?? 0), true);
            $html = !empty($abonat['urmarit']) ? self::cuUrmarire($compus['html'], $trimitereId) : $compus['html'];
            OrderMailer::sendCustom((string) $abonat['email'], $compus['subiect'], $html, $setari, $db, [
                'email_type' => self::TIP_ISTORIC_SERVICIU,
                'source' => 'automatizare',
                'meta' => ['automatizare_id' => (int) $rulare['automatizare_id'], 'pas' => $pas, 'email_id' => (int) $email['id'], 'serviciu' => 1],
                'headers' => NewsletterService::anteteListaDezabonare($compus['dezabonare']),
                LimitaSmtp::REZERVAT => $rezervat,
            ]);
            return;
        }
        $compus = self::compune($email, $abonat, (array) $rulare['context'], $setari, false, null, (int) ($rulare['comanda_id'] ?? 0));
        $html = !empty($abonat['fara_urmarire']) ? $compus['html'] : self::cuUrmarire($compus['html'], $trimitereId);
        OrderMailer::sendCustom($abonat['email'], $compus['subiect'], $html, $setari, $db, [
            'email_type' => self::TIP_ISTORIC,
            'source' => 'automatizare',
            'meta' => ['automatizare_id' => (int) $rulare['automatizare_id'], 'pas' => $pas, 'email_id' => (int) $email['id']],
            'headers' => NewsletterService::anteteListaDezabonare($compus['dezabonare']),
            LimitaSmtp::REZERVAT => $rezervat,
        ]);
    }

    /**
     * Emailul de test al unui pas (din editor): la o adresă dată, cu exemple în locul codurilor, subsolul de test, fără
     * urmărire și fără să atingă vreo rulare sau numărătoare.
     */
    public static function trimiteTest(PDO $db, array $email, string $adresa, array $setari): void
    {
        $adresa = strtolower(trim($adresa));
        if (!filter_var($adresa, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Adresa de test nu e validă.');
        }
        $automatizare = Flux::citeste($db, (int) ($email['automatizare_id'] ?? 0));
        $compus = self::compune($email, ['id' => 0, 'email' => $adresa], Servicii::exemple(), $setari, true,
            $automatizare !== null ? (string) $automatizare['declansator'] : null, 0, self::emailDeServiciu($db, $email, $automatizare));
        OrderMailer::sendCustom($adresa, '[Test] ' . $compus['subiect'], $compus['html'], $setari, $db, [
            'email_type' => 'newsletter_automatizare_test',
            'source' => 'automatizare_test',
            'meta' => ['automatizare_id' => (int) ($email['automatizare_id'] ?? 0), 'email_id' => (int) ($email['id'] ?? 0)],
        ]);
    }

    /**
     * „Anunță-mă pe email”: un email scurt către administrator (destinatarii pasului sau adresa de contact a site-ului).
     * Ca orice anunț către administrator, pleacă și peste limita zilnică a SMTP-ului (App\Support\LimitaSmtp): fără loc
     * rezervat, OrderMailer îl numără la plecare, câte unul pe destinatar.
     */
    public static function anuntaAdmin(PDO $db, array $automatizare, array $rulare, array $setariPas, array $setari): void
    {
        $destinatari = array_values(array_filter(array_map('trim', explode(',', (string) ($setariPas['destinatari'] ?? '')))));
        if ($destinatari === []) {
            $contact = Brand::emailContact($db, $setari);
            $destinatari = $contact !== '' ? [$contact] : [];
        }
        if ($destinatari === []) {
            throw new RuntimeException('Nu există o adresă a administratorului (Setări site → contact).');
        }
        $valori = self::valoriCoduri((array) $rulare['context'], (string) $rulare['email'], $setari);
        $subiect = trim((string) ($setariPas['subiect'] ?? ''));
        $subiect = self::faraCoduriRamase(self::inlocuiesteCodurile($subiect !== '' ? $subiect : 'Automatizarea „' . (string) $automatizare['nume'] . '”',
            $valori, false));
        $mesaj = trim((string) ($setariPas['mesaj'] ?? ''));
        $e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
        $serviciu = Catalog::eServiciu((string) ($automatizare['declansator'] ?? ''));
        $corp = '<p>' . $e('Automatizarea „' . (string) $automatizare['nume'] . '” a ajuns la pasul „Anunță-mă”.') . '</p>'
            . '<p>' . $e(($serviciu ? 'Persoana: ' : 'Abonat: ') . (string) $rulare['email']) . '</p>'
            . ((string) ($valori['{{numar_comanda}}'] ?? '') !== '' ? '<p>' . $e('Comanda: ' . $valori['{{numar_comanda}}']) . '</p>' : '')
            . ((string) ($valori['{{cod_membru}}'] ?? '') !== '' ? '<p>' . $e('Codul de membru: ' . $valori['{{cod_membru}}']) . '</p>' : '')
            . ((string) ($valori['{{suma_donatiei}}'] ?? '') !== '' ? '<p>' . $e('Donația: ' . $valori['{{suma_donatiei}}']) . '</p>' : '')
            . ($mesaj !== '' ? '<p>' . nl2br($e(self::faraCoduriRamase(self::inlocuiesteCodurile($mesaj, $valori, false)))) . '</p>' : '');
        // Documentul întreg, cu titlul scăpat: altfel OrderMailer::sendCustom pune subiectul ca atare în <title>, iar subiectul
        // poate avea date venite de la vizitator ({{prenume}} din coș sau din comandă) — HTML străin în emailul adminului.
        $document = '<!doctype html><html lang="ro"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $e($subiect) . '</title></head><body style="margin:0;padding:20px;background:#f4f6f8;font-family:Arial,sans-serif;color:#1f2937;">'
            . '<div style="max-width:680px;margin:0 auto;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:18px;">'
            . $corp . '</div></body></html>';
        foreach ($destinatari as $adresa) {
            OrderMailer::sendCustom($adresa, $subiect, $document, $setari, $db, [
                'email_type' => 'automatizare_anunt',
                'source' => 'automatizare',
                'meta' => ['automatizare_id' => (int) $automatizare['id']],
            ]);
        }
    }

    // ── Urmărirea (rutele mereu deschise /automatizari/d/… și /automatizari/c/…) ───────────────────────────────────────

    /** Pixelul: o deschidere numărată doar cu o semnătură bună și cu pluginul pe site. */
    public static function laDeschidere(PDO $db, int $trimitereId, string $token, bool $numara): void
    {
        if ($trimitereId <= 0 || !NewsletterService::semnaturaNoua('automatizare|d|' . $trimitereId, $token) || !$numara) {
            return;
        }
        $db->prepare(
            'UPDATE automatizari_trimiteri SET deschis_la = COALESCE(deschis_la, :acum), deschideri = deschideri + 1 WHERE id = :id'
            . self::DOAR_URMARITI
        )->execute(['acum' => Ceas::sql(), 'id' => $trimitereId]);
    }

    /**
     * Un abonat care a refuzat urmărirea după ce emailul a plecat (cu pixel și linkuri) nu mai e numărat de atunci: pixelul și
     * clicul lui nu scriu nimic (linkul merge mai departe).
     */
    private const DOAR_URMARITI = ' AND NOT EXISTS (SELECT 1 FROM newsletter_subscribers s
        WHERE s.id = automatizari_trimiteri.abonat_id AND s.fara_urmarire = 1)';

    /**
     * Clicul: adresa la care se merge (doar una semnată de noi pentru trimiterea asta) sau null. Un clic e și o deschidere
     * (clientul de email poate bloca pozele).
     */
    public static function laClic(PDO $db, int $trimitereId, string $token, string $url, bool $numara): ?string
    {
        if ($trimitereId <= 0 || $url === '' || !NewsletterService::semnaturaNoua('automatizare|c|' . $trimitereId . '|' . $url, $token)) {
            return null;
        }
        if ($numara) {
            $acum = Ceas::sql();
            try {
                $db->prepare(
                    'UPDATE automatizari_trimiteri SET clic_la = COALESCE(clic_la, :acum), clicuri = clicuri + 1,
                            deschis_la = COALESCE(deschis_la, :acum2) WHERE id = :id' . self::DOAR_URMARITI
                )->execute(['acum' => $acum, 'acum2' => $acum, 'id' => $trimitereId]);
            } catch (\Throwable) {
                // Numărătoarea nu oprește niciodată linkul semnat.
            }
        }
        return $url;
    }

    /** Setările site-ului (pentru cron și editor). */
    public static function setari(PDO $db): array
    {
        return Settings::all($db);
    }
}

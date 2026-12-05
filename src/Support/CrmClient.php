<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Cererile site-ului spre CRM-ul ANDAXI, cu cheia site-ului (`LICENTA_CHEIE`): licența (`LicentaSincronizare`), prețurile și
 * abonamentul (`AbonamentCrm`, `GET …/api/site/abonament`) și cererea unui plugin (`POST …/api/site/cerere-plugin`).
 * Aceleași reguli pentru toate (docs/SECURITATE.md, „Cererile spre CRM”):
 *
 *  - doar HTTPS, cu certificatul și numele serverului verificate; `http://` doar spre aceeași mașină (`127.0.0.1`,
 *    `localhost`, `::1`: testele, cu un CRM simulat). O adresă cu utilizator și parolă e refuzată;
 *  - nicio redirecționare urmată;
 *  - conectarea cel mult 5 secunde, toată cererea cel mult 10 (licența: 15), răspunsul cel mult 64 KB (licența: 256 KB),
 *    altfel transferul se oprește;
 *  - cheia pleacă doar în antetul `Authorization: Bearer` și nu apare în niciun mesaj (`faraCheie`), chiar dacă biblioteca
 *    ar pune-o într-o eroare.
 *
 * Nu aruncă: întoarce `cod` (codul HTTP, 0 fără răspuns), `corp` și `eroare` (gol dacă a venit un răspuns întreg, oricare
 * ar fi codul lui; altfel motivul, de citit de om).
 */
final class CrmClient
{
    public const TIMP_CONECTARE = 5;
    public const TIMP_TOTAL = 10;
    public const MARIME_MAXIMA = 65536;

    public function __construct(
        private string $cheie,
        private int $timpTotal = self::TIMP_TOTAL,
        private int $marimeMaxima = self::MARIME_MAXIMA,
    ) {
        $this->timpTotal = max(1, $this->timpTotal);
        $this->marimeMaxima = max(1024, $this->marimeMaxima);
    }

    /** @return array{cod: int, corp: string, eroare: string} */
    public function get(string $url, string $userAgent): array
    {
        return $this->cere($url, $userAgent, null);
    }

    /**
     * POST cu un corp JSON (UTF-8).
     *
     * @return array{cod: int, corp: string, eroare: string}
     */
    public function postJson(string $url, array $date, string $userAgent): array
    {
        $corp = json_encode($date, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($corp === false) {
            return ['cod' => 0, 'corp' => '', 'eroare' => 'cererea nu a putut fi scrisă ca JSON'];
        }
        return $this->cere($url, $userAgent, $corp);
    }

    /** Adresă de pe aceeași mașină (nu trece prin rețea): doar ea poate fi `http://`. */
    public static function esteLocal(string $url): bool
    {
        $gazda = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        return in_array($gazda, ['127.0.0.1', 'localhost', '::1'], true);
    }

    /** Textul fără cheie (`***` în locul ei). */
    public function faraCheie(string $text): string
    {
        return $this->cheie !== '' && strlen($this->cheie) >= 8 ? str_replace($this->cheie, '***', $text) : $text;
    }

    /** @return array{cod: int, corp: string, eroare: string} */
    private function cere(string $url, string $userAgent, ?string $corpPost): array
    {
        if (!function_exists('curl_init')) {
            return ['cod' => 0, 'corp' => '', 'eroare' => 'extensia PHP curl lipsește'];
        }
        $parti = parse_url($url);
        $schema = is_array($parti) ? strtolower((string) ($parti['scheme'] ?? '')) : '';
        $local = self::esteLocal($url);
        if (!is_array($parti) || !isset($parti['host']) || isset($parti['user']) || isset($parti['pass'])
            || !($schema === 'https' || ($schema === 'http' && $local))) {
            return ['cod' => 0, 'corp' => '', 'eroare' => 'adresa CRM-ului trebuie să fie https:// (cheia site-ului nu pleacă necriptată)'];
        }
        $antete = [
            'Authorization: Bearer ' . $this->cheie,
            'Accept: application/json',
            'User-Agent: ' . $userAgent,
        ];
        $corp = '';
        $preaMare = false;
        $marime = $this->marimeMaxima;
        $ch = curl_init($url);
        $optiuni = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $local ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(self::TIMP_CONECTARE, $this->timpTotal),
            CURLOPT_TIMEOUT => $this->timpTotal,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $bucata) use (&$corp, &$preaMare, $marime): int {
                if (strlen($corp) + strlen($bucata) > $marime) {
                    $preaMare = true;
                    return 0; // oprește transferul
                }
                $corp .= $bucata;
                return strlen($bucata);
            },
        ];
        if ($corpPost === null) {
            $optiuni[CURLOPT_HTTPGET] = true;
        } else {
            $optiuni[CURLOPT_POST] = true;
            $optiuni[CURLOPT_POSTFIELDS] = $corpPost;
            $antete[] = 'Content-Type: application/json; charset=utf-8';
            // Fără „Expect: 100-continue”: corpul e mic și pleacă odată cu cererea.
            $antete[] = 'Expect:';
        }
        $optiuni[CURLOPT_HTTPHEADER] = $antete;
        curl_setopt_array($ch, $optiuni);
        $mers = curl_exec($ch);
        $cod = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $eroare = curl_error($ch);
        curl_close($ch);

        $gazda = (string) ($parti['host'] ?? '');
        if ($preaMare) {
            return ['cod' => $cod, 'corp' => '', 'eroare' => 'CRM-ul (' . $gazda . ') a trimis mai mult de ' . $this->marimeMaxima . ' de octeți'];
        }
        if ($mers === false) {
            return ['cod' => 0, 'corp' => '', 'eroare' => 'CRM-ul (' . $gazda . ') nu răspunde: ' . $this->faraCheie($eroare !== '' ? $eroare : 'fără răspuns')];
        }
        return ['cod' => $cod, 'corp' => $corp, 'eroare' => ''];
    }
}

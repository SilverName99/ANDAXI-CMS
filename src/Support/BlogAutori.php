<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Autorul la articolele blogului (cerut de proprietar pe 4 decembrie 2026, pentru Biovitality; docs/PLUGINURI.md, „Blog”):
 * bifa „Arată autorul la articole” din Blog → Autori (setarea `blog_arata_autor`, implicit '1' = ca până acum; lipsa ei din
 * `settings` înseamnă tot '1', deci paginile rămân octet cu octet cele de dinainte).
 *
 * Cu bifa scoasă, pe site nu se mai vede niciun autor: cardurile listei (/blog, categoriile, etichetele, căutarea,
 * {{blog_posts}}: numele și poza), articolul (șablonul implicit și orice șablon: elementele cu autorul scoase, tokenurile
 * {{blog_author_*}} goale), articolele de pe prima pagină (secțiunea „blog” și {{latest_posts}}), API-ul public
 * (/api/blog/posts: câmpurile autorului goale), iar în datele structurate BlogPosting autorul e firma (Organization; Google
 * cere un autor). Autorii rămân în bază și se administrează ca înainte; bifa pusă la loc îi arată din nou. Nu există pagini
 * de autor (linkul {{blog_author_url}} ducea la /blog), deci nici adrese de scos din sitemap.
 */
final class BlogAutori
{
    /** Cheia setării: '1' (sau lipsă) = autorul se arată, '0' = nu. */
    public const CHEIE = 'blog_arata_autor';

    /** Tokenurile autorului în șabloanele articolelor (BlogTemplateFields, „author”). */
    public const TOKENURI = ['{{blog_author_name}}', '{{blog_author_bio}}', '{{blog_author_avatar}}', '{{blog_author_url}}', '{{blog_author_initials}}'];

    /** Câmpurile autorului dintr-un rând de articol (listele, API-ul). */
    private const CAMPURI = ['author_name', 'author_slug', 'author_bio', 'author_avatar_url'];

    /** @param array<string, mixed> $setari */
    public static function arata(array $setari): bool
    {
        return trim((string) ($setari[self::CHEIE] ?? '1')) !== '0';
    }

    /** Bifa citită din bază (o singură cheie), pentru codul care n-are setările la îndemână. Fără bază: ca până acum. */
    public static function arataDinBaza(?\PDO $db): bool
    {
        if (!$db instanceof \PDO) {
            return true;
        }
        try {
            $stmt = $db->prepare('SELECT `value` FROM settings WHERE `key` = :k LIMIT 1');
            $stmt->execute(['k' => self::CHEIE]);
            $valoare = $stmt->fetchColumn();
        } catch (\Throwable) {
            return true;
        }

        return self::arata([self::CHEIE => is_string($valoare) ? $valoare : '1']);
    }

    /**
     * Rândurile de articole cu câmpurile autorului golite (cele care există), când autorul nu se arată; altfel neatinse.
     *
     * @param list<array<string, mixed>>|array<int, mixed> $randuri
     * @return array<int, mixed>
     */
    public static function golesteLista(array $randuri, bool $arata): array
    {
        if ($arata) {
            return $randuri;
        }
        foreach ($randuri as &$rand) {
            if (is_array($rand)) {
                $rand = self::golesteRand($rand);
            }
        }
        unset($rand);

        return $randuri;
    }

    /**
     * @param array<string, mixed> $rand
     * @return array<string, mixed>
     */
    public static function golesteRand(array $rand): array
    {
        foreach (self::CAMPURI as $camp) {
            if (array_key_exists($camp, $rand)) {
                $rand[$camp] = '';
            }
        }

        return $rand;
    }

    /**
     * Șablonul unui articol fără autor (înainte de înlocuirea tokenurilor): scoate elementele autorului — cele cu o clasă
     * „author”/„autor” (`blog-article-default__author-name`, `author-box`, `post-autor`…), cu tot ce au înăuntru; un element
     * fără clasă care are doar un token al autorului (`<span>{{blog_author_name}}</span>`); o poză cu {{blog_author_avatar}};
     * un link spre {{blog_author_url}} — și separatorul lipit de ele (`<span>•</span>`), ca rândul cu data să nu înceapă cu „•”.
     * Tokenurile rămase (în texte, atribute, CSS sau JS) le golește apoi înlocuirea obișnuită.
     */
    public static function scoateDinSablon(string $html): string
    {
        if ($html === '') {
            return $html;
        }
        $semn = "\x00AUTOR\x00";
        $tokenuri = 'blog_author_(?:name|bio|initials|avatar|url)';

        // 1. Elementele cu o clasă a autorului, întregi (perechea închiderii numărată, ca un <div> cu <div>-uri înăuntru să
        //    plece tot).
        $html = self::scoateElemente($html, static function (string $deschidere): bool {
            if (preg_match('/\sclass\s*=\s*(["\'])(.*?)\1/is', $deschidere, $m) !== 1) {
                return false;
            }
            foreach (preg_split('/\s+/', trim($m[2])) ?: [] as $clasa) {
                if (preg_match('/(?:^|[_-])(?:author|autor)(?:$|[_-])/i', $clasa) === 1) {
                    return true;
                }
            }
            return false;
        }, $semn);

        // 2. Un element cu doar un token al autorului, o poză a autorului, un link spre pagina autorului.
        $html = (string) preg_replace('/<([a-z][a-z0-9]*)\b[^>]*>\s*\{\{' . $tokenuri . '\}\}\s*<\/\1\s*>/i', $semn, $html);
        $html = (string) preg_replace('/<img\b[^>]*\{\{blog_author_avatar\}\}[^>]*>/i', $semn, $html);
        $html = (string) preg_replace('/<a\b[^>]*href\s*=\s*(["\'])\{\{blog_author_url\}\}\1[^>]*>.*?<\/a\s*>/is', $semn, $html);

        // 3. Separatorul lipit de un element scos (după el sau, la capătul rândului, înaintea lui).
        $separator = '<(span|i|em|small|b)\b[^>]*>\s*(?:•|·|\||\/|&bull;|&middot;|&#8226;|–|-)\s*<\/\1\s*>';
        $html = (string) preg_replace('/' . preg_quote($semn, '/') . '\s*' . $separator . '/u', $semn, $html);
        $html = (string) preg_replace('/' . $separator . '\s*' . preg_quote($semn, '/') . '(?=\s*<\/)/u', $semn, $html);

        // Semnul pleacă împreună cu spațiile de dinaintea lui de pe același rând (fără rânduri goale în plus).
        return (string) preg_replace('/[ \t]*' . preg_quote($semn, '/') . '(?:[ \t]*\r?\n)?/', '', $html);
    }

    /** Tokenurile autorului, goale (pentru înlocuirea din șablon). @return array<string, string> */
    public static function tokenuriGoale(): array
    {
        return array_fill_keys(self::TOKENURI, '');
    }

    /**
     * Scoate din HTML elementele a căror etichetă de deschidere se potrivește, cu tot conținutul lor (până la închiderea
     * pereche), și pune `$semn` în locul lor. Elementele fără închidere (img, br…) pleacă singure.
     *
     * @param callable(string): bool $potrivire
     */
    private static function scoateElemente(string $html, callable $potrivire, string $semn): string
    {
        $goale = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];
        $pozitie = 0;
        while (preg_match('/<([a-z][a-z0-9-]*)\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE, $pozitie) === 1) {
            $deschidere = (string) $m[0][0];
            $start = (int) $m[0][1];
            $nume = strtolower((string) $m[1][0]);
            if (!$potrivire($deschidere)) {
                $pozitie = $start + strlen($deschidere);
                continue;
            }
            $sfarsit = $start + strlen($deschidere);
            if (!in_array($nume, $goale, true) && !str_ends_with(rtrim($deschidere, " \t\r\n"), '/>')) {
                $adancime = 1;
                $cauta = $sfarsit;
                while ($adancime > 0 && preg_match('/<(\/?)' . preg_quote($nume, '/') . '\b[^>]*>/i', $html, $t, PREG_OFFSET_CAPTURE, $cauta) === 1) {
                    $adancime += $t[1][0] === '/' ? -1 : 1;
                    $cauta = (int) $t[0][1] + strlen((string) $t[0][0]);
                }
                if ($adancime > 0) {
                    // Fără închidere: nu ghicim unde se termină, lăsăm elementul (tokenurile lui se golesc oricum).
                    $pozitie = $sfarsit;
                    continue;
                }
                $sfarsit = $cauta;
            }
            $html = substr($html, 0, $start) . $semn . substr($html, $sfarsit);
            $pozitie = $start + strlen($semn);
        }

        return $html;
    }
}

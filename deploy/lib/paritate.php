<?php

declare(strict_types=1);

/**
 * Pasul 11 al adoptării unui site WordPress (pista N; docs/DEPLOY.md, „Adoptarea unui site WordPress”, și docs/MAGAZIN-WC.md, „N.
 * Comparația site vechi – site nou”): raportul de paritate al harness-ului (tools/dev/paritate-wp/raport.cjs, făcut de noi pe copia
 * de verificare sau pe oglinda locală, cu dovezile P2-http ale lui paritate-http.php) e „bun de comutare” doar dacă:
 *
 *  - e un raport al harness-ului (`format` paritate-wp/2) și sha256-ul lui (JSON-ul compact cu câmpul „sha256” gol, exact ca
 *    `raport.cjs verifica`) e cel scris în el și cel dat de noi pe alt drum (`--sha-paritate=`, ca `--sha-captura=`);
 *  - verdictul e „trecut”, fără niciun punct „în așteptare” (felia ultimă, deci toate punctele judecate);
 *  - e făcut pe codul care se adoptă (`commit` = COMMIT-ul versiunii) și cu configurația de pe server (`config_sha256` = sha256 al lui
 *    site/privat/paritate.json, când există).
 *
 * Deploy-ul nu are Node: sha256-ul se recalculează aici, cu aceeași formă a JSON-ului ca JSON.stringify (obiectele rămân obiecte,
 * ordinea cheilor, fără „\/”, Unicode și separatorii de rând nescăpați, numerele întregi fără „.0”, iar numerele cu virgulă în forma
 * Number.prototype.toString: `0.000012`, nu `1.2e-5` ca json_encode; `1e+21`, nu `1.0e+21`; `100000000000000000000`).
 */

namespace Platforma\Deploy;

final class RaportParitate
{
    public const FORMAT = 'paritate-wp/2';

    /** sha256 al raportului, ca semnatura() din raport.cjs: JSON-ul compact al obiectului cu „sha256” gol. */
    public static function sha256(object $raport): string
    {
        $copie = clone $raport;
        $copie->sha256 = '';
        return hash('sha256', self::json($copie));
    }

    /** JSON.stringify(v) al unei valori citite cu json_decode(…, false). */
    public static function json(mixed $v): string
    {
        if ($v instanceof \stdClass) {
            $p = [];
            foreach (get_object_vars($v) as $k => $x) {
                $p[] = self::json((string) $k) . ':' . self::json($x);
            }
            return '{' . implode(',', $p) . '}';
        }
        if (is_array($v)) {
            return '[' . implode(',', array_map([self::class, 'json'], $v)) . ']';
        }
        if (is_float($v)) {
            return self::numarJs($v);
        }
        return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    /** Un număr cu virgulă ca Number.prototype.toString (ECMAScript, Number::toString): cifrele cele mai scurte, apoi forma lor. */
    public static function numarJs(float $f): string
    {
        if (is_nan($f) || is_infinite($f)) {
            return 'null';
        }
        if ($f == 0.0) {
            return '0';
        }
        $vechi = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        $r = strtolower(var_export(abs($f), true));
        ini_set('serialize_precision', (string) $vechi);
        $exp = 0;
        if (str_contains($r, 'e')) {
            [$r, $e] = explode('e', $r, 2);
            $exp = (int) $e;
        }
        [$intreg, $fractie] = array_pad(explode('.', $r, 2), 2, '');
        $cifre = $intreg . $fractie;
        $n = strlen($intreg) + $exp;
        $fara = ltrim($cifre, '0');
        $n -= strlen($cifre) - strlen($fara);
        $cifre = rtrim($fara, '0');
        $k = strlen($cifre);
        if ($k <= $n && $n <= 21) {
            $t = $cifre . str_repeat('0', $n - $k);
        } elseif (0 < $n && $n <= 21) {
            $t = substr($cifre, 0, $n) . '.' . substr($cifre, $n);
        } elseif (-6 < $n && $n <= 0) {
            $t = '0.' . str_repeat('0', -$n) . $cifre;
        } else {
            $e = $n - 1;
            $t = $cifre[0] . ($k > 1 ? '.' . substr($cifre, 1) : '') . 'e' . ($e >= 0 ? '+' : '-') . abs($e);
        }
        return ($f < 0 ? '-' : '') . $t;
    }

    /**
     * Problemele raportului (gol = bun de comutare).
     *
     * @return list<string>
     */
    public static function probleme(string $fisier, ?string $shaDat, string $commit, ?string $configSha): array
    {
        if (!is_file($fisier) || !is_readable($fisier)) {
            return ['raportul de paritate ' . $fisier . ' nu există sau nu se poate citi'];
        }
        $r = json_decode((string) file_get_contents($fisier), false, 512);
        if (!$r instanceof \stdClass || ($r->format ?? null) !== self::FORMAT) {
            return ['raportul de paritate ' . basename($fisier) . ' nu e un raport al harness-ului (' . self::FORMAT . ')'];
        }
        $p = [];
        $sha = self::sha256($r);
        if (!is_string($r->sha256 ?? null) || !hash_equals($sha, $r->sha256)) {
            $p[] = 'raportul de paritate a fost schimbat după ce a fost scris (sha256-ul lui nu se potrivește)';
        }
        if ($shaDat === null || preg_match('/^[0-9a-f]{64}$/', $shaDat) !== 1) {
            $p[] = 'lipsește --sha-paritate=<sha256> (îl primești de la noi odată cu raportul, pe alt drum)';
        } elseif (!hash_equals($shaDat, $sha)) {
            $p[] = 'raportul de paritate nu e cel pe care ți l-am dat (sha256 ' . substr($sha, 0, 12) . '…, nu ' . substr($shaDat, 0, 12) . '…)';
        }
        if (($r->verdict ?? null) !== 'trecut') {
            $p[] = 'verdictul raportului de paritate e „' . (is_string($r->verdict ?? null) ? $r->verdict : '?') . '”, nu „trecut”';
        }
        $sumar = $r->sumar ?? null;
        $asteptare = $sumar instanceof \stdClass ? (int) ($sumar->{'în așteptare'} ?? 0) : 0;
        if ($asteptare > 0) {
            $p[] = 'raportul de paritate are ' . $asteptare . ' puncte „în așteptare” (e al unei felii de dinainte, nu al celei din urmă)';
        }
        if (!is_string($r->commit ?? null) || $r->commit === '' || !str_starts_with($commit, $r->commit) || strlen($r->commit) < 7) {
            $p[] = 'raportul de paritate e făcut pe alt cod (' . (is_string($r->commit ?? null) ? substr($r->commit, 0, 12) : 'fără commit') . '), nu pe versiunea adoptată ('
                . substr($commit, 0, 12) . ')';
        }
        if ($configSha !== null && ($r->config_sha256 ?? null) !== $configSha) {
            $p[] = 'raportul de paritate e făcut cu altă configurație decât site/privat/paritate.json de pe server';
        }
        return $p;
    }
}

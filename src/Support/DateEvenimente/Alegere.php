<?php

declare(strict_types=1);

namespace App\Support\DateEvenimente;

use App\Support\MagazinWc\Mod;
use App\Support\MagazinWc\Pret;
use PDO;

/**
 * Alegerea datei unui produs-eveniment la cumpărare (pista K; docs/MAGAZIN-WC.md, „K. Datele evenimentelor”), pe un site mutat de pe
 * WooCommerce (`magazin_wc`) cu pluginul „Date pentru evenimente” vizibil:
 *
 *  - un produs cu măcar o dată activă (trecută sau viitoare) nu intră în coș fără o dată **viitoare** a lui (Date::inViitor: ziua de
 *    început nu a trecut, după ziua site-ului), pe orice drum al adăugării: formularul produsului (`wcpc_selected_date`, CAMP),
 *    `?add-to-cart=<id>&selected_date=<zi>` (PARAMETRU), API-ul coșului (`/api/wc/cos/adauga`) și `wc/v1/cos-plutitor.js` (care
 *    trimite câmpul formularului prin API); refuzul are mesajul lui, în forma WooCommerce;
 *  - valoarea aleasă e id-ul datei (lista de pe pagina produsului) sau ziua ei, „Y-m-d” (adresele calendarului, `?selected_date=`);
 *    o zi cu mai multe date ale aceluiași produs o alege pe prima, în ordinea lor;
 *  - rândul coșului ține datele arătate (perechi(): eticheta și valoarea, ca pluginul WooCommerce: ziua de început „Y-m-d”, orele
 *    „HH:MM to HH:MM”, nota) și id-ul datei (`data_id`); la fiecare citire a coșului și la plasarea comenzii data se verifică din nou
 *    (verificaRand): una ștearsă, ascunsă, trecută sau a altui produs scoate rândul din coș, cu mesajul lui;
 *  - linia comenzii primește datele arătate și cheile ascunse `_wcpc_data_id`, `_wcpc_data` (Date::META_ID, META_ZI).
 *
 * Cu pluginul oprit (sau pe un site fără `magazin_wc`) produsele se vând ca înainte, fără dată.
 */
final class Alegere
{
    /** Numele câmpului din formularul produsului. */
    public const CAMP = 'wcpc_selected_date';
    /** Parametrul adreselor (`?selected_date=`, ca pluginul WooCommerce). */
    public const PARAMETRU = 'selected_date';

    /** Alegerea datei e pornită (site `magazin_wc`, pluginul vizibil, tabelul lui)? */
    public static function activ(?PDO $db): bool
    {
        return Mod::activ() && DateEvenimente::disponibil($db);
    }

    /** Produsul se cumpără doar cu o dată (are măcar o dată, și ascunsă: Date::areDate)? @param array<string, mixed> $produs */
    public static function ceruta(PDO $db, array $produs): bool
    {
        return self::activ($db) && Date::areDate($db, (int) $produs['id']);
    }

    /** Ziua de azi a site-ului („Y-m-d”). */
    public static function azi(): string
    {
        return date('Y-m-d');
    }

    /**
     * Data aleasă: id-ul unei date viitoare a produsului, sau ziua ei („Y-m-d”); altfel null.
     *
     * @param array<string, mixed> $produs
     * @return array<string, mixed>|null
     */
    public static function rezolva(PDO $db, array $produs, string $valoare, string $azi): ?array
    {
        $valoare = trim($valoare);
        $zi = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $valoare) === 1;
        $id = preg_match('/^\d{1,10}$/D', $valoare) === 1 ? (int) $valoare : 0;
        if (!$zi && $id <= 0) {
            return null;
        }
        foreach (Date::viitoare($db, (int) $produs['id'], $azi) as $d) {
            if ($zi ? $d['data_inceput'] === $valoare : $d['id'] === $id) {
                return $d;
            }
        }
        return null;
    }

    /**
     * Verifică data trimisă la adăugarea în coș. Un produs fără date: bun, fără dată. Altfel o dată viitoare a lui, sau mesajul
     * refuzului (HTML, ca mesajele WooCommerce ale coșului).
     *
     * @param array<string, mixed> $produs
     * @return array{ok: bool, data: array<string, mixed>|null, mesaj: string|null}
     */
    public static function valideaza(PDO $db, array $produs, ?string $valoare, ?string $azi = null): array
    {
        if (!self::ceruta($db, $produs)) {
            return ['ok' => true, 'data' => null, 'mesaj' => null];
        }
        $azi ??= self::azi();
        $titlu = '&bdquo;' . Pret::titlu((string) $produs['name']) . '&rdquo;';
        if (Date::viitoare($db, (int) $produs['id'], $azi) === []) {
            return ['ok' => false, 'data' => null, 'mesaj' => 'Ne pare rău, ' . $titlu . ' nu are acum nicio dată la care să te poți înscrie.'];
        }
        $valoare = trim((string) $valoare);
        if ($valoare === '') {
            return ['ok' => false, 'data' => null, 'mesaj' => 'Te rog alege o dată pentru ' . $titlu . '.'];
        }
        $d = self::rezolva($db, $produs, $valoare, $azi);
        if ($d === null) {
            return ['ok' => false, 'data' => null, 'mesaj' => 'Data aleasă pentru ' . $titlu . ' nu mai este disponibilă. Te rog alege altă dată.'];
        }
        return ['ok' => true, 'data' => $d, 'mesaj' => null];
    }

    /**
     * Rândul unui coș, verificat din nou (la fiecare citire și la plasare): produsul fără date e bun oricum; unul cu date cere ca data
     * rândului să existe, să fie a lui, activă și viitoare. Întoarce data (pentru perechile de azi) sau motivul scoaterii.
     *
     * @param array<string, mixed> $produs
     * @return array{ok: bool, data: array<string, mixed>|null, mesaj: string|null}
     */
    public static function verificaRand(PDO $db, array $produs, ?int $dataId, ?string $azi = null): array
    {
        if (!self::ceruta($db, $produs)) {
            return ['ok' => true, 'data' => null, 'mesaj' => null];
        }
        $d = $dataId !== null ? Date::dupaId($db, $dataId) : null;
        if ($d === null || $d['product_id'] !== (int) $produs['id'] || $d['activ'] !== 1 || !Date::inViitor($d, $azi ?? self::azi())) {
            return ['ok' => false, 'data' => null, 'mesaj' => '&bdquo;' . Pret::titlu((string) $produs['name'])
                . '&rdquo; a fost scos din coș pentru că data aleasă nu mai este disponibilă. Alege din nou o dată pe pagina produsului.'];
        }
        return ['ok' => true, 'data' => $d, 'mesaj' => null];
    }

    /**
     * Datele arătate ale unei linii (coșul, comanda, emailurile), în forma pluginului WooCommerce: ziua de început „Y-m-d”, orele
     * „HH:MM to HH:MM” (fără ore, rândul lipsește) și nota (fără notă, lipsește), cu etichetele din setare.
     *
     * @param array<string, mixed> $d
     * @return list<array{0: string, 1: string}>
     */
    public static function perechi(?PDO $db, array $d): array
    {
        $r = [[Setari::eticheta($db, 'data'), (string) $d['data_inceput']]];
        $ore = Date::etichetaOre($d);
        if ($ore !== '') {
            $r[] = [Setari::eticheta($db, 'ora'), $ore];
        }
        $nota = trim((string) ($d['nota'] ?? ''));
        if ($nota !== '') {
            $r[] = [Setari::eticheta($db, 'nota'), mb_substr($nota, 0, 500)];
        }
        return $r;
    }

    /**
     * Cheile ascunse ale liniei comenzii (id-ul datei și ziua ei).
     *
     * @param array<string, mixed> $d
     * @return list<array{0: string, 1: string}>
     */
    public static function meta(array $d): array
    {
        return [[Date::META_ID, (string) $d['id']], [Date::META_ZI, (string) $d['data_inceput']]];
    }

    /**
     * Lista datelor de pe pagina produsului (în formularul `wc:adauga_in_cos`): eticheta și primul rând din setare, opțiunile (datele
     * viitoare, în ordinea lor), cea aleasă din adresă (`?selected_date=`, id sau zi) preselectată; câmpul e obligatoriu. Fără date
     * viitoare, nimic (formularul rămâne, iar adăugarea e refuzată cu mesajul ei).
     *
     * @param array<string, mixed> $produs
     * @param array<string, mixed> $get query-ul cererii
     */
    public static function lista(PDO $db, array $produs, array $get, string $azi): string
    {
        $date = Date::viitoare($db, (int) $produs['id'], $azi);
        if ($date === []) {
            return '';
        }
        $ales = is_string($get[self::PARAMETRU] ?? null) ? self::rezolva($db, $produs, (string) $get[self::PARAMETRU], $azi) : null;
        $id = 'wcpc_selected_date_' . (int) ($produs['wc_id'] ?? $produs['id']);
        $o = "\t\t<div class=\"wcpc-product-date-field\" style=\"margin:0 0 1em;\">\n"
            . "\t\t\t<label for=\"" . $id . '" style="display:block;margin:0 0 .4em;font-weight:600;">' . Pret::e(Setari::text($db, 'lista_eticheta')) . "</label>\n"
            . "\t\t\t<select name=\"" . self::CAMP . '" id="' . $id . '" required style="width:100%;max-width:28em;">' . "\n"
            . "\t\t\t\t<option value=\"\">" . Pret::e(Setari::text($db, 'lista_gol')) . "</option>\n";
        foreach ($date as $d) {
            $o .= "\t\t\t\t<option value=\"" . (int) $d['id'] . '"' . ($ales !== null && $ales['id'] === $d['id'] ? ' selected' : '') . '>'
                . Pret::e(Date::etichetaRo($d)) . "</option>\n";
        }
        return $o . "\t\t\t</select>\n\t\t</div>\n";
    }
}

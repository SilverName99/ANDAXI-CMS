<?php

declare(strict_types=1);

namespace App\Support\MagazinWc;

use PDO;
use Throwable;

/**
 * Ce face magazinul după ce o comandă a fost plătită (mutarea unui site WooCommerce; docs/MAGAZIN-WC.md, „Rutele” și „L. Checkout-ul
 * și contul”): plata Stripe (pista H) își face partea ei, banii (starea plății, notele, clientul Stripe, cardul salvat), apoi
 * cheamă `ruleaza()`; o comandă fără nimic de plătit o cheamă checkout-ul (pista L), la plasare. Consecințele le scriu pistele L și I.
 *
 * Contractul: `ruleaza()` se poate chema de mai multe ori pentru aceeași comandă, și în paralel (întoarcerea clientului și
 * webhook-ul). Fiecare efect se întâmplă o singură dată pe comandă: sub un lacăt pe comandă (GET_LOCK), efectul verifică nota lui
 * (`order_notes.autor` = `sistem:<efect>`, scrisă în aceeași tranzacție cu efectul), deci unul terminat nu se repetă, iar unul care
 * pică nu lasă nota și se reia la apelul următor (eroarea merge în jurnalul serverului). `$sursa`: de unde vine apelul (`checkout`,
 * `webhook`, `retur`, `admin`).
 *
 * Efectele pistei L:
 *  - `stoc`: stocul gestionat al fiecărui produs scade cu cantitatea comandată (ca `wc_maybe_reduce_stock_levels`), iar un produs
 *    ajuns la 0 e epuizat; nota spune ce s-a scăzut (ca nota „Stock levels reduced” a WooCommerce).
 * Pista I:
 *  - comanda plătită, anunțată pluginurilor (`comanda.platita`, ComandaPlatita::anunta; `descarcari` dă accesul la fișiere), la
 *    fiecare apel (agățările sunt idempotente);
 *  - `finalizare`: o comandă doar cu produse virtuale și descărcabile trece în „finalizată” (`completed`, `wc-completed`), ca
 *    WooCommerce, și anunță schimbarea (`comanda.status`, de pildă automatizările „comandă finalizată”);
 *  - emailul de confirmare (șablonul „Comandă nouă” din Email-uri, cu fișierele de descărcat), păzit de jurnalul emailurilor.
 */
final class DupaPlata
{
    public static function ruleaza(PDO $db, int $comanda, string $sursa): void
    {
        $c = Comenzi::dupaId($db, $comanda);
        if ($c === null || (string) ($c['payment_status'] ?? '') !== 'paid') {
            return;
        }
        $lacat = 'dupa_plata_' . $comanda;
        try {
            $q = $db->prepare('SELECT GET_LOCK(?, 10)');
            $q->execute([$lacat]);
            if ((int) $q->fetchColumn() !== 1) {
                error_log('ANDAXI-CMS: după plată: comanda ' . $comanda . ' e ocupată (' . $sursa . '); se reia la apelul următor');
                return;
            }
        } catch (Throwable) {
            return;
        }
        try {
            self::efect($db, $comanda, 'stoc', static fn (): string => self::scadeStocul($db, $comanda));
            // Pista I. Comanda plătită, anunțată pluginurilor (`comanda.platita`; `descarcari`: accesul la fișiere), înaintea emailului,
            // ca el să aibă deja linkurile. Agățările sunt idempotente (un al doilea apel nu dă nimic nou), deci fără notă.
            \App\Support\ComandaPlatita::anunta($db, $comanda, 'magazin_wc:' . $sursa);
            // Doar produse virtuale și descărcabile: comanda se finalizează pe loc (ca `needs_processing` al WooCommerce).
            $finalizata = false;
            self::efect($db, $comanda, 'finalizare', static function () use ($db, $comanda, &$finalizata): string {
                [$nota, $finalizata] = self::finalizeazaVirtuala($db, $comanda);
                return $nota;
            });
            if ($finalizata) {
                try {
                    \App\Support\Hooks::ruleaza('comanda.status', $db, $comanda, 'processing', 'completed');
                } catch (Throwable $e) {
                    error_log('ANDAXI-CMS: după plată: comanda.status al comenzii ' . $comanda . ': ' . $e->getMessage());
                }
            }
            // Emailul de confirmare (șablonul „Comandă nouă” din Email-uri, cu fișierele de descărcat), o singură dată: îl păzește
            // jurnalul emailurilor (unul trimis nu mai pleacă; unul picat se reîncearcă la apelul următor).
            try {
                \App\Support\EmailAutomation::sendOrderTemplateById($db, \App\Support\Settings::all($db), $comanda, 'new_order');
            } catch (Throwable $e) {
                error_log('ANDAXI-CMS: după plată: emailul comenzii ' . $comanda . ' a eșuat (' . $e->getMessage() . ')');
            }
        } finally {
            try {
                $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lacat]);
            } catch (Throwable) {
            }
        }
    }

    /** Un efect, o singură dată: dacă nota lui lipsește, îl face și scrie nota, în aceeași tranzacție. */
    private static function efect(PDO $db, int $comanda, string $nume, callable $fa): void
    {
        $autor = 'sistem:' . $nume;
        $q = $db->prepare('SELECT 1 FROM order_notes WHERE order_id = ? AND autor = ? LIMIT 1');
        $q->execute([$comanda, $autor]);
        if ($q->fetchColumn() !== false) {
            return;
        }
        $db->beginTransaction();
        try {
            $nota = $fa();
            $db->prepare('INSERT INTO order_notes (order_id, nota, pentru_client, autor, created_at) VALUES (?, ?, 0, ?, ?)')
                ->execute([$comanda, $nota, $autor, date('Y-m-d H:i:s')]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('ANDAXI-CMS: după plată: efectul „' . $nume . '” al comenzii ' . $comanda . ' a eșuat (' . get_class($e) . ': ' . $e->getMessage() . ')');
        }
    }

    /**
     * Comanda are doar produse virtuale și descărcabile (fișiere la produs sau „descărcabil” din WooCommerce)? Atunci „finalizată”
     * pe loc. Întoarce nota și dacă s-a finalizat acum.
     *
     * @return array{0: string, 1: bool}
     */
    private static function finalizeazaVirtuala(PDO $db, int $comanda): array
    {
        $cuFisiere = '0';
        try {
            $db->query('SELECT 1 FROM produse_fisiere LIMIT 0');
            $cuFisiere = 'EXISTS (SELECT 1 FROM produse_fisiere f WHERE f.product_id = p.id)';
        } catch (Throwable) {
        }
        $q = $db->prepare('SELECT COUNT(*) AS toate, COALESCE(SUM(p.id IS NOT NULL AND p.wc_virtual = 1 AND (p.wc_descarcabil = 1 OR ' . $cuFisiere . ')), 0) AS virtuale
            FROM order_items i LEFT JOIN products p ON p.id = i.product_id WHERE i.order_id = ?');
        $q->execute([$comanda]);
        $r = $q->fetch(PDO::FETCH_ASSOC) ?: ['toate' => 0, 'virtuale' => 0];
        if ((int) $r['toate'] === 0 || (int) $r['virtuale'] !== (int) $r['toate']) {
            return ['Comanda rămâne „în procesare”: are produse care nu sunt virtuale și descărcabile.', false];
        }
        $u = $db->prepare("UPDATE orders SET status = 'completed', wc_status = 'wc-completed' WHERE id = ? AND status = 'processing'");
        $u->execute([$comanda]);
        return $u->rowCount() === 1
            ? ['Comanda are doar produse virtuale și descărcabile: finalizată pe loc (ca WooCommerce).', true]
            : ['Comanda are doar produse virtuale și descărcabile, dar nu mai era „în procesare”: starea ei rămâne.', false];
    }

    /** Scade stocul gestionat al produselor comenzii; întoarce nota (ce s-a scăzut). */
    private static function scadeStocul(PDO $db, int $comanda): string
    {
        $q = $db->prepare('SELECT i.product_id, SUM(i.quantity) AS cant, MAX(p.name) AS nume, MAX(p.stock) AS stoc FROM order_items i
            JOIN products p ON p.id = i.product_id WHERE i.order_id = ? GROUP BY i.product_id');
        $q->execute([$comanda]);
        $scazute = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // Stocul negestionat (0 la import) nu se atinge; cel gestionat scade, cel mult până la 0 (epuizat atunci).
            $u = $db->prepare('UPDATE products SET stock = GREATEST(stock - ?, 0), out_of_stock = IF(stock = 0, 1, out_of_stock) WHERE id = ? AND stock > 0');
            $u->execute([(int) $r['cant'], (int) $r['product_id']]);
            if ($u->rowCount() > 0) {
                $s = $db->prepare('SELECT stock FROM products WHERE id = ?');
                $s->execute([(int) $r['product_id']]);
                $scazute[] = (string) $r['nume'] . ' (' . (int) $r['stoc'] . ' → ' . (int) $s->fetchColumn() . ')';
            }
        }
        Produse::reseteaza();
        return $scazute === [] ? 'Stocul: niciun produs al comenzii nu are stoc gestionat.' : 'Stocul produselor a scăzut: ' . implode(', ', $scazute) . '.';
    }
}

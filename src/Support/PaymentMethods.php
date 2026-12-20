<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Metodele de plată ale comenzilor, într-un singur loc.
 *
 * Lista metodelor „cu cardul" era scrisă de mână în vreo cincisprezece locuri
 * (checkout, ERP, filtrele și etichetele din admin). O metodă nouă uitată într-
 * unul dintre ele însemna, de pildă, o comandă cu cardul trimisă în ERP înainte
 * de plată sau o fereastră de comandă care schimba singură metoda în „ramburs"
 * la salvare. De acum toate citesc de aici.
 */
final class PaymentMethods
{
    /** Plata online cu cardul: comanda se confirmă abia după încasare (sau autorizare, la BT). */
    public const CARD = ['stripe', 'euplatesc', 'btipay'];

    /** Banca Transilvania iPay (cu rate și puncte STAR, pe pagina băncii). */
    public const BT_IPAY = 'btipay';

    /** Metodele fără o plată online care să poată eșua: ramburs și ordin de plată. */
    public const FARA_PLATA_ONLINE = ['cod', 'bank_transfer'];

    /** Metoda e una dintre plățile online cu cardul? */
    public static function esteCard(string $metoda): bool
    {
        return in_array(strtolower(trim($metoda)), self::CARD, true);
    }

    /**
     * Starea plății de arătat (listă, export, contul clientului). „failed" o scrie doar o plată online cu cardul care a
     * eșuat; pe o comandă trecută apoi pe ramburs sau OP (✎ de lângă „Plată” din admin) e a încercării de dinainte, nu a
     * metodei de acum, deci se arată „unpaid" (neplătită), ca la orice ramburs sau OP neîncasat. Restul, neschimbat.
     */
    public static function stareAfisata(string $metoda, string $stare): string
    {
        return strtolower(trim($stare)) === 'failed' && in_array(strtolower(trim($metoda)), self::FARA_PLATA_ONLINE, true)
            ? 'unpaid'
            : $stare;
    }

    /**
     * stareAfisata în SQL, pe coloanele `payment_status` și `payment_method` din `orders` (filtrul stării plății al listei de
     * comenzi și al exportului). Metodele sunt constante din cod, nu vin de la utilizator.
     */
    public static function stareAfisataSql(): string
    {
        $metode = "'" . implode("', '", self::FARA_PLATA_ONLINE) . "'";
        return "CASE WHEN LOWER(payment_status) = 'failed' AND LOWER(payment_method) IN ({$metode})"
            . " THEN 'unpaid' ELSE LOWER(payment_status) END";
    }

    /**
     * Lista de mai sus, gata de pus într-un `IN (...)` SQL. Valorile sunt
     * constante din cod (doar litere mici și liniuță jos), nu vin de la utilizator.
     */
    public static function cardSql(): string
    {
        $bucati = [];
        foreach (self::CARD as $metoda) {
            if (preg_match('/^[a-z_]+$/', $metoda) === 1) {
                $bucati[] = "'" . $metoda . "'";
            }
        }
        return implode(', ', $bucati);
    }
}

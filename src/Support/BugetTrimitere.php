<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * Bugetul de trimiteri al unei treceri a cronului newsletterului (scripts/newsletter-campaigns.php): câte emailuri de
 * newsletter pot pleca, cel mult, într-o rulare, și până când. Automatizările (App\Support\Automatizari\Motor) trimit
 * întâi, fiindcă țin de un moment (bun venit, după comandă, coșul abandonat); ce au folosit se scade, iar campaniile primesc
 * doar ce a rămas (ca limită pe campanie). Așa trecerea nu trece peste limita pe care furnizorul de email o are deja pentru
 * campanii.
 *
 * Peste el, limita zilnică a SMTP-ului (App\Support\LimitaSmtp): `rezerva` ia un loc din bugetul trecerii și locurile din
 * ziua de azi, deodată; când ziua s-a terminat, bugetul rămâne „epuizat” pentru emailurile în masă din tot restul trecerii,
 * iar ce n-a plecat așteaptă ziua de mâine. Un anunț către administrator („Anunță-mă”) ține doar de bugetul trecerii
 * (`trecereTerminata`), nu și de ziua plină.
 */
final class BugetTrimitere
{
    private int $folosite = 0;
    private bool $limitaZilnicaAtinsa = false;
    /** Ziua ultimei rezervări în limita zilnică ('' = limita nu se aplica), pentru `elibereaza`. */
    private string $ziRezervare = '';
    private int $rezervateZilnic = 0;

    /** @param int $total câte trimiteri, cel mult; @param int|null $termen ora (time()) după care nu mai pleacă nimic */
    public function __construct(private int $total, private ?int $termen = null)
    {
        $this->total = max(0, $total);
    }

    public function consuma(int $cate = 1): void
    {
        $this->folosite += max(0, $cate);
    }

    public function ramase(): int
    {
        return max(0, $this->total - $this->folosite);
    }

    public function folosite(): int
    {
        return $this->folosite;
    }

    public function total(): int
    {
        return $this->total;
    }

    public function timpExpirat(): bool
    {
        return $this->termen !== null && time() >= $this->termen;
    }

    /** Bugetul sau timpul trecerii s-au terminat: nu mai pleacă nimic, nici un anunț către administrator. */
    public function trecereTerminata(): bool
    {
        return $this->ramase() <= 0 || $this->timpExpirat();
    }

    /** Nu mai poate pleca niciun email în masă în trecerea asta (bugetul folosit, timpul terminat sau limita zilnică atinsă). */
    public function epuizat(): bool
    {
        return $this->trecereTerminata() || $this->limitaZilnicaAtinsa;
    }

    /** O rezervare a trecerii a găsit ziua plină (LimitaSmtp): ce a rămas pleacă mâine. */
    public function limitaZilnicaAtinsa(): bool
    {
        return $this->limitaZilnicaAtinsa;
    }

    /**
     * Locul unei trimiteri în masă (emailul unui pas al unei automatizări): o unitate din bugetul trecerii (ca `consuma`) și
     * `$emailuri` locuri în limita zilnică a SMTP-ului. False = nu pleacă acum (bugetul, timpul sau ziua s-au terminat); nimic
     * consumat. După true, emailul pleacă cu LimitaSmtp::REZERVAT în $historyMeta, iar unul care nu mai pleacă își dă locul
     * înapoi cu `elibereaza`.
     */
    public function rezerva(PDO $db, array $setari, int $emailuri = 1): bool
    {
        if ($this->epuizat()) {
            return false;
        }
        $zi = LimitaSmtp::rezerva($db, $setari, max(1, $emailuri));
        if ($zi === false) {
            $this->limitaZilnicaAtinsa = true;
            return false;
        }
        $this->ziRezervare = $zi;
        $this->rezervateZilnic = max(1, $emailuri);
        $this->consuma();
        return true;
    }

    /** Ultima rezervare n-a mai fost folosită (de exemplu emailul plecase deja): bugetul și locurile zilei, înapoi. */
    public function elibereaza(PDO $db): void
    {
        $this->folosite = max(0, $this->folosite - 1);
        LimitaSmtp::elibereaza($db, $this->ziRezervare, $this->rezervateZilnic);
        $this->ziRezervare = '';
        $this->rezervateZilnic = 0;
    }
}

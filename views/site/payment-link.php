<?php
/**
 * Pagina de plată a diferenței rămase pe o comandă, sau a întregii comenzi (linkul de plată întreagă trimis din admin
 * după o plată cu cardul eșuată: $integrala, cu textele „Finalizează plata comenzii”).
 *
 * @var bool $integrala
 * @var array<string, mixed> $link
 * @var array<string, mixed> $order
 * @var bool $esteplatit
 * @var string $procesator euplatesc | btipay | stripe
 * @var bool $inCurs plata BT e autorizată, încasarea încă nu s-a confirmat
 * @var string $urlReverificare adresa care reverifică plata la bancă (doar browserul care a plătit)
 */
$suma = round((float) ($link['amount'] ?? 0), 2);
$numarComanda = (string) ($order['order_number'] ?? '');
$token = (string) ($link['token'] ?? '');
$platitAcum = $esteplatit || isset($_GET['platit']);
$esuat = isset($_GET['esuat']);
$procesatorBt = ($procesator ?? 'euplatesc') === 'btipay';
$procesatorStripe = ($procesator ?? 'euplatesc') === 'stripe';
$inCurs = (bool) ($inCurs ?? false) && !$platitAcum;
$urlReverificare = (string) ($urlReverificare ?? '');
// Procesatorul linkului nu mai e pe site: linkul se vede, dar nu mai pornește o plată.
$procesorOprit = (bool) ($procesorOprit ?? false) && !$platitAcum && !$inCurs;
// Culoarea butoanelor: a temei site-ului (tema.json → culoare_principala), implicit #2f8d5b.
$culoareButon = \App\Support\Tema::culoarePrincipala();
$integrala = (bool) ($integrala ?? false);
$titluPlata = $integrala ? 'Finalizează plata comenzii' : 'Diferență de plată';
?>
<?php /* Cadrul centrează caseta: temele care pun `.panel { margin: 0 !important }` (bioscem) anulau marginile automate,
   iar caseta stătea la stânga paginii. */ ?>
<div class="plata-link-cadru" style="display:flex;justify-content:center;width:100%;box-sizing:border-box;padding:32px 16px;">
<section class="panel" style="width:100%;max-width:560px;margin-left:auto;margin-right:auto;padding:32px 26px;text-align:center;box-sizing:border-box;">
    <?php if ($platitAcum): ?>
        <p style="margin:0 0 10px;font-size:52px;line-height:1;">✅</p>
        <h1 style="margin:0 0 12px;font-size:24px;color:#0f172a;">Plata a fost efectuată</h1>
        <p style="margin:0 auto;max-width:420px;color:#475569;font-size:15px;line-height:1.6;">
            Mulțumim! <?= $integrala ? 'Plata' : 'Diferența' ?> pentru comanda <strong><?= htmlspecialchars($numarComanda, ENT_QUOTES) ?></strong>
            a fost achitată. Îți pregătim comanda pentru livrare.
        </p>
        <p style="margin:24px 0 0;">
            <a href="<?= htmlspecialchars(\App\Support\Catalog::urlSite(), ENT_QUOTES) ?>" style="display:inline-block;padding:12px 22px;border-radius:10px;background:<?= $culoareButon ?>;color:#fff;text-decoration:none;font-weight:700;">Continuă cumpărăturile</a>
        </p>
    <?php elseif ($inCurs): ?>
        <h1 style="margin:0 0 12px;font-size:24px;color:#0f172a;">Verificăm plata</h1>
        <p style="margin:0 auto;max-width:440px;color:#475569;font-size:15px;line-height:1.6;">
            Plata <?= $integrala ? '' : 'diferenței ' ?>pentru comanda <strong><?= htmlspecialchars($numarComanda, ENT_QUOTES) ?></strong>
            a fost trimisă la bancă și se confirmă în câteva momente. Nu e nevoie să plătești din nou.
        </p>
        <?php if ($urlReverificare !== ''): ?>
            <p style="margin:22px 0 0;">
                <a href="<?= htmlspecialchars($urlReverificare, ENT_QUOTES) ?>" data-reverificare
                   style="display:inline-block;padding:12px 22px;border-radius:10px;background:<?= $culoareButon ?>;color:#fff;text-decoration:none;font-weight:700;">Verifică din nou</a>
            </p>
            <script>setTimeout(function () { var a = document.querySelector('[data-reverificare]'); if (a) { window.location.href = a.href; } }, 30000);</script>
        <?php endif; ?>
    <?php elseif ($procesorOprit): ?>
        <h1 style="margin:0 0 10px;font-size:24px;color:#0f172a;"><?= $titluPlata ?></h1>
        <p style="margin:0 auto;max-width:440px;color:#475569;font-size:15px;line-height:1.6;">
            Pentru comanda <strong><?= htmlspecialchars($numarComanda, ENT_QUOTES) ?></strong> <?= $integrala ? 'e' : 'a rămas' ?> de achitat
            <strong><?= number_format($suma, 2, ',', '.') ?> lei</strong>. Plata online a acestui link nu mai este
            disponibilă; te rugăm să ne contactezi pentru altă modalitate de plată.
        </p>
    <?php else: ?>
        <h1 style="margin:0 0 10px;font-size:24px;color:#0f172a;"><?= $titluPlata ?></h1>
        <p style="margin:0 auto 18px;max-width:440px;color:#475569;font-size:15px;line-height:1.6;">
<?php if ($integrala): ?>
            Plata cu cardul pentru comanda <strong><?= htmlspecialchars($numarComanda, ENT_QUOTES) ?></strong> nu a fost
            finalizată. Comanda te așteaptă: o poți plăti acum, cu suma de mai jos.
<?php else: ?>
            Pentru comanda <strong><?= htmlspecialchars($numarComanda, ENT_QUOTES) ?></strong> a rămas
            de achitat suma de mai jos, în urma produselor adăugate la cererea ta.
<?php endif; ?>
        </p>

        <?php if ($esuat): ?>
            <p style="margin:0 auto 18px;max-width:440px;padding:11px 14px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;color:#b91c1c;font-size:14px;line-height:1.5;">
                Plata anterioară nu a fost finalizată. Poți încerca din nou.
            </p>
        <?php endif; ?>

        <p style="margin:0 0 22px;font-size:40px;font-weight:700;color:#0f172a;line-height:1.1;">
            <?= number_format($suma, 2, ',', '.') ?> lei
        </p>

        <form method="post" action="/plata/<?= rawurlencode($token) ?>">
            <button type="submit"
                    style="display:inline-block;min-width:240px;padding:14px 26px;border:none;border-radius:12px;background:<?= $culoareButon ?>;color:#fff;font-size:16px;font-weight:700;cursor:pointer;">
                Plătește cu cardul
            </button>
        </form>

        <p style="margin:18px 0 0;color:#94a3b8;font-size:13px;line-height:1.5;">
            <?= $procesatorBt ? 'Plata se face securizat, pe pagina Băncii Transilvania.' : ($procesatorStripe ? 'Plata se face securizat, pe pagina procesatorului Stripe.' : 'Plata se face securizat, pe pagina procesatorului EuPlătesc.') ?><br>
            Datele cardului nu ajung pe site-ul nostru.
        </p>
    <?php endif; ?>
</section>
</div>

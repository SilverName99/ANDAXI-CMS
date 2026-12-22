<?php
/**
 * Pagina publică a linkului de plată pentru o factură din ERP (LinkPlataFacturaController; docs/PLUGINURI.md, „Link de plată
 * pentru o factură din ERP”). Arată doar numărul facturii, suma și firma: fără numele, emailul sau telefonul clientului.
 *
 * @var array<string, mixed>|null $link
 * @var string $mesaj de ce nu se poate plăti (gol = se poate)
 * @var bool $inCurs plata BT e autorizată, încasarea încă nu s-a confirmat
 * @var string $urlReverificare adresa care reverifică plata la bancă (doar browserul care a plătit)
 * @var string $procesator btipay | euplatesc | stripe
 * @var bool $procesorOprit procesatorul nu mai e pe site
 * @var string $firma numele site-ului (Brand::numeSite)
 */
$e = static fn (string $t): string => htmlspecialchars($t, ENT_QUOTES);
$culoareButon = \App\Support\Tema::culoarePrincipala();
$link = is_array($link ?? null) ? $link : null;
$mesaj = (string) ($mesaj ?? '');
$status = $link !== null ? (string) ($link['status'] ?? '') : '';
$platit = $status === \App\Support\LinkPlataFactura::STATUS_PLATIT;
$intors = $link !== null && isset($_GET['platit']) && !$platit;
$inCurs = (bool) ($inCurs ?? false) && !$platit;
$suma = $link !== null ? round((float) ($link['suma'] ?? 0), 2) : 0.0;
$numar = $link !== null ? (string) ($link['factura_numar'] ?? '') : '';
$firma = (string) ($firma ?? '');
$procesator = (string) ($procesator ?? '');
?>
<?php /* Cadrul centrează caseta: temele care pun `.panel { margin: 0 !important }` (bioscem) anulau marginile automate,
   iar caseta stătea la stânga paginii. */ ?>
<div class="plata-link-cadru" style="display:flex;justify-content:center;width:100%;box-sizing:border-box;padding:32px 16px;">
<section class="panel" style="width:100%;max-width:560px;margin-left:auto;margin-right:auto;padding:32px 26px;text-align:center;box-sizing:border-box;">
    <?php if ($link === null): ?>
        <h1 style="margin:0 0 12px;font-size:24px;color:#0f172a;">Link de plată</h1>
        <p style="margin:0 auto;max-width:420px;color:#475569;font-size:15px;line-height:1.6;"><?= $e($mesaj) ?></p>
    <?php elseif ($platit): ?>
        <p style="margin:0 0 10px;font-size:52px;line-height:1;">✅</p>
        <h1 style="margin:0 0 12px;font-size:24px;color:#0f172a;">Plata a fost efectuată</h1>
        <p style="margin:0 auto;max-width:420px;color:#475569;font-size:15px;line-height:1.6;">
            Mulțumim! Factura <strong><?= $e($numar) ?></strong> a fost plătită cu cardul.
        </p>
    <?php elseif ($inCurs || $intors): ?>
        <h1 style="margin:0 0 12px;font-size:24px;color:#0f172a;">Verificăm plata</h1>
        <p style="margin:0 auto;max-width:440px;color:#475569;font-size:15px;line-height:1.6;">
            Plata pentru factura <strong><?= $e($numar) ?></strong> a fost trimisă și se confirmă în câteva momente.
            Nu e nevoie să plătești din nou.
        </p>
        <?php if ((string) ($urlReverificare ?? '') !== ''): ?>
            <p style="margin:22px 0 0;">
                <a href="<?= $e((string) $urlReverificare) ?>" data-reverificare
                   style="display:inline-block;padding:12px 22px;border-radius:10px;background:<?= $culoareButon ?>;color:#fff;text-decoration:none;font-weight:700;">Verifică din nou</a>
            </p>
            <script>setTimeout(function () { var a = document.querySelector('[data-reverificare]'); if (a) { window.location.href = a.href; } }, 30000);</script>
        <?php endif; ?>
    <?php elseif ($mesaj !== ''): ?>
        <h1 style="margin:0 0 12px;font-size:24px;color:#0f172a;">Plata facturii <?= $e($numar) ?></h1>
        <p style="margin:0 auto;max-width:420px;color:#475569;font-size:15px;line-height:1.6;"><?= $e($mesaj) ?></p>
    <?php elseif ((bool) ($procesorOprit ?? false)): ?>
        <h1 style="margin:0 0 10px;font-size:24px;color:#0f172a;">Plata facturii <?= $e($numar) ?></h1>
        <p style="margin:0 auto;max-width:440px;color:#475569;font-size:15px;line-height:1.6;">
            Plata online nu este disponibilă acum. Te rugăm să ne contactezi pentru altă modalitate de plată.
        </p>
    <?php else: ?>
        <h1 style="margin:0 0 10px;font-size:24px;color:#0f172a;">Plata facturii <?= $e($numar) ?></h1>
        <p style="margin:0 auto 18px;max-width:440px;color:#475569;font-size:15px;line-height:1.6;">
            Poți plăti cu cardul factura <strong><?= $e($numar) ?></strong><?= $firma !== '' ? ' de la ' . $e($firma) : '' ?>.
        </p>
        <?php if (isset($_GET['esuat'])): ?>
            <p style="margin:0 auto 18px;max-width:440px;padding:11px 14px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;color:#b91c1c;font-size:14px;line-height:1.5;">
                Plata anterioară nu a fost finalizată. Poți încerca din nou.
            </p>
        <?php endif; ?>
        <p style="margin:0 0 22px;font-size:40px;font-weight:700;color:#0f172a;line-height:1.1;"><?= number_format($suma, 2, ',', '.') ?> lei</p>
        <form method="post" action="/plata/factura/<?= rawurlencode((string) ($link['token'] ?? '')) ?>">
            <button type="submit"
                    style="display:inline-block;min-width:240px;padding:14px 26px;border:none;border-radius:12px;background:<?= $culoareButon ?>;color:#fff;font-size:16px;font-weight:700;cursor:pointer;">
                Plătește cu cardul
            </button>
        </form>
        <p style="margin:18px 0 0;color:#94a3b8;font-size:13px;line-height:1.5;">
            <?= $procesator === 'btipay' ? 'Plata se face securizat, pe pagina Băncii Transilvania.' : ($procesator === 'stripe' ? 'Plata se face securizat, pe pagina procesatorului Stripe.' : 'Plata se face securizat, pe pagina procesatorului EuPlătesc.') ?><br>
            Datele cardului nu ajung pe site-ul nostru.
        </p>
    <?php endif; ?>
</section>
</div>

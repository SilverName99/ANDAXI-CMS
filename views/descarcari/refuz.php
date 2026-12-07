<?php
/**
 * Pagina unui link de descărcare care nu merge (pluginul `descarcari`; DescarcariController): un link greșit (404) sau unul bun fără
 * acces acum (comanda neplătită, limita atinsă, expirat, contul cerut). O pagină scurtă, de sine stătătoare (fără layout-ul site-ului,
 * ca pagina de eroare a WooCommerce), fără scripturi.
 *
 * @var string $mesaj
 * @var string $intra adresa contului, când descărcarea cere intrarea în cont; altfel gol
 */
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="ro">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Descărcarea nu se poate face</title>
<style>
body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;background:#f6f7f9;color:#1f2937}
main{max-width:520px;margin:12vh auto 0;padding:32px 28px;background:#fff;border:1px solid #e5e7eb;border-radius:12px}
h1{margin:0 0 12px;font-size:22px}
p{margin:0 0 20px;font-size:16px;line-height:1.55}
a{display:inline-block;margin-right:14px;color:#1f2937;font-weight:600}
</style>
</head>
<body>
<main>
<h1>Descărcarea nu se poate face</h1>
<p><?= $e((string) $mesaj) ?></p>
<?php if ((string) ($intra ?? '') !== ''): ?><a href="<?= $e((string) $intra) ?>">Intră în cont</a><?php endif; ?>
<a href="/">Prima pagină</a>
</main>
</body>
</html>

<?php
/**
 * Contul fără logare (pista L), în forma intrării în cont a CMS-ului (taburile „Intră în cont” / „Cont nou”, cardul cu formularul):
 * logarea (cu emailul sau cu numele de utilizator de pe site-ul vechi), contul nou, „Ai uitat parola?”, parola nouă din link și
 * ieșirea confirmată (un link de ieșire fără jeton, ca la WooCommerce).
 *
 * @var string $vedere logare | inregistrare | parola_uitata | parola_trimisa | parola_noua | link_invalid | iesire
 * @var list<array{0: string, 1: string}> $mesaje
 * @var array<string, mixed> $o paginaCont, jeton, login, redirect, inregistrare (prenume, nume, email, telefon), cheie, id
 */
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cont = rtrim((string) $o['paginaCont'], '/') . '/';
$r = (array) ($o['inregistrare'] ?? []);
$titluri = ['logare' => 'Contul meu', 'inregistrare' => 'Contul meu', 'parola_uitata' => 'Ai uitat parola?', 'parola_trimisa' => 'Verifică-ți emailul',
    'parola_noua' => 'Alege o parolă nouă', 'link_invalid' => 'Linkul nu mai e valabil', 'iesire' => 'Ieși din cont?'];
?>
<div class="ax-wc__container">
    <div class="ax-wc__intrare">
        <h1 class="ax-wc__titlu" style="text-align:center;"><?= $e($titluri[$vedere] ?? 'Contul meu') ?></h1>
<?php if ($mesaje !== []): ?>
        <div class="ax-wc__mesaje" role="alert">
<?php foreach ($mesaje as [$fel, $text]): ?>
            <p class="ax-wc__mesaj ax-wc__mesaj--<?= $e($fel) ?>"><?= $e($text) ?></p>
<?php endforeach; ?>
        </div>
<?php endif; ?>
<?php if ($vedere === 'logare' || $vedere === 'inregistrare'): ?>
        <nav class="ax-wc__taburi">
            <a href="<?= $e($cont) ?><?= $o['redirect'] !== '' ? '?redirect=' . $e($o['redirect']) : '' ?>"<?= $vedere === 'logare' ? ' class="ax-wc__activ" aria-current="page"' : '' ?>>Intră în cont</a>
            <a href="<?= $e($cont) ?>?inregistrare<?= $o['redirect'] !== '' ? '&amp;redirect=' . $e($o['redirect']) : '' ?>"<?= $vedere === 'inregistrare' ? ' class="ax-wc__activ" aria-current="page"' : '' ?>>Cont nou</a>
        </nav>
<?php endif; ?>
        <div class="ax-wc__card">
<?php if ($vedere === 'logare'): ?>
            <form method="post" action="<?= $e($cont) ?>">
                <input type="hidden" name="actiune" value="logare">
                <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                <input type="hidden" name="redirect" value="<?= $e($o['redirect']) ?>">
                <div class="ax-wc__grila" style="grid-template-columns:1fr;">
                    <div class="ax-wc__camp"><label for="username">Email sau nume de utilizator</label>
                        <input type="text" id="username" name="username" value="<?= $e((string) $o['login']) ?>" autocomplete="username" required></div>
                    <div class="ax-wc__camp"><label for="password">Parolă</label>
                        <input type="password" id="password" name="password" autocomplete="current-password" required></div>
                </div>
                <button class="ax-wc__buton ax-wc__buton--lat" type="submit" style="margin-top:18px;">Intră în cont</button>
            </form>
            <p class="ax-wc__nota"><a href="<?= $e($cont) ?>lost-password/">Ai uitat parola?</a></p>
<?php elseif ($vedere === 'inregistrare'): ?>
            <form method="post" action="<?= $e($cont) ?>">
                <input type="hidden" name="actiune" value="inregistrare">
                <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                <input type="hidden" name="redirect" value="<?= $e($o['redirect']) ?>">
                <div class="ax-wc__capcana" aria-hidden="true"><label for="ax-wc-site">Site</label><input type="text" id="ax-wc-site" name="site_web" value="" tabindex="-1" autocomplete="off"></div>
                <div class="ax-wc__grila">
                    <div class="ax-wc__camp"><label for="reg_prenume">Prenume</label><input type="text" id="reg_prenume" name="first_name" value="<?= $e((string) ($r['prenume'] ?? '')) ?>" autocomplete="given-name" required></div>
                    <div class="ax-wc__camp"><label for="reg_nume">Nume</label><input type="text" id="reg_nume" name="last_name" value="<?= $e((string) ($r['nume'] ?? '')) ?>" autocomplete="family-name" required></div>
                    <div class="ax-wc__camp ax-wc__camp--lat"><label for="reg_email">Adresă de email</label><input type="email" id="reg_email" name="email" value="<?= $e((string) ($r['email'] ?? '')) ?>" autocomplete="email" required></div>
                    <div class="ax-wc__camp ax-wc__camp--lat"><label for="reg_telefon">Telefon <span class="ax-wc__optional">(opțional)</span></label><input type="tel" id="reg_telefon" name="phone" value="<?= $e((string) ($r['telefon'] ?? '')) ?>" autocomplete="tel"></div>
                    <div class="ax-wc__camp"><label for="reg_parola">Parolă</label><input type="password" id="reg_parola" name="password" minlength="8" autocomplete="new-password" required></div>
                    <div class="ax-wc__camp"><label for="reg_parola2">Confirmă parola</label><input type="password" id="reg_parola2" name="password_confirm" minlength="8" autocomplete="new-password" required></div>
                </div>
                <p class="ax-wc__nota" style="text-align:left;">Parola are cel puțin 8 caractere.</p>
                <button class="ax-wc__buton ax-wc__buton--lat" type="submit" style="margin-top:12px;">Creează contul</button>
            </form>
<?php elseif ($vedere === 'parola_uitata'): ?>
            <p>Scrie adresa de email sau numele de utilizator al contului. Îți trimitem pe email un link ca să-ți alegi o parolă nouă.</p>
            <form method="post" action="<?= $e($cont) ?>lost-password/">
                <input type="hidden" name="actiune" value="parola_uitata">
                <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                <div class="ax-wc__camp"><label for="user_login">Email sau nume de utilizator</label>
                    <input type="text" id="user_login" name="user_login" autocomplete="username" required></div>
                <button class="ax-wc__buton ax-wc__buton--lat" type="submit" style="margin-top:18px;">Trimite linkul</button>
            </form>
            <p class="ax-wc__nota"><a href="<?= $e($cont) ?>">Înapoi la intrarea în cont</a></p>
<?php elseif ($vedere === 'parola_trimisa'): ?>
            <p>Dacă adresa sau numele de utilizator are un cont la noi, ți-am trimis pe email un link ca să-ți alegi o parolă nouă. Linkul e valabil o zi.</p>
            <p class="ax-wc__nota" style="text-align:left;">Nu găsești emailul? Uită-te și în dosarul Spam sau Promoții.</p>
            <p style="margin-top:14px;"><a class="ax-wc__buton ax-wc__buton--secundar" href="<?= $e($cont) ?>">Înapoi la intrarea în cont</a></p>
<?php elseif ($vedere === 'parola_noua'): ?>
            <form method="post" action="<?= $e($cont) ?>lost-password/">
                <input type="hidden" name="actiune" value="parola_noua">
                <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                <input type="hidden" name="key" value="<?= $e((string) $o['cheie']) ?>">
                <input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
                <div class="ax-wc__grila" style="grid-template-columns:1fr;">
                    <div class="ax-wc__camp"><label for="password_1">Parola nouă</label><input type="password" id="password_1" name="password_1" minlength="8" autocomplete="new-password" required></div>
                    <div class="ax-wc__camp"><label for="password_2">Repetă parola</label><input type="password" id="password_2" name="password_2" minlength="8" autocomplete="new-password" required></div>
                </div>
                <button class="ax-wc__buton ax-wc__buton--lat" type="submit" style="margin-top:18px;">Salvează parola</button>
            </form>
<?php elseif ($vedere === 'link_invalid'): ?>
            <p>Linkul a expirat sau a fost deja folosit. Cere unul nou: îl primești pe email în câteva momente.</p>
            <p style="margin-top:14px;"><a class="ax-wc__buton" href="<?= $e($cont) ?>lost-password/">Cere un link nou</a></p>
<?php elseif ($vedere === 'iesire'): ?>
            <p>Sigur vrei să ieși din cont?</p>
            <form method="post" action="<?= $e($cont) ?>" style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap;">
                <input type="hidden" name="actiune" value="iesire">
                <input type="hidden" name="_jeton" value="<?= $e($o['jeton']) ?>">
                <button class="ax-wc__buton" type="submit">Da, ies din cont</button>
                <a class="ax-wc__buton ax-wc__buton--secundar" href="<?= $e($cont) ?>">Rămân</a>
            </form>
<?php endif; ?>
        </div>
    </div>
</div>

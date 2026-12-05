/* Popup de abonare la newsletter.
   Stă în fișier, nu în antetul editabil din admin: firewall-ul gazdei
   (mod_security) respinge cu "Forbidden" formularele care conțin cod. */
(function () {
  var ZILE_PANA_LA_URMATOAREA_AFISARE = 1;     // „o dată pe zi"
  var ZILE_DUPA_ABONARE = 365;                 // dacă s-a abonat, nu-l mai deranjăm
  var SECUNDE_PANA_LA_AFISARE = 5;

  var CHEIE = 'bv_optin_pana_la';
  var popup = document.getElementById('bv-optin');
  var form = document.getElementById('bv-optin-form');
  var mesaj = document.getElementById('bv-optin-msg');
  if (!popup || !form) { return; }

  // Mesajul serverului se citește de cititoarele de ecran când apare (regiunea
  // trebuie să existe dinainte; antetul din admin poate să n-o aibă marcată).
  if (mesaj) {
    if (!mesaj.hasAttribute('aria-live')) { mesaj.setAttribute('aria-live', 'polite'); }
    if (!mesaj.hasAttribute('role')) { mesaj.setAttribute('role', 'status'); }
  }

  var abonat = false;   // după „Mă abonez" reușit: popup-ul rămâne deschis cu mesajul, până îl închide omul

  function acum() { return new Date().getTime(); }

  function amaneaza(zile) {
    try { localStorage.setItem(CHEIE, String(acum() + zile * 86400000)); } catch (e) {}
  }

  function eDeAfisat() {
    try {
      var pana = parseInt(localStorage.getItem(CHEIE) || '0', 10);
      return !pana || acum() > pana;
    } catch (e) {
      return true;   // fără localStorage (mod incognito), popup-ul apare oricum
    }
  }

  function deschide() {
    popup.hidden = false;
    document.body.classList.add('bv-optin-open');
    var camp = document.getElementById('bv-optin-email');
    if (camp) { setTimeout(function () { camp.focus(); }, 120); }
  }

  function inchide(zile) {
    popup.hidden = true;
    document.body.classList.remove('bv-optin-open');
    // După abonare, orice închidere păstrează amânarea lungă (nu o scurtează la o zi).
    amaneaza(abonat ? ZILE_DUPA_ABONARE : (typeof zile === 'number' ? zile : ZILE_PANA_LA_URMATOAREA_AFISARE));
  }

  // Până la abonare se închide DOAR de pe „×" sau „Nu acum".
  Array.prototype.forEach.call(
    popup.querySelectorAll('[data-bv-optin-close]'),
    function (btn) { btn.addEventListener('click', function () { inchide(); }); }
  );

  // Clic în afara cadranului: până la abonare nu închide nimic, doar clatină scurt
  // fereastra, ca să se vadă că butoanele sunt singura ieșire. După abonare închide.
  var fundal = popup.querySelector('.bv-optin__backdrop');
  if (fundal) {
    fundal.addEventListener('click', function () {
      if (abonat) { inchide(); return; }
      popup.classList.add('bv-optin--nudge');
      setTimeout(function () { popup.classList.remove('bv-optin--nudge'); }, 320);
    });
  }

  // Esc închide doar după abonare (înainte, ca până acum: doar butoanele).
  document.addEventListener('keydown', function (ev) {
    if (abonat && !popup.hidden && (ev.key === 'Escape' || ev.key === 'Esc')) { inchide(); }
  });

  // După abonare: formularul și „Nu acum" pleacă, mesajul rămâne (în chenar verde)
  // cu butonul „Închide" sub el, care primește focusul. Nicio închidere automată.
  function arataSucces() {
    abonat = true;
    form.hidden = true;
    popup.classList.add('bv-optin--ok');
    Array.prototype.forEach.call(popup.querySelectorAll('.bv-optin__later'), function (el) { el.hidden = true; });
    if (mesaj && form.contains(mesaj)) { form.parentNode.insertBefore(mesaj, form.nextSibling); }
    var gata = popup.querySelector('.bv-optin__done');
    if (!gata) {
      gata = document.createElement('button');
      gata.type = 'button';
      gata.className = 'bv-optin__done';
      gata.textContent = 'Închide';
      gata.addEventListener('click', function () { inchide(); });
      var dupa = mesaj && mesaj.parentNode ? mesaj : form;
      dupa.parentNode.insertBefore(gata, dupa.nextSibling);
    }
    if (mesaj) {
      if (!mesaj.id) { mesaj.id = 'bv-optin-msg'; }
      gata.setAttribute('aria-describedby', mesaj.id);
    }
    gata.hidden = false;
    setTimeout(function () { gata.focus(); }, 30);
  }

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var buton = form.querySelector('.bv-optin__submit');
    if (buton) { buton.disabled = true; buton.textContent = 'Se trimite...'; }

    fetch(form.getAttribute('action'), {
      method: 'POST',
      headers: { 'Accept': 'application/json' },
      body: new FormData(form)
    })
      .then(function (r) { return r.json().catch(function () { return { ok: r.ok }; }); })
      .then(function (data) {
        if (mesaj) {
          mesaj.hidden = false;
          mesaj.className = 'bv-optin__msg ' + (data && data.ok ? 'is-ok' : 'is-err');
          mesaj.textContent = (data && data.message) || (data && data.ok
            ? 'Te-ai abonat cu succes.'
            : 'Nu am putut înregistra abonarea. Încearcă din nou.');
        }
        if (data && data.ok) {
          amaneaza(ZILE_DUPA_ABONARE);
          arataSucces();
        } else if (buton) {
          buton.disabled = false;
          buton.textContent = 'Mă abonez';
        }
      })
      .catch(function () {
        if (mesaj) {
          mesaj.hidden = false;
          mesaj.className = 'bv-optin__msg is-err';
          mesaj.textContent = 'Conexiune întreruptă. Încearcă din nou.';
        }
        if (buton) { buton.disabled = false; buton.textContent = 'Mă abonez'; }
      });
  });

  if (eDeAfisat()) {
    setTimeout(deschide, SECUNDE_PANA_LA_AFISARE * 1000);
  }
})();

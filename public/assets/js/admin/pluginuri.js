/*
 * Pagina „Pluginuri” (views/admin/pluginuri.php). „Vezi detalii” e un link spre /admin/pluginuri/<cheie> (merge și fără
 * JavaScript); cu JavaScript, panou.js îl deschide în sertarul „plugin-detaliu” (data-adm-panou, data-adm-panou-sursa).
 * Aici: Ctrl/Cmd/Shift/clic pe rotiță deschid tot pagina (într-un tab nou, ca la orice link), iar /admin/pluginuri?plugin=<cheie>
 * deschide sertarul pluginului la încărcare.
 */
(function () {
  'use strict';

  document.addEventListener('click', function (e) {
    var link = e.target.closest && e.target.closest('.adm-plugin a[data-adm-panou]');
    if (link && (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button !== 0)) {
      // Înaintea lui panou.js (faza de captură): linkul se deschide normal.
      e.stopImmediatePropagation();
    }
  }, true);

  document.addEventListener('DOMContentLoaded', function () {
    var cheie = new URLSearchParams(window.location.search).get('plugin') || '';
    if (!/^[a-z0-9_]{1,40}$/.test(cheie)) return;
    var link = document.querySelector('.adm-plugin[data-plugin="' + cheie + '"] a[data-adm-panou]');
    var sertar = document.getElementById('plugin-detaliu');
    if (link && sertar && window.admPanou) window.admPanou.deschide(sertar, link);
  });
})();

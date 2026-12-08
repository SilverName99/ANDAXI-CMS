// Scriptul paginii de interacțiuni a fixture-ului (scenariile meniu-mobil, calendar, cos-plutitor; pista N): totul în pagină, fără
// nicio cerere (coșul e doar în DOM).
(function () {
    'use strict';
    var buton = document.querySelector('.buton-meniu');
    var meniu = document.querySelector('.meniu-mobil');
    if (buton && meniu) { buton.addEventListener('click', function () { meniu.classList.toggle('deschis'); }); }
    var zi = document.querySelector('.zi.cu-eveniment');
    var popup = document.querySelector('.calendar-popup');
    if (zi && popup) { zi.addEventListener('click', function () { popup.hidden = false; }); }
    var adauga = document.querySelector('.adauga-in-cos');
    var cos = document.querySelector('.cos-plutitor');
    var numar = document.querySelector('.cos-icon .numar');
    /*PLANTAT-COS*/
    if (adauga && cos) {
        adauga.addEventListener('click', function () {
            var li = document.createElement('li');
            li.className = 'linie';
            li.textContent = 'Atelier de probă × 1 — 250,00 lei';
            cos.querySelector('.linii').appendChild(li);
            cos.querySelector('.total').textContent = 'Total: 250,00 lei';
            numar.textContent = '1';
        });
    }
    var icon = document.querySelector('.cos-icon');
    if (icon && cos) { icon.addEventListener('click', function () { cos.hidden = false; }); }
}());

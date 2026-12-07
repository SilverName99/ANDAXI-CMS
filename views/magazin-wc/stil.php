<?php
/**
 * Stilul paginilor clientului ale magazinului WooCommerce mutat (pista L; docs/MAGAZIN-WC.md, „L. Checkout-ul și contul”): forma
 * paginilor CMS-ului (checkout-ul v3, contul v2, pagina de mulțumire), în culoarea principală a temei site-ului
 * (`tema.json` → `culoare_principala`) și cu fontul site-ului (moștenit). Totul sub `.ax-wc`, ca stilurile temei capturate să nu
 * ajungă în pagini și invers (câmpurile, butoanele și titlurile au reguli proprii, mai specifice decât ale temei).
 *
 * @var array{accent: string, inchis: string, deschis: string, umbra: string} $culori
 */
$c = static fn (string $k): string => htmlspecialchars((string) ($culori[$k] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<style>
.ax-wc{--ax-accent:<?= $c('accent') ?>;--ax-accent-inchis:<?= $c('inchis') ?>;--ax-accent-deschis:<?= $c('deschis') ?>;--ax-accent-umbra:<?= $c('umbra') ?>;--ax-text:#1f2937;--ax-muted:#64748b;--ax-linie:#e5e7eb;--ax-fundal:#f9fafb;--ax-rosu:#c62828;--ax-verde:#15803d;color:var(--ax-text);font-family:inherit;line-height:1.5;padding:40px 0 64px;}
.ax-wc *{box-sizing:border-box;}
.ax-wc__container{width:90%;max-width:1160px;margin:0 auto;}
.ax-wc__container--ingust{max-width:640px;}
.ax-wc h1.ax-wc__titlu{margin:0 0 18px;padding:0;font-size:30px;line-height:1.2;font-weight:700;color:var(--ax-text);}
.ax-wc :where(h2,h3){padding:0;color:var(--ax-text);font-weight:700;}
.ax-wc :where(h2){margin:0 0 12px;font-size:22px;line-height:1.25;}
.ax-wc :where(h3){margin:0 0 10px;font-size:18px;line-height:1.3;}
.ax-wc :where(p){padding:0;margin:0 0 10px;}
.ax-wc :where(a){color:var(--ax-accent-inchis);}
.ax-wc__card{background:#fff;border:1px solid var(--ax-linie);border-radius:18px;box-shadow:0 12px 30px rgba(15,23,42,.06);padding:22px;}
.ax-wc__card + .ax-wc__card{margin-top:16px;}
.ax-wc__mesaje{display:grid;gap:8px;margin:0 0 16px;}
.ax-wc__mesaj{margin:0;padding:12px 14px;border-radius:12px;font-size:14px;border:1px solid;}
.ax-wc__mesaj--eroare{background:#fff5f5;border-color:#f3c6c6;color:#8f1d1d;}
.ax-wc__mesaj--succes{background:#f0faf3;border-color:#c9e9d3;color:#14532d;}
.ax-wc__mesaj--info{background:var(--ax-fundal);border-color:var(--ax-linie);color:var(--ax-text);}
.ax-wc__mesaj ul{margin:0;padding:0 0 0 18px;}
.ax-wc__grila{display:grid;grid-template-columns:1fr 1fr;gap:14px;}
.ax-wc__camp{display:grid;gap:6px;align-content:start;}
.ax-wc__camp--lat{grid-column:1/-1;}
.ax-wc__camp label{font-size:13px;font-weight:600;color:#374151;line-height:1.3;padding:0;}
.ax-wc__camp label abbr{color:var(--ax-rosu);text-decoration:none;border:0;}
.ax-wc__camp label .ax-wc__optional{font-weight:400;color:var(--ax-muted);}
.ax-wc input[type=text],.ax-wc input[type=email],.ax-wc input[type=tel],.ax-wc input[type=password],.ax-wc select,.ax-wc textarea{width:100%;margin:0;border:1px solid #d1d5db;background:#fff;color:var(--ax-text);border-radius:11px;padding:11px 12px;font:inherit;font-size:15px;line-height:1.3;outline:none;box-shadow:none;}
.ax-wc textarea{resize:vertical;min-height:90px;}
.ax-wc input:focus,.ax-wc select:focus,.ax-wc textarea:focus{border-color:var(--ax-accent);box-shadow:0 0 0 3px var(--ax-accent-umbra);}
.ax-wc__camp--eroare input,.ax-wc__camp--eroare select{border-color:var(--ax-rosu);}
.ax-wc__eroare-camp{margin:0;font-size:12px;color:var(--ax-rosu);}
.ax-wc__bifa{display:flex;gap:9px;align-items:flex-start;margin:0;font-size:14px;line-height:1.45;color:var(--ax-text);cursor:pointer;}
.ax-wc__bifa input{margin:3px 0 0;width:16px;height:16px;flex:none;accent-color:var(--ax-accent);cursor:pointer;}
.ax-wc__bifa--eroare{color:var(--ax-rosu);}
.ax-wc__buton{display:inline-flex;align-items:center;justify-content:center;gap:8px;border:0;border-radius:999px;padding:13px 22px;background:var(--ax-accent);color:#fff;font:inherit;font-size:15px;font-weight:700;line-height:1.2;text-decoration:none;cursor:pointer;transition:background-color .18s ease,transform .18s ease,box-shadow .18s ease;}
.ax-wc__buton:hover{background:var(--ax-accent-inchis);color:#fff;transform:translateY(-1px);box-shadow:0 10px 20px var(--ax-accent-umbra);}
.ax-wc__buton:disabled{opacity:.7;cursor:not-allowed;transform:none;box-shadow:none;}
.ax-wc__buton--lat{width:100%;}
.ax-wc__buton--secundar{background:#fff;color:var(--ax-text);border:1px solid #d1d5db;}
.ax-wc__buton--secundar:hover{background:var(--ax-fundal);color:var(--ax-text);box-shadow:none;}
.ax-wc__buton--mic{padding:9px 14px;font-size:13px;}
.ax-wc__nota{margin:10px 0 0;font-size:12.5px;color:var(--ax-muted);text-align:center;}
.ax-wc__ascuns{display:none !important;}
/* Checkout-ul: formularul și rezumatul */
.ax-wc__checkout{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(300px,.9fr);gap:18px;align-items:start;}
.ax-wc__sectiune + .ax-wc__sectiune{margin-top:20px;padding-top:18px;border-top:1px solid var(--ax-linie);}
.ax-wc__rezumat{position:sticky;top:18px;}
.ax-wc__produse{list-style:none;margin:0 0 12px;padding:0;display:grid;gap:4px;}
.ax-wc__produs{display:flex;justify-content:space-between;gap:12px;padding:9px 0;border-bottom:1px solid #f1f3f5;}
.ax-wc__produs:last-child{border-bottom:0;}
.ax-wc__produs-nume{margin:0;font-size:14.5px;font-weight:600;line-height:1.35;}
.ax-wc__produs-date{margin:3px 0 0;font-size:12.5px;color:var(--ax-muted);line-height:1.4;}
.ax-wc__produs-pret{font-size:14.5px;font-weight:700;white-space:nowrap;}
.ax-wc__cupon{margin:0 0 12px;padding:10px;border:1px solid var(--ax-linie);border-radius:12px;background:var(--ax-fundal);}
.ax-wc__cupon form{display:flex;gap:8px;margin:0;}
.ax-wc__cupon input[type=text]{flex:1 1 auto;min-width:0;padding:9px 11px;font-size:14px;}
.ax-wc__totaluri{display:grid;gap:7px;margin:4px 0 14px;}
.ax-wc__rand{display:flex;justify-content:space-between;gap:10px;font-size:14.5px;color:#374151;}
.ax-wc__rand strong{color:var(--ax-text);}
.ax-wc__rand--reducere strong{color:var(--ax-verde);}
.ax-wc__rand--total{margin-top:2px;padding-top:10px;border-top:1px solid var(--ax-linie);font-size:17px;font-weight:700;color:var(--ax-text);}
.ax-wc__plata{margin:0 0 14px;padding:12px 14px;border:1px solid var(--ax-linie);border-radius:12px;background:var(--ax-fundal);font-size:14px;}
.ax-wc__plata strong{display:block;margin-bottom:2px;}
.ax-wc__acord{display:grid;gap:10px;margin:0 0 14px;}
.ax-wc__intra{margin:0 0 16px;padding:12px 14px;border-radius:12px;background:var(--ax-accent-deschis);font-size:14px;}
/* Pagina comenzii primite și a plății */
.ax-wc__multumim{text-align:center;padding:34px 28px 28px;}
.ax-wc__bifa-mare{width:64px;height:64px;margin:0 auto 16px;border-radius:50%;background:var(--ax-accent-deschis);display:flex;align-items:center;justify-content:center;color:var(--ax-accent-inchis);}
.ax-wc__bifa-mare svg{width:32px;height:32px;}
.ax-wc__fapte{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin:18px 0 0;text-align:left;}
.ax-wc__fapt{padding:12px 14px;border:1px solid var(--ax-linie);border-radius:12px;background:var(--ax-fundal);}
.ax-wc__fapt > span{display:block;font-size:12px;color:var(--ax-muted);}
.ax-wc__fapt strong{display:block;font-size:15px;word-break:break-word;}
.ax-wc__tabel{width:100%;border-collapse:collapse;margin:0;font-size:14.5px;border:0;}
.ax-wc__tabel th,.ax-wc__tabel td{padding:10px 0;border:0;border-bottom:1px solid #f1f3f5;text-align:left;vertical-align:top;}
.ax-wc__tabel td:last-child,.ax-wc__tabel th:last-child{text-align:right;white-space:nowrap;}
.ax-wc__tabel tfoot th,.ax-wc__tabel tfoot td{font-weight:600;}
.ax-wc__tabel tfoot tr:last-child th,.ax-wc__tabel tfoot tr:last-child td{font-size:16.5px;font-weight:700;border-bottom:0;}
.ax-wc__adresa{font-style:normal;line-height:1.6;font-size:14.5px;}
.ax-wc__stare{display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:700;white-space:nowrap;background:#fff7ed;color:#9a3412;}
.ax-wc__stare--proces{background:#eff6ff;color:#1d4ed8;}
.ax-wc__stare--gata{background:#f0fdf4;color:#15803d;}
.ax-wc__stare--anulata{background:#f3f4f6;color:#4b5563;}
/* Intrarea în cont */
.ax-wc__intrare{max-width:520px;margin:0 auto;}
.ax-wc__taburi{display:flex;gap:8px;margin:0 0 16px;}
.ax-wc__taburi a{flex:1;text-align:center;padding:11px 14px;border-radius:999px;font-weight:700;text-decoration:none;color:var(--ax-accent-inchis);background:#f3f4f6;}
.ax-wc__taburi a.ax-wc__activ{background:var(--ax-accent);color:#fff;}
.ax-wc__capcana{display:none !important;}
/* Contul */
.ax-wc__cont{display:grid;grid-template-columns:280px minmax(0,1fr);gap:18px;align-items:start;}
.ax-wc__lateral{padding:0;overflow:hidden;}
.ax-wc__profil{display:flex;align-items:center;gap:12px;padding:20px 18px 18px;background:linear-gradient(135deg,var(--ax-accent),var(--ax-accent-inchis));color:#fff;}
.ax-wc__avatar{width:54px;height:54px;flex:none;border-radius:999px;background:rgba(255,255,255,.2);border:1px solid rgba(255,255,255,.3);display:inline-flex;align-items:center;justify-content:center;font-weight:700;font-size:18px;}
.ax-wc__profil h3{margin:0;color:#fff;font-size:17px;}
.ax-wc__profil p{margin:2px 0 0;font-size:13px;color:rgba(255,255,255,.88);word-break:break-all;}
.ax-wc__meniu{display:grid;gap:4px;padding:10px;margin:0;list-style:none;}
.ax-wc__meniu a{display:flex;align-items:center;justify-content:space-between;gap:8px;border-radius:10px;padding:10px 12px;color:#4b5563;font-weight:600;text-decoration:none;font-size:15px;}
.ax-wc__meniu a span{display:inline-flex;align-items:center;gap:10px;}
.ax-wc__meniu svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round;color:#9ca3af;}
.ax-wc__meniu a:hover,.ax-wc__meniu a.ax-wc__activ{background:var(--ax-accent-deschis);color:var(--ax-accent-inchis);}
.ax-wc__meniu a:hover svg,.ax-wc__meniu a.ax-wc__activ svg{color:var(--ax-accent);}
.ax-wc__iesire{border-top:1px solid var(--ax-linie);padding:10px;margin:0;}
.ax-wc__iesire button{width:100%;display:inline-flex;align-items:center;justify-content:center;gap:8px;border:1px solid #f8caca;border-radius:999px;background:#fff;color:#ef4444;font:inherit;font-weight:700;font-size:14px;padding:10px 14px;cursor:pointer;}
.ax-wc__iesire button:hover{background:#fff5f5;color:#dc2626;}
.ax-wc__principal{display:grid;gap:16px;min-width:0;}
.ax-wc__principal > .ax-wc__card + .ax-wc__card{margin-top:0;}
.ax-wc__cap{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:0 0 14px;flex-wrap:wrap;}
.ax-wc__cap h2{margin:0;}
.ax-wc__statistici{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;}
.ax-wc__statistica{padding:16px;border:1px solid var(--ax-linie);border-radius:14px;background:#fff;text-decoration:none;color:var(--ax-text);}
.ax-wc__statistica > span{display:block;font-size:13px;color:var(--ax-muted);}
.ax-wc__statistica strong{display:block;margin-top:4px;font-size:20px;}
.ax-wc__comenzi{display:grid;gap:10px;}
.ax-wc__comanda{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:14px 16px;border:1px solid var(--ax-linie);border-radius:14px;background:#fff;flex-wrap:wrap;}
.ax-wc__comanda h3{margin:0 0 4px;font-size:16px;}
.ax-wc__comanda p{margin:0;font-size:13px;color:var(--ax-muted);}
.ax-wc__comanda-dreapta{display:flex;align-items:center;gap:12px;flex-wrap:wrap;}
.ax-wc__paginare{display:flex;gap:8px;justify-content:space-between;margin-top:14px;}
.ax-wc__gol{margin:0;color:var(--ax-muted);}
@media (max-width:1000px){.ax-wc__checkout{grid-template-columns:1fr;}.ax-wc__rezumat{position:static;}}
@media (max-width:860px){.ax-wc__cont{grid-template-columns:1fr;}}
@media (max-width:640px){.ax-wc{padding:24px 0 44px;}.ax-wc__container{width:auto;margin:0 16px;}.ax-wc__grila{grid-template-columns:1fr;}.ax-wc__card{padding:16px;}.ax-wc h1.ax-wc__titlu{font-size:25px;}}
</style>

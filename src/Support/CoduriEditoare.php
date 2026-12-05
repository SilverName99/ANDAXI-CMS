<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Codurile editoarelor de cod din admin, pe grupuri, cu o propoziție și un exemplu fiecare (decembrie 2026): lista pe care o
 * arată componenta views/admin/componente/coduri-disponibile.php în editorul paginilor, al șabloanelor de produs și de blog și
 * în antetul din Design site. Aceleași coduri ca listele de dinainte (niciunul pierdut), plus cele noi ale designurilor de
 * produse; codurile pluginurilor care nu sunt pe site nu se dau (Plugins::tokenVizibil, Plugins::vizibil), ca înainte.
 *
 * Un cod: ['cod' => '{{…}}', 'descriere' => '…', 'exemplu' => '…' (opțional)]; un grup: ['nume' => '…', 'coduri' => [...]].
 */
final class CoduriEditoare
{
    /**
     * Editorul paginilor (Conținut → Pagini). $tokenuri: codurile pe care controllerul le dă paginii (de obicei forma de bază).
     *
     * @param array<string, string> $tokenuri
     * @return list<array{nume: string, coduri: list<array<string, string>>}>
     */
    public static function pagina(array $tokenuri = []): array
    {
        $t = static fn (string $nume): string => (string) ($tokenuri[$nume] ?? '{{' . $nume . '}}');
        $v = static fn (string $token): bool => Plugins::tokenVizibil($token);
        $grupuri = [
            'Produse' => [
                $v('shop_catalog') ? ['cod' => $t('shop_catalog'), 'descriere' => 'Catalogul magazinului (filtre + produse), pe pagina magazinului. Cu |design=… alt aspect: coloana, pastile, vitrina, banner-categorie, ghid, mixt.',
                    'exemplu' => '{{shop_catalog|design=coloana}}'] : null,
                $v('shop_title') ? ['cod' => '{{shop_title}}', 'descriere' => 'Titlul paginii magazinului sau numele categoriei deschise.'] : null,
                $v('shop_category') ? ['cod' => '{{shop_category}}', 'descriere' => 'Numele categoriei deschise în magazin (gol pe toate produsele).'] : null,
                $v('produse') ? ['cod' => '{{produse:SURSA}}', 'descriere' => 'O secțiune de produse: sablon=slug, categorie=slug, reduse, noi, populare sau alese=id,id. Opțional design, limit, titlu, subtitlu, link, text, ordine.',
                    'exemplu' => '{{produse:noi|design=carusel|limit=8|titlu=Noutăți}}'] : null,
                $v('products_by_template') ? ['cod' => '{{products_by_template:slug-template}}', 'descriere' => 'Produsele care folosesc un template de produs, în cardurile catalogului. Opțional, despărțite prin |: limit=4, link=/pachete, text=Vezi toate pachetele, titlu=…, subtitlu=…, design=…, filtre=da (bara „Conține produsul” și „Ordonează”).',
                    'exemplu' => '{{products_by_template:template-pachete|limit=4|link=/pachete|text=Vezi toate pachetele}}'] : null,
                $v('produse_serviciu') ? ['cod' => '{{produse_serviciu}}', 'descriere' => 'Pe o pagină de serviciu: produsele categoriei cu slug-ul ultimului segment al paginii (servicii/lipire-cutii → categoria lipire-cutii), fără preț și coș.'] : null,
                $v('featured_products') ? ['cod' => '{{featured_products}}', 'descriere' => 'Cele mai noi produse, ca listă simplă (implicit 4; numărul după „:”).', 'exemplu' => '{{featured_products:8}}'] : null,
                $v('product_categories') ? ['cod' => '{{product_categories}}', 'descriere' => 'Plăcile categoriilor de produse (implicit 6; numărul după „:”).', 'exemplu' => '{{product_categories:6}}'] : null,
            ],
            'Coș și comandă' => [
                $v('cart_form') ? ['cod' => $t('cart_form'), 'descriere' => 'Coșul de cumpărături (produse + rezumat), pe pagina coșului.'] : null,
                $v('checkout_form') ? ['cod' => $t('checkout_form'), 'descriere' => 'Formularul de finalizare a comenzii (sumar + plată).'] : null,
                $v('checkout_success_order_info') ? ['cod' => $t('checkout_success_order_info'), 'descriere' => 'Sumarul comenzii pe pagina checkout/succes (număr + status).'] : null,
            ],
            'Cont client' => [
                $v('account_section') ? ['cod' => $t('account_section'), 'descriere' => 'Contul clientului (profil, comenzi, adrese, puncte), pe pagina contul-meu.'] : null,
                $v('auth_google_button') ? ['cod' => $t('auth_google_button'), 'descriere' => 'Butonul „Continuă cu Google” pentru logare și înregistrare.'] : null,
            ],
            'Blog' => [
                $v('blog_posts') ? ['cod' => $t('blog_posts'), 'descriere' => 'Lista articolelor de blog, pe pagina blogului.'] : null,
                $v('latest_posts') ? ['cod' => '{{latest_posts}}', 'descriere' => 'Ultimele articole (implicit 3; numărul după „:”).', 'exemplu' => '{{latest_posts:3}}'] : null,
                $v('category_posts') ? ['cod' => '{{category_posts:slug-categorie}}', 'descriere' => 'Slider cu articolele dintr-o categorie.', 'exemplu' => '{{category_posts:noutati}}'] : null,
                $v('category_grid') ? ['cod' => '{{category_grid:slug-categorie}}', 'descriere' => 'Grilă cu articolele dintr-o categorie; la evenimente, întâi cele viitoare, apoi cele trecute.', 'exemplu' => '{{category_grid:evenimente}}'] : null,
                $v('category_grid_paged') ? ['cod' => '{{category_grid_paged:slug1,slug2,...}}', 'descriere' => 'Grilă cu articolele din mai multe categorii (despărțite prin virgulă), câte 6 pe pagină.', 'exemplu' => '{{category_grid_paged:evenimente,noutati}}'] : null,
            ],
            'Evenimente' => [
                $v('next_event_image') ? ['cod' => '{{next_event_image}}', 'descriere' => 'Imaginea principală a următorului eveniment.'] : null,
                $v('next_event_url') ? ['cod' => '{{next_event_url}}', 'descriere' => 'Linkul spre pagina următorului eveniment.'] : null,
                $v('next_event_title') ? ['cod' => '{{next_event_title}}', 'descriere' => 'Titlul următorului eveniment.'] : null,
                $v('next_event_excerpt') ? ['cod' => '{{next_event_excerpt}}', 'descriere' => 'Descrierea succintă a următorului eveniment.'] : null,
                $v('next_event_period') ? ['cod' => '{{next_event_period}}', 'descriere' => 'Perioada următorului eveniment.'] : null,
                $v('next_event_video') ? ['cod' => '{{next_event_video}}', 'descriere' => 'Playerul video al următorului eveniment.'] : null,
                $v('category_events') ? ['cod' => '{{category_events:slug-categorie}}', 'descriere' => 'Pagina de evenimente: următorul eveniment mare, apoi „viitoare” și „trecute”.', 'exemplu' => '{{category_events:evenimente}}'] : null,
                $v('category_event_rows') ? ['cod' => '{{category_event_rows:slug-categorie}}', 'descriere' => 'Listă compactă cu evenimentele unei categorii (imagine mică, titlu, dată, „Detalii”), câte 3 pe pagină.', 'exemplu' => '{{category_event_rows:evenimente}}'] : null,
            ],
            'Altele' => [
                $v('mannequin_section') ? ['cod' => $t('mannequin_section'), 'descriere' => 'Secțiunea cu manechinul (alegerea produselor pe zone ale corpului).'] : null,
                $v('product_review_form') ? ['cod' => $t('product_review_form'), 'descriere' => 'Formularul de recenzii pentru produse (de exemplu pe paginile din codurile QR).'] : null,
                $v('gdpr_agreements_form') ? ['cod' => $t('gdpr_agreements_form'), 'descriere' => 'Formularul acordurilor GDPR (semnătură pe ecran, salvat pe server).'] : null,
            ],
        ];
        return self::grupuri($grupuri);
    }

    /**
     * Editorul șablonului de produs: codurile generale ale produsului, ale pachetelor (pluginul pachete_produse), câmpurile
     * suplimentare, recenziile și iconițele, aceleași ca tab-urile de dinainte, plus codurile pe care pagina produsului le
     * înlocuiește și nu erau în listă (prețul redus, stocul, greutatea, marca, etichetele).
     *
     * @param list<array{label: string, token: string}> $generale  codurile generale, deja fără cele ale pluginurilor lipsă
     * @param list<array{label: string, token: string}> $campuri
     * @param list<array{label: string, token: string}> $recenzii
     * @param list<array{label: string, token: string}> $iconite
     * @param list<array{code: string, label: string}> $altele     AdminController (availablePlaceholders): ce nu e deja mai sus
     * @return list<array{nume: string, coduri: list<array<string, string>>}>
     */
    public static function sablonProdus(array $generale, array $campuri, array $recenzii, array $iconite, array $altele = []): array
    {
        $cuMagazin = Plugins::vizibil('magazin');
        $cuRecenzii = Plugins::vizibil('recenzii');
        $vazute = [];
        $din = static function (array $lista) use (&$vazute): array {
            $rez = [];
            foreach ($lista as $item) {
                $cod = (string) ($item['token'] ?? $item['code'] ?? '');
                if ($cod === '' || isset($vazute[$cod])) {
                    continue;
                }
                $vazute[$cod] = true;
                $rez[] = ['cod' => $cod, 'descriere' => (string) ($item['label'] ?? '')];
            }
            return $rez;
        };
        $pachete = [];
        $produs = [];
        foreach ($generale as $item) {
            $cod = (string) ($item['token'] ?? '');
            if (str_starts_with($cod, '{{product_bundle')) {
                $pachete[] = $item;
            } else {
                $produs[] = $item;
            }
        }
        $grupuri = ['Produs' => $din($produs)];
        if (Plugins::tokenVizibil('product_quote_button')) {
            $grupuri['Produs'][] = ['cod' => '{{product_quote_button}}', 'descriere' => 'Butonul „Cere ofertă” (cu formularul cererii).'];
            $vazute['{{product_quote_button}}'] = true;
        }
        // Codurile din AdminController care nu erau în tab-uri: prețul redus, stocul, greutatea, marca, etichetele, sloturile
        // pachetului. Fără magazin, fără cele cu prețul și stocul; fără recenzii, fără ale lor (ca listele de mai sus).
        $deAdaugat = array_values(array_filter($altele, static function (array $item) use ($cuMagazin, $cuRecenzii): bool {
            $cod = (string) ($item['code'] ?? '');
            if (!$cuMagazin && in_array($cod, ['{{product_price}}', '{{product_price_display}}', '{{product_sale_price}}', '{{product_stock}}',
                '{{product_quantity_input}}', '{{product_add_to_cart_button}}'], true)) {
                return false;
            }
            return $cuRecenzii || (!str_starts_with($cod, '{{product_review') && $cod !== '{{product_reviews_section}}');
        }));
        $inAlteGrupuri = [];
        foreach ([$pachete, $campuri, $recenzii, $iconite] as $lista) {
            foreach ($lista as $item) {
                $inAlteGrupuri[(string) ($item['token'] ?? '')] = true;
            }
        }
        $slotPachet = array_values(array_filter($deAdaugat, static fn (array $i): bool => str_starts_with((string) $i['code'], '{{bundle_')));
        $restul = array_values(array_filter($deAdaugat, static fn (array $i): bool => !isset($inAlteGrupuri[(string) $i['code']])
            && !str_starts_with((string) $i['code'], '{{bundle_') && !str_starts_with((string) $i['code'], '{{product_icon_')
            && !str_starts_with((string) $i['code'], '{{field_') && !str_starts_with((string) $i['code'], '{{product_review')
            && !str_starts_with((string) $i['code'], '{{product_bundle')));
        $grupuri['Produs'] = array_merge($grupuri['Produs'], $din($restul));
        $grupuri['Pachete'] = array_merge($din($pachete), $din($slotPachet));
        $grupuri['Câmpuri suplimentare'] = $din($campuri);
        $grupuri['Recenzii'] = $din($recenzii);
        $grupuri['Iconițe'] = $din($iconite);
        return self::grupuri($grupuri);
    }

    /**
     * Editorul șablonului de blog: articolul, autorul, datele, evenimentul.
     *
     * @param list<array{label: string, token: string}> $coduri lista de dinainte
     * @return list<array{nume: string, coduri: list<array<string, string>>}>
     */
    public static function sablonBlog(array $coduri): array
    {
        $grupuri = ['Articol' => [], 'Autor' => [], 'Date' => [], 'Evenimente' => []];
        foreach ($coduri as $item) {
            $cod = (string) ($item['token'] ?? '');
            $rand = ['cod' => $cod, 'descriere' => (string) ($item['label'] ?? '')];
            $grup = match (true) {
                str_starts_with($cod, '{{blog_event_') => 'Evenimente',
                str_starts_with($cod, '{{blog_author_') => 'Autor',
                str_contains($cod, '_date') || str_contains($cod, '_now_') || str_contains($cod, '_reading_') => 'Date',
                default => 'Articol',
            };
            $grupuri[$grup][] = $rand;
        }
        return self::grupuri($grupuri);
    }

    /**
     * Antetul și subsolul din Design site: meniurile (doar în antet) și anul curent.
     *
     * @return list<array{nume: string, coduri: list<array<string, string>>}>
     */
    public static function antet(string $meniu, string $meniuMobil, bool $cuMeniuri): array
    {
        $grupuri = ['Antet și subsol' => [
            $cuMeniuri ? ['cod' => $meniu, 'descriere' => 'Meniul pentru calculator (din secțiunea Meniu).'] : null,
            $cuMeniuri ? ['cod' => $meniuMobil, 'descriere' => 'Butonul cu trei linii și sertarul meniului pe telefon.'] : null,
            ['cod' => '{{an}}', 'descriere' => 'Se înlocuiește cu anul curent (de exemplu în subsol).', 'exemplu' => '© {{an}} Firma'],
        ]];
        return self::grupuri($grupuri);
    }

    /**
     * Ce dă constructorul de coduri: șabloanele de produs și categoriile (slug => nume), din bază; fără bază, liste goale.
     *
     * @return array{sabloane: array<string, string>, categorii: array<string, string>}
     */
    public static function dateConstructor(?PDO $db): array
    {
        $date = ['sabloane' => [], 'categorii' => []];
        if (!$db instanceof PDO) {
            return $date;
        }
        try {
            foreach ($db->query('SELECT slug, name FROM product_templates ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                if (trim((string) $r['slug']) !== '') {
                    $date['sabloane'][(string) $r['slug']] = (string) $r['name'];
                }
            }
        } catch (Throwable) {
        }
        try {
            foreach ($db->query('SELECT slug, name FROM product_categories ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                if (trim((string) $r['slug']) !== '') {
                    $date['categorii'][(string) $r['slug']] = (string) $r['name'];
                }
            }
        } catch (Throwable) {
        }
        return $date;
    }

    /**
     * @param array<string, list<array<string, string>|null>> $grupuri
     * @return list<array{nume: string, coduri: list<array<string, string>>}>
     */
    private static function grupuri(array $grupuri): array
    {
        $rez = [];
        foreach ($grupuri as $nume => $coduri) {
            $coduri = array_values(array_filter($coduri, 'is_array'));
            if ($coduri !== []) {
                $rez[] = ['nume' => (string) $nume, 'coduri' => $coduri];
            }
        }
        return $rez;
    }
}

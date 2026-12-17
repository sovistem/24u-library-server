# Library – UX a frontend design
Revize 4 | 17. 12. 2026. Funkční návrh; konkrétní rozložení a komponentové názvy jsou implementační návrhy. Vue 3 Composition API, TS, Vite, PrimeVue, SCSS, Router, Pinia, Axios, vue-i18n. Storybook P2.

## Layout a navigace

Domovská stránka `/` obsahuje panel „Knih celkem“ a odkaz na katalog `/books` (D-38). Počet načte z `GET /api/statistics` z pole `totalBooks`. Při načítání nebo chybě nezobrazovat nulu jako náhradní údaj. Katalog zůstává dostupný i při chybě statistik.

Jeden veřejný katalog, admin akce podmíněně zobrazeny po loginu. Návrh zrušit duplicitní /admin/books, bez login stránky (schválen modal). `/books` tabulka, `/books/{id}` tabulka + detail overlay Drawer; zachovat query search/page/pageSize/sortBy/sortDirection mezi detailem a katalogem. Deep link a F5 fungují přes Apache SPA fallback, ne pro /api. Neexistující kniha -> chybový stav v Draweru, ne prázdná stránka. Create/edit/import/login řízeny stavem, bez vlastní route. Z detailu edit změní obsah Draweru, URL detailu zůstává; návrat/close zachová katalog a query. Browser Back/Forward respektovat; při přímém deep linku close přejde na katalog, nikoli mimo app. Návrh guard pro neuložené změny i při navigaci/close, neblokovat logout (citlivý admin stav zahodit).

Header: Library vlevo, vpravo login button pro anonymous, po loginu Avatar (iniciály) + Menu se jménem/username a logout. `/api/auth/me`; žádná správa profilů. Login Dialog s generic error, loading, focus a password input; při úspěchu zůstává katalog i filtr. Expirace/logout skryje admin akce, zavře nebo bezpečně přepne admin formulář, veřejný detail může zůstat. Bez blikání admin ovládání při bootstrapu auth; backend vždy vynucuje oprávnění.

## Katalog
PrimeVue DataTable lazy server-side, columns title/author/publicationYear, title otevře detail i klávesnicí. Jeden Smart Search napříč těmito sloupci, server query `search` (pracovní název). Tokenizace + LIKE, case/accent-insensitive návrh, viz API_DESIGN.md. Debounce 300 ms, cancel stale requests Axios/AbortController, také ignorovat opožděné výsledky, query délka max 255 návrh. Default 10, klient vybírá pageSize, max 100 návrh; možnosti 10/20/50/100 návrh. Filter/sort/pageSize reset page=1, URL query pro reload/share/back. Změny query při psaní replace, explicitní navigace dle potřeby push (návrh). Loading, empty catalog vs no results, error + retry. Po CRUD/import obnovit relevantní data, při prázdné stránce po delete upravit page. Nepředpokládat, že právě uložená kniha odpovídá filtru.

Toolbar: search, print (public), create/import/export (jen admin, export dle capabilities). Tisk načte všechny aktuálně filtrované a řazené záznamy z /api/books/print, ne jen stránku; dedicated print view a @media print bez nav/drawer/admin controls, bez PDF generování. Před tiskem načíst data a render, teprve poté window.print; chyba zobrazit, netisknout prázdný/stale seznam. Export varování při limitu z capabilities, server limit vynucuje; nekrátit. Import FileUpload/Dialog nebo Drawer (přesná volba návrh), zobrazit limity, loading a počty imported/duplicate/invalid, důvody nevalidních záznamů s 1-based pořadím, obnovit katalog po úspěchu.

## Drawer
PrimeVue Drawer overlay zprava, backdrop, bez posunu main view. Detail route-driven, loading/error/not found, annotation plain text, rating hvězdy + číslo, null = nehodnoceno. Admin edit pouze icon button tužka v headeru s tooltip a accessible label, create/update bez nové URL. Sdílený BookForm, inline validace + server error mapping, disabled submit během requestu, potvrzení neuložených změn, delete ConfirmDialog. Form title, givenNames optional, familyName, year, annotation optional, rating 0.5–5 krok 0.5 + možnost vymazat na null. Pokud widget nepodporuje půlhvězdy, použít vhodný numeric/select control, nezměnit pravidla. Focus trap/return focus, Esc, mobile téměř celá šířka. Toast pro nesenzitivní úspěchy/chyby, detailní chyby u polí.

## Lokalizace a přístupnost
Vue-i18n, jediný český locale cs, žádný jazykový přepínač. Žádné hardcoded UI texty, včetně aria labels, tooltipů, PrimeVue locale a chyb. Zdrojový kód anglicky. API error codes mapovat na překlad, generic fallback pro neznámé kódy. Kontrast, semantic HTML, labels, keyboard, focus-visible, screen reader stav načítání a výsledků. Nepoužívat samotnou barvu k vyjádření chyby. Dark mode není požadován.

## Responzivní architektura (schváleno)
Mobile-first, globální SCSS mapa `xs:0px, sm:576px, md:768px, lg:992px, xl:1200px, xxl:1400px`. SCSS mixin breakpoint-up a generované :root custom properties --breakpoint-xs … --breakpoint-xxl. Jeden zdroj pravdy, TS načítá getComputedStyle po načtení CSS. Jeden centrální ResizeObserver nad kořenovým layoutem, width/height a aktuální nejvyšší dosažený breakpoint v Pinia LayoutStore, computed isMobile (<768), isTablet (768–991), isDesktop (>=992), isAtLeast/isBelow. Inicializovat synchronním měřením, potom observer; disconnect při unmount. Neměnit sledovanou velikost v observer callbacku tak, aby vznikl loop. Layout root má odpovídat viewportu; rozdíly scrollbarů/root box a CSS media queries ověřit na hraničních šířkách. Vizuální CSS primárně media queries; LayoutStore pro aplikační chování, container queries pro konkrétní kontejner dle potřeby.

Globální `v-breakpoint` přidá právě jednu `bp-xs` až `bp-xxl`, odstraní pouze vlastní předchozí třídu, zachová ostatní; reaktivní watch/subscription ukončit při unmount, nepoužívat na každé komponentě. Testy hraničních hodnot, opakovaný mount/unmount, resize a mobile drawer. Návrh souborů `styles/abstracts/_breakpoints.scss`, `stores/layout.store.ts`, `directives/breakpoint.directive.ts`, `types/breakpoint.ts`, `layouts/AppLayout.vue`. Mobile: stack toolbar, čitelný seznam (adaptivní řádky nebo scroll dle skutečného návrhu), dostupné akce; desktop tabulka.

## Komponenty a testování
Navržené BookTable, BookSearch, BookDrawer, BookDetail, BookForm, BookRating, ImportResult, EmptyState; nevytvářet předem prázdné abstrakce. Pinia setup stores pro Dashboard, Books, auth a layout, lokální stav komponent dle potřeby; Axios API client a error mapping. Storybook P2 pro vlastní složené komponenty (rating null/half/max, form create/edit/errors, detail loading/not found, import result, empty state); pouze dev, ne runtime. Vitest/Playwright dle kapacity; ručně ověřit klávesnici, mobil, deep link, reload, search race, tisk, login/logout a dvě záložky.

## Organizace klienta (D-40)

Vue Composition API, bez členění na moduly. Dashboard a Books mají každý svůj setup store pro načítání a orchestraci. Detail používá Books, URL řídí id a query. Lokální rozpracovaný formulář patří komponentě. Načítání vyčlenit do composable při skutečném opakování. Všechny stránky načítat dynamicky. Cesty definovat jednou, používat typované cíle pro odkazy i programovou navigaci.

Společné Api v src/api, jedna metoda v src/api/services na endpoint. Valibot schéma určuje DTO přes InferOutput. LocalData drží DeepPartial<InferInput> pro neúplný formulář a vrací chyby polí nebo validovaný výstup. Statické texty včetně validace přes i18n. TS soubory kebab-case.type.ts, např. books.service.ts a environment.enum.ts.

Společný SCSS soubor definuje primární barvu, sekundární pro hover a terciární pro aktivní stisk. Odstíny odvodit z primární barvy, sdílet s motivem PrimeVue a ověřit kontrast i samostatný focus.

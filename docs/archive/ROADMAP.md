# Library – roadmap a stav projektu

Revize 4 | Zahájení 14. 12. 2026 | Odevzdání pátek 18. 12. 2026

Stav k úterý 15. 12. odpoledne. Harmonogram je návrh, nikoli závazný odhad; kapacita a přesný čas odevzdání neznámé. FileMaker má známý základní rozsah; stav realizace není ověřen. Nepředpokládat, že všechny zbývající dny patří Library.

## 1. Aktuální stav

- [x] Prostudování první předložené části zadání.
- [x] Určení názvu Library, OS a IDE (PhpStorm/WebStorm/DataGrip).
- [x] Dva Git repozitáře připraveny dle uživatele; veřejnost/push a commit ověřit.
- [x] Lokální PHP/Composer, Docker/Compose a Docker hello-world podle dosavadního hlášení.
- [x] Composer inicializován, composer.lock existuje, Slim 4 a Slim PSR-7 nainstalovány.
- [x] Funkční GET /api/health v lokálním PHP serveru dle uživatele.
- [x] Hlavní architektura, konfigurace, secrets, autentizace a logický DB model schváleny.
- [x] Revize v3 centrálních dokumentů připravena; přidání do projektu/repozitářů provede uživatel.
- [ ] První commit/push a composer validate/audit: výsledek nepotvrzen.
- [x] Rating/JSON a základní security/API/UX směry uzavřeny; detailní návrhy viz příslušné dokumenty.
- [x] Docker/Apache, MariaDB, Phinx a backendové závislosti.
- [x] Frontend stack schválen, frontend inicializován dle uživatele; build a balíčky neověřeny.
- [ ] Testy, CI, finální README a odevzdání.

## 2. Navržený harmonogram s rezervou

| Datum | Hlavní cíl | Výstup / kontrolní bod |
|---|---|---|
| Po 14. 12. večer | Uzavření návrhu a dokumentace | Funkční bootstrap + dokumentace v2 |
| Út 15. 12. | Nejdříve prostudovat FileMaker zadání a vyhradit blok; Library DB/Docker základ, veřejné API | Čistý start DB, migrace, seznam/detail; realistický plán druhé části |
| St 16. 12. | Library auth, přidání knih, import, minimální UI; vyhrazený FileMaker blok | Povinné end-to-end scénáře nebo jasný seznam blokérů |
| Čt 17. 12. | FileMaker + dokončení povinných Library funkcí, tisk, čistá instalace a kritické testy | Obě části připravené k ověření |
| Pá 18. 12. | Rezerva, README, code review a odevzdání | Ověřené artefakty a odkazy, žádné riskantní nové funkce |

Pokud FileMaker vyžaduje více času, odložit P2 a potom nepovinné P1 UI/CRUD části, nikoliv zabezpečení, integritu ani funkční instalaci. Externí otázky jsou uzavřeny; implementovat bez dalšího plošného design review.

## 3. Checklist podle priorit

### P0 – zadání a nutné zprovoznění
- [ ] Veřejné repozitáře a průběžné commity.
- [ ] Minimální security design a API kontrakty; společné konvence.
- [x] Apache/PHP a Docker Compose, MariaDB persistence, Phinx a automatický bootstrap admina.
- [x] Čistá instalace backendu v izolované kopii přes `sh setup.sh` i lokální PHP pro IDE přes `sh setup.sh --ide`.
- [ ] Veřejný seznam/detail a tisk.
- [x] Backend autentizace – login, me, refresh/logout, CSRF, rate limiting a testy 5.8.
- [ ] Zapojit přihlášení ve frontendu a chránit každý zápis knih na serveru.
- [x] Backendové přidání knihy a sdílená validace.
- [x] Backendový import JSON podle D-37.
- [ ] Napojení formulářů přidání a importu ve frontendu.
- [ ] Přehledné UI, vlastní SCSS, srozumitelné chyby.
- [ ] README s ověřenými příkazy a test čistého klonu obou repozitářů.

### P1 – dohodnutá rozšíření a kvalita
- [ ] Kontrola duplicity v DB a klientská chybová hláška (schválená integrita, realizovat s knihami).
- [x] Backendová editace knih.
- [x] Backendové smazání knihy.
- [ ] Napojení editace a mazání ve frontendu včetně potvrzení smazání.
- [ ] PHPUnit unit a integrační testy proti izolované MariaDB; kritické auth/validace/import/migrace ověřit i při nedostatku času.
- [ ] OpenAPI + Swagger UI (schválený stack; neblokovat jimi základní funkcionalitu).
- [ ] Responzivita, přístupnost, tiskový styl.
- [ ] Serverové stránkování, smart search, overlay Drawer, i18n a responzivní layout.

### P2 – pouze při kapacitě
- [x] Export kompatibilního JSON a round-trip test (18. 12. 2026, D-37).
- [ ] CI build, testy, composer audit a npm audit (pokud npm), build metadata.
- [ ] Frontend unit/e2e testy, zátěžové testy k6 (návrh).
- [ ] Storybook pro vlastní komponenty, další UX vylepšení po dokončení povinných funkcí.

## 4. Implementační pořadí (návrh)

1. Ověřit bootstrap a commit; PHP-DI, config, logging a error handling postupně, pouze co je potřeba.
2. Docker/MariaDB/PDO/Phinx, DB migrace a startovací příkaz; ověřit UUID/collation/index.
3. Veřejný books list/detail jako první vertical slice.
4. Auth slice: inicializace admina, login, middleware, refresh/logout, testy bezpečnostních scénářů.
5. Správa knih a import podle šesté vlny níže.
6. UI souběžně podle UX_DESIGN.md, tisk, integrace.
7. Clean-install test, dokumentace a případně CI/export/performance.

### Šestá vlna – schválené pořadí backendu, 17. 12. 2026

| Krok | Obsah | Stav |
|---|---|---|
| 6.1 | Společná validace knih | Hotovo |
| 6.2 | Přidání knihy přes POST /api/books | Hotovo |
| 6.3 | Příprava importu a uzavření I-03 v D-37 | Hotovo |
| 6.4 | Konfigurace limitů a veřejný GET /api/capabilities | Hotovo |
| 6.5 | Zpracování uploadu a validace JSON | Hotovo |
| 6.6 | Transakční import přes POST /api/books/import | Hotovo |
| 6.7 | Souhrnné testy importu a dokumentace | Hotovo |
| 6.8 | Editace přes PUT /api/books/{id} | Hotovo |
| 6.9 | Smazání přes DELETE /api/books/{id} | Hotovo |
| 6.10 | Souhrnná kontrola administrátorských endpointů | Hotovo |
| 6.11 | Veřejný GET /api/statistics pro panel na domovské stránce (D-38) | Hotovo |

Export JSON přes GET /api/books/export (P2) je implementován 18. 12. 2026 podle D-37. Klientské tlačítko exportu zbývá.

### Sedmá vlna backendu – společné nasazení, 18. 12. 2026

*Obnoveno do archivu z posledního commitu a doplněno podle stavu na konci vlny.*

| Krok | Obsah | Stav |
|---|---|---|
| 7.1 | Architektura tří kontejnerů, [D-42](../DECISIONS.md#d-42) a návaznost na klienta | Hotovo |
| 7.2 | Dockerfile klienta, npm ci, sestavení Vue a předání dist do Nginx | Hotovo (Dockerfile již v klientu) |
| 7.3 | Nginx, proxy pro API, Vue Router a veřejný config.js | Hotovo (config.js z Compose) |
| 7.4 | Vstupní skript backendu pro migrace, inicializaci admina a Apache | Hotovo (docker/start.sh) |
| 7.5 | Compose, dvě sítě, databázový svazek a kontroly připravenosti | Hotovo |
| 7.6 | APP_PORT, veřejný origin, provozní proměnné a tajné údaje | Hotovo (APP_PORT, PUBLIC_ORIGIN, CLIENT_DIR) |
| 7.7 | Spuštění celé sestavy přes setup.sh při zachování lokálního režimu | Hotovo (`--dev`, `--backend`) |
| 7.8 | Integrační testy přes Nginx | Hotovo (tests/Docker/stack.sh) |
| 7.9 | Čistá instalace, restart a ověření dat i účtu | Hotovo pro čistou kopii backendu; čistý git clone klienta neověřen |
| 7.10 | Finální dokumentace a předání | Hotovo; klientský README sladit |

## 5. Tematická vlákna a pravidla práce

00 Projektové řízení; 01 Analýza a požadavky; 02 Architektura; 03 PHP a Slim; 04 Vývojové prostředí; 05 Backend; 06 Auth; 07 Frontend a UX; 08 Import/export; 09 Testování; 10 Deployment a dokumentace. Zakládat dle potřeby. Centrální rozhodnutí a změny synchronizovat do dokumentů. KISS/YAGNI/DRY/SOLID, vysvětlovat PHP analogií s C#/ASP.NET Core, postupovat po malých ověřitelných celcích. Instrukce pro agenta viz AGENTS.md.

## 6. Rizika

Krátký termín, nový FileMaker, kompatibilita PHP 8.6 a balíčků, složitost refresh souběhů a Dockeru. Pokud hrozí nesplnění, okamžitě informovat uživatele a zmenšit rozsah nepovinných funkcí. Neprohlašovat testy nebo deployment za dokončené bez důkazu.

## Aktualizace frontendu 17. 12. 2026

FileMaker je podle vlastníka dokončen. Pro frontend platí D-39 a D-40. Podrobný plán jedenácti vln a jejich aktuální stav vede klient v [DEVELOPMENT_STATUS.md](../../../24u-library-client/docs/DEVELOPMENT_STATUS.md) při sourozeneckém checkoutu. Zbývá společný build a ověření instalace.

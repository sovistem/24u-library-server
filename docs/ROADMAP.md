# Library – roadmap a stav projektu

Revize 3 | Zahájení 14. 12. 2026 | Odevzdání pátek 18. 12. 2026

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
- [ ] Docker/Apache, MariaDB, Phinx, další PHP balíčky a implementace.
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
- [ ] Apache/PHP a Docker Compose, MariaDB persistence, Phinx a automatický bootstrap admina.
- [ ] Veřejný seznam/detail a tisk.
- [x] Backend autentizace – login, me, refresh/logout, CSRF, rate limiting a testy 5.8.
- [ ] Zapojit přihlášení ve frontendu a chránit každý zápis knih na serveru.
- [ ] Přidání knihy, validace a import JSON.
- [ ] Přehledné UI, vlastní SCSS, srozumitelné chyby.
- [ ] README s ověřenými příkazy a test čistého klonu obou repozitářů.

### P1 – dohodnutá rozšíření a kvalita
- [ ] Kontrola duplicity v DB a klientská chybová hláška (schválená integrita, realizovat s knihami).
- [ ] Editace a mazání knih.
- [ ] PHPUnit unit a integrační testy proti izolované MariaDB; kritické auth/validace/import/migrace ověřit i při nedostatku času.
- [ ] OpenAPI + Swagger UI (schválený stack; neblokovat jimi základní funkcionalitu).
- [ ] Responzivita, přístupnost, tiskový styl.
- [ ] Serverové stránkování, smart search, overlay Drawer, i18n a responzivní layout.

### P2 – pouze při kapacitě
- [ ] Export kompatibilního JSON a round-trip test.
- [ ] CI build, testy, composer audit a npm audit (pokud npm), build metadata.
- [ ] Frontend unit/e2e testy, zátěžové testy k6 (návrh).
- [ ] Storybook pro vlastní komponenty, další UX vylepšení po dokončení povinných funkcí.

## 4. Implementační pořadí (návrh)

1. Ověřit bootstrap a commit; PHP-DI, config, logging a error handling postupně, pouze co je potřeba.
2. Docker/MariaDB/PDO/Phinx, DB migrace a startovací příkaz; ověřit UUID/collation/index.
3. Veřejný books list/detail jako první vertical slice.
4. Auth slice: inicializace admina, login, middleware, refresh/logout, testy bezpečnostních scénářů.
5. Admin add + validace + duplicity; edit/delete dle kapacity; import po potvrzení kontraktu.
6. UI souběžně podle UX_DESIGN.md, tisk, integrace.
7. Clean-install test, dokumentace a případně CI/export/performance.

## 5. Tematická vlákna a pravidla práce

00 Projektové řízení; 01 Analýza a požadavky; 02 Architektura; 03 PHP a Slim; 04 Vývojové prostředí; 05 Backend; 06 Auth; 07 Frontend a UX; 08 Import/export; 09 Testování; 10 Deployment a dokumentace. Zakládat dle potřeby. Centrální rozhodnutí a změny synchronizovat do dokumentů. KISS/YAGNI/DRY/SOLID, vysvětlovat PHP analogií s C#/ASP.NET Core, postupovat po malých ověřitelných celcích. Instrukce pro agenta viz AGENTS.md.

## 6. Rizika

Krátký termín, nový FileMaker, kompatibilita PHP 8.6 a balíčků, složitost refresh souběhů a Dockeru. Pokud hrozí nesplnění, okamžitě informovat uživatele a zmenšit rozsah nepovinných funkcí. Neprohlašovat testy nebo deployment za dokončené bez důkazu.

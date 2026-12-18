# AGENTS.md – instrukce pro vývojové agenty Library

Platí pro backend i frontend; přizpůsobuj kroky konkrétnímu repozitáři. Revize 3, 15. 12. 2026. Cílem je malá, obhajitelná aplikace pro zadání s termínem 18. 12. 2026. Majitel projektu je zkušený .NET vývojář, který se znovu učí PHP; potřebuje rozumět implementaci. Druhá část zadání ve FileMakeru má vlastní časovou rezervu.

## 1. Zdroj pravdy a rozsah práce

Před změnou čti aktuální `docs/REQUIREMENTS.md`, `docs/DECISIONS.md`, `docs/DATA_MODEL.md` (plán a pracovní log jsou archivované v `docs/archive/`) (pokud jsou v kořeni, použij kořenové soubory). Také `docs/API_DESIGN.md`, `docs/SECURITY.md`, `docs/UX_DESIGN.md` a `DEVELOPMENT_STATUS.md`. Prostuduj aktuální README, composer.json/lock nebo package.json/lock, stávající kód, testy a `git status`. Nepředpokládej, že schválený návrh již existuje v kódu.

- Požadavky zadavatele mají přednost; potvrzená rozhodnutí neměň bez souhlasu majitele. Otevřenou otázku neuzavírej odhadem. Pokud je blokující, navrhni možnosti a požádej o rozhodnutí; jinak pokračuj nezávislou částí.
- Implementuj pouze zadaný krok/vertical slice. Nevyvíjej celou aplikaci ani další moduly bez pověření. KISS, YAGNI, DRY, SOLID přiměřeně rozsahu; žádné enterprise frameworky navíc.
- Pokud se kód a dokumentace rozcházejí, popiš konflikt. Nevymazávej změny uživatele ani nepřepisuj jeho rozhodnutí. Změny architektury/požadavků navrhni a po schválení aktualizuj dotčené dokumenty.
- Priorita P0 před P1/P2. Žádná správa uživatelů, role, OIDC, pepper, podpis tokenů, samostatní autoři, scheduler ani automatický CD. Vue/TS/PrimeVue schváleny; viz DECISIONS.md.

## 2. Pracovní postup pro každý úkol

1. Zjisti aktuální stav a relevantní kontrakty. Stručně popiš plán, dotčené soubory a předpoklady.
2. Implementuj nejmenší funkční změnu. Dodrž stávající styl a názvosloví; nevytvářej prázdné vrstvy dopředu. Nové závislosti mimo schválený stack vyžadují souhlas.
3. Přidej/aktualizuj relevantní testy a dokumentaci. Ověř lint, testy, migrace, případně audit a skutečný endpoint. Uveď přesné příkazy a výsledky; pokud nelze spustit, přiznej to.
4. Zkontroluj diff, secrets, nechtěné soubory a regresi. Předlož shrnutí změn, důvody, otevřené body a návrh commit message. Commit/push pouze na výslovný pokyn nebo podle předem schváleného workflow; žádný force push, reset --hard či destruktivní mazání bez souhlasu.
5. Vysvětli nový PHP koncept krátce s analogií C#/ASP.NET Core. Majitel musí být schopen změny obhájit.
6. Po každé sekci uveď změněné soubory a stručně vysvětli změny. Při uzavření každé vlny přidej na konec odpovědi uživateli také bodový seznam všech kroků dané vlny v pořadí podle plánu. U každého kroku uveď číslo, krátký název a výsledek. Odložené nebo nedokončené kroky výslovně označ.

## 3. Backend pravidla

- PHP 8.x, Slim 4, PSR-7/PSR-15, PHP-DI, PDO, Phinx, Respect/Validation, Monolog/PSR-3, Symfony YAML, phpdotenv, OpenAPI/Swagger, PHPUnit. Přesné verze podle lockfile a kompatibility. Nepoužívej `--ignore-platform-reqs`, nevypínej bezpečnostní audit kvůli instalaci.
- Nové PHP soubory `declare(strict_types=1);`, PSR-4 autoload dle skutečného composer.json, srozumitelné názvy, explicitní typy argumentů a návratových hodnot, constructor DI. PSR-12 styl jako doporučení. Readonly Options pro konfiguraci. Preferuj malé třídy s konkrétní odpovědností, nepřidávej interface ke každé třídě bez důvodu.
- Modulární monolit Auth/Users/Books, společná infrastruktura. Controller: HTTP/DTO/response; validator: vstupy; service: use case a transakce; repository: parametrizované PDO dotazy a mapování. Žádné SQL v controlleru, žádný HTTP request v repository. Vlastní chyby mapuj centrálně na Problem Details RFC 9457.
- API JSON camelCase, DB snake_case, `/api`, UUID string, UTC ISO 8601. Chybný JSON 400, validace 422, duplicita 409, auth 401/403. Dodrž schválené kontrakty; dodrž rating a JSON import dle API_DESIGN.md.
- Konfigurace přes YAML + env override a DI, ne hardcoded secrets. `public/` je jediný document root. Produkční debug vypnutý. Loguj strukturovaně přes LoggerInterface; žádná hesla, hashe, tokeny, cookies, auth headers ani raw body.

## 4. DB a security – nepřekročitelné hranice

- Pouze MariaDB/Phinx, žádná ruční změna schématu mimo migrace. UUID v7; konkrétní mapping ověřit. Parametrizované SQL; dynamické sloupce/řazení pouze allowlist. FK, unique a transakce podle DATA_MODEL.md. Duplicitní knihy musí odmítnout DB i při souběhu.
- Hash hesel Argon2id, automatický salt, bez pepperu. Výchozí admin pouze při startu po migracích; idempotentně a atomicky, ne přepis hesla. Heslo z runtime secretu.
- Opaque access/refresh: nezávislé random_bytes(32), hex pro klienta, binární SHA-256 v DB. Access dle D-39, refresh HttpOnly cookie, Secure mimo lokální HTTP; absolutní relace 8 h, access max 15 min i konec relace. Revokace a rotace dle modelu. Neimplementuj souběh refreshů/CSRF/rate limiting svévolně; nejprve použij schválený security kontrakt. Reuse revokace se musí skutečně commitnout.
- Backend vynucuje autentizaci všech zápisů. CORS jen explicitní origins, bez wildcard s credentials, preflight před auth, hlavičky i u chyb. CSRF řešit samostatně. Anotace plain text, bez HTML. Žádné tajné hodnoty v URL, logu, Git nebo Docker image.
- Netestuj proti produkční DB ani proti neizolovaným účtům. Neprováděj destruktivní migrace na skutečných datech bez souhlasu.

## 5. Frontend a UX

- Vue 3, TypeScript, Vite, PrimeVue, SCSS, Vue Router, Pinia, Axios, vue-i18n. Nezaváděj další UI framework ani nepřepisuj stack.
- Jeden veřejný katalog, login modal, admin akce podmíněně, route-driven overlay Drawer, smart search a serverové stránkování. Srozumitelné loading/empty/error stavy, validace s konkrétní chybou, potvrzení destruktivních akcí. Přístupnost: popisky, klávesnice, focus, kontrast, sémantické HTML. Print CSS bez navigace/admin ovládání.
- D-39 povoluje v localStorage jen access token a expiraci. Refresh jen v HttpOnly cookie. Organizace klienta dle D-40. Souběžné refresh požadavky koordinovat dle SECURITY.md. 401/403 nezaměňovat. Žádný nekonečný retry. Backend je zdroj pravdy pro validaci a oprávnění.
- Renderovat uživatelský text bezpečně, ne raw HTML. Nezobrazovat stack trace ani interní secrets. `X-Request-ID` lze použít pro dohledání chyby.

## 6. Docker, CI a testování

- Build vs runtime: žádné secrets v Dockerfile ARG/ENV, COPY .env nebo image layers. `.env` mimo Git a build context, `.env.example` dokumentovaná šablona. Dočasné CI testovací hodnoty oddělené od produkce.
- Apache/PHP + MariaDB persistentní volume; DB healthcheck, Phinx migrace a init admina před Apache. Neopakovat bootstrap DB při každém requestu. Neodstraňovat volumes bez explicitního souhlasu. Podpora ARM64/AMD64, společný origin, Compose v backendu; konkrétní build contexts ověřit.
- Ke každé nové testovací třídě a testovací metodě v PHP přidej stručný anglický PHPDoc. Vysvětli účel testu a důvod důležitých okrajových případů.
- PHPUnit unit + integrační MariaDB. Testuj happy path i chybové stavy, race/rollback/duplicitní zápisy, autentizaci, expiraci/revokaci, opakovaný import a idempotentní start. Frontend testy a k6 dle kapacity; zátěž pouze na vlastní izolované prostředí.
- CI podle kapacity: reproducible install z lockfiles, build, testy, composer audit, npm audit pokud relevantní. Žádný CD. Bez používání produkčních secrets v PR. Neprohlašuj úspěšný build/test bez spuštění.

## 7. Definition of Done pro dílčí úkol

- Požadovaná funkcionalita funguje v domluveném prostředí nebo je přesně popsán blocker.
- Kontrakty, validace, bezpečnost a DB integrita dodrženy.
- Testy přidány a výsledky doloženy; dokumentace odpovídá realitě.
- Diff je malý, neobsahuje secrets ani nesouvisející refactoring; uživatel obdržel vysvětlení a další krok.

Tyto instrukce nepovolují obcházet oprávnění nástroje ani automaticky provádět externí akce. Pokud agent neumí AGENTS.md automaticky načíst, předej mu odkaz na soubor v zadání nebo jej nastav jako projektové instrukce podle konkrétního nástroje.

## Předávání kontextu
Po každém úkolu aktualizuj `docs/archive/DEVELOPMENT_STATUS.md`: změny, přesné výsledky příkazů, neověřené kroky, blockery a další slice. Nezapisuj secrets ani citlivé logy. Společné docs jsou v backendu, nevytvářej druhou autoritativní kopii. Pokud se dokumenty a kód rozcházejí, popiš konflikt.

Backendový agent: pracuj primárně v tomto repo. Frontend měň pouze na explicitní pokyn. Při Docker práci vysvětli každý krok, příkaz, vrstvy, sítě a volumes.

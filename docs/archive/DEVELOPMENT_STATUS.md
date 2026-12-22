# Stav vývoje backendu

17. 12. 2026 · Odevzdání 18. 12. 2026 · Vyhradit čas také na FileMaker.


## Úklid dokumentace, 18. 12. 2026

- Majitel odstranil `docs/DOCKER_3_3.md` a `docs/OPEN_QUESTIONS.md`. `DEVELOPMENT_STATUS.md` a `docs/ROADMAP.md` přesunuty do `docs/archive/` (ROADMAP obnoven z posledního commitu, protože byl smazán spolu s ostatními, a doplněn o vlnu 7 a export). Odkazy opraveny v README, AGENTS.md, DECISIONS, SECURITY, REQUIREMENTS, API_DESIGN a klientském docs/AGENTS.md; kontrola lokálních odkazů skriptem bez chyb v backendu.
## Vzorový katalog, 18. 12. 2026

- Jednorázově přes PHP CLI po omezení sandboxu mimo sandbox vloženy do místní library_dev první tři položky z examples/books.json pomocí BookWriteValidator a CatalogRepository v jedné transakci. Druhé připojení ověřilo všechny tři tituly a celkový počet 3. Bez změny aplikace a migrací. Zobrazení v klientu neověřeno. Při dalším importu vzorku očekávat tři duplicity.

## Export knih podle D-37, 18. 12. 2026

- Chráněný `GET /api/books/export`: `ExportBooksController` (filtr a řazení jako katalog, bez stránkování, octet-stream, `Content-Disposition: attachment; filename="books.json"`, `no-store`), `BookExporter` (obálka importu schemaVersion 1, kontrola počtu přes COUNT před načtením a velikosti po serializaci), `ExportLimitException` → 422 `EXPORT_LIMIT_EXCEEDED` v HttpErrorHandler, `CatalogRepository::count/forExport/orderBy` (allowlist řazení sdílen se seznamem). Capabilities `export.enabled: true`. Bez změny schématu a závislostí.
- Testy: nový `tests/Integration/ExportBooksTest.php` (hlavičky a formát, round-trip import = jen duplicity, oba limity bez přílohy, 401, validace). `composer test` 181 / 772; mimo sandbox `sh tests/Docker/migrations.sh mariadb:11.8` (integrace 78 / 1000), `sh tests/Docker/compose.sh` a `sh tests/Docker/stack.sh` (nově export přes Nginx a zpětný import 5 duplicit) prošly.
- Další krok: tlačítko exportu v klientu (Axios blob s Bearer, zpracování 422 EXPORT_LIMIT_EXCEEDED).

## Režim vývoje nezávislý na IDE, 18. 12. 2026

- `setup.sh --dev` je nový název lokálního režimu, `--ide` zůstává jako alias (i .run konfigurace přepnuta na `--dev`). README sekce 1 „Local development“ popisuje postup pro libovolný editor (PATH php, Xdebug, PHPUnit, DB klient), PhpStorm jen jako volitelný tip. Odstraněna duplicita podsekcí vlastní MariaDB a chyby 500 (chyba předchozího přeskládání) a rozdělené řádky v části Configuration and recovery. Soubor `.env.ide` ponechán (přejmenování by zasáhlo ConfigurationLoader).
- `sh -n`, `xmllint`, `git diff --check`, kontrola odkazů README OK; `composer test` 181 / 772; mimo sandbox `sh tests/Docker/setup.sh --dev` a `--backend` prošly; `sh setup.sh --dev --backend` vrátí usage.

## Zjednodušení spuštění a README podle režimů, 18. 12. 2026

- `setup.sh` má tři režimy: `--ide`, výchozí celá sestava a nový `--backend` (MariaDB + backend, Apache na 127.0.0.1:${APP_PORT:-8080} přes `docker/backend-port.yaml`, který vrací prázdný `AUTH_TRUSTED_ORIGIN`, takže development věří 8080 i Vite 10000). Při chybějícím klientovi se v terminálu nabídne `git clone https://github.com/sovistem/24u-library-client.git`, neinteraktivně chyba s návodem. `--ide` a `--backend` se vylučují.
- README přeskládáno: rychlý start (tabulka 4 režimů), 1 PhpStorm, 2 celá sestava, 3 jen backend v Dockeru, 4 vlastní Apache (pouze dokumentace, neověřeno), pak technické detaily a reference. Lokální odkazy ověřeny skriptem.
- Výsledky (mimo sandbox): `sh tests/Docker/setup.sh --backend` prošlo, `sh tests/Docker/setup.sh` prošlo, `sh tests/Docker/compose.sh` prošlo, `sh tests/Docker/stack.sh` prošlo; neinteraktivní `CLIENT_DIR=/nonexistent sh setup.sh` a `--ide --backend` skončily chybou s textem. Interaktivní klonování a režim 4 neověřeny.

## Vlna 7, kroky 7.2–7.10 – společné nasazení, 18. 12. 2026

- Klient již obsahoval Dockerfile (npm ci, build, Nginx) a docker/nginx.conf podle D-42; klientský repozitář beze změny. Backend: `docker/start.sh` (migrace, admin, exec Apache) jako CMD image, `compose.yaml` se službami mariadb/backend/frontend, sítěmi web a data, healthcheck backendu přes /api/statistics a frontendu přes Nginx, config.js z Compose `configs` podle `PUBLIC_ORIGIN`. `APP_PORT` nahradil `BACKEND_PORT` (i v .run konfiguraci), nové `PUBLIC_ORIGIN` a `CLIENT_DIR` v .env.example. `setup.sh` ověří klon klienta, startuje všechny tři služby a čeká přes Nginx; po odebrání hesla recreatuje backend i frontend (Nginx resolvuje backend jen při startu). Testy jen backendu publikují port přes `docker/backend-port.yaml` (APP_PORT=0).
- Nový `tests/Docker/stack.sh` (16 kontrol přes Nginx) prošel mimo sandbox. Produkce s HTTP originem správně odmítla start (LoginOptions vyžaduje HTTPS), test proto běží v development; produkce s HTTPS zůstává v compose.sh.
- Výsledky: `composer test` OK (181 / 772); `sh tests/Docker/setup.sh` prošlo (čistá instalace přes tři kontejnery, restart, heslo zachováno); `sh tests/Docker/setup.sh --ide` prošlo; `sh tests/Docker/migrations.sh mariadb:11.8` exit 0; `sh tests/Docker/compose.sh` prošlo; `sh -n` skriptů a `git diff --check` prošly. Ponechány testovací svazky library-setup-*, library-stack-*, library-test-*.
- Neověřeno: čistý `git clone` klienta (použit stávající checkout), přihlášení v prohlížeči přes UI, ARM64/AMD64 cross build. Klientský README (tabulka režimů) a krok 9.9 klientského plánu stále zmiňují Apache – sladit v klientu na pokyn.

## Krok 7.1 – architektura tří kontejnerů, 18. 12. 2026

- Schválené D-42 nahrazuje původní společný Apache image. Nginx obslouží Vue a předá API backendu Apache/PHP, který se připojí k MariaDB. DECISIONS, ROADMAP, OPEN_QUESTIONS (I-07), SECURITY a README rozlišují cílovou sestavu od současného běhu. Bez změny kódu, kontejnerů a klientského repozitáře.
- V sourozeneckém klientu ověřeny package-lock.json, skript build, Vue Router v history režimu, public/config.js a apiOrigin bez /api. Klientský README a krok 9.9 klientského plánu dosud uvádějí kopírování dist do Apache. Před implementací 7.2 sladit s D-42 a ověřit čisté sestavení klienta. Dokončení všech obrazovek pro 7.1 nebylo nutné.
- `DB_NAME=library_test DB_USERNAME=test_user DB_PASSWORD=synthetic DB_ROOT_PASSWORD=synthetic_root docker compose --env-file /dev/null config --services` vypsalo dnešní služby mariadb a backend. Python (pathlib a re) ověřil 55 lokálních odkazů v upravených dokumentech, cíle D-42 a kroky 7.1–7.10. `git diff --check` i `git diff --cached --check` prošly. Jen dokumentace, aplikační testy ani společný build nebyly spuštěny. Další krok 7.2 je Dockerfile klienta.

## Samostatná MariaDB pro IDE, 18. 12. 2026

- Podle volby majitele vznikla v samostatném kontejneru MariaDB 11.0.2 na 127.0.0.1:3306 databáze library_dev a aplikační účet s oprávněními omezenými na tuto databázi. Původní databáze beze změny. Mimo sandbox po omezení Dockeru prošly `vendor/bin/phinx migrate -e development --no-interaction` (6 migrací), `php bin/initialize.php` a `docker compose stop mariadb` pro původní projektový kontejner. Po zastavení ověřeno přes PDO SELECT DATABASE(), počty migrací a přihlašovacích záznamů (6 a 1) a přes curl GET /api/health, /api/statistics, /api/books a /api/books/print na localhost:8080 (vše 200). Samostatný kontejner nadále publikuje port na všech rozhraních, doporučeno zvážit omezení na loopback.
- ConfigurationLoader v development použije 5 DB hodnot z volitelného .env.ide. Nastavení procesu má přednost. Soubor s právy 600 ignoruje Git i Docker build, přidána .env.ide.example a postup v README. Při jeho přítomnosti `sh setup.sh --ide` přeskočí Compose. Bez něj používá původní postup.
- `composer test` prošlo (181 / 772). Mimo sandbox `sh tests/Docker/setup.sh --ide && vendor/bin/phpunit tests/Http --fail-on-all-issues` ověřilo oba režimy v izolované kopii a HTTP (6 / 137), volume library-setup-cd3674a1c5_database ponecháno. `sh -n setup.sh`, `sh -n tests/Docker/setup.sh`, `php -l src/Configuration/ConfigurationLoader.php`, `php -l tests/Unit/Configuration/ConfigurationLoaderTest.php`, `git diff --check` a `git diff --cached --check` prošly. Připojení v okně Database PhpStormu nebylo změněno ani ověřeno. Další krok je kontrola přihlášení z klienta.

## Oprava připojení místního PHP k MariaDB v Dockeru, 18. 12. 2026

- Běžící `php -S localhost:8080 -t public` nepoužívalo setup.sh. Health vracel 200, knihy a statistiky 500. PDO přes localhost skončilo chybou 2002 kvůli chybějícímu socketu. Na TCP portu 3306 běžela jiná instance bez tabulek aplikace. Ta zůstala beze změny.
- Po omezení sandboxem mimo sandbox `docker compose start mariadb` spustilo původní projektový kontejner. `docker compose port mariadb 3306` vrátilo 127.0.0.1:53562. Na prázdné vývojové DB po kontrole SHOW TABLES proběhlo s DB_HOST=127.0.0.1, DB_PORT=53562 a APP_ENV=development `vendor/bin/phinx migrate -e development --no-interaction` (6 migrací) a `php bin/initialize.php` (exit 0). V lokálním ignorovaném .env upraveny jen DB_HOST a DB_PORT. README vysvětluje TCP a proměnlivý port.
- GET přes curl na localhost:8080 na /api/health, /api/statistics, /api/books a /api/books/print vrátily 200, detail neexistující knihy 404. Katalog prázdný. `git diff --check` a `git diff --cached --check` prošly. Přihlášení ani zápisy přes API nezkoušeny. Při dalším startu použít konfiguraci Library API (localhost 8080), která aktuální port získá automaticky.

## PhpStorm Run pro lokální API, 18. 12. 2026

- Sdílená konfigurace `.run/Library-API.run.xml` spouští přes /bin/sh skript setup.sh s volbou --ide a BACKEND_PORT=8080 v okně Run. README popisuje výběr konfigurace a zastavení serveru. Pro první interaktivní zadání hesla je stále potřeba terminál.
- PhpStorm přes `get_run_configurations` potvrdil načtení položky Library API (localhost 8080). Prošly `xmllint --noout .run/Library-API.run.xml`, `sh -n setup.sh`, `git diff --check`, `git diff --cached --check` i kontrola nového XML přes `git diff --no-index --check`.
- Po odmítnutí přístupu k Dockeru v sandboxu prošel mimo něj `sh tests/Docker/setup.sh --ide`. Izolovaná kopie na náhodném portu ověřila statistiky a OpenAPI. Testovací kontejnery a síť odstraněny, volume library-setup-e8e7d34299_database ponecháno. Přímý start přes Run na 8080 nad místní databází nebyl proveden. Další krok je vybrat konfiguraci v IDE.

## Souhrny na konci vývojových vln, 17. 12. 2026

- AGENTS.md v části 2 nově vyžaduje souhrn změněných souborů po každé sekci a při uzavření vlny také závěrečný bodový seznam kroků s čísly, názvy a výsledky. Odložené a nedokončené kroky se označí samostatně.
- `git diff --check` a `git diff --cached --check` prošly. Změna se týká jen pokynů a dokumentace, aplikační testy nebyly spuštěny. Pravidlo platí i pro další vlny.

## Vývojový klient na localhost:10000, 17. 12. 2026

- Vývojová konfigurace CORS a CSRF používá pro klienta `http://localhost:10000`. API a Swagger zůstávají na `http://localhost:8080`. Změna se týká pouze development. Aktualizovány README, DECISIONS, SECURITY a testy CORS, HTTP a konfigurace.
- `vendor/bin/yaml-lint config` ověřil všechny 4 soubory. `composer test` prošlo (179 testů / 761 kontrol). Sandbox zakázal naslouchání na loopbacku, mimo něj `vendor/bin/phpunit tests/Http --fail-on-all-issues` prošlo (6 / 137). `git diff --check` prošlo. Klient v IDE nebyl spouštěn. Zbývá ověřit přihlášení z běžícího klienta. Při použití Docker image je potřeba backend znovu sestavit.

## README a kontrola před commitem, 17. 12. 2026

- README obsahuje volbu režimu IDE/Docker, nastavení Shell Script v PhpStormu, kontrolu HTTP a DB po startu a seznam souborů pro předání. Opraven zastaralý stav implementace zápisů a importu. Žádné soubory nebyly odstraněny. Historický výklad docs/DOCKER_3_3.md je volitelný a README na něj stále odkazuje.
- `git status --short` a `git ls-files -o --exclude-standard` ukázaly 28 nových nesledovaných souborů včetně setup.sh, docker/import.ini, 15 zdrojových a 11 testovacích souborů. Před commitem ověřit jejich zařazení. `git check-ignore .env .idea/ .phpunit.cache/ vendor/` potvrdil všechna čtyři pravidla. Python (pathlib a re) ověřil 53 lokálních odkazů v Markdownu kořene a docs, žádný chybějící cíl.
- `composer test` prošlo (178 testů / 759 kontrol), stejně jako `sh -n setup.sh`, `sh -n tests/Docker/setup.sh`, `git diff --check` a `git diff --cached --check`. Pouze dokumentace. GUI IDE neověřeno, Docker testy z předchozího kroku neopakovány. Další krok je kontrola obsahu commitu a čistých klonů obou repozitářů.

## Předání backendu – rychlé spuštění z IDE a Dockeru, 17. 12. 2026

- Nový `setup.sh` vytváří chybějící .env s oprávněním 600 a oddělenými náhodnými hesly DB. Existující soubor zachová. Při prvním spuštění lze heslo admina zadat skrytě, případně předat přes prostředí. Volba `--admin` opakuje výzvu. Docker sestaví image, použije stávající migrace a inicializaci a skript kontroluje statistiky přes HTTP. Po použití hesla znovu vytvoří backend bez něj.
- `sh setup.sh --ide` instaluje lokální vendor včetně PHPUnit, použije místní Composer nebo dočasný Composer z image composer:2, spouští MariaDB na náhodném portu loopbacku, Phinx, inicializátor a místní vývojový PHP server. README obsahuje postup pro PhpStorm, ROADMAP stav ověření. V API_DESIGN opraven zastaralý výčet OpenAPI, který po 6.11 ještě označoval statistiky za plánované.
- Sandbox odmítl Docker. Mimo sandbox prošlo `sh tests/Docker/setup.sh` v čisté kopii bez .env a vendor, včetně ověření práv, odstranění inicializačního hesla z konfigurace běžícího kontejneru, restartu a zachování přihlašovacích údajů. `sh tests/Docker/setup.sh --ide` prošlo s Composerem i s PATH bez Composeru. Ověřeno HTTP statistik a OpenAPI a přítomnost PHPUnit. Kontejnery a sítě odstraněny. Ponechána testovací volumes library-setup-{4801a8bd8d,5444326d0b,46e6fade83,e7776c6ba4,ae897788a3}_database.
- `composer test` 178 testů / 759 kontrol. Prošly `sh -n setup.sh`, `sh -n tests/Docker/setup.sh`, `git diff --check`, `git diff --cached --check` i kontrola obou nových souborů přes `git diff --no-index --check`. Samostatně přes expect ověřeno skryté zadání, odmítnutí různých hesel a opakování s --admin se simulovaným Dockerem a curl. GUI PhpStormu a debugger neověřeny. Beze změny aplikačního kódu či schématu. Před předáním zbývá ověřit čisté klony obou repozitářů včetně klienta a společný origin.

## Krok 6.11 – veřejný GET /api/statistics, 17. 12. 2026

- Routes zpřístupňuje novou akci CatalogController bez přihlášení. CatalogRepository počítá všechny řádky knih jedním COUNT(*). Odpověď obsahuje pouze celočíselné totalBooks. OpenAPI, README, API_DESIGN, DECISIONS a ROADMAP odpovídají D-38. Beze změn schématu a závislostí.
- `composer test` prošlo (178 testů / 759 kontrol). Po odmítnutí přístupu k Dockeru v sandboxu mimo sandbox prošlo `sh tests/Docker/migrations.sh mariadb:11.8 && vendor/bin/phpunit tests/Http --fail-on-all-issues && sh tests/Docker/compose.sh`. MariaDB na tmpfs, migrate → rollback → migrate, integrace 73 / 980, HTTP 6 / 137, celkem 257 / 1876. CatalogTest ověřil prázdný katalog, dvě vydání, nezávislost na filtru a stránce i pokles po smazání. Apache vrátil 0 před zápisy a 1 006 po restartu. Kontejnery a sítě odstraněny, volume library-test-b84327b695_database ponecháno.
- `find bin public src tests database/migrations -name '*.php' -print0 | xargs -0 -n 1 php -l` 108 souborů bez chyb. `sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` prošly. Vlna 6 hotová. Další krok podle ROADMAP je integrace klienta včetně panelu „Knih celkem“ na domovské stránce. Frontend v této sekci nezměněn a neověřen.

## Krok 6.10 – souhrnná kontrola administrátorských endpointů, 17. 12. 2026

- Nové BookAdministrationTest a tests/Support/bookWrite.php ověřují oprávnění pro přidání, import, editaci a smazání, obsah logů a souběh PUT/PUT, DELETE/DELETE a PUT/DELETE. Dva procesy spouštějí Slim nad stejným řádkem. MariaDB potvrzuje souběh přes PROCESSLIST. Každý PUT při dvojí úpravě vrací vlastní verzi, poslední zápis vítězí. Smazanou knihu PUT neobnoví. Kontrola rout a OpenAPI nevyžádala změnu aplikace, schématu ani závislostí. Aktualizovány README, SECURITY a ROADMAP.
- `composer test` prošlo (177 testů / 755 kontrol). Sandbox odmítl přístup k Dockeru. Mimo sandbox prošlo `sh tests/Docker/migrations.sh mariadb:11.8` (tmpfs, migrate → rollback → migrate, integrace 72 / 972) a `vendor/bin/phpunit tests/Http --fail-on-all-issues && sh tests/Docker/compose.sh` (HTTP 6 / 137, celkem 255 / 1864). Apache ověřil zápisy, opakování importu a mazání, import 1 000 knih při 5 MiB a restart. Testovací kontejnery a sítě odstraněny, volume library-test-cba2d5a980_database ponecháno.
- `find bin public src tests database/migrations -name '*.php' -print0 | xargs -0 -n 1 php -l` 108 souborů bez chyb. `git diff --check` a `git diff --cached --check` prošly, oba nové soubory zkontrolovány i přes `git diff --no-index --check`. Klient a HTTPS neověřeny. Další krok 6.11 – veřejný GET /api/statistics pro domovskou stránku.

## Krok 6.9 – fyzické smazání přes DELETE /api/books/{id}, 17. 12. 2026

- Routes chrání DeleteBookController přes AuthenticationMiddleware. Společný BookRequest kontroluje UUID v7. CatalogRepository maže jediným parametrizovaným DELETE podle ID. BookService loguje ID knihy a uživatele pouze po skutečném smazání. Úspěch 204 bez těla, chybějící přístup 401, neplatné nebo již smazané ID 404 NOT_FOUND (pracovní volba I-02). Aktualizovány OpenAPI, API_DESIGN, README a ROADMAP.
- `composer test` prošlo (177 testů / 755 kontrol, Composer bez zápisu do cache). Po odmítnutí přístupu k Dockeru v sandboxu mimo sandbox `sh tests/Docker/migrations.sh mariadb:11.8 && vendor/bin/phpunit tests/Http --fail-on-all-issues && sh tests/Docker/compose.sh` prošlo. Dočasná MariaDB na tmpfs, migrate → rollback → migrate, integrace 67 / 850, HTTP 6 / 137, celkem 250 / 1742. DeleteBookTest ověřil stav druhým spojením, ochranu jiného vydání, opakování, logování a autentizaci. Ověřen CORS preflight a OpenAPI.
- Apache na samostatné instanci Compose vrátil 204 s prázdným tělem a při opakovaném DELETE i následném GET 404. Po restartu ověřena absence smazané knihy i zachování všech 1 006 očekávaných titulů. Kontejnery a sítě odstraněny, volume library-test-d83042a51a_database ponecháno.
- `find bin public src tests database/migrations -name '*.php' -print0 | xargs -0 -n 1 php -l` 106 souborů bez chyb. `sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` prošly. Bez změny DB schématu či závislostí. Potvrzovací dialog ve frontendu a souběh dvou DELETE neověřeny. Další krok 6.10 – souhrnná kontrola administrátorských endpointů.

## Krok 6.8 – editace přes PUT /api/books/{id}, 17. 12. 2026

- Routes a UpdateBookController vyžadují Bearer. BookRequest sdílí ověření UUID s CatalogController a čtení JSON s CreateBookController. BookService, BookWrite a CatalogRepository zajišťují úplnou náhradu v transakci se SELECT FOR UPDATE, společné mapování konfliktu uq_books_identity a logování změn po commitu. Pracovní volba pro opakovaný PUT se stejnými hodnotami zachovává updatedAt. ID a createdAt se nemění. README, API_DESIGN a ROADMAP aktualizovány.
- `composer test` prošlo (176 / 749 včetně OpenAPI). První integrační běh odhalil rozdíl mezi float 5.0 z repository a JSON číslem 5. UpdateBookTest nyní porovnává serializovaný detail s výsledkem druhého spojení a ověřuje i opakované uložení pěti hvězdiček. Po odmítnutí Dockeru v sandboxu mimo sandbox `sh tests/Docker/migrations.sh mariadb:11.8 && vendor/bin/phpunit tests/Http --fail-on-all-issues && sh tests/Docker/compose.sh` prošlo, integrace 64 / 809 a HTTP 5 / 128, celkem 245 testů / 1686 kontrol. Izolovaná MariaDB na tmpfs, migrate → rollback → migrate, případy 200, 400, 401, 404, 409, 415 a 422.
- Compose ověřil přes Apache vytvoření, editaci, opakovaný PUT, shodu s veřejným detailem a zachování upraveného názvu po restartu. Regrese importu prošla. Kontejnery a sítě odstraněny, testovací volume library-test-d05f128a68_database ponecháno.
- `find bin public src tests database/migrations -name '*.php' -print0 | xargs -0 -n 1 php -l` 104 souborů bez chyb. `sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` prošly. Bez změny DB schématu nebo závislostí. Formulář ve frontendu a souběh dvou PUT neověřeny. Verze formuláře se nekontroluje, pozdější zápis může přepsat předchozí. Další krok 6.9 – chráněné DELETE /api/books/{id}.

## Krok 6.7 – souhrnné ověření importu, 17. 12. 2026

- ImportBooksTest a tests/Support/importBooks.php synchronizují dva procesy PHP před třetím zápisem přes chráněnou routu ve Slimu. Překryv dávek dal dvě odpovědi 200 a pět uložených knih ze šesti položek. Obrácené pořadí klíčů vyvolalo skutečný deadlock MariaDB, odpovědi 200 a 503 a zachování pouze vítězné dávky včetně kontroly prvního zápisu. Žádné simulované výjimky v těchto dvou testech. Monolog TestHandler ověřil souhrn po úspěchu, absenci souhrnu při chybě a absenci testovaných tokenů, názvu souboru a obsahu knih. README, API_DESIGN a ROADMAP aktualizovány. Aplikace, DB schéma a závislosti beze změn.
- `composer test` 175 testů / 742 kontrol, z toho `vendor/bin/phpunit --filter BookImport --fail-on-all-issues` 16 / 140. Po odmítnutí přístupu k Dockeru v sandboxu mimo sandbox `sh tests/Docker/migrations.sh mariadb:11.8 && vendor/bin/phpunit tests/Http --fail-on-all-issues` prošlo. Integrace 59 / 690, HTTP 5 / 128, celkem 239 / 1560. Druhý běh `sh tests/Docker/migrations.sh mariadb:11.8 && docker build -t library-backend:6.7 . && sh tests/Docker/smoke.sh library-backend:6.7` také prošel, včetně deadlocku a 413 nad limitem 7 MiB v Apache. Migrace, rollback a opakovaná migrace na izolované MariaDB na tmpfs.
- `sh tests/Docker/compose.sh` prošlo mimo sandbox. Pět knih z examples/books.json, při opakování pět duplicit. Autentizovaný multipart přes Apache odmítl 1 001 položek (422), 5 MiB + 1 bajt i 6 MiB + 1 bajt (413). Přesně 1 000 různých knih v souboru 5 242 880 bajtů (anotace po 5 000 znacích, doplněno mezerami) vloženo za 3 830,4 ms. Jedno lokální měření od sestavení multipart požadavku po dekódování odpovědi, bez generování dat a startu Dockeru. Ověřeno všech 1 006 titulů po restartu. Kontejnery a sítě odstraněny, testovací volume library-test-b0f55a5628_database ponecháno.
- `find bin public src tests database/migrations -name '*.php' -print0 | xargs -0 -n 1 php -l` 101 souborů bez chyb. `sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` prošly. Bez blokujících otázek. Neověřen import z frontendového formuláře a výkon v produkci. Backendový import P0 uzavřen, následuje 6.8 – chráněná editace PUT /api/books/{id} (P1).

## Krok 6.6 – transakční POST /api/books/import, 17. 12. 2026

- Routes a ImportBooksController připojují AuthenticationMiddleware a BookImportUpload. BookService zpracuje validní kandidáty v jedné transakci na sdíleném PDO. Přeskakuje pouze DuplicateBookException z CatalogRepository. Souhrn s chybami vrací po commitu, loguje pouze počty a ID uživatele. ImportDeadlockException a HttpErrorHandler mapují chybu 1213 na 503 bez opakování. OpenAPI, README, API_DESIGN a ROADMAP aktualizovány.
- `composer test` prošlo (175 testů / 742 kontrol včetně OpenAPI). Po odmítnutí přístupu k Dockeru v sandboxu mimo sandbox `sh tests/Docker/migrations.sh mariadb:11.8 && vendor/bin/phpunit tests/Http --fail-on-all-issues` prošlo. Izolovaná MariaDB na tmpfs, migrate → rollback → migrate, 56 integrací / 647 kontrol, HTTP 5 / 128. Celkem 236 / 1517. ImportBooksTest ověřuje Bearer, prázdnou, neplatnou i smíšenou dávku, opakování a skutečný rollback první knihy při simulovaných chybách 1213 a 4025 u druhého zápisu. Uložený stav ověřen dalším spojením.
- `sh tests/Docker/compose.sh` mimo sandbox prošlo. Test vytvořil oddělenou síť, Apache a MariaDB s vlastním svazkem. Soubor examples/books.json přes multipart a skutečnou chráněnou cestu dvakrát, nejprve 5 nových knih, podruhé 5 duplicit. Po opětovném startu ověřeny všechny tituly včetně ručně přidané knihy. Kontejnery a sítě odstraněny, volume library-test-4cf4112b7c_database ponecháno.
- `find bin public src tests database/migrations -name '*.php' -print0 | xargs -0 -n 1 php -l` 100 souborů bez chyb. `sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` prošly. Bez změny schématu či závislostí. Další krok 6.7 – souhrnné testy importu a dokumentace. Souběžné dávky, skutečný deadlock, výkon 1 000 platných knih a frontend zatím neověřeny.

## Krok 6.5 – zpracování uploadu a validace JSON, 17. 12. 2026

- BookImportUpload ověřuje multipart/form-data, jeden soubor file v PSR-7, chyby PHP a skutečně čtené bajty. HttpErrorHandler vrací pro 413 PAYLOAD_TOO_LARGE. BookImportValidator odděluje chyby obálky od chyb jednotlivých knih. ValidatedBookImport uchovává platné BookWrite s původními indexy a chyby neplatných knih. Bez zápisu či odstraňování duplicit. README, API_DESIGN a ROADMAP aktualizovány.
- `vendor/bin/phpunit --filter BookImport --fail-on-all-issues` 16 testů / 140 kontrol v BookImportValidatorTest a BookImportUploadTest, zahrnuto v `composer test` (174 / 737). Po omezení Dockeru v sandboxu mimo sandbox `sh tests/Docker/migrations.sh mariadb:11.8 && vendor/bin/phpunit tests/Http --fail-on-all-issues && docker build -t library-backend:6.5 . && sh tests/Docker/smoke.sh library-backend:6.5` prošlo. MariaDB na tmpfs, migrate → rollback → migrate, integrace 51 / 607, HTTP 5 / 128, celkem 230 / 1472. Apache 413 nad 7 MiB.
- Navíc jednorázový test `curl -F` přes dočasnou cestu /probe.php v kontejneru library-backend:6.5 na loopbacku bez DB. Testovací kód pouze v běžícím kontejneru, odstraněn s kontejnerem. Soubor examples/books.json s MIME text/plain 5/5 platných, vadný JSON 400, verze 2 a 1 001 položek 422, přesně 5 MiB 200, 5 MiB + 1 bajt i 6 MiB + 1 bajt 413.
- `find bin public src tests database/migrations -name '*.php' -print0 | xargs -0 -n 1 php -l` 97 souborů bez chyb. `git diff --check` a `git diff --cached --check` prošly. Bez změny schématu či závislostí. Další krok 6.6 zapojí POST /api/books/import s AuthenticationMiddleware, transakci, souhrn a OpenAPI. Autentizace skutečného importu, souběh a rollback dávky zatím neověřeny.

## Krok 6.4 – konfigurace limitů a GET /api/capabilities, 17. 12. 2026

- ImportOptions, Configuration, ConfigurationLoader a ContainerFactory načítají oba limity z YAML přes PHP-DI. Povolené rozsahy jsou 1 až 5 242 880 bajtů a 1 až 1 000 položek. Routes a CapabilitiesController zpřístupňují pouze limity a export.enabled=false i bez DB a autentizace. OpenAPI, testovací konfigurace, testy konfigurace, Slimu a OpenAPI aktualizovány.
- .dockerignore a Dockerfile přidávají docker/import.ini do runtime vrstvy. PHP 6M pro soubor a 8M pro POST. V docker/apache.conf původní LocationMatch propustil při testu 7 MiB + 1 bajt do Slimu (405). Po kontrole původní cesty přes THE_REQUEST funguje limit i při přesměrování na index.php. `docker build -t library-backend:6.4 . && sh tests/Docker/smoke.sh library-backend:6.4` po opravě prošlo mimo sandbox, Apache 413, PHP limity i veřejná odpověď bez DB ověřeny v dočasném kontejneru bez volume.
- `composer test` 158 testů / 597 kontrol. Po omezení portů a Dockeru v sandboxu mimo sandbox `vendor/bin/phpunit tests/Http --fail-on-all-issues && sh tests/Docker/migrations.sh mariadb:11.8` prošlo, HTTP 5 / 128, integrace 51 / 607, celkem 214 / 1332. Izolovaná MariaDB na tmpfs, migrate → rollback → migrate, kontejnery a síť odstraněny.
- `find bin public src tests database/migrations -name '*.php' -print0 | xargs -0 -n 1 php -l` 92 souborů bez chyb. `sh -n tests/Docker/smoke.sh`, `git diff --check` a `git diff --cached --check` prošly. README, API_DESIGN, DECISIONS (D-38), UX_DESIGN a ROADMAP zachycují aktuální kontrakty a plán 6.11 pro statistický panel na domovské stránce. Frontend a statistiky bez implementace. Další krok 6.5 zahrnuje upload, kontrolu velikosti skutečného souboru a validaci JSON. Multipart import zatím neověřen.

## Krok 6.3 – příprava JSON importu dokončena, 17. 12. 2026

- I-03 uzavřena ve všech šesti bodech. DECISIONS.md obsahuje závazné D-37 a upřesněné D-28. API_DESIGN.md sjednocuje multipart import, odpovědi a export UTF-8 JSON jako přílohu application/octet-stream se jménem books.json. Původní širší pracovní příklad capabilities nahradil schválený minimální formát. OPEN_QUESTIONS.md eviduje uzavření, ROADMAP.md pořadí 6.1–6.10.
- Další krok 6.4 zahrnuje načtení import.maxFileSizeBytes a import.maxItems z YAML, limity PHP a Apache a GET /api/capabilities. Import ani volitelný export zatím nejsou implementovány.
- Pouze dokumentace. Kontrola příkladů JSON a shody limitů s YAML přes Python, `git diff --check` a `git diff --cached --check` prošly. PHP testy a migrace nebyly opakovány. Skutečné chování přenosu a limitů se ověří při implementaci.

## Krok 6.2 – POST /api/books, 17. 12. 2026

- Routes chrání vytvoření knihy přes AuthenticationMiddleware. CreateBookController používá BookWriteValidator z 6.1, BookService generuje UUID v7 a loguje ID knihy a uživatele. CatalogRepository používá parametrizovaný INSERT … RETURNING a společné mapování detailu. Pouze chyba MariaDB 1062 pro uq_books_identity se převádí na DuplicateBookException a 409 DUPLICATE_BOOK přes HttpErrorHandler. OpenAPI sdílí BookDetail s CatalogController, CORS zpřístupňuje Location. Aktualizovány README a API_DESIGN.
- `composer test` prošlo (149 testů / 570 kontrol). Kvůli omezení lokálních portů a Dockeru mimo sandbox `vendor/bin/phpunit tests/Http --fail-on-all-issues && sh tests/Docker/migrations.sh mariadb:11.8 && sh tests/Docker/compose.sh` prošlo. HTTP 5 / 128, integrace 51 / 607, celkem 205 / 1305. Izolovaná MariaDB na tmpfs, migrate → rollback → migrate, souběžný INSERT přes dvě spojení. Apache vytvořil knihu s Bearer tokenem, ověřil 201, Location, shodu s GET, 409 při opakování a zachování knihy po restartu. Kontejnery a sítě odstraněny, volume library-test-da1e201516_database ponecháno.
- `find bin public src tests database/migrations -name '*.php' -print0 | xargs -0 -n 1 php -l` 90 souborů bez chyb. `sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` prošly. Bez změny DB schématu nebo závislostí. Ověřeno přes Slim a Apache, bez testu ve frontendovém formuláři. Bez blokujících otázek. Další prioritou P0 je příprava JSON importu a ověření I-03.

## Krok 6.1 – společná validace knih, 17. 12. 2026

- `src/Books/BookWriteValidator.php` validuje jednu dekódovanou knihu pro vytvoření, plnou náhradu i import. Používá Respect/Validation 3.1.2 a stávající ValidationException. `src/Books/BookWrite.php` je neměnný výsledek. `docs/API_DESIGN.md` popisuje normalizaci, striktní typ roku a pracovní chybové kódy I-02.
- `vendor/bin/phpunit tests/Unit/Books/BookWriteValidatorTest.php --fail-on-all-issues` prošlo (9 testů / 71 kontrol včetně pěti knih z examples/books.json). Zahrnuto v `composer test` (148 / 562). `find src/Books tests/Unit/Books -name '*.php' -print0 | xargs -0 -n 1 php -l` prošlo pro 6 souborů.
- Po omezení Dockeru a lokálního serveru v sandboxu mimo sandbox prošlo `vendor/bin/phpunit tests/Http --fail-on-all-issues` (5 / 128) a `sh tests/Docker/migrations.sh mariadb:11.8` (46 / 547, MariaDB 11.8.10 na tmpfs, migrate → rollback → migrate, souběžná inicializace admina). Kontejnery a síť odstraněny. Celkem 199 testů / 1237 kontrol. `git diff --check` a `git diff --cached --check` prošly.
- Beze změny schématu a závislostí. Validátor je pokryt jednotkově. Napojení na HTTP a DB zatím není součástí 6.1. Bez blokujících otázek. Navazuje chráněné vytvoření knihy přes POST /api/books a zpracování duplicity.

## Krok 5.8 – souhrnná kontrola autentizace, 17. 12. 2026

- `public/index.php` a `src/Http/CorsMiddleware.php` přidávají no-store při selhání bootstrapu a auth preflightu. HttpServerTest před opravou reprodukoval obě chyby. LoginTest kontroluje aplikační logy a úklid 101 expirovaných pokusů ve dvou dávkách. LogoutTest ověřuje odhlášení po ztrátě odpovědi při rotaci. Aktualizovány SECURITY, OPEN_QUESTIONS a ROADMAP. Bez změny schématu, závislostí či frontendu.
- `composer validate` prošel s upozorněním na chybějící licenci. `composer audit --locked` bez bezpečnostních hlášení. `composer test` 139 testů / 491 kontrol. `vendor/bin/phpunit tests/Http && sh tests/Docker/migrations.sh mariadb:11.8 && sh tests/Docker/compose.sh` prošlo, HTTP 5 / 128, integrace 46 / 547, celkem 190 / 1166. MariaDB na tmpfs, migrate → rollback → migrate. Apache ověřil login → me → refresh → me → logout → me 401 a opakovaný start. Testovací volume library-test-3c2021e517_database ponecháno. Síť, lokální porty, Docker a Chrome vyžadovaly spuštění mimo sandbox.
- Chrome přes chrome-devtools-cli v izolovaném kontextu, dočasný Compose s `--env-file /dev/null`, tmpfs, development a náhodným loopback portem. Přímá volání ve dvou záložkách, login 200, HttpOnly cookie skrytá před JS, refresh a me 200, reload a refresh 200, logout 204 a refresh 401. Testovací záložky zavřeny, kontejnery a sítě odstraněny přes `compose down`. Neověřena fyzická přítomnost cookie po logoutu, HTTPS proxy a koordinace klienta při souběhu.
- `find bin public src database/migrations tests -name '*.php' -print0 | xargs -0 -n 1 php -l` 83 souborů bez chyb. `sh -n tests/Docker/compose.sh && sh -n tests/Docker/migrations.sh`, `git diff --check` a `git diff --cached --check` prošly. Další krok 6.1 – společná validace knih pro chráněné zápisy.

## Krok 5.7 – POST /api/auth/logout, 17. 12. 2026

- Routes a LogoutController s CsrfMiddleware a SessionService. BearerToken sdílí čtení volitelné hlavičky s AuthenticationMiddleware. TokenResponse sjednocuje vydání a smazání cookie. HttpErrorHandler vrací při konfliktu 409 AUTH_SESSION_CONFLICT. README, API_DESIGN a SECURITY aktualizovány. Bez změny DB schématu a závislostí.
- OpenApiDocumentGeneratorTest, LogoutTest a tests/Docker/compose.sh. `composer test` prošel (139 testů / 491 kontrol). Po odmítnutí přístupu k Dockeru v sandboxu mimo sandbox `sh tests/Docker/migrations.sh mariadb:11.8 && sh tests/Docker/compose.sh` prošlo. Izolovaná MariaDB na tmpfs, migrate → rollback → migrate, 43 integračních testů / 519 kontrol. Ověřen opakovaný logout, zachování druhé relace, Bearer při chybějící cookie a 403/409 beze změny. Apache login → me → refresh → me → logout 204 s Max-Age=0 → me 401. Kontejnery a sítě odstraněny, volume library-test-2241874b24_database ponecháno. Skutečná DB a .env beze změny.
- `find src tests -name '*.php' -print0 | xargs -0 -n 1 php -l` 75 souborů bez chyb. `sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` prošly. Smazání cookie v prohlížeči, koordinace záložek a HTTPS proxy neověřeny. Další krok 5.8 souhrnné bezpečnostní testy autentizace.

## Krok 5.6 – POST /api/auth/refresh, 17. 12. 2026

- Routes a RefreshController využívají CsrfMiddleware a SessionService. LoginController i refresh sdílejí TokenResponse a společné OpenAPI schéma. OpenApiDocumentGenerator načítá název cookie z LoginOptions. README, API_DESIGN a SECURITY aktualizovány. Bez změny schématu nebo závislostí.
- OpenApiDocumentGeneratorTest, RefreshTest a tests/Docker/compose.sh. `composer test` prošel (138 testů / 485 kontrol). Po odmítnutí přístupu k Dockeru v sandboxu mimo sandbox `sh tests/Docker/migrations.sh mariadb:11.8 && sh tests/Docker/compose.sh` prošlo. Izolovaná MariaDB na tmpfs, migrate → rollback → migrate, 40 integračních testů / 454 kontrol. Ověřená expirace, reuse s revokací, odmítnutí CSRF bez spotřeby tokenu. Apache login → me → refresh → me se starým access 401 a novým 200. Kontejnery a sítě odstraněny, volume library-test-397ae9f5b1_database ponecháno. Skutečný .env a databáze projektu beze změny.
- `find src tests -name '*.php' -print0 | xargs -0 -n 1 php -l` 72 souborů bez chyb. `sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` prošly. Cookie v prohlížeči, koordinace záložek a HTTPS proxy neověřeny. Další krok 5.7 POST /api/auth/logout.

## Krok 5.5 – autentizační middleware a GET /api/auth/me, 17. 12. 2026

- AuthenticationMiddleware používá SessionService a předává ID atributem PSR-7. BearerAuthenticationException a HttpErrorHandler vracejí 401 UNAUTHORIZED s WWW-Authenticate. Routes, MeController a AdminRepository poskytují čtyři profilová pole, no-store a OpenAPI bearerAuth. README, API_DESIGN a SECURITY aktualizovány. Bez změn schématu a závislostí.
- CurrentUserTest, OpenApiDocumentGeneratorTest a tests/Docker/compose.sh. `composer test` prošel (137 testů / 477 kontrol). Po odmítnutí přístupu k Dockeru v sandboxu mimo sandbox `sh tests/Docker/migrations.sh mariadb:11.8 && sh tests/Docker/compose.sh` prošlo. Izolovaná MariaDB na tmpfs, migrate → rollback → migrate, 36 integračních testů / 371 kontrol. Přes Apache úspěšně POST login → GET me s Bearer tokenem. Testovací kontejnery a sítě odstraněny, volume library-test-1fa9c77c78_database ponecháno. Skutečný .env a databáze projektu beze změny.
- `find src tests -name '*.php' -print0 | xargs -0 -n 1 php -l` 69 souborů bez chyb. `sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` prošly. Neověřen prohlížeč ani nasazení za HTTPS proxy. Bez blokérů. Další krok 5.6 POST /api/auth/refresh.

## Krok 5.4 – přihlášení, rate limiting a CSRF, 17. 12. 2026

- POST /api/auth/login a OpenAPI, LoginController, LoginInput, LoginService, CsrfMiddleware, LoginOptions a DI. AdminRepository ověřovací údaje a rehash, SessionService odstranění vlastní rezervace ve stejné transakci jako session, TokenPair zbývající čas. LoginAttemptRepository a LoginLimitException, šestá Phinx migrace login_attempts. HttpErrorHandler vrací Problem Details, Retry-After a no-store. Konfigurace YAML, .env.example, compose.yaml, README, API_DESIGN, SECURITY a DATA_MODEL. Produkční AUTH_TRUSTED_ORIGIN vyžaduje HTTPS, bez konfigurace je login uzavřený. Limiter čte REMOTE_ADDR, bez trusted proxy.
- Po přerušení zkontrolován pracovní strom a zopakována sada. `composer test` 136 testů / 472 kontrol. Po zamítnutí přístupu k portům a Dockeru v sandboxu mimo sandbox `vendor/bin/phpunit tests/Http && sh tests/Docker/migrations.sh mariadb:11.8 && sh tests/Docker/compose.sh` prošlo. HTTP 5 testů / 83 kontrol. Izolovaná MariaDB na tmpfs, migrate → rollback → migrate, 33 integračních testů / 299 kontrol. Souběžně pět 401 a jedna 429, 503 při nedostupném zámku, rollback při chybě zápisu relace. Compose ověřil skutečný POST přes Apache s produkční konfigurací a syntetickým originem, HTTP 200 a atributy cookie, restart bez secretu. Sítě a kontejnery odstraněny, testovací volume library-test-a7337fafb4_database ponecháno. Skutečný .env a databáze projektu beze změny.
- `find bin src database/migrations tests -name '*.php' -print0 | xargs -0 -n 1 php -l` 72 souborů bez chyb. `sh -n tests/Docker/migrations.sh && sh -n tests/Docker/compose.sh && git diff --check && git diff --cached --check` prošlo. Neověřen skutečný HTTPS provoz, cookie v prohlížeči a nasazení za proxy. Další krok 5.5 Bearer middleware a GET /api/auth/me.

## Krok 5.3 – tokeny a relace, 17. 12. 2026

- Všech šest bodů I-01 schváleno majitelem a uzavřeno jako D-36. Aktualizovány SECURITY, DECISIONS, OPEN_QUESTIONS, API_DESIGN, DATA_MODEL a README. Tabulka login_attempts je v návrhu modelu schválená pro krok 5.4, zatím bez migrace.
- Nové src/Auth/TokenPair.php, SessionRepository.php a SessionService.php. Vydání nezávislých tokenů, binární SHA-256, kontrola access, atomická náhrada relace, rotace s původním koncem, commit revokace při reuse a logout včetně konfliktu. MariaDB jako UTC hodiny. Bez nových závislostí či změn schématu.
- TokenPairTest, SessionServiceTest a tests/Support/refreshSession.php. `composer test` prošel (130 testů / 458 kontrol). `sh tests/Docker/migrations.sh mariadb:11.8` po zamítnutí Dockeru v sandboxu běžel mimo sandbox na dočasné MariaDB 11.8.10. První souběh selhal na výjimce v zamykacím dotazu. Po oddělení vyhledání ID od zámků prošlo 26 testů / 142 kontrol, po doplnění simulace selhání posledního INSERT finálně 27 / 148 včetně souběhu. Migrace, rollback, nové migrate a paralelní CLI inicializace prošly. Testovací kontejnery a sítě odstraněny.
- `find src/Auth tests/Unit/Auth tests/Integration/SessionServiceTest.php tests/Support/refreshSession.php -name '*.php' -exec php -l {} \;` (6 souborů), `git diff --check` a `git diff --cached --check` bez chyb. API autentizace, cookies, CSRF a prohlížeč nejsou v této sekci implementovány ani testovány. Dále 5.4 přihlášení včetně limiteru a ochrany CSRF.

## Krok 5.2 – návrh bezpečnostního kontraktu, 17. 12. 2026

- V docs/SECURITY.md šest bodů I-01 k rozhodnutí a plán testů. I-01 zůstává otevřená, zejména pomocná tabulka, limit a řešení konfliktů. Kód, konfigurace, API a DB v tomto kroku beze změny. Dev CORS zatím nevystavuje Retry-After, CSRF potřebuje důvěryhodné originy i při vypnutém CORS.
- `git diff --check` a `git diff --cached --check` bez chyb. Pouze návrh, bez nového běhu PHPUnit, migrací nebo prohlížeče. Po potvrzení sjednotit DECISIONS, OPEN_QUESTIONS, API_DESIGN, SECURITY a DATA_MODEL. Poté sekce 5.3 tokeny a relace.

## Krok 5.1 – inicializace správce, 17. 12. 2026

- CLI bin/initialize.php, AdminInitializer, AdminRepository, AdminOptions a ConfigurationLoader. YAML, .env.example, Dockerfile, .dockerignore, Compose a README. Po Phinx před Apache, UUID v7, Argon2id, MariaDB GET_LOCK podle databáze, oba zápisy v jedné transakci. Bez migrací navíc. Existující účet neměníme. Pracovní volba I-11 je admin / Library Admin. Jiný username, více účtů či chybějící credential zastaví inicializaci. Reset hesla není součástí CLI.
- ConfigurationLoaderTest a AdminInitializerTest. `composer test` 128 testů / 449 kontrol. `sh tests/Docker/migrations.sh mariadb:11.8 && sh tests/Docker/compose.sh` po zamítnutí přístupu k Dockeru v sandboxu prošly mimo sandbox. Migrované tmpfs, rollback migrací a nové migrate, 21 testů / 98 kontrol včetně simulovaného selhání druhého zápisu. Dva souběžné CLI procesy vytvořily jediný účet. Compose ověřil chybu CLI bez prvního hesla, start s heslem, ověření hashe, HTTP health a nový start bez secretu se zachováním účtu i knihy. Kontejnery a sítě odstraněny, volume library-test-3dbfaf95eb_database ponecháno.
- `find bin src tests -name '*.php' -exec php -l {} \;`, `sh -n tests/Docker/migrations.sh && sh -n tests/Docker/compose.sh`, `git diff --check` a `git diff --cached --check` bez chyb. Skutečný .env a projektová DB beze změny. AMD64 a přihlášení neověřeny. Další krok před auth je dořešit I-01 v SECURITY a OPEN_QUESTIONS. Správa knih až po autentizaci.

## Krok 4.3 – data pro tisk, 17. 12. 2026

- Routes, CatalogController a CatalogRepository pro veřejný GET /api/books/print. Sdílený filtr, řazení a mapování, bez COUNT, LIMIT a OFFSET. Případné page a pageSize se ignorují. README a API_DESIGN aktualizovány.
- CatalogTest ověřil shodu 101 výsledků se dvěma stránkami katalogu, prázdný tisk a 422. OpenApiDocumentGeneratorTest porovnává parametry a schéma. `composer test` prošel (126 testů / 444 kontrol). `sh tests/Docker/migrations.sh mariadb:11.8` po zamítnutí přístupu k Dockeru v sandboxu prošel mimo sandbox (migrate → rollback → migrate, 16 testů / 84 kontrol). Izolované tmpfs, Slim s MariaDB. `find src tests -name '*.php' -exec php -l {} \;` a `git diff --check` bez chyb.
- Backend vlny 4 dokončen. Síťový HTTP test tisku a tisk v prohlížeči neověřeny, frontend beze změn. Další krok 5.1 inicializace admina, před autentizací vyřešit I-01.

## Krok 4.2 – veřejný detail knihy, 17. 12. 2026

- Routes, CatalogController a CatalogRepository pro GET /api/books/{id}. Společné mapování a OpenAPI BookListItem, navíc anotace a UTC časy. Pracovní volba I-02 pro neplatné UUID v7 je 404 NOT_FOUND. README a API_DESIGN aktualizovány.
- CatalogTest a OpenApiDocumentGeneratorTest. `composer test` prošel (125 testů / 440 kontrol). `sh tests/Docker/migrations.sh mariadb:11.8` po zamítnutí přístupu k Dockeru v sandboxu prošel mimo sandbox (migrate → rollback → migrate, 14 testů / 75 kontrol). Izolované tmpfs, Slim s MariaDB, bez síťového HTTP testu detailu. `find src tests -name '*.php' -exec php -l {} \;` a `git diff --check` bez chyb.
- Bez blokérů. Další krok 4.3 tisk, statickou cestu /api/books/print zaregistrovat před /api/books/{id}.

## Krok 4.1 – veřejný seznam knih, 17. 12. 2026

- Routes a CatalogController včetně OpenAPI, CatalogQuery pro validaci, CatalogRepository pro PDO, ValidationException a HttpErrorHandler pro 422. README a API_DESIGN aktualizovány. Bez změny DB schématu. Pracovní volby I-08 podle API_DESIGN, otázka zůstává otevřená.
- CatalogQueryTest a CatalogTest. `composer test` prošel po opravě duplicitního importu (124 testů / 435 kontrol). `sh tests/Docker/migrations.sh mariadb:11.8` po zamítnutí přístupu k Dockeru v sandboxu prošel mimo sandbox (migrate → rollback → migrate, 12 testů / 57 kontrol). Izolované tmpfs, testy přes Slim s MariaDB, bez síťového HTTP testu katalogu. `find src tests -name '*.php' -exec php -l {} \;` a `git diff --check` bez chyb.
- Dále 4.2 detail knihy, následně tisk se stejným filtrem a řazením. Vlna 5 odložena.

## Krok 3.6 – databázová integrita, 17. 12. 2026

- Nové DatabaseIntegrityTest, IntegrationDatabase a insertDuplicate.php. PdoFactoryTest sdílí izolované připojení. tests/Docker/migrations.sh spouští i PHPUnit na migrované tmpfs DB přes náhodný lokální port. README a DATA_MODEL aktualizovány. Žádné změny migrací ani produkčního kódu.
- Mimo sandbox `sh tests/Docker/migrations.sh mariadb:latest` (lokální 11.0.2) a `sh tests/Docker/migrations.sh mariadb:11.8` (11.8.10) oba 6 → 1 → 6 tabulek, 10 testů / 42 kontrol na každém obrazu. Souběžné INSERT ve dvou PHP procesech, druhý odmítnut 1062. Testy bez projektové databáze nebo persistentních volumes.
- `composer test` 122 testů / 429 kontrol. `vendor/bin/phpunit tests/Integration` bez testovacího prostředí po opravě volání Assert::markTestSkipped přeskočil všech 10 testů. `sh -n tests/Docker/migrations.sh`, `find tests/Integration tests/Support -name '*.php' -exec php -l {} \;` (5 souborů), `git diff --check` a `git diff --cached --check` prošly. Index zachován, původní změna OPEN_QUESTIONS nedotčena.
- Vlna 3 dokončena na ARM64. AMD64, chybový start při selhání migrace a aplikační validace zatím neověřeny. Další krok 4.1 veřejný seznam knih podle API_DESIGN. Admin a auth v další vlně.

## Krok 3.5 – Phinx, 16. 12. 2026

- phinx.php sdílí konfiguraci a PDO s aplikací. Pět migrací v database/migrations, SQL pro MariaDB. Dockerfile a .dockerignore zahrnují migrace. Compose po healthchecku spustí Phinx 0.16.12 a při úspěchu Apache. Samostatný image nadále bez automatických migrací. README a DATA_MODEL aktualizovány.
- `sh tests/Docker/migrations.sh mariadb:latest` (lokální obraz 11.0.2-MariaDB-1:11.0.2+maria~ubu2204) a `sh tests/Docker/migrations.sh mariadb:11.8` (11.8.10) prošly. Izolované tmpfs, migrate → rollback na 0 → migrate, fyzicky 6 → 1 → 6 tabulek včetně phinxlog, status 5 up.
- `sh tests/Docker/compose.sh` s PHP 8.6.0 a MariaDB 11.8.10 prošel. Automatický start dvakrát, HTTP, PDO, stejný soubor InnoDB a zachovaná kniha. Docker testy mimo sandbox. Kontejnery a sítě odstraněny, volume library-test-a39d5b016c_database ponecháno. Skutečná data beze změny.
- `php -l phinx.php` a `find database/migrations -name '*.php' -exec php -l {} \;` prošlo 6 souborů. `composer test` 122 testů, 429 kontrol. `sh -n tests/Docker/migrations.sh && sh -n tests/Docker/compose.sh && docker compose config -q`, `git diff --check` a `git diff --cached --check` prošly. Git index zachován.
- Dále 3.6 ověřit zejména UUID round-trip, chování collation, souběh a hranice složeného UNIQUE, rating a FK cascade. Selhání migrace při startu nebylo simulováno. Admin, AMD64, frontend zatím neověřeny.

## Krok 3.4 – Compose a sjednocení PHP, 16. 12. 2026

- Export vysvětlení 3.3 v docs/DOCKER_3_3.md, aktuální ukázky PHP 8.6. Dockerfile sjednocen s lokálním PHP. Nové compose.yaml a tests/Docker/compose.sh, upraveny .env.example a README. Skutečný .env a Git index beze změny. Index stále obsahuje Dockerfile s 8.5, oba shell testy jsou nesledované.
- `php -v` 8.6.0, `docker compose version` v5.6.1. `docker pull php:8.6-apache && docker pull mariadb:11.8` prošlo. `docker build -t library-backend:3.3 . && sh tests/Docker/smoke.sh` prošlo na PHP 8.6.0 aarch64, health OK a pět cest 404.
- `sh tests/Docker/compose.sh` první pokus skončil při validaci před vytvořením služeb. Po izolaci negativního testu do podprocesu prošel celý běh. Testuje chybějící DB_ROOT_PASSWORD, start s healthcheckem, HTTP, PDO přes PHP-DI, oddělení root proměnných a stejný soubor ibdata1 po down/up. MariaDB 11.8.10. Docker mimo sandbox. Testovací kontejnery a síť odstraněny, volume library-test-c2db80abc0_database zachováno.
- `docker compose config -q` prošlo i lokálně, skutečné účty ke spuštění nepoužity. `sh -n tests/Docker/compose.sh && sh -n tests/Docker/smoke.sh`, `composer test` (122 testů, 429 kontrol), `git diff --check` a `git diff --cached --check` prošly.
- Dále 3.5 Phinx. MariaDB 11.8 a lokální port 8080 jsou pracovní volby. I-05 a I-07 zůstávají otevřené. AMD64, migrace, uchování aplikačních řádků, admin bootstrap, frontend a HTTPS zatím neověřeny.

## Krok 3.3 – Apache/PHP v Dockeru, 16. 12. 2026

- Nové Dockerfile, .dockerignore, docker/apache.conf a tests/Docker/smoke.sh. README popisuje sestavení a lokální spuštění. Index s předchozími změnami zůstal beze změny.
- Docker mimo sandbox. `docker build -t library-backend:3.3 .` prošel dvakrát, po doplnění ServerName bez varování AH00558, `apache2ctl configtest` Syntax OK. Composer instalace z locku a kontrola platformy bez dev balíčků prošly.
- `sh -n tests/Docker/smoke.sh` prošel. `sh tests/Docker/smoke.sh` prošel dvakrát na PHP 8.5.13 aarch64. Health vrátil očekávaný JSON, pět cest 404, pdo_mysql a Argon2id dostupné, bez .env, PHPUnit a Composeru. Testovací kontejnery zastaveny. Lokální image zůstává.
- `composer test` prošel (122 testů, 429 kontrol). `git diff --check` a `git diff --cached --check` bez chyb.
- AMD64 neověřeno. Další krok 3.4 Compose s MariaDB, healthcheck, síť a persistentní volume. Migrace, admin bootstrap a frontend zatím nejsou součástí image.

## Krok 3.2 – povinné DB_NAME, 16. 12. 2026

- Schválená varianta B. Loader vyžaduje DB_NAME z procesu nebo .env, bez náhradní hodnoty z YAML. Aktualizovány šablona, testy, README, DECISIONS a I-07. Skutečný .env a Git index beze změn.
- `composer test` prošel (122 testů, 429 kontrol). `vendor/bin/phpunit tests/Http --fail-on-all-issues` v sandboxu 4 selhání kvůli blokovanému portu, mimo sandbox prošlo (4 testy, 71 kontrol).
- `vendor/bin/yaml-lint config` prošel (4 soubory). Prošly `php -l src/Configuration/ConfigurationLoader.php`, `php -l tests/Unit/Configuration/ConfigurationLoaderTest.php`, `php -l tests/Http/HttpServerTest.php`, `git diff --check` a `git diff --cached --check`.
- Lokální načtení konfigurace bez připojení k DB vrátilo OK. Příkaz `php -r 'require "vendor/autoload.php"; try { (new Library\Configuration\ConfigurationLoader(getcwd()))->load(); echo "OK\n"; } catch (Throwable) { exit(1); }'`.
- Další krok 3.3 Dockerfile pro Apache/PHP. Compose a mapování MARIADB_DATABASE až v 3.4. Docker, DB a migrace v tomto kroku neověřeny.

## Doplnění 3.1 – dokumentace testů, 16. 12. 2026

- AGENTS.md vyžaduje anglický PHPDoc pro nové testovací třídy a metody. Doplněny komentáře v DatabaseOptionsTest a PdoFactoryTest. Index zachován.
- `php -l tests/Integration/PdoFactoryTest.php`, `php -l tests/Unit/Configuration/DatabaseOptionsTest.php`, `composer test` (121 testů, 421 kontrol), `git diff --check` a `git diff --cached --check` prošly. Integrační test po změně komentářů znovu nespuštěn. Dále 3.2, I-07 a DB_NAME.

## Krok 3.1 – PDO, 16. 12. 2026

- DatabaseOptions sestavuje DSN, PHP-DI vytváří PDO na vyžádání přes PdoFactory. Unit testy a samostatný integrační test, postup v README.
- `composer test` prošel (121 testů, 421 kontrol). `find src tests public -name '*.php' -exec php -l {} \;` prošlo 38 souborů. `git diff --check` bez chyb.
- Mimo sandbox dočasný Docker s tmpfs podle README (při běhu smyčka {1..30} bez explicitního ukončení při timeoutu). Lokální mariadb:latest, klient 11.0.2 aarch64. Po třech neúspěšných kontrolách během startu DB připravena. `LIBRARY_TEST_DB_PORT=$(docker port "$id" 3306/tcp | cut -d: -f2) vendor/bin/phpunit tests/Integration --fail-on-skipped` prošel (1 test, 4 kontroly). Kontejner zastaven přes trap.
- Dále I-07, zejména zdroj DB_NAME pro Compose. Verze image pro nasazení zůstává otevřená. Apache, Compose, persistence, Phinx, HTTP a čistá instalace v tomto kroku neověřeny.

## Krok 2.8 – vlna 2 dokončena v pracovním stromu, 16. 12. 2026

- Nový tests/Http/HttpServerTest.php spouští pro každý test lokální PHP server na automaticky přiděleném portu. Kopie public/index.php, odkazy na config a vendor, syntetické údaje bez projektového .env a DB. Development preflight, health, 405, ID, OpenAPI a UI soubory, production health a 404 bez CORS, neplatné prostředí 500. README doplňuje router a samostatný příkaz. Aplikační kód beze změny.
- PHP 8.6.0. `composer test` a `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues` oba 116 testů a 412 kontrol. `vendor/bin/phpunit tests/Http --fail-on-all-issues` 4 testy a 71 kontrol. Sandbox blokoval otevření portu, ověřeno mimo sandbox. Výchozí suite zůstává bez síťového serveru.
- `find src tests public -name '*.php' -exec php -l {} \;` prošlo 36 souborů. `vendor/bin/yaml-lint config` 4 platné soubory. `composer check-platform-reqs --lock` prošel. `composer validate` platný soubor s upozorněním na neuvedenou licenci. `composer audit --locked` po blokaci DNS v sandboxu mimo sandbox bez hlášených zranitelností. `git diff --check` a `git diff --cached --check` bez chyb.
- Nevytvořen commit, index nezměněn. Pozor na kombinaci staged, unstaged a nesledovaných souborů vlny 2 včetně tests/Http/. Samotný index není celý funkční stav. Při předání vždy uvádět nové, upravené a odstraněné soubory daného kroku.
- Dále vlna 3 – Docker Compose, Apache/PHP a MariaDB, před propojením konfigurace dořešit I-07 včetně DB_NAME. Čistá instalace, Docker, migrace, DB a frontend neověřeny. Prohlížeč v tomto kroku znovu netestován. Harmonogram v ROADMAP je původní plán, katalog ani auth dosud nejsou hotové.

## Krok 2.7 – 16. 12. 2026

- CorsOptions, validace YAML, PHP-DI, CorsMiddleware a README. Pořadí request logging → CORS → error middleware → routing. Development povoluje http://localhost:5173, credentials, čtení X-Request-ID i u chyb a odeslání navržené X-CSRF-Protection. Kontrola CSRF až s auth. Preflight končí 204, při odmítnutí bez povolujících hlaviček. Production/testing vypnuto.
- `composer test` a `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues` oba 116 testů a 412 kontrol. `vendor/bin/phpunit --filter CorsMiddlewareTest --fail-on-all-issues` 6 testů a 51 kontrol. `find src tests public -name '*.php' -exec php -l {} \;` prošlo 35 souborů. `vendor/bin/yaml-lint config` 4 platné soubory. `git diff --check` a `git diff --cached --check` bez chyb.
- `php -S 127.0.0.1:18745 -t public public/index.php` s izolovanými syntetickými údaji a APP_ENV development a production, Python http.client. GET /api/health 200 a GET /missing 404 v obou, CORS pouze ve vývoji. OPTIONS /api/health ve vývoji 204 s povolením pro port 5173, 204 bez povolení pro 5174. V produkci oba 405 bez CORS. Servery ukončeny. 500 v paměti Slimu. Prohlížeč, Docker a DB neověřeny.
- Dále 2.8 HTTP testy a dokumentace. Zachovat rozpracovaný strom včetně nesledovaných souborů, index nezměněn.

## Krok 2.6 – 16. 12. 2026

- HttpErrorHandler vrací Problem Details pro výjimky ve Slimu s requestId a zachovává Allow pro 405. Opraven rozpor s API_DESIGN – původní test i Slim odhalovaly při debug detaily výjimky. Chybný OPTIONS už nemění status na 200. Bootstrap 500 má code, stále bez ID. README a docs/API_DESIGN.md popisují pracovní kódy (I-02 otevřené). Doménové chyby a validační pole přidávat s konkrétními endpointy. Idempotency Key odložen.
- `composer test` a `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues` oba 103 testů, 344 kontrol. `vendor/bin/phpunit --filter ApplicationFactoryTest --fail-on-all-issues` 5 testů, 37 kontrol. Po opravě statické closure v testu bez varování. 500 z controlleru ověřena v paměti.
- `find src tests public -name '*.php' -exec php -l {} \;` prošlo 32 souborů. `vendor/bin/yaml-lint config` 4 platné soubory. `git diff --check` a `git diff --cached --check` bez chyb.
- `php -S 127.0.0.1:18745 -t public public/index.php` s APP_ENV=production a izolovanými syntetickými údaji. Přes Python http.client s Accept text/html ověřeno GET /api/health 200 JSON, GET /missing 404, POST a OPTIONS /api/health 405 s Allow GET, chyby application/problem+json, shoda ID v logu a hlavičce i těle chyby. Server ukončen. `APP_ENV=invalid php public/index.php` očekávaný exit 1 a obecné JSON tělo 500.
- Další krok 2.7 CORS, poté 2.8 HTTP testy a dokumentace. Docker, DB a čistá instalace neověřeny. Index zachován, stále pozor na nesledované soubory včetně src/Logging/.

## Krok 2.5 – 16. 12. 2026

- RequestLoggingMiddleware obaluje Slim ErrorMiddleware. UUID v7 je v atributu requestId a hlavičce X-Request-ID. Potvrzeno majitelem – server vždy ignoruje příchozí ID včetně platného UUID v7. Doplněn test hlavičky i logu. LoggingOptions a loader načítají tři přepínače logging.request popsané v README. Info souhrn měří durationMs přes hrtime, výjimky mají samostatný notice/error záznam.
- `composer test` a `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues` oba 102 testů, 319 kontrol, vše prošlo. Pokryta shoda ID pro 200/404/500 a vynechání syntetických citlivých dat.
- `find src tests public -name '*.php' -exec php -l {} \;` bez chyb, `vendor/bin/yaml-lint config` 4 platné soubory. `git diff --check` a `git diff --cached --check` bez chyb.
- Po ukončení serveru v sandboxu ověřeno mimo sandbox přes `php -S 127.0.0.1:18745 -t public public/index.php` s APP_ENV=production a syntetickou konfigurací DB. Python http.client GET /api/health 200 a /missing 404, obě ID odpovídala JSON logům. 500 pouze v paměti. Bootstrap před Slimem bez ID. Docker, DB a čistá instalace neověřeny.
- Dále 2.6 Problem Details, použít atribut requestId. Zachovat rozpracovaný strom včetně nesledovaných souborů, index nezměněn.

## Historické předání po kroku 2.4

- **Pokračovat ve stejné pracovní složce.** `git status --short --branch` ukazuje na větvi master kombinaci změn v indexu, mimo index a mimo evidenci Gitu. `git log -1 --oneline` končí na `9758b02` (vlna 1). Samotný klon ani index neobsahují celou vlnu 2. Zachovat zejména nové soubory v `resources/swagger/`, `src/Logging/`, `src/OpenApi/`, obě nové Options, SwaggerController a testy. Bez pokynu neměnit index ani necommitovat.
- Začít v `AGENTS.md`, projít předepsané dokumenty a zkontrolovat pracovní strom včetně `git ls-files --others --exclude-standard`. Starší záznamy níže popisují stav v době jednotlivých kroků. Kód, PHPDoc a README anglicky, vysvětlení stručně česky s analogií k C#.
- **Příští krok na pokyn uživatele je 2.5 – Request ID a měření doby požadavku.** Volby `logging.request.enabled`, `includeDuration` a `includeRequestId` už jsou v `config/appsettings.yaml`, zatím se nenačítají. Navázat na ConfigurationLoader, LoggingOptions, `src/Bootstrap/ApplicationFactory.php` a `src/Logging/HttpErrorHandler.php`. Ověřit shodu X-Request-ID s logem pro 200, 404 i 500, pořadí middleware ve Slimu a vynechání citlivých údajů. Pravidlo pro ID dodané klientem zatím není rozhodnuté.
- Dále 2.6 Problem Details, 2.7 CORS, 2.8 HTTP testy a dokumentace. Ve vlně 3 dořešit DB_NAME s Dockerem a MariaDB. Kvůli termínu držet infrastrukturu v dohodnutém rozsahu a upřednostnit funkční katalog před volitelnými rozšířeními.

### Kontrola při předání

- Změněn pouze tento dokument. Na PHP 8.6.0 prošly `composer test` a `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues`, každý běh 98 testů a 277 kontrol.
- `find src tests public -name '*.php' -exec php -l {} \;` prošel pro 31 souborů, `vendor/bin/yaml-lint config` pro 4 soubory. `composer check-platform-reqs --lock` prošel. `composer validate` upozorňuje na chybějící licenci.
- `git diff --check` a `git diff --cached --check` bez chyb. `git check-ignore .env var/log/library.log` potvrdil ignorování obou cest. Čistá instalace, samostatný HTTP server a Docker nebyly při předání ověřeny.

## Aktuální stav

- V pracovním stromu jsou dokumenty revize 3 v `docs/`, ukázková data a schéma v `examples/`.
- Slim obsluhuje `GET /api/health` přes HealthController. Ověřeno přes HTTP po přesunu.
- Composer závislosti včetně PHP-DI, Symfony YAML, phpdotenv, Monologu, Phinx, Respect/Validation, swagger-php, PHPUnit a ramsey/uuid jsou lokálně instalované.
- HTTP bootstrap načítá konfiguraci a PHP-DI. I health vyžaduje DB_USERNAME a DB_PASSWORD, spojení s DB neotevírá. Docker, migrace, katalog, autentizace a import zatím chybí.

## Vlna 2, krok 2.4 – Monolog a LoggingOptions

- LoggingOptions a LoggerFactory registrují přes PHP-DI sdílený PSR-3 logger. UTC, text nebo JSON na stderr, volitelně denní rotace v ignorovaném var/log/. HttpErrorHandler zachovává odpovědi Slimu a loguje pevnou zprávu, HTTP status a třídu výjimky. 4xx notice, 5xx error. Testing má práh warning. Chyby před sestavením aplikace stále řeší public/index.php.
- `composer test` a `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues` prošly, pokaždé 98 testů a 277 kontrol. Pokrývají také neplatné volby, rotaci, výstup a vynechání citlivých údajů. `vendor/bin/phpunit --filter LoggerFactoryTest --fail-on-all-issues` prošel, 4 testy a 23 kontrol.
- `composer dump-autoload --optimize --strict-psr` prošel (4007 tříd). `find src tests public -name '*.php' -exec php -l {} \;` prošel pro 31 souborů, `vendor/bin/yaml-lint config` pro 4 soubory. `git check-ignore var/log/library-2026-12-16.log` potvrdil ignorování. `git diff --check` prošel.
- Kontrola Slimu v paměti s izolovanými údaji a projektovými YAML vrátila 200 a 404 ve všech prostředích. Pro 404 ověřen text v development, žádný záznam v testing a JSON v production.

```sh
php -r '
require "vendor/autoload.php";
$root = sys_get_temp_dir() . "/library-" . bin2hex(random_bytes(8));
mkdir($root, 0700);
symlink(getcwd() . "/config", "$root/config");
try {
    foreach (["development", "testing", "production"] as $env) {
        $loader = new Library\Configuration\ConfigurationLoader($root, [
            "APP_ENV" => $env, "DB_USERNAME" => "test_user", "DB_PASSWORD" => "synthetic"
        ]);
        $app = Library\Bootstrap\ApplicationFactory::fromConfiguration($loader->load());
        $requests = new Slim\Psr7\Factory\ServerRequestFactory();
        foreach (["health" => 200, "missing" => 404] as $route => $expected) {
            $response = $app->handle($requests->createServerRequest("GET", "/api/$route"));
            if ($response->getStatusCode() !== $expected) { exit(1); }
        }
        echo "$env OK\n";
    }
} finally {
    unlink("$root/config");
    rmdir($root);
}'
```

Samostatný HTTP server a Docker nebyly v tomto kroku ověřeny. Další krok 2.5 připojí logging.request, Request ID a měření doby požadavku.

## Vlna 2, krok 2.3 – OpenAPI a Swagger UI

- `composer require swagger-api/swagger-ui --no-interaction` přidal v5.36.0, žádné další aktualizace. Pro přístup na Packagist bylo potřeba povolit síť. `composer audit --locked` bez známých zranitelností, `composer validate` prošel s upozorněním na neuvedenou licenci.
- SwaggerOptions řídí čtyři routy. Výchozí development zapíná /api/swagger, /api/openapi.json a dvě lokální cesty CSS/JS. Testing a production je vypínají. OpenApiDocumentGenerator sestaví OpenAPI 3.1.0 na vyžádání z AppOptions a atributů OpenApi\Spec. HealthController popisuje getHealth.
- `composer test` a `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues` prošly, pokaždé 84 testů a 231 kontrol. `composer test -- --filter OpenApiDocumentGeneratorTest` 2 testy a 4 kontroly, `composer test -- --filter SwaggerControllerTest` 6 testů a 27 kontrol. V logu jsou očekávané 404.
- `composer dump-autoload --optimize --strict-psr` prošel (4003 tříd), `find src tests public -name '*.php' -exec php -l {} \;` prošel pro 27 souborů. `git diff --check` prošel.
- Po povolení lokálního portu spuštěn `php -S 127.0.0.1:18083 -t <temp>/public` s kopií index.php, odkazy na config a vendor a syntetickými údaji v development. Chrome DevTools ověřil UI, CSS, JS, JSON a Try it out → Execute na GET /api/health. Všech pět HTTP požadavků lokálních, stav 200, health vrátil {"status":"ok"}. Server ukončen. Po odstranění zastaralého setMode zůstal výstup generátoru identický.
- Další krok 2.4 je Monolog a LoggingOptions. Docker a reálná DB zatím neověřeny.

## Vlna 2, krok 2.2 – HTTP bootstrap

- ApplicationFactory::create() načítá konfiguraci, fromConfiguration() propojí ContainerFactory, Slim, Routes a middleware. Testy používají stejnou registraci rout. Debug řídí detaily chyb Slimu. public/index.php zachytí chybu sestavení před vznikem middleware, vrátí obecnou 500 a loguje třídu výjimky.
- `composer test` a `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues` prošly, pokaždé 74 testů a 192 kontrol. Tři očekávané 404 se vypisují do logu. `composer dump-autoload --optimize --strict-psr` prošel (3998 tříd). `find src tests public -name '*.php' -exec php -l {} \;` prošel pro 22 souborů. `git diff --check` prošel.
- Po povolení lokálního portu spustil Python v izolovaném projektu `php -S 127.0.0.1:18082 -t <temp>/public` s kopií index.php, odkazy na config a vendor a syntetickými údaji. Přes http.client při APP_ENV=production ověřeno GET /api/health 200 JSON, GET /api/missing 404 JSON bez výjimky, po vložení neplatného dočasného .env GET /api/health 500 application/problem+json bez detailů. Server ukončen. Skutečný .env ani DB neověřovány.
- Další krok 2.3 je OpenAPI a Swagger UI. Centrální Problem Details pro běžné HTTP chyby patří do 2.6. Společný zápis JSON zvážit s dalšími endpointy.

## Vlna 2, krok 2.1 – PHP-DI a HealthController

- ContainerFactory přijímá validovanou Configuration a registruje její instanci, Environment a všechny tři Options. V public/index.php zůstala registrace routy, odpověď vytváří HealthController. Composer autoload-dev mapuje Library\Tests na tests/.
- Testy ověřují identitu instancí, constructor injection, izolaci kontejnerů a odpověď Slimu s DI v testovací aplikaci. Běžící HTTP aplikace zatím vytváří Slim bez DI.
- `composer dump-autoload --optimize --strict-psr` prošel (3995 tříd). `composer validate` prošel s upozorněním na neuvedenou licenci. `composer test` i `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues` prošly (70 testů, 180 kontrol). `find src tests public -name '*.php' -exec php -l {} \;` prošel pro 19 souborů. `git diff --check` prošel.
- Sandbox zablokoval otevření portu. Po povolení proběhl lokální test přes `php -S 127.0.0.1:18081 -t public` a `curl --noproxy '*' -fsSi http://127.0.0.1:18081/api/health`. HTTP 200, application/json, `{"status":"ok"}`. Dočasný server ukončen.
- Další krok 2.2 je bootstrap a propojení Slimu s DI. Poté 2.3 OpenAPI a Swagger UI, 2.4 Monolog, 2.5 request ID a časování, 2.6 Problem Details, 2.7 CORS, 2.8 HTTP testy a dokumentace.

## Sjednocení výchozích hodnot DB

Development a testing dědí `localhost:3306` z appsettings.yaml. Produkce přepisuje pouze host na `mariadb`. Volitelné DB_HOST, DB_PORT a DB_NAME jsou popsány v README a odstraněny ze šablony .env.example. Zdroj DB_NAME pro Compose zůstává otevřený v I-07. Skutečný .env beze změny. `composer test` prošel (67 testů, 170 kontrol), `vendor/bin/yaml-lint config` prošel pro 4 soubory a `git diff --check` prošel. Další krok je PHP-DI.

## Změna lokální databáze po kroku 1.5

Uživatel změnil vývojové YAML na `localhost:3306`. README a komentáře v .env.example odpovídají. Dva původně selhávající testy nyní porovnávají šablonu s YAML a používají izolovaný port pro test priorit. `composer test` prošel (67 testů, 170 kontrol), `vendor/bin/yaml-lint config` prošel pro 4 soubory a `git diff --check` prošel. Připojení k DB zatím neověřeno. Další krok je PHP-DI.

## Vlna 1, krok 1.5 – testy a dokumentace

- Revize konfigurace dokončena. phpunit.xml nastavuje autoload, Unit a ignorovanou cache. Composer script test používá lokální PHPUnit. Anglické README popisuje konfiguraci, limity a příkazy. V .env.example jsou DB_HOST, DB_PORT a DB_NAME komentované, aby při změně prostředí nepřepisovaly YAML. Existující .env se nemění.
- ConfigurationLoaderTest nově ověřuje chybějící základní YAML, šablonu ve všech prostředích, prázdné heslo a getenv() v odděleném procesu. Kontrola globálních proměnných používá náhodný testovací klíč. Kopie YAML vyžadují všechny soubory.
- `composer test`, `vendor/bin/phpunit` a `vendor/bin/phpunit --order-by=random --random-seed=1612 --fail-on-all-issues` prošly, pokaždé 67 testů a 170 kontrol. První pokus s --random-order-seed upozornil na zastaralou volbu. `composer test -- --filter ConfigurationLoaderTest` prošel, 39 testů a 110 kontrol.
- `find src tests public -name '*.php' -exec php -l {} \;` prošel pro 13 souborů. `vendor/bin/yaml-lint config` prošel pro 4 soubory. `composer check-platform-reqs --lock` prošel. `composer validate` prošel s upozorněním na neuvedenou licenci.
- `git check-ignore .env .phpunit.cache/test-results` potvrdil obě výjimky. `git diff --check` prošel. `git diff --cached --check` stále hlásí původní koncovou mezeru v docs/DECISIONS.md na řádku 62. Index ponechán beze změn.
- Pokrytí scénářů zkontrolováno ručně. Procento pokrytí neměřeno, CLI nemá Xdebug ani PCOV. Čistá instalace, audit a DB integrace zůstávají neověřené.
- Další krok je vlna 2, propojení ConfigurationLoader a PHP-DI s bootstrapem, následně bezpečné chyby a logování.

## Vlna 1, krok 1.4 – typovaná konfigurace

- ConfigurationLoader::load() sestaví readonly Configuration s environment, app, database a tokens. Kontroluje povinné hodnoty a typy. Configuration odmítne produkční app.debug=true. loadSettings() zůstává pro samotné sloučené YAML.
- DB_HOST, DB_NAME a DB_PORT mají prioritu runtime > .env > YAML. Port z prostředí musí obsahovat jen číslice. DB_USERNAME a DB_PASSWORD jsou povinné z runtime nebo .env. DB_ROOT_PASSWORD a INITIAL_ADMIN_* nejsou součástí Options.
- `vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php tests` prošel, 61 testů, 150 kontrol. ConfigurationLoaderTest přidal 20 případů.
- `composer dump-autoload --optimize --strict-psr` prošel, 3984 tříd, bez zápisu do nedostupné Composer cache. `find src tests -name '*.php' -exec php -l {} \;` prošel pro 12 souborů. `git diff --check` prošel.
- Kontrola getenv() v odděleném procesu se syntetickými údaji bez projektového .env a DB spojení vrátila `development 3310 true`, `testing 3310 false`, `production 3310 false`.

```sh
php -r '
require "vendor/autoload.php";
$root = sys_get_temp_dir() . "/library-" . bin2hex(random_bytes(8));
mkdir($root, 0700);
symlink(getcwd() . "/config", "$root/config");
try {
    putenv("DB_USERNAME=test_user");
    putenv("DB_PASSWORD=synthetic");
    putenv("DB_HOST=test-db");
    putenv("DB_NAME=library_test");
    putenv("DB_PORT=3310");
    foreach (["development", "testing", "production"] as $env) {
        putenv("APP_ENV=$env");
        $config = (new Library\Configuration\ConfigurationLoader($root))->load();
        echo $config->environment->value, " ", $config->database->port, " ", json_encode($config->app->debug), PHP_EOL;
    }
} finally {
    unlink("$root/config");
    rmdir($root);
}'
```


## Vlna 1, krok 1.3 – načítání konfigurace

- ConfigurationLoader::loadSettings() vrací sloučené YAML jako pole. APP_ENV má prioritu runtime, lokální .env, production. Oba YAML soubory jsou povinné. Mapy se slučují rekurzivně, seznamy a skaláry se nahrazují. Prázdná mapa v config/appsettings.testing.yaml dědí základ. Sama nezajišťuje izolaci DB.
- ConfigurationLoaderTest přidal 13 případů. `vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php tests` prošel, celkem 41 testů a 96 kontrol. `find src tests -name '*.php' -exec php -l {} \;` prošel pro 11 souborů. `git diff --check` prošel.
- Kontrola skutečných YAML přes dočasný odkaz bez projektového .env a bez připojení k DB vrátila `development 127.0.0.1 3307 true`, `testing localhost 3306 false`, `production mariadb 3306 false`.

```sh
php -r '
require "vendor/autoload.php";
$root = sys_get_temp_dir() . "/library-" . bin2hex(random_bytes(8));
mkdir($root, 0700);
symlink(getcwd() . "/config", "$root/config");
try {
    foreach (["development", "testing", "production"] as $env) {
        putenv("APP_ENV=$env");
        $settings = (new Library\Configuration\ConfigurationLoader($root))->loadSettings();
        echo $env, " ", $settings["database"]["host"], " ", $settings["database"]["port"], " ", json_encode($settings["app"]["debug"]), PHP_EOL;
    }
} finally {
    unlink("$root/config");
    rmdir($root);
}'
```


## Vlna 1, krok 1.2 – typované Options

- V `src/Configuration/Options/` validují readonly konstruktory AppOptions (neprázdný název a verze, UTC), DatabaseOptions (mysql, utf8mb4, port 1–65535, neprázdné údaje) a TokenOptions (32 bajtů, access 1–900 s, relace 1–28800 s, access nejvýše po dobu relace).
- DB heslo zůstává soukromé, přístup přes `password()`. SensitiveParameter chrání argument ve stack trace. Konfiguraci nelogovat.
- Tři nové třídy testů v `tests/Unit/Configuration/`. `vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php tests` prošel, celkem 28 testů a 60 kontrol.
- `composer dump-autoload --optimize --strict-psr` prošel, 3983 tříd. `find src tests -name '*.php' -exec php -l {} \;` bez chyb v 10 souborech. `git diff --check` prošel.
- Kontrola názvů a hodnot přímo z YAML se syntetickým účtem vrátila `development UTC 3307 900` a `production UTC 3306 900`. Bez čtení .env a bez připojení k DB.

```sh
php -r '
require "vendor/autoload.php";
use Library\Configuration\Options\{AppOptions, DatabaseOptions, TokenOptions};
use Symfony\Component\Yaml\Yaml;
$base = Yaml::parseFile("config/appsettings.yaml");
foreach (["development", "production"] as $env) {
    $override = Yaml::parseFile("config/appsettings.$env.yaml");
    $app = new AppOptions(...array_replace($base["app"], $override["app"]));
    $db = new DatabaseOptions(...array_replace($base["database"], $override["database"]), username: "test_user", password: "synthetic");
    $tokens = new TokenOptions(...$base["auth"]["tokens"]);
    echo $env, " ", $app->timezone, " ", $db->port, " ", $tokens->accessTokenTtlSeconds, PHP_EOL;
}'
```


## Vlna 1, krok 1.1 – prostředí a názvy konfigurace

- Enum Environment v Library\Configuration podporuje development, testing a production. Metody parse() a tryParse() vracejí pro chybějící APP_ENV (null) Production. Prázdný nebo neznámý řetězec způsobí u parse() ConfigurationException, u tryParse() vrátí null. Enum, testovací třída a jednotlivé metody mají anglický PHPDoc.
- ConfigurationLoader dostal namespace Library\Configuration.
- AuthOptions přejmenována na TokenOptions. V PHP a YAML jsou sjednocené accessTokenTtlSeconds a sessionTtlSeconds, import používá maxFileSizeBytes.
- `composer dump-autoload --optimize --strict-psr` prošel, 3982 tříd.
- `find src tests -name '*.php' -exec php -l {} \;` prošel pro 6 souborů.
- Po změně metod prošly `php -l src/Configuration/Environment.php` a `php -l tests/Unit/Configuration/EnvironmentTest.php`.
- `vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php tests` prošel, 5 testů a 12 kontrol.
- `git diff --check` prošel. Git index ponechán beze změn.
- Kontrola názvů YAML vrátila 32, 900, 28800 a 5242880.

```sh
php -r 'require "vendor/autoload.php"; $settings = Symfony\Component\Yaml\Yaml::parseFile("config/appsettings.yaml"); $tokens = new Library\Configuration\Options\TokenOptions(...$settings["auth"]["tokens"]); var_dump($tokens, $settings["import"]["maxFileSizeBytes"]);'
```


## Předchozí ověření před přejmenováním AuthOptions

V `composer.json` mapuje PSR-4 prefix `Library\` na `src/`. AppOptions a AuthOptions byly přesunuty z `src/Configuration/` do `src/Configuration/Options/` podle stávajícího namespace. Git index zůstal beze změn.

- `composer show ramsey/uuid` potvrdil 4.10.0. Závislost přidal uživatel.
- `composer dump-autoload --optimize --strict-psr` prošel, 3979 tříd.
- `composer validate` prošel s upozorněním na neuvedenou licenci.
- `composer check-platform-reqs --lock` prošel na lokálním PHP 8.6.0. Dříve ověřeny také pdo_mysql a Argon2id.
- `php -l src/Configuration/Options/AppOptions.php` a `php -l src/Configuration/Options/AuthOptions.php` prošly.
- Následující příkaz vytvořil obě instance přes Composer a vypsal verzi UUID 7.

```sh
php -r 'require "vendor/autoload.php"; new Library\Configuration\Options\AppOptions(); new Library\Configuration\Options\AuthOptions(32, 900, 28800); echo Ramsey\Uuid\Uuid::uuid7()->getFields()->getVersion(), PHP_EOL;'
```

## Navržené další vlny

1. Načítání YAML a env, validace, readonly Options a první PHPUnit testy.
2. PHP-DI pro HTTP a CLI, bezpečné chyby, Monolog a request ID.
3. Docker Compose, Apache/PHP, MariaDB, PDO a Phinx. Ověřit UUID, collation, složený UNIQUE a rating.
4. Veřejný katalog, detail a tisk se společným filtrováním a řazením.
5. Inicializace admina a autentizace. Předem dořešit I-01 v `docs/OPEN_QUESTIONS.md`.
6. Přidání knihy a import se sdílenou validací, následně integrace UI a test čisté instalace.

Externí otázky jsou uzavřené. Zbývá ověřit čistou instalaci, Docker a frontend. Kód, komentáře a README psát anglicky, používat čitelné názvy a jednoduché postupy.

## Test cleanup – 20. 12. 2026

- `tests/Docker/compose.sh`, `stack.sh`, `setup.sh`: cleanup now runs `compose down -v --rmi local` (removes the test volume and built image). `KEEP_TEST_VOLUME=1` keeps the volume for debugging and prints its name.
- `tests/Docker/migrations.sh`: tmpfs DB, now also `--rmi local`.
- One-time cleanup: removed 36 orphaned `library-(test|setup|stack)-*_database` volumes (~5.9 GB) and 505 MB of build cache; the dev volume `24u-library-server_database` was kept.
- Verified: `sh tests/Docker/compose.sh` and `sh tests/Docker/stack.sh` → exit 0; afterwards no test volume, image (backend + frontend) or network remains. `setup.sh`, `migrations.sh` were only syntax-checked (`sh -n`) after the change, not run.
- Full stack (`docker compose up --build -d --wait`, dev `.env`): all three services healthy, only Nginx published on 127.0.0.1:8080. Found that `/api/openapi.json` returned the Nginx 404 because the regex static-file location took priority over `location /api/`. Fixed in the client `docker/nginx.conf` (`location ^~ /api/`) and added an `API path with extension` check to `tests/Docker/stack.sh`. Verified: `sh tests/Docker/stack.sh` → exit 0 including the new check; on the dev stack `/api/openapi.json` → 200 application/json.

## Readability refactor – 22. 12. 2026

- New `Library\Database\Transaction::run()` replaces hand-written begin/commit/rollback in `BookService` (update, import), `SessionService` and `AdminInitializer`.
- New `Library\Http\JsonResponse` (`write()`, `requireContentType()`) replaces repeated json_encode/Content-Type code in controllers, `TokenResponse`, `BookRequest`, `BookImportUpload`.
- `TokenPair::remainingSeconds()` (hrtime-based) replaced by `secondsUntil()`: plain difference from the DB-issued time. `expiresIn`/Max-Age may now be up to the request duration longer (sub-second in practice).
- `SessionService`: all expiry checks compare `DateTimeImmutable` (no string comparison); `logout()` documents its outcomes.
- `CatalogQuery`: `positiveInteger()` returns `?int` instead of the 0 sentinel; the offset overflow check is named and commented. Behaviour and error codes are unchanged.
- No API contract or schema change. Verified: `vendor/bin/phpunit` → OK (181 tests, 772 assertions, integration skipped); `sh tests/Docker/migrations.sh` → OK (78 integration tests, 1000 assertions). `tests/Docker/compose.sh`/`stack.sh` were not run.
- Follow-up (same day): `SessionService::logout()` split into `isExpired()` and `bearerBelongsToOtherSession()`; `CatalogRepository` page/print/export share one `select()` (filter + allowlisted order + ID tie-break) and `author()`/`rating()` mapping; `ConfigurationLoader` reads .env/YAML via one `readSources()` and moves `.env.ide` handling to `applyIdeOverrides()`. No behaviour change. Verified again: `vendor/bin/phpunit` → OK (181 tests, 772 assertions); `sh tests/Docker/migrations.sh` → OK (78 tests, 1000 assertions).
- Minor cleanup (same day): removed empty `src/Enums/`; `BookRequest::id()` moved to `Library\Http\BookId::fromRoute()`; shared OpenAPI query parameters (`search`, `sortBy`, `sortDirection`) defined once as components in `src/OpenApi/CatalogParameters.php` and referenced from list/print/export (generated document verified equivalent after resolving `$ref`s); timing comment in `LoginService::login()`. Verified: `vendor/bin/phpunit` → OK (181 tests, 772 assertions); `sh tests/Docker/migrations.sh` → OK (78 tests, 1000 assertions).
- Docker verification of the refactor: `sh tests/Docker/compose.sh` → exit 0 ("Compose smoke test passed", 1000-book import in 3575 ms through Apache); `sh tests/Docker/stack.sh` → exit 0 (19 checks ok, "Full stack through Nginx passed"). No test volumes left afterwards.

## Soft-reference cleanup – 22. 12. 2026

- `HttpErrorHandler` no longer derives codes from the URL path. `ApiProblemException(request, status, code)` carries LOGIN_FAILED (LoginController), CSRF_FAILED (CsrfMiddleware) and AUTH_SESSION_CONFLICT (LogoutController). A database failure during login is wrapped by `LoginService` in `LoginUnavailableException` → 503 SERVICE_UNAVAILABLE (logged exceptionType changes from PDOException to LoginUnavailableException; the PDOException is kept as `previous`).
- Single definitions: `Routes::AUTH_PATH`/`BOOKS_PATH` (routes, refresh-cookie Path, CORS, error handler, Location header); `RequestLoggingMiddleware::REQUEST_ID`/`LOG_CONTEXT`; `MariaDbError::DUPLICATE_KEY`/`DEADLOCK`; `CatalogRepository::IDENTITY_KEY`; enums `CatalogSort`, `SortDirection` used by `CatalogQuery`, `orderBy()` (exhaustive match) and the OpenAPI parameters.
- New `tests/Unit/Logging/HttpErrorHandlerTest.php` (3 tests). Public API unchanged; OpenAPI document verified equivalent.
- Verified: `vendor/bin/phpunit` → OK (184 tests, 775 assertions); `sh tests/Docker/migrations.sh` → OK (78 tests, 1000 assertions); `sh tests/Docker/compose.sh` → exit 0; `sh tests/Docker/stack.sh` → exit 0 (19 checks ok).

## PHPStan and validator rule – 22. 12. 2026

- Owner decisions: validator style 4A (keep Respect/Validation per D-21, documented rule in `BookWriteValidator`); PHPStan approved; phpcs declined.
- Added dev dependency `phpstan/phpstan` 2.4.1, `phpstan.neon` (level 5; src, tests, bin, public), `composer analyse`, README section. Not in the Docker image (`--no-dev`).
- Fixed all 22 initial findings without ignores or baseline: possibly undefined variables (`BookWriteValidator`, `BookAdministrationTest`, `$argv` in support scripts), `ConfigurationLoader::required()` type check via explicit `match` plus `@param 'string'|'int'|'bool'|'array'` (PHPStan now checks every call's type literal), `mergeSections()` iterates `get_object_vars()`, `LoginOptions` docblock matches the runtime check, `BookImportUpload` read loop restructured, test narrowing (`DI\Container`, `StreamHandler`), shared `tests/Support/UuidAssertions::assertVersion7()`.
- Verified: `composer analyse` → No errors; `vendor/bin/phpunit` → OK (184 tests, 775 assertions); `sh tests/Docker/migrations.sh` → OK (78 tests, 1000 assertions); `sh tests/Docker/compose.sh` → exit 0; `sh tests/Docker/stack.sh` → exit 0 (19 checks ok). The final UuidAssertions change was re-verified with phpstan, phpunit and migrations.sh only.
- Resolved below (was open): `composer audit` reported 5 advisories in slim/slim (high: XML body parsing DoS, GHSA-h797-3cr3-pc3x) and slim/psr7 (medium/low header and cookie issues), published 19–21 Dec 2026. Update needs owner approval.

## Security update – 22. 12. 2026

- Owner-approved: `slim/slim` 4.16.1 → 4.16.3, `slim/psr7` 1.8.2 → 1.9.0 (lockfile only; composer.json constraints unchanged). An incidental `sebastian/diff` patch bump was reverted to keep the diff minimal.
- Verified: `composer audit` → No security vulnerability advisories found; `composer analyse` → No errors; `vendor/bin/phpunit` → OK (184 tests, 775 assertions); `vendor/bin/phpunit tests/Http` → OK (6 tests, 137 assertions); `sh tests/Docker/migrations.sh` → OK (78 tests, 1000 assertions); `sh tests/Docker/compose.sh` → exit 0; `sh tests/Docker/stack.sh` → exit 0 (19 checks ok).

## Documentation review before commit – 22. 12. 2026

- Regression found and fixed: the earlier `TokenPair::secondsUntil()` simplification subtracted whole-second timestamps and could round a lifetime up by 1 s (e.g. 07:59:59.999999 → 08:00:00 gave 1), violating SECURITY.md "Max-Age zaokrouhlit dolů". Now rounds down via integer seconds with a microsecond borrow; new `TokenPairTest::testSecondsUntilRoundsDown`.
- Docs updated: README (request-ID attribute constant, how error codes are chosen and `ApiProblemException`, PHPStan in the stack list), API_DESIGN (expiresIn is 900 by default, rounded down from the DB issue time), DECISIONS revision 7 (D-21 clarification, new D-43 PHPStan).
- Verified: `composer analyse` → No errors; `vendor/bin/phpunit` → OK (185 tests, 780 assertions); `vendor/bin/phpunit tests/Http` → OK (6 tests); `sh tests/Docker/migrations.sh` → OK (78 tests, 1000 assertions); `sh tests/Docker/compose.sh` → exit 0; `sh tests/Docker/stack.sh` → exit 0 (19 checks ok); `composer audit` → no advisories.

## Check script – 22. 12. 2026

- `composer.json`: `"license": "proprietary"` (clears the `composer validate --strict` warning); new scripts `lint` (`php -l` over src, bin, public, tests) and `check` (validate → lint → analyse → test → audit). README documents `composer check`.
- Verified: `composer check` → valid, lint OK, PHPStan No errors, PHPUnit OK (185 tests, 780 assertions), no advisories; `composer lint` on a deliberately broken temporary file → exit 1 (file removed).
- Information only, not adopted: PHPStan level 8 reports 269 findings (103 src, 166 tests), mostly `PDOStatement|false`, untyped YAML values in `ConfigurationLoader` and missing array value types. D-43 (level 5) is unchanged.

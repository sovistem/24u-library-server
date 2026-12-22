# Library – registr technických rozhodnutí

Revize 7 | 22. 12. 2026. **Potvrzeno** = dohodnuto nebo vyžadováno; **Návrh** = dosud neschváleno; **Otevřeno** = vyžaduje rozhodnutí či odpověď. Schválený design není důkaz implementace. Původní návrhy SQLite, serverové session, samostatné entity autora a monorepa jsou překonány.

## 1. Stack, architektura a prostředí

| ID | Oblast | Řešení | Stav |
|---|---|---|---|
| D-01 | OS a IDE | macOS, PhpStorm backend, WebStorm frontend | Potvrzeno |
| D-02 | Backend | PHP 8.x (cílově 8.6.x, lokálně hlášeno 8.6.0), Slim 4, Slim PSR-7, Composer, PHP-DI | Potvrzeno; kompatibilitu všech balíčků ověřit |
| D-03 | DB | MariaDB, PDO/pdo_mysql, parametrizované dotazy | Potvrzeno |
| D-04 | Migrace | Phinx, bez ORM | Potvrzeno |
| D-05 | Frontend | Vue 3 + Vite + TypeScript, Vue Router, Pinia, Axios | Potvrzeno |
| D-06 | Styling | Vlastní SCSS; PrimeVue | Potvrzeno; Tailwind nezavádět bez potřeby |
| D-07 | Provoz | Docker Compose, Nginx/Vue, Apache/PHP a MariaDB, společný origin API a UI | Potvrzeno v D-42, implementace od 7.2 |
| D-08 | Git | Dva samostatné veřejné repozitáře, logické commity, nezávislé verze | Potvrzeno; Compose v backendu; koordinace verzí k ověření |
| D-09 | CI/CD | CI podle kapacity: build, testy, composer audit, npm audit (pokud npm); bez CD | Potvrzený směr, implementace otevřená |
| D-10 | Auth | Vlastní opaque access/refresh token pair, bez podpisu, absolutní expirace | Potvrzeno |
| D-11 | Tisk | CSS @media print a tisk prohlížeče | Potvrzeno |
| D-12 | Testy | PHPUnit unit a integrace s MariaDB, smoke testy; další testy podle kapacity | Potvrzeno; k6, Vitest/Playwright volitelně |
| D-13 | DB tooling | DataGrip | Potvrzeno |
| D-14 | API dokumentace | OpenAPI + Swagger UI, swagger-php jako zamýšlená knihovna | Potvrzeno; způsob integrace ověřit |
| D-15 | Architektura | Jednoduchý modulární monolit, vrstvy uvnitř modulů | Potvrzeno |
| D-16 | API | Contract-first návrh kontraktů, REST, OpenAPI | Potvrzeno |
| D-17 | Implementace | Vertical slices po malých celcích | Potvrzeno |
| D-18 | Transakce | Orchestrace v aplikační vrstvě | Potvrzeno |
| D-19 | Schéma | Změny výhradně Phinx migracemi | Potvrzeno |
| D-20 | Configuration & Metadata | YAML/Symfony YAML, PHP dotenv, typed readonly Options, CORS, metadata | Potvrzeno |
| D-21 | Validation | Respect/Validation, samostatné request validátory | Potvrzeno; 22. 12. 2026 upřesněno: Respect pro typy a délky, čisté PHP jen tam, kde Respect pravidlo nevyjádří (krok 0,5 u ratingu, konečná čísla, JSON objekt vs. pole) |
| D-22 | Logging | Monolog, PSR-3, Request ID, strukturované logy | Potvrzeno |
| D-23 | Secrets & Initialization | .env mimo Git, runtime env, GitHub Secrets/Variables, idempotentní inicializace admina | Potvrzeno |
| D-24 | Datový model | Pět tabulek, autor v knize, UUID v7, bez scheduleru | Potvrzeno; detail viz DATA_MODEL.md |

### Modulární monolit

Jedna PHP aplikace, jedna MariaDB, žádné microservices. Logické moduly `Users`, `Auth`, `Books`, společná infrastruktura a konfigurace. Návrh struktury (přizpůsobit existujícím souborům, bez zbytečných prázdných složek): `src/Auth/`, `src/Users/`, `src/Books/`, `src/Shared/`, `src/Configuration/`, `public/index.php`, `config/`, `tests/Unit/`, `tests/Integration/`, `bin/`, adresář migrací dle Phinx konfigurace. Namespace `Library\\` → `src/` je dosavadní návrh bootstrapu; ověřit skutečný composer.json. Controllers řeší HTTP, validátory vstupy, služby use cases a transakce, repositories PDO. DI composition root při bootstrapu. Nevytvářet abstrakce bez potřeby, event bus ani generické repository. PHP klasicky zpracovává jednotlivé requesty.

### Nasazení

Schválenou architekturu popisuje [D-42](#d-42). Zachovává dva repozitáře dle D-08, společný origin dle D-07 a podporu ARM64 i AMD64 jako cíl. Nativní Apache mimo Docker není požadován.

## 2. Datový model a duplicity

Viz `DATA_MODEL.md` (schválený logický model; přesný SQL/Phinx mapping se ověří). Autor je přímo v `books`, nepovinné given names reprezentované prázdným řetězcem. UNIQUE(title, author_given_names, author_family_name, publication_year). Normalizovat mezery, zachovat diakritiku, case-insensitive porovnání. Iniciály a složená/ jednoslovná jména jsou přípustná. Žádné automatické rozdělování volného textu bez schváleného importního pravidla. UUID v7 generované aplikací, v API standardní text. Nativní UUID v MariaDB a `ramsey/uuid` jsou implementační návrhy; ověřit Phinx, verze a mapping. Nepoužívat druhé numerické ID. Hodnocení je admin atribut, DECIMAL(2,1) NULL, 0,5–5 po 0,5.

## 3. Import/export

Import je povinný (P0). Export zůstává volitelný (P2) s potvrzeným formátem pro zpětný import. Závazná pravidla přenosu, validace, transakcí a limitů určuje D-37. Příklady požadavků a odpovědí jsou v API_DESIGN.md.

## 4. Bezpečnost a autentizace

- Jeden inicializovaný admin, žádná registrace, správa uživatelů, role, `can_manage_users`, `is_active`, OIDC ani externí identity. `users` a `user_credentials` jsou oddělené kvůli modulární hranici.
- Argon2id (`password_hash` / `password_verify`), automatický salt uvnitř hashe, žádný pepper. Ověřit podporu v PHP a Dockeru. Rehash podle potřeby; konkrétní parametry ověřit.
- Opaque tokeny generovat nezávisle pomocí `bin2hex(random_bytes(32))` (64 hex znaků; 256 bitů entropie); SHA-256 binární hash do DB, ne token samotný. Bez certifikátu, HMAC a digitálního podpisu.
- Access token 15 min v Pinia a localStorage dle D-39, refresh v HttpOnly cookie, Secure pro HTTPS, SameSite=Lax. Autentizační relace max. 8 h od loginu, absolutní expirace bez prodlužování. Access nesmí překročit expiraci relace. Konfigurovatelné TTL, bezpečné limity validovat.
- Každý login vytvoří novou relaci, současné relace povoleny. Při refreshi atomicky rotovat oba tokeny; access hash přepsat v relaci; spotřebované refresh hashe ponechat pro reuse detection. Při reuse aktivní relace revokovat celou relaci; logout pouze aktuální relaci. Kontrolovat stav relace při každém chráněném requestu. Viz SECURITY.md: událost storage dle D-39, Web Locks pro koordinaci. Detaily schváleny v I-01.
- Bez automatického úklidu/scheduleru. Expirace vždy vynucená nezávisle na fyzickém odstranění dat. Bez evidence IP/User-Agent/názvu zařízení v session modelu. Bez logování hesel, hashů, tokenů a cookies.
- HTTPS v produkci. Parametrizované SQL, serverová autorizace, žádné detaily výjimek v produkci. CORS není CSRF ochrana. XSS: neinterpretovat anotaci jako HTML. 

## 5. Konfigurace, secrets a inicializace (D-20, D-23)

`config/appsettings.yaml` + `config/appsettings.{environment}.yaml`, `APP_ENV` vybírá development/testing/production (výchozí production). Lokální `.env` přes phpdotenv; skutečné env mají přednost. Explicitní mapping env overrides, sloučení v paměti, validace při bootstrapu, typed readonly Options přes PHP-DI. Seznamy přepisovat jako celek (doporučený detail, ověřit); nedělat vlastní univerzální framework ani dynamický reload. Stejná konfigurace pro HTTP/CLI/migrace, secrets nevypisovat. Sekce `app`, `database`, `auth.tokens/password/cookies`, `cors`, `import`, `logging`, `swagger`, `initialization.admin`, případně `build`.

16. 12. 2026 schváleno pro I-07 – `DB_NAME` je povinné ve všech prostředích. Proměnná procesu má přednost před lokálním `.env`. YAML název databáze neposkytuje. Compose předá tutéž hodnotu aplikaci jako `DB_NAME` a při inicializaci MariaDB jako `MARIADB_DATABASE`. Host a port zůstávají v YAML s volitelným přepsáním přes prostředí.

Běžné YAML a `.env.example` do Git; `.env` a skutečné secrets mimo Git i build context/image. Lokální a cílový server vlastní env soubor, CI environment variables a GitHub Secrets/Variables podle potřeby, dočasná izolovaná testovací DB může použít nesenzitivní testovací hodnoty. Runtime konfiguraci negenerovat do fyzického appsettings. Build metadata (verze, SHA, build number/date) mohou být později generována do `build.yaml` v CI, bez secrets; konkrétní mechanismus návrh. SemVer, FE/BE nezávisle, základ backendu 0.1.0; `/api/info` návrh metadata endpointu, podrobnosti prostředí/sestavení nezveřejňovat v produkci. `/api/health` existuje.

Inicializace po migracích, mimo request: `initialization.admin.enabled`, username, givenNames/familyName; heslo v `INITIAL_ADMIN_PASSWORD`, nikdy v komentáři ani commitu. Vytvořit user a credentials v transakci, opakovaný start nepřepisuje heslo ani účet. Chybějící heslo při neexistujícím adminovi = srozumitelná chyba a stop startu. Po úspěšném založení lze secret odstranit a znovu vytvořit app kontejner. CLI `bin/initialize.php` je návrh názvu; ne tvrdit, že existuje. Přesná výchozí jména admina jsou návrh.

CORS konfigurovat (enabled, allowedOrigins/methods/headers, exposedHeaders, allowCredentials, maxAge). Produkce stejný origin = vypnuto, development explicitní origin `http://localhost:10000`. Bez wildcard s credentials, OPTIONS před auth, CORS i pro chyby, Vary: Origin, případná CSRF hlavička v allowlistu. `X-Request-ID` exposed header podle potřeby. Secure cookie nevypínat mimo lokální HTTP vývoj.

## 6. Validace, logování a API konvence

Respect/Validation pro typy, formáty, povinné hodnoty a délky. Business pravidla závislá na DB v aplikačních službách, integrita v DB. Problem Details RFC 9457, `application/problem+json`, validace 422 s `errors`, malformed JSON 400, duplicita 409, 401/403 podle skutečného důvodu. API `/api`, JSON camelCase, DB snake_case, UTC ISO 8601 na drátu. Bez explicitního API verzování v aktuálním rozsahu. Detailní pracovní kontrakty viz API_DESIGN.md; nové detaily jsou označeny jako návrh.

Monolog přes `Psr\\Log\\LoggerInterface`, konfigurovatelné log level/format, JSON stderr v Dockeru, text lokálně. Request ID v logu a `X-Request-ID` v odpovědi, měřit dobu zpracování; logovat bezpečnostní události, CRUD/import souhrn a neočekávané chyby. Nesbírat celé request bodies, auth headers, secrets, cookies ani hashe. Souborové logy/rotace jen podle potřeby. Žádný externí logging stack ani auditní tabulka.

## 7. API rozsah (detail viz API_DESIGN.md)

| Metoda | Cesta | Přístup |
|---|---|---|
| GET | /api/health | Veřejný, ověřený endpoint |
| GET | /api/info | Veřejná minimální metadata, návrh |
| GET | /api/books | Veřejný |
| GET | /api/books/{id} | Veřejný |
| GET | /api/books/print | Veřejný, bez stránkování |
| GET | /api/capabilities | Veřejný, D-28 |
| GET | /api/statistics | Veřejný, D-38 |
| POST | /api/books | Admin |
| PUT | /api/books/{id} | Admin, rozšíření |
| DELETE | /api/books/{id} | Admin, rozšíření |
| POST | /api/books/import | Admin |
| GET | /api/books/export | Admin, bonus |
| POST | /api/auth/login | Veřejný, s ochranou |
| POST | /api/auth/refresh | Refresh cookie + CSRF ochrana |
| POST | /api/auth/logout | Cookie, při absenci Bearer, CSRF ochrana |
| GET | /api/auth/me | Auth |

Statické cesty import/export nesmějí kolidovat s UUID route. Žádné /api/users ani /api/authors pro CRUD. Detailní DTO, cookie a error kontrakty viz API_DESIGN.md a SECURITY.md.

## 8. Doplnění revize 3

| ID | Rozhodnutí | Stav |
|---|---|---|
| D-25 | Serverové stránkování, filtr a sort; výchozí pageSize 10, klient volí velikost | Potvrzeno; max 100 návrh |
| D-26 | Smart Search napříč zobrazenými sloupci, serverový | Potvrzeno; tokenizace/LIKE a accent-insensitive vyhledávání návrh |
| D-27 | Samostatný print endpoint se stejnými filtry a sortem, bez stránkování | Potvrzeno |
| D-28 | Veřejný GET /api/capabilities vrací import.maxFileSizeBytes, import.maxItems a export.enabled | Potvrzeno, D-37 a API_DESIGN.md |
| D-29 | Login modal, podmíněné admin akce, avatar/menu, detail overlay Drawer s URL, create/edit bez vlastní URL | Potvrzeno; jediný katalog bez /admin/books je návrh vyplývající z požadavku |
| D-30 | Vue-i18n, pouze čeština; zdrojový kód anglicky | Potvrzeno |
| D-31 | Mobile-first, SCSS breakpointy xs/sm/md/lg/xl/xxl, CSS custom properties, LayoutStore, jeden ResizeObserver, v-breakpoint | Potvrzeno |
| D-32 | Storybook pro vlastní složené komponenty | P2 bonus, neblokuje zadání |
| D-33 | Codex: společné docs v backendu, vlastní AGENTS/README/DEVELOPMENT_STATUS v každém repo | Potvrzeno |
| D-34 | Idempotency-Key pro POST books | Návrh odložit; UNIQUE + blokace double submit, žádný blind retry |
| D-35 | Bezpečnost: refresh HttpOnly cookie, access dle D-39, obecná chyba loginu, rate limiting, bez citlivých logů | Potvrzeno; detail koordinace a úložiště limiteru viz SECURITY.md |

Zadavatel 15. 12. potvrdil framework, TypeScript, vlastní JSON formát, admin hodnocení a Docker jako způsob nasazení. Tato odpověď neznamená schválení všech našich bonusů zadavatelem.

## D-36 – I-01 schválena 17. 12. 2026

Závazných šest bodů v SECURITY.md §5.2. MariaDB login_attempts (5 rezervací na IP za 60 s), CSRF hlavička a kontrola původu, host-only refresh cookie s Lax, single-flight + Web Locks + událost storage (D-39) s lokálním fallbackem, bez opakování ztraceného refreshe, nahrazení původní relace při loginu a idempotentní logout s 409 při konfliktu. Schválení neznačí dokončenou implementaci.

## D-37 – I-03 uzavřena 17. 12. 2026

**Potvrzeno všech šest bodů.** Historie implementace viz [archive/DEVELOPMENT_STATUS.md](archive/DEVELOPMENT_STATUS.md).

1. **Přenos importu.** Administrátor odešle na `POST /api/books/import` jeden soubor v poli `file` formuláře `multipart/form-data`. Vyžaduje se Bearer access token. Obsah ověřuje server bez ohledu na název a deklarovaný MIME typ souboru. Soubor nepatří do `public/`.
2. **Limity.** Aplikace načítá z konfigurace nejvýše 5 MiB (5 242 880 bajtů) na soubor a 1 000 položek. PHP má `upload_max_filesize=6M` a `post_max_size=8M`, Apache pro import `LimitRequestBody 7340032` (7 MiB). Rezerva pokrývá formulářovou obálku. Veřejné limity zpřístupní D-28.
3. **Validace.** Neplatný JSON, obálka nebo překročení limitu odmítne celý soubor. Objekt smí obsahovat pouze `schemaVersion` (celé číslo 1) a pole `books`. Prázdné pole je platné. Každou knihu ověří společný BookWriteValidator. JSON Schema popisuje plně platný soubor. Pro běh aplikace se nepřidává knihovna JSON Schema.
4. **Transakce a souběh.** Jedna transakce uloží validní nové knihy v pořadí souboru. První validní výskyt vyhrává. Konflikt `uq_books_identity` se přeskočí bez změny existujících dat. Souběh řeší UNIQUE bez globálního zámku. Opakování importu nevytvoří duplicity. Při deadlocku se celá dávka vrátí zpět s HTTP 503 bez automatického opakování, při jiné neočekávané chybě zápisu s HTTP 500.
5. **Výsledek.** Po úspěšném dokončení HTTP 200 i při nulovém počtu vložených knih. Souhrn obsahuje celkový počet, počty vložených, duplicitních a neplatných knih a důvody všech neplatných položek s indexem od nuly. Duplicity pouze souhrnně. Před commitem se úspěch neoznamuje. Chybové statusy určuje API_DESIGN.md.
6. **Export.** Chráněný `GET /api/books/export` vrátí UTF-8 JSON jako soubor s `Content-Type: application/octet-stream` a `Content-Disposition: attachment; filename="books.json"`. Stejná obálka jako při importu, bez ID a auditních časů. Filtr a řazení katalogu bez stránkování. Stejné limity jako import včetně výsledné velikosti v bajtech. Při překročení HTTP 422 `EXPORT_LIMIT_EXCEEDED` bez zkrácení. Součástí případné implementace je test zpětného importu.

## D-38 – statistiky a domovská stránka, 17. 12. 2026

**Potvrzeno.** Krok 6.11 (P2) přidal veřejný `GET /api/statistics` s polem `totalBooks` pro počet všech knih bez ohledu na filtr a stránku katalogu. Dynamické statistiky jsou oddělené od konfigurace v D-28. Statistický panel bude na domovské stránce `/` s odkazem na veřejný katalog `/books`. V první verzi zobrazí pouze celkový počet knih.

## D-39 – autentizace demonstračního klienta, 17. 12. 2026

Potvrzeno. Upravuje klientskou část D-35 a D-36. Pinia a jeden záznam localStorage obsahující pouze access token a jeho absolutní expiraci, synchronizace přes storage, Web Locks a single-flight. Refresh výhradně v HttpOnly cookie. Kompromis a scénáře viz SECURITY.md. Kontrakt serveru ani retence se nemění.

## D-40 – organizace klienta, 17. 12. 2026

Potvrzeno. Plochá struktura bez modulů, Vue Composition API a Pinia setup stores. Jeden store na view, společné služby v src/api/services, Valibot DTO a LocalData pro formuláře. Typované navigační cíle a lazy routy, statické texty přes vue-i18n. Podrobnosti viz UX_DESIGN.md a plán klienta v docs/DEVELOPMENT_STATUS.md jeho repozitáře.

## D-41 – veřejná konfigurace klienta, 17. 12. 2026

Potvrzeno. Klient načte public/config.js před vstupním modulem a zpracuje window.config přes Valibot v src/externalconfig.ts (F-10). Nasazení umožní výměnu /config.js bez nového sestavení a načtení aktuální verze po obnovení stránky. Soubor je veřejný spustitelný JavaScript bez tajných údajů, zapisovatelný pouze správcem nasazení. Konfigurace serveru dle D-20 a D-23 zůstává oddělená.

<a id="d-42"></a>
## D-42 – tři kontejnery ve společném nasazení, 18. 12. 2026

**Potvrzeno v kroku 7.1, implementováno ve vlně 7 (18. 12. 2026).** Nahrazuje návrh kopírovat výstup Vue do Apache. `compose.yaml` spouští `mariadb`, `backend` a `frontend`, celou sestavu startuje `sh setup.sh`. Postup sleduje [ROADMAP](archive/ROADMAP.md).

| Služba | Sestavení nebo image | Odpovědnost a adresy v cílové sestavě |
|---|---|---|
| `frontend` | Kontext `../24u-library-client`. Node spustí `npm ci` a `npm run build`, výsledný image Nginx obsahuje `dist/`. | Jediný publikovaný port, lokálně `127.0.0.1:${APP_PORT:-8080}:80`. Nginx obsluhuje Vue a předává API službě `backend:80`. |
| `backend` | Kontext `.` v `24u-library-server`. Composer instaluje podle `composer.lock`, za běhu Apache a PHP. | Slim přijímá cesty pod `/api`, DocumentRoot zůstává `public/`. Jediná služba s přístupem k oběma sítím. |
| `mariadb` | `mariadb:11.8` s pojmenovaným svazkem `database` v `/var/lib/mysql`. | Dostupná backendu na `mariadb:3306`, bez publikace portu na hostiteli. |

**Síť a požadavky.** Compose zůstává v backendovém repozitáři. Jedna síť propojí frontend s backendem, druhá backend s MariaDB. Prohlížeč používá veřejný origin stránky, lokálně `http://localhost:8080`. Vyměnitelný `/config.js` podle D-41 nastaví `apiOrigin` na tento origin bez přípony `/api`. Cesty `/api/…` přidávají služby klienta. Při změně veřejného portu musí souhlasit i origin pro CSRF.

Nginx předá `/api` i `/api/*` beze změny cesty a dotazu, včetně autentizačních hlaviček, cookies a multipart uploadu. Odpovědi API včetně chyb zachovají stav, tělo a hlavičky. Návrat `index.html` platí jen pro klientské routy, například po obnovení `/books/{id}`. Chybějící statické soubory a API nesmějí vracet HTML aplikace. Po výměně `/config.js` musí stačit obnovení stránky.

**Start a data.** Po úspěšném healthchecku MariaDB provede vstupní skript backendu migrace Phinx a idempotentní inicializaci administrátora. Při chybě zastaví start před Apache. Frontend počká na připravené API. Samotné `/api/health` neověřuje DB, při integraci ověřit také `/api/statistics`. Znovuvytvoření kontejnerů zachová data i heslo administrátora. Závislosti se instalují při sestavení, tajné údaje se předávají pouze za běhu podle [SECURITY](SECURITY.md).

**Oddělený vývoj.** Vite na `localhost:10000`, PHP na `localhost:8080` a volitelná samostatná MariaDB podle `.env.ide` zůstávají podporované. Společná sestava nečte `.env.ide`; bez `.env.ide` sdílí režim IDE s Compose tentýž svazek `database`. Při současném provozu je třeba zvolit volný port. `APP_PORT` nahradil `BACKEND_PORT` (Nginx v Compose, PHP server v režimu IDE).

**Doplnění při implementaci.** `PUBLIC_ORIGIN` (výchozí `http://localhost:${APP_PORT}`) je jediný zdroj veřejného originu: Compose z něj vytvoří `config.js` klienta (Compose `configs`, bez přestavby image) a předá jej backendu jako `AUTH_TRUSTED_ORIGIN`. Lokální HTTP vyžaduje `APP_ENV=development`; produkce přijme jen HTTPS origin, TLS ukončí proxy před Nginx. Vstupní skript backendu je `docker/start.sh`.

## D-43 – statická analýza, 22. 12. 2026

**Potvrzeno majitelem.** PHPStan 2 jako dev závislost, úroveň 5 (`phpstan.neon`, `composer analyse`) nad `src`, `tests`, `bin` a `public`. Úroveň 6+ by vyžadovala typy hodnot polí u všech signatur a přinesla hlavně šum. Nálezy se opravují v kódu, bez ignore komentářů a baseline. Kontrola stylu (phpcs/PHP-CS-Fixer) se nezavádí. Docker image PHPStan neobsahuje (`--no-dev`).

# Library – API design
Revize 4 | 17. 12. 2026 | REST kontrakty pro implementaci. Rozsah vychází ze schválených směrů; konkrétní názvy DTO/polí a statusy nad rámec DECISIONS.md jsou pracovní návrh, nikoli ověřená implementace. Před slice zkontrolovat OPEN_QUESTIONS.md; OpenAPI držet synchronizované.

## Konvence
`/api`, JSON camelCase, UUID v7 jako string, UTC ISO 8601, UTF-8. `Content-Type: application/json` u JSON requestů; žádné explicitní API verzování. Chráněné endpointy: `Authorization: Bearer <accessToken>`, kromě cookie auth operací dle SECURITY.md. API nesmí přesměrovávat 401 na HTML login. `Cache-Control: no-store` u auth odpovědí. Pro diagnostiku server pro každý požadavek ve Slimu generuje nové UUID v7 a vrací ho v hlavičce `X-Request-ID`. Příchozí hodnotu vždy ignoruje. Statické cesty print/import/export před dynamickou UUID cestou. OpenAPI + Swagger UI, přístup v produkci konfigurovat.

| Method | Path | Access | Success |
|---|---|---|---|
| GET | /api/health | Public | 200 status ok (existuje) |
| GET | /api/info | Public | 200 minimální app name/version, návrh |
| GET | /api/capabilities | Public | 200 veřejné limity, návrh názvu |
| GET | /api/books | Public | 200 stránkovaný seznam |
| GET | /api/books/{id} | Public | 200 detail |
| GET | /api/books/print | Public | 200 celý filtrovaný seznam |
| POST | /api/books | Admin | 201 + Location + detail |
| PUT | /api/books/{id} | Admin | 200 detail (P1) |
| DELETE | /api/books/{id} | Admin | 204 (P1) |
| POST | /api/books/import | Admin | 200 výsledek |
| GET | /api/books/export | Admin | 200 soubor (P2) |
| POST | /api/auth/login | Public + CSRF | 200 token + cookie |
| POST | /api/auth/refresh | Cookie + CSRF | 200 token + rotovaná cookie |
| POST | /api/auth/logout | Cookie + CSRF, případně Bearer | 204 + smazání cookie |
| GET | /api/auth/me | Admin | 200 User |

## OpenAPI a Swagger UI

Při `swagger.enabled: true` poskytuje `GET /api/openapi.json` dynamický dokument OpenAPI 3.1.0 a `GET /api/swagger` interaktivní dokumentaci. Pouze dvě pevné cesty `/api/swagger/assets/swagger-ui.css` a `/api/swagger/assets/swagger-ui-bundle.js` obsluhují soubory z lokálního Composer balíčku. Při vypnutí všechny čtyři cesty vracejí 404. Výchozí nastavení zapíná dokumentaci pouze v development.

Dokument popisuje implementované API operace. Dokument zahrnuje `POST /api/auth/logout` (`logout`), `POST /api/auth/refresh` (`refreshSession`), `GET /api/auth/me` (`getCurrentUser`), `POST /api/auth/login` (`login`), `GET /api/books/print` (`printBooks`), `GET /api/books/{id}` (`getBook`), `GET /api/books` (`listBooks`) a `GET /api/health` (`getHealth`). U health odpověď 200 má typ `application/json` a povinné pole `status` s hodnotou `ok`. Test porovnává metody a cesty s routami Slimu bez dokumentačních endpointů. Další kontrakty níže jsou návrhy pro budoucí kroky.

## Books
Pracovní DTO (JSON):
```json
{"title":"Duna","author":{"givenNames":"Frank","familyName":"Herbert"},"publicationYear":1965,"annotation":"Příběh planety Arrakis.","rating":4.5}
```
BookWrite: title, author.familyName, publicationYear povinné; givenNames, annotation, rating volitelné/null (givenNames normalizovat na ''). PUT plná náhrada editovatelných polí, nepovinné chybějící hodnoty vyprázdnit. BookDetail = BookWrite + id, createdAt, updatedAt; výstup rating JSON number nebo null, rok integer. BookListItem = id/title/author/publicationYear/rating (bez anotace); UI katalog ukazuje název, autora, rok. ID ani auditní časy nepřijímat jako zapisovatelné. Validace DATA_MODEL.md; ruční create/update sdílí validaci s importem. Duplicita jiné knihy 409, update vlastní identity povolen. Idempotency-Key navrženo odložit, double submit blokovat; síťový timeout není důkaz neúspěchu, POST automaticky neopakovat. Jednorázové opakování po prokazatelném 401 z auth middleware je odlišné (operace nebyla provedena).

### Detail knihy

`GET /api/books/{id}` vrací veřejně jeden BookDetail bez obálky. K polím BookListItem přidává vždy `annotation` (prostý text nebo null), `createdAt` a `updatedAt` (UTC, např. `2026-01-02T12:34:56.123456Z`). Nenalezená kniha vrací 404 `NOT_FOUND` ve formátu Problem Details. Pracovní volba pro I-02 je stejná odpověď pro neplatné UUID v7.

### List, Smart Search, print
`GET /api/books?page=1&pageSize=10&search=frank+herbert&sortBy=title&sortDirection=asc`

| Param | Default | Validation (návrh) |
|---|---|---|
| page | 1 | integer >= 1, overflow odmítnout |
| pageSize | 10 | integer 1–100 |
| search | empty | trim, max 255 znaků |
| sortBy | title | title, author, publicationYear (allowlist) |
| sortDirection | asc | asc/desc |

Krok 4.1 implementuje pracovní návrh I-08 pro seznam. Neplatné parametry vracejí 422 VALIDATION_FAILED s kódy OUT_OF_RANGE (page, pageSize), INVALID_SEARCH nebo INVALID_CHOICE (řazení). Prázdný výsledek má totalPages 0.

Smart Search: rozdělit whitespace, AND mezi tokeny, OR mezi title/givenNames/familyName/celým jménem/rokem převedeným na text. Case-insensitive, accent-insensitive collation pouze pro search; duplicity zůstávají accent-sensitive. Parametrizované LIKE, literal escape `%`, `_` i escape znaku; sort mapping na pevné SQL výrazy (author = family_name, given_names); sekundární ID ASC. Limit délky a bezpečná práce s offsetem. Nezavádět externí search engine. Count a data používají stejný predikát; souběžné změny mohou měnit výsledek mezi requesty. Strana mimo rozsah vrátí prázdné items, klient může přejít na poslední dostupnou.

```json
{"items":[{"id":"01936abc-7def-7000-8000-123456789abc","title":"Duna","author":{"givenNames":"Frank","familyName":"Herbert"},"publicationYear":1965,"rating":4.5}],"pagination":{"page":1,"pageSize":10,"totalItems":1,"totalPages":1}}
```
Při nulovém počtu totalPages=0.

### Tisk filtrovaného seznamu

Veřejný `GET /api/books/print` sdílí se seznamem validaci `search`, `sortBy` a `sortDirection`, SQL filtr a řazení včetně ID ASC při shodě. Parametry `page` a `pageSize` ignoruje. Vrací 200 s `{"items":[...]}` se všemi odpovídajícími BookListItem bez stránkování a bez exportního limitu. Prázdný výsledek je `{"items":[]}`. Neplatný filtr nebo řazení vrátí 422 VALIDATION_FAILED. Tisk zajišťuje prohlížeč. Server nevytváří PDF. Výkonnost velmi velkých katalogů je mimo rozsah. Případný export má sdílet stejný filtr a řazení.

## Import/export
Soubor `examples/books.json`, schéma `examples/books.schema.json` (Draft 2020-12). Import `multipart/form-data`, navrhovaný field `file`. 5 MiB = 5242880 bytes, max 1000 položek; limity konfigurovat a vynutit serverem, včetně Apache/PHP upload/request limits s rezervou pro multipart. Nevěřit MIME/filename jako důkazu formátu, neukládat upload do public. Root objekt, schemaVersion integer 1 a books array; invalid root/version/JSON nebo překročený limit odmítnout celý. JSON Schema popisuje plně validní soubor; runtime validuje nejprve obálku, poté každou položku zvlášť, nikoli odmítnutí celého souboru při item chybě. Dynamický aktuální rok a normalizace/duplicity jsou business validace navíc.

V jedné DB transakci validní nové knihy uložit, nevalidní a duplicity přeskočit; první validní výskyt vyhrává, neupsertovat, nepřepisovat anotaci/rating. Souběžné UNIQUE konflikty klasifikovat pouze pokud jde o uq_books_identity; ostatní DB chyby rollback celého importu. Nevracet počty úspěchu před commitem. Prázdné pole je pracovní návrh povolit. Výsledek:
```json
{"totalItems":100,"importedItems":85,"duplicateItems":12,"invalidItems":3,"errors":[{"index":17,"code":"VALIDATION_FAILED","errors":{"title":["REQUIRED"]}}]}
```
Index 0-based, UI +1. Součet počtů = totalItems. Důvody všech nevalidních položek, bez citlivých/raw vstupů. Částečný úspěch 200; malformed JSON 400, invalid envelope/version 422, upload byte limit 413, item limit 422 (návrh), unsupported request media 415. Neočekávaná chyba 500 bez částečného výsledku.

Export P2, stejná obálka a BookWrite bez interních ID/časů, stejné filtry/sort (návrh), `Content-Disposition: attachment; filename="books.json"`. Počet a velikost výsledných UTF-8 bytes ověřit před odesláním, nekrátit; navržené stejné limity jako import, překročení 422 s `EXPORT_LIMIT_EXCEEDED`. UI předem varuje dle count, backend rozhoduje definitivně. Export nemusí být dostupný v prvním release.

Capabilities (pracovní DTO; pouze neprivátní metadata z configu, enabled podle reálné dostupnosti):
```json
{"catalog":{"defaultPageSize":10,"maxPageSize":100},"import":{"enabled":true,"maxFileSizeBytes":5242880,"maxItems":1000,"supportedSchemaVersions":[1]},"export":{"enabled":false,"maxFileSizeBytes":5242880,"maxItems":1000}}
```

## Auth DTO

Krok 5.4 implementuje `POST /api/auth/login`. Login vyžaduje application/json a neprázdná textová pole username (max. 100 znaků) a password. Heslo se před ověřením neořezává. Úspěch vrací 200, JSON s access tokenem a Set-Cookie pro refresh. Čas zbývající do expirace se zaokrouhluje dolů, proto může být expiresIn při výchozím nastavení 899.

Krok 5.5 implementuje `GET /api/auth/me`. Vyžaduje jedinou hlavičku `Authorization: Bearer <accessToken>` (OpenAPI `bearerAuth`). Úspěch vrací 200 s poli id, username, givenNames a familyName. Při chybě autentizace vrací 401 UNAUTHORIZED ve formátu Problem Details a `WWW-Authenticate: Bearer realm="library"`. Při odmítnutí předloženého tokenu správného formátu přidá `error="invalid_token"`. Úspěch i chyba mají `Cache-Control: no-store`. Endpoint neobnovuje relaci ani nemění cookie.

Krok 5.6 implementuje `POST /api/auth/refresh` bez požadovaného těla. Ověření pouze refresh cookie (OpenAPI `refreshCookie`, název podle konfigurace) a kontrola CSRF. Access token v Authorization ani JSON nenahrazují cookie. HTTP 200 používá stejné schéma TokenResponse jako login a nastaví novou HttpOnly cookie. Při chybě CSRF vrací 403 CSRF_FAILED před rotací. Chybějící, neplatná, expirovaná či již spotřebovaná cookie a odvolaná relace vracejí 401 UNAUTHORIZED bez Bearer výzvy. Chybové odpovědi nemění cookie.

Krok 5.7 implementuje `POST /api/auth/logout` bez těla. Po kontrole CSRF vrací 204 bez obsahu i při opakovaném odhlášení nebo chybějících přihlašovacích údajích. Odpověď nastaví prázdnou refresh cookie s `Max-Age=0`, původním názvem, cestou a bezpečnostními atributy. Neplatná, ale přítomná cookie nepřepne odhlášení na Bearer. Při 403 CSRF_FAILED a 409 AUTH_SESSION_CONFLICT se nemění cookie ani relace.

Chyby loginu jsou Problem Details. 400 INVALID_JSON, 401 LOGIN_FAILED pro neznámý účet i nesprávné heslo, 403 CSRF_FAILED, 415 UNSUPPORTED_MEDIA_TYPE, 422 VALIDATION_FAILED, 429 RATE_LIMITED a 503 SERVICE_UNAVAILABLE.

Schváleno I-01. Auth odpovědi včetně chyb mají `Cache-Control: no-store`. POST login/refresh/logout vyžadují `X-CSRF-Protection: 1` a důvěryhodný Origin (Referer jen pokud Origin chybí), jinak 403. Login omezen na 5 neúspěšných nebo probíhajících pokusů / IP / 60 s, 429 s Retry-After v sekundách, při nedostupnosti limiteru 503. Úspěšný login nahrazuje relaci identifikovanou cookie. Refresh rotuje oba tokeny, neplatný vrací 401, reuse nejprve trvale revokuje aktivní relaci. Logout použije Bearer jen při absenci cookie. Dvě různé platné relace vracejí 409 AUTH_SESSION_CONFLICT beze změny, jinak 204 a odstranění cookie.

Login `{ "username":"admin", "password":"..." }`; refresh/logout bez tokenů v JSON, cookie dle SECURITY.md. Login/refresh response `{ "accessToken":"<opaque>", "expiresIn":900 }` (expiresIn skutečná zbývající životnost v sekundách; nejvýše 900). `GET /api/auth/me` vrací `{ "id":"<uuid>", "username":"admin", "givenNames":"Library", "familyName":"Admin" }`. Nevracet credentials, role ani hash. Logout idempotentně revokuje identifikovatelnou aktuální relaci, vymaže cookie se stejnou path; neovlivní jiné relace. Konkrétní řešení konfliktu bearer/cookie a neplatné cookie viz SECURITY.md.

## Chyby

Krok 2.6 implementuje pro výjimky ve Slimu pracovní kódy `NOT_FOUND` (404), `METHOD_NOT_ALLOWED` (405 s hlavičkou `Allow`) a `INTERNAL_SERVER_ERROR` (500). Ostatní HTTP výjimky zatím používají `HTTP_<status>`. Pole `requestId` odpovídá hlavičce `X-Request-ID`. Při selhání bootstrapu před Slimem vrací vstupní skript obecnou 500 bez ID. Ani debug režim nezveřejňuje výjimku. Finalizace kódů zůstává součástí I-02.

RFC 9457 `application/problem+json`: `type`, `title`, `status`, volitelně `detail`, `instance`, rozšíření `code`, `errors` (field path -> pole stabilních kódů), `requestId`. Návrh:
```json
{"type":"about:blank","title":"Unprocessable Content","status":422,"code":"VALIDATION_FAILED","errors":{"author.familyName":["REQUIRED"]},"requestId":"<request-id>"}
```
400 malformed JSON/query syntax dle případu; 401 missing/expired/revoked/invalid auth a obecné LOGIN_FAILED; 403 CSRF/authorization; 404 book not found; 409 DUPLICATE_BOOK nebo AUTH_SESSION_CONFLICT; 413 upload too large; 415 unsupported media; 422 validation/limits dle výše; 429 rate limited s Retry-After; 500 generic. Návrh stabilních kódů finalizovat spolu s i18n/OpenAPI. Žádné stack trace, SQL, tajné údaje. 401 Bearer odpovědi doplnit odpovídající WWW-Authenticate. Uživatel bez autentizace nedostane admin data ani akce, UI není security boundary.

## Akceptace
Testy kontraktů: list paging/count/stable sort, injection a wildcard escape, search diakritika vs uniqueness, print celé shody, detail 404, CRUD auth/validation/duplicate, import obálka/item/rollback/limits/retry, capability hodnoty z configu, export round-trip pokud realizován, problem details a auth scénáře dle SECURITY.md.

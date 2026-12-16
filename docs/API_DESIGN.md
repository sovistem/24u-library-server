# Library – API design
Revize 3 | 15. 12. 2026 | REST kontrakty pro implementaci. Rozsah vychází ze schválených směrů; konkrétní názvy DTO/polí a statusy nad rámec DECISIONS.md jsou pracovní návrh, nikoli ověřená implementace. Před slice zkontrolovat OPEN_QUESTIONS.md; OpenAPI držet synchronizované.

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

Dokument popisuje implementované API operace. Aktuálně jde o `GET /api/health` s operationId `getHealth`. Odpověď 200 má typ `application/json` a povinné pole `status` s hodnotou `ok`. Test porovnává metody a cesty s routami Slimu bez dokumentačních endpointů. Další kontrakty níže jsou návrhy pro budoucí kroky.

## Books
Pracovní DTO (JSON):
```json
{"title":"Duna","author":{"givenNames":"Frank","familyName":"Herbert"},"publicationYear":1965,"annotation":"Příběh planety Arrakis.","rating":4.5}
```
BookWrite: title, author.familyName, publicationYear povinné; givenNames, annotation, rating volitelné/null (givenNames normalizovat na ''). PUT plná náhrada editovatelných polí, nepovinné chybějící hodnoty vyprázdnit. BookDetail = BookWrite + id, createdAt, updatedAt; výstup rating JSON number nebo null, rok integer. BookListItem = id/title/author/publicationYear/rating (bez anotace); UI katalog ukazuje název, autora, rok. ID ani auditní časy nepřijímat jako zapisovatelné. Validace DATA_MODEL.md; ruční create/update sdílí validaci s importem. Duplicita jiné knihy 409, update vlastní identity povolen. Idempotency-Key navrženo odložit, double submit blokovat; síťový timeout není důkaz neúspěchu, POST automaticky neopakovat. Jednorázové opakování po prokazatelném 401 z auth middleware je odlišné (operace nebyla provedena).

### List, Smart Search, print
`GET /api/books?page=1&pageSize=10&search=frank+herbert&sortBy=title&sortDirection=asc`

| Param | Default | Validation (návrh) |
|---|---|---|
| page | 1 | integer >= 1, overflow odmítnout |
| pageSize | 10 | integer 1–100 |
| search | empty | trim, max 255 znaků |
| sortBy | title | title, author, publicationYear (allowlist) |
| sortDirection | asc | asc/desc |

Návrh Smart Search: rozdělit whitespace, AND mezi tokeny, OR mezi title/givenNames/familyName/celým jménem/rokem převedeným na text. Case-insensitive, accent-insensitive collation pouze pro search; duplicity zůstávají accent-sensitive. Parametrizované LIKE, literal escape `%`, `_` i escape znaku; sort mapping na pevné SQL výrazy (author = family_name, given_names); sekundární ID ASC. Limit délky a bezpečná práce s offsetem. Nezavádět externí search engine. Count a data používají stejný predikát; souběžné změny mohou měnit výsledek mezi requesty. Strana mimo rozsah vrátí prázdné items, klient může přejít na poslední dostupnou.

```json
{"items":[{"id":"01936abc-7def-7000-8000-123456789abc","title":"Duna","author":{"givenNames":"Frank","familyName":"Herbert"},"publicationYear":1965,"rating":4.5}],"pagination":{"page":1,"pageSize":10,"totalItems":1,"totalPages":1}}
```
Při nulovém počtu totalPages=0. Print stejný search/sort bez page/pageSize; response `{ "items": [...] }`, obsah pro tisk seznamu, ne export. Neaplikovat exportní limit na tisk; nevytvářet PDF serverem. Sdílet query builder mezi list/count/print/export. Výkonnost velmi velkých katalogů je mimo rozsah; nikdy potichu nezkracovat tisk.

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
Login `{ "username":"admin", "password":"..." }`; refresh/logout bez tokenů v JSON, cookie dle SECURITY.md. Login/refresh response `{ "accessToken":"<opaque>", "expiresIn":900 }` (expiresIn skutečná zbývající životnost v sekundách; nejvýše 900). `GET /api/auth/me` vrací `{ "id":"<uuid>", "username":"admin", "givenNames":"Library", "familyName":"Administrator" }`. Nevracet credentials, role ani hash. Logout idempotentně revokuje identifikovatelnou aktuální relaci, vymaže cookie se stejnou path; neovlivní jiné relace. Konkrétní řešení konfliktu bearer/cookie a neplatné cookie viz SECURITY.md.

## Chyby

Krok 2.6 implementuje pro výjimky ve Slimu pracovní kódy `NOT_FOUND` (404), `METHOD_NOT_ALLOWED` (405 s hlavičkou `Allow`) a `INTERNAL_SERVER_ERROR` (500). Ostatní HTTP výjimky zatím používají `HTTP_<status>`. Pole `requestId` odpovídá hlavičce `X-Request-ID`. Při selhání bootstrapu před Slimem vrací vstupní skript obecnou 500 bez ID. Ani debug režim nezveřejňuje výjimku. Finalizace kódů zůstává součástí I-02.

RFC 9457 `application/problem+json`: `type`, `title`, `status`, volitelně `detail`, `instance`, rozšíření `code`, `errors` (field path -> pole stabilních kódů), `requestId`. Návrh:
```json
{"type":"about:blank","title":"Unprocessable Content","status":422,"code":"VALIDATION_FAILED","errors":{"author.familyName":["REQUIRED"]},"requestId":"<request-id>"}
```
400 malformed JSON/query syntax dle případu; 401 missing/expired/revoked/invalid auth a obecné LOGIN_FAILED; 403 CSRF/authorization; 404 book not found; 409 DUPLICATE_BOOK; 413 upload too large; 415 unsupported media; 422 validation/limits dle výše; 429 rate limited s Retry-After; 500 generic. Návrh stabilních kódů finalizovat spolu s i18n/OpenAPI. Žádné stack trace, SQL, tajné údaje. 401 Bearer odpovědi doplnit odpovídající WWW-Authenticate. Uživatel bez autentizace nedostane admin data ani akce, UI není security boundary.

## Akceptace
Testy kontraktů: list paging/count/stable sort, injection a wildcard escape, search diakritika vs uniqueness, print celé shody, detail 404, CRUD auth/validation/duplicate, import obálka/item/rollback/limits/retry, capability hodnoty z configu, export round-trip pokud realizován, problem details a auth scénáře dle SECURITY.md.

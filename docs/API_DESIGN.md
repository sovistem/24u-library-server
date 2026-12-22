# Library – API design
Revize 5 | 17. 12. 2026 | REST kontrakty pro implementaci. Rozsah vychází ze schválených směrů; konkrétní názvy DTO/polí a statusy nad rámec DECISIONS.md jsou pracovní návrh, nikoli ověřená implementace. OpenAPI (Swagger) je živá podoba kontraktu a drží se synchronizovaná.

## Konvence
`/api`, JSON camelCase, UUID v7 jako string, UTC ISO 8601, UTF-8. `Content-Type: application/json` u JSON requestů; žádné explicitní API verzování. Chráněné endpointy: `Authorization: Bearer <accessToken>`, kromě cookie auth operací dle SECURITY.md. API nesmí přesměrovávat 401 na HTML login. `Cache-Control: no-store` u auth odpovědí. Pro diagnostiku server pro každý požadavek ve Slimu generuje nové UUID v7 a vrací ho v hlavičce `X-Request-ID`. Příchozí hodnotu vždy ignoruje. Statické cesty print/import/export před dynamickou UUID cestou. OpenAPI + Swagger UI, přístup v produkci konfigurovat.

| Method | Path | Access | Success |
|---|---|---|---|
| GET | /api/health | Public | 200 status ok (existuje) |
| GET | /api/info | Public | 200 minimální app name/version, návrh |
| GET | /api/capabilities | Public | 200 veřejné limity a dostupnost exportu |
| GET | /api/statistics | Public | 200 celkový počet knih (D-38) |
| GET | /api/books | Public | 200 stránkovaný seznam |
| GET | /api/books/{id} | Public | 200 detail |
| GET | /api/books/print | Public | 200 celý filtrovaný seznam |
| POST | /api/books | Admin | 201 + Location + detail |
| PUT | /api/books/{id} | Admin | 200 detail (P1) |
| DELETE | /api/books/{id} | Admin | 204 (P1) |
| POST | /api/books/import | Admin | 200 výsledek |
| GET | /api/books/export | Admin | 200 soubor (P2, implementováno 18. 12. 2026) |
| POST | /api/auth/login | Public + CSRF | 200 token + cookie |
| POST | /api/auth/refresh | Cookie + CSRF | 200 token + rotovaná cookie |
| POST | /api/auth/logout | Cookie + CSRF, případně Bearer | 204 + smazání cookie |
| GET | /api/auth/me | Admin | 200 User |

## OpenAPI a Swagger UI

Při `swagger.enabled: true` poskytuje `GET /api/openapi.json` dynamický dokument OpenAPI 3.1.0 a `GET /api/swagger` interaktivní dokumentaci. Pouze dvě pevné cesty `/api/swagger/assets/swagger-ui.css` a `/api/swagger/assets/swagger-ui-bundle.js` obsluhují soubory z lokálního Composer balíčku. Při vypnutí všechny čtyři cesty vracejí 404. Výchozí nastavení zapíná dokumentaci pouze v development.

Dokument popisuje implementované API operace. Dokument zahrnuje `GET /api/statistics` (`getStatistics`), `DELETE /api/books/{id}` (`deleteBook`), `PUT /api/books/{id}` (`updateBook`), `POST /api/books/import` (`importBooks`), `GET /api/capabilities` (`getCapabilities`), `POST /api/books` (`createBook`), `POST /api/auth/logout` (`logout`), `POST /api/auth/refresh` (`refreshSession`), `GET /api/auth/me` (`getCurrentUser`), `POST /api/auth/login` (`login`), `GET /api/books/print` (`printBooks`), `GET /api/books/{id}` (`getBook`), `GET /api/books` (`listBooks`) a `GET /api/health` (`getHealth`). U health odpověď 200 má typ `application/json` a povinné pole `status` s hodnotou `ok`. Test porovnává metody a cesty s routami Slimu bez dokumentačních endpointů. Na implementaci čeká volitelný export.

## Books
Pracovní DTO (JSON):
```json
{"title":"Duna","author":{"givenNames":"Frank","familyName":"Herbert"},"publicationYear":1965,"annotation":"Příběh planety Arrakis.","rating":4.5}
```
BookWrite: title, author.familyName, publicationYear povinné; givenNames, annotation, rating volitelné/null (givenNames normalizovat na ''). PUT plná náhrada editovatelných polí, nepovinné chybějící hodnoty vyprázdnit. BookDetail = BookWrite + id, createdAt, updatedAt; výstup rating JSON number nebo null, rok integer. BookListItem = id/title/author/publicationYear/rating (bez anotace); UI katalog ukazuje název, autora, rok. ID ani auditní časy nepřijímat jako zapisovatelné. Validace DATA_MODEL.md; ruční create/update sdílí validaci s importem. Duplicita jiné knihy 409, update vlastní identity povolen. Idempotency-Key navrženo odložit, double submit blokovat; síťový timeout není důkaz neúspěchu, POST automaticky neopakovat. Jednorázové opakování po prokazatelném 401 z auth middleware je odlišné (operace nebyla provedena).

### Společná validace knih 6.1

`BookWriteValidator::validate()` přijímá jednu položku po `json_decode` v objektovém režimu. Při úspěchu vrací neměnný `BookWrite`. Dekódování JSON, obálka importu, ověření uživatele a kontrola duplicity zůstávají na volajících vrstvách. Validátor používají POST /api/books, PUT /api/books/{id} a POST /api/books/import.

- Název a obě části jména mají před normalizací nejvýše 255 znaků podle `examples/books.schema.json`. Souvislé bílé znaky včetně nezalomitelných mezer se nahradí jednou mezerou a krajní mezery se odstraní. Název a příjmení musí zůstat neprázdné. Velikost písmen i diakritika se zachovají.
- Rok musí být celé číslo od 1 do aktuálního roku v UTC. Pracovní volba pro I-02 vyžaduje po dekódování typ `int`, takže ani `1965.0` neprojde. Hodnocení přijímá čísla 0,5 až 5 po 0,5 bez zaokrouhlení. Řetězce se na čísla nepřevádějí.
- Anotace se ponechá jako prostý text včetně odstavců a mezer, maximálně 10 000 znaků. Klient ji vykresluje jako text. Chybějící nebo null anotace a hodnocení se sjednotí na null, křestní jména na prázdný řetězec.
- Pracovní kódy pro I-02 ve `ValidationException::errors` jsou `REQUIRED`, `INVALID_TYPE`, `TOO_LONG`, `OUT_OF_RANGE`, `INVALID_STEP` a `UNKNOWN_FIELD`. Chyby jednotlivých polí se vracejí společně, např. pod `author.familyName`. Neznámé vlastnosti včetně ID a auditních časů se hlásí pod `book` nebo `author`. Import přiřazuje chyby k indexu položky.

### Přidání knihy 6.2

`POST /api/books` vyžaduje `Authorization: Bearer <accessToken>`. AuthenticationMiddleware ověřuje přístup před čtením těla. Refresh cookie přístup neuděluje. Pro tento zápis se nevyžaduje hlavička CSRF. Tělo je jeden objekt BookWrite ve formátu `application/json` podle příkladu výše.

Úspěch vrací `201 Created`, `Location: /api/books/{id}` a BookDetail ve stejném formátu jako veřejný GET. Server generuje UUID v7, MariaDB doplní oba UTC časy v jednom příkazu `INSERT … RETURNING`. V povoleném CORS prostředí může klient hlavičku Location přečíst.

- 401 UNAUTHORIZED při chybějícím či neplatném přístupu, 415 UNSUPPORTED_MEDIA_TYPE při jiném nebo chybějícím typu obsahu, 400 INVALID_JSON při poškozeném JSON, 422 VALIDATION_FAILED při porušení pravidel BookWrite.
- 409 DUPLICATE_BOOK pouze při porušení `uq_books_identity`. Při souběhu rozhoduje databáze. Původní kniha se nemění. Jiné databázové chyby vrací obecnou chybu serveru bez detailů SQL.

### Editace knihy 6.8

`PUT /api/books/{id}` vyžaduje Bearer access token. Refresh cookie sama nestačí. Klient posílá celý BookWrite v `application/json` bez `id`, `createdAt` a `updatedAt`. Vynechání nebo null u `author.givenNames` znamená prázdný řetězec, u `annotation` a `rating` vymazání hodnoty. Pro zachování nepovinných polí je klient musí poslat.

Při úspěchu server vrací 200 s BookDetail. ID a createdAt se zachovají. Změna normalizovaných hodnot včetně změny velikosti písmen aktualizuje updatedAt v UTC. Pokud se hodnoty shodují, server vrátí stejný detail včetně updatedAt bez dalšího zápisu.

Ověření přístupu předchází kontrole UUID a těla. Neplatné UUID v7 nebo chybějící kniha při platném těle vrací 404 NOT_FOUND. PUT chybějící knihu nevytvoří. Chyby 400, 401, 415 a 422 odpovídají přidání knihy. Vlastní identitu lze zachovat. Kolize s jinou knihou vrátí 409 DUPLICATE_BOOK, obě knihy zůstanou beze změny.

Transakce zamkne řádek přes `SELECT … FOR UPDATE` po dobu porovnání, případné změny a načtení detailu. API nekontroluje verzi původního formuláře. Pozdější úspěšný PUT proto může přepsat změny jiného klienta.

### Smazání knihy 6.9

`DELETE /api/books/{id}` vyžaduje Bearer access token. Klient po potvrzení uživatelem odešle požadavek bez těla. Samotná refresh cookie nestačí. Autentizace předchází kontrole UUID.

- **204 No Content** při fyzickém smazání knihy. Odpověď nemá tělo.
- **401 UNAUTHORIZED** při chybějícím či neplatném přístupu.
- **404 NOT_FOUND** pro neplatné UUID v7 nebo chybějící knihu, včetně opakovaného DELETE (pracovní volba I-02).

Jeden parametrizovaný DELETE podle primárního klíče vrací počet smazaných řádků. Pouze úspěšné smazání vytvoří záznam o změně s ID knihy a uživatele. Při opakování se stav dat už nezmění.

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

## Statistiky (D-38)

Veřejný `GET /api/statistics` vrací HTTP 200 a JSON s povinným nezáporným celým číslem `totalBooks`, například `{"totalBooks":125}`. Prázdný katalog vrací `{"totalBooks":0}`. Každé uložené vydání se počítá samostatně. Celkový počet knih pro domovskou stránku nezávisí na vyhledávání a stránkování. Hodnota `pagination.totalItems` v katalogu naopak respektuje filtr.

## Import/export – schválený kontrakt D-37

### Veřejná metadata D-28 – implementováno v 6.4

`GET /api/capabilities` vrací 200 bez přihlášení a bez připojení k databázi. ImportOptions načítá z YAML kladné celočíselné limity s horní mezí 5 242 880 bajtů a 1 000 knih. Prostředí může hodnoty snížit. Dokud export není dostupný, `export.enabled` zůstane false.

```json
{"import":{"maxFileSizeBytes":5242880,"maxItems":1000},"export":{"enabled":false}}
```

### Import P0

`POST /api/books/import` vyžaduje Bearer token a `multipart/form-data` s jediným souborem v poli `file`. Název ani MIME typ souboru nedokazuje platnost JSON. Server soubor neukládá do public. Aplikační limit 5 MiB se týká samotného souboru. Rezervy PHP a Apache stanovuje D-37.

Obálka obsahuje právě `schemaVersion` (celé číslo 1) a `books` (pole 0 až 1 000 položek). Viz `examples/books.json` a `examples/books.schema.json` (Draft 2020-12). Schéma popisuje zcela platný soubor. Po ověření obálky se každá položka validuje zvlášť podle §6.1 včetně normalizace a aktuálního roku.

#### Zpracování souboru – implementováno v 6.5

`BookImportUpload` očekává v PSR-7 právě jeden nahraný soubor pod klíčem `file`. Nepoužívá klientský název ani MIME typ souboru. Kontroluje stav uploadu, dostupnou velikost a skutečně přečtené bajty až do limitu plus jeden bajt. Prázdný soubor je neplatný JSON (400). Platná obálka s `books: []` představuje prázdnou dávku.

`BookImportValidator` kontroluje počet všech položek před validací jednotlivých knih. Výsledek `ValidatedBookImport` zachovává indexy a pořadí platných objektů BookWrite včetně možných duplicit. Pro neplatné položky obsahuje pouze index, kód VALIDATION_FAILED a chyby polí. V této fázi nejsou známy počty vložených knih a duplicit.

Pracovní kódy pro I-02 u chyb 422 jsou `file` (REQUIRED, SINGLE_FILE_REQUIRED, INCOMPLETE_UPLOAD, INVALID_TYPE, UNKNOWN_FIELD), `schemaVersion` (REQUIRED, INVALID_TYPE, UNSUPPORTED_VERSION) a `books` (REQUIRED, INVALID_TYPE, TOO_MANY_ITEMS). Neúplný přenos se odmítá i při čitelném obsahu. Chyba dočasného úložiště na serveru vrací 500 bez detailu. Aplikační odpověď 413 používá PAYLOAD_TOO_LARGE.

#### Transakční zpracování – implementováno v 6.6

AuthenticationMiddleware kontroluje Bearer před aplikační validací souboru. Refresh cookie přístup neuděluje. Po ověření souboru předá ImportBooksController připravenou dávku službě BookService. Až po commitu služba zapíše do logu ID uživatele a čtyři souhrnné počty. Obsah souboru a chybné hodnoty do logu nepatří.

Validní nové knihy se uloží v jedné transakci v pořadí souboru. První validní výskyt vyhrává. Pouze konflikt `uq_books_identity` se počítá jako duplicita. Existující data zůstanou beze změny. Po dokončení vrátí server HTTP 200 i pro prázdnou dávku nebo dávku bez nových knih. Příklad výsledku:

```json
{"totalItems":5,"importedItems":3,"duplicateItems":1,"invalidItems":1,"errors":[{"index":2,"code":"VALIDATION_FAILED","errors":{"title":["REQUIRED"]}}]}
```

Součet tří dílčích počtů odpovídá `totalItems`. Pole `errors` obsahuje důvody všech neplatných položek bez původních hodnot. Index začíná nulou, UI přičte 1. Duplicity se pouze počítají.

| HTTP | Důvod odmítnutí |
|---|---|
| 400 | Neplatný JSON |
| 401 | Chybějící nebo neplatný Bearer token |
| 413 | Překročení velikosti souboru nebo požadavku. Apache může požadavek zastavit před Slimem bez Problem Details. |
| 415 | Nepodporovaný Content-Type požadavku |
| 422 | Chybějící soubor, neplatná obálka nebo verze, více než 1 000 položek |
| 500 | Neočekávaná chyba zápisu, rollback celé dávky bez částečného výsledku |
| 503 | Deadlock MariaDB (1213), SERVICE_UNAVAILABLE, rollback celé dávky bez automatického opakování |

#### Souběh a opakování – ověřeno v 6.7

Při souběhu dvou importů se stejnou novou knihou ji jedna transakce vloží a druhá po potvrzení první započte duplicitu. Obě mohou skončit HTTP 200. Při cyklickém čekání na zámky MariaDB vybere jednu dávku k rollbacku. Její klient dostane 503 bez souhrnu. Změny druhé dávky se mohou potvrdit. Výběr vítěze není součástí kontraktu.

Při ztrátě odpovědi klient neví, zda server stihl commit. Po ručním opakování stejného souboru se již uložené knihy započtou jako duplicity a jejich obsah se nepřepíše. Souhrn proto popisuje vždy jen aktuální požadavek.

### Export P2 – implementováno 18. 12. 2026

Implementace: `ExportBooksController`, `BookExporter` (limit počtu ověřen dotazem COUNT před načtením, velikost po serializaci), `CatalogRepository::forExport`. Odpověď má navíc `Cache-Control: no-store`. JSON je formátovaný (pretty print), bez escapování Unicode, rating zachovává desetinnou část. `GET /api/capabilities` vrací `export.enabled: true`.


`GET /api/books/export` vyžaduje Bearer token. Sdílí filtr a řazení s tiskem a vrací všechny odpovídající knihy bez stránkování. Úspěšná odpověď:

```http
HTTP/1.1 200 OK
Content-Type: application/octet-stream
Content-Disposition: attachment; filename="books.json"
```

Tělo obsahuje přímo bajty JSON v UTF-8 se stejnou obálkou a položkami BookWrite jako při importu, bez interních ID a časů. Před odesláním přílohy server ověří počet knih a velikost serializovaného souboru proti limitům importu. Při překročení vrátí 422 `EXPORT_LIMIT_EXCEEDED` jako Problem Details bez přílohy a bez zkrácení. UI může předem upozornit na překročení počtu. Součástí ověření bude zpětný import staženého souboru.

## Auth DTO

Krok 5.4 implementuje `POST /api/auth/login`. Login vyžaduje application/json a neprázdná textová pole username (max. 100 znaků) a password. Heslo se před ověřením neořezává. Úspěch vrací 200, JSON s access tokenem a Set-Cookie pro refresh. Čas zbývající do expirace se počítá od okamžiku vydání podle hodin databáze a zaokrouhluje dolů na celé sekundy. Při výchozím nastavení je expiresIn 900, méně jen tehdy, když relace končí dříve.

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

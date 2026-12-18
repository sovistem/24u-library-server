# Library – bezpečnostní návrh
Revize 5 | 18. 12. 2026. Schválený kontrakt zahrnuje I-01.

## Identity a hesla
Jeden výchozí admin, users + user_credentials, žádná registrace, role, is_active ani OIDC. Argon2id password_hash/password_verify, automatický salt, bez pepperu; password_needs_rehash dle potřeby. Ověřit podporu image. Inicializace po migracích v transakci, heslo runtime env, existující účet nepřepisovat. Obecné sdělení „Přihlášení se nezdařilo“ bez rozlišení neznámého uživatele a špatného hesla; použít dummy hash ověření u neznámého uživatele pro omezení timing rozdílů. Všechny admin operace autorizuje middleware na serveru.

## Opaque pair
Nezávislé bin2hex(random_bytes(32)), DB SHA-256 raw BINARY(32). Access v Pinia a localStorage dle D-39; refresh HttpOnly cookie. Cookie je přenos opaque refresh tokenu, ne PHP session. Access 15 min a nejvýše konec relace, absolutní relace 8 h od loginu, bez sliding expiry. Hodnoty z configu. Více relací na uživatele, jeden aktuální access na relaci. Refresh historie pro reuse detection. Bez podpisu, JWT, certifikátů.

Cookie: `library_refresh_token`, HttpOnly, Secure na HTTPS, SameSite=Lax, Path=/api/auth, host-only (bez Domain); Max-Age nejvýše zbývající životnost relace. Lokální HTTP výjimka Secure=false pouze explicitním dev nastavením, nikdy u veřejného nasazení. Logout vymaže cookie stejnou path/name/domain. Cookies sdílené záložkami, access dle D-39. Produkční HTTPS přes vhodný deployment/reverse proxy, čisté lokální Docker demo HTTP musí být výslovně označeno jako lokální režim.

## CSRF / CORS
Login/refresh/logout vyžadují vlastní hlavičku `X-CSRF-Protection: 1` a ověřený Origin (případně Referer origin jako fallback), přesná shoda scheme/host/port s nakonfigurovaným trusted origin; nepřijímat null/absent oba ani substring matching. Hlavička není secret, ochrana spočívá v nemožnosti cross-origin přidat ji bez povoleného preflightu. SameSite jako další vrstva, ne jediná. JSON login, refresh/logout POST, nikoli GET. Bearer-only zápisy nepoužívají cookie jako fallback. CORS v prod same-origin vypnuto, dev explicitní origin, credentials true, allowlist Authorization/Content-Type/X-CSRF-Protection, OPTIONS před auth, Vary Origin a hlavičky i u chyb. Nepovolovat wildcard s credentials. XSS může stále jednat jako uživatel i při HttpOnly; žádný raw HTML z anotací, bezpečné Vue bindingy, CSP podle reálných assetů jako návrh, žádné zbytečné třetí skripty.

## Login / refresh / logout
Login atomicky session + první refresh, odpověď access + cookie po commitu. Pokud prohlížeč již má relaci, zamezit osiřelé relaci revokací předchozí identifikovatelné cookie při úspěšném novém loginu; neúspěšný login ji nemění. Access middleware ověřuje hash, expiraci access, session expiry a revokaci při každém requestu. Při refreshi transakce: identifikovat session podle refresh hashe, zamknout session konzistentním pořadím (FOR UPDATE), znovu načíst stav tokenu, ověřit expiry/revoked/consumed. Spotřebovat původní refresh, vydat nový, přepsat access hash a expiry, commit, až pak odpověď. Reuse spotřebovaného refresh v aktivní relaci => revokace session a COMMIT před 401; ne rollback výjimkou. Neznámý/expired/revoked => 401, žádný nový token. Dva současné refresh requesty bez koordinace mohou legitimně vyvolat reuse revokaci; neoslabovat ji tichým grace window bez schválení.

Logout revokuje aktuální relaci, ne všechny relace účtu; 204 i pokud již není platná (po CSRF kontrole). Cookie jako primární identifikátor; Bearer může identifikovat relaci při absenci cookie. Pokud jsou oba platné a odkazují na odlišné relace, odmítnout konflikt a neprovádět nejednoznačnou revokaci; 409 AUTH_SESSION_CONFLICT. Ztracená refresh odpověď může vyžadovat nový login; neprovádět blind retry starého refreshu. Žádné automatické čištění sessions nyní.

## Klient a více záložek
D-39 pro demonstraci vědomě přijímá [riziko XSS popsané OWASP](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html). Skript stejného originu může access token přečíst a odnést. Do localStorage patří jediný záznam s access tokenem a expirací odvozenou jednou z expiresIn. Žádné heslo, profil, refresh token, celý store ani sessionStorage. Záznam ověřit jako nedůvěryhodný vstup, neplatný či expirovaný zahodit. Při nedostupnosti úložiště použít paměť. Bez raw HTML, ověřit CSP a XSS na importovaných datech. Před produkčním použitím přehodnotit perzistenci.

Při F5 a v nové záložce ověřit platný uložený access přes /api/auth/me bez rotace. Pokud chybí nebo je odmítnut, zkusit obnovu přes cookie. Síťová chyba nepotvrzuje odhlášení. Zdrojová záložka aktualizuje Pinia přímo, ostatní při události storage znovu načtou aktuální záznam. Logout vyčistí token, identitu a admin formuláře, zachová katalog. Ignorovat opožděné odpovědi pomocí generace relace a AbortController. Zámek držet do zpracování odpovědi a publikace stavu. Login/refresh/logout bez automatického auth retry. Po 401 z chráněného endpointu jednou obnovit a opakovat pouze při odmítnutí před business operací a v téže relaci. Při 403 neobnovovat. Neopakovat POST po timeoutu naslepo.

Web Locks vyžaduje podporovaný secure context. Událost storage nezaručuje vzájemné vyloučení. Při ztrátě zprávy zůstávají rozhodující stav relace na serveru a kontrola reuse.

## Další hranice
PDO parametry, sort allowlist, validace serverem, DB integrity. Secrets mimo git/image, config mimo public, produkční debug off. Nikdy nelogovat hesla, tokeny, cookies, hashe ani auth headers, ani lokálně; diagnostika jen syntetické hodnoty. Žádné raw request body v logu, frontend bez citlivých console.log, návrh no-console/dev logger. Monolog Request ID a nesenzitivní bezpečnostní události. No-store auth responses; minimalizovat zveřejněné metadata. Závislosti auditovat, nesnižovat bezpečnost kvůli termínu.

## Testy před odevzdáním
Login valid/invalid/generic/rate limit a paralelní pokusy; chybějící/expired/revoked access; absolutní expiry; refresh rotation a starý access neplatný; reuse revokace skutečně commitnuta; transakční rollback; 2 tabs, současné 401, startup, logout během refresh, ztracená odpověď, fallback bez Web Locks; cookie attributes a odstranění; CSRF a CORS preflight/error; XSS plain text, v localStorage jen access a expirace, žádná tajemství v logu; anonymní zápisy blokovány; admin init idempotentní. Testovat izolovaně, ne produkční credentials.

## 5.2 – schválený kontrakt I-01 (17. 12. 2026)

Majitel schválil všech šest bodů. Historie implementace viz [archive/DEVELOPMENT_STATUS.md](archive/DEVELOPMENT_STATUS.md).

1. **Limit přihlášení.** Po kontrole CSRF a vstupu povolit 5 neúspěšných nebo probíhajících pokusů za klouzavých 60 s na IP. Čas měřit od rezervace podle UTC databáze. Tabulka `login_attempts` má UUID v7 jako PK, normalizovanou IP ve VARBINARY(16), čas DATETIME(6), indexy (ip, čas) a (čas). Při výběru IP použít REMOTE_ADDR, hlavičky proxy jen po samostatném nastavení důvěryhodné proxy. Pod krátkým MariaDB GET_LOCK pro databázi a danou IP spočítat neexpirované rezervace a případně vložit jednu v autocommitu. Zámek uvolnit ve finally před Argon2id. Při chybě úložiště či zámku vrátit 503, ověření nespouštět. Úspěch odstraní jen vlastní rezervaci, chyba ji nechá doběhnout. Šestý pokus vrátí 429 a Retry-After v celých sekundách do vypršení nejstarší rezervace (zaokrouhlit nahoru, min. 1), další řádek nevytváří. Zpřístupnit Retry-After přes dev CORS. Při pokusech průběžně mazat po nejvýše 100 expirovaných řádcích. Bez provozu mohou fyzicky zůstat déle. Bez IP v auth_sessions a v aplikačních logách. Pro neznámé jméno použít náhradní Argon2id ověření, stejnou 401 LOGIN_FAILED a stejný limit. Výhodou je sdílení mezi procesy a přežití restartu. Nevýhodou je dočasné omezení celé NAT adresy, uchování IP a slabší ochrana při střídání IP. Alternativní tvrdý limit účtu umožňuje zablokovat jediného správce všem.
2. **CSRF.** Pro POST login, refresh a logout vyžadovat X-CSRF-Protection: 1 a přesný důvěryhodný Origin. Jen při chybějícím Origin lze použít origin z Referer. Neplatný, cizí či null Origin nelze přebít přes Referer. Při selhání 403 před změnou relace i cookie. Samostatný seznam důvěryhodných originů v konfiguraci i při vypnutém CORS. Nepřebírat hodnotu z Host. OPTIONS obsloužit před kontrolami. Zápisy knih jen s Bearer. Bez dalšího CSRF tokenu, ale klienti včetně CLI musí poslat hlavičky.
3. **Cookie.** library_refresh_token, HttpOnly, SameSite=Lax, Secure kromě explicitního lokálního vývoje přes HTTP, Path=/api/auth, bez Domain. Max-Age zaokrouhlit dolů na zbývající sekundy relace. Po logoutu stejný rozsah a Max-Age=0. Auth odpovědi včetně chyb s Cache-Control: no-store. Vývojový frontend a API na stejném hostiteli (např. localhost na dvou portech), požadavky s credentials. Lax vyhovuje společnému webu, omezuje nasazení mezi různými weby.
4. **Záložky.** Jedna sdílená promise pro refresh uvnitř záložky. Jeden exkluzivní Web Lock library-auth přes login, refresh i logout včetně zpracování odpovědi. Po získání znovu ověřit potřebu operace. Znovu načíst localStorage pod zámkem a využít novější platný token téže relace. Změny mezi záložkami oznamuje storage (D-39). Po logoutu zahodit staré odpovědi a nepřijímat aktualizaci tokenu pro neaktivní relaci. Při ztrátě zprávy rozhoduje server. Bez Web Locks jen koordinace uvnitř záložky, při konfliktu nové přihlášení. Výhodou je méně souběhů, nevýhodou možný opakovaný login ve starších prohlížečích.
5. **Ztracená odpověď.** Při nejasném výsledku refresh neprovádět automatický retry, vymazat lokální přihlášení, informovat záložky a vyžádat login. Zachovat přísnou rotaci. Při reuse v aktivní relaci nejprve commit revokace, poté 401. Timeout sám nepotvrzuje revokaci. Po 401 z autentizačního middleware před provedením operace lze zkusit jeden refresh a po jeho úspěchu jednou zopakovat původní požadavek. Nikdy automaticky neopakovat auth operace, 403 ani zápis s nejasným výsledkem. Menší komfort při výpadku, bez výjimky pro opětovné použití tokenu.
6. **Login a logout.** Při úspěšném loginu v jedné transakci nahradit relaci identifikovatelnou podle původní cookie, ostatní zařízení ponechat. Neúspěšný login stav nemění. Logout preferuje cookie, při absenci cookie lze použít platný Bearer. Dvě platné různé relace znamenají 409 AUTH_SESSION_CONFLICT bez revokace a bez změny cookie. Po CSRF kontrole jinak 204 i pro již ukončenou relaci. Cookie nastavit či smazat až po úspěšném dokončení operace. Při nedostupnosti serveru vymazat lokální stav, upozornit na nepotvrzené odhlášení. Výhodou je zachování ostatních zařízení, nevýhodou nutnost ošetřit konflikty v UI.

### Implementace loginu 5.4

CSRF middleware ověřuje samostatný seznam `auth.csrf.trustedOrigins`. Neprázdná proměnná `AUTH_TRUSTED_ORIGIN` jej nahrazuje jedním originem. Produkční seznam je ve výchozím stavu prázdný, login bez konfigurace odmítne požadavek s 403. V development jsou povoleny http://localhost:10000 a http://localhost:8080. Prohlížeč přes CORS může číst Retry-After.

Limiter sjednocuje IPv4 a její IPv4-mapped IPv6 reprezentaci. Používá REMOTE_ADDR, bez podpory důvěryhodné proxy. Na databázový zámek čeká nejvýše dvě sekundy. Odstranění rezervace je součástí transakce zakládající relaci. Přihlášení vrací refresh pouze v cookie. Zbývající dobu od vydání tokenů měří proces monotónním časem, o platnosti relace rozhodují uložené časy UTC z MariaDB.

### Ověření access tokenu 5.5

AuthenticationMiddleware chrání GET /api/auth/me. Přijímá jedinou hlavičku Authorization se schématem Bearer a 64 hex znaky. SessionService při každém požadavku kontroluje hash tokenu, expiraci tokenu i relace a revokaci. Po úspěchu předá ověřené ID uživatele přes atribut PSR-7 požadavku. Cookie ani parametr v URL nemohou nahradit access token. Při neúspěchu middleware zastaví požadavek před controllerem. Veřejný katalog a POST login zůstávají bez Bearer ochrany.

### Obnova relace 5.6

POST /api/auth/refresh vyžaduje stejnou kontrolu CSRF jako login. RefreshController předává SessionService pouze hodnotu z nakonfigurované cookie. Po commitu vystaví TokenResponse stejný formát odpovědi jako login, s novou dvojicí a původním absolutním koncem relace. Odmítnutí nepřepisuje cookie, aby opožděná chyba nemohla smazat novější přihlášení. Při reuse zůstává revokace v databázi rozhodující i v případě, že prohlížeč stále drží cookie.

### Odhlášení 5.7

POST /api/auth/logout používá CsrfMiddleware i bez platných přihlašovacích údajů. Povinná Bearer autentizace by bránila odhlášení po expiraci access tokenu. LogoutController proto čte volitelný Bearer stejným způsobem jako AuthenticationMiddleware. O cílové relaci a případném konfliktu rozhoduje SessionService. Až po úspěchu server odstraní cookie se stejnou cestou jako při loginu a refreshi. Při chybě cookie nepřepisuje.

### Ověřovací scénáře

- MariaDB a PHPUnit – šest souběžných pokusů ze stejné IP, samostatná IP, vypršení okna, odstranění vlastní rezervace po úspěchu, restart, porucha zámku, úklid. Dva refreshe se stejnou cookie, kontrola revokace přes jiné spojení včetně zneplatnění nového accessu.
- HTTP – povolený i cizí origin, chybějící hlavička, null, Referer fallback, preflight, CORS při chybách, Retry-After, no-store, atributy cookie při vytvoření, rotaci a smazání, konec osmihodinové relace, konflikt při logoutu.
- Prohlížeč – dvě záložky, současné 401, F5, logout během refresh, výpadek po commitu, opožděné zprávy, režim bez Web Locks a ověření reálného chování cookies na HTTP i HTTPS.

### Kontrola autentizace 5.8

- HTTP testy ověřují `Cache-Control: no-store` i při selhání startu aplikace a u preflightu všech čtyř auth cest. Cizí origin nedostane oprávnění CORS. Dobu platnosti povolení preflightu nadále určuje `Access-Control-Max-Age`.
- LoginTest kontroluje záznamy Monologu při úspěchu a chybě CSRF. Obsahují ID požadavku, bez testovaného hesla, tokenů a jejich hexadecimálních SHA-256. Úklid odstraní nejvýše 100 starých pokusů na požadavek.
- LogoutTest simuluje ztrátu odpovědi po commitu rotace. Odhlášení se starou cookie zneplatní i novou dvojici tokenů a ponechá druhou relaci funkční.
- Chrome na lokálním HTTP, přímá volání API ve dvou záložkách. Cookie nebyla čitelná přes JavaScript na `/api/auth/me`. Obnova fungovala ve druhé záložce i po opětovném načtení první. Po logoutu další refresh vrátil 401. Atributy mazací cookie kontroluje samostatně Apache test.
- Zbývá ověřit HTTPS a koordinaci požadavků v klientovi včetně scénářů souběhu uvedených výše.

### Kontrola administrátorských endpointů 6.10

- Přidání, import, úprava i smazání knih vyžadují platný access token v hlavičce Authorization. BookAdministrationTest ověřuje všechny čtyři cesty po expiraci access tokenu, po rotaci a po odhlášení. Refresh token použitý jako Bearer i starý access token s platnou refresh cookie vedou k 401 s výzvou Bearer a katalog zůstává beze změny.
- Nový access token po rotaci umožní všechny čtyři zápisy. Test kontroluje, že Monolog nezaznamenal testovací tokeny, názvy ani anotace. Přidání, úprava a smazání zaznamenávají ID uživatele a knihy. U importu ověřuje ImportBooksTest ID uživatele a souhrnné počty.

## Společné nasazení za Nginx – požadavky pro 7.3 až 7.9

Cílovou architekturu popisuje [D-42](DECISIONS.md#d-42). Následující body čekají na implementaci a ověření.

- Z hostitele zpřístupnit pouze Nginx. Přístup k MariaDB má v sestavě pouze backend. Veřejný `config.js` smí obsahovat pouze veřejné hodnoty dle D-41. Do kontextů sestavení nezahrnovat místní soubory s hesly včetně `.env.ide`.
- MariaDB při inicializaci dostane vlastní root heslo. Backend dostane údaje aplikačního účtu a při prvním založení administrátora jeho heslo. Po založení odebrat inicializační heslo a znovu vytvořit backend bez něj. Frontend žádné z těchto údajů nepotřebuje.
- Klient i API používají stejný veřejný origin. V produkci ponechat CORS vypnutý a pro CSRF nastavit přesný HTTPS origin v `AUTH_TRUSTED_ORIGIN`. Pro lokální HTTP platí stávající výjimka pouze v development. Společný origin neruší kontrolu CSRF.
- Přes proxy ověřit předání `Origin`, `Referer`, `X-CSRF-Protection`, `Authorization`, `Cookie` a zpětně `Set-Cookie`, `Cache-Control`, `Retry-After` a `X-Request-ID`. Citlivé hodnoty nesmí skončit v logu. Odpovědi autentizace se nesmějí ukládat do cache.
- Limit přihlášení dnes používá `REMOTE_ADDR`. Za Nginx může více uživatelů sdílet stejný limit. V 7.8 ověřit chování i při podvržených hlavičkách. Zpracování přeposlané IP vyžaduje samostatné nastavení důvěryhodné proxy podle §5.2.
- U importu podle D-37 musí projít i soubor 5 MiB s multipart obálkou. Ověřit hranici požadavku 7 MiB, odpověď 413 a zachování chyb API. Proxy nesmí zaměnit chybu za HTML klienta.

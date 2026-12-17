# Library – datový model

Revize 4 | 17. 12. 2026 | Logický model schválen. Implementace v [migracích](../database/migrations) je ověřena na izolovaných instancích MariaDB, stav konkrétní instalace ukáže Phinx. Zdroj rozhodnutí: DECISIONS.md, business pravidla: REQUIREMENTS.md.

## 1. Konvence

- MariaDB, InnoDB, utf8mb4; konkrétní verze a Unicode case-insensitive, accent-sensitive collation se ověří.
- Tabulky v množném čísle, sloupce snake_case, explicitní názvy `fk_`, `uq_`, `ix_`, `ck_`.
- UUID v7 pro entity, generované aplikací. `user_credentials.user_id` přebírá ID uživatele. API používá kanonický UUID string. Nativní MariaDB `UUID` a `ramsey/uuid` jsou návrhy fyzické implementace; ověřit Phinx a PDO. Žádné druhé numerické ID.
- Čas UTC, DATETIME(6); aplikační vrstva zapisuje UTC, API ISO 8601. Auditní časy dle potřeby. Hard delete, bez obecného soft delete.
- Veškeré změny schématu přes Phinx. Testy proti MariaDB. Nepoužívat SQLite jako náhradu integrační DB.

## 2. ER diagram

```mermaid
erDiagram
    users ||--o| user_credentials : has
    users ||--o{ auth_sessions : opens
    auth_sessions ||--o{ refresh_tokens : rotates
    login_attempts {
        UUID id PK
        VARBINARY ip_address
        DATETIME attempted_at
    }
    users {
        UUID id PK
        VARCHAR username UK
        VARCHAR given_names
        VARCHAR family_name
        DATETIME created_at
        DATETIME updated_at
    }
    user_credentials {
        UUID user_id PK,FK
        VARCHAR password_hash
        DATETIME password_changed_at
    }
    auth_sessions {
        UUID id PK
        UUID user_id FK
        BINARY access_token_hash UK
        DATETIME access_token_expires_at
        DATETIME created_at
        DATETIME expires_at
        DATETIME revoked_at
    }
    refresh_tokens {
        UUID id PK
        UUID session_id FK
        BINARY token_hash UK
        DATETIME created_at
        DATETIME expires_at
        DATETIME consumed_at
    }
    books {
        UUID id PK
        VARCHAR title
        VARCHAR author_given_names
        VARCHAR author_family_name
        SMALLINT publication_year
        TEXT annotation
        DECIMAL rating
        DATETIME created_at
        DATETIME updated_at
    }
```

Rating je nepovinný atribut spravovaný administrátorem. Knihy nemají vazbu na uživatele ani samostatnou tabulku autorů.

## 3. Tabulky

### users

| Sloupec | Typ | NULL | Poznámka |
|---|---|---|---|
| id | UUID | Ne | PK, v7 |
| username | VARCHAR(100) | Ne | UNIQUE, case-insensitive |
| given_names | VARCHAR(255) | Ne | Jméno/jména |
| family_name | VARCHAR(255) | Ne | Příjmení |
| created_at | DATETIME(6) | Ne | UTC |
| updated_at | DATETIME(6) | Ne | UTC |

Pouze výchozí admin inicializovaný při startu. Bez `role`, `can_manage_users`, `is_active`, e-mailu a CRUD uživatelů. V současném rozsahu má každý existující autentizovaný uživatel administrační přístup.

### user_credentials

| Sloupec | Typ | NULL | Poznámka |
|---|---|---|---|
| user_id | UUID | Ne | PK i FK users.id |
| password_hash | VARCHAR(255) | Ne | Argon2id včetně automatického saltu |
| password_changed_at | DATETIME(6) | Ne | UTC |

Vazba 1 : 0..1, lokální admin musí mít právě jeden credential záznam; vynutit při inicializaci transakcí. Žádný samostatný salt/pepper sloupec. FK ON DELETE CASCADE.

### login_attempts (I-01, migrace 20261217000001 v kroku 5.4)

Samostatná tabulka bez FK na uživatele či relaci. `id UUID` (PK, v7), `ip_address VARBINARY(16)` a `attempted_at DATETIME(6)` (UTC), vše NOT NULL. Indexy (ip_address, attempted_at) a (attempted_at). Rezervace vzniká v autocommitu před ověřením hesla. Po úspěchu se odstraní ve stejné transakci jako vytvoření relace. Rollback rezervaci zachová. Při provozu se maže nejvýše 100 expirovaných řádků na pokus. Pro limit se počítá pouze posledních 60 s. Viz SECURITY.md §5.2.

### auth_sessions

| Sloupec | Typ | NULL | Poznámka |
|---|---|---|---|
| id | UUID | Ne | PK, v7 |
| user_id | UUID | Ne | FK users.id |
| access_token_hash | BINARY(32) | Ne | UNIQUE, SHA-256 raw bytes |
| access_token_expires_at | DATETIME(6) | Ne | Nejvýše expires_at relace |
| created_at | DATETIME(6) | Ne | Login UTC |
| expires_at | DATETIME(6) | Ne | Absolutní konec relace |
| revoked_at | DATETIME(6) | Ano | NULL = nerevokována |

Jeden aktuální access token na relaci. Více relací na uživatele povoleno. FK ON DELETE CASCADE.

### refresh_tokens

| Sloupec | Typ | NULL | Poznámka |
|---|---|---|---|
| id | UUID | Ne | PK, v7 |
| session_id | UUID | Ne | FK auth_sessions.id |
| token_hash | BINARY(32) | Ne | UNIQUE, SHA-256 raw bytes |
| created_at | DATETIME(6) | Ne | Vydání UTC |
| expires_at | DATETIME(6) | Ne | Konec relace v aktuálním modelu |
| consumed_at | DATETIME(6) | Ano | NULL = dosud nespotřebován |

Historie refresh tokenů slouží k reuse detection. Revokace na úrovni relace, nikoliv vlastní sloupec revoked_at. FK ON DELETE CASCADE.

### books

| Sloupec | Typ | NULL | Poznámka |
|---|---|---|---|
| id | UUID | Ne | PK, v7 |
| title | VARCHAR(255) | Ne | Povinný, neprázdný |
| author_given_names | VARCHAR(255) | Ne | DEFAULT '', nepovinné v API/UI |
| author_family_name | VARCHAR(255) | Ne | Povinné, neprázdné |
| publication_year | SMALLINT UNSIGNED | Ne | 1 až aktuální rok |
| annotation | TEXT | Ano | Plain text, max. 10 000 znaků |
| rating | DECIMAL(2,1) | Ano | DEFAULT NULL; 0.5–5.0 po 0.5 |
| created_at | DATETIME(6) | Ne | UTC |
| updated_at | DATETIME(6) | Ne | UTC |

Autor je atribut knihy. Více jmen v jednom poli, jednoslovné jméno do příjmení. Bez automatického dělení nestrukturovaného autora nebo ztotožňování aliasů. Import používá author.givenNames a author.familyName; chybějící či null givenNames normalizovat na prázdný řetězec.

## 4. Indexy a constraints

| Tabulka | Název (návrh fyzického jména) | Sloupce / pravidlo |
|---|---|---|
| users | uq_users_username | UNIQUE(username) |
| user_credentials | fk_user_credentials_users | user_id → users.id, DELETE CASCADE |
| auth_sessions | fk_auth_sessions_users | user_id → users.id, DELETE CASCADE |
| auth_sessions | uq_auth_sessions_access_token_hash | UNIQUE(access_token_hash) |
| auth_sessions | ix_auth_sessions_user_id | user_id |
| auth_sessions | ix_auth_sessions_expires_at | expires_at |
| refresh_tokens | fk_refresh_tokens_auth_sessions | session_id → auth_sessions.id, DELETE CASCADE |
| refresh_tokens | uq_refresh_tokens_token_hash | UNIQUE(token_hash) |
| refresh_tokens | ix_refresh_tokens_session_id | session_id |
| books | uq_books_identity | UNIQUE(title, author_given_names, author_family_name, publication_year) |

PK na všech uvedených identifikátorech; FK indexy nevytvářet duplicitně, pokud existují ekvivalentní. Minimální rok lze vynutit CHECK; aktuální rok ověřuje aplikace. CHECK ck_books_rating: rating IS NULL OR (rating BETWEEN 0.5 AND 5.0 AND MOD(rating * 2, 1) = 0). Aplikační validace před převodem na DECIMAL je nutná, aby se nevalidní desetinná čísla nezaokrouhlila. Další indexy podle dotazů/EXPLAIN.

Před uložením normalizovat trim a nadbytečné mezery, chybějící given names na ''. Porovnání case-insensitive a accent-sensitive; otestovat českou diakritiku a Unicode. Fyzickou collation ověřit na skutečné MariaDB. Tři VARCHAR(255) v utf8mb4 mohou zabrat 3060 bajtů + 2 bajty roku v indexovaných hodnotách, tedy těsně pod běžným limitem 3072 bajtů; skutečné limity závisí na konfiguraci/enginu. Ověřit vytvoření indexu a krajní hodnoty. Pokud nefunguje, před změnou schválených délek/unikátnosti předložit návrh uživateli. Nepoužívat prefixový UNIQUE, který by měnil význam duplicity. Konflikt při souběžném zápisu mapovat na 409.

## 5. Životní cyklus autentizace

- Login: ověřit heslo, vytvořit session a první refresh token v transakci. Dva nezávislé 32bajtové náhodné tokeny, hex kódované pro klienta; DB hash `hash('sha256', $token, true)`. Nikdy neukládat ani nelogovat původní hodnoty.
- Access: lookup podle hashe, ověřit access expiry, session expiry a revoked_at, odvodit interní user ID. TTL 900 s, nejvýše konec relace.
- Refresh: ověřit cookie a CSRF dle I-01. Zamknout relaci a atomicky ověřit stav tokenu, označit starý refresh za spotřebovaný, vytvořit nový a přepsat access hash/expiry. Absolutní konec relace zůstává stejný (28800 s od loginu). Právě jeden použitelný refresh token na aktivní relaci je aplikační invariant, testovat souběh.
- Reuse: spotřebovaný refresh v aktivní relaci znamená revokaci celé relace; commit revokace před odpovědí 401 (nesmí se rollbackovat jako obyčejná výjimka). Nejprve se z hashe bez zámku zjistí neměnné ID relace. V transakci se přes FOR UPDATE zamkne nejdřív relace a pak její konkrétní refresh token. Čas UTC se načte z MariaDB až po získání zámků.
- Logout: při konfliktu platných identifikátorů bez změny, jinak revokace aktuální relace a smazání refresh cookie. Ostatní relace neměnit. Access/refresh neplatné po revokaci nebo expiraci.
- Retence: bez automatického úklidu. Historii refreshů zachovat, dokud je relace relevantní. Případný budoucí úklid expirovaných relací přes CASCADE, ne scheduler nyní.

## 6. Migrace a integrační ověření

Pořadí migrací ve 3.5: users → user_credentials → auth_sessions → refresh_tokens → books. Rating zahrnout do první migrace books, pokud dosud nebyla aplikována; jinak samostatná migrace. Inicializace admina po migracích mimo request v jedné transakci; heslo z runtime secretu, opakovaný start nepřepisuje credentials.

Ve 3.5 prošlo vytvoření schématu, rollback a opakované vytvoření na MariaDB 11.0.2 i 11.8.10. Použit nativní UUID a utf8mb4_uca1400_as_ci. Compose 11.8.10 zachoval testovací knihu při opakovaném startu. Phinx navíc spravuje vlastní tabulku phinxlog.

Krok 3.6 ověřil na MariaDB 11.0.2 a 11.8.10 přes PDO návrat UUID v7, binární klíče s nulovými bajty, FK cascade a transakční rollback. Index uq_books_identity rozlišuje Čapek a Capek, sjednocuje rozdíly ve velikosti písmen a zachovává poslední znak ve všech třech polích délky 255. Při souběhu skončí druhý zápis chybou 1062. Pro hledání se osvědčilo explicitní `COLLATE utf8mb4_uca1400_ai_ci` u LIKE. PDO vrací DECIMAL(2,1) jako řetězec, NULL jako null.

Dále testovat v aplikační vrstvě normalizaci vstupu, rating před převodem na DECIMAL, horní mez roku, mapování duplicity na 409, expirované/revokované relace, jednorázovost refreshu a revokaci při reuse, zachování session expiry.

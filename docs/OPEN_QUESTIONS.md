# Library – otevřené otázky
Revize 3 | 15. 12. 2026

## Externí otázky – uzavřeno 5/5
| ID | Odpověď zadavatele (15. 12., přepis uživatele) | Dopad |
|---|---|---|
| Q-01 | Framework ano | Vue 3 |
| Q-02 | TypeScript ano | TS |
| Q-03 | Hodnocení pouze zobrazené, nastavuje administrace | rating atribut |
| Q-04 | JSON formát v naší režii | vlastní schemaVersion 1 |
| Q-05 | Docker má zjednodušit nasazení | žádná povinná samostatná Apache instalace |

## Interní implementační záležitosti
| ID | Co ověřit / dopracovat | Před čím |
|---|---|---|
| I-01 | Web Locks fallback, ztracená refresh odpověď, koordinace login/logout, přesný rate limiter (MariaDB pomocná tabulka je návrh), CSRF a cookie testy | Auth |
| I-02 | DTO detaily, názvy parametrů a error codes z API_DESIGN.md jsou pracovní návrhy; ověřit OpenAPI | Příslušný slice |
| I-03 | Multipart field, limity PHP/Apache, souběžný import, exportní limit a stavový kód; JSON Schema versus částečná validace | Import/export |
| I-04 | Rating uzavřen; ověřit DECIMAL/PDO mapping a CHECK | DB |
| I-05 | MariaDB image, collation pro duplicity a search, UUID mapping Phinx, složený index | Migrace |
| I-06 | PHP a Composer platforma, Argon2id/pdo_mysql, ramsey/uuid, skutečné verze | Instalace |
| I-07 | Skutečná jména/URL repo, build contexts, ports, HTTPS, SPA rewrite. Rozhodnout, odkud aplikace a inicializace MariaDB převezmou společný název databáze (`DB_NAME`). | Compose |
| I-08 | Smart Search algoritmus (tokenizace, LIKE), maximální pageSize 100, debounce, vizuální detaily a hranice layoutu | Katalog |
| I-09 | CI threshold, FE/BE checkout, metadata | P2 |
| I-10 | Export a Storybook pouze při kapacitě; idempotency key navrženo odložit | P2 |
| I-11 | Přesné init/env příkazy, admin jméno, případná změna hesla mimo UI | Bootstrap |
| I-12 | FileMaker: základní zadání známo, skutečný postup/stav a přesná hodina odevzdání nepotvrzeny | Plán |

Nejde o nové externí blokéry. Schválené směry viz DECISIONS.md; dílčí návrhy lze ověřovat v rámci slice, při změně závazného rozhodnutí požádat majitele. Stav implementace evidují DEVELOPMENT_STATUS.md v obou repo.

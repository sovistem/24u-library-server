# Library – požadavky

Revize 3 | 15. 12. 2026 | Odevzdání: 18. 12. 2026

## 1. Zadání (povinné)

Webová aplikace pro evidenci knih, s veřejnou a administrační částí.

### Veřejná část
- Výpis knih: název, autor, rok vydání.
- Detail knihy po kliknutí, např. anotace a hodnocení.
- Možnost tisku seznamu knih.

### Administrace
- Přihlášení.
- Formulář pro přidání nové knihy včetně validace.
- Import knih z připraveného souboru `books.json` (formát a ukázková data navrhujeme sami).

### Technické požadavky
- PHP 8.x, čisté PHP nebo framework.
- SQL databáze: MySQL/MariaDB nebo SQLite.
- Docker + Docker Compose s Apache/PHP; samostatná instalace bez Dockeru není požadována.
- HTML, CSS, JavaScript, SASS (.scss); zadavatel povolil framework i TypeScript.
- Veřejně dostupný Git repozitář a několik commitů zachycujících vývoj.

### Kritéria hodnocení
Přehledné a intuitivní UI, uživatelská přívětivost, použitelnost, dodržení zadání, funkčnost, čistota a srozumitelnost kódu, jednoduchost zprovoznění.

## 2. Dohodnutá doplnění

| ID | Požadavek | Priorita |
|---|---|---|
| R-01 | Kontrola duplicity podle názvu, obou částí jména autora a roku; srozumitelná chyba v klientu. | P1, potvrzeno |
| R-02 | Import nahráním JSON souboru z klienta na server. | P0, potvrzeno |
| R-03 | Editace a mazání knih v administraci (potvrzení před smazáním doporučeno). | P1, potvrzeno |
| R-04 | Automatická databázová migrace při startu/deploymentu. | P1, potvrzeno |
| R-05 | Export knih do kompatibilního JSON, pokud to formát a čas dovolí. | P2, backend implementován 18. 12. 2026 |
| R-06 | Automatické idempotentní založení výchozího admina při prvním startu, heslo ze secretu. | Potvrzeno, součást zprovoznění |
| R-07 | Odhlášení, ochrana administračních operací a bezpečné obnovení autentizace. | Potvrzeno |

## 3. Business pravidla

- Kniha má jednoho autora, jehož jméno a příjmení jsou atributy knihy; křestní jméno je nepovinné, příjmení povinné. Více křestních jmen v jednom poli, jednoslovné jméno v příjmení. Žádné automatické ztotožňování aliasů.
- Název a obě části jména mají max. 255 znaků. Rok vydání 1 až aktuální rok; neznámý rok se nepřijímá. Anotace nepovinná, plain text, nejvýše 10 000 znaků.
- Před kontrolou duplicity normalizovat nadbytečné mezery; nerozlišovat velikost písmen, rozlišovat diakritiku. Chybějící křestní jméno sjednotit na prázdný řetězec v DB. Vynutit UNIQUE v DB i srozumitelnou odpověď API (409).
- Fyzické mazání knih; bez soft delete. Hodnocení nastavuje pouze administrátor: NULL nebo 0,5 až 5 po 0,5. Import používá schemaVersion 1 a strukturovaného autora.
- Jeden výchozí admin, bez UI/API pro správu uživatelů; všechny přihlášené interní účty mají v aktuálním rozsahu přístup k administraci.

## 4. Akceptační kritéria (interní)

- Veřejný návštěvník zobrazí seznam, otevře detail a vytiskne seznam bez administrativních ovládacích prvků.
- Nepřihlášený návštěvník nemůže měnit data ani importovat soubory; ochrana je vynucena serverem.
- Administrátor se přihlásí, přidá validní knihu, nevalidní vstup je odmítnut s vysvětlením.
- Ruční přidání nebo editace nevytvoří duplicitu jiné knihy, včetně autora bez křestního jména.
- Import validního JSON uloží validní knihy a poskytne srozumitelný výsledek; nevalidní položky a duplicity se přeskočí, neočekávaná DB chyba vrátí celou transakci.
- Opakovaný import nevytváří duplicitní knihy.
- Čistá instalace podle finálního README funguje, opakovaný start nepřepíše adminovo heslo a data přetrvají restart kontejneru.
- Pokud bude export implementován, jeho výstup půjde opět importovat.

## 5. Hranice rozsahu

Mimo aktuální implementaci: správa autorů, více autorů na knihu, ISBN, správa uživatelů, registrace, role/oprávnění, externí OAuth/OIDC, export do CSV/PDF (tisk prohlížeče zůstává), automatický deployment, scheduler, microservices. Hodnocení návštěvníky je mimo rozsah. Interně dohodnuty serverové vyhledávání, řazení a stránkování, tisk filtrované množiny, jeden veřejný katalog s admin akcemi, české i18n a responzivita (viz UX_DESIGN.md).

Druhá část zadání ve FileMakeru je samostatný projekt; základní rozsah známe: tabulka Knihy, seznam a detail, minimálně tři ukázkové knihy. Je nutné vyhradit jí čas před společným termínem. Rozšíření Library nesmí ohrozit povinné části obou zadání.

Viz `DECISIONS.md`, `DATA_MODEL.md`, `API_DESIGN.md`. Historie plánu: `archive/ROADMAP.md`.

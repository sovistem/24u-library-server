# Library • 3.3 – Docker pro začátečníky

Český export vysvětlení z 16. 12. 2026. Původní sestavení běželo na PHP 8.5.13 ARM64. Lokální PHP bylo 8.6.0. Při přechodu na část 3.4 jsme sjednotili Dockerfile s lokální řadou PHP 8.6. Ukázky níže používají aktualizovanou verzi. Tag `3.3` v příkazech označuje část projektu, verzi PHP vybírá `FROM`.

## Co vzniklo

| Soubor | Úloha |
|---|---|
| [Dockerfile](../Dockerfile) | Předpis pro sestavení backendu |
| [.dockerignore](../.dockerignore) | Výběr souborů pro sestavení |
| [docker/apache.conf](../docker/apache.conf) | Veřejný adresář a směrování do Slimu |
| [tests/Docker/smoke.sh](../tests/Docker/smoke.sh) | Automatické ověření výsledného obrazu |
| [README.md](../README.md) | Příkazy pro vývojáře |
| [DEVELOPMENT_STATUS.md](../DEVELOPMENT_STATUS.md) | Výsledky a neověřené kroky |

## Čtyři základní pojmy

| Pojem | Význam | Přibližná analogie v .NET |
|---|---|---|
| Dockerfile | Textový recept pro sestavení | Build skript |
| Image (obraz) | Sestavená aplikace, runtime a systémové knihovny | Výstup dotnet publish doplněný o prostředí |
| Container (kontejner) | Instance vytvořená z obrazu | Spuštěná instance aplikace |
| Registry | Úložiště obrazů | Obdoba registru NuGet balíčků |

```text
Dockerfile + soubory projektu
           │ docker build
           ▼
   Obraz Linux + Apache + PHP + aplikace
           │ docker run
           ├───────────────┐
           ▼               ▼
     Kontejner A     Kontejner B
```

Jeden obraz můžeš spustit vícekrát. Každý kontejner může dostat jiné proměnné prostředí a jiný port.

## Dockerfile krok za krokem

Používáme vícefázové sestavení (multi-stage build). V .NET se podobně kombinuje obraz SDK pro sestavení a ASP.NET pro běh aplikace.

```text
php:8.6-apache
      │
      ▼
     base ───────────────┐
      │                  │
      ▼                  ▼
 dependencies ─────► runtime
              vendor/    │
                         ▼
                   výsledný obraz
```

### 1. Základní obraz

```dockerfile
FROM php:8.6-apache AS base
```

`FROM` zahajuje etapu. Docker použije oficiální obraz PHP s Apache a pojmenuje etapu `base`. Tag vybírá řadu PHP 8.6. Číslo opravné verze se při aktualizaci obrazu může změnit. Původní volba PHP 8.5 vycházela z minimálních požadavků knihoven v composer.lock.

### 2. Pracovní adresář

```dockerfile
WORKDIR /var/www/html
```

Podobně jako `cd` určuje výchozí adresář pro následující příkazy. Cesta patří do prostředí obrazu. Projekt na Macu může ležet kdekoliv.

### 3. PHP a rozšíření

```dockerfile
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && docker-php-ext-install pdo_mysql \
    && php -r 'exit(in_array("argon2id", password_algos(), true) ? 0 : 1);'
```

`RUN` provádí příkaz během sestavení. Zpětné lomítko pokračuje na dalším řádku. Operátor `&&` pustí další příkaz jen po úspěchu předchozího.

1. `cp` aktivuje produkční šablonu php.ini. Aplikační prostředí `APP_ENV` a YAML spravujeme samostatně.
2. `docker-php-ext-install` přidá ovladač pro komunikaci s MariaDB. Cesta dotazu je PdoFactory → PDO → pdo_mysql → MariaDB. V .NET podobnou roli plní MySqlConnector.
3. `php -r` spustí krátký PHP program. Při dostupném Argon2id vrátí 0, jinak vrátí 1 a sestavení se zastaví. Chybějící podporu hashování tak zjistíme už při sestavení.

### 4–6. Příprava nástrojů pro instalaci knihoven

```dockerfile
FROM base AS dependencies
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
```

4. `FROM base AS dependencies` převezme stejné PHP a rozšíření, na kterých aplikace poběží.
5. `COPY --from=composer:2` vezme spustitelný soubor Composeru z jiného obrazu a uloží ho do /usr/local/bin.
6. Debian používá správce balíčků APT. `apt-get update` obnoví seznam balíčků. Instalace s `-y` automaticky potvrdí výběr a `--no-install-recommends` vynechá doporučené doplňky. Composer využije unzip k rozbalení archivů. Poslední příkaz uklidí seznamy APT v této etapě.

### 7–8. Instalace knihoven a vrstvy

```dockerfile
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-plugins --no-scripts \
    && composer check-platform-reqs --no-dev
```

`COPY` přenese dva soubory do pracovního adresáře. Composer podle lock souboru nainstaluje konkrétní verze knihoven do vendor/.

| Přepínač | Účel |
|---|---|
| --no-dev | Vynechá vývojové balíčky včetně PHPUnit |
| --prefer-dist | Upřednostní archivy |
| --no-interaction | Nebude čekat na vstup |
| --no-progress | Omezí výpis stahování |
| --no-plugins | Nespustí pluginy při instalaci |
| --no-scripts | Nespustí automatické skripty projektu při instalaci |

`composer check-platform-reqs --no-dev` ověří požadavky produkčních balíčků proti skutečnému PHP a rozšířením.

Docker ukládá změny souborů do vrstev. Když se vstupy instrukce nezměnily, může použít uložený výsledek (cache). Proto kopírujeme soubory Composeru před zdrojovým kódem. Úprava HealthController.php pak sama o sobě nevyžaduje novou instalaci balíčků.

Při druhém sestavení v části 3.3 se změnila jen konfigurace Apache. U instalace balíčků a kopírování PHP zdrojů Docker vypsal `CACHED`. Znovu provedl kopírování apache.conf a kontrolu syntaxe. Sestavení s následným HTTP testem trvalo přibližně 2,4 sekundy.

### 9–13. Výsledný obraz

```dockerfile
FROM base AS runtime
COPY --from=dependencies /var/www/html/vendor/ ./vendor/
COPY config/ ./config/
COPY src/ ./src/
COPY resources/ ./resources/
COPY public/ ./public/

# 5. Serve only public/ and keep Apache running as the container process.
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
RUN apache2ctl configtest
CMD ["apache2-foreground"]
```

9. Etapa runtime opět vychází z base. Instalátor Composer a pomocné nástroje přidané v dependencies zůstanou v sestavovací etapě.
10. Z dependencies převezmeme vendor/ včetně autoload.php.
11. Přidáme YAML konfiguraci, PHP třídy, šablonu Swaggeru a veřejný vstup aplikace. Migrace a frontend přijdou v dalších částech.
12. Nahradíme výchozí konfiguraci Apache. `apache2ctl configtest` ověří syntaxi ještě při sestavení.
13. `CMD` určuje výchozí příkaz při spuštění kontejneru. Apache běží v popředí. Když jeho hlavní proces skončí, kontejner se zastaví.

## Apache a veřejný adresář

```apache
ServerName localhost

<VirtualHost *:80>
    DocumentRoot /var/www/html/public

    <Directory /var/www/html/public>
        Options -Indexes -MultiViews
        AllowOverride None
        Require all granted

        # Pass paths without a matching file to Slim.
        FallbackResource /index.php
    </Directory>
</VirtualHost>
```

`ServerName` určuje výchozí jméno serveru. VirtualHost obsluhuje port 80. `DocumentRoot` zpřístupňuje pouze public/. Volba -Indexes vypne výpisy adresářů a -MultiViews automatické hledání podobně pojmenovaných souborů. AllowOverride None vypíná přepisování přes .htaccess. Require all granted povoluje přístup do veřejného adresáře.

```text
/var/www/html/
├── config/       mimo veřejný adresář
├── src/
├── vendor/
├── resources/
└── public/       veřejný adresář
    └── index.php
```

Pro GET /api/health Apache nenajde soubor. FallbackResource předá požadavek do public/index.php. Slim vybere HealthController a vrátí `{"status":"ok"}`. Společnému vstupnímu bodu se říká Front Controller.

## Co Docker dostane při sestavení

`.gitignore` řídí sledování souborů v Gitu. `.dockerignore` filtruje soubory dostupné pro sestavení (build context).

```dockerignore
# Only send the files required by the backend build.
**
!composer.json
!composer.lock
!config/
!config/appsettings*.yaml
!docker/
!docker/apache.conf
!public/
!public/index.php
!resources/
!resources/swagger/
!resources/swagger/index.html
!src/
!src/**/*.php
```

Pravidlo `**` vyloučí vše. Vykřičník povolí konkrétní výjimku. Lokální .env, Git, nastavení IDE, vendor/, testy, dokumentace a logy zůstanou mimo sestavení. Při přidání migrací bude potřeba seznam rozšířit.

## Praktické vyzkoušení bez databáze

V terminálu PhpStormu přejdi do kořene backendu. Spusť Docker Desktop.

```sh
docker build -t library-backend:3.3 .
docker image ls
```

`build` sestaví obraz, `-t` přiřadí název a tag. Tečka označuje aktuální složku jako zdroj souborů. Druhý příkaz vypíše lokální obrazy.

```sh
docker run --rm \
  -p 127.0.0.1:8080:80 \
  -e APP_ENV=production \
  -e DB_NAME=library_test \
  -e DB_USERNAME=test_user \
  -e DB_PASSWORD=synthetic \
  library-backend:3.3
```

`run` vytvoří a spustí kontejner. `--rm` ho po zastavení odstraní. Parametr `-e` předá proměnnou při startu. Údaje jsou umělé, endpoint health žádnou DB neotevírá.

```text
Mac 127.0.0.1:8080 → Docker → port 80 → Apache → Slim
```

Adresa 127.0.0.1 omezí přístup na vlastní počítač. Pokud je port obsazený, změň 8080 na 8081 i v URL. V druhém terminálu spusť následující příkaz nebo adresu otevři v prohlížeči.

```sh
curl -i http://127.0.0.1:8080/api/health
```

Očekávej HTTP 200 a `{"status":"ok"}`. V prvním terminálu ukonči Apache pomocí Ctrl+C. Image zůstane uložený.

## Automatické ověření

```sh
sh tests/Docker/smoke.sh
```

Skript zvolí dočasný lokální port, počká na Apache, otestuje odpověď, neveřejné cesty a prostředí PHP. Po testu kontejner zastaví a odstraní.

Původní výsledky části 3.3 na ARM64 s PHP 8.5.13 byly následující.

| Kontrola | Výsledek |
|---|---|
| Dvě sestavení a dva testy kontejneru | Úspěch |
| Apache, Composer a kontrola platformy | Úspěch |
| pdo_mysql, Argon2id | Dostupné |
| /api/health | Očekávaný JSON |
| /.env, /composer.lock, /config/appsettings.yaml, /vendor/autoload.php, /api/swagger v produkci | Všech pět HTTP 404 |
| Lokální .env, Composer, PHPUnit | Ve výsledném prostředí nenalezeny na testovaných cestách |
| composer test | 122 testů, 429 kontrol |
| sh -n tests/Docker/smoke.sh a kontrola Git diff | Úspěch |

AMD64 v tomto kroku nebylo ověřeno. Aktuální výsledky po změně PHP jsou v [historii vývoje](../DEVELOPMENT_STATUS.md).

## Pokračování v části 3.4

```text
Mac → backend:80 → mariadb:3306 → volume database
          └── společná síť Compose ──┘
```

Compose propojí obě služby na společné síti. Backend vyhledá server podle názvu služby mariadb. Kontrola připravenosti umožní počkat na databázi. Volume ukládá data odděleně od životního cyklu kontejneru. Příkazy najdeš v [README](../README.md).

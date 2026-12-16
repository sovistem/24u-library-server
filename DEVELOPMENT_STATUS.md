# Stav vývoje backendu

16. 12. 2026 · Odevzdání 18. 12. 2026 · Vyhradit čas také na FileMaker.

## Aktuální stav

- V pracovním stromu jsou dokumenty revize 3 v `docs/`, ukázková data a schéma v `examples/`.
- Slim obsluhuje `GET /api/health`. Uživatel ověřil lokální HTTP, předchozí CLI simulace vrátila 200 a `{"status":"ok"}`.
- Composer závislosti včetně PHP-DI, Symfony YAML, phpdotenv, Monologu, Phinx, Respect/Validation, swagger-php, PHPUnit a ramsey/uuid jsou lokálně instalované.
- Bootstrap zatím konfiguraci ani DI nepoužívá a Slim zobrazuje detaily chyb. Docker, migrace, katalog, autentizace a import zatím chybí.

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

Externí otázky jsou uzavřené. Zbývá ověřit audit závislostí, čistou instalaci, HTTP po změně autoloadu, Docker a frontend. Kód a komentáře psát anglicky, používat čitelné názvy a jednoduché postupy. Finální README bude anglicky.

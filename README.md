# Library REST API

Library is a book catalog with a public browsing and printing interface and an authenticated workflow for adding and importing books.

**Development status · 16 December 2026.** The Slim backend exposes `GET /api/health`. The configuration loader and its unit tests work independently. The HTTP entry point still enables detailed errors and does not use the loader yet. Keep the server on localhost.

## Run locally

Use Composer and a PHP installation compatible with `composer.lock`. The unit suite has been tested on PHP 8.6.0. Run these commands from the backend repository root.

```sh
composer install
composer check-platform-reqs --lock
composer test
php -S localhost:8080 -t public
```

In a second terminal, run `curl -i http://localhost:8080/api/health`. Expect HTTP 200 and `{"status":"ok"}`. The health route checks the HTTP application only. It does not check the database or configuration. The root path may return 404.

For PhpStorm's PHP Built-in Web Server configuration, use host `localhost`, port `8080` and document root `public/`. The health route and unit tests need neither a local `.env` file nor a running database.

## Configuration

[ConfigurationLoader](src/Configuration/ConfigurationLoader.php) takes the absolute backend project root. With Composer's autoloader registered, application code can read typed settings as follows.

```php
use Library\Configuration\ConfigurationLoader;

$configuration = (new ConfigurationLoader($projectRoot))->load();
$debug = $configuration->app->debug;
$host = $configuration->database->host;
$accessLifetime = $configuration->tokens->accessTokenTtlSeconds;
```

`load()` returns a readonly [Configuration](src/Configuration/Configuration.php). It validates the selected environment, application metadata, database connection settings and token limits without connecting to MariaDB. Invalid settings throw `ConfigurationException`. Use `loadSettings()` only to inspect the merged YAML in code. It omits environment overrides for database settings and does not perform typed validation. Never log the entire configuration.

### Local setup and precedence

To exercise `load()` locally, copy [.env.example](.env.example) to `.env` only if you have no existing file. Fill in a private application database password. Keep the file outside Git and Docker build contexts.

```sh
cp -n .env.example .env
```

Runtime variables take precedence over local `.env` values. An explicitly empty value overrides lower-priority values and fails validation for required settings. An unset `APP_ENV` selects production. The example file selects development.

The loader reads [appsettings.yaml](config/appsettings.yaml) and then the required `config/appsettings.{environment}.yaml`. Nested mappings merge recursively. Lists are replaced in full, including by `[]`. An empty mapping `{}` keeps inherited mapping entries. Quote version strings and leave YAML integers and booleans unquoted.

| APP_ENV | Default host | Port | Debug |
|---|---|---:|---|
| development | localhost | 3306 | on |
| testing | localhost | 3306 | off |
| production | mariadb | 3306 | off |

The testing file inherits the base settings. Selecting `testing` alone does not isolate a database. Future integration tests must use dedicated credentials and an isolated MariaDB instance.

| Variable | Purpose |
|---|---|
| `DB_HOST`, `DB_NAME` | Optional overrides for the YAML host and database name |
| `DB_PORT` | Optional decimal port from 1 through 65535 |
| `DB_USERNAME`, `DB_PASSWORD` | Required application credentials from runtime variables or `.env` |
| `DB_ROOT_PASSWORD` | Reserved for MariaDB initialization |
| `INITIAL_ADMIN_USERNAME`, `INITIAL_ADMIN_PASSWORD` | Reserved for the future administrator setup command |

The loader enforces UTC, the PDO `mysql` driver, `utf8mb4` and disabled production debug output. Tokens require 32 random bytes. Access lifetime is 1–900 seconds and cannot exceed the session lifetime of 1–28800 seconds. These are configuration checks. Authentication, cookie handling, CORS, import, logging and Swagger are still pending.

## Tests and checks

[phpunit.xml](phpunit.xml) loads Composer's autoloader, discovers the `Unit` suite in `tests/Unit` and stores PHPUnit's cache in the ignored `.phpunit.cache/` directory. Tests use temporary directories and synthetic credentials. One test runs in a child process to isolate changes to process variables.

```sh
composer test
vendor/bin/phpunit
composer test -- --filter ConfigurationLoaderTest
vendor/bin/yaml-lint config
composer validate
```

The first two commands run the same suite. Use the filter to focus on file loading, environment precedence and typed configuration. Run `composer audit` separately to check dependency advisories.

## Planned features and deployment

The public catalog will support list, detail and filtered printing. Administrators will sign in, add validated books and upload JSON. The [example file](examples/books.json) and [schema](examples/books.schema.json) define version 1 of the import format with a limit of 5 MiB and 1000 books. Editing and deletion are planned extensions. Export is optional.

The backend uses Slim 4 and PSR-7. Composer also provides PHP-DI, Symfony YAML, phpdotenv, Monolog, Phinx, Respect/Validation, ramsey/uuid, swagger-php and PHPUnit. The separate frontend targets Vue 3, Vite, TypeScript, PrimeVue, SCSS, Router, Pinia, Axios and vue-i18n.

The planned deployment uses sibling backend and frontend repositories, Apache/PHP and MariaDB with persistent storage. Compose will run migrations and initialize the first administrator before Apache starts. Repeated starts must preserve credentials and data. Docker files and verified clean-install instructions are pending.

## Project references

See [development status](DEVELOPMENT_STATUS.md), [requirements](docs/REQUIREMENTS.md), [decisions](docs/DECISIONS.md), [open questions](docs/OPEN_QUESTIONS.md), [roadmap](docs/ROADMAP.md), [data model](docs/DATA_MODEL.md), [API](docs/API_DESIGN.md), [security](docs/SECURITY.md), [UX](docs/UX_DESIGN.md) and [agent instructions](AGENTS.md).

### Release checklist

- [ ] Publish repository links and compatible revisions.
- [ ] Verify a clean installation, ports, HTTPS, runtime secrets, migrations, administrator login and persistence after restart.
- [ ] Document verified frontend, API, Swagger and isolated integration test commands.
- [ ] Exercise the public catalog, printing, validation, duplicate handling and import.
- [ ] Check Git and image contents for secrets and remove obsolete planning notes.

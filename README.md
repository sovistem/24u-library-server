# Library REST API

Library is a book catalog with a public browsing and printing interface and an authenticated workflow for adding and importing books.

**Development status · 16 December 2026.** Slim routes `GET /api/health` to [HealthController](src/Controllers/HealthController.php) through PHP-DI. The HTTP bootstrap validates configuration on every request. Keep the development server on localhost.

## Run locally

Use Composer and a PHP installation compatible with `composer.lock`. The unit and HTTP suites have been tested on PHP 8.6.0. Run these commands from the backend repository root.

```sh
composer install
composer check-platform-reqs --lock
composer test
cp -n .env.example .env
```

Set a private `DB_PASSWORD` in the local `.env` and check that `DB_USERNAME` is set. The copy command preserves an existing file. If you already provide both credentials through the process environment, you can skip the copy. Start the server from the repository root.

```sh
php -S localhost:8080 -t public public/index.php
```

In a second terminal, run `curl -i http://localhost:8080/api/health`. Expect HTTP 200 and `{"status":"ok"}`. The endpoint requires a successful bootstrap but opens no database connection. The root path may return 404.

For PhpStorm's PHP Built-in Web Server configuration, use host `localhost`, port `8080` document root `public/` and router script `public/index.php`. The unit tests run without a local `.env` or database.

## OpenAPI and Swagger UI

Start the server with `APP_ENV=development` and open [Swagger UI](http://localhost:8080/api/swagger). Expand **Health → GET /api/health**, choose **Try it out**, then **Execute**. Expect HTTP 200 and `{"status":"ok"}`. The [OpenAPI 3.1.0 document](http://localhost:8080/api/openapi.json) is also available directly.

The YAML boolean `swagger.enabled` controls the UI, the document and both asset routes. It defaults to true in development and false in testing and production. Disabled routes return 404. Composer installs Swagger UI locally. Only the stylesheet and JavaScript bundle are served from the package. External validation and authorization persistence are disabled.

To document a new operation, agree on the contract in [API design](docs/API_DESIGN.md), register the Slim route and add an `OpenApi\Spec` operation attribute to the controller method. See [HealthController](src/Controllers/HealthController.php). Give each operation a stable, unique ID. Use explicit public descriptions where internal PHPDoc should stay private. The [generator](src/OpenApi/OpenApiDocumentGenerator.php) scans `src/` on document requests and reads the title and version from application settings. No generated JSON needs to be committed.

Run `composer test -- --filter OpenApiDocumentGeneratorTest` to compare documented method/path pairs with the application routes registered when Swagger is disabled. Run `composer test -- --filter SwaggerControllerTest` to check the HTTP contract and asset access.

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

### Dependency injection

[ApplicationFactory](src/Bootstrap/ApplicationFactory.php) loads configuration, creates the container and registers [routes](src/Bootstrap/Routes.php) and middleware. Tests call `fromConfiguration()` to exercise the same HTTP pipeline with isolated settings. Only `public/index.php` runs the application.

If bootstrap fails before Slim can handle a request, the entry point returns a generic HTTP 500 problem response and logs the exception class. Check the selected YAML files and required environment variables first. Bootstrap errors occur before the request ID middleware runs.

[ContainerFactory](src/Bootstrap/ContainerFactory.php) accepts a validated configuration and builds a PSR-11 container. It registers the configuration, environment and typed options, including `SwaggerOptions`. Services can request the specific options they need through typed constructor parameters. PHP-DI resolves concrete classes automatically. The tests exercise this setup with Slim using synthetic settings.

### Problem Details

Slim returns `application/problem+json` for routing and controller exceptions, even when the client requests HTML. The response omits exception messages and stack traces regardless of `app.debug`. Use `requestId` to find the corresponding log entry. It matches the `X-Request-ID` response header.

```json
{"type":"about:blank","title":"Not Found","status":404,"code":"NOT_FOUND","requestId":"019b1234-5678-7abc-8901-234567890abc"}
```

A disallowed method returns 405 with `METHOD_NOT_ALLOWED` and an `Allow` header. Unexpected exceptions return 500 with `INTERNAL_SERVER_ERROR`.

### CORS

Development allows credentialed requests from `http://localhost:5173`. If Vite uses another port, update `cors.allowedOrigins` in `config/appsettings.development.yaml`. Use the exact scheme, host and port without a trailing slash. Production and testing disable CORS by default.

The middleware answers preflight requests with 204 before routing. Only approved origins, methods and request headers receive permission. A denied preflight has no CORS permission headers. Ordinary requests still reach the application. Allowed origins can read `X-Request-ID` even on Problem Details responses. CORS controls browser access to responses. Authentication and CSRF checks are separate. Allowing the proposed `X-CSRF-Protection` header does not validate it.

### Local setup and precedence

Use [.env.example](.env.example) as a template. Keep `.env` outside Git and Docker build contexts.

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

The loader enforces UTC, the PDO `mysql` driver, `utf8mb4` and disabled production debug output. Tokens require 32 random bytes. Access lifetime is 1–900 seconds and cannot exceed the session lifetime of 1–28800 seconds. These are configuration checks. Authentication, cookie handling and import are still pending.

### Logging

Inject `Psr\Log\LoggerInterface` to use the shared Monolog logger. The YAML `logging` section controls the channel, minimum lowercase PSR-3 level, format and destination. Timestamps use UTC.

| Environment | Minimum level | Format | Output |
|---|---|---|---|
| development | debug | text | stderr |
| testing | warning | json | stderr |
| production | info | json | stderr |

Set `logging.output` to `file` for daily rotation. The default `logging.file.path` is `var/log/library.log`, relative to the project root. Use a simple `.log` filename under `var/log/` and give the PHP process write access. `logging.file.maxFiles` must be positive and defaults to 7. A failed write emits a generic PHP error log entry.

Slim logs HTTP exceptions with a fixed message, status code and exception class. Client errors use notice and server errors use error. Bootstrap failures before the logger exists still use PHP's error log. Use static messages and explicitly selected safe context fields. Monolog does not automatically redact arbitrary context. Never pass exception objects, credentials, tokens, cookies, headers, raw URLs or request bodies to the logger.

Slim generates a fresh UUID v7 for each request and returns it in `X-Request-ID`, including on handled errors. Incoming IDs are always ignored, even when valid. Handlers can read `$request->getAttribute('requestId')`.

Under `logging.request`, `enabled` controls the info-level completion record. Its status code reflects the final response. `includeDuration` adds elapsed milliseconds (`durationMs`) measured around the Slim pipeline, excluding response transmission. `includeRequestId` adds `requestId` to completion and exception records. All three default to true. Disabling completion records leaves exception logging and the response header active.

## Tests and checks

[phpunit.xml](phpunit.xml) loads Composer's autoloader, discovers the `Unit` suite in `tests/Unit` and stores PHPUnit's cache in the ignored `.phpunit.cache/` directory. Tests use temporary directories and synthetic credentials. One test runs in a child process to isolate changes to process variables.

```sh
composer test
vendor/bin/phpunit
composer test -- --filter ConfigurationLoaderTest
vendor/bin/yaml-lint config
composer validate
```

The first two commands run the same suite. Use the filter to focus on file loading, environment precedence and typed configuration. Run `composer audit --locked` separately to check dependency advisories.

### HTTP smoke tests

Run the [HTTP suite](tests/Http/HttpServerTest.php) separately. It needs permission to start child processes, create symbolic links and listen on loopback. PHP must allow HTTP streams (`allow_url_fopen`). The default `composer test` command requires no listening port.

```sh
vendor/bin/phpunit tests/Http --fail-on-all-issues
```

Each test starts PHP on an automatically assigned port on `127.0.0.1` and stops it during teardown. The temporary project copies `public/index.php`, links the installed dependencies and YAML configuration and uses synthetic credentials. It does not read the project's `.env` or connect to a database. No separate server is needed.

The suite checks development preflight, health, 405 Problem Details, request IDs, OpenAPI and Swagger UI assets. It also checks production health, disabled CORS and documentation, and the generic 500 response when configuration fails before Slim starts. These checks cover HTTP responses. Use the Swagger UI steps above for a browser check.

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

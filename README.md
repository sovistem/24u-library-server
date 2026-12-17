# Library REST API

Library is a book catalog with a public browsing and printing interface and an authenticated workflow for adding and importing books.

**Development status · 17 December 2026.** The public book list is available at `GET /api/books`. Slim routes `GET /api/health` to [HealthController](src/Controllers/HealthController.php) through PHP-DI. The HTTP bootstrap validates configuration on every request. Keep the development server on localhost.

## Run locally

Use Composer and a PHP installation compatible with `composer.lock`. The unit and HTTP suites have been tested on PHP 8.6.0. Run these commands from the backend repository root.

```sh
composer install
composer check-platform-reqs --lock
composer test
cp -n .env.example .env
```

Set a private `DB_PASSWORD` in the local `.env` and check that `DB_NAME` and `DB_USERNAME` are set. If you have an older `.env`, add `DB_NAME=library` or use the name of your existing database. The copy command preserves an existing file. If you already provide all three values through the process environment, you can skip the copy. Start the server from the repository root.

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

Development allows credentialed requests from `http://localhost:5173`. If Vite uses another port, update `cors.allowedOrigins` and `auth.csrf.trustedOrigins` in `config/appsettings.development.yaml`. Use the exact scheme, host and port without a trailing slash. Production and testing disable CORS by default.

The middleware answers preflight requests with 204 before routing. Only approved origins, methods and request headers receive permission. A denied preflight has no CORS permission headers. Ordinary requests still reach the application. Allowed origins can read `X-Request-ID` and `Retry-After` even on Problem Details responses. CORS controls browser access to responses. Authentication and CSRF checks are separate. The CSRF middleware validates the header on login.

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
| `DB_HOST` | Optional override for the YAML host |
| `DB_NAME` | Required database name from runtime variables or `.env`. There is no YAML fallback. |
| `DB_PORT` | Optional decimal port from 1 through 65535 |
| `DB_USERNAME`, `DB_PASSWORD` | Required application credentials from runtime variables or `.env` |
| `DB_ROOT_PASSWORD` | Required by Compose for MariaDB initialization only |
| `AUTH_TRUSTED_ORIGIN` | One trusted browser origin overriding the YAML list. Use HTTPS in production and omit the trailing slash. |
| `INITIAL_ADMIN_USERNAME`, `INITIAL_ADMIN_PASSWORD` | Startup username (default `admin`) and first-start password for `bin/initialize.php` |

The loader enforces UTC, the PDO `mysql` driver, `utf8mb4` and disabled production debug output. Tokens require 32 random bytes. Access lifetime is 1–900 seconds and cannot exceed the session lifetime of 1–28800 seconds. These are configuration checks. Login and session management are implemented. Authenticated book operations and import endpoints are pending.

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

With a migrated MariaDB database, try `curl 'http://localhost:8080/api/books?search=frank+herbert&page=1&pageSize=10&sortBy=title&sortDirection=asc'`. The response contains `items` and `pagination`. Each search word must match the title, author or year. Search ignores case and accents. Sort by `title`, `author` or `publicationYear`. The default page size is 10 and the maximum is 100. Invalid parameters return HTTP 422 with field errors.

Use an `id` from the list to request `GET /api/books/{id}`. The public detail includes the list fields, nullable plain-text `annotation`, and UTC timestamps `createdAt` and `updatedAt`. An unknown book or invalid UUID v7 returns HTTP 404 with `NOT_FOUND`.

For browser printing, try `curl 'http://localhost:8080/api/books/print?search=frank+herbert&sortBy=title&sortDirection=asc'`. The public endpoint returns all matching list items in catalog order as JSON. It ignores `page` and `pageSize` and omits pagination metadata. An empty result is `{"items":[]}`. The frontend handles print layout and the browser print dialog.

Administrators can sign in. Book creation and JSON import are planned. The [example file](examples/books.json) and [schema](examples/books.schema.json) define version 1 of the import format with a limit of 5 MiB and 1000 books. Editing and deletion are planned extensions. Export is optional.

The backend uses Slim 4 and PSR-7. Composer also provides PHP-DI, Symfony YAML, phpdotenv, Monolog, Phinx, Respect/Validation, ramsey/uuid, swagger-php and PHPUnit. The separate frontend targets Vue 3, Vite, TypeScript, PrimeVue, SCSS, Router, Pinia, Axios and vue-i18n.

The local Compose configuration passes the same value to PHP as `DB_NAME` and to MariaDB as `MARIADB_DATABASE` for initialization. Changing this value later does not rename a database on an existing volume.

The planned deployment uses sibling backend and frontend repositories, Apache/PHP and MariaDB with persistent storage. Compose runs Phinx and administrator initialization before Apache starts. Frontend packaging is still pending.

## Project references

See [development status](DEVELOPMENT_STATUS.md), [requirements](docs/REQUIREMENTS.md), [decisions](docs/DECISIONS.md), [open questions](docs/OPEN_QUESTIONS.md), [roadmap](docs/ROADMAP.md), [data model](docs/DATA_MODEL.md), [API](docs/API_DESIGN.md), [security](docs/SECURITY.md), [UX](docs/UX_DESIGN.md) and [agent instructions](AGENTS.md).

### Release checklist

- [ ] Publish repository links and compatible revisions.
- [ ] Verify a clean installation, ports, HTTPS, runtime secrets, migrations, administrator login and persistence after restart.
- [ ] Document verified frontend, API, Swagger and isolated integration test commands.
- [ ] Exercise the public catalog, printing, validation, duplicate handling and import.
- [ ] Check Git and image contents for secrets and remove obsolete planning notes.

## Local backend and MariaDB with Compose

See the [Czech Docker walkthrough](docs/DOCKER_3_3.md) for the standalone image. To run both services, start Docker and run `cp -n .env.example .env` from the backend root if needed. Set DB_NAME, DB_USERNAME and separate private DB_PASSWORD, DB_ROOT_PASSWORD and INITIAL_ADMIN_PASSWORD values before first start. Keep the application account distinct from root. Use single quotes for literal values containing dollar signs. The template selects local development. Set BACKEND_PORT if 8080 is busy.

```sh
docker compose config -q
docker compose up --build -d --wait
docker compose ps
curl -i http://127.0.0.1:8080/api/health
docker compose down
```

1. Validate quietly to avoid printing resolved credentials. Compose reads the host environment and local .env. Only explicitly mapped variables reach each container.
2. Build the backend and start both services in the background. The MariaDB health check waits for a connection and InnoDB initialization before Compose runs migrations and administrator initialization in sequence.
3. Check service status. The backend uses mariadb:3306 on the default Compose network in every environment. Only Apache publishes a host port, bound to loopback.
4. Check HTTP routing using the selected port. Health opens no DB connection.
5. Stop and remove the containers and network. The named database volume mounted at /var/lib/mysql survives. Use the same Compose project and credentials on subsequent starts. Editing initialization variables does not update existing accounts or rename databases.

For a separate end-to-end check run `sh tests/Docker/compose.sh` with Docker Compose, OpenSSL and curl installed. This script uses a unique project, temporary credentials and a random port. It checks PHP-DI and PDO before and after container recreation and compares the InnoDB file identity. Each run retains a new test volume and reports its name. It also posts synthetic credentials to Apache and checks the login response and cookie, then calls the current user endpoint, rotates the cookie and verifies that only the new access token works. Finally it checks that logout expires the cookie and the current user endpoint rejects the revoked access token. It checks the missing first password, verifies the initial credential and restarts without the password. It also inserts a synthetic book and verifies it survives the second startup.

## Administrator login

Apply migrations and initialize the administrator before sending `POST /api/auth/login`. Compose runs both steps on startup. Send JSON with string fields `username` and `password`, `Content-Type: application/json` and `X-CSRF-Protection: 1`. The browser supplies the origin. Development trusts `http://localhost:5173` and `http://localhost:8080`. Use the same hostname for the frontend and API and enable credentials in the HTTP client. The development Swagger UI at `http://localhost:8080/api/swagger` includes the login operation. Use only disposable test credentials in interactive documentation.

Production rejects login until you configure the exact HTTPS browser origin in `AUTH_TRUSTED_ORIGIN` or `auth.csrf.trustedOrigins`. A missing Origin permits a matching Referer as fallback. An untrusted or null Origin always fails. CORS can stay disabled for a same-origin deployment.

A successful response contains `accessToken` and `expiresIn` in whole seconds. Keep the access token in memory. The host-only refresh cookie uses HttpOnly, SameSite=Lax, Path=/api/auth and Secure outside local HTTP development. Avoid logging bodies or cookies. A new successful login replaces the previous session identified by the cookie.

Five unsuccessful or pending checks per peer IP are allowed in a rolling 60-second window. A sixth returns HTTP 429 with `Retry-After`. The application uses REMOTE_ADDR and ignores forwarded IP headers. Behind a proxy, clients may share the same budget. An unavailable limiter returns HTTP 503. Successful login removes only its own reservation. Expired attempts are ignored immediately and deleted in batches of up to 100 on subsequent attempts.

## Current user

Send `GET /api/auth/me` with `Authorization: Bearer <accessToken>` using the access token returned by login. In development Swagger UI, enter just the access token in **Authorize** and execute **Auth → GET /api/auth/me**. Use disposable test credentials and clear the authorization afterwards.

The response contains only `id`, `username`, `givenNames` and `familyName`. A refresh cookie alone cannot authenticate this request. A missing, invalid, expired or revoked access token returns HTTP 401 with a Bearer challenge and Problem Details. Both outcomes use `Cache-Control: no-store`.

## Refreshing a session

Send `POST /api/auth/refresh` with `X-CSRF-Protection: 1` from a trusted origin. The browser sends the HttpOnly refresh cookie. Include credentials in cross-origin development requests. No request body or Bearer header is required. On HTTP 200, replace the in-memory access token using `accessToken` and `expiresIn`. The browser receives a new refresh cookie with the remaining session lifetime. The previous access token stops working immediately.

HTTP 403 indicates a failed CSRF check before rotation. HTTP 401 indicates a missing or unusable refresh credential. Replaying a consumed token revokes its active session, including the latest pair. Coordinate refresh across tabs. If the response is lost, require a new login and avoid automatic retries.

## Signing out

Send `POST /api/auth/logout` without a body from a trusted origin, with credentials enabled and `X-CSRF-Protection: 1`. The server uses the refresh cookie to identify the session. A Bearer access token can identify it only when the cookie is absent. Other devices remain signed in.

HTTP 204 has an empty body and expires the refresh cookie with `Max-Age=0`, even on repeated logout. Clear the access token and user profile from memory in all tabs. If the cookie and Bearer identify different active sessions, HTTP 409 `AUTH_SESSION_CONFLICT` leaves both sessions and the cookie intact. HTTP 403 indicates a failed CSRF check before logout. A network failure leaves server-side logout unconfirmed.

## Authentication sessions

[SessionService](src/Auth/SessionService.php) starts sessions for an already verified user, checks access tokens, rotates token pairs and revokes sessions. These are internal operations. Login, refresh, logout and current user checks use this service. The approved contract is in [SECURITY.md](docs/SECURITY.md).

Each opaque token uses 32 independent random bytes. MariaDB stores only the binary SHA-256 digest of the 64-character hex value. The database clock determines expiration. A refresh replaces the access token without extending the original session. Concurrent refreshes lock the session before the token. Reusing a consumed refresh commits revocation before the service returns a rejection. A database failure rolls back the rotation.

Run `sh tests/Docker/migrations.sh mariadb:11.8` to test against disposable storage. This includes two PHP processes competing for the same refresh token, an independent check of committed revocation, and rollback of a failed rotation.

## Initial administrator

The CLI command `php bin/initialize.php` runs after migrations in Compose. For local CLI setup, run it manually after a successful migration against the same database. HTTP requests never run this command. The `initialization.admin` YAML section controls whether setup runs and supplies the default profile (Library Admin). Keep the configured username stable. A different username, multiple accounts or a missing credential on an existing user stop initialization for manual review.

Set `INITIAL_ADMIN_PASSWORD` privately at runtime for the first start. An empty database requires a nonblank secret. A database-specific MariaDB lock serializes concurrent initializers. One transaction inserts the UUID v7 user and the Argon2id credential. Subsequent starts preserve both records, even if the supplied password changes. This command cannot reset a password.

After the first successful startup, remove `INITIAL_ADMIN_PASSWORD` from the shell and local `.env`, keeping the password in a secure password manager. Run `docker compose up -d --no-deps --force-recreate backend` to replace the backend container without retaining the original secret in its configuration. The startup shell unsets the password before launching Apache. A simple restart retains the container configuration and the database volume persists across recreation.

## Database migrations

[phinx.php](phinx.php) loads APP_ENV and the same configured PDO connection as the API. Run `docker compose up --build -d --wait` after adding migrations. Compose waits for MariaDB, then runs Phinx and `php bin/initialize.php` inside the backend container. A nonzero exit stops startup before Apache. The standalone image still starts Apache directly for database-free HTTP tests.

Inspect a running installation with `docker compose exec backend vendor/bin/phinx status`. Expect one row marked up per applied migration. Phinx records versions in phinxlog. Add new timestamped files under [database/migrations](database/migrations) for subsequent schema changes. The migrations use MariaDB SQL for native UUIDs, Unicode collation and named constraints. MariaDB DDL may commit implicitly. Inspect a failed migration before retrying.

For a separate local CLI installation, verify the target database first. Run `vendor/bin/phinx status` and `vendor/bin/phinx migrate --no-interaction` from the backend root with a reachable DB_HOST and DB_PORT. The Compose database has no published host port by default.

Run `sh tests/Docker/migrations.sh` for the isolated migration test. It uses a unique project, synthetic credentials and a memory-backed data directory. It applies the migrations, rolls them back, reapplies them and checks actual table names. The optional argument selects a MariaDB image. Rollback drops the application tables and their data. Keep this test isolated from persistent databases.

## Backend Docker image

From the repository root with Docker running, build the image and run the isolated smoke test.

```sh
docker build -t library-backend:3.3 .
sh tests/Docker/smoke.sh
```

The final dot selects the build context. [.dockerignore](.dockerignore) allows only the backend inputs. The migration directory and Phinx configuration are included. Keep secrets out of the image.

1. The [Dockerfile](Dockerfile) starts with PHP 8.6 and Apache, selects production PHP settings, installs the MariaDB driver and checks Argon2id support.
2. The dependencies stage adds Composer and unzip. It installs production packages from the lock file and checks platform requirements. Docker can reuse this layer when only PHP source files change.
3. The runtime stage copies the installed packages and application files into the PHP base. [Apache](docker/apache.conf) serves only `public/` and forwards unmatched paths to Slim. The build checks Apache syntax. Apache starts when the container runs.

The [smoke test](tests/Docker/smoke.sh) uses curl with retry support and a temporary container on a random loopback port. It checks health, private paths, production Swagger settings, installed features and excluded files. The exit trap stops the container and Docker removes it.

For a manual local check, run this in the foreground with synthetic settings.

```sh
docker run --rm -p 127.0.0.1:8080:80 \
  -e APP_ENV=production -e DB_NAME=library_test -e DB_USERNAME=test_user -e DB_PASSWORD=synthetic \
  library-backend:3.3
```

In another terminal run `curl -i http://127.0.0.1:8080/api/health`. Expect HTTP 200 and `{"status":"ok"}`. Port 8080 on the host maps to port 80 in the container. Stop Apache with Ctrl+C. This backend check uses no database, persistent volume or frontend.

## MariaDB integration tests

PHP-DI opens one connection per container when a consumer first requests `PDO`. Install `pdo_mysql` locally. The connection uses native prepared statements, exception mode, associative rows and UTC. Database host and name cannot contain semicolons or null bytes.

Run the full schema and PDO suite from the backend root with Docker Compose, OpenSSL, local Composer dependencies and PHP CLI with proc_open available.

```sh
sh tests/Docker/migrations.sh mariadb:11.8
```

The script runs PHPUnit after the final migration, then starts two concurrent initializer processes and verifies a single account. It publishes only a random loopback port and passes the temporary database password and port to the test process. Direct PHPUnit runs without these settings skip the integration suite. The database is disposable and must be empty at the start of the suite.

Tests verify UUID v7 round trips, case and accent comparisons, full-length unique keys, rating and year constraints, binary keys, cascading deletes and rollback. The concurrent test waits for MariaDB to report a second PHP process inserting the same book before committing the first transaction. The losing write must return error 1062 for uq_books_identity.

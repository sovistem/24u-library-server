# Library REST API

The Library REST API supports public catalog search, book details, print data and statistics. Authenticated administrators can create, edit, delete and import books. The web client lives in a separate repository. Use [Swagger UI](http://localhost:8080/api/swagger) to explore the API in development.

## Quick start – pick one mode

Every mode starts from the repository root with **one command** and works from any terminal or editor. You need a POSIX shell, curl and OpenSSL; modes 1–3 also need Docker with Compose v2. The first run needs network access, creates a private `.env` and asks for the password of the default account `admin` (hidden input, never written to the file – save it in your password manager). Use the same command on later starts.

| # | Goal | Command | Needs | Open |
|---|---|---|---|---|
| 1 | Develop and debug PHP locally | `sh setup.sh --dev` | local PHP 8.6 + `pdo_mysql` | http://localhost:8080/api/swagger |
| 2 | Run the whole application | `sh setup.sh` | the [frontend repository](https://github.com/sovistem/24u-library-client) next to this one (the script offers to clone it) | http://localhost:8080 |
| 3 | Run only the API in Docker | `sh setup.sh --backend` | nothing else | http://localhost:8080/api/swagger |
| 4 | Run the API in your own Apache | manual steps | local Apache + PHP, MariaDB | your virtual host |

### Check the installation

With the default port, run these checks in a second terminal. Use the port printed by the script if it differs.

```sh
curl -fsS http://localhost:8080/api/health
curl -fsS http://localhost:8080/api/statistics
```

Expect `{"status":"ok"}` from the HTTP check and `{"totalBooks":0}` from a fresh database. The second request also verifies database access and the books table. With `sh setup.sh`, also open http://localhost:8080 for the web client. In modes 1 and 3 a 404 at `/` is expected, because only the API runs.

### Configuration and recovery

Without `.env.ide`, modes 1–3 share the same Compose project and database volume, so the data and the administrator stay the same when you switch modes (run `docker compose down` first). Keep the generated private `.env` with that volume. It contains independent application and root database passwords. Existing files are preserved. For an existing checkout, check required fields against `.env.example` and use the original database credentials. Shell variables override file values.

If the first run was interrupted or a prepared `.env` lacks the initial password, add `--admin` to your command to repeat the hidden prompt. Existing accounts keep their password. For unattended setup, supply `INITIAL_ADMIN_PASSWORD` through the process environment. Remove any manually supplied password from your shell or file after initialization.

## 1. Local development

```sh
sh setup.sh --dev
```

Works with any editor or IDE (VS Code, PhpStorm, Vim, …): the script only uses the `php` found on your `PATH`. Check that `php -v` shows PHP 8.6 and that `pdo_mysql` is enabled. (`--ide` is an older alias for `--dev`.)

What the script does:

1. Installs dependencies including PHPUnit into `vendor/` and checks the PHP extensions. If Composer is missing, it runs a temporary copy from the official `composer:2` image with your local PHP.
2. Starts MariaDB in Docker on a random loopback port (or uses your own MariaDB, see below), waits for it, applies Phinx migrations and creates the administrator.
3. Starts the PHP built-in server on http://localhost:8080 (`APP_PORT` to change). Edit PHP files and reload; no restart is needed. Stop it with Ctrl+C; MariaDB keeps running until `docker compose down`.

Run the unit tests in another terminal with `vendor/bin/phpunit` (or `composer test`). Development trusts localhost ports 8080 and 10000 for browser login, so the Vite client (`npm run dev` in the client repository) works against this server.

### Editor and debugger setup

- **Autocompletion and tests:** point your editor's PHP support to `vendor/autoload.php` and PHPUnit to `phpunit.xml`.
- **Debugging:** install Xdebug for your local PHP and start a debug session in your editor; the server started by the script is an ordinary PHP process. To start PHP from your editor instead, stop the script's server with Ctrl+C, leave MariaDB running and run `php -S localhost:8080 -t public public/index.php` with `DB_HOST=127.0.0.1` and `DB_PORT` set to the database port printed by the script (it can change after MariaDB is recreated).
- **Database browser:** connect any MySQL/MariaDB client to `127.0.0.1` and the printed port with the values from `.env`.
- **PhpStorm (optional):** the shared run configuration **Library API (localhost 8080)** in [.run/](.run/Library-API.run.xml) runs the same command; it needs the Shell Script plugin. Other editors can simply run the command in their terminal or as a task.

### Use your own MariaDB

Use this option when you already run a MariaDB server and want the script to use it instead of starting one in Docker. The application stores books in MariaDB. It has no embedded database.

1. Start your MariaDB and check its TCP port. For local development, prefer a loopback-only mapping such as `127.0.0.1:3306:3306`.
2. Provide a dedicated development database and an account with migration and application permissions scoped to that database. The script applies migrations and initializes the administrator on startup, so only point it at a development database you intend to modify.
3. Copy [.env.ide.example](.env.ide.example) to `.env.ide` in the project root and set all five fields (`127.0.0.1`, port, database, username, password). Protect the file with `chmod 600 .env.ide`. Keep the application administrator password separate.
4. Run `sh setup.sh --dev`. For a new administrator without a configured password, use `sh setup.sh --dev --admin` once. This mode skips Compose and leaves your server running on exit.

Local PHP in development reads database settings from `.env.ide` ahead of `.env`. Process variables still take precedence. The file is ignored in testing and production and excluded from Git and Docker builds. To go back to the Docker database, move `.env.ide` out of the repository. Each database keeps its own data.

### If health works but database requests return 500

Start through `sh setup.sh --dev` and stop any other PHP server on port 8080 first. The script starts the project database, discovers its current host port and applies migrations before serving requests.

If you start PHP yourself, run `docker compose port mariadb 3306` and set `DB_HOST=127.0.0.1` and `DB_PORT` to the published port. On macOS, PDO MySQL uses a Unix socket for `localhost`. Docker can assign a different host port after a restart. Inside the Compose network the backend connects to `mariadb:3306`.

### Without setup.sh

Use Composer and a PHP installation compatible with `composer.lock`. The unit and HTTP suites have been tested on PHP 8.6.0. Run these commands from the backend repository root.

```sh
composer install
composer check-platform-reqs --lock
composer test
cp -n .env.example .env
```

Set a private `DB_PASSWORD` in the local `.env` and check that `DB_NAME` and `DB_USERNAME` are set, plus `DB_HOST`/`DB_PORT` of a running MariaDB. The copy command preserves an existing file. If you already provide the values through the process environment, you can skip the copy. Run migrations and start the server:

```sh
vendor/bin/phinx migrate -e development
php -S localhost:8080 -t public public/index.php
```

In a second terminal, run `curl -i http://localhost:8080/api/health`. Expect HTTP 200 and `{"status":"ok"}`. The unit tests run without a local `.env` or database.

## 2. Whole application in Docker Compose

> **Requires the frontend project.** Docker Compose builds the web client from its own repository, [24u-library-client](https://github.com/sovistem/24u-library-client). Clone it **next to** this repository once. If it is missing, `sh setup.sh` offers to clone it for you (or set `CLIENT_DIR`).

```sh
# once: both repositories side by side
cd ..
git clone https://github.com/sovistem/24u-library-client.git
cd 24u-library-server

# every time: build and start everything
sh setup.sh
```

```text
your-folder/
├── 24u-library-server/   ← this repository (compose.yaml, setup.sh)
└── 24u-library-client/   ← frontend, built by Compose
```

Then open http://localhost:8080 and sign in as `admin`.

### The big picture: three containers, one door

```text
Your browser
   │  http://localhost:8080   ← the only port open on your computer
   ▼
┌───────────── frontend (Nginx) ─────────────┐
│ /            → Vue files (index.html, JS)   │
│ /books/123   → index.html (Vue Router)      │
│ /api/...     → passes the request on ───────┼──┐
└─────────────────────────────────────────────┘  │  network "web"
                                                 ▼
                 ┌──────── backend (Apache + PHP/Slim) ────────┐
                 │ the API from this repository                 │
                 └──────────────────────┬──────────────────────┘
                                        │  network "data"
                                        ▼
                 ┌──────── mariadb ─────────────────────────────┐
                 │ data stored in the volume "database"         │
                 └──────────────────────────────────────────────┘
```

- **The browser talks only to Nginx.** Vue calls `http://localhost:8080/api/books` and Nginx forwards it to the backend. Page and API share one origin, so no CORS is needed and the refresh cookie works.
- **Two networks are walls.** Nginx reaches the backend but not the database. The database is not reachable from your computer at all. Only the backend sits on both networks.
- **.NET analogy:** Nginx is the reverse proxy (IIS/YARP), Apache + PHP is your Kestrel app, MariaDB is the SQL Server.

### What `sh setup.sh` does

1. **Checks** that Docker runs and that `../24u-library-client` exists. If not, it asks whether to clone it.
2. **First run only:** creates a private `.env` with random database passwords and asks for the administrator password (hidden input, never written to the file).
3. **Builds two images** (`docker compose up --build`):
   - backend – [Dockerfile](Dockerfile) in this repository: Composer from the lock file, then Apache + PHP with the application files;
   - frontend – the client's Dockerfile: `npm ci` and `npm run build` in Node, then only `dist/` copied into a small Nginx image.

   (Like a multi-stage .NET Dockerfile: SDK image to publish, runtime image to run.)
4. **Starts the containers in order**, each waiting until the previous one is *healthy*:
   1. **mariadb** – healthy when it accepts connections.
   2. **backend** – runs [docker/start.sh](docker/start.sh): Phinx migrations (like `dotnet ef database update`), creates the admin if missing (an existing password is never changed), then starts Apache. Healthy when `/api/statistics` answers, which also proves the database works.
   3. **frontend** – Nginx starts last, so the first page load already has a working API.
5. **Final check and cleanup:** calls `/api/statistics` through Nginx, then restarts the backend without the admin password so it does not stay in the container.
6. **Prints** `Library ready at http://localhost:8080`.

### Daily use

| What | Command |
|---|---|
| Start, or rebuild after code changes in either repository | `sh setup.sh` |
| Stop (data stays) | `docker compose down` |
| See what runs | `docker compose ps` |
| Backend logs | `docker compose logs -f backend` |
| ⚠️ Stop **and delete the database** | `docker compose down -v` |

Data survives restarts because MariaDB keeps it in the named volume `database`, outside the container. Containers are disposable, the volume is not (unless you use `-v`).

If port 8080 is busy (for example by the `--dev` PHP server), stop that server or run `APP_PORT=8081 sh setup.sh`.

### Why `config.js` is generated

Vue reads the API address from `/config.js` (`apiOrigin`). Compose writes this file at container start from `PUBLIC_ORIGIN` and passes the same value to the backend as the origin allowed to log in (CSRF check). One setting keeps both sides in agreement, without rebuilding the image.

### Settings

Set these in `.env` or in the shell. The defaults work locally.

| Setting | Default | Meaning |
|---|---|---|
| `APP_PORT` | `8080` | The only host port (Nginx, bound to 127.0.0.1). Also the PHP server port in `--dev` mode. |
| `PUBLIC_ORIGIN` | `http://localhost:${APP_PORT}` | Browser address; used for `config.js` and the backend login check (`AUTH_TRUSTED_ORIGIN`). |
| `CLIENT_DIR` | `../24u-library-client` | Where the frontend repository is, if not next to this one. |
| `APP_ENV` | `development` in `.env.example` | Keep `development` for local HTTP. `production` accepts only an HTTPS `PUBLIC_ORIGIN` (TLS in front of Nginx) and refuses to start otherwise. |

## 3. Backend only in Docker

```sh
sh setup.sh --backend
```

Starts **MariaDB and the backend** (Apache + PHP) without the frontend; no client repository is needed. The small override [docker/backend-port.yaml](docker/backend-port.yaml) publishes Apache on `127.0.0.1:${APP_PORT:-8080}`. The API is at http://localhost:8080/api, Swagger at http://localhost:8080/api/swagger in development. Use it to try the API, or with Vite (`npm run dev` in the client on port 10000): in development the backend trusts both localhost:8080 and localhost:10000.

The startup is the same as in mode 2: the backend runs [docker/start.sh](docker/start.sh) (migrations, first admin, Apache) after MariaDB is healthy. Stop with `docker compose down`; the database volume is shared with mode 2.

### Manual Compose commands

To run the same steps by hand instead of `sh setup.sh`, copy `.env.example` to `.env` (`cp -n .env.example .env`) and set DB_NAME, DB_USERNAME and separate private DB_PASSWORD, DB_ROOT_PASSWORD and INITIAL_ADMIN_PASSWORD values before the first start. Keep the application account distinct from root. Use single quotes for literal values containing dollar signs. The template selects local development.

```sh
docker compose config -q
docker compose -f compose.yaml -f docker/backend-port.yaml up --build -d --wait mariadb backend
docker compose ps
curl -i http://127.0.0.1:8080/api/health
docker compose down
```

1. Validate quietly to avoid printing resolved credentials. Compose reads the host environment and local .env. Only explicitly mapped variables reach each container.
2. Build the backend image and start MariaDB and the backend in the background (the full stack would be plain `docker compose up --build -d --wait`). The MariaDB health check waits for a connection and InnoDB initialization before Compose runs migrations and administrator initialization in sequence.
3. Check service status. The backend uses mariadb:3306 on the `data` network in every environment. Here the override publishes Apache on loopback; in the full stack only Nginx publishes a port.
4. Check HTTP routing using the selected port. Health opens no DB connection.
5. Stop and remove the containers and network. The named database volume mounted at /var/lib/mysql survives. Use the same Compose project and credentials on subsequent starts. Editing initialization variables does not update existing accounts or rename databases.

For a separate end-to-end check run `sh tests/Docker/compose.sh` with Docker Compose, OpenSSL and curl installed. This script tests the backend without the frontend: it adds the same [docker/backend-port.yaml](docker/backend-port.yaml) with `APP_PORT=0` to publish Apache on a random port, and uses a unique project and temporary credentials. It checks PHP-DI and PDO before and after container recreation and compares the InnoDB file identity. On exit it removes its test volume and built image; set `KEEP_TEST_VOLUME=1` to keep the volume for debugging (its name is printed). It also posts synthetic credentials to Apache and checks the login response and cookie, then calls the current user endpoint, rotates the cookie and verifies that only the new access token works. Finally it checks that logout expires the cookie and the current user endpoint rejects the revoked access token. It checks the missing first password, verifies the initial credential and restarts without the password. It creates a book through Apache, compares the returned detail with the public GET, checks that a second POST returns 409, replaces the book twice with PUT, compares it with GET, deletes a separate test book, checks the repeated DELETE and GET for 404, imports the sample file twice and verifies all titles after restart.

### Standalone backend image

From the repository root with Docker running, build the image and run the isolated smoke test.

```sh
docker build -t library-backend:3.3 .
sh tests/Docker/smoke.sh
```

The final dot selects the build context. [.dockerignore](.dockerignore) allows only the backend inputs. The migration directory and Phinx configuration are included. Keep secrets out of the image.

1. The [Dockerfile](Dockerfile) starts with PHP 8.6 and Apache, selects production PHP settings, installs the MariaDB driver and checks Argon2id support.
2. The dependencies stage adds Composer and unzip. It installs production packages from the lock file and checks platform requirements. Docker can reuse this layer when only PHP source files change.
3. The runtime stage copies the installed packages and application files into the PHP base. [Apache](docker/apache.conf) serves only `public/` and forwards unmatched paths to Slim. The build checks Apache syntax. Apache starts when the container runs.

The [smoke test](tests/Docker/smoke.sh) uses curl with retry support and a temporary container on a random loopback port. It checks health, capabilities, PHP upload settings, Apache rejection above 7 MiB, private paths, production Swagger settings, installed features and excluded files. The exit trap stops the container and Docker removes it.

For a manual local check, run this in the foreground with synthetic settings.

```sh
docker run --rm -p 127.0.0.1:8080:80 \
  -e APP_ENV=production -e DB_NAME=library_test -e DB_USERNAME=test_user -e DB_PASSWORD=synthetic \
  library-backend:3.3
```

In another terminal run `curl -i http://127.0.0.1:8080/api/health`. Expect HTTP 200 and `{"status":"ok"}`. Port 8080 on the host maps to port 80 in the container. Stop Apache with Ctrl+C. This backend check uses no database, persistent volume or frontend.

## 4. Backend in a local Apache (without Docker)

> Documentation only – this mode is **not covered by the project's tests**. Modes 1–3 are verified.

The Docker image is just Apache + PHP with a small configuration, so the same works on a local Apache:

1. **PHP 8.6** with `pdo_mysql` and Argon2id support (`php -r 'var_dump(in_array("argon2id", password_algos()));'`), used by Apache through mod_php or PHP-FPM.
2. **Dependencies:** `composer install --no-dev` and `composer check-platform-reqs --no-dev` in the repository root.
3. **MariaDB:** a dedicated database and an application account limited to it.
4. **Virtual host:** copy [docker/apache.conf](docker/apache.conf) and change the paths. The important parts:
   - `DocumentRoot <repository>/public` – only `public/` is reachable, never `src/`, `config/` or `.env`;
   - `FallbackResource /index.php` – unknown paths go to Slim;
   - `AllowOverride None`, `Options -Indexes -MultiViews`;
   - `LimitRequestBody 7340032` for `/api/books/import` and the PHP limits from [docker/import.ini](docker/import.ini).
5. **Settings:** provide `APP_ENV`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USERNAME`, `DB_PASSWORD` and, in production, `AUTH_TRUSTED_ORIGIN` (HTTPS) as environment variables, for example `SetEnv` in a vhost file readable only by root, or a private `.env` in the repository root. Never commit them.
6. **Before the first request**, as the deploy user:
   ```sh
   vendor/bin/phinx migrate -e "$APP_ENV" --no-interaction
   INITIAL_ADMIN_PASSWORD='…' php bin/initialize.php
   ```
   Repeat the migration after each update. Initialization is safe to repeat and never changes an existing password.
7. Check with `curl -fsS http://<host>/api/statistics`.

---

# Technical details

## OpenAPI and Swagger UI

Start the server with `APP_ENV=development` and open [Swagger UI](http://localhost:8080/api/swagger). Expand **Health → GET /api/health**, choose **Try it out**, then **Execute**. Expect HTTP 200 and `{"status":"ok"}`. The [OpenAPI 3.1.0 document](http://localhost:8080/api/openapi.json) is also available directly.

The YAML boolean `swagger.enabled` controls the UI, the document and both asset routes. It defaults to true in development and false in testing and production. Disabled routes return 404. Composer installs Swagger UI locally. Only the stylesheet and JavaScript bundle are served from the package. External validation and authorization persistence are disabled.

To document a new operation, agree on the contract in [API design](docs/API_DESIGN.md), register the Slim route and add an `OpenApi\Spec` operation attribute to the controller method. See [HealthController](src/Controllers/HealthController.php). Give each operation a stable, unique ID. Use explicit public descriptions where internal PHPDoc should stay private. The [generator](src/OpenApi/OpenApiDocumentGenerator.php) scans `src/` on document requests and reads the title and version from application settings. No generated JSON needs to be committed.

Run `composer test -- --filter OpenApiDocumentGeneratorTest` to compare documented method/path pairs with the application routes registered when Swagger is disabled. Run `composer test -- --filter SwaggerControllerTest` to check the HTTP contract and asset access.

## Public statistics

Run `curl -fsS http://localhost:8080/api/statistics` to get the book count for the homepage without signing in. The endpoint returns HTTP 200 with a JSON object such as `{"totalBooks":125}`. An empty catalog returns `{"totalBooks":0}`. Each stored edition counts separately. Search and pagination affect the catalog view only.

## Public capabilities

Run `curl -fsS http://localhost:8080/api/capabilities` to read public import limits and export availability. This route needs neither a token nor a running database. The default response is:

```json
{"import":{"maxFileSizeBytes":5242880,"maxItems":1000},"export":{"enabled":true}}
```

The loader reads both positive integers from `config/appsettings.yaml`. Environment-specific YAML can reduce them. Values above 5 MiB or 1,000 items fail configuration validation.

The runtime image loads [PHP upload settings](docker/import.ini) from `conf.d`. PHP allows a 6 MiB file and an 8 MiB POST. Apache limits the entire request to `/api/books/import` to 7 MiB including multipart framing. A larger request can return 413 before Slim runs. Rebuild the image after changing these files. A standalone PHP installation needs its own upload settings.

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

[HttpErrorHandler](src/Logging/HttpErrorHandler.php) picks the status and the stable `code` from the exception type, never from the URL. Throw [ApiProblemException](src/Http/ApiProblemException.php) with a status and code (for example `401 LOGIN_FAILED`) when an endpoint needs a specific public code; domain exceptions such as `DuplicateBookException` are mapped in the handler. Other errors get the generic code of their status, for example `NOT_FOUND`.

```json
{"type":"about:blank","title":"Not Found","status":404,"code":"NOT_FOUND","requestId":"019b1234-5678-7abc-8901-234567890abc"}
```

A disallowed method returns 405 with `METHOD_NOT_ALLOWED` and an `Allow` header. Unexpected exceptions return 500 with `INTERNAL_SERVER_ERROR`.

### CORS

Development allows credentialed requests from `http://localhost:10000`. If Vite uses another port, update `cors.allowedOrigins` and `auth.csrf.trustedOrigins` in `config/appsettings.development.yaml`. Use the exact scheme, host and port without a trailing slash. Production and testing disable CORS by default.

The middleware answers preflight requests with 204 before routing. Only approved origins, methods and request headers receive permission. A denied preflight has no CORS permission headers. Ordinary requests still reach the application. Allowed origins can read `X-Request-ID`, `Retry-After` and `Location` when present. CORS controls browser access to responses. Authentication and CSRF checks are separate. The CSRF middleware checks the trusted origin and protection header on login, refresh and logout.

### Local setup and precedence

Use [.env.example](.env.example) as a template. Keep `.env` outside Git and Docker build contexts.

Runtime variables take precedence over local `.env` values. An explicitly empty value overrides lower-priority values and fails validation for required settings. An unset `APP_ENV` selects production. The example file selects development.

The loader reads [appsettings.yaml](config/appsettings.yaml) and then the required `config/appsettings.{environment}.yaml`. Nested mappings merge recursively. Lists are replaced in full, including by `[]`. An empty mapping `{}` keeps inherited mapping entries. Quote version strings and leave YAML integers and booleans unquoted.

| APP_ENV | Default host | Port | Debug |
|---|---|---:|---|
| development | localhost | 3306 | on |
| testing | localhost | 3306 | off |
| production | mariadb | 3306 | off |

The testing file inherits the base settings. Selecting `testing` alone does not isolate a database. The [integration test script](tests/Docker/migrations.sh) provisions an isolated MariaDB instance with dedicated credentials.

| Variable | Purpose |
|---|---|
| `DB_HOST` | Optional override for the YAML host |
| `DB_NAME` | Required database name from runtime variables or `.env`. There is no YAML fallback. |
| `DB_PORT` | Optional decimal port from 1 through 65535 |
| `DB_USERNAME`, `DB_PASSWORD` | Required application credentials from runtime variables or `.env` |
| `DB_ROOT_PASSWORD` | Required by Compose for MariaDB initialization only |
| `AUTH_TRUSTED_ORIGIN` | One trusted browser origin overriding the YAML list. Use HTTPS in production and omit the trailing slash. |
| `INITIAL_ADMIN_USERNAME`, `INITIAL_ADMIN_PASSWORD` | Startup username (default `admin`) and first-start password for `bin/initialize.php` |

The loader enforces UTC, the PDO `mysql` driver, `utf8mb4` and disabled production debug output. Tokens require 32 random bytes. Access lifetime is 1–900 seconds and cannot exceed the session lifetime of 1–28800 seconds.

### Logging

Inject `Psr\Log\LoggerInterface` to use the shared Monolog logger. The YAML `logging` section controls the channel, minimum lowercase PSR-3 level, format and destination. Timestamps use UTC.

| Environment | Minimum level | Format | Output |
|---|---|---|---|
| development | debug | text | stderr |
| testing | warning | json | stderr |
| production | info | json | stderr |

Set `logging.output` to `file` for daily rotation. The default `logging.file.path` is `var/log/library.log`, relative to the project root. Use a simple `.log` filename under `var/log/` and give the PHP process write access. `logging.file.maxFiles` must be positive and defaults to 7. A failed write emits a generic PHP error log entry.

Slim logs HTTP exceptions with a fixed message, status code and exception class. Client errors use notice and server errors use error. Bootstrap failures before the logger exists still use PHP's error log. Use static messages and explicitly selected safe context fields. Monolog does not automatically redact arbitrary context. Never pass exception objects, credentials, tokens, cookies, headers, raw URLs or request bodies to the logger.

Slim generates a fresh UUID v7 for each request and returns it in `X-Request-ID`, including on handled errors. Incoming IDs are always ignored, even when valid. Handlers can read `$request->getAttribute(RequestLoggingMiddleware::REQUEST_ID)`.

Under `logging.request`, `enabled` controls the info-level completion record. Its status code reflects the final response. `includeDuration` adds elapsed milliseconds (`durationMs`) measured around the Slim pipeline, excluding response transmission. `includeRequestId` adds `requestId` to completion and exception records. All three default to true. Disabling completion records leaves exception logging and the response header active.

## Tests and checks

### Composer scripts

Defined in [composer.json](composer.json) under `scripts`. Run them from the project root after `composer install` (they need the dev dependencies). Extra arguments go after `--`.

| Command | What it does | When to use it |
|---|---|---|
| `composer test` | Runs PHPUnit (`vendor/bin/phpunit`) with [phpunit.xml](phpunit.xml). | After every code change. Narrow it with `composer test -- --filter ConfigurationLoaderTest`. |
| `composer analyse` | Runs PHPStan at level 5 over `src`, `tests`, `bin` and `public` ([phpstan.neon](phpstan.neon)). Finds wrong types, possible nulls and unknown methods without running the code, similar to compiler errors in C# or `tsc` in the Vue client. | Before committing. |
| `composer lint` | Runs `php -l` on every `.php` file. Catches only syntax errors and fails on the first broken file. | Quick sanity check; PHPStan covers more. |
| `composer check` | Runs, in order: `composer validate --strict`, `lint`, `analyse`, `test`, `composer audit`. Stops at the first failure. | Before a commit or release: the single "is everything green?" command. |

Composer's own commands used by `check` can also be run separately: `composer validate --strict` checks `composer.json` and that `composer.lock` matches it, and `composer audit` checks locked dependencies against published security advisories.

### PHPUnit

[phpunit.xml](phpunit.xml) loads Composer's autoloader, discovers the `Unit` suite in `tests/Unit` and stores PHPUnit's cache in the ignored `.phpunit.cache/` directory. Tests use temporary directories and synthetic credentials. One test runs in a child process to isolate changes to process variables. `composer test` and `vendor/bin/phpunit` run the same suite. Validate the YAML configuration with `vendor/bin/yaml-lint config`.

PHPStan is a dev dependency and is not installed in the Docker image. Level 5 is a deliberate choice (D-43): higher levels would additionally require array value types on every signature.

### Docker tests

Run `sh tests/Docker/setup.sh --dev`, `sh tests/Docker/setup.sh --backend` or `sh tests/Docker/setup.sh` to exercise a clean copy without the local `.env` or `vendor/`. Run `sh tests/Docker/stack.sh` to test the full stack through Nginx: app shell and client routes, 404 for missing assets, `config.js`, API errors as Problem Details, CSRF origin, login, refresh, multipart import with duplicates, and data plus login after recreating all containers. Each check uses its own project and random port and on exit removes its test database volume and built images; set `KEEP_TEST_VOLUME=1` to keep the volume for debugging.

### HTTP smoke tests

Run the [HTTP suite](tests/Http/HttpServerTest.php) separately. It needs permission to start child processes, create symbolic links and listen on loopback. PHP must allow HTTP streams (`allow_url_fopen`). The default `composer test` command requires no listening port.

```sh
vendor/bin/phpunit tests/Http --fail-on-all-issues
```

Each test starts PHP on an automatically assigned port on `127.0.0.1` and stops it during teardown. The temporary project copies `public/index.php`, links the installed dependencies and YAML configuration and uses synthetic credentials. It does not read the project's `.env` or connect to a database. No separate server is needed.

The suite checks development preflight, health, 405 Problem Details, request IDs, OpenAPI and Swagger UI assets. It also checks production health, disabled CORS and documentation, and the generic 500 response when configuration fails before Slim starts. These checks cover HTTP responses. Use the Swagger UI steps above for a browser check.

## Public catalog and deployment

With a migrated MariaDB database, try `curl 'http://localhost:8080/api/books?search=frank+herbert&page=1&pageSize=10&sortBy=title&sortDirection=asc'`. The response contains `items` and `pagination`. Each search word must match the title, author or year. Search ignores case and accents. Sort by `title`, `author` or `publicationYear`. The default page size is 10 and the maximum is 100. Invalid parameters return HTTP 422 with field errors.

Use an `id` from the list to request `GET /api/books/{id}`. The public detail includes the list fields, nullable plain-text `annotation`, and UTC timestamps `createdAt` and `updatedAt`. An unknown book or invalid UUID v7 returns HTTP 404 with `NOT_FOUND`.

For browser printing, try `curl 'http://localhost:8080/api/books/print?search=frank+herbert&sortBy=title&sortDirection=asc'`. The public endpoint returns all matching list items in catalog order as JSON. It ignores `page` and `pageSize` and omits pagination metadata. An empty result is `{"items":[]}`. The frontend handles print layout and the browser print dialog.

Administrators can sign in, add, edit and delete books, and import JSON files. Run `vendor/bin/phpunit --filter BookImport --fail-on-all-issues` to check the file limits, envelope and per-book validation without a database. The [example file](examples/books.json) and [schema](examples/books.schema.json) define version 1 of the import format with a limit of 5 MiB and 1000 books. Export is optional.

The backend uses Slim 4 and PSR-7. Composer also provides PHP-DI, Symfony YAML, phpdotenv, Monolog, Phinx, Respect/Validation, ramsey/uuid, swagger-php, and PHPUnit and PHPStan for development. The separate frontend targets Vue 3, Vite, TypeScript, PrimeVue, SCSS, Router, Pinia, Axios and vue-i18n.

The local Compose configuration passes the same value to PHP as `DB_NAME` and to MariaDB as `MARIADB_DATABASE` for initialization. Changing this value later does not rename a database on an existing volume.

## Administrator login

Apply migrations and initialize the administrator before sending `POST /api/auth/login`. Compose runs both steps on startup. Send JSON with string fields `username` and `password`, `Content-Type: application/json` and `X-CSRF-Protection: 1`. The browser supplies the origin. Development trusts `http://localhost:10000` and `http://localhost:8080`. Use the same hostname for the frontend and API and enable credentials in the HTTP client. The development Swagger UI at `http://localhost:8080/api/swagger` includes the login operation. Use only disposable test credentials in interactive documentation.

Production rejects login until you configure the exact HTTPS browser origin in `AUTH_TRUSTED_ORIGIN` or `auth.csrf.trustedOrigins`. A missing Origin permits a matching Referer as fallback. An untrusted or null Origin always fails. CORS can stay disabled for a same-origin deployment.

A successful response contains `accessToken` and `expiresIn` in whole seconds. The demo client plans to cache only the access token and its expiry in localStorage (D-39). Same-origin scripts can read it, so XSS can expose the token. The host-only refresh cookie uses HttpOnly, SameSite=Lax, Path=/api/auth and Secure outside local HTTP development. Avoid logging bodies or cookies. A new successful login replaces the previous session identified by the cookie.

Five unsuccessful or pending checks per peer IP are allowed in a rolling 60-second window. A sixth returns HTTP 429 with `Retry-After`. The application uses REMOTE_ADDR and ignores forwarded IP headers. Behind a proxy, clients may share the same budget. An unavailable limiter returns HTTP 503. Successful login removes only its own reservation. Expired attempts are ignored immediately and deleted in batches of up to 100 on subsequent attempts.

## Current user

Send `GET /api/auth/me` with `Authorization: Bearer <accessToken>` using the access token returned by login. In development Swagger UI, enter just the access token in **Authorize** and execute **Auth → GET /api/auth/me**. Use disposable test credentials and clear the authorization afterwards.

The response contains only `id`, `username`, `givenNames` and `familyName`. A refresh cookie alone cannot authenticate this request. A missing, invalid, expired or revoked access token returns HTTP 401 with a Bearer challenge and Problem Details. Both outcomes use `Cache-Control: no-store`.

## Adding a book

In development Swagger UI, authorize with the access token from login. Send the following JSON to `POST /api/books` with `Content-Type: application/json` and `Authorization: Bearer <accessToken>`. A refresh cookie alone cannot authorize a write.

```json
{"title":"Duna","author":{"givenNames":"Frank","familyName":"Herbert"},"publicationYear":1965,"rating":4.5}
```

A successful request returns HTTP 201 and the complete book. Follow the `Location` header to retrieve the public detail. A duplicate returns HTTP 409 with code `DUPLICATE_BOOK`. Identity includes the normalized title, both author name fields and year. Case differences are ignored and accents are significant. See [book validation](docs/API_DESIGN.md) for field errors.

## Editing a book

Send `PUT /api/books/{id}` with the same Bearer token and JSON format as creation. Use the book UUID in the path. Send the complete set of editable values and leave out `id`, `createdAt` and `updatedAt`. For example, the following replacement clears the annotation and rating:

```json
{"title":"Duna","author":{"givenNames":"Frank","familyName":"Herbert"},"publicationYear":1965}
```

Omitting given names clears them too. A successful response contains the full detail with status 200. Repeating the same normalized values preserves `updatedAt`. A later write can overwrite an earlier edit from a different client. An invalid or missing book ID returns 404. A conflict with another book returns 409 and preserves both records.

## Deleting a book

Deletion is permanent. After user confirmation, send `DELETE /api/books/{id}` with `Authorization: Bearer <accessToken>` and no request body. A successful deletion returns HTTP 204 with an empty body. Refresh the catalog after deletion. A missing or invalid token returns 401. An invalid UUID, an unknown book and a repeated delete of the same ID return 404 with `NOT_FOUND`.

## Importing books

In development Swagger UI, authorize with a Bearer access token, open `POST /api/books/import` and select [books.json](examples/books.json) in the `file` field. Send a single file as `multipart/form-data`. The client generates the multipart boundary. The JSON object must contain `schemaVersion` set to integer 1 and a `books` array. Use `GET /api/capabilities` for current limits.

On an empty catalog the example returns HTTP 200 after commit:

```json
{"totalItems":5,"importedItems":5,"duplicateItems":0,"invalidItems":0,"errors":[]}
```

Sending it again returns zero imports and five duplicates. The first valid occurrence wins. Existing books keep their annotation and rating. Invalid books are skipped and reported in `errors` with their zero-based index and field codes. A completed batch can have zero new books.

Malformed JSON (400), a missing or invalid token (401), an oversized upload (413), the wrong request media type (415) or an invalid envelope or item count (422) prevents writes. A database failure rolls back the batch. A deadlock returns 503 without automatic retry. See [the API contract](docs/API_DESIGN.md) for details.

### Verifying imports

Run these checks from the backend root:

| Command | Coverage |
|---|---|
| `vendor/bin/phpunit --filter BookImport --fail-on-all-issues` | File handling, version, item count and individual validation without MariaDB |
| `sh tests/Docker/migrations.sh mariadb:11.8` | Authenticated Slim requests, replay, rollback, concurrent transactions, deadlocks and application logs in the disposable integration environment |
| `sh tests/Docker/compose.sh` | Multipart requests via Apache, upload limits, elapsed time for a full batch and persistence after restart |

The concurrent tests synchronize two PHP processes before the third insert. When both request the same new identity, both transactions commit and one counts a duplicate. When each requests a key held by the other, MariaDB selects a deadlock victim. Expect one HTTP 503 and one HTTP 200. Only the winning batch persists.

The Compose check sends a valid 5 MiB file with 1,000 distinct books and verifies every title after restart. Its timer covers the local multipart request through Apache and the response. File generation and container startup are excluded. Compare timings only on similar setups. The script also checks rejection of 1,001 items, 5 MiB plus one byte and 6 MiB plus one byte. The test volume is removed on exit unless `KEEP_TEST_VOLUME=1` is set.

## Exporting books

An administrator can download the catalog as a JSON file that imports back unchanged. The export uses the same filter and order as the book list and ignores paging.

```sh
curl -fsS -OJ -H "Authorization: Bearer $ACCESS_TOKEN" \
  'http://localhost:8080/api/books/export?search=herbert&sortBy=title&sortDirection=asc'
```

- **Response 200:** `Content-Type: application/octet-stream`, `Content-Disposition: attachment; filename="books.json"`, `Cache-Control: no-store`. The body is UTF-8 JSON in the import format: `{"schemaVersion":1,"books":[{"title","author":{"givenNames","familyName"},"publicationYear","annotation","rating"}]}`, without IDs or timestamps.
- **422 `EXPORT_LIMIT_EXCEEDED`:** the result has more books or bytes than an import accepts (see `/api/capabilities`). The server refuses the whole export instead of truncating it, so every downloaded file can be imported again. Narrow the search and export in parts.
- **422 `VALIDATION_FAILED`** for invalid `search`, `sortBy` or `sortDirection`; **401** without a valid Bearer token.

For a browser client, request the file with the Bearer header (for example Axios `responseType: 'blob'`) and save the blob under the name from `Content-Disposition`; a plain link cannot send the token. Importing an exported file reports all books as duplicates, which [ExportBooksTest](tests/Integration/ExportBooksTest.php) and `tests/Docker/stack.sh` verify.

## Refreshing a session

Send `POST /api/auth/refresh` with `X-CSRF-Protection: 1` from a trusted origin. The browser sends the HttpOnly refresh cookie. Include credentials in cross-origin development requests. No request body or Bearer header is required. On HTTP 200, replace the cached access token and expiry using `accessToken` and `expiresIn`. The browser receives a new refresh cookie with the remaining session lifetime. The previous access token stops working immediately.

HTTP 403 indicates a failed CSRF check before rotation. HTTP 401 indicates a missing or unusable refresh credential. Replaying a consumed token revokes its active session, including the latest pair. Coordinate refresh across tabs. If the response is lost, require a new login and avoid automatic retries.

## Signing out

Send `POST /api/auth/logout` without a body from a trusted origin, with credentials enabled and `X-CSRF-Protection: 1`. The server uses the refresh cookie to identify the session. A Bearer access token can identify it only when the cookie is absent. Other devices remain signed in.

HTTP 204 has an empty body and expires the refresh cookie with `Max-Age=0`, even on repeated logout. Remove the cached access token and expiry and clear the in-memory identity in all tabs. If the cookie and Bearer identify different active sessions, HTTP 409 `AUTH_SESSION_CONFLICT` leaves both sessions and the cookie intact. HTTP 403 indicates a failed CSRF check before logout. A network failure leaves server-side logout unconfirmed.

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

## MariaDB integration tests

PHP-DI opens one connection per container when a consumer first requests `PDO`. Install `pdo_mysql` locally. The connection uses native prepared statements, exception mode, associative rows and UTC. Database host and name cannot contain semicolons or null bytes.

Run the full schema and PDO suite from the backend root with Docker Compose, OpenSSL, local Composer dependencies and PHP CLI with proc_open available.

```sh
sh tests/Docker/migrations.sh mariadb:11.8
```

The script runs PHPUnit after the final migration, then starts two concurrent initializer processes and verifies a single account. It publishes only a random loopback port and passes the temporary database password and port to the test process. Direct PHPUnit runs without these settings skip the integration suite. The database is disposable and must be empty at the start of the suite.

Tests verify UUID v7 round trips, case and accent comparisons, full-length unique keys, rating and year constraints, binary keys, cascading deletes and rollback. The concurrent test waits for MariaDB to report a second PHP process inserting the same book before committing the first transaction. The losing write must return error 1062 for uq_books_identity.

[BookAdministrationTest](tests/Integration/BookAdministrationTest.php) checks all four book writes across token expiry, rotation and logout. For concurrency tests it locks one book and waits until MariaDB reports both requests waiting for that row. Two PUTs each return their own complete version. The last write wins without a version check. Two DELETEs return 204 and 404 in either order. A competing PUT cannot recreate a deleted book.

---

## Project references

See [requirements](docs/REQUIREMENTS.md), [decisions](docs/DECISIONS.md), [data model](docs/DATA_MODEL.md), [API](docs/API_DESIGN.md), [security](docs/SECURITY.md), [UX](docs/UX_DESIGN.md) and [agent instructions](AGENTS.md).

The development history (roadmap with waves and a detailed work log) is kept in [docs/archive](docs/archive/) for reference only. It is not needed to run or use the application.

### Release checklist

- [ ] Include [setup.sh](setup.sh), its [clean setup test](tests/Docker/setup.sh), [PHP import limits](docker/import.ini), the lock file, migrations, tests and example data. Check `git status --short` for untracked files.
- [ ] Keep `.env`, `.env.ide`, `.idea/`, `.phpunit.cache/` and `vendor/` out of Git. Share [.env.example](.env.example) with the checkout.
- [ ] Publish repository links and compatible revisions.
- [ ] Verify a clean installation, ports, HTTPS, runtime secrets, migrations, administrator login and persistence after restart.
- [ ] Document verified frontend, API, Swagger and isolated integration test commands.
- [ ] Exercise the public catalog, printing, validation, duplicate handling and import.
- [ ] Check Git and image contents for secrets and remove obsolete planning notes.

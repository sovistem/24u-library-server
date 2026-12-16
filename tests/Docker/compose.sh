#!/bin/sh
# Use a unique project, fresh volume and random local port. Never read project credentials.
set -eu
project="library-test-$(openssl rand -hex 5)"
export APP_ENV=production BACKEND_PORT=0 DB_NAME=library_test DB_USERNAME=test_user
DB_PASSWORD=$(openssl rand -hex 24)
DB_ROOT_PASSWORD=$(openssl rand -hex 24)
export DB_PASSWORD DB_ROOT_PASSWORD

compose() {
    docker compose --env-file /dev/null -f compose.yaml -p "$project" "$@"
}

# Missing credentials must stop Compose before it creates any containers.
if (unset DB_ROOT_PASSWORD; compose config -q) 2>/dev/null; then
    echo "Expected Compose to reject a missing root password" >&2
    exit 1
fi
compose config -q
trap 'compose down' EXIT
compose up --build -d --wait --wait-timeout 120

# Health checks HTTP routing. A separate query verifies the actual PHP-DI connection.
check_backend() {
    url="http://$(compose port backend 80)"
    body=$(curl -fsS --retry 5 --retry-all-errors --retry-delay 1 --max-time 5 "$url/api/health")
    test "$body" = '{"status":"ok"}'
    compose exec -T backend php -r '
        require "vendor/autoload.php";
        $config = (new Library\Configuration\ConfigurationLoader(getcwd()))->load();
        $pdo = Library\Bootstrap\ContainerFactory::create($config)->get(PDO::class);
        $db = $pdo->query("SELECT DATABASE()")->fetchColumn();
        echo "PHP ", PHP_VERSION, " / ", $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), PHP_EOL;
        exit($db === "library_test" && getenv("DB_ROOT_PASSWORD") === false
            && getenv("MARIADB_ROOT_PASSWORD") === false ? 0 : 1);
    '
}

check_backend
# Seed one application row to prove the second startup preserves migrated data.
compose exec -T backend php -r '
    require "vendor/autoload.php";
    $pdo = (require "phinx.php")["environments"]["production"]["connection"];
    $statement = $pdo->prepare("INSERT INTO books
        (id, title, author_family_name, publication_year, created_at, updated_at)
        VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))");
    $statement->execute([Ramsey\Uuid\Uuid::uuid7()->toString(), "Persistence", "Test", 2026]);
'
before=$(compose exec -T mariadb stat -c '%i:%W' /var/lib/mysql/ibdata1)
compose down
compose up -d --wait --wait-timeout 120
test "$before" = "$(compose exec -T mariadb stat -c '%i:%W' /var/lib/mysql/ibdata1)"
check_backend
compose exec -T backend vendor/bin/phinx status
compose exec -T backend php -r '
    require "vendor/autoload.php";
    $pdo = (require "phinx.php")["environments"]["production"]["connection"];
    exit($pdo->query("SELECT title FROM books")->fetchColumn() === "Persistence" ? 0 : 1);
'
echo "Compose smoke test passed. Retained volume: ${project}_database"

#!/bin/sh
# Use a unique project, fresh volume and random local port. Never read project credentials.
set -eu
project="library-test-$(openssl rand -hex 5)"
export APP_ENV=production BACKEND_PORT=0 DB_NAME=library_test DB_USERNAME=test_user
DB_PASSWORD=$(openssl rand -hex 24)
DB_ROOT_PASSWORD=$(openssl rand -hex 24)
export DB_PASSWORD DB_ROOT_PASSWORD
export INITIAL_ADMIN_USERNAME=startup-test AUTH_TRUSTED_ORIGIN=https://library.test
unset INITIAL_ADMIN_PASSWORD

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
compose up -d --wait --wait-timeout 120 mariadb
compose build backend
# A fresh database must refuse to start Apache without the first password.
if ! compose run --rm --no-deps -T backend timeout 30 sh -ec '
    vendor/bin/phinx migrate -e production --no-interaction
    php bin/initialize.php
' 2>&1 | grep -q 'INITIAL_ADMIN_PASSWORD is required'; then
    echo "Expected first startup to require the admin password" >&2
    exit 1
fi
INITIAL_ADMIN_PASSWORD=$(openssl rand -hex 32)
export INITIAL_ADMIN_PASSWORD
compose up -d --wait --wait-timeout 120

# Health checks HTTP routing. A separate query verifies the actual PHP-DI connection.
check_backend() {
    url="http://$(compose port backend 80)"
    body=$(curl -fsS --retry 5 --retry-all-errors --retry-delay 1 --max-time 5 "$url/api/health")
    test "$body" = '{"status":"ok"}'
    compose exec -T backend php -r '
        require "vendor/autoload.php";
        $config = (new Library\Configuration\ConfigurationLoader(getcwd()))->load();
        $pdo = Library\Bootstrap\ContainerFactory::create($config)->get(PDO::class);
        $rows = $pdo->query("SELECT username, password_hash FROM users JOIN user_credentials ON user_id = id")->fetchAll();
        if (count($rows) !== 1 || $rows[0]["username"] !== "startup-test") {
            exit(1);
        }
        $password = getenv("INITIAL_ADMIN_PASSWORD");
        if ($password !== "" && !password_verify($password, $rows[0]["password_hash"])) {
            exit(1);
        }
        $db = $pdo->query("SELECT DATABASE()")->fetchColumn();
        echo "PHP ", PHP_VERSION, " / ", $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), PHP_EOL;
        exit($db === "library_test" && getenv("DB_ROOT_PASSWORD") === false
            && getenv("MARIADB_ROOT_PASSWORD") === false ? 0 : 1);
    '
}

check_backend
# Exercise the Apache login route with synthetic runtime credentials and no token output.
compose exec -T backend php -r '
    $context = stream_context_create(["http" => [
        "method" => "POST",
        "timeout" => 5,
        "follow_location" => 0,
        "header" => ["Content-Type: application/json", "X-CSRF-Protection: 1", "Origin: https://library.test"],
        "content" => json_encode(["username" => "startup-test", "password" => getenv("INITIAL_ADMIN_PASSWORD")]),
    ]]);
    $body = file_get_contents("http://127.0.0.1/api/auth/login", false, $context);
    $headers = http_get_last_response_headers();
    $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    $cookie = preg_grep("/^Set-Cookie: library_refresh_token=[a-f0-9]{64}; .*HttpOnly; SameSite=Lax; Secure$/i", $headers);
    if (!str_contains($headers[0], " 200 ") || count($cookie) !== 1
        || array_keys($data) !== ["accessToken", "expiresIn"] || strlen($data["accessToken"]) !== 64) {
        exit(1);
    }
    $me = static function (string $access): int {
        $context = stream_context_create(["http" => [
            "method" => "GET",
            "timeout" => 5,
            "follow_location" => 0,
            "ignore_errors" => true,
            "header" => ["Authorization: Bearer " . $access],
        ]]);
        $body = file_get_contents("http://127.0.0.1/api/auth/me", false, $context);
        $status = (int) explode(" ", http_get_last_response_headers()[0])[1];
        if ($status === 200) {
            $user = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            if ($user["username"] !== "startup-test" || array_keys($user) !== ["id", "username", "givenNames", "familyName"]) {
                exit(1);
            }
        }
        return $status;
    };
    if ($me($data["accessToken"]) !== 200) {
        exit(1);
    }
    $original = explode(";", substr(reset($cookie), strlen("Set-Cookie: ")))[0];
    $context = stream_context_create(["http" => [
        "method" => "POST",
        "timeout" => 5,
        "follow_location" => 0,
        "header" => ["Cookie: " . $original, "X-CSRF-Protection: 1", "Origin: https://library.test"],
    ]]);
    $body = file_get_contents("http://127.0.0.1/api/auth/refresh", false, $context);
    $headers = http_get_last_response_headers();
    $renewed = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    $rotated = preg_grep("/^Set-Cookie: library_refresh_token=[a-f0-9]{64}; .*HttpOnly; SameSite=Lax; Secure$/i", $headers);
    if (!str_contains($headers[0], " 200 ") || count($rotated) !== 1 || str_contains(reset($rotated), $original)
        || $me($data["accessToken"]) !== 401 || $me($renewed["accessToken"]) !== 200) {
        exit(1);
    }
    $current = explode(";", substr(reset($rotated), strlen("Set-Cookie: ")))[0];
    $context = stream_context_create(["http" => [
        "method" => "POST",
        "timeout" => 5,
        "follow_location" => 0,
        "header" => ["Cookie: " . $current, "X-CSRF-Protection: 1", "Origin: https://library.test"],
    ]]);
    $body = file_get_contents("http://127.0.0.1/api/auth/logout", false, $context);
    $headers = http_get_last_response_headers();
    $cleared = "Set-Cookie: library_refresh_token=; Path=/api/auth; Max-Age=0; HttpOnly; SameSite=Lax; Secure";
    exit(str_contains($headers[0], " 204 ") && $body === "" && in_array($cleared, $headers, true)
        && $me($renewed["accessToken"]) === 401 ? 0 : 1);
'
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
unset INITIAL_ADMIN_PASSWORD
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

#!/bin/sh
# Use a unique project, fresh volume and random local port. Never read project credentials.
set -eu
project="library-test-$(openssl rand -hex 5)"
export APP_ENV=production APP_PORT=0 DB_NAME=library_test DB_USERNAME=test_user
DB_PASSWORD=$(openssl rand -hex 24)
DB_ROOT_PASSWORD=$(openssl rand -hex 24)
export DB_PASSWORD DB_ROOT_PASSWORD
export INITIAL_ADMIN_USERNAME=startup-test AUTH_TRUSTED_ORIGIN=https://library.test
unset INITIAL_ADMIN_PASSWORD

compose() {
    docker compose --env-file /dev/null -f compose.yaml -f docker/backend-port.yaml -p "$project" "$@"
}

# Missing credentials must stop Compose before it creates any containers.
if (unset DB_ROOT_PASSWORD; compose config -q) 2>/dev/null; then
    echo "Expected Compose to reject a missing root password" >&2
    exit 1
fi
compose config -q
# Remove the volume and built image unless KEEP_TEST_VOLUME=1 is set for debugging.
trap 'if [ "${KEEP_TEST_VOLUME:-}" = 1 ]; then compose down; echo "Retained volume: ${project}_database"; else compose down -v --rmi local; fi' EXIT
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
compose up -d --wait --wait-timeout 120 mariadb backend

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
test "$(curl -fsS --max-time 5 "$url/api/statistics")" = '{"totalBooks":0}'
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
    // Seed the persistence check through Apache and require a conflict on the repeated write.
    $create = stream_context_create(["http" => [
        "method" => "POST",
        "timeout" => 5,
        "follow_location" => 0,
        "ignore_errors" => true,
        "header" => ["Content-Type: application/json", "Authorization: Bearer " . $data["accessToken"]],
        "content" => json_encode(["title" => "Persistence", "author" => ["familyName" => "Test"], "publicationYear" => 2020]),
    ]]);
    $url = "http://127.0.0.1/api/books";
    $book = json_decode(file_get_contents($url, false, $create), true, flags: JSON_THROW_ON_ERROR);
    $headers = http_get_last_response_headers();
    if (!str_contains($headers[0], " 201 ") || !in_array("Location: /api/books/" . $book["id"], $headers, true)
        || json_decode(file_get_contents($url . "/" . $book["id"]), true, flags: JSON_THROW_ON_ERROR) !== $book) {
        exit(1);
    }
    $duplicate = json_decode(file_get_contents($url, false, $create), true, flags: JSON_THROW_ON_ERROR);
    if (!str_contains(http_get_last_response_headers()[0], " 409 ") || $duplicate["code"] !== "DUPLICATE_BOOK") {
        exit(1);
    }
    // Replace the created book, then verify idempotence and the public representation.
    $edit = stream_context_create(["http" => [
        "method" => "PUT",
        "timeout" => 5,
        "follow_location" => 0,
        "ignore_errors" => true,
        "header" => ["Content-Type: application/json", "Authorization: Bearer " . $data["accessToken"]],
        "content" => json_encode([
            "title" => "Edited  book", "author" => ["familyName" => "Test"], "publicationYear" => 2021, "rating" => 4.5,
        ]),
    ]]);
    $detailUrl = $url . "/" . $book["id"];
    $edited = json_decode(file_get_contents($detailUrl, false, $edit), true, flags: JSON_THROW_ON_ERROR);
    if (!str_contains(http_get_last_response_headers()[0], " 200 ")
        || $edited["id"] !== $book["id"] || $edited["createdAt"] !== $book["createdAt"]
        || $edited["title"] !== "Edited book" || $edited["rating"] !== 4.5
        || json_decode(file_get_contents($detailUrl, false, $edit), true, flags: JSON_THROW_ON_ERROR) !== $edited
        || json_decode(file_get_contents($detailUrl), true, flags: JSON_THROW_ON_ERROR) !== $edited) {
        exit(1);
    }
    echo "Book replacement, replay and public GET passed.", PHP_EOL;
    // The edit freed the original identity. Delete a fresh copy and retain the edited book.
    $copy = json_decode(file_get_contents($url, false, $create), true, flags: JSON_THROW_ON_ERROR);
    if (!str_contains(http_get_last_response_headers()[0], " 201 ") || $copy["id"] === $edited["id"]) {
        exit(1);
    }
    $copyUrl = $url . "/" . $copy["id"];
    $delete = stream_context_create(["http" => [
        "method" => "DELETE",
        "timeout" => 5,
        "follow_location" => 0,
        "ignore_errors" => true,
        "header" => ["Authorization: Bearer " . $data["accessToken"]],
    ]]);
    if (file_get_contents($copyUrl, false, $delete) !== ""
        || !str_contains(http_get_last_response_headers()[0], " 204 ")) {
        exit(1);
    }
    $get = stream_context_create(["http" => ["ignore_errors" => true, "timeout" => 5, "follow_location" => 0]]);
    foreach ([$delete, $get] as $context) {
        $missing = json_decode(file_get_contents($copyUrl, false, $context), true, flags: JSON_THROW_ON_ERROR);
        if (!str_contains(http_get_last_response_headers()[0], " 404 ") || $missing["code"] !== "NOT_FOUND") {
            exit(1);
        }
    }
    echo "Book deletion, replay and public GET passed.", PHP_EOL;
    // Send the example file twice through PHP multipart parsing and the authenticated route.
    $json = stream_get_contents(STDIN);
    $total = count(json_decode($json, true, flags: JSON_THROW_ON_ERROR)["books"]);
    $upload = static function (string $json, int $status) use ($url, $data): array {
        $boundary = bin2hex(random_bytes(16));
        $context = stream_context_create(["http" => [
            "method" => "POST",
            "timeout" => 30,
            "follow_location" => 0,
            "ignore_errors" => true,
            "header" => [
                "Content-Type: multipart/form-data; boundary=" . $boundary,
                "Authorization: Bearer " . $data["accessToken"],
            ],
            "content" => "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"books.json\"\r\n"
                . "Content-Type: application/json\r\n\r\n$json\r\n--$boundary--\r\n",
        ]]);
        $body = file_get_contents($url . "/import", false, $context);
        if (!str_contains(http_get_last_response_headers()[0], " $status ")) {
            throw new RuntimeException("Unexpected HTTP status for " . strlen($json) . " byte upload, expected $status.");
        }
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    };
    foreach ([$total, 0] as $expected) {
        if ($upload($json, 200) !== [
            "totalItems" => $total, "importedItems" => $expected, "duplicateItems" => $total - $expected,
            "invalidItems" => 0, "errors" => [],
        ]) {
            exit(1);
        }
    }
    echo "Multipart import and replay passed for $total books.", PHP_EOL;
    // Check both limits on the authenticated endpoint before any synthetic title exists.
    $books = [];
    for ($i = 1; $i <= 1000; ++$i) {
        $books[] = [
            "title" => "Batch $i", "author" => ["familyName" => "Test"], "publicationYear" => 2020,
            "annotation" => str_repeat("a", 5000), "rating" => 4.5,
        ];
    }
    $batch = json_encode(["schemaVersion" => 1, "books" => $books], JSON_THROW_ON_ERROR);
    $batch = str_pad($batch, 5242880);
    $books[] = $books[0];
    $tooMany = json_encode(["schemaVersion" => 1, "books" => $books], JSON_THROW_ON_ERROR);
    unset($books);
    if ($upload($tooMany, 422)["errors"]["books"] !== ["TOO_MANY_ITEMS"]
        || $upload($batch . " ", 413)["code"] !== "PAYLOAD_TOO_LARGE"
        || $upload(str_pad($batch, 6291457), 413)["code"] !== "PAYLOAD_TOO_LARGE") {
        exit(1);
    }
    unset($tooMany);
    $start = hrtime(true);
    $summary = $upload($batch, 200);
    $elapsed = (hrtime(true) - $start) / 1000000;
    if ($summary !== [
        "totalItems" => 1000, "importedItems" => 1000, "duplicateItems" => 0, "invalidItems" => 0, "errors" => [],
    ]) {
        exit(1);
    }
    printf("Imported 1000 books (%d bytes) in %.1f ms through Apache.\n", strlen($batch), $elapsed);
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
' < examples/books.json
before=$(compose exec -T mariadb stat -c '%i:%W' /var/lib/mysql/ibdata1)
compose down
unset INITIAL_ADMIN_PASSWORD
compose up -d --wait --wait-timeout 120 mariadb backend
test "$before" = "$(compose exec -T mariadb stat -c '%i:%W' /var/lib/mysql/ibdata1)"
check_backend
compose exec -T backend vendor/bin/phinx status
compose exec -T backend php -r '
    require "vendor/autoload.php";
    $pdo = (require "phinx.php")["environments"]["production"]["connection"];
    $expected = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR)["books"];
    $titles = array_column($expected, "title");
    $titles[] = "Edited book";
    for ($i = 1; $i <= 1000; ++$i) {
        $titles[] = "Batch $i";
    }
    $stored = $pdo->query("SELECT title FROM books")->fetchAll(PDO::FETCH_COLUMN);
    sort($titles);
    sort($stored);
    $statistics = json_decode(file_get_contents("http://127.0.0.1/api/statistics"), true, flags: JSON_THROW_ON_ERROR);
    exit($stored === $titles && $statistics === ["totalBooks" => count($titles)] ? 0 : 1);
' < examples/books.json
echo "Compose smoke test passed."

#!/bin/sh
# Exercise destructive rollback only on a fresh, memory-backed MariaDB in a unique network.
set -eu
project="library-migrations-$(openssl rand -hex 5)"
export DB_NAME=library_test DB_USERNAME=test_user APP_ENV=testing BACKEND_PORT=0
DB_PASSWORD=$(openssl rand -hex 24)
DB_ROOT_PASSWORD=$(openssl rand -hex 24)
export DB_PASSWORD DB_ROOT_PASSWORD
unset INITIAL_ADMIN_USERNAME INITIAL_ADMIN_PASSWORD
export TEST_MARIADB_IMAGE=${1:-mariadb:11.8}

compose() {
    docker compose --env-file /dev/null -p "$project" -f compose.yaml -f - "$@" <<'YAML'
services:
  mariadb:
    image: ${TEST_MARIADB_IMAGE}
    ports: ["127.0.0.1::3306"]
    volumes: !override
      - type: tmpfs
        target: /var/lib/mysql
YAML
}

trap 'compose down' EXIT
compose up -d --wait --wait-timeout 90 mariadb
compose build backend
# Check actual tables as well as Phinx history after each operation.
check_schema() {
    compose run --rm --no-deps -T backend php -r '
        $pdo = (require "phinx.php")["environments"]["testing"]["connection"];
        $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        sort($tables);
        echo $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), " / ", implode(", ", $tables), PHP_EOL;
        $expected = $argv[1] === "down" ? ["phinxlog"] : [
            "auth_sessions", "books", "login_attempts", "phinxlog", "refresh_tokens", "user_credentials", "users"
        ];
        exit($tables === $expected ? 0 : 1);
    ' "$1"
}

phinx() {
    compose run --rm --no-deps -T backend vendor/bin/phinx "$@" -e testing --no-interaction
}

phinx migrate
check_schema up
phinx rollback -t 0
check_schema down
phinx migrate
check_schema up
phinx status

# Run the host PHPUnit suite against this migrated tmpfs database only.
endpoint=$(compose port mariadb 3306)
LIBRARY_TEST_DB_PORT=${endpoint##*:} LIBRARY_TEST_DB_PASSWORD="$DB_PASSWORD" \
    vendor/bin/phpunit tests/Integration --fail-on-skipped --fail-on-all-issues

# Two independent CLI processes must agree on one account on the empty schema.
INITIAL_ADMIN_PASSWORD=$(openssl rand -hex 32)
export INITIAL_ADMIN_PASSWORD
compose run --rm --no-deps -T backend sh -ec '
    php bin/initialize.php &
    first=$!
    php bin/initialize.php
    wait "$first"
    php -r '\''
        $db = (require "phinx.php")["environments"]["testing"]["connection"];
        $count = $db->query("SELECT COUNT(*) FROM users JOIN user_credentials ON user_id = id")->fetchColumn();
        exit($count === 1 ? 0 : 1);
    '\''
'

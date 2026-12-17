#!/bin/sh
# Local backend setup. Never source .env or print resolved Compose configuration.
set -eu
cd "$(dirname "$0")"

fail() {
    printf '%s\n' "$1" >&2
    exit 1
}

prompt=no
ide=no
for option in "$@"; do
    case "$option" in
        --admin) prompt=yes ;;
        --ide) ide=yes ;;
        *) fail 'Usage: sh setup.sh [--ide] [--admin]' ;;
    esac
done

command -v curl >/dev/null || fail 'Install curl first.'
docker compose version >/dev/null || fail 'Install Docker with Compose v2 first.'
docker info >/dev/null || fail 'Start Docker and try again.'

if [ "$ide" = yes ]; then
    command -v php >/dev/null || fail 'IDE mode requires local PHP. Use PHP 8.6 with pdo_mysql.'
    php -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);' || fail 'Enable pdo_mysql for the CLI interpreter.'
    export APP_ENV=development
    # Use the local PHP interpreter even when Composer is only available from Docker.
    (
        unset INITIAL_ADMIN_PASSWORD
        if command -v composer >/dev/null; then
            composer install --no-interaction --prefer-dist
            composer check-platform-reqs --lock
        else
            temp=$(mktemp -d)
            phar=$temp/composer.phar
            trap 'rm -f "$phar" && rmdir "$temp"' EXIT
            docker run --rm --entrypoint cat composer:2 /usr/bin/composer > "$phar"
            php "$phar" install --no-interaction --prefer-dist
            php "$phar" check-platform-reqs --lock
        fi
    )
fi

if [ ! -e .env ]; then
    [ ! -L .env ] || fail 'Refusing to write through a broken .env symlink.'
    command -v openssl >/dev/null || fail 'Install OpenSSL to generate database credentials.'
    # Generate both secrets before opening the file. Noclobber protects a concurrent setup.
    (
        umask 077
        set -C
        app_password=$(openssl rand -hex 32)
        root_password=$(openssl rand -hex 32)
        while IFS= read -r line; do
            case "$line" in
                DB_PASSWORD=) line="DB_PASSWORD=$app_password" ;;
                DB_ROOT_PASSWORD=) line="DB_ROOT_PASSWORD=$root_password" ;;
            esac
            printf '%s\n' "$line"
        done < .env.example > .env
    )
    echo 'Created private .env for local development. Keep it with this database.'
    prompt=yes
fi

docker compose config -q || fail 'Check the required database settings in .env against .env.example.'
if [ "$prompt" = yes ] && [ -z "${INITIAL_ADMIN_PASSWORD:-}" ]; then
    [ -t 0 ] || fail 'Retry in a terminal with --admin or supply INITIAL_ADMIN_PASSWORD.'
    terminal=$(stty -g)
    trap 'stty "$terminal"' EXIT
    trap 'exit 1' HUP INT TERM
    stty -echo
    printf 'Choose the initial administrator password: ' >&2
    IFS= read -r INITIAL_ADMIN_PASSWORD
    printf '\nRepeat the password: ' >&2
    IFS= read -r confirmation
    printf '\n' >&2
    stty "$terminal"
    trap - EXIT HUP INT TERM
    [ "$INITIAL_ADMIN_PASSWORD" = "$confirmation" ] || fail 'Passwords differ. Retry with --admin.'
    unset confirmation
    case "$INITIAL_ADMIN_PASSWORD" in
        *[![:space:]]*) export INITIAL_ADMIN_PASSWORD ;;
        *) fail 'A password is required. Retry with --admin.' ;;
    esac
fi

if [ "$ide" = yes ]; then
    # Only the IDE server needs a host database port. Keep the normal stack private.
    docker compose -f compose.yaml -f - up -d --wait --wait-timeout 120 mariadb <<'YAML'
services:
  mariadb:
    ports:
      - "127.0.0.1::3306"
YAML
    db_address=$(docker compose port mariadb 3306)
    export DB_HOST=127.0.0.1 DB_PORT="${db_address##*:}"
    vendor/bin/phinx migrate -e development --no-interaction
    php bin/initialize.php || fail 'For a missing first password retry sh setup.sh --ide --admin.'
    unset INITIAL_ADMIN_PASSWORD DB_ROOT_PASSWORD
    port=${BACKEND_PORT:-8080}
    echo "MariaDB at $db_address. Swagger at http://localhost:$port/api/swagger"
    echo 'Stop PHP with Ctrl+C and MariaDB with docker compose down.'
    exec php -S "localhost:$port" -t public public/index.php
fi

wait_for_api() {
    address=$(docker compose port backend 80) || return 1
    curl -fsS --noproxy '*' --retry 12 --retry-all-errors --retry-delay 1 --max-time 5 \
        "http://$address/api/statistics" >/dev/null
}

# Compose runs the locked Composer build, waits for MariaDB, migrates and initializes the admin.
if ! docker compose up --build -d --wait --wait-timeout 180 || ! wait_for_api; then
    fail 'Startup failed. Check docker compose logs backend. For a missing first password retry sh setup.sh --admin.'
fi

# An existing .env may also have supplied the secret. Never edit that file.
if docker compose exec -T backend sh -c 'test -n "$INITIAL_ADMIN_PASSWORD"'; then
    export INITIAL_ADMIN_PASSWORD=''
    docker compose up -d --no-deps --force-recreate --wait --wait-timeout 120 backend
    wait_for_api || fail 'Backend did not respond after removing the initial password.'
    echo 'If you supplied INITIAL_ADMIN_PASSWORD via .env or your shell, remove it there too.'
fi

echo "Library API ready at http://localhost:${address##*:}/api/statistics"
echo 'Stop with docker compose down. Keep the database volume and .env.'

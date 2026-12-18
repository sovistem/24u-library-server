#!/bin/sh
# One-command local setup. Never source .env or print resolved Compose configuration.
#   sh setup.sh            MariaDB, backend and frontend in Docker (D-42)
#   sh setup.sh --backend  MariaDB and backend in Docker, API on localhost:${APP_PORT:-8080}
#   sh setup.sh --dev      local PHP server for any editor/IDE, MariaDB in Docker or from .env.ide
#                          (--ide is an older alias for --dev)
#   --admin                ask for the first administrator password again
set -eu
cd "$(dirname "$0")"

fail() {
    printf '%s\n' "$1" >&2
    exit 1
}

usage='Usage: sh setup.sh [--dev | --backend] [--admin]'
prompt=no
ide=no
backend=no
for option in "$@"; do
    case "$option" in
        --admin) prompt=yes ;;
        --dev|--ide) ide=yes ;;
        --backend) backend=yes ;;
        *) fail "$usage" ;;
    esac
done
[ "$ide" = no ] || [ "$backend" = no ] || fail "$usage"

# Backend-only mode publishes Apache through a small override file instead of Nginx.
compose() {
    if [ "$backend" = yes ]; then
        docker compose -f compose.yaml -f docker/backend-port.yaml "$@"
    else
        docker compose "$@"
    fi
}

external=no
if [ "$ide" = yes ] && [ -f .env.ide ]; then
    external=yes
else
    command -v curl >/dev/null || fail 'Install curl first.'
    docker compose version >/dev/null || fail 'Install Docker with Compose v2 first.'
    docker info >/dev/null || fail 'Start Docker and try again.'
fi
if [ "$ide" = no ] && [ "$backend" = no ]; then
    # The full stack builds the frontend from its own repository.
    client=${CLIENT_DIR:-../24u-library-client}
    client_url=https://github.com/sovistem/24u-library-client.git
    if [ ! -f "$client/Dockerfile" ]; then
        missing="Docker Compose needs the frontend. Clone $client_url to $client, set CLIENT_DIR or use --backend."
        [ -t 0 ] && [ ! -e "$client" ] && command -v git >/dev/null || fail "$missing"
        printf 'Frontend not found. Clone %s to %s? [Y/n] ' "$client_url" "$client" >&2
        IFS= read -r answer
        case "$answer" in
            ''|y|Y|yes) git clone "$client_url" "$client" ;;
            *) fail "$missing" ;;
        esac
    fi
fi

if [ "$ide" = yes ]; then
    command -v php >/dev/null || fail 'Development mode requires local PHP. Use PHP 8.6 with pdo_mysql.'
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

if [ "$external" = no ] && [ ! -e .env ]; then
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

if [ "$external" = no ]; then
    compose config -q || fail 'Check the required database settings in .env against .env.example.'
fi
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

if [ "$ide" = yes ] && [ "$external" = no ]; then
    # Only the local PHP server needs a host database port. Keep the normal stack private.
    docker compose -f compose.yaml -f - up -d --wait --wait-timeout 120 mariadb <<'YAML'
services:
  mariadb:
    ports:
      - "127.0.0.1::3306"
YAML
    db_address=$(docker compose port mariadb 3306)
    export DB_HOST=127.0.0.1 DB_PORT="${db_address##*:}"
    echo "MariaDB at $db_address. Stop MariaDB with docker compose down."
fi

if [ "$ide" = yes ]; then
    if [ "$external" = yes ]; then
        echo 'Using the existing MariaDB configured in .env.ide. Compose will not start a database.'
    fi
    vendor/bin/phinx migrate -e development --no-interaction
    php bin/initialize.php || fail 'For a missing first password retry sh setup.sh --dev --admin.'
    unset INITIAL_ADMIN_PASSWORD DB_ROOT_PASSWORD
    port=${APP_PORT:-8080}
    echo "Swagger at http://localhost:$port/api/swagger"
    echo 'Stop PHP with Ctrl+C.'
    exec php -S "localhost:$port" -t public public/index.php
fi

# The browser entry point: Nginx in the full stack, Apache in backend-only mode.
entry=frontend
[ "$backend" = no ] || entry=backend
wait_for_api() {
    address=$(compose port "$entry" 80) || return 1
    curl -fsS --noproxy '*' --retry 12 --retry-all-errors --retry-delay 1 --max-time 5 \
        "http://$address/api/statistics" >/dev/null
}

# Compose builds the images, waits for MariaDB, migrates, initializes the admin and starts Nginx last.
services='mariadb backend frontend'
[ "$backend" = no ] || services='mariadb backend'
# shellcheck disable=SC2086 # intentional word splitting of the service list
if ! compose up --build -d --wait --wait-timeout 180 $services || ! wait_for_api; then
    fail 'Startup failed. Check docker compose logs backend. For a missing first password retry sh setup.sh --admin.'
fi

# An existing .env may also have supplied the secret. Never edit that file.
if compose exec -T backend sh -c 'test -n "$INITIAL_ADMIN_PASSWORD"'; then
    export INITIAL_ADMIN_PASSWORD=''
    # Recreate Nginx too: it resolves the backend address only when it starts.
    # shellcheck disable=SC2086
    compose up -d --force-recreate --wait --wait-timeout 120 ${services#mariadb }
    wait_for_api || fail 'Backend did not respond after removing the initial password.'
    echo 'If you supplied INITIAL_ADMIN_PASSWORD via .env or your shell, remove it there too.'
fi

if [ "$backend" = yes ]; then
    echo "Library API ready at http://localhost:${address##*:}/api (Swagger in development: /api/swagger)."
else
    echo "Library ready at http://localhost:${address##*:} (API under /api)."
fi
echo 'Stop with docker compose down. Keep the database volume and .env.'

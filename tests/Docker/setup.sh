#!/bin/sh
# Exercise the installer without the developer's .env, vendor tree, database or port.
set -eu
cd "$(dirname "$0")/../.."
work=$(mktemp -d)
# The copy lives in a temporary directory, so point Compose at the real client checkout.
CLIENT_DIR=$(cd "${CLIENT_DIR:-../24u-library-client}" && pwd)
export CLIENT_DIR
project="library-setup-$(openssl rand -hex 5)"
export COMPOSE_PROJECT_NAME="$project" APP_PORT=0
unset COMPOSE_FILE COMPOSE_ENV_FILES APP_ENV DB_HOST DB_PORT DB_NAME DB_USERNAME DB_PASSWORD DB_ROOT_PASSWORD
unset INITIAL_ADMIN_USERNAME INITIAL_ADMIN_PASSWORD AUTH_TRUSTED_ORIGIN PUBLIC_ORIGIN
cp -R setup.sh .env.example .dockerignore compose.yaml Dockerfile composer.json composer.lock \
    bin config database docker phinx.php public resources src "$work/"
cd "$work"
server=
cleanup() {
    if [ -n "$server" ]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    if [ -f .env ]; then
        # Remove the volume and built images unless KEEP_TEST_VOLUME=1 is set for debugging.
        if [ "${KEEP_TEST_VOLUME:-}" = 1 ]; then
            docker compose down
            echo "Retained volume: ${project}_database"
        else
            docker compose down -v --rmi local
        fi
    fi
    cd /
    rm -rf "$work"
}
trap cleanup EXIT

password=$(openssl rand -hex 24)
start_ide() {
    APP_PORT=$(php -r '
        $socket = stream_socket_server("tcp://127.0.0.1:0");
        echo explode(":", stream_socket_get_name($socket, false))[1];
    ')
    sh setup.sh --dev &
    server=$!
    url="http://localhost:$APP_PORT/api"
    attempt=0
    while [ "$attempt" -lt 180 ]; do
        attempt=$((attempt + 1))
        kill -0 "$server" || exit 1
        if curl -fs --max-time 2 "$url/statistics" | grep -q '^{"totalBooks":0}$'; then
            test -x vendor/bin/phpunit
            curl -fsS --max-time 5 "$url/openapi.json" >/dev/null
            return 0
        fi
        sleep 1
    done
    return 1
}

if [ "${1:-}" = --dev ]; then
    INITIAL_ADMIN_PASSWORD="$password" start_ide
    echo 'Clean IDE setup passed.'
    kill "$server"
    wait "$server" 2>/dev/null || true
    server=

    # Reuse the isolated test DB as an independent server. Compose must not be invoked.
    address=$(docker compose port mariadb 3306)
    umask 077
    {
        echo 'DB_HOST=127.0.0.1'
        echo "DB_PORT=${address##*:}"
        grep -E '^DB_(NAME|USERNAME|PASSWORD)=' .env
    } > .env.ide
    COMPOSE_FILE="$work/missing.yaml" start_ide
    echo 'External IDE database passed.'
    exit 0
fi

if [ "${1:-}" = --backend ]; then
    # Backend-only mode must not need or start the frontend.
    CLIENT_DIR="$work/missing-client" INITIAL_ADMIN_PASSWORD="$password" sh setup.sh --backend </dev/null
    address=$(docker compose -f compose.yaml -f docker/backend-port.yaml port backend 80)
    test "$(curl -fsS --max-time 5 "http://$address/api/statistics")" = '{"totalBooks":0}'
    test -z "$(docker compose ps -q frontend)"
    docker compose exec -T backend sh -ec 'test -z "$INITIAL_ADMIN_PASSWORD"'
    echo 'Backend-only setup passed.'
    exit 0
fi

INITIAL_ADMIN_PASSWORD="$password" sh setup.sh
test ! -d vendor
test "$(ls -ld .env | cut -c 1-10)" = '-rw-------'
grep -q '^INITIAL_ADMIN_PASSWORD=$' .env
original=$(cksum < .env)
docker compose exec -T backend sh -ec 'test -z "$INITIAL_ADMIN_PASSWORD"'
docker compose down
sh setup.sh
test "$original" = "$(cksum < .env)"
# The original password must still work after an installation without the secret.
printf '%s' "$password" | docker compose exec -T backend php -r '
    $pdo = (require "phinx.php")["environments"]["development"]["connection"];
    $hashes = $pdo->query("SELECT password_hash FROM user_credentials")->fetchAll(PDO::FETCH_COLUMN);
    exit(count($hashes) === 1 && password_verify(stream_get_contents(STDIN), $hashes[0]) ? 0 : 1);
'
echo 'Clean setup and restart passed.'

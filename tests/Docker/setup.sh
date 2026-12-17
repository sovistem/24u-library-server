#!/bin/sh
# Exercise the installer without the developer's .env, vendor tree, database or port.
set -eu
cd "$(dirname "$0")/../.."
work=$(mktemp -d)
project="library-setup-$(openssl rand -hex 5)"
export COMPOSE_PROJECT_NAME="$project" BACKEND_PORT=0
unset COMPOSE_FILE COMPOSE_ENV_FILES APP_ENV DB_NAME DB_USERNAME DB_PASSWORD DB_ROOT_PASSWORD
unset INITIAL_ADMIN_USERNAME INITIAL_ADMIN_PASSWORD AUTH_TRUSTED_ORIGIN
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
        docker compose down
        echo "Retained volume: ${project}_database"
    fi
    cd /
    rm -rf "$work"
}
trap cleanup EXIT

password=$(openssl rand -hex 24)
if [ "${1:-}" = --ide ]; then
    BACKEND_PORT=$(php -r '
        $socket = stream_socket_server("tcp://127.0.0.1:0");
        echo explode(":", stream_socket_get_name($socket, false))[1];
    ')
    INITIAL_ADMIN_PASSWORD="$password" sh setup.sh --ide &
    server=$!
    url="http://localhost:$BACKEND_PORT/api"
    attempt=0
    while [ "$attempt" -lt 180 ]; do
        attempt=$((attempt + 1))
        kill -0 "$server" || exit 1
        if curl -fs --max-time 2 "$url/statistics" | grep -q '^{"totalBooks":0}$'; then
            test -x vendor/bin/phpunit
            curl -fsS --max-time 5 "$url/openapi.json" >/dev/null
            echo 'Clean IDE setup passed.'
            exit 0
        fi
        sleep 1
    done
    exit 1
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

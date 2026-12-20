#!/bin/sh
# Full D-42 stack through Nginx: isolated project, fresh volume, synthetic secrets, random free port.
# Checks what only the proxy can break: routing, cookies, CSRF origin, uploads and error pass-through.
set -eu
cd "$(dirname "$0")/../.."
project="library-stack-$(openssl rand -hex 5)"
APP_PORT=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')
DB_PASSWORD=$(openssl rand -hex 24)
DB_ROOT_PASSWORD=$(openssl rand -hex 24)
INITIAL_ADMIN_PASSWORD=$(openssl rand -hex 24)
password=$INITIAL_ADMIN_PASSWORD
export APP_PORT DB_PASSWORD DB_ROOT_PASSWORD INITIAL_ADMIN_PASSWORD
# Local HTTP needs development mode: production accepts only an HTTPS origin (covered by compose.sh).
export APP_ENV=development DB_NAME=library_test DB_USERNAME=test_user INITIAL_ADMIN_USERNAME=stack-test
unset PUBLIC_ORIGIN
origin="http://localhost:$APP_PORT"
jar=$(mktemp)

compose() {
    docker compose --env-file /dev/null -p "$project" -f compose.yaml "$@"
}
cleanup() {
    rm -f "$jar"
    # Remove the volume and built images unless KEEP_TEST_VOLUME=1 is set for debugging.
    if [ "${KEEP_TEST_VOLUME:-}" = 1 ]; then
        compose down
        echo "Retained volume: ${project}_database"
    else
        compose down -v --rmi local
    fi
}
trap cleanup EXIT

fail() {
    echo "FAIL: $1" >&2
    exit 1
}
# Print "status content-type" for a request; extra curl arguments are passed through.
probe() {
    curl -s -o /dev/null -w '%{http_code} %{content_type}' "$@"
}
expect() {
    case "$2" in
        $3) echo "ok   $1" ;;
        *) fail "$1: got '$2', expected '$3'" ;;
    esac
}
csrf() {
    curl -s -b "$jar" -c "$jar" -H 'X-CSRF-Protection: 1' -H "Origin: $origin" "$@"
}

compose up --build -d --wait --wait-timeout 300

# Static files and client routes.
expect 'app shell' "$(probe "$origin/")" '200 text/html*'
expect 'client route falls back to the app' "$(probe "$origin/books/0190f2a4-0000-7000-8000-000000000000")" '200 text/html*'
expect 'missing asset is not the app' "$(probe "$origin/assets/missing.js")" '404*'
expect 'config.js is not cached' "$(curl -sI "$origin/config.js" | tr -d '\r' | grep -i '^cache-control:')" '*no-store*'
curl -fsS "$origin/config.js" | grep -q "apiOrigin: '$origin'" || fail 'config.js must contain the public origin'
echo 'ok   config.js contains the public origin'

# API pass-through, including errors that must stay JSON (not the app shell).
expect 'statistics' "$(curl -fsS "$origin/api/statistics")" '{"totalBooks":0}'
# A file extension under /api must still reach the backend, not the static-file rule.
expect 'API path with extension' "$(probe "$origin/api/openapi.json")" '200 application/json*'
expect 'unknown API path' "$(probe "$origin/api/missing")" '404 application/problem+json*'
expect 'validation error' "$(probe "$origin/api/books?pageSize=1000")" '422 application/problem+json*'
expect 'write without token' "$(probe -X POST "$origin/api/books")" '401 application/problem+json*'
expect 'login from a foreign origin' "$(probe -X POST -H 'X-CSRF-Protection: 1' -H 'Origin: https://evil.test' \
    -H 'Content-Type: application/json' -d '{}' "$origin/api/auth/login")" '403*'

# Login sets the refresh cookie through the proxy; refresh rotates it; the new token authorizes writes.
login=$(csrf -H 'Content-Type: application/json' \
    -d "{\"username\":\"stack-test\",\"password\":\"$password\"}" "$origin/api/auth/login")
token=$(printf '%s' "$login" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["accessToken"] ?? "";')
[ -n "$token" ] || fail 'login returned no access token'
grep -q library_refresh_token "$jar" || fail 'login did not set the refresh cookie'
echo 'ok   login and refresh cookie'
refreshed=$(csrf -X POST "$origin/api/auth/refresh")
token=$(printf '%s' "$refreshed" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["accessToken"] ?? "";')
[ -n "$token" ] || fail 'refresh returned no access token'
echo 'ok   session refresh'

# Multipart import through Nginx, then a repeat that must only report duplicates.
import() {
    curl -fsS -H "Authorization: Bearer $token" -F 'file=@examples/books.json;type=application/json' "$origin/api/books/import"
}
import >/dev/null
expect 'import stored books' "$(curl -fsS "$origin/api/statistics")" '{"totalBooks":5}'
import >/dev/null
expect 'repeated import adds nothing' "$(curl -fsS "$origin/api/statistics")" '{"totalBooks":5}'

# Export through Nginx: an attachment that imports back as duplicates only (D-37).
export_file=$(mktemp)
headers=$(curl -fsS -D - -o "$export_file" -H "Authorization: Bearer $token" "$origin/api/books/export?sortBy=title" | tr -d '\r')
printf '%s' "$headers" | grep -qi '^content-type: application/octet-stream' || fail 'export content type'
printf '%s' "$headers" | grep -qi '^content-disposition: attachment; filename="books.json"' || fail 'export file name'
summary=$(curl -fsS -H "Authorization: Bearer $token" -F "file=@$export_file;type=application/json" "$origin/api/books/import")
rm -f "$export_file"
expect 'exported file imports back as duplicates' "$summary" '*"importedItems":0,"duplicateItems":5*'
expect 'export without token' "$(probe "$origin/api/books/export")" '401 application/problem+json*'

# Recreate all containers: data and the admin password must survive (the password is no longer supplied).
compose down
INITIAL_ADMIN_PASSWORD='' compose up -d --wait --wait-timeout 180
expect 'data after restart' "$(curl -fsS "$origin/api/statistics")" '{"totalBooks":5}'
rm -f "$jar" && jar=$(mktemp)
csrf -o /dev/null -f -H 'Content-Type: application/json' \
    -d "{\"username\":\"stack-test\",\"password\":\"$password\"}" "$origin/api/auth/login" || fail 'login after restart'
echo 'ok   login after restart'
echo 'Full stack through Nginx passed.'

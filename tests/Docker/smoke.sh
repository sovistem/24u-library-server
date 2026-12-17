#!/bin/sh
# Exercise Apache with synthetic settings and no database or project .env.
set -eu
image=${1:-library-backend:3.3}
id=$(docker run --rm -d -p 127.0.0.1::80 \
    -e APP_ENV=production -e DB_NAME=library_test -e DB_USERNAME=test_user -e DB_PASSWORD=synthetic \
    "$image")
trap 'docker stop "$id" >/dev/null' EXIT
url="http://$(docker port "$id" 80/tcp)"

# Apache may still be starting when Docker publishes the port.
body=$(curl -fsS --retry 5 --retry-all-errors --retry-delay 1 --max-time 5 "$url/api/health")
test "$body" = '{"status":"ok"}'
echo "Health check passed"

# Public capabilities must work without a running database.
curl -fsS --max-time 5 "$url/api/capabilities" | docker exec -i "$id" php -r '
    $actual = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    exit($actual === [
        "import" => ["maxFileSizeBytes" => 5242880, "maxItems" => 1000],
        "export" => ["enabled" => false],
    ] ? 0 : 1);
'
docker exec "$id" php -r '
    exit(ini_parse_quantity(ini_get("upload_max_filesize")) === 6 * 1024 * 1024
        && ini_parse_quantity(ini_get("post_max_size")) === 8 * 1024 * 1024 ? 0 : 1);
'
# One byte above the Apache limit must be rejected before Slim dispatches the request.
code=$(head -c 7340033 /dev/zero | curl -sS --max-time 10 -o /dev/null -w '%{http_code}' \
    -H 'Content-Type: application/octet-stream' --data-binary @- "$url/api/books/import")
echo "Oversized import request $code"
test "$code" = 413

# These files exist outside the public directory or must be excluded from the image.
for path in /.env /composer.lock /config/appsettings.yaml /vendor/autoload.php /api/swagger; do
    code=$(curl -sS --max-time 5 -o /dev/null -w '%{http_code}' "$url$path")
    echo "$path $code"
    test "$code" = 404
done

docker exec "$id" sh -ec 'test ! -e .env && test ! -e vendor/bin/phpunit && ! command -v composer'
docker exec "$id" php -r '
    echo PHP_VERSION, " ", php_uname("m"), PHP_EOL;
    exit(extension_loaded("pdo_mysql") && in_array("argon2id", password_algos(), true) ? 0 : 1);
'

#!/bin/sh
# Backend container start (D-42). Any failure stops the container before Apache serves requests.
set -eu

# 1. Bring the schema up to date. Phinx skips migrations that already ran.
vendor/bin/phinx migrate -e "$APP_ENV" --no-interaction

# 2. Create the first administrator once. An existing account and its password are never changed.
php bin/initialize.php

# 3. Apache does not need the first password. Replace this shell so Apache receives stop signals.
unset INITIAL_ADMIN_PASSWORD
exec apache2-foreground

# 1. Use the same PHP version and extensions for Composer and Apache.
FROM php:8.6-apache AS base
WORKDIR /var/www/html
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && docker-php-ext-install pdo_mysql \
    && php -r 'exit(in_array("argon2id", password_algos(), true) ? 0 : 1);'

# 2. Keep the installer and archive tools in a separate build stage.
FROM base AS dependencies
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

# 3. Cache the locked packages independently of application code changes.
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-plugins --no-scripts \
    && composer check-platform-reqs --no-dev

# 4. Start from the clean PHP base and copy only runtime files.
FROM base AS runtime
COPY --from=dependencies /var/www/html/vendor/ ./vendor/
COPY phinx.php ./
COPY bin/initialize.php ./bin/
COPY database/migrations/ ./database/migrations/
COPY config/ ./config/
COPY src/ ./src/
COPY resources/ ./resources/
COPY public/ ./public/

# 5. Serve only public/. The start script migrates, initializes the admin, then runs Apache.
COPY docker/import.ini $PHP_INI_DIR/conf.d/import.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY --chmod=755 docker/start.sh /usr/local/bin/library-start
RUN apache2ctl configtest
CMD ["library-start"]


FROM node:24-bookworm-slim AS frontend
WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY . .
RUN npm run build


FROM php:8.3.37-fpm-bookworm AS php-extensions

RUN apt-get update && apt-get install -y --no-install-recommends \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libpq-dev \
        libwebp-dev \
        libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        gd \
        intl \
        pdo_pgsql \
        zip \
    && rm -rf /var/lib/apt/lists/*


FROM php:8.3.37-fpm-bookworm AS app
WORKDIR /var/www/html

ENV TZ=Asia/Jakarta

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        tzdata \
        libfreetype6 \
        libicu72 \
        libjpeg62-turbo \
        libpng16-16 \
        libpq5 \
        libwebp7 \
        libzip4 \
    && ln -snf /usr/share/zoneinfo/Asia/Jakarta /etc/localtime \
    && echo "Asia/Jakarta" > /etc/timezone \
    && rm -rf /var/lib/apt/lists/*

COPY --from=php-extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=php-extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php-fpm/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/php-fpm/zz-app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php-fpm/entrypoint.sh /usr/local/bin/php-fpm-entrypoint

COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --no-scripts \
        --optimize-autoloader \
        --prefer-dist

COPY . .
COPY --from=frontend /app/public/build/ ./public/build/

RUN mkdir -p \
        storage/app \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
        /run/php-fpm \
    && chown -R www-data:www-data storage bootstrap/cache /run/php-fpm \
    && chmod 0755 /run/php-fpm \
    && chmod 0755 /usr/local/bin/php-fpm-entrypoint \
    && composer dump-autoload \
        --classmap-authoritative \
        --no-dev \
        --no-interaction \
        --no-scripts \
        --optimize \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache \
    && composer check-platform-reqs --no-dev \
    && php -r '$required = ["bcmath", "ctype", "curl", "dom", "fileinfo", "filter", "gd", "hash", "intl", "mbstring", "openssl", "pcre", "pdo", "pdo_pgsql", "session", "tokenizer", "xml", "zip"]; foreach ($required as $extension) { if (! extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: {$extension}\n"); exit(1); } }' \
    && rm -f /usr/bin/composer

ENV APP_ENV=production \
    APP_DEBUG=false

ENTRYPOINT ["/usr/local/bin/php-fpm-entrypoint"]
CMD ["php-fpm", "-F"]


FROM nginx:1.30.8-alpine3.24 AS web

RUN mkdir -p /etc/nginx/snippets

COPY --from=app /var/www/html/public /var/www/html/public
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/nginx/fastcgi-laravel.conf /etc/nginx/snippets/fastcgi-laravel.conf

EXPOSE 8080 8081

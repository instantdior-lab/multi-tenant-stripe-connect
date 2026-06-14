FROM php:8.3-cli-alpine

WORKDIR /app

RUN apk add --no-cache git unzip libpq-dev oniguruma-dev \
    && docker-php-ext-install mbstring pdo pdo_pgsql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock* ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts --no-autoloader

COPY . .
RUN composer dump-autoload --optimize

EXPOSE 8080

CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8080"]

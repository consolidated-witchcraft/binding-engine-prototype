FROM composer:2 AS composer
FROM php:8.4-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libpq-dev libonig-dev libxml2-dev libcurl4-openssl-dev sassc libssl-dev \
    && docker-php-ext-install pdo_pgsql mbstring dom xml xmlwriter curl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/bin/composer
WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1

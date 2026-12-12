FROM php:8.4-cli-alpine

RUN apk add --no-cache sqlite-dev oniguruma-dev \
    && docker-php-ext-install pdo_sqlite mbstring

WORKDIR /workspace
USER 65534:65534

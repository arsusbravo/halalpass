# syntax=docker/dockerfile:1

# Keep in step with composer.json ("php": "^8.3") and .nvmrc.
ARG PHP_VERSION=8.3
ARG NODE_VERSION=22

############################################
# 1. Composer dependencies (no dev, no scripts). Cached until composer.lock changes.
############################################
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# Platform requirements are checked against the real runtime image in the final stage.
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-autoloader \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --ignore-platform-reqs

############################################
# 2. Node binaries, taken from the official image.
############################################
FROM node:${NODE_VERSION}-bookworm-slim AS node

############################################
# 3. PHP CLI + Node. The Wayfinder Vite plugin runs "php artisan wayfinder:generate"
#    during "npm run build", so the asset build needs PHP and the vendor folder.
#    compose.dev.yaml also uses this stage for the Vite dev server.
############################################
FROM serversideup/php:${PHP_VERSION}-cli AS node-php
USER root
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && node --version && npm --version
WORKDIR /app

############################################
# 4. Build front-end assets.
############################################
FROM node-php AS assets
ARG VITE_APP_NAME=HalalPass
ENV VITE_APP_NAME=${VITE_APP_NAME}

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY --from=vendor /app/vendor ./vendor
COPY . .
RUN composer dump-autoload --no-dev --no-scripts --no-interaction \
    && php artisan package:discover --ansi \
    && npm run build

############################################
# 5. Runtime base: nginx + php-fpm on port 8080, running as www-data.
############################################
FROM serversideup/php:${PHP_VERSION}-fpm-nginx AS base
USER root
# gd: dompdf needs it to embed the company signature (PNG/JPG) in the SJPH PDF.
# Everything else used (pdo_mysql, zip, mbstring, dom, fileinfo) ships with the image.
RUN install-php-extensions gd
USER www-data

############################################
# 6. Production image.
############################################
FROM base AS production
WORKDIR /var/www/html

# Libraries first: these layers stay cached when only application code changes.
COPY --chown=www-data:www-data --from=vendor /app/vendor ./vendor
COPY --chown=www-data:www-data . .
COPY --chown=www-data:www-data --from=assets /app/public/build ./public/build

RUN composer dump-autoload --no-dev --optimize --no-scripts --no-interaction \
    && composer check-platform-reqs --no-dev \
    && php artisan package:discover --ansi \
    && mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

EXPOSE 8080

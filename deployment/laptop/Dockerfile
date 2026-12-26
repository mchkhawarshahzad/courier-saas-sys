# For trying the platform on one computer. Servers are set up by deployment/provision.sh.
FROM node:22-bookworm-slim AS pages
WORKDIR /app
COPY package.json package-lock.json vite.config.js ./
RUN npm ci --no-audit --no-fund
COPY resources ./resources
COPY public ./public
RUN npm run build

FROM ubuntu:24.04
RUN apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends \
        ca-certificates composer git mysql-client unzip \
        php8.3-cli php8.3-bcmath php8.3-curl php8.3-gd php8.3-intl php8.3-mbstring php8.3-mysql php8.3-redis php8.3-xml php8.3-zip \
    && rm -rf /var/lib/apt/lists/*
RUN printf 'memory_limit=512M\nupload_max_filesize=20M\npost_max_size=25M\nopcache.enable_cli=1\nopcache.jit_buffer_size=0\n' > /etc/php/8.3/cli/conf.d/99-courier.ini
WORKDIR /app
COPY composer.json composer.lock ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --no-scripts --no-autoloader --prefer-dist --quiet
COPY . .
COPY --from=pages /app/public/build ./public/build
RUN mkdir -p storage/app/private storage/app/public storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache \
    && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --optimize --quiet \
    && ln -sfn /app/storage/app/public public/storage \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data

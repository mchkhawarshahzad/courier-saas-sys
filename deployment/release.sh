#!/usr/bin/env bash
# Updates a server to the checked-out code. Run as the deploy user from the project root, after git pull.
set -euo pipefail

composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci
npm run build

php artisan down --retry=30
trap 'echo "Release failed. The site is still in maintenance mode; fix the cause, then run: php artisan up" >&2' ERR

php artisan migrate --force
php artisan permissions:sync
php artisan operations:install
php artisan website:install
php artisan finance:install
php artisan optimize
php artisan queue:restart
php artisan reverb:restart
sudo systemctl reload php8.3-fpm

php artisan up

#!/usr/bin/env bash
set -Eeuo pipefail

APP_DIR="/var/www/pbkk-fp"
cd "$APP_DIR"

echo "Starting deployment..."

git pull --ff-only origin main

composer install \
  --no-dev \
  --prefer-dist \
  --no-interaction \
  --optimize-autoloader

npm ci
npm --prefix terminal-gateway ci
npm run build

# Rebuild these only when the corresponding Docker runner changes.
sudo docker build -t sandbox-runner:latest .
sudo docker build -t ide-preview-php:local docker/preview
sudo docker build -t harness-php:local docker/harness

php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

sudo systemctl restart php8.5-fpm
sudo systemctl restart apache2
sudo systemctl restart pbkk-terminal-gateway

echo "Deployment finished successfully!"

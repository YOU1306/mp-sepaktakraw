#!/usr/bin/env bash
#
# Deploy/redeploy the app on the server. Run as the deploy user, from the
# app directory (or let the GitHub Actions workflow run it over SSH):
#
#   cd /var/www/mp-sepaktakraw && bash deploy/deploy.sh
#
# First deploy on a brand new server (runs migrations WITH seeders, and
# links storage) — see docs/DEPLOYMENT.md step "First deploy":
#
#   cd /var/www/mp-sepaktakraw && bash deploy/deploy.sh --first-run

set -euo pipefail

FIRST_RUN=false
if [[ "${1:-}" == "--first-run" ]]; then
  FIRST_RUN=true
fi

PHP_BIN="${PHP_BIN:-php8.4}"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "${APP_DIR}"

if [ ! -f .env ]; then
  echo "ERROR: .env not found in ${APP_DIR}. Copy .env.production.example to .env and fill it in first." >&2
  exit 1
fi

echo "==> Pulling latest code"
git fetch origin
git reset --hard origin/main

echo "==> Installing PHP dependencies"
composer install --no-dev --optimize-autoloader --no-interaction
composer audit --locked --no-interaction

echo "==> Installing JS dependencies and building assets"
npm ci
npm run build

echo "==> Ensuring APP_KEY is set"
if ! grep -q '^APP_KEY=base64' .env; then
  ${PHP_BIN} artisan key:generate --force
fi

echo "==> Validating production configuration"
${PHP_BIN} artisan config:clear
if [ "${FIRST_RUN}" = true ]; then
  ${PHP_BIN} artisan app:production-readiness --first-run
else
  ${PHP_BIN} artisan app:production-readiness
fi
${PHP_BIN} artisan schedule:list

if [ "${FIRST_RUN}" = true ]; then
  echo "==> First run: migrating + seeding database"
  ${PHP_BIN} artisan migrate --force
  ${PHP_BIN} artisan db:seed --force
  ${PHP_BIN} artisan storage:link || true
else
  echo "==> Migrating database (no seeding)"
  ${PHP_BIN} artisan migrate --force
fi

echo "==> Verifying writable storage/cache directories"
for writable_dir in storage/framework storage/logs bootstrap/cache; do
  if [ ! -w "${writable_dir}" ]; then
    echo "ERROR: ${writable_dir} is not writable by $(id -un). Run the ACL setup from deploy/server-setup.sh." >&2
    exit 1
  fi
done

echo "==> Caching config/routes/views"
${PHP_BIN} artisan optimize:clear
${PHP_BIN} artisan config:cache
${PHP_BIN} artisan route:cache
${PHP_BIN} artisan view:cache
${PHP_BIN} artisan event:cache

echo "==> Restarting PHP-FPM and queue worker"
sudo systemctl reload php8.4-fpm
sudo supervisorctl restart mp-sepaktakraw-worker:*

echo "==> Deploy complete."

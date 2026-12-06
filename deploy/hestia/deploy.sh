#!/usr/bin/env bash
# Deploy (or update) the Laravel control plane into the Hestia web domain. Run as root on this server.
#   deploy/hestia/deploy.sh
set -euo pipefail
USER_NAME=${ASHLAB_HESTIA_USER:-ashlabtech}
DOMAIN=${ASHLAB_DOMAIN:-vpn.ashlabtech.ng}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SRC=$ROOT/backend
DEST=/home/$USER_NAME/web/$DOMAIN/public_html
as_user() { runuser -u "$USER_NAME" -- bash -c "cd '$DEST' && $*"; }

[[ -d $DEST ]] || { echo "web domain not set up; run setup.sh first" >&2; exit 1; }
[[ -f $DEST/.env ]] || { echo "$DEST/.env missing; run setup.sh first" >&2; exit 1; }

echo "==> Syncing code"
rsync -a --delete \
  --exclude '.env' --exclude '.env.*' --exclude 'storage/' --exclude 'vendor/' --exclude 'node_modules/' \
  --exclude 'tests/' --exclude 'phpunit.xml' --exclude 'bootstrap/cache/*.php' --exclude '.phpunit.*' \
  "$SRC/" "$DEST/"
# storage skeleton (never overwrite runtime data such as logs or the agent CA)
rsync -a --ignore-existing --exclude '*.log' "$SRC/storage/" "$DEST/storage/"
chown -R "$USER_NAME:$USER_NAME" "$DEST"
find "$DEST/storage" "$DEST/bootstrap/cache" -type d -exec chmod 775 {} +

echo "==> Dependencies"
as_user "COMPOSER_HOME=\$HOME/.composer composer install --no-dev --optimize-autoloader --no-interaction --quiet"

echo "==> Database and caches"
as_user "php artisan down --retry=15 >/dev/null 2>&1 || true"
as_user "php artisan migrate --force"
as_user "php artisan db:seed --class=Database\\\\Seeders\\\\RolesSeeder --force"
as_user "php artisan optimize"
as_user "php artisan up"
echo "==> Deployed $(git -C "$ROOT" rev-parse --short HEAD 2>/dev/null || echo unknown) to https://$DOMAIN"

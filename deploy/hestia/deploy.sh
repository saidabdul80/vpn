#!/usr/bin/env bash
# Deploy (or update) the Laravel control plane into the Hestia web domain from the GitHub repo.
# Run as root on this server:
#   deploy/hestia/deploy.sh            # latest commit on main
#   deploy/hestia/deploy.sh v1.2.0     # a branch, tag or commit
# Only what is pushed to GitHub is deployed; local, uncommitted changes are never used.
set -euo pipefail
USER_NAME=${ASHLAB_HESTIA_USER:-ashlabtech}
DOMAIN=${ASHLAB_DOMAIN:-vpn.ashlabtech.ng}
REPO=${ASHLAB_REPO:-https://github.com/saidabdul80/vpn.git}
REF=${1:-${ASHLAB_REF:-main}}
ROOT=${ASHLAB_CHECKOUT:-/opt/ashlab-vpn/src}
SRC=$ROOT/backend
DEST=/home/$USER_NAME/web/$DOMAIN/public_html
as_user() { runuser -u "$USER_NAME" -- bash -c "cd '$DEST' && $*"; }

[[ -d $DEST ]] || { echo "web domain not set up; run setup.sh first" >&2; exit 1; }
[[ -f $DEST/.env ]] || { echo "$DEST/.env missing; run setup.sh first" >&2; exit 1; }

echo "==> Fetching $REF from $REPO"
if [[ ! -d $ROOT/.git ]]; then
  install -d -m 755 "$(dirname "$ROOT")"
  git clone --quiet "$REPO" "$ROOT"
fi
git -C "$ROOT" remote set-url origin "$REPO"
git -C "$ROOT" fetch --quiet --prune --tags origin
# A branch name deploys its latest pushed commit; a tag or commit deploys exactly that.
if git -C "$ROOT" rev-parse --verify --quiet "origin/$REF^{commit}" >/dev/null; then TARGET="origin/$REF"; else TARGET="$REF"; fi
git -C "$ROOT" -c advice.detachedHead=false checkout --quiet --force --detach "$TARGET"
git -C "$ROOT" clean -fdq -e node_modules -e vendor
COMMIT=$(git -C "$ROOT" rev-parse --short HEAD)
echo "    $(git -C "$ROOT" log -1 --format='%h %s (%cr)')"

echo "==> Building dashboard assets"
( cd "$SRC" && npm ci --no-audit --no-fund --loglevel=error && npm run build >/dev/null )

echo "==> Syncing code"
rsync -a --delete \
  --exclude '.env' --exclude '.env.*' --exclude 'storage/' --exclude 'vendor/' --exclude 'node_modules/' \
  --exclude 'tests/' --exclude 'phpunit.xml' --exclude 'bootstrap/cache/*.php' --exclude '.phpunit.*' \
  "$SRC/" "$DEST/"
# storage skeleton (never overwrite runtime data such as logs or the agent CA)
rsync -a --ignore-existing --exclude '*.log' "$SRC/storage/" "$DEST/storage/"
chown -R "$USER_NAME:$USER_NAME" "$DEST"
find "$DEST/storage" "$DEST/bootstrap/cache" -type d -exec chmod 775 {} +

echo "==> Settings"
# Security settings for the admin dashboard session are enforced; others are only added if missing.
set_env() { if grep -q "^$1=" "$DEST/.env"; then sed -i "s#^$1=.*#$1=$2#" "$DEST/.env"; else echo "$1=$2" >> "$DEST/.env"; fi; }
add_env() { grep -q "^$1=" "$DEST/.env" || echo "$1=$2" >> "$DEST/.env"; }
set_env SESSION_COOKIE ashlab_session
set_env SESSION_SECURE_COOKIE true
set_env SESSION_SAME_SITE strict
set_env SESSION_ENCRYPT true
add_env ASHLAB_PROVISIONER manual

echo "==> Dependencies"
as_user "COMPOSER_HOME=\$HOME/.composer composer install --no-dev --optimize-autoloader --no-interaction --quiet"

echo "==> Chrome extension download"
node "$ROOT/extension/scripts/build.mjs" >/dev/null
EXT_VERSION=$(node -p "require('$ROOT/extension/manifest.json').version")
install -d -o "$USER_NAME" -g "$USER_NAME" -m 750 "$DEST/storage/app/private/extension"
install -o "$USER_NAME" -g "$USER_NAME" -m 640 "$ROOT/extension/dist/ashlab-vpn-$EXT_VERSION.zip" "$DEST/storage/app/private/extension/ashlab-vpn-chrome.zip"
echo "$EXT_VERSION" > "$DEST/storage/app/private/extension/VERSION"; chown "$USER_NAME:$USER_NAME" "$DEST/storage/app/private/extension/VERSION"

echo "==> Database and caches"
as_user "php artisan down --retry=15 >/dev/null 2>&1 || true"
as_user "php artisan migrate --force"
as_user "php artisan db:seed --class=Database\\\\Seeders\\\\RolesSeeder --force"
# First admin: run as  ASHLAB_ADMIN_EMAIL=you@example.com deploy/hestia/deploy.sh  (no-op once it exists)
if [[ -n ${ASHLAB_ADMIN_EMAIL:-} ]]; then
  runuser -u "$USER_NAME" -- env ASHLAB_ADMIN_EMAIL="$ASHLAB_ADMIN_EMAIL" ASHLAB_ADMIN_NAME="${ASHLAB_ADMIN_NAME:-Administrator}" \
    bash -c "cd '$DEST' && php artisan db:seed --class='Database\\Seeders\\AdminUserSeeder' --force"
fi
as_user "php artisan optimize"
as_user "php artisan up"
# Threat Protection lists: download and compile (site is already back up), then the daily schedule keeps them fresh.
as_user "php artisan ashlab:blocklists" || echo "    (blocklist download failed; the 03:30 schedule will retry)"
echo "$COMMIT" > "$DEST/storage/app/DEPLOYED_COMMIT"; chown "$USER_NAME:$USER_NAME" "$DEST/storage/app/DEPLOYED_COMMIT"

# Reminders for optional features that need settings in .env (values are never printed).
grep -q '^PAYSTACK_SECRET_KEY=.\+' "$DEST/.env" || echo "note: PAYSTACK_SECRET_KEY is not set: billing stays off until you add it"
grep -qE '^MAIL_MAILER=(smtp|sendmail|ses|postmark|resend|mailgun)' "$DEST/.env" || echo "note: MAIL_MAILER is not a real mailer: billing, trial and recovery emails will not be delivered"
echo "==> Deployed $COMMIT to https://$DOMAIN"

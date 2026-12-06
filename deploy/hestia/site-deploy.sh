#!/usr/bin/env bash
# Build and release the checked-out code. Runs as the site's web user (never root), from the
# repository root, after the code has been fetched and checked out:
#   - by the Hestia "Sites" panel (Deploy button / quick-deploy webhook), whose deploy script is
#       bash deploy/hestia/site-deploy.sh
#   - by deploy/hestia/deploy.sh (run as root) after it checks out the requested ref.
# Uses $SITE_PHP / $SITE_COMPOSER from the Sites panel when set.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SRC=$ROOT/backend
PHP=${SITE_PHP:-php}
COMPOSER=${SITE_COMPOSER:-composer}
[[ $EUID -ne 0 ]] || { echo "run as the site user, not root" >&2; exit 1; }
cd "$SRC"

# The real .env lives at the repo root (git-ignored) so the Sites panel's .env editor edits it;
# backend/.env is a link to it.
if [[ -f .env && ! -L .env && ! -e ../.env ]]; then mv .env ../.env; fi
[[ -e ../.env ]] || { echo "ERROR: $ROOT/.env is missing (run deploy/hestia/setup.sh once, or create it in the Sites panel)" >&2; exit 1; }
[[ -L .env ]] || { rm -f .env; ln -s ../.env .env; }
chmod 600 ../.env

# Security settings for the admin dashboard session are enforced; others are only added if missing.
set_env() { if grep -q "^$1=" ../.env; then sed -i "s#^$1=.*#$1=$2#" ../.env; else echo "$1=$2" >> ../.env; fi; }
add_env() { grep -q "^$1=" ../.env || echo "$1=$2" >> ../.env; }
set_env SESSION_COOKIE ashlab_session
set_env SESSION_SECURE_COOKIE true
set_env SESSION_SAME_SITE strict
set_env SESSION_ENCRYPT true
add_env ASHLAB_PROVISIONER manual

echo "==> Composer"
$COMPOSER install --no-dev --optimize-autoloader --no-interaction --quiet

echo "==> Dashboard assets"
npm ci --no-audit --no-fund --loglevel=error
npm run build >/dev/null

echo "==> Chrome extension download"
( cd "$ROOT/extension" && node scripts/build.mjs >/dev/null )
EXT_VERSION=$(node -p "require('$ROOT/extension/manifest.json').version")
install -d -m 750 storage/app/private/extension
install -m 640 "$ROOT/extension/dist/ashlab-vpn-$EXT_VERSION.zip" storage/app/private/extension/ashlab-vpn-chrome.zip
echo "$EXT_VERSION" > storage/app/private/extension/VERSION
find storage bootstrap/cache -type d -exec chmod 775 {} +

echo "==> Database and caches"
$PHP artisan down --retry=15 >/dev/null 2>&1 || true
trap '$PHP artisan up >/dev/null 2>&1 || true' EXIT   # never leave the site in maintenance mode
$PHP artisan migrate --force
$PHP artisan db:seed --class='Database\Seeders\RolesSeeder' --force
$PHP artisan optimize:clear >/dev/null
$PHP artisan optimize
$PHP artisan up

# Threat Protection lists (site already back up); the daily schedule keeps them fresh.
$PHP artisan ashlab:blocklists || echo "    (blocklist download failed; the 03:30 schedule will retry)"
git -C "$ROOT" rev-parse --short HEAD > storage/app/DEPLOYED_COMMIT 2>/dev/null || true

grep -q '^PAYSTACK_SECRET_KEY=.\+' ../.env || echo "note: PAYSTACK_SECRET_KEY is not set: billing stays off until you add it"
grep -qE '^MAIL_MAILER=(smtp|sendmail|ses|postmark|resend|mailgun)' ../.env || echo "note: MAIL_MAILER is not a real mailer: billing, trial and recovery emails will not be delivered"
echo "==> Released $(git -C "$ROOT" log -1 --format='%h %s' 2>/dev/null || echo unknown)"

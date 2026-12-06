#!/usr/bin/env bash
# Deploy (or update) the control plane on this HestiaCP server from the GitHub repo. Run as root:
#   deploy/hestia/deploy.sh            # latest commit on main
#   deploy/hestia/deploy.sh v1.2.0     # a branch, tag or commit
#
# Layout: public_html is a git clone of the repo, owned by the web user. Laravel is in
# public_html/backend and the web root is public_html/backend/public. An update is a fetch +
# checkout in place; .env, vendor/, node_modules/ and storage/ are git-ignored and kept.
# Only what is pushed to GitHub is deployed. Local edits on the server are discarded.
#
# The first run on a server that still has the old layout (a copy of backend/ in public_html)
# clones next to it, carries over .env and storage/, swaps the directories, moves the web root,
# the nginx mTLS include and the scheduler cron job, and keeps the old copy as public_html.pre-git-*.
set -euo pipefail
USER_NAME=${ASHLAB_HESTIA_USER:-ashlabtech}
DOMAIN=${ASHLAB_DOMAIN:-vpn.ashlabtech.ng}
REPO=${ASHLAB_REPO:-https://github.com/saidabdul80/vpn.git}
REF=${1:-${ASHLAB_REF:-main}}
H=/usr/local/hestia/bin
WEB=/home/$USER_NAME/web/$DOMAIN
APP=$WEB/public_html          # the git clone (after this script)
CONF=/home/$USER_NAME/conf/web/$DOMAIN
u() { runuser -u "$USER_NAME" -- "$@"; }
in_dir() { local d=$1; shift; runuser -u "$USER_NAME" -- bash -c "cd '$d' && $*"; }

[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 1; }
[[ -d $APP ]] || { echo "web domain not set up; run setup.sh first" >&2; exit 1; }

checkout() { # $1 = clone dir
  u git -C "$1" remote set-url origin "$REPO"
  u git -C "$1" fetch --quiet --prune --tags --force origin
  local target=$REF
  u git -C "$1" rev-parse --verify --quiet "origin/$REF^{commit}" >/dev/null && target="origin/$REF"
  u git -C "$1" -c advice.detachedHead=false checkout --quiet --force --detach "$target"
  u git -C "$1" clean -fdq   # untracked files only; ignored ones (.env, storage, vendor) stay
}

MIGRATE=0
if [[ -d $APP/.git ]]; then
  echo "==> Fetching $REF from $REPO"
  CLONE=$APP
  checkout "$CLONE"
else
  echo "==> First git deploy: cloning $REPO"
  [[ -f $APP/.env ]] || { echo "$APP/.env missing; run setup.sh first" >&2; exit 1; }
  MIGRATE=1
  CLONE=$WEB/public_html.git-new
  rm -rf "$CLONE"
  u git clone --quiet "$REPO" "$CLONE"
  checkout "$CLONE"
  echo "    carrying over .env and storage/ from the old copy"
  install -o "$USER_NAME" -g "$USER_NAME" -m 600 "$APP/.env" "$CLONE/backend/.env"
  rsync -a "$APP/storage/" "$CLONE/backend/storage/"
  rm -f "$CLONE"/backend/storage/framework/{views,cache/data}/* 2>/dev/null || true
  chown -R "$USER_NAME:$USER_NAME" "$CLONE"
fi
SRC=$CLONE/backend
COMMIT=$(u git -C "$CLONE" rev-parse --short HEAD)
echo "    $(u git -C "$CLONE" log -1 --format='%h %s (%cr)')"

echo "==> Dependencies and dashboard assets"
in_dir "$SRC" "COMPOSER_HOME=\$HOME/.composer composer install --no-dev --optimize-autoloader --no-interaction --quiet"
in_dir "$SRC" "npm ci --no-audit --no-fund --loglevel=error && npm run build >/dev/null"

echo "==> Chrome extension download"
in_dir "$CLONE/extension" "node scripts/build.mjs >/dev/null"
EXT_VERSION=$(node -p "require('$CLONE/extension/manifest.json').version")
install -d -o "$USER_NAME" -g "$USER_NAME" -m 750 "$SRC/storage/app/private/extension"
install -o "$USER_NAME" -g "$USER_NAME" -m 640 "$CLONE/extension/dist/ashlab-vpn-$EXT_VERSION.zip" "$SRC/storage/app/private/extension/ashlab-vpn-chrome.zip"
echo "$EXT_VERSION" | u tee "$SRC/storage/app/private/extension/VERSION" >/dev/null
find "$SRC/storage" "$SRC/bootstrap/cache" -type d -exec chmod 775 {} +

if [[ $MIGRATE == 1 ]]; then
  echo "==> Switching the site to the git clone"
  OLD=$WEB/public_html.pre-git-$(date +%Y%m%d%H%M%S)
  in_dir "$APP" "php artisan down --retry=15 >/dev/null 2>&1 || true"
  mv "$APP" "$OLD"
  mv "$CLONE" "$APP"
  CLONE=$APP; SRC=$APP/backend
  # Serve backend/public; PHP may read all of public_html (Laravel lives above public/).
  $H/v-change-web-domain-docroot "$USER_NAME" "$DOMAIN" "$DOMAIN" backend/public yes
  if [[ -f $CONF/nginx.ssl.conf_ashlab_agent ]]; then
    sed -i "s#$APP/storage/#$SRC/storage/#g" "$CONF/nginx.ssl.conf_ashlab_agent"
    if nginx -t 2>/dev/null; then systemctl reload nginx; else nginx -t; exit 1; fi
  fi
  JOB=$($H/v-list-cron-jobs "$USER_NAME" plain | awk -F'\t' '/ashlab-schedule/ {print $1; exit}')
  [[ -n $JOB ]] && $H/v-delete-cron-job "$USER_NAME" "$JOB" no
  $H/v-add-cron-job "$USER_NAME" '*' '*' '*' '*' '*' "cd $SRC && php artisan schedule:run >/dev/null 2>&1 # ashlab-schedule"
  echo "    old copy kept at $OLD (delete it once the site is confirmed working)"
fi

echo "==> Settings"
# Security settings for the admin dashboard session are enforced; others are only added if missing.
ENVF=$SRC/.env
set_env() { if grep -q "^$1=" "$ENVF"; then sed -i "s#^$1=.*#$1=$2#" "$ENVF"; else echo "$1=$2" >> "$ENVF"; fi; }
add_env() { grep -q "^$1=" "$ENVF" || echo "$1=$2" >> "$ENVF"; }
set_env SESSION_COOKIE ashlab_session
set_env SESSION_SECURE_COOKIE true
set_env SESSION_SAME_SITE strict
set_env SESSION_ENCRYPT true
add_env ASHLAB_PROVISIONER manual

echo "==> Database and caches"
in_dir "$SRC" "php artisan down --retry=15 >/dev/null 2>&1 || true"
in_dir "$SRC" "php artisan migrate --force"
in_dir "$SRC" "php artisan db:seed --class=Database\\\\Seeders\\\\RolesSeeder --force"
# First admin: run as  ASHLAB_ADMIN_EMAIL=you@example.com deploy/hestia/deploy.sh  (no-op once it exists)
if [[ -n ${ASHLAB_ADMIN_EMAIL:-} ]]; then
  runuser -u "$USER_NAME" -- env ASHLAB_ADMIN_EMAIL="$ASHLAB_ADMIN_EMAIL" ASHLAB_ADMIN_NAME="${ASHLAB_ADMIN_NAME:-Administrator}" \
    bash -c "cd '$SRC' && php artisan db:seed --class='Database\\Seeders\\AdminUserSeeder' --force"
fi
in_dir "$SRC" "php artisan optimize"
in_dir "$SRC" "php artisan up"
# Threat Protection lists: download and compile (site is already back up); the daily schedule keeps them fresh.
in_dir "$SRC" "php artisan ashlab:blocklists" || echo "    (blocklist download failed; the 03:30 schedule will retry)"

# Reminders for optional features that need settings in .env (values are never printed).
grep -q '^PAYSTACK_SECRET_KEY=.\+' "$ENVF" || echo "note: PAYSTACK_SECRET_KEY is not set: billing stays off until you add it"
grep -qE '^MAIL_MAILER=(smtp|sendmail|ses|postmark|resend|mailgun)' "$ENVF" || echo "note: MAIL_MAILER is not a real mailer: billing, trial and recovery emails will not be delivered"
echo "==> Deployed $COMMIT to https://$DOMAIN"

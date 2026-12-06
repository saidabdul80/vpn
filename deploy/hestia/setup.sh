#!/usr/bin/env bash
# One-time setup of the Ashlab control plane on this HestiaCP server. Run as root. Safe to re-run.
#   deploy/hestia/setup.sh
# Creates the web domain + Let's Encrypt certificate, points the docroot at Laravel's public/,
# writes the production .env (secrets generated here, never printed), creates the agent CA,
# installs the nginx mTLS include, and adds the scheduler cron job.
set -euo pipefail
USER_NAME=${ASHLAB_HESTIA_USER:-ashlabtech}
DOMAIN=${ASHLAB_DOMAIN:-vpn.ashlabtech.ng}
DB_ENV=${ASHLAB_DB_ENV:?path to an env file holding DB_DATABASE, DB_USERNAME, DB_PASSWORD, REDIS_PASSWORD}
H=/usr/local/hestia/bin
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
WEB=/home/$USER_NAME/web/$DOMAIN
DEST=$WEB/public_html
CONF=/home/$USER_NAME/conf/web/$DOMAIN
rnd() { head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c "${1:-40}"; }

echo "==> Web domain"
if ! $H/v-list-web-domain "$USER_NAME" "$DOMAIN" >/dev/null 2>&1; then
  $H/v-add-web-domain "$USER_NAME" "$DOMAIN"
  $H/v-delete-web-domain-alias "$USER_NAME" "$DOMAIN" "www.$DOMAIN" no >/dev/null 2>&1 || true
fi
if [[ ! -f $CONF/ssl/$DOMAIN.pem ]]; then
  $H/v-add-letsencrypt-domain "$USER_NAME" "$DOMAIN" || echo "WARN: Let's Encrypt failed; check DNS for $DOMAIN"
fi

echo "==> Code"
mkdir -p "$DEST"
rm -f "$DEST/index.html" "$DEST/robots.txt"   # Hestia placeholder files
rsync -a --exclude '.env' --exclude '.env.*' --exclude 'vendor/' --exclude 'tests/' --exclude 'storage/logs/*.log' --exclude 'storage/app/private/*' --exclude 'storage/framework/*/*' "$ROOT/backend/" "$DEST/"
chown -R "$USER_NAME:$USER_NAME" "$DEST"
# Serve public/, but let PHP read all of public_html (Laravel lives above public/) — the "yes" argument.
grep -q "CUSTOM_PHPROOT='/home/$USER_NAME/web/$DOMAIN/public_html/'" /usr/local/hestia/data/users/$USER_NAME/web.conf \
  || $H/v-change-web-domain-docroot "$USER_NAME" "$DOMAIN" "$DOMAIN" public yes

echo "==> Environment"
if [[ ! -f $DEST/.env ]]; then
  # shellcheck disable=SC1090
  set -a; . "$DB_ENV"; set +a
  PROXY_SECRET=$(rnd 48)
  PROXY_KEY=$(runuser -u "$USER_NAME" -- bash -c "cd '$DEST' && COMPOSER_HOME=\$HOME/.composer composer install --no-dev --no-interaction --quiet && php artisan ashlab:proxy-key" | sed -n 's/^ASHLAB_PROXY_SIGNING_KEY=//p')
  umask 077
  cat > "$DEST/.env" <<ENV
APP_NAME="Ashlab VPN"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=https://$DOMAIN
LOG_CHANNEL=daily
LOG_LEVEL=warning
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=$DB_DATABASE
DB_USERNAME=$DB_USERNAME
DB_PASSWORD=$DB_PASSWORD
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
SESSION_COOKIE=ashlab_session
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=strict
SESSION_ENCRYPT=true
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=$REDIS_PASSWORD
REDIS_PREFIX=ashlabvpn_
ASHLAB_VPN_DOMAIN=$DOMAIN
ASHLAB_ACCESS_CODE_PEPPER=$(head -c 32 /dev/urandom | base64)
ASHLAB_PROXY_SIGNING_KEY=$PROXY_KEY
ASHLAB_AGENT_PROXY_SECRET=$PROXY_SECRET
ASHLAB_AGENT_TRUSTED_PROXIES=
ASHLAB_PROVISIONER=manual
ENV
  chown "$USER_NAME:$USER_NAME" "$DEST/.env"; chmod 600 "$DEST/.env"
  runuser -u "$USER_NAME" -- bash -c "cd '$DEST' && php artisan key:generate --force --quiet"
fi
PROXY_SECRET=$(sed -n 's/^ASHLAB_AGENT_PROXY_SECRET=//p' "$DEST/.env")

echo "==> Deploy"
"$ROOT/deploy/hestia/deploy.sh"

echo "==> Agent CA"
CA=$DEST/storage/app/private/agent-ca/ca.pem
[[ -f $CA ]] || runuser -u "$USER_NAME" -- bash -c "cd '$DEST' && php artisan ashlab:agent-ca"

echo "==> nginx mTLS include"
UPSTREAM=$(grep -m1 -oE 'proxy_pass https://[0-9.]+:[0-9]+' "$CONF/nginx.ssl.conf" | awk '{print $2}')
[[ -n $UPSTREAM ]] || { echo "could not find Apache upstream in $CONF/nginx.ssl.conf" >&2; exit 1; }
sed -e "s#__CA_CERT__#$CA#" -e "s#__PROXY_SECRET__#$PROXY_SECRET#" -e "s#__UPSTREAM__#$UPSTREAM#" \
  "$ROOT/deploy/hestia/nginx.ssl.conf_ashlab_agent.tpl" > "$CONF/nginx.ssl.conf_ashlab_agent.new"
chmod 600 "$CONF/nginx.ssl.conf_ashlab_agent.new"
mv "$CONF/nginx.ssl.conf_ashlab_agent.new" "$CONF/nginx.ssl.conf_ashlab_agent"
if nginx -t 2>/dev/null; then systemctl reload nginx; else nginx -t; rm -f "$CONF/nginx.ssl.conf_ashlab_agent"; exit 1; fi

echo "==> Scheduler"
if ! $H/v-list-cron-jobs "$USER_NAME" plain | grep -q "ashlab-schedule"; then
  $H/v-add-cron-job "$USER_NAME" '*' '*' '*' '*' '*' "cd $DEST && php artisan schedule:run >/dev/null 2>&1 # ashlab-schedule"
fi
echo "==> Done: https://$DOMAIN"

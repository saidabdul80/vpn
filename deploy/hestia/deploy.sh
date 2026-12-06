#!/usr/bin/env bash
# Deploy (or update) the control plane on this HestiaCP server from the GitHub repo. Run as root:
#   deploy/hestia/deploy.sh            # latest commit on main
#   deploy/hestia/deploy.sh v1.2.0     # a branch, tag or commit
#
# Layout: public_html is a git clone of the repo, owned by the web user. Laravel is in
# public_html/backend and the web root is public_html/backend/public. An update is a fetch +
# checkout in place; .env, vendor/, node_modules/ and storage/ are git-ignored and kept.
# Only what is pushed to GitHub is deployed. Local edits on the server are discarded.
# The build itself is deploy/hestia/site-deploy.sh, run as the web user; the Hestia Sites panel
# runs the same script, so deploying from the panel or from here gives the same result.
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
  # A branch is checked out as that local branch (as the Hestia Sites panel expects);
  # a tag or commit is checked out detached.
  if u git -C "$1" rev-parse --verify --quiet "origin/$REF^{commit}" >/dev/null; then
    u git -C "$1" checkout --quiet --force -B "$REF" "origin/$REF"
  else
    u git -C "$1" -c advice.detachedHead=false checkout --quiet --force --detach "$REF"
  fi
  u git -C "$1" clean -fdq   # untracked files only; ignored ones (.env, storage, vendor) stay
}

MIGRATE=0
if [[ -d $APP/.git ]]; then
  echo "==> Fetching $REF from $REPO"
  CLONE=$APP
  checkout "$CLONE"
else
  echo "==> First git deploy: cloning $REPO"
  [[ -f $APP/.env ]] || { echo "$APP/.env missing; run setup.sh first" >&2; exit 1; }   # old layout keeps it here
  MIGRATE=1
  CLONE=$WEB/public_html.git-new
  rm -rf "$CLONE"
  u git clone --quiet "$REPO" "$CLONE"
  checkout "$CLONE"
  echo "    carrying over .env and storage/ from the old copy"
  install -o "$USER_NAME" -g "$USER_NAME" -m 600 "$APP/.env" "$CLONE/.env"
  rsync -a "$APP/storage/" "$CLONE/backend/storage/"
  rm -f "$CLONE"/backend/storage/framework/{views,cache/data}/* 2>/dev/null || true
  chown -R "$USER_NAME:$USER_NAME" "$CLONE"
fi
SRC=$CLONE/backend
COMMIT=$(u git -C "$CLONE" rev-parse --short HEAD)
echo "    $(u git -C "$CLONE" log -1 --format='%h %s (%cr)')"

if [[ $MIGRATE == 1 ]]; then
  echo "==> Switching the site to the git clone"
  OLD=$WEB/public_html.pre-git-$(date +%Y%m%d%H%M%S)
  in_dir "$APP" "php artisan down --retry=15 >/dev/null 2>&1 || true"
  mv "$APP" "$OLD"
  mv "$CLONE" "$APP"
  CLONE=$APP; SRC=$APP/backend
  # nginx include first: the docroot change restarts nginx, which must find the agent CA.
  if [[ -f $CONF/nginx.ssl.conf_ashlab_agent ]]; then
    sed -i "s#$APP/storage/#$SRC/storage/#g" "$CONF/nginx.ssl.conf_ashlab_agent"
  fi
  # Serve backend/public; PHP may read all of public_html (Laravel lives above public/).
  $H/v-change-web-domain-docroot "$USER_NAME" "$DOMAIN" "$DOMAIN" backend/public yes
  if nginx -t 2>/dev/null; then systemctl reload nginx; else nginx -t; exit 1; fi
  JOB=$($H/v-list-cron-jobs "$USER_NAME" plain | awk -F'\t' '/ashlab-schedule/ {print $1; exit}')
  [[ -n $JOB ]] && $H/v-delete-cron-job "$USER_NAME" "$JOB" no
  $H/v-add-cron-job "$USER_NAME" '*' '*' '*' '*' '*' "cd $SRC && php artisan schedule:run >/dev/null 2>&1 # ashlab-schedule"
  echo "    old copy kept at $OLD (delete it once the site is confirmed working)"
fi

# Build and release as the web user (the same script the Hestia Sites panel runs).
in_dir "$APP" "bash deploy/hestia/site-deploy.sh"

# First admin: run as  ASHLAB_ADMIN_EMAIL=you@example.com deploy/hestia/deploy.sh  (no-op once it exists)
if [[ -n ${ASHLAB_ADMIN_EMAIL:-} ]]; then
  runuser -u "$USER_NAME" -- env ASHLAB_ADMIN_EMAIL="$ASHLAB_ADMIN_EMAIL" ASHLAB_ADMIN_NAME="${ASHLAB_ADMIN_NAME:-Administrator}" \
    bash -c "cd '$SRC' && php artisan db:seed --class='Database\\Seeders\\AdminUserSeeder' --force"
fi
echo "==> Deployed $COMMIT to https://$DOMAIN"

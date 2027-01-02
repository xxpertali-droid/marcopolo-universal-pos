#!/usr/bin/env bash
# MarcoPolo POS — Namecheap Stellar (cPanel) Git deploy/update script.
#
# Run ON THE SERVER over SSH:
#   bash ~/marcopolo/production-prep/deploy-namecheap.sh
#
# Environment overrides (all optional):
#   REPO_DIR=$HOME/marcopolo
#   APP_DOCROOT=$HOME/public_html/pos      # docroot of pos.marcopolomedia.pk
#   BRANCH=main
#   API_URL=https://api.marcopolomedia.pk/api/v1
#   PHP_BIN=/usr/local/bin/php
#
# Safety: never runs migrate:fresh / db:wipe / System Reset; only additive
# `php artisan migrate --force`. Never overwrites backend/.env.
set -euo pipefail

REPO_DIR="${REPO_DIR:-$HOME/marcopolo}"
APP_DOCROOT="${APP_DOCROOT:-$HOME/public_html/pos}"
BRANCH="${BRANCH:-main}"
API_URL="${API_URL:-https://api.marcopolomedia.pk/api/v1}"
PHP_BIN="${PHP_BIN:-$(command -v php || true)}"

if [ -z "$PHP_BIN" ]; then
  echo "ERROR: php not found in PATH. Pass PHP_BIN=/path/to/php (see cPanel MultiPHP)." >&2
  exit 1
fi

if [ ! -d "$REPO_DIR/.git" ]; then
  echo "ERROR: $REPO_DIR is not a git clone. Run the first-time clone in DEPLOYMENT_NAMECHEAP.md first." >&2
  exit 1
fi

cd "$REPO_DIR"
echo "==> [1/6] Pulling origin/$BRANCH"
git fetch origin "$BRANCH"
git checkout "$BRANCH"
git pull --ff-only origin "$BRANCH"
echo "    HEAD: $(git rev-parse --short HEAD)"

cd "$REPO_DIR/backend"
echo "==> [2/6] Composer install (production dependencies)"
if command -v composer >/dev/null 2>&1; then
  composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
elif [ -f "$HOME/bin/composer" ]; then
  "$PHP_BIN" "$HOME/bin/composer" install --no-dev --optimize-autoloader --no-interaction --prefer-dist
else
  echo "ERROR: composer not found. Install it to ~/bin/composer (see DEPLOYMENT_NAMECHEAP.md) or pass it on PATH." >&2
  exit 1
fi

echo "==> [3/6] Writable directories + storage link"
mkdir -p storage/app/public storage/app/private storage/app/backups \
  storage/framework/cache/data storage/framework/sessions storage/framework/views \
  storage/logs bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache
if [ ! -L public/storage ]; then
  "$PHP_BIN" artisan storage:link
fi

echo "==> [4/6] Additive database migration (never fresh/wipe)"
"$PHP_BIN" artisan optimize:clear
"$PHP_BIN" artisan migrate --force

echo "==> [5/6] Build frontend for $API_URL"
cd "$REPO_DIR/pos-dashboard"
cat > .env.production <<EOF
VITE_API_URL=$API_URL
VITE_REALTIME_WS_URL=
VITE_APP_NAME=MarcoPolo POS
EOF
if ! command -v npm >/dev/null 2>&1; then
  echo "ERROR: npm not found. Enable Node.js 22 in cPanel (Setup Node.js App) or add its bin directory to PATH." >&2
  exit 1
fi
npm ci --no-audit --no-fund
npm run build

if [ ! -f dist/.htaccess ]; then
  echo "ERROR: dist/.htaccess missing — SPA deep links would 404." >&2
  exit 1
fi
if grep -rqE '127\.0\.0\.1:8000|localhost:5173' dist/assets/*.js; then
  echo "ERROR: production bundle still references localhost — refusing to publish." >&2
  exit 1
fi

echo "==> [6/6] Publish SPA to $APP_DOCROOT"
mkdir -p "$APP_DOCROOT"
if command -v rsync >/dev/null 2>&1; then
  rsync -a --delete "$REPO_DIR/pos-dashboard/dist/" "$APP_DOCROOT/"
else
  cp -a "$REPO_DIR/pos-dashboard/dist/." "$APP_DOCROOT/"
fi

cd "$REPO_DIR/backend"
echo "==> Caching config/routes/views"
"$PHP_BIN" artisan optimize

echo "==> Done. Health: https://api.marcopolomedia.pk/up"
echo "    App:    https://pos.marcopolomedia.pk"

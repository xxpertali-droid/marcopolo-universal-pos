# MarcoPolo POS — GitHub → Namecheap Stellar Deployment (SSH + `git pull`)

This is the **Git-based production deployment** runbook. No ZIP packages, no manual
uploads, no File Manager copies. The server clones the GitHub repository once and every
later release is a `git pull --ff-only` + the deploy script.

| Item | Value |
|---|---|
| Repository | `https://github.com/xxpertali-droid/marcopolo-universal-pos.git` (public) |
| Deployment branch | `main` |
| Frontend (SPA) | `https://pos.marcopolomedia.pk` |
| Backend (Laravel API) | `https://api.marcopolomedia.pk` |
| API base URL baked into the SPA | `https://api.marcopolomedia.pk/api/v1` |
| Server app directory | `$HOME/marcopolo` (Laravel lives in `$HOME/marcopolo/backend`) |
| Frontend docroot | `$HOME/public_html/pos` (verify in cPanel → Domains) |
| API docroot | `$HOME/marcopolo/backend/public` (set on the `api` subdomain) |
| Runtime | PHP 8.3, MySQL, Composer 2, Node.js 22 (build-time only) |
| Realtime WebSocket | **disabled** on shared hosting (`REALTIME_ENABLED=false`, empty `VITE_REALTIME_WS_URL`) |

> **Safety rules**
> - Never run `migrate:fresh`, `migrate:refresh`, `db:wipe`, or System Reset on production.
> - Never commit or upload `backend/.env`, database dumps, backups, logs or `node_modules`.
> - Never reuse the local development `APP_KEY`; generate a fresh one on the server.
> - Never run `php artisan db:seed` (DatabaseSeeder) or any `Demo*` seeder in production.
> - The local working database `marcopolo_pos_recovered` is **never** touched, dumped into
>   Git, or modified by this process. Production uses a new MySQL database created in cPanel.
> - Run the base seeders **before** `php artisan optimize` (config caching hides `.env`
>   from `env()`, and the production seeders refuse to run without real passwords).

---

## 1. One-time cPanel setup (browser)

Do these once in cPanel, then never again:

1. **PHP 8.3** — MultiPHP Manager: select PHP **8.3** for `pos.marcopolomedia.pk` and
   `api.marcopolomedia.pk`.
2. **PHP extensions** — MultiPHP INI / PHP Extensions: `pdo_mysql`, `mbstring`, `openssl`,
   `tokenizer`, `xml`, `dom`, `ctype`, `fileinfo`, `curl`, `bcmath`, `zip`.
3. **Upload limits** — MultiPHP INI Editor: `upload_max_filesize = 10M`,
   `post_max_size = 12M`.
4. **MySQL** — MySQL Databases: create a database and a user with **ALL PRIVILEGES** on it
   (e.g. database `CPANELUSER_pos`, user `CPANELUSER_posuser`). Note the full names.
5. **Subdomains** — Domains → Subdomains:
   - `api.marcopolomedia.pk` → document root `/home/CPANELUSER/marcopolo/backend/public`
   - `pos.marcopolomedia.pk` → document root `/home/CPANELUSER/public_html/pos`
     (if cPanel forces a different path, use that path as `APP_DOCROOT` below)
6. **SSL** — SSL/TLS Status → Run AutoSSL for both subdomains; enable Force HTTPS Redirect
   once certificates are active.
7. **SSH** — SSH Access → enable, note the **server hostname/IP** and cPanel username.
8. **Node.js 22** — Setup Node.js App (or the plan's Node selector) so the `node`/`npm`
   binaries exist for the frontend build. After enabling, note the `bin` directory (often
   `~/nodevenv/<app>/22/bin`) and add it to `PATH` in the commands below. If your plan has
   no Node.js, run `npm ci && npm run build` on a machine with Node 22 and publish `dist/`
   through a separate Git branch — do **not** upload files manually.

---

## 2. First-time server bootstrap (SSH)

Set these two shell variables once per SSH session (replace the placeholders with the
values from cPanel):

```bash
export CPANELUSER="YOUR_CPANEL_USER"
export SERVER_HOST="YOUR_SERVER_HOST_OR_IP"
```

Connect:

```bash
ssh "$CPANELUSER@$SERVER_HOST"
```

On the server, set the same variables plus the PHP binary and docroot:

```bash
export CPANELUSER="YOUR_CPANEL_USER"
export APP_DOCROOT="$HOME/public_html/pos"   # actual docroot of pos.marcopolomedia.pk
export PHP_BIN="$(command -v php)"
export NODE_BIN_DIR=""                       # e.g. "$HOME/nodevenv/app/22/bin" if needed
[ -n "$NODE_BIN_DIR" ] && export PATH="$NODE_BIN_DIR:$PATH"
php -v && node -v && npm -v
```

### 2.1 Clone the repository (once)

```bash
mkdir -p "$HOME/marcopolo" "$HOME/bin"
cd "$HOME/marcopolo"
git clone --branch main https://github.com/xxpertali-droid/marcopolo-universal-pos.git .
git rev-parse --short HEAD
```

The repository is public, so no SSH deploy key or token is needed for `git pull`.

### 2.2 Composer (only if `composer` is not already installed)

```bash
if ! command -v composer >/dev/null 2>&1; then
  php -r "copy('https://getcomposer.org/installer', '$HOME/bin/composer-setup.php');"
  php "$HOME/bin/composer-setup.php" --install-dir="$HOME/bin" --filename=composer
  rm -f "$HOME/bin/composer-setup.php"
fi
export PATH="$HOME/bin:$PATH"
composer --version
```

### 2.3 Create `backend/.env` on the server (never uploaded)

```bash
cd "$HOME/marcopolo/backend"
cp ../production-prep/env/backend.env.production.example .env
chmod 600 .env
nano .env
```

Fill in at minimum:

- `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` (the cPanel MySQL values)
- `ADMIN_EMAIL`, `ADMIN_PHONE`, `ADMIN_PASSWORD`
- `CASHIER_EMAIL`, `CASHIER_PHONE`, `CASHIER_PASSWORD`

Keep `APP_ENV=production`, `APP_DEBUG=false`, `FORCE_HTTPS=true`,
`FRONTEND_URL=https://pos.marcopolomedia.pk`, `APP_URL=https://api.marcopolomedia.pk`,
`REALTIME_ENABLED=false`, `SESSION_SECURE_COOKIE=true`.

Use a **unique, strong** admin and cashier password (8+ characters). The seeders refuse
to create production accounts with a blank or documented default password.

Generate a fresh application key (never reuse the local one):

```bash
cd "$HOME/marcopolo/backend"
php artisan key:generate --force
php artisan about --only=environment
```

### 2.4 Install dependencies, migrate, seed (order matters)

```bash
cd "$HOME/marcopolo/backend"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

# Additive migrations only — NEVER migrate:fresh / db:wipe.
php artisan migrate --force
php artisan migrate:status

# Idempotent base configuration (run BEFORE `php artisan optimize`).
php artisan db:seed --class=SettingSeeder         --force
php artisan db:seed --class=PaymentMethodSeeder   --force
php artisan db:seed --class=UserSeeder            --force
php artisan db:seed --class=SuperOwnerSeeder      --force
php artisan db:seed --class=BranchSeeder          --force
php artisan db:seed --class=RegisterSeeder        --force
php artisan db:seed --class=ExpenseCategorySeeder --force
php artisan db:seed --class=BusinessUnitSeeder    --force

# Writable runtime directories + public storage symlink.
mkdir -p storage/app/public storage/app/private storage/app/backups \
  storage/framework/cache/data storage/framework/sessions storage/framework/views \
  storage/logs bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache
php artisan storage:link
```

> Do **not** run `DatabaseSeeder`, `DemoDataSeeder`, `BusinessTypeDemoSeeder`,
> `Demo/*`, or System Reset. `SuperOwnerSeeder` promotes the `ADMIN_EMAIL` account created
> by `UserSeeder` to `super_owner`; it is safe and idempotent.

### 2.5 Build and publish the SPA (first time)

```bash
cd "$HOME/marcopolo/pos-dashboard"
cat > .env.production <<'EOF'
VITE_API_URL=https://api.marcopolomedia.pk/api/v1
VITE_REALTIME_WS_URL=
VITE_APP_NAME=MarcoPolo POS
EOF
npm ci --no-audit --no-fund
npm run build

mkdir -p "$APP_DOCROOT"
if command -v rsync >/dev/null 2>&1; then
  rsync -a --delete dist/ "$APP_DOCROOT/"
else
  cp -a dist/. "$APP_DOCROOT/"
fi
ls -la "$APP_DOCROOT"   # .htaccess assets/ index.html icon.svg manifest.webmanifest sw.js
```

### 2.6 Cache and cron

```bash
cd "$HOME/marcopolo/backend"
php artisan optimize
php artisan route:list --path=api/v1 | head
```

Add **one** cron entry (cPanel → Cron Jobs, every minute) using the PHP path printed by
`command -v php` on the server (commonly `/usr/local/bin/php` or
`/opt/cpanel/ea-php83/root/usr/bin/php`):

```cron
* * * * * /usr/local/bin/php /home/CPANELUSER/marcopolo/backend/artisan schedule:run >> /dev/null 2>&1
```

Replace `CPANELUSER` and the PHP path with your actual values. Do not run
`queue:work` or `schedule:work` as a persistent process on shared hosting.

---

## 3. Every later release (one command on the server)

```bash
ssh "$CPANELUSER@$SERVER_HOST"
export APP_DOCROOT="$HOME/public_html/pos"
bash "$HOME/marcopolo/production-prep/deploy-namecheap.sh"
```

The script performs, in order:

1. `git fetch origin main` + `git pull --ff-only origin main`
2. `composer install --no-dev --optimize-autoloader`
3. ensures writable `storage/` + `bootstrap/cache` and the `public/storage` symlink
4. `php artisan optimize:clear` then additive `php artisan migrate --force`
5. builds the SPA with `VITE_API_URL=https://api.marcopolomedia.pk/api/v1`
6. publishes `dist/` to the app docroot, then `php artisan optimize`

Override any default when needed:

```bash
APP_DOCROOT="$HOME/public_html/pos" \
API_URL="https://api.marcopolomedia.pk/api/v1" \
PHP_BIN="/opt/cpanel/ea-php83/root/usr/bin/php" \
bash "$HOME/marcopolo/production-prep/deploy-namecheap.sh"
```

---

## 4. Post-deploy verification

```bash
# API health + public settings (expect 200 JSON)
curl -i https://api.marcopolomedia.pk/up
curl -s -o /dev/null -w "%{http_code}\n" https://api.marcopolomedia.pk/api/v1/settings

# CORS allowlist: the app origin is allowed, localhost is NOT
curl -i -H "Origin: https://pos.marcopolomedia.pk" https://api.marcopolomedia.pk/api/v1/settings | grep -i access-control-allow-origin
curl -i -H "Origin: http://localhost:5173" https://api.marcopolomedia.pk/api/v1/settings | grep -i access-control-allow-origin || echo "localhost blocked (expected)"

# Secrets must never be served
curl -s -o /dev/null -w "%{http_code}\n" https://api.marcopolomedia.pk/.env
curl -s -o /dev/null -w "%{http_code}\n" https://pos.marcopolomedia.pk/.env
```

Checklist:

- [ ] `https://pos.marcopolomedia.pk` loads; refreshing a deep link (e.g. `/admin/settings`) works.
- [ ] DevTools → Network shows API calls to `https://api.marcopolomedia.pk/api/v1` and **no** `127.0.0.1` / `localhost` / `ws://` requests.
- [ ] Log in as the super owner; business type appears; change a setting.
- [ ] Log in as cashier; POS loads products; complete a sale; receipt prints.
- [ ] Upload a product image; it loads from `https://api.marcopolomedia.pk/storage/...`.
- [ ] `php artisan migrate:status` → all migrations `Ran`.
- [ ] Manual backup from the admin UI succeeds (if not, set `MYSQL_BIN_DIR=/usr/bin` in `.env`, then `php artisan optimize:clear && php artisan optimize`).
- [ ] HTTPS padlock on both subdomains; HTTP redirects to HTTPS.

---

## 5. Rollback

- **Code:** `cd ~/marcopolo && git log --oneline -5`, then
  `git checkout <previous-commit-sha>` and run the deploy steps (build + cache).
  To return to the branch tip: `git checkout main && git pull --ff-only`.
- **Migration:** only for the last additive migration: `php artisan migrate:rollback --step=1`,
  then fix and re-run `php artisan migrate --force`. Never roll back blindly.
- **Frontend:** re-run the deploy script on the previous commit; the previous hashed
  assets remain until `rsync --delete` replaces them.
- **Database:** restore from a verified backup (cPanel MySQL or the app's Restore flow).
  Take a cPanel full backup before every release.

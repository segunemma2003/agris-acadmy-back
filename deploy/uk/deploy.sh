#!/usr/bin/env bash
# The UK's own copy of the backend and its own database, on the same server and address
# as the main one: bootstrap/region.php sends each request to the right copy.
# Runs on the server after each main deploy; safe to run again. See README.md.
set -euo pipefail

ADDRESS=https://academy-backends.agrisiti.com
MAIN=/var/www/laravel
APP=/var/www/agrisiti-uk
DB=agrisiti_uk
as_www() { sudo -u www-data env HOME=/tmp "$@"; }
main() { as_www php "$MAIN/artisan" "$@"; }
uk() { as_www php "$APP/artisan" "$@"; }

free_mb=$(df -Pm /var/www | awk 'NR==2 {print $4}')
echo "== Free disk space: ${free_mb} MB"
if [ "$free_mb" -lt 200 ]; then
  echo "::error::Only ${free_mb} MB free on the server. Free some space, then run this again."
  exit 1
fi

echo "== Code"
# Unchanged files are hard links to the main site's, so the copy takes almost no space
sudo mkdir -p "$APP"
sudo rsync -a --delete --link-dest="$MAIN/" \
  --exclude=/.git --exclude=/.github --exclude=/node_modules --exclude=/tests --exclude='/.env*' \
  --exclude=/storage --exclude=/bootstrap/cache --exclude=/public/storage --exclude=/public/uk --exclude=/.ready \
  "$MAIN/" "$APP/"
sudo mkdir -p "$APP"/storage/{app/public,app/private,framework/cache/data,framework/sessions,framework/views,logs,api-docs} "$APP/bootstrap/cache"
[ -L "$APP/public/storage" ] || sudo ln -s "$APP/storage/app/public" "$APP/public/storage"
# Uploads and page assets of the UK copy, at /uk/... on the shared address
[ -L "$MAIN/public/uk" ] || sudo ln -s "$APP/public" "$MAIN/public/uk"

echo "== Settings"
# The main site's settings, with the UK's own on top. The key is made once and kept.
key=$(sudo sed -n 's/^APP_KEY="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "$APP/.env" 2>/dev/null | head -1 || true)
[ -n "$key" ] || key="base64:$(openssl rand -base64 32)"
own=$(cat <<ENV
APP_NAME="Agrisiti Learn"
APP_KEY="$key"
APP_URL="$ADDRESS"
ASSET_URL="$ADDRESS/uk"
APP_REGION="uk"
UK_REGISTRATION_OPEN="${UK_REGISTRATION_OPEN:-false}"
DB_DATABASE="$DB"
DB_URL=""
DATABASE_URL=""
SESSION_COOKIE="agrisiti_learn_session"
BROADCAST_CONNECTION="null"
BROADCAST_DRIVER="null"
MAIL_FROM_NAME="Agrisiti Learn"
LOG_CHANNEL="daily"
LOG_DAILY_DAYS="7"
LOG_LEVEL="warning"
AT_API_KEY=""
AT_USERNAME=""
ENV
)
names=$(cut -d= -f1 <<<"$own" | paste -sd'|' -)
{ echo "$own"; sudo grep -vE "^($names)=" "$MAIN/.env"; } | sudo install -m 640 -o www-data -g www-data /dev/stdin "$APP/.env.new"
sudo mv "$APP/.env.new" "$APP/.env"
sudo chown -R www-data:www-data "$APP/storage" "$APP/bootstrap/cache"

echo "== Database"
main region:database "$DB"
sudo rm -f "$APP"/bootstrap/cache/*.php
# Never touch a database that isn't the UK's own
uk config:show database.connections.mysql.database | grep -w "$DB" >/dev/null
uk migrate --force
uk db:seed --class=CertificateTemplateSeeder --force
main region:database "$DB" --superadmins
uk optimize:clear

echo "== Background jobs and schedule"
sudo tee /etc/supervisor/conf.d/agrisiti-uk.conf >/dev/null <<CONF
[program:agrisiti-uk-worker]
command=php $APP/artisan queue:work --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
user=www-data
redirect_stderr=true
stdout_logfile=$APP/storage/logs/worker.log
stdout_logfile_maxbytes=5MB
stdout_logfile_backups=1
stopwaitsecs=60
CONF
echo "* * * * * www-data cd $APP && php artisan schedule:run >/dev/null 2>&1" | sudo tee /etc/cron.d/agrisiti-uk >/dev/null
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl restart agrisiti-uk-worker

echo "== Checks"
# Left over from when the UK was going to have its own address
sudo rm -f /etc/nginx/sites-enabled/zz-agrisiti-uk /etc/nginx/sites-available/zz-agrisiti-uk
sudo nginx -t
sudo systemctl reload nginx
sudo systemctl reload php8.3-fpm
uk queue:verify --timeout=90

region() { curl -fsS --max-time 20 --retry 4 --retry-delay 3 --retry-all-errors "$@" "$ADDRESS/api/site" | grep -o '"region":"[a-z]*"' | cut -d'"' -f4; }
first=0
[ -f "$APP/.ready" ] || first=1
sudo touch "$APP/.ready" # from here the UK's requests go to its own copy
if [ "$(region -H 'X-Region: uk')" != uk ] || [ "$(region)" != ng ]; then
  [ "$first" = 0 ] || sudo rm -f "$APP/.ready"
  echo "::error::The UK copy isn't answering correctly."
  exit 1
fi
# The main site's jobs now cover the main site only
[ "$first" = 0 ] || sudo supervisorctl restart 'laravel-worker:*'
echo "Live: X-Region: uk uses the UK database, everything else the main one."

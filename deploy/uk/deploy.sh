#!/usr/bin/env bash
# The UK site's own backend and database, on the same server as the main one.
# Runs on the server after each main deploy; safe to run again. See README.md.
set -euo pipefail

DOMAIN="${1:?domain}"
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
  --exclude=/storage --exclude=/bootstrap/cache --exclude=/public/storage \
  "$MAIN/" "$APP/"
sudo mkdir -p "$APP"/storage/{app/public,app/private,framework/cache/data,framework/sessions,framework/views,logs,api-docs} "$APP/bootstrap/cache"
[ -L "$APP/public/storage" ] || sudo ln -s "$APP/storage/app/public" "$APP/public/storage"

echo "== Settings"
# The main site's settings, with the UK's own on top. The key is made once and kept.
key=$(sudo sed -n 's/^APP_KEY="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "$APP/.env" 2>/dev/null | head -1 || true)
[ -n "$key" ] || key="base64:$(openssl rand -base64 32)"
own=$(cat <<ENV
APP_NAME="Agrisiti Learn"
APP_KEY="$key"
APP_URL="https://$DOMAIN"
APP_REGION="uk"
OTHER_ADMIN_URL="https://academy-backends.agrisiti.com/admin"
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

echo "== Web address"
# "zz-" keeps the main site first, so it stays the default for the server
SITE=zz-agrisiti-uk
if [ ! -f "/etc/nginx/sites-available/$SITE" ]; then
  sudo tee "/etc/nginx/sites-available/$SITE" >/dev/null <<CONF
server {
    listen 80;
    server_name $DOMAIN;
    root $APP/public;
    index index.php;
    charset utf-8;
    client_max_body_size 100M;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location ~ \.php\$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_read_timeout 120;
    }
    location ~ /\.(?!well-known).* { deny all; }
}
CONF
  sudo ln -sf "/etc/nginx/sites-available/$SITE" "/etc/nginx/sites-enabled/$SITE"
  if ! sudo nginx -t; then
    sudo rm -f "/etc/nginx/sites-enabled/$SITE" "/etc/nginx/sites-available/$SITE"
    echo "::error::The web server refused the UK site's settings, so they were taken out again."
    exit 1
  fi
fi
sudo systemctl reload nginx
sudo systemctl reload php8.3-fpm

echo "== Checks"
uk queue:verify --timeout=90
if ! sudo test -d "/etc/letsencrypt/live/$DOMAIN"; then
  curl -fsS --max-time 20 -H "Host: $DOMAIN" http://127.0.0.1/api/uk/site | grep '"region":"uk"' >/dev/null
  echo "The UK backend works on the server."
  if ! getent ahostsv4 "$DOMAIN" >/dev/null; then
    echo "::warning::Waiting for DNS: add an A record for $DOMAIN pointing to this server, then run the pipeline again."
    exit 0
  fi
  sudo certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos --redirect -m info@agrisiti.com
fi
curl -fsS --max-time 20 --retry 4 --retry-delay 3 --retry-all-errors "https://$DOMAIN/api/uk/site" | grep '"region":"uk"' >/dev/null
echo "The UK backend is live at https://$DOMAIN"

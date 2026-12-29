#!/usr/bin/env bash
# Runs on the UK server at every deploy, after the new code has been copied over.
# Safe to run again: it installs what's missing and leaves the rest alone.
set -euo pipefail

DOMAIN="$1"
APP=/var/www/agrisiti-uk
artisan() { sudo -u www-data php "$APP/artisan" "$@"; }

echo "== Software"
if [ ! -f /etc/agrisiti-uk-ready ]; then
  sudo cloud-init status --wait >/dev/null || true
  export DEBIAN_FRONTEND=noninteractive
  sudo apt-get update -q
  sudo -E apt-get install -yq nginx supervisor certbot python3-certbot-nginx rsync \
    php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-bcmath php8.3-curl php8.3-zip php8.3-gd php8.3-intl
  printf 'upload_max_filesize=100M\npost_max_size=100M\nmemory_limit=256M\n' | sudo tee /etc/php/8.3/fpm/conf.d/99-agrisiti.ini >/dev/null
  # Encrypted connection to the database
  sudo curl -fsS https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem -o /etc/ssl/certs/rds-global-bundle.pem
  # Some spare memory for a small server
  if [ ! -f /swapfile ]; then
    sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
    echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab >/dev/null
  fi
  sudo touch /etc/agrisiti-uk-ready
fi

echo "== Files"
mkdir -p "$APP"/storage/{app/public,app/private,framework/cache/data,framework/sessions,framework/views,logs,api-docs} "$APP/bootstrap/cache"
mv "$HOME/agrisiti-uk.env" "$APP/.env"
sudo rm -f "$APP"/bootstrap/cache/*.php
sudo chown -R "$USER:www-data" "$APP"
sudo chown -R www-data:www-data "$APP/storage" "$APP/bootstrap/cache"
chmod 640 "$APP/.env"

echo "== Database"
artisan optimize:clear --except=cache
artisan migrate --force
artisan db:seed --class=CertificateTemplateSeeder --force
artisan admin:ensure
[ -e "$APP/public/storage" ] || sudo ln -s "$APP/storage/app/public" "$APP/public/storage"
artisan cache:clear

echo "== Background jobs and schedule"
sudo tee /etc/supervisor/conf.d/agrisiti-uk.conf >/dev/null <<CONF
[program:agrisiti-uk-worker]
process_name=%(program_name)s_%(process_num)02d
command=php $APP/artisan queue:work --sleep=3 --tries=3 --max-time=3600
numprocs=2
autostart=true
autorestart=true
user=www-data
redirect_stderr=true
stdout_logfile=$APP/storage/logs/worker.log
stopwaitsecs=60
CONF
echo "* * * * * www-data cd $APP && php artisan schedule:run >/dev/null 2>&1" | sudo tee /etc/cron.d/agrisiti-uk >/dev/null
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl restart 'agrisiti-uk-worker:*'

echo "== Website"
if [ ! -f /etc/nginx/sites-available/agrisiti-uk ]; then
  sudo tee /etc/nginx/sites-available/agrisiti-uk >/dev/null <<CONF
server {
    listen 80;
    server_name $DOMAIN;
    root $APP/public;
    index index.php;
    charset utf-8;
    client_max_body_size 100M;
    autoindex off;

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
  sudo ln -sf /etc/nginx/sites-available/agrisiti-uk /etc/nginx/sites-enabled/agrisiti-uk
  sudo rm -f /etc/nginx/sites-enabled/default
fi
sudo nginx -t
sudo systemctl reload nginx
sudo systemctl reload php8.3-fpm

if ! sudo test -d "/etc/letsencrypt/live/$DOMAIN"; then
  sudo certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos --redirect -m info@agrisiti.com || {
    echo "::error::No HTTPS certificate yet. Check that the DNS record for $DOMAIN points to this server, then run the pipeline again."
    exit 1
  }
fi

echo "== Checks"
artisan queue:verify --timeout=90
for _ in 1 2 3 4 5; do
  if curl -fsS --max-time 20 "https://$DOMAIN/api/uk/site" | grep -q '"region":"uk"'; then
    echo "The UK backend is live at https://$DOMAIN"
    exit 0
  fi
  sleep 3
done
echo "::error::The UK backend isn't answering correctly at https://$DOMAIN"
exit 1

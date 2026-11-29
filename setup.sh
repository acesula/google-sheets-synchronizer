#!/usr/bin/env bash
#
# One-shot setup of Google Sheets Synchronizer on a fresh Ubuntu 24.04 server.
# Safe to run again: it updates the code and keeps the existing .env / database password.
#
# Usage:  sudo bash setup.sh [path/to/service-account.json]
#
set -euo pipefail

APP_DIR=/var/www/google-sheets-synchronizer
REPO=https://github.com/acesula/google-sheets-synchronizer.git
PHP=8.5
DB_NAME=google_sheets_synchronizer
DB_USER=sheets
KEY_FILE=${1:+$(realpath "$1")}

[[ $EUID -eq 0 ]] || { echo "Run as root: sudo bash setup.sh"; exit 1; }

step() { echo -e "\n\033[1;32m==> $*\033[0m"; }

step "Installing packages (PHP $PHP, MySQL, Nginx, Composer, Node 22)"
apt-get update -q
apt-get install -yq software-properties-common curl git unzip ca-certificates
add-apt-repository -y ppa:ondrej/php
curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
apt-get install -yq nginx mysql-server nodejs \
    php$PHP-fpm php$PHP-cli php$PHP-mysql php$PHP-mbstring php$PHP-xml \
    php$PHP-curl php$PHP-zip php$PHP-bcmath php$PHP-intl

if ! command -v composer >/dev/null; then
    curl -fsSL https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
fi

step "Getting the code into $APP_DIR"
if [[ -d $APP_DIR/.git ]]; then
    git -C "$APP_DIR" pull --ff-only
else
    git clone "$REPO" "$APP_DIR"
fi
cd "$APP_DIR"

step "Configuring .env and the database"
if [[ ! -f .env ]]; then
    cp .env.example .env
    DB_PASS=$(openssl rand -hex 16)
    sed -i \
        -e "s|^APP_ENV=.*|APP_ENV=production|" \
        -e "s|^APP_DEBUG=.*|APP_DEBUG=false|" \
        -e "s|^APP_URL=.*|APP_URL=http://$(hostname -I | awk '{print $1}')|" \
        -e "s|^DB_CONNECTION=.*|DB_CONNECTION=mysql|" \
        -e "s|^# DB_HOST=.*|DB_HOST=127.0.0.1|" \
        -e "s|^# DB_PORT=.*|DB_PORT=3306|" \
        -e "s|^# DB_DATABASE=.*|DB_DATABASE=$DB_NAME|" \
        -e "s|^# DB_USERNAME=.*|DB_USERNAME=$DB_USER|" \
        -e "s|^# DB_PASSWORD=.*|DB_PASSWORD=$DB_PASS|" \
        .env
else
    DB_PASS=$(grep '^DB_PASSWORD=' .env | cut -d= -f2-)
fi

mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL

if [[ -n $KEY_FILE ]]; then
    step "Installing the Google service account key"
    install -D -m 640 "$KEY_FILE" storage/app/google/service-account.json
fi

step "Installing dependencies and building"
export COMPOSER_ALLOW_SUPERUSER=1
composer install --no-dev --optimize-autoloader --no-interaction
grep -q '^APP_KEY=base64' .env || php artisan key:generate --force
npm ci
npm run build

step "Migrating and seeding"
php artisan migrate --seed --force
php artisan optimize

step "Setting permissions"
chown -R www-data:www-data storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache

step "Configuring Nginx"
cat > /etc/nginx/sites-available/google-sheets-synchronizer <<NGINX
server {
    listen 80 default_server;
    server_name _;
    root $APP_DIR/public;
    index index.php;
    client_max_body_size 10M;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php$PHP-fpm.sock;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
NGINX
ln -sf /etc/nginx/sites-available/google-sheets-synchronizer /etc/nginx/sites-enabled/
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx

step "Starting the queue worker (runs the sync jobs)"
cat > /etc/systemd/system/google-sheets-synchronizer-queue.service <<UNIT
[Unit]
Description=Google Sheets Synchronizer queue worker
After=network.target mysql.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=$APP_DIR
ExecStart=/usr/bin/php $APP_DIR/artisan queue:work --tries=1 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable google-sheets-synchronizer-queue
systemctl restart google-sheets-synchronizer-queue

step "Scheduling the daily sync"
echo "* * * * * www-data cd $APP_DIR && php artisan schedule:run >> /dev/null 2>&1" \
    > /etc/cron.d/google-sheets-synchronizer

step "Done"
echo "App:    $(grep '^APP_URL=' .env | cut -d= -f2-)"
echo "Login:  admin@example.com / password  (change it under Settings > Security)"
[[ -f storage/app/google/service-account.json ]] \
    || echo "WARNING: no Google key yet. Copy it to $APP_DIR/storage/app/google/service-account.json"

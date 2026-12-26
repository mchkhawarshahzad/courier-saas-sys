#!/usr/bin/env bash
# Makes a new Ubuntu 24.04 server into a working platform. Run as root:
#
#   curl/scp this file, then:  DOMAIN=example.com EMAIL=ops@example.com REPO=<git address> bash provision.sh
#
# Running it again repairs the setup and keeps the settings and the data.
set -euo pipefail

: "${DOMAIN:?Set DOMAIN, for example example.com}" "${EMAIL:?Set EMAIL, the address of whoever runs the server}" "${REPO:?Set REPO, the git address of the software}"
[[ $EUID -eq 0 ]] || { echo 'Run this as root.' >&2; exit 1; }
[[ $DOMAIN =~ ^([a-z0-9-]+\.)+[a-z0-9-]+$ ]] || { echo 'DOMAIN is not a domain.' >&2; exit 1; }
grep -q 'VERSION_ID="24.04"' /etc/os-release || { echo 'This is written for Ubuntu 24.04.' >&2; exit 1; }
# Ubuntu removes MariaDB when MySQL is installed. Never do that to somebody's websites.
mariadb=$(dpkg-query -W -f='${Status}\n' 'mariadb-server*' 2>/dev/null || true)
if [[ $mariadb == *'ok installed'* ]]; then
    echo 'This computer runs MariaDB, which MySQL would replace. Use a new server, or deployment/laptop/courier.sh to try the platform here.' >&2
    exit 1
fi
ref=${REF:-main}
node=${NODE_VERSION:-22.21.1}
base=/var/www/courier
say() { echo "=== $*"; }
secret() { openssl rand -hex "${1:-24}"; }

say 'Packages'
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq nginx mysql-server redis-server supervisor certbot composer git curl unzip openssl xz-utils sudo cron \
    php8.3-fpm php8.3-cli php8.3-mysql php8.3-redis php8.3-bcmath php8.3-curl php8.3-gd php8.3-intl php8.3-mbstring php8.3-xml php8.3-zip >/dev/null

if ! node --version 2>/dev/null | grep -Eq '^v(2[2-9]|[3-9][0-9])\.'; then
    say "Node $node"
    case $(uname -m) in x86_64) arch=x64 ;; aarch64) arch=arm64 ;; *) echo 'Unknown processor.' >&2; exit 1 ;; esac
    work=$(mktemp -d)
    (cd "$work" && curl -fsSLO "https://nodejs.org/dist/v$node/node-v$node-linux-$arch.tar.xz" && curl -fsSL "https://nodejs.org/dist/v$node/SHASUMS256.txt" | grep "node-v$node-linux-$arch.tar.xz" | sha256sum --check --quiet)
    tar -xJf "$work/node-v$node-linux-$arch.tar.xz" -C /usr/local --strip-components=1 --no-same-owner
    rm -rf "$work"
fi

say 'Folders and code'
install -d -o www-data -g www-data -m 750 "$base" "$base/releases" "$base/shared" /var/www/.npm /var/www/.cache /var/www/.config
# Parents too: "install" gives those it makes on the way to root.
for d in . app framework framework/cache app/private app/public app/backups framework/cache/data framework/sessions framework/views logs; do install -d -o www-data -g www-data -m 750 "$base/shared/storage/$d"; done
install -d /var/www/acme /etc/courier/domains
if [[ ! -d $base/repo ]]; then sudo -u www-data git clone --quiet --bare "$REPO" "$base/repo"; fi
sudo -u www-data git -C "$base/repo" fetch --quiet origin '+refs/heads/*:refs/remotes/origin/*'
commit=$(sudo -u www-data git -C "$base/repo" rev-parse --verify --quiet "origin/$ref^{commit}" || sudo -u www-data git -C "$base/repo" rev-parse --verify "$ref^{commit}")
from() { sudo -u www-data git -C "$base/repo" show "$commit:$1"; }
from deployment/release.sh > "$base/release.sh"
chown root:www-data "$base/release.sh"
chmod 750 "$base/release.sh"

say 'Database'
systemctl enable --now mysql redis-server >/dev/null
if [[ ! -f $base/shared/.env ]]; then
    password=$(secret)
    mysql <<SQL
CREATE DATABASE IF NOT EXISTS courier CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'courier'@'localhost';
CREATE USER IF NOT EXISTS 'courier'@'127.0.0.1';
ALTER USER 'courier'@'localhost' IDENTIFIED BY '$password';
ALTER USER 'courier'@'127.0.0.1' IDENTIFIED BY '$password';
GRANT ALL ON \`courier\`.* TO 'courier'@'localhost', 'courier'@'127.0.0.1';
GRANT ALL ON \`courier\_%\`.* TO 'courier'@'localhost', 'courier'@'127.0.0.1';
SQL
    say 'Settings'
    from .env.example > /root/courier.env
    set_() { sed -i "s|^$1=.*|$1=$2|" /root/courier.env; grep -q "^$1=" /root/courier.env || echo "$1=$2" >> /root/courier.env; }
    set_ APP_ENV production; set_ APP_DEBUG false; set_ APP_URL "https://$DOMAIN"; set_ CENTRAL_DOMAIN "$DOMAIN"
    set_ APP_KEY "base64:$(openssl rand -base64 32)"
    set_ DB_PASSWORD "$password"; set_ LOG_STACK daily; set_ LOG_LEVEL warning; set_ SESSION_SECURE_COOKIE true
    set_ BROADCAST_CONNECTION reverb; set_ REVERB_APP_ID "$(secret 6)"; set_ REVERB_APP_KEY "$(secret 16)"; set_ REVERB_APP_SECRET "$(secret)"
    set_ MAIL_FROM_ADDRESS "$EMAIL"; set_ BACKUP_PASSWORD "$(secret 32)"
    install -o www-data -g www-data -m 640 /root/courier.env "$base/shared/.env"
    rm /root/courier.env
fi

say 'Web server and background work'
from deployment/php-fpm.conf > /etc/php/8.3/fpm/pool.d/courier.conf
install -d /etc/nginx/snippets
from deployment/nginx-app.conf > /etc/nginx/snippets/courier.conf
from deployment/nginx.conf | sed "s/example\.com/$DOMAIN/g" > /etc/nginx/conf.d/courier.conf
rm -f /etc/nginx/sites-enabled/default
from deployment/cron | sed "s/ops@example\.com/$EMAIL/" > /etc/cron.d/courier
chmod 644 /etc/cron.d/courier
from deployment/supervisor.conf > /etc/supervisor/conf.d/courier.conf
if [[ ! -f /etc/letsencrypt/live/$DOMAIN/fullchain.pem ]]; then
    # Browsers warn about this one. It only lets NGINX start until the real one is there.
    install -d -m 700 "/etc/letsencrypt/live/$DOMAIN"
    openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=$DOMAIN" -addext "subjectAltName=DNS:$DOMAIN,DNS:*.$DOMAIN" \
        -keyout "/etc/letsencrypt/live/$DOMAIN/privkey.pem" -out "/etc/letsencrypt/live/$DOMAIN/fullchain.pem" 2>/dev/null
    touch "/etc/letsencrypt/live/$DOMAIN/SELF_SIGNED"
fi
cat > /usr/local/sbin/courier-reload <<'SH'
#!/bin/sh
# What a release may do as root, and nothing else.
systemctl reload php8.3-fpm
SH
chmod 755 /usr/local/sbin/courier-reload
echo 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/courier-reload' > /etc/sudoers.d/courier
chmod 440 /etc/sudoers.d/courier
nginx -t -q
systemctl enable --now nginx php8.3-fpm supervisor cron >/dev/null
systemctl restart php8.3-fpm
systemctl reload nginx
# A reload returns before it is done, and one that comes right after the start can get lost.
listens() { for _ in $(seq 10); do (exec 3<>/dev/tcp/127.0.0.1/443) 2>/dev/null && return; sleep 1; done; return 1; }
listens || { systemctl restart nginx; listens; } || { echo 'NGINX does not listen on port 443.' >&2; journalctl -u nginx --no-pager -n 20 >&2; tail -n 20 /var/log/nginx/error.log >&2; exit 1; }

say "First version ($ref)"
first=$([[ -L $base/current ]] && echo no || echo yes)
sudo -u www-data HOME=/var/www "$base/release.sh" "$ref"
if [[ $first == yes ]]; then (cd "$base/current" && sudo -u www-data php artisan db:seed --force); fi
supervisorctl reread >/dev/null
supervisorctl update >/dev/null

cat <<TEXT

=== The platform runs at https://$DOMAIN

Still to do, in this order:
 1. Your first admin:         cd $base/current && sudo -u www-data php artisan platform:admin
 2. A real certificate:       see docs/DEPLOYMENT.md, step 1
 3. Email, files and copies:  MAIL_*, TENANT_DISK, BACKUP_* in $base/shared/.env, then run release.sh again
 4. What is missing:          cd $base/current && sudo -u www-data php artisan platform:check

Keep APP_KEY and BACKUP_PASSWORD from $base/shared/.env somewhere else too. Copies cannot be read without them.
TEXT

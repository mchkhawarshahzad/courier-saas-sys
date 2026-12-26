#!/usr/bin/env bash
# Gets and renews certificates for the companies' own domains. Run as root every hour (see deployment/cron).
# Needs certbot, and CERT_EMAIL for Let's Encrypt's warnings. Only domains that are proven and point here are asked for.
set -uo pipefail

app=${APP_DIR:-/var/www/courier/current}
target=${CERT_DIR:-/etc/courier/domains}
live=${LETSENCRYPT_DIR:-/etc/letsencrypt/live}
group=${WEB_GROUP:-www-data}
webroot=${ACME_DIR:-/var/www/acme}
failed=0
: "${CERT_EMAIL:?Set CERT_EMAIL to the address that Let\'s Encrypt may write to}"

hosts=$(cd "$app" && runuser -u "$group" -- php artisan domains:check --list) || { echo 'The list of domains could not be read.' >&2; exit 1; }
mkdir -p "$webroot" "$target"

for host in $hosts; do
    [[ $host =~ ^([a-z0-9-]+\.)+[a-z0-9-]+$ ]] || continue

    # Does nothing until the certificate is close to its end.
    if ! certbot certonly --webroot -w "$webroot" -d "$host" --cert-name "$host" --keep-until-expiring --non-interactive --agree-tos -m "$CERT_EMAIL" --quiet; then
        echo "No certificate for $host. It is tried again next time." >&2
        failed=1
        continue
    fi

    # nginx reads these as its worker user, which may not open certbot's own folder.
    install -d -m 750 -g "$group" "$target/$host"
    for file in privkey fullchain; do
        cmp -s "$live/$host/$file.pem" "$target/$host/$file.pem" || install -m 640 -g "$group" "$live/$host/$file.pem" "$target/$host/$file.pem"
    done
done

exit $failed

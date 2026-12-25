# Deployment

The files in [`deployment/`](../deployment) are for Ubuntu with NGINX, PHP-FPM 8.3 and Supervisor. Replace `example.com` and `/var/www/courier` in them.

## 1. DNS and certificate

Point `example.com` and `*.example.com` at the server. `*` covers `admin.example.com` and every company. The certificate must be a wildcard, which Let's Encrypt issues only through DNS validation:

```bash
sudo certbot certonly --dns-<your-provider> -d example.com -d '*.example.com'
```

### Companies' own domains

A company adds its domain under Website, Domains, and sets two DNS records that the screen shows: a TXT record that proves it is theirs, and one that points here. Set `SERVER_IPS` in `.env` to the public addresses of your servers or load balancer, separated by commas, so the platform can tell whether a domain points here.

`deployment/certificates.sh` then gets a certificate from Let's Encrypt. Cron runs it every hour (step 3); put your address in `/etc/cron.d/courier` first. It asks only for domains that are proven and point here, and renews them in time. `php artisan domains:check` looks at all DNS records again; the scheduler does so every night.

With several web servers, share `/etc/courier/domains` and `/var/www/acme` between them.

## 2. Settings

Copy `.env.example` to `.env`, run `php artisan key:generate`, and change:

| Setting | Value |
|---|---|
| `APP_ENV`, `APP_DEBUG` | `production`, `false` |
| `APP_URL`, `CENTRAL_DOMAIN` | `https://example.com`, `example.com` |
| `TRUSTED_PROXIES` | Addresses of a load balancer in front of NGINX. Empty if there is none |
| `SERVER_IPS` | Public addresses that companies' own domains must point to |
| `DB_*`, `REDIS_*` | Your servers, with strong passwords |
| `SESSION_SECURE_COOKIE` | `true` |
| `SESSION_DOMAIN` | Leave as it is. A shared cookie would weaken isolation |
| `TENANT_DISK`, `AWS_*` | `s3` and the bucket's details. Keep the bucket private |
| `BROADCAST_CONNECTION`, `REVERB_APP_*` | `reverb`, and an id, key and secret of your own: long random text. Leave the other `REVERB_*` and `LIVE_*` settings as they are on one server |
| `MAIL_*` | Your SMTP provider, and a sender address on your domain |
| `LOG_STACK`, `LOG_LEVEL` | `daily`, `warning` |

Keep a copy of `APP_KEY` somewhere safe. Without it, encrypted data cannot be read.

## 3. First release

```bash
sudo cp deployment/php-fpm.conf /etc/php/8.3/fpm/pool.d/courier.conf
```
```bash
sudo cp deployment/nginx-app.conf /etc/nginx/snippets/courier.conf
```
```bash
sudo cp deployment/nginx.conf /etc/nginx/conf.d/courier.conf
```
```bash
sudo cp deployment/supervisor.conf /etc/supervisor/conf.d/courier.conf
```
```bash
sudo mkdir -p /var/www/acme /etc/courier/domains
```
```bash
sudo cp deployment/cron /etc/cron.d/courier
```
```bash
sudo chown -R www-data:www-data storage bootstrap/cache
```
```bash
./deployment/release.sh
```
```bash
php artisan db:seed --force
```
```bash
php artisan platform:admin
```
```bash
sudo nginx -t && sudo systemctl reload nginx && sudo supervisorctl update
```

Never run `DemoSeeder` in production. It refuses to.

## 4. Later releases

Pull the new code, then run `./deployment/release.sh`. It shows a maintenance page while it migrates. Take a database backup first.

When coming from Phase 3: copy `supervisor.conf` and `nginx-app.conf` again, add the `REVERB_*` and `LIVE_*` settings from `.env.example`, and run `sudo supervisorctl update` and `sudo systemctl reload nginx`.

When coming from Phase 4, the migration turns the rates of every company into version 1 of its price list. Then `release.sh` runs `finance:install`, which opens the accounts and records the charges of merchants' shipments that are still under way. It can run again without harm. Two things are for each company's finance team:

- The balance of each bank account and till is entered once under Accounts, New entry, against "Opening equity".
- Cash collected before the release, and older debts of merchants, are not in the ledger. Settle them the way you did until then.

The scheduler makes weekly and monthly invoices (`finance:invoice`, every hour, once per period in each company's time zone).

## 5. Watching it

- `https://example.com/up` answers if PHP runs. Use it for a load balancer.
- `https://example.com/health` checks the database, cache, storage, scheduler and workers. It answers 503 with the failing part named. Point your monitor here.
- Failed jobs: `php artisan queue:failed`, then `php artisan queue:retry all`.
- Two kinds of worker run: `courier-worker` for everything short and for imports, `courier-reports` for exports. Large imports delay other jobs of the first kind only if all its processes are busy; raise `numprocs` then.
- `courier-live` (Reverb) tells open pages when something changes. NGINX passes `/live/` on to it. If it stops, work goes on and pages ask every 20 seconds.
- Exports are deleted after 7 days by the scheduler.
- Logs: `storage/logs`.

## 6. Backups

Back up MySQL and the file bucket every day, keep copies outside the server, and practise a restore.

```bash
mysqldump --single-transaction --routines --triggers courier | gzip > courier-$(date +%F).sql.gz
```

Turn on binary logs to restore to a point in time, and versioning on the bucket.

## 7. Growing

With several web servers, run `courier-live` on one, reachable from the others only, and point `REVERB_HOST` and the `/live/` block of NGINX at it. Web servers and workers keep no state once sessions are in Redis and files in S3, so add more of either. Run the scheduler on every server or one; tasks take a lock in Redis so each runs once. Moving a large company to its own database is described in [ARCHITECTURE.md](ARCHITECTURE.md).

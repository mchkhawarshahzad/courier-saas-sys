# Deployment

## A new server in one command

On a new Ubuntu 24.04 server, copy [`deployment/provision.sh`](../deployment/provision.sh) to it and run it as root:

```bash
DOMAIN=example.com EMAIL=ops@example.com REPO=https://github.com/you/courier.git bash provision.sh
```

It installs NGINX, PHP, MySQL, Redis, Supervisor and Node, makes the database and the settings with strong passwords of their own, and puts the first version into service. For a private repository, give `www-data` a read-only deploy key first and use its `git@` address. `REF` names another branch than `main`. Running it again repairs the setup and keeps settings and data.

What it leaves to you: the first admin, a real certificate (section 1), and accounts for email, files and backups (section 2). `php artisan platform:check` lists what is still missing.

The tests on GitHub run it on an empty machine with every change, together with releases that fail on purpose ([`deployment/test.sh`](../deployment/test.sh)).

Everything lives in `/var/www/courier`:

| Path | |
|---|---|
| `current` | The version in service: a link into `releases` |
| `releases/` | The last five versions |
| `shared/.env`, `shared/storage` | Settings and files, the same for every version |
| `repo` | The code as it is on GitHub |
| `release.sh` | Puts another version into service |

Commands of this page that begin with `php artisan` run in `/var/www/courier/current`, as `www-data`.

To set a server up by hand, or on another system, follow the sections below with the files in [`deployment/`](../deployment). `provision.sh` shows each step.

## 1. DNS and certificate

Point `example.com` and `*.example.com` at the server. `*` covers `admin.example.com` and every company. The certificate must be a wildcard, which Let's Encrypt issues only through DNS validation:

```bash
sudo certbot certonly --dns-<your-provider> -d example.com -d '*.example.com'
```

`provision.sh` puts a certificate of its own there, which browsers warn about. Remove that folder first, `/etc/letsencrypt/live/example.com`, and reload NGINX afterwards.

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
| `RIDER_APP_MIN_VERSION` | Oldest version of the rider app that may work. Raise it only after the new version is in both stores |
| `FCM_CREDENTIALS` | Path to the service account file of your Firebase project, outside of the web folder and readable by PHP only. Empty: no push messages |
| `WEBPUSH_PUBLIC_KEY`, `WEBPUSH_PRIVATE_KEY` | Both from `php artisan webpush:keys`, once. New keys end every push subscription of a browser. Empty: no push messages in browsers |
| `OUTBOUND_ALLOW_PRIVATE` | Leave it out. It lets webhooks and shop addresses reach your own network and is meant for development only |
| `SHOPIFY_API_VERSION`, `WHATSAPP_API_VERSION` | Leave them out unless Shopify or Meta retires the version in `config/services.php` |
| `BACKUP_DISK`, `BACKUP_AWS_*` | `backups-s3` and a bucket of its own, best at another provider, with a key that is used for nothing else |
| `BACKUP_PASSWORD` | Long random text that encrypts the copies of the database |
| `BACKUP_FILES` | `false` only if the bucket of files keeps versions and copies by itself |
| `MONITOR_SLOW_QUERY` | Queries of a page that take longer are listed, in milliseconds. Without it, 500 |
| `LOG_STACK`, `LOG_LEVEL` | `daily`, `warning` |

Keep `APP_KEY` and `BACKUP_PASSWORD` in a second safe place. Without the first, encrypted data cannot be read; without the second, no backup can.

After a change of `.env`, run `release.sh` again, or `php artisan optimize` and `php artisan queue:restart`.

## 3. The first admin

```bash
cd /var/www/courier/current && sudo -u www-data php artisan platform:admin
```

Sign in at `https://admin.example.com`, set up two-factor sign-in under Profile, then require it for all admins under Settings, Security and privacy. An admin who lost phone and codes is helped with `php artisan two-factor:reset <email>`.

Never run `DemoSeeder` in production. It refuses to.

## 4. Later releases

```bash
sudo -u www-data /var/www/courier/release.sh main
```

It builds the new version beside the running one. If the database changes, it first makes a backup and shows a maintenance page during the change only. Then it switches with one rename and asks `/health` through NGINX whether the site can work. If not, the version before is back within seconds, and the command ends with an error.

To go back later by hand:

```bash
sudo -u www-data /var/www/courier/release.sh --back
```

**The database does not go back.** A version must therefore work with the tables of the next one: add columns and tables in one release, and remove what is no longer used in a later one. If a change of the database itself fails in the middle, the site opens again with the version before; look at the error, and restore the copy made just before if the tables are not usable (section 6).

When coming from Phase 3: copy `supervisor.conf` and `nginx-app.conf` again, add the `REVERB_*` and `LIVE_*` settings from `.env.example`, and run `sudo supervisorctl update` and `sudo systemctl reload nginx`.

When coming from Phase 4, the migration turns the rates of every company into version 1 of its price list. Then `release.sh` runs `finance:install`, which opens the accounts and records the charges of merchants' shipments that are still under way. It can run again without harm. Two things are for each company's finance team:

- The balance of each bank account and till is entered once under Accounts, New entry, against "Opening equity".
- Cash collected before the release, and older debts of merchants, are not in the ledger. Settle them the way you did until then.

When coming from Phase 5, nothing has to be done by hand: the release adds empty tables. The rider app works as soon as it is installed on a phone; riders can go on using `/rider` in the browser. Copy `RIDER_APP_MIN_VERSION` and `FCM_CREDENTIALS` from `.env.example`.

When coming from Phase 7: parcels to another country need a customs declaration before they leave their first branch, including those already booked. Each shipment page says what is missing. The plan must include "International shipping" for new bookings to other countries.

Also when coming from Phase 7: messages of the contact form become tickets with a number that begins with `WEB-`, and nothing is lost. Set working hours and closed days under Tickets, Rules. Promises under Promises, Rules count for parcels booked after they are saved.

When coming from Phase 8: the folders are new. Run `provision.sh` on a new server and restore a backup there, or move `.env` and `storage` to `shared` and copy the files for NGINX, Supervisor and cron again. Then look at the settings under Settings, Security and privacy, and at the prices of plans: from now on invoices are made and closed companies are deleted by themselves.

The scheduler makes weekly and monthly invoices (`finance:invoice`, every hour, once per period in each company's time zone).

## 5. Watching it

- `https://example.com/up` answers if PHP runs. Use it for a load balancer.
- `https://example.com/health` checks the database, cache, storage, scheduler and workers. It answers 503 with the failing part named. Point your monitor here.
- **System** in the admin panel shows the same, and also faults of the software, slow pages, slow queries, failed jobs and backups. Failed jobs can be tried again or dropped there. Faults are grouped, and what people typed, values of queries and keys are left out.
- Admins get an email about a new fault, many failed jobs, and a backup that failed, is late, or did not pass its trial. `system:watch` sends it, every five minutes at most, and not again for the same thing within some hours. If the whole server is down it cannot write: that is what the monitor on `/health` is for.
- Three kinds of worker run: `courier-worker` for everything short and for imports, `courier-integrations` for shops and webhooks, `courier-reports` for exports. Large imports delay other jobs of the first kind only if all its processes are busy; raise `numprocs` then.
- `courier-live` (Reverb) tells open pages when something changes. NGINX passes `/live/` on to it. If it stops, work goes on and pages ask every 20 seconds.
- `rider-app:prune` deletes files of the rider app that no action used after 14 days, every night.
- `messages:sweep` runs every minute and finds messages, webhooks and calls to shops whose job got lost. `shops:poll` asks the shops for new orders every five minutes. Both need the scheduler.
- `data:prune` deletes what is older than each company wants to keep: logs, messages, positions, proofs, tickets, names and addresses on shipments. The limits are under Settings, Security and privacy for the platform, and under Privacy for each company.
BILL
- A provider or shop that is down is not a fault of the server: it shows in the log of the company or merchant, not in `failed_jobs`.
- Every five minutes: `tickets:watch` warns of late tickets, `routes:watch` counts arrival times again and warns of late stops, `sla:watch` writes down missed promises.
- Distances along roads need an [OSRM](https://project-osrm.org) server with an https address on the internet. Each company enters its own under Dispatch, Delivery rules. It gets positions only.
- Exports are deleted after 7 days by the scheduler.
- Logs: `storage/logs`.

## 6. Backups

Every night at 02:10 UTC, `backup:run` copies the database, encrypted, and every new file. The disk is `BACKUP_DISK`. The page System shows the result.

| Kept | |
|---|---|
| Database | All copies of the last 14 days, then one a week for 8 weeks. Change it with `BACKUP_KEEP_DAYS` and `BACKUP_KEEP_WEEKS` |
| Files | One copy each. A deleted file stays in the backup until no copy of the database knows it: 70 days |

A person whose data was erased is therefore still in the copies for up to 70 days. After restoring an old copy, erase that person again.

Every Sunday, `backup:check` restores the newest copy into a database of its own, `<name>_check`. It compares the checksum and totals, checks the books of every company, looks for every file, and drops that database again. A copy was worth something only if this passed.

### Restore

A list of copies, then one of them into a new database:

```bash
php artisan backup:restore
```
```bash
php artisan backup:restore latest --into=courier_restored
```

It refuses a damaged copy before it changes anything, and never writes into a database that holds something. It ends with what it checked. Then:

1. Close the site: `php artisan down`.
2. Put `DB_DATABASE=courier_restored` into `/var/www/courier/shared/.env`.
3. `php artisan optimize && php artisan queue:restart`, and `sudo systemctl reload php8.3-fpm`.
4. Bring back lost files: `php artisan backup:restore --files`.
5. Open it: `php artisan up`.

**After the loss of the whole server**: run `provision.sh` on a new one, put the old `APP_KEY`, `BACKUP_PASSWORD` and `BACKUP_*` into `shared/.env`, run `php artisan optimize`, and restore as above. Nothing else of the old server is needed. The new release must not be older than the copy.

A nightly copy can lose up to a day. For less, keep MySQL's binary logs outside the server as well, or use a managed MySQL with recovery to a point in time.

## 7. Growing

With several web servers, run `courier-live` on one, reachable from the others only, and point `REVERB_HOST` and the `/live/` block of NGINX at it. Web servers and workers keep no state once sessions are in Redis and files in S3, so add more of either. Run the scheduler on every server or one; tasks take a lock in Redis so each runs once. Moving a large company to its own database is described in [ARCHITECTURE.md](ARCHITECTURE.md).

## 8. Messages, shops and carriers

Each company enters its own accounts under Notifications and Carriers, and each merchant its shops in the portal. Nothing of that belongs in `.env`. What they need:

| Service | Needed |
|---|---|
| SMS | A Twilio account with a number or a messaging service |
| WhatsApp | A WhatsApp Business account at Meta, a permanent token, and a template approved by Meta for each text. The page of a text shows what to submit |
| Shopify | An app in Shopify's Dev Dashboard, in the organization of the store, with access to customer data approved |
| Magento / Adobe Commerce | An integration in the shop's admin |
| WooCommerce, OpenCart | A key made in the shop; our extension, downloaded from the portal |
| DHL Express | Account number, and user name and password of the MyDHL API from developer.dhl.com |
| FedEx | Account number, and API key and secret key of a project on developer.fedex.com with Ship, Rate, Track and Pickup |
| UPS | Account number, and client ID and secret of an app on developer.ups.com with Rating, Shipping, Tracking and Pickup |
| Aramex | Account number, PIN, entity and country, and the user name and password of aramex.com with access to the web services |

Begin each carrier with its test system. The server must reach `express.api.dhl.com`, `apis.fedex.com`, `apis-sandbox.fedex.com`, `onlinetools.ups.com`, `wwwcie.ups.com`, `ws.aramex.net` and `ws.dev.aramex.net`.

The addresses at which Twilio, Meta and the shops report must be reachable from the internet, with a valid certificate.

## 9. The rider app

One app serves all companies. You need a developer account at Google and at Apple, in the name of your business.

1. Build and sign it as described in the [README of the app](../mobile/rider_app/README.md). Keep the Android keystore and its password as safe as `APP_KEY`: without them no update can be published.
2. For push messages, create a Firebase project, give its values to both builds, and set `FCM_CREDENTIALS` on the server.
3. In both stores, declare that the app uses the location while a rider is on shift, also in the background, and the camera for labels and photos. State that name, email address, location and photos are processed for the courier company, and link your privacy page.
4. Give the reviewers of the stores the address and a rider account of a demo company.
5. Before the first release, work one day with real phones: scan labels in poor light, take photos, ride with the screen off, switch to flight mode and back, and receive a push message.

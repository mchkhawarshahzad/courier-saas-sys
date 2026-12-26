# Installation

## On your own computer, with one command

For trying the platform out. It needs [Docker](https://docs.docker.com/engine/install/ubuntu/) with Compose and about 6 GB of disk. Everything runs in boxes of its own, so a control panel, websites and a MariaDB on the same computer are not touched, and only this computer can open the site.

With the [NimVor](https://github.com/NimVor/nimvor) panel, install Docker under Containers, Runtime. Otherwise: `sudo apt install docker.io docker-compose-v2`.

```bash
git clone https://github.com/mchkhawarshahzad/courier-saas-sys.git
```
```bash
cd courier-saas-sys && bash deployment/laptop/courier.sh start
```

The first start builds everything and loads ten fictional companies. At the end it prints the addresses; the password of all [demo accounts](#demo-accounts) is `demo-password-1`. If port 8000 is taken, it says how to choose another one. `courier.sh` knows more, for example `stop`, `update`, `mail` and `logs`; `help` lists it. Commands of this project that begin with `php artisan` become `bash deployment/laptop/courier.sh artisan …`.

Do not run `deployment/provision.sh` on such a computer. It is for a new server and installs MySQL, NGINX and more on the system itself.

The rest of this page sets the platform up by hand, for changing its code.

## Requirements

- PHP 8.3 or newer with `bcmath`, `curl`, `gd`, `intl`, `mbstring`, `pdo_mysql`, `redis`, `xml`, `zip`
- Composer 2
- Node.js 22 and npm
- MySQL 8.0 or newer (not MariaDB or SQLite: isolation depends on MySQL's foreign keys and locks)
- Redis 6 or newer
- Only to work on the rider app: Flutter 3.50, with Android Studio, or Xcode on a Mac. See its [README](../mobile/rider_app/README.md)

## Set up

Create the database and a user (in `mysql` as an administrator):

```sql
CREATE DATABASE courier CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'courier'@'localhost' IDENTIFIED BY 'courier';
GRANT ALL PRIVILEGES ON courier.* TO 'courier'@'localhost';
```

Then, in the project folder:

```bash
composer install
```
```bash
cp .env.example .env
```
```bash
php artisan key:generate
```
```bash
npm ci
```
```bash
npm run build
```
```bash
php artisan migrate --seed
```

`--seed` adds the permissions and five editable starter plans. Create the first platform admin (it asks for a password):

```bash
php artisan platform:admin
```

Or load ten fictional companies to look around with. This refuses to run in production:

```bash
php artisan db:seed --class=DemoSeeder
```

Start the site, and two workers in other terminals. The first sends email and runs imports, the second builds report exports:

```bash
php artisan serve
```
```bash
php artisan queue:work --queue=critical,default,notifications,imports
```
```bash
php artisan queue:work redis-long --queue=integrations,reports --timeout=600 --memory=512
```

Pages for dispatch, runs, the map and the hub ask for news every 20 seconds. To see news at once, set `BROADCAST_CONNECTION=reverb`, any text for `REVERB_APP_ID`, `REVERB_APP_KEY` and `REVERB_APP_SECRET`, an empty `LIVE_PATH` and `LIVE_PORT=8080` in `.env`, and start:

```bash
php artisan reverb:start
```

## Addresses

Browsers resolve every `*.localhost` name to your own machine, so no hosts file is needed.

| What | Address |
|---|---|
| Product site and sign-up | http://courier.localhost:8000 |
| Platform admin | http://admin.courier.localhost:8000 |
| A company's staff panel | http://karakoram.courier.localhost:8000/app |
| Its public website | http://karakoram.courier.localhost:8000 (Urdu: `/ur`) |
| Its merchant portal | http://karakoram.courier.localhost:8000/merchant |
| Its customer accounts | http://karakoram.courier.localhost:8000/account |
| Its riders, best on a phone | http://karakoram.courier.localhost:8000/rider |
| A website in Arabic | http://delta-parcel.courier.localhost:8000/ar |

## Demo accounts

Password for all: `demo-password-1`

| Account | Panel | Role |
|---|---|---|
| admin@example.com, support@example.com | Platform admin | Super admin |
| bilal@karakoram.example | karakoram | Owner |
| sara@karakoram.example | karakoram | Administrator |
| omar@karakoram.example | karakoram | Operations manager |
| lin@karakoram.example | karakoram | Finance manager: approves what the owner prepares |
| rosa@karakoram.example | karakoram | Dispatch officer |
| adeel@karakoram.example, rehan@karakoram.example | karakoram, `/rider` | Rider in Lahore |
| waqas@, junaid@, shahid@, farhan@karakoram.example | karakoram, `/rider` | Rider in another branch |
| nadia@juniper.example | karakoram, `/merchant` | Merchant administrator |
| leo@juniper.example | karakoram, `/merchant` | Merchant employee |
| iris@marigold.example | karakoram, `/merchant` | Merchant waiting for approval |
| omid@example.com | karakoram, `/account` | Customer |

Email is written to `storage/logs/mail.log`. Look there for invitation and password links.

To try the rider app, run it in an emulator (`flutter run` in `mobile/rider_app`) and give it the address of a company. A debug build accepts `http://karakoram.courier.localhost:8000`; for an Android emulator, run `adb reverse tcp:8000 tcp:8000` first.

## Tests

PHP tests need a database of their own, and permission to create one per parallel process:

```sql
CREATE DATABASE courier_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE courier_e2e CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON `courier\_%`.* TO 'courier'@'localhost';
```
```bash
php artisan test --parallel
```

The tests of backups call `mysqldump` and `mysql`, from the package `mysql-client`.

Browser tests start their own servers on ports 8100 and 8180 and rebuild `courier_e2e` on every run. They read printed barcodes with `zbarimg`, from the package `zbar-tools`:

```bash
npx playwright install chromium
```
```bash
npm run e2e
```

The rider app has tests of its own, and one that lets its code work a day without a connection against this server. That one needs `flutter` in the `PATH`:

```bash
cd mobile/rider_app && flutter test
```
```bash
composer test:mobile
```

`mobile/rider_app/tool/on_android.sh` runs the app on a connected emulator, with the real keystore, database, location and camera. The CI does all of this for every push.

Load test, on a database that nobody needs. Filling it with 10 million shipments takes about an hour and 25 GB; the scripts say how to call them:

```bash
DB_DATABASE=courier_load php tests/Load/fill.php 10000000
```
```bash
DB_DATABASE=courier_load php tests/Load/numbers.php 5000 > numbers.txt
```
```bash
node tests/Load/track.mjs numbers.txt http://127.0.0.1:8300
```

Style and static analysis:

```bash
vendor/bin/pint --test
```
```bash
vendor/bin/phpstan analyse --memory-limit=1G
```

## Problems

| Sign | Cause |
|---|---|
| 404 on every page | The host is not `CENTRAL_DOMAIN`, `admin.` in front of it, or a company's address |
| Signed out after each click | `SESSION_DOMAIN` is set. Leave it empty |
| No email arrives | No worker is running, or it does not listen to the `notifications` queue |
| An import stays on "Reading the file" or "Checking rows" | The first worker is not running, or it does not listen to `imports` |
| A report export never becomes ready | The `redis-long` worker is not running |
| The live map or a run changes only after 20 seconds | Reverb is not running, or `LIVE_PATH` and `LIVE_PORT` do not lead to it. Nothing is lost |
| `/health` says scheduler or queue failed | Run `php artisan schedule:work` and a worker; they report within a minute or two |

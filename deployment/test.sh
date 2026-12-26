#!/usr/bin/env bash
# Tries the server setup for real, on a machine that can be thrown away: a new Ubuntu 24.04. Run as root from the
# project. It is a job of the tests on GitHub.
set -euo pipefail
export DOMAIN=courier.test EMAIL=ops@courier.test REPO=/srv/courier.git REF=trial
app=/var/www/courier
site() { curl --silent --insecure --max-time 20 --resolve "$1:443:127.0.0.1" "https://$1$2" "${@:3}"; }
as() { sudo -u www-data HOME=/var/www "$@"; }
ok() { echo "PASS  $1"; }
no() { echo "FAIL  $1" >&2; exit 1; }

rm -rf /srv/work "$REPO"
git clone --quiet --no-local "$PWD" /srv/work
cd /srv/work
git config user.email trial@courier.test && git config user.name Trial
git checkout --quiet -B trial
git clone --quiet --bare /srv/work "$REPO"
chown -R www-data:www-data "$REPO"
send() { git add -A && git commit --quiet -m "$1" && git push --quiet --force "$REPO" HEAD:trial && chown -R www-data:www-data "$REPO"; }
git config --global --add safe.directory "$REPO"
sudo -u www-data git config --global --add safe.directory "$REPO" 2>/dev/null || true

bash deployment/provision.sh
[[ $(site courier.test /up -o /dev/null -w '%{http_code}') == 200 ]] || no 'the site answers'
[[ $(site courier.test / -o /dev/null -w '%{http_code}') == 200 ]] || no 'the product site opens'
[[ $(site admin.courier.test /login -o /dev/null -w '%{http_code}') == 200 ]] || no 'the admin panel opens'
[[ $(site courier.test /.env -o /dev/null -w '%{http_code}') == 404 ]] || no 'settings are not served'
ok 'one command makes a working server'

for _ in $(seq 1 45); do health=$(site courier.test /health); [[ $health == *'"status":"ok"'* ]] && break; [[ $health == *'"scheduler":"ok","queue":"ok"'* ]] && break; sleep 4; done
[[ $health == *'"scheduler":"ok","queue":"ok"'* ]] || { echo "$health"; no 'scheduler and workers run'; }
ok 'the scheduler and the workers run'

first=$(readlink $app/current)
env_before=$(sha256sum $app/shared/.env)
bash deployment/provision.sh >/dev/null
[[ $(sha256sum $app/shared/.env) == "$env_before" ]] || no 'a second run keeps the settings'
ok 'running it again keeps the settings'
first=$(readlink $app/current)

# The commands work, the pages do not: only the check after the switch can find this.
cp public/index.php /tmp/index.php
sed -i '1a http_response_code(500); exit;' public/index.php
send 'Broken pages'
if as env COURIER_TRIES=4 $app/release.sh trial; then no 'a broken version is refused'; fi
[[ $(readlink $app/current) == "$first" ]] || no 'the version before is back'
[[ $(site courier.test /up -o /dev/null -w '%{http_code}') == 200 ]] || no 'the site works again'
ok 'a version that does not work goes back by itself'

cp /tmp/index.php public/index.php
echo '<?php throw new RuntimeException("no");' > database/migrations/2099_01_01_000000_broken.php
send 'Broken change of the database'
if as $app/release.sh trial; then no 'a broken migration stops the release'; fi
[[ $(readlink $app/current) == "$first" && $(site courier.test /up -o /dev/null -w '%{http_code}') == 200 ]] || no 'the site is open after a broken migration'
[[ -n $(ls $app/shared/storage/app/backups/database) ]] || no 'the database was copied first'
ok 'a change of the database that fails leaves the site open, with a copy made before'

cat > database/migrations/2099_01_01_000000_broken.php <<'PHP'
<?php
return new class extends Illuminate\Database\Migrations\Migration
{
    public function up(): void
    {
        Illuminate\Support\Facades\Schema::create('trial', fn ($t) => $t->id());
    }
};
PHP
send 'A good version'
as $app/release.sh trial
[[ $(readlink $app/current) != "$first" && $(cat $app/current/REVISION) == "$(git rev-parse HEAD)" ]] || no 'the new version is in service'
[[ $(site courier.test /up -o /dev/null -w '%{http_code}') == 200 ]] || no 'the new version answers'
ok 'a good version goes into service'

as $app/release.sh --back
[[ $(readlink $app/current) == "$first" ]] || no 'one step back'
ok 'one command goes back'

(cd $app/current && as php artisan backup:run && as php artisan backup:check) || no 'a backup is made and restored'
ok 'a backup is made and restored on the server'
(cd $app/current && as php artisan platform:check) || true

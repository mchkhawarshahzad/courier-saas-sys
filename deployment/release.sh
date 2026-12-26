#!/usr/bin/env bash
# Puts a version of the software into service, and takes it back by itself if it does not work.
#
#   sudo -u www-data /var/www/courier/release.sh main        a branch, tag or commit
#   sudo -u www-data /var/www/courier/release.sh --back      the version before this one
#
# Everything slow happens beside the running version. Visitors see a maintenance page only
# while the database changes. A database change is not taken back: see docs/DEPLOYMENT.md.
set -euo pipefail

base=${COURIER_DIR:-/var/www/courier}
php=${COURIER_PHP:-php}
reload=${COURIER_RELOAD:-sudo /usr/local/sbin/courier-reload}
keep=5
cd "$base"
exec 9>"$base/release.lock"
flock -n 9 || { echo 'Another release is running.' >&2; exit 1; }
umask 027
say() { echo "== $*"; }

# One rename, so there is no moment without a version.
switch() { ln -sfn "releases/$1" current.new && mv -T current.new current; }
restart() { (cd current && $php artisan queue:restart && $php artisan reverb:restart) >/dev/null || true; $reload; }

# Asks the site itself, through NGINX and PHP-FPM, whether it can work.
works() {
    local url host answer=
    read -r url host < <($php -r '$c = require "current/bootstrap/cache/config.php"; echo $c["app"]["url"], " ", $c["platform"]["central_domain"], "\n";')
    for _ in $(seq 1 "${COURIER_TRIES:-15}"); do
        answer=$(curl --silent --insecure --max-time 10 --resolve "$host:443:127.0.0.1" --resolve "$host:80:127.0.0.1" "${COURIER_HEALTH:-${url%%://*}://$host/health}" || echo "no answer, curl says $?")
        if $php -r '$c = json_decode($argv[1], true)["checks"] ?? []; exit(array_diff(["database", "cache", "storage"], array_keys(array_filter($c, fn ($s) => $s === "ok"))) === [] ? 0 : 1);' "$answer"; then return 0; fi
        sleep 2
    done
    echo "The site answered: ${answer:0:300}" >&2
    return 1
}

previous=$(readlink current 2>/dev/null | xargs -r basename || true)

if [[ ${1:-} == --back ]]; then
    target=$(ls -1 releases | sort | awk -v now="$previous" '$0 < now' | tail -n1)
    [[ -n $target ]] || { echo 'There is no earlier version here.' >&2; exit 1; }
    switch "$target"; restart; works
    say "Back on $target"
    exit 0
fi

ref=${1:?Name a branch, tag or commit}
git -C repo fetch --quiet --prune --tags origin '+refs/heads/*:refs/remotes/origin/*'
commit=$(git -C repo rev-parse --verify --quiet "origin/$ref^{commit}" || git -C repo rev-parse --verify "$ref^{commit}")
name=$(date -u +%Y%m%d-%H%M%S)-${commit:0:8}
new=$base/releases/$name
state=building
# Whatever ends this script before its last line, a stopped terminal included.
trap fail EXIT

fail() {
    trap - EXIT
    set +e
    cd "$base"
    echo "== The release failed while $state." >&2
    if [[ $state == checking || $state == switching ]]; then
        if [[ -n $previous ]]; then switch "$previous"; restart; echo "== Back on $previous." >&2; fi
    fi
    if [[ $state != building && -n $previous ]]; then (cd "releases/$previous" && $php artisan up >/dev/null); fi
    if [[ $state == migrating || $state == preparing ]]; then echo '== The database may be changed in part. The copy that was made just before is on the backup disk.' >&2; fi
    # So that "--back" never chooses it.
    [[ $(readlink current) == "releases/$name" ]] || rm -rf "$new"
    exit 1
}

say "Building $ref ($commit)"
mkdir -p "$new"
git -C repo archive "$commit" | tar -x -C "$new"
rm -rf "$new/storage"
ln -s ../../shared/storage "$new/storage"
ln -s ../../shared/.env "$new/.env"
echo "$commit" > "$new/REVISION"
cd "$new"
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --quiet
npm ci --silent --no-audit --no-fund
npm run build --silent
rm -rf node_modules
$php artisan storage:link --force --quiet || true
$php artisan optimize --quiet

# Anything but a clear "nothing to do" counts as a change.
pending=$($php artisan migrate:status --pending --no-ansi 2>&1 || true)

if [[ -z $previous || $pending != *'No pending migrations'* ]]; then
    if [[ -n $previous ]]; then
        say 'Copying the database first'
        state=copying
        (cd "$base/current" && $php artisan backup:run)
        (cd "$base/current" && $php artisan down --retry=30)
    fi
    say 'Changing the database'
    state=migrating
    $php artisan migrate --force
fi

state=preparing
$php artisan permissions:sync
$php artisan operations:install
$php artisan website:install
$php artisan finance:install

state=switching
cd "$base"
switch "$name"
restart
(cd current && $php artisan up >/dev/null)
state=checking
works
trap - EXIT
say "In service: $name"

ls -1 releases | sort | head -n -$keep | while read -r old; do
    [[ $old == "$previous" || $old == "$name" ]] || rm -rf "releases/$old"
done

#!/usr/bin/env bash
# The platform on your own computer, for trying it out. It needs Docker with Compose, and nothing else.
#
#   bash deployment/laptop/courier.sh start      build and start; the first time it also loads the demo companies
#   bash deployment/laptop/courier.sh help       everything else it can do
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"

say() { echo "== $*"; }
die() { echo "$*" >&2; exit 1; }
command -v docker >/dev/null || die 'Docker is not installed. In NimVor: Containers, Runtime, install Docker. Or: sudo apt install docker.io docker-compose-v2'

docker=(docker)
if ! docker info >/dev/null 2>&1; then
    docker=(sudo docker)
    "${docker[@]}" info >/dev/null 2>&1 || die 'Docker does not answer. Start it with: sudo systemctl start docker'
fi
"${docker[@]}" compose version >/dev/null 2>&1 || die 'Docker Compose is missing. Install it with: sudo apt install docker-compose-v2'

if [[ ! -f .env ]]; then
    (umask 077; printf 'APP_KEY=base64:%s\nCOURIER_PORT=%s\n' "$(head -c 32 /dev/urandom | base64)" "${COURIER_PORT:-8000}" > .env)
fi
port=$(sed -n 's/^COURIER_PORT=//p' .env)
compose() { "${docker[@]}" compose "$@"; }
artisan() { compose run --rm --no-deps -T worker php artisan "$@"; }
running() { [[ -n $(compose ps -q --status running web 2>/dev/null) ]]; }

addresses() {
    cat <<T

The site is ready. The password of all demo accounts is demo-password-1

  Platform admin   http://admin.courier.localhost:$port          admin@example.com
  A company        http://karakoram.courier.localhost:$port/app  bilal@karakoram.example
  Its website      http://karakoram.courier.localhost:$port
  Your own site    http://courier.localhost:$port
T
}

start() {
    if ! running && (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null; then
        die "Another program uses port $port. Write another number after COURIER_PORT= in $PWD/.env and start again."
    fi
    say 'Building (the first time takes a while)'
    compose build web
    say 'Starting the database'
    compose up -d --wait mysql redis
    say 'Preparing the tables'
    # The mark is written last and lives next to the data, so loading that was interrupted begins again.
    # "yes" and "no" are answered by the container: if it cannot run at all, nothing is emptied.
    loaded=$(compose run --rm --no-deps -T worker sh -c 'if [ -f storage/app/private/demo-loaded ]; then echo yes; else echo no; fi')
    if [[ $loaded == yes ]]; then
        artisan migrate --force
        artisan permissions:sync
    elif [[ $loaded == no ]]; then
        say 'Loading the demo companies (a few minutes)'
        compose run --rm --no-deps -T -e QUEUE_CONNECTION=sync -e CACHE_STORE=array -e MAIL_MAILER=array worker \
            sh -c 'php artisan migrate:fresh --force -q && php artisan db:seed --class=DemoSeeder --force && touch storage/app/private/demo-loaded'
    else
        die 'The programs do not start. Nothing was changed.'
    fi
    say 'Starting the site'
    compose up -d --remove-orphans
    for _ in $(seq 30); do
        if curl -fs -o /dev/null -H "Host: courier.localhost:$port" "http://127.0.0.1:$port/"; then addresses; return; fi
        sleep 1
    done
    die "The site does not answer. Look at: bash $0 logs"
}

case ${1:-help} in
    start) start ;;
    stop) compose --profile stripe stop ;;
    status) compose ps; if running; then addresses; fi ;;
    logs) compose logs --tail=100 "${@:2}" ;;
    mail) compose exec -T web sh -c 'tail -n 80 /app/storage/logs/mail.log' ;;
    artisan) artisan "${@:2}" ;;
    update) git pull --ff-only; start ;;
    stripe-login) compose run --rm stripe login ;;
    stripe) compose run --rm stripe listen --events payment_intent.succeeded,payment_intent.payment_failed,refund.created,refund.updated,refund.failed --forward-to "http://courier.localhost:$port/hooks/stripe" ;;
    delete)
        read -r -p 'This deletes the demo companies and all you entered on this computer. Type "delete" to go on: ' answer
        [[ $answer == delete ]] || die 'Nothing was deleted.'
        compose --profile stripe down --volumes ;;
    *) cat <<T
start          build and start; loads the demo companies the first time
stop           stop everything, and keep the data
status         what runs, and the addresses
update         get the newest version and start it
mail           the last emails, which are not really sent
logs [name]    messages of the programs
artisan ...    a command of the platform, for example: artisan billing:run
stripe-login   connect Stripe's own program with your account
stripe         bring Stripe's messages here, until you press Ctrl+C
delete         remove everything, the data too (asks first)
T
    ;;
esac

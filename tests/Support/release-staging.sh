#!/usr/bin/env bash
set -euo pipefail

phase='fixture isolation'
cleanup() {
    local status=$?
    if [[ -n ${proxy_id:-} ]]; then docker stop -t 2 "$proxy_id" >/dev/null || true; fi
    if [[ -n ${legacy_pid:-} ]]; then kill "$legacy_pid" 2>/dev/null || true; fi
    if [[ -n ${billing_pid:-} ]]; then kill "$billing_pid" 2>/dev/null || true; fi
    if (( status != 0 )); then
        printf '::error title=Staging rehearsal::%s failed (exit %s)\n' "$phase" "$status"
    fi
}
trap cleanup EXIT

passed() {
    printf '::notice title=Staging rehearsal::%s\n' "$1"
}

[[ ${GITHUB_ACTIONS:-} == true && ${APP_ENV:-} == testing ]]
[[ ${DB_CONNECTION:-} == mysql && ${DB_HOST:-} == 127.0.0.1 && ${DB_PORT:-} == 13306 ]]
[[ ${DB_DATABASE:-} == polylife_staging && -z ${DB_URL:-} ]]
[[ ${REDIS_HOST:-} == 127.0.0.1 && ${REDIS_PORT:-} == 16379 ]]
[[ ${STAGING_MYSQL_CONTAINER:-} =~ ^[a-f0-9]{64}$ ]]

export MIDTRANS_SERVER_KEY=release-api-key-fixture
export MIDTRANS_SIGNATURE_SECRET_KEY=release-webhook-key-fixture

candidate="$PWD"
phase='Compose image separation'
compose_fixture="$(mktemp -d "${RUNNER_TEMP:?}/polylife-compose.XXXXXX")"
cp docker/production/compose.yml "$compose_fixture/compose.yml"
touch "$compose_fixture/.env"
POLYLIFE_IMAGE=polylife-web:fixture POLYLIFE_SERVICES_IMAGE=polylife-services:fixture \
    DB_PASSWORD=fixture-only DB_ROOT_PASSWORD=fixture-only APP_KEY=fixture-only REDIS_PASSWORD=fixture-only \
    docker compose -f "$compose_fixture/compose.yml" config --format json |
    python3 -c '
import json, sys
services = json.load(sys.stdin)["services"]
assert services["app"]["image"] == "polylife-web:fixture"
for name in ("billing-webhook", "queue", "scheduler", "ai-worker", "ai-worker-heavy"):
    assert services[name]["image"] == "polylife-services:fixture"
'
passed 'Docker Compose keeps the web image separate from the billing and worker image'

phase='baseline checkout and dependencies'
baseline_sha="$(git rev-parse refs/remotes/origin/main)"
git merge-base --is-ancestor "$baseline_sha" HEAD
echo "Baseline $baseline_sha; candidate $(git rev-parse HEAD)"
baseline="$(mktemp -d "${RUNNER_TEMP:?}/polylife-baseline.XXXXXX")"
git archive "$baseline_sha" | tar -x -C "$baseline"

cp .env.example .env
php artisan key:generate --no-interaction
cp .env "$baseline/.env"
if cmp -s composer.lock "$baseline/composer.lock"; then
    cp -a vendor "$baseline/"
else
    (cd "$baseline"; composer install --no-progress --prefer-dist)
fi

fixture() {
    local app_dir="$1"
    shift
    (cd "$app_dir"; php "$candidate/tests/Support/release-staging.php" "$@")
}

worker() {
    # A preceding chat can enqueue a memory refresh ahead of the target run.
    local status
    for _ in {1..4}; do
        (cd "$1"; php artisan ai:work --ai-only --once --sleep=0 --no-interaction)
        status="$(fixture "$1" run-status "$2")"
        if [[ "$status" == completed ]]; then return 0; fi
    done
    echo "Run $2 did not complete after four worker invocations ($status)" >&2
    return 1
}

mysql_fixture() {
    docker exec -i "$STAGING_MYSQL_CONTAINER" mysql -uroot "$@"
}

wait_for_http() {
    local url="$1"
    shift
    for _ in {1..20}; do
        if curl --silent --fail --max-time 2 "$@" "$url" >/dev/null; then return; fi
        sleep 1
    done
    return 1
}

phase='baseline schema migration and old worker smoke test'
server_version="$(mysql_fixture -N -e 'SELECT @@version_with_update')"
[[ "$server_version" == 8.4.13.1 ]]
passed "MySQL server $server_version"
(cd "$baseline"; php artisan migrate --force --no-interaction)
fixture "$baseline" seed-user
old_run="$(fixture "$baseline" enqueue)"
worker "$baseline" "$old_run"
fixture "$baseline" completed "$old_run"
queued_before_upgrade="$(fixture "$baseline" enqueue)"

phase='candidate schema upgrade'
php artisan migrate --force --no-interaction
php artisan migrate --force --no-interaction
fixture "$candidate" completed "$old_run"
passed 'Upgraded the previous schema, repeated the migration, and preserved its existing conversation'

phase='new worker processing the old queue'
worker "$candidate" "$queued_before_upgrade"
fixture "$candidate" completed "$queued_before_upgrade"
passed 'New worker completed a job queued by the old app exactly once'

phase='payment fixture settlement'
fixture "$candidate" seed-billing
fixture "$candidate" settle

phase='new worker billing'
new_run="$(fixture "$candidate" enqueue)"
usage_before="$(fixture "$candidate" daily-usage)"
worker "$candidate" "$new_run"
fixture "$candidate" completed "$new_run"
usage_after="$(fixture "$candidate" daily-usage)"
[[ "$usage_after" -gt "$usage_before" ]]
passed 'New worker completed a billable job and recorded token usage'

phase='snapshot of the migrated billing database'
billing_before="$(fixture "$candidate" billing-digest)"
dump="$RUNNER_TEMP/polylife-billing-fixture.sql"
docker exec "$STAGING_MYSQL_CONTAINER" mysqldump -uroot --single-transaction \
    --no-tablespaces --set-gtid-purged=OFF --skip-add-drop-table polylife_staging > "$dump"

phase='application rollback with expanded schema'
contracts_before="$(fixture "$candidate" subscription-digest)"
rollback_run="$(fixture "$baseline" enqueue)"
worker "$candidate" "$rollback_run"
fixture "$baseline" completed "$rollback_run"
phase='rollback subscription and reset balance consistency'
[[ "$(fixture "$candidate" subscription-digest)" == "$contracts_before" ]]
phase='rollback usage accounting'
[[ "$(fixture "$candidate" daily-usage)" -gt "$usage_after" ]]
passed 'Pinned worker recorded usage after web rollback and preserved payments, subscriptions and reset balances'

phase='webhook delivery during web rollback'
serve() {
    cd "$1/public"
    exec php -S "127.0.0.1:$2" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
}
# Main now handles webhooks too. Give it a different signing key to detect misrouting.
MIDTRANS_SIGNATURE_SECRET_KEY=baseline-webhook-fixture serve "$baseline" 8086 > "$RUNNER_TEMP/polylife-baseline-web.log" 2>&1 &
legacy_pid=$!
serve "$candidate" 8087 > "$RUNNER_TEMP/polylife-billing-web.log" 2>&1 &
billing_pid=$!
wait_for_http http://127.0.0.1:8086/up
wait_for_http http://127.0.0.1:8087/up

# Keep the production proxy routes intact; bind the fixture to an unused loopback port.
proxy_config="$RUNNER_TEMP/polylife-edge.conf"
sed -e 's/listen 80 default_server;/listen 127.0.0.1:18086 default_server;/' \
    -e 's/listen 80;/listen 127.0.0.1:18086;/' \
    -e '/listen \[::\]:80/d' \
    docker/production/nginx.conf > "$proxy_config"
proxy_id="$(docker run -d --rm --network host -v "$proxy_config:/etc/nginx/conf.d/default.conf:ro" nginx:alpine)"
wait_for_http http://127.0.0.1:18086/up -H 'Host: polylife.site'

old_response="$(fixture "$candidate" refund-notification |
    curl --silent --show-error --output /dev/null --write-out '%{http_code}' \
        --max-time 8 -H 'Content-Type: application/json' -H 'Accept: application/json' \
        --data-binary @- http://127.0.0.1:8086/api/webhooks/midtrans)"
[[ "$old_response" == 403 ]]
for _ in 1 2; do
    fixture "$candidate" refund-notification |
        curl --silent --show-error --fail --max-time 15 -H 'Host: polylife.site' -H 'Content-Type: application/json' \
            -H 'Accept: application/json' --data-binary @- http://127.0.0.1:18086/api/webhooks/midtrans
    fixture "$candidate" refunded
done
passed 'Production proxy delivered and replayed a signed refund rejected by the old web app'

kill "$billing_pid"
wait "$billing_pid" || true
billing_pid=''
retry_response="$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 15 \
    -X POST -H 'Host: polylife.site' http://127.0.0.1:18086/api/webhooks/midtrans)"
[[ "$retry_response" == 503 ]]
passed 'Proxy returned a retryable 503 while the billing service was down'

phase='billing restore and settlement replay'
mysql_fixture -e 'CREATE DATABASE polylife_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mysql_fixture polylife_restore < "$dump"
restored="$(DB_DATABASE=polylife_restore fixture "$candidate" billing-digest)"
[[ "$restored" == "$billing_before" ]]
DB_DATABASE=polylife_restore fixture "$candidate" settle
[[ "$(DB_DATABASE=polylife_restore fixture "$candidate" billing-digest)" == "$billing_before" ]]
passed 'Restored payments, subscriptions, usage, bank balance and tickets; settlement replay was idempotent'

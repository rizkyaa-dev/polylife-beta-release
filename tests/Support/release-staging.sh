#!/usr/bin/env bash
set -euo pipefail

[[ ${GITHUB_ACTIONS:-} == true && ${APP_ENV:-} == testing ]]
[[ ${DB_CONNECTION:-} == mysql && ${DB_HOST:-} == 127.0.0.1 && ${DB_PORT:-} == 13306 ]]
[[ ${DB_DATABASE:-} == polylife_staging && -z ${DB_URL:-} ]]
[[ ${REDIS_HOST:-} == 127.0.0.1 && ${REDIS_PORT:-} == 16379 ]]
[[ ${STAGING_MYSQL_CONTAINER:-} =~ ^[a-f0-9]{64}$ ]]

candidate="$PWD"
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
    (cd "$1"; php artisan ai:work --ai-only --once --sleep=0 --no-interaction)
}

mysql_fixture() {
    docker exec -i "$STAGING_MYSQL_CONTAINER" mysql -uroot "$@"
}

mysql_fixture -N -e 'SELECT VERSION()'
(cd "$baseline"; php artisan migrate --force --no-interaction)
fixture "$baseline" seed-user
old_run="$(fixture "$baseline" enqueue)"
worker "$baseline"
fixture "$baseline" completed "$old_run"
queued_before_upgrade="$(fixture "$baseline" enqueue)"

php artisan migrate --force --no-interaction
php artisan migrate --force --no-interaction
fixture "$candidate" completed "$old_run"
echo 'PASS: upgraded the previous schema and preserved its existing conversation'

worker "$candidate"
fixture "$candidate" completed "$queued_before_upgrade"
echo 'PASS: new worker completed a job queued by the old app exactly once'

fixture "$candidate" seed-billing
fixture "$candidate" settle

new_run="$(fixture "$candidate" enqueue)"
usage_before="$(fixture "$candidate" daily-usage)"
worker "$candidate"
fixture "$candidate" completed "$new_run"
usage_after="$(fixture "$candidate" daily-usage)"
[[ "$usage_after" -gt "$usage_before" ]]
echo 'PASS: new worker completed a billable job and recorded its token usage'

mixed_run="$(fixture "$candidate" enqueue)"
usage_before="$(fixture "$candidate" daily-usage)"
mixed_ok=false
if worker "$baseline" && fixture "$candidate" completed "$mixed_run"; then
    usage_after="$(fixture "$candidate" daily-usage)"
    if [[ "$usage_after" -gt "$usage_before" ]]; then
        mixed_ok=true
    fi
fi
echo "New app job processed and billed by old worker: $mixed_ok"

billing_before="$(fixture "$candidate" billing-digest)"
dump="$RUNNER_TEMP/polylife-billing-fixture.sql"
docker exec "$STAGING_MYSQL_CONTAINER" mysqldump -uroot --single-transaction \
    --no-tablespaces --set-gtid-purged=OFF --skip-add-drop-table polylife_staging > "$dump"

rollback_run="$(fixture "$baseline" enqueue)"
worker "$baseline"
fixture "$baseline" completed "$rollback_run"
[[ "$(fixture "$candidate" billing-digest)" == "$billing_before" ]]
echo 'PASS: previous code can run on the migrated schema without changing billing rows'
echo "Midtrans webhook available during app rollback: $(fixture "$baseline" webhook-available)"

mysql_fixture -e 'CREATE DATABASE polylife_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mysql_fixture polylife_restore < "$dump"
restored="$(DB_DATABASE=polylife_restore fixture "$candidate" billing-digest)"
[[ "$restored" == "$billing_before" ]]
DB_DATABASE=polylife_restore fixture "$candidate" settle
[[ "$(DB_DATABASE=polylife_restore fixture "$candidate" billing-digest)" == "$billing_before" ]]
echo 'PASS: restored payments, subscriptions, usage, bank balance and tickets; settlement replay was idempotent'

if [[ "$mixed_ok" != true ]]; then
    echo 'FAIL: the current deploy order can leave billable jobs with the previous worker' >&2
    exit 1
fi

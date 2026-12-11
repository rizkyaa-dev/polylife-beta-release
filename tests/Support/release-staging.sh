#!/usr/bin/env bash
set -euo pipefail

phase='fixture isolation'
trap 'status=$?; if (( status != 0 )); then printf "::error title=Staging rehearsal::%s failed (exit %s)\n" "$phase" "$status"; fi' EXIT

passed() {
    printf '::notice title=Staging rehearsal::%s\n' "$1"
}

[[ ${GITHUB_ACTIONS:-} == true && ${APP_ENV:-} == testing ]]
[[ ${DB_CONNECTION:-} == mysql && ${DB_HOST:-} == 127.0.0.1 && ${DB_PORT:-} == 13306 ]]
[[ ${DB_DATABASE:-} == polylife_staging && -z ${DB_URL:-} ]]
[[ ${REDIS_HOST:-} == 127.0.0.1 && ${REDIS_PORT:-} == 16379 ]]
[[ ${STAGING_MYSQL_CONTAINER:-} =~ ^[a-f0-9]{64}$ ]]

candidate="$PWD"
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
    (cd "$1"; php artisan ai:work --ai-only --once --sleep=0 --no-interaction)
}

mysql_fixture() {
    docker exec -i "$STAGING_MYSQL_CONTAINER" mysql -uroot "$@"
}

phase='baseline schema migration and old worker smoke test'
server_version="$(mysql_fixture -N -e 'SELECT VERSION()')"
passed "MySQL server $server_version"
(cd "$baseline"; php artisan migrate --force --no-interaction)
fixture "$baseline" seed-user
old_run="$(fixture "$baseline" enqueue)"
worker "$baseline"
fixture "$baseline" completed "$old_run"
queued_before_upgrade="$(fixture "$baseline" enqueue)"

phase='candidate schema upgrade'
php artisan migrate --force --no-interaction
php artisan migrate --force --no-interaction
fixture "$candidate" completed "$old_run"
passed 'Upgraded the previous schema, repeated the migration, and preserved its existing conversation'

phase='new worker processing the old queue'
worker "$candidate"
fixture "$candidate" completed "$queued_before_upgrade"
passed 'New worker completed a job queued by the old app exactly once'

phase='payment fixture settlement'
fixture "$candidate" seed-billing
fixture "$candidate" settle

phase='new worker billing'
new_run="$(fixture "$candidate" enqueue)"
usage_before="$(fixture "$candidate" daily-usage)"
worker "$candidate"
fixture "$candidate" completed "$new_run"
usage_after="$(fixture "$candidate" daily-usage)"
[[ "$usage_after" -gt "$usage_before" ]]
passed 'New worker completed a billable job and recorded token usage'

phase='mixed-version billing'
mixed_run="$(fixture "$candidate" enqueue)"
usage_before="$(fixture "$candidate" daily-usage)"
mixed_ok=false
if worker "$baseline" && fixture "$candidate" completed "$mixed_run"; then
    usage_after="$(fixture "$candidate" daily-usage)"
    if [[ "$usage_after" -gt "$usage_before" ]]; then
        mixed_ok=true
    fi
fi
passed "New app job processed and billed by old worker: $mixed_ok"

phase='snapshot of the migrated billing database'
billing_before="$(fixture "$candidate" billing-digest)"
dump="$RUNNER_TEMP/polylife-billing-fixture.sql"
docker exec "$STAGING_MYSQL_CONTAINER" mysqldump -uroot --single-transaction \
    --no-tablespaces --set-gtid-purged=OFF --skip-add-drop-table polylife_staging > "$dump"

phase='application rollback with expanded schema'
rollback_run="$(fixture "$baseline" enqueue)"
worker "$baseline"
fixture "$baseline" completed "$rollback_run"
[[ "$(fixture "$candidate" billing-digest)" == "$billing_before" ]]
passed 'Previous code ran on the migrated schema without changing billing rows'
passed "Midtrans webhook available during app rollback: $(fixture "$baseline" webhook-available)"

phase='billing restore and settlement replay'
mysql_fixture -e 'CREATE DATABASE polylife_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
mysql_fixture polylife_restore < "$dump"
restored="$(DB_DATABASE=polylife_restore fixture "$candidate" billing-digest)"
[[ "$restored" == "$billing_before" ]]
DB_DATABASE=polylife_restore fixture "$candidate" settle
[[ "$(DB_DATABASE=polylife_restore fixture "$candidate" billing-digest)" == "$billing_before" ]]
passed 'Restored payments, subscriptions, usage, bank balance and tickets; settlement replay was idempotent'

if [[ "$mixed_ok" != true ]]; then
    phase='billing with the previous worker still running after web upgrade'
    exit 1
fi

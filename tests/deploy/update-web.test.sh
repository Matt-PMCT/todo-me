#!/bin/bash
#
# Runs scripts/deploy/update-web.sh in a temporary folder with stand-ins for docker and git,
# and checks that a deploy that goes wrong says so and stops.
#
# Usage: tests/deploy/update-web.test.sh

set -u

SCRIPT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/scripts/deploy/update-web.sh"
FAILURES=0

# deploy <step that fails, or "none"> [script options]: sets OUTPUT, STATUS and COMMANDS
deploy() {
    local dir fail=$1
    shift
    dir=$(mktemp -d)
    mkdir -p "$dir/bin" "$dir/scripts/deploy" "$dir/docker" "$dir/backups" "$dir/vendor"
    cp "$SCRIPT" "$dir/scripts/deploy/"
    echo "touch '$dir/backups/postgres_20260101_000000.sql.gz'" > "$dir/scripts/backup.sh"
    echo 'exit 0' > "$dir/scripts/image-status.sh"
    echo 'WEB_BIND=127.0.0.1' > "$dir/docker/.env"
    date +%s > "$dir/backups/.last-full-build"
    touch "$dir/vendor/autoload.php"

    cat > "$dir/bin/docker" <<'STUB'
#!/bin/bash
echo "docker $*" >> "$COMMANDS_FILE"
case "$FAIL:$*" in
    database:*" up "*--wait*) echo "container todo-postgres is unhealthy"; exit 1 ;;
    migration:*doctrine:migrations:migrate*) echo "SQLSTATE[42601]: Syntax error"; exit 1 ;;
    health:*api/v1/health*) exit 22 ;;
    stylesheet:*tailwindcss*) exit 1 ;;
    assets:*asset-map:compile*) exit 1 ;;
    *:"ps "*) echo "todo-php Up" ;;
esac
exit 0
STUB
    cat > "$dir/bin/git" <<'STUB'
#!/bin/bash
[ "$1" = pull ] && touch "$COMMANDS_FILE.pulled"
[ "$1" = rev-parse ] && { [ -f "$COMMANDS_FILE.pulled" ] && echo new5678abc || echo old1234abc; }
exit 0
STUB
    printf '#!/bin/bash\nexit 0\n' > "$dir/bin/sleep"
    chmod +x "$dir"/bin/*

    OUTPUT=$(COMMANDS_FILE="$dir/commands" FAIL="$fail" PATH="$dir/bin:$PATH" bash "$dir/scripts/deploy/update-web.sh" "$@" 2>&1 < /dev/null)
    STATUS=$?
    COMMANDS=$(cat "$dir/commands")
    rm -rf "$dir"
}

check() {
    if eval "$2"; then
        echo "ok   - $1"
    else
        echo "FAIL - $1"
        FAILURES=$((FAILURES + 1))
    fi
}

for step in database migration stylesheet assets health; do
    for mode in "" --quick; do
        # shellcheck disable=SC2086 # an empty mode must not become an argument
        deploy "$step" $mode
        check "$step failure${mode:+ with $mode}: exits with an error" '[ $STATUS -ne 0 ]'
        check "$step failure${mode:+ with $mode}: says the deploy did not finish" '[[ $OUTPUT == *"Deploy did not finish"* && $OUTPUT != *"Deployment complete"* ]]'
    done
done

deploy database
check "database failure: does not try to migrate" '[[ $COMMANDS != *migrations:migrate* ]]'

deploy migration
check "migration failure: shows the cause, the backup and the previous version" '[[ $OUTPUT == *SQLSTATE* && $OUTPUT == *postgres_20260101_000000.sql.gz* && $OUTPUT == *"before this deploy: old1234"* ]]'
check "migration failure: does not go on to the assets" '[[ $COMMANDS != *asset-map:compile* ]]'

deploy none
check "normal deploy: succeeds" '[ $STATUS -eq 0 ] && [[ $OUTPUT == *"Deployment complete"* && $OUTPUT != *"did not finish"* ]]'
check "normal deploy: builds the stylesheet before publishing assets" '[[ $COMMANDS == *tailwindcss*asset-map:compile* ]]'
check "normal deploy: checks the health endpoint" '[[ $COMMANDS == *api/v1/health* ]]'

echo
[ "$FAILURES" -eq 0 ] && echo "All deploy tests passed" || echo "$FAILURES deploy test(s) failed"
[ "$FAILURES" -eq 0 ]

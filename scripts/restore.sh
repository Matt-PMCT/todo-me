#!/bin/bash
#
# Restores the PostgreSQL database from a backup made by scripts/backup.sh.
#
# The backup is loaded into a new database first, so a bad backup changes nothing. The
# database it replaces is kept as <name>_before_restore until the next restore.
#
# Usage: ./scripts/restore.sh <timestamp>    (e.g. 20260124_120000; no argument lists backups)

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
BACKUP_DIR="${BACKUP_DIR:-$PWD/backups}"

if [ $# -eq 0 ]; then
    echo "Usage: $0 <timestamp>"
    echo "Available backups:"
    find "$BACKUP_DIR" -maxdepth 1 -name "postgres_*.sql.gz" -printf '%f\n' | sort -r | sed -E 's/postgres_(.*)\.sql\.gz/  \1/'
    exit 1
fi

FILE="$BACKUP_DIR/postgres_$1.sql.gz"
[ -f "$FILE" ] || { echo "Backup not found: $FILE" >&2; exit 1; }

compose() { docker compose -f docker/docker-compose.yml "$@"; }

# Usage: sql <database> [psql options]; reads SQL from stdin and stops at the first error
sql() { compose exec -T db sh -c 'psql -U "$POSTGRES_USER" -qX -v ON_ERROR_STOP=1 -d "$@"' sh "$@"; }

DB=$(compose exec -T db sh -c 'echo "$POSTGRES_DB"' < /dev/null)
NEW="${DB}_restoring"
OLD="${DB}_before_restore"

read -r -p "Replace database '$DB' with the backup from $1? (yes/no): " CONFIRM
[ "$CONFIRM" = "yes" ] || { echo "Restore cancelled"; exit 0; }

echo "Loading the backup..."
sql postgres <<SQL
DROP DATABASE IF EXISTS "$NEW";
CREATE DATABASE "$NEW";
SQL
gunzip -c "$FILE" | sql "$NEW" --single-transaction > /dev/null
sql "$NEW" -At <<< "SELECT 'Backup contains ' || (SELECT count(*) FROM users) || ' users and ' || (SELECT count(*) FROM tasks) || ' tasks';"

echo "Switching over..."
sql postgres > /dev/null <<SQL
DROP DATABASE IF EXISTS "$OLD";
SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '$DB';
BEGIN;
ALTER DATABASE "$DB" RENAME TO "$OLD";
ALTER DATABASE "$NEW" RENAME TO "$DB";
COMMIT;
SQL

# The backup may be older than the code
compose exec -T php php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration < /dev/null

echo "Restore complete. The previous database is kept as '$OLD'."

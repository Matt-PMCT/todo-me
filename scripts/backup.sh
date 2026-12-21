#!/bin/bash
#
# Backs up the PostgreSQL database to backups/postgres_<timestamp>.sql.gz and deletes
# backups older than 30 days. Runs before every deploy, and daily from cron:
#
#   15 7 * * * $HOME/todo-me/scripts/backup.sh >> $HOME/todo-me/backups/backup.log 2>&1
#
# Redis is not backed up: it only holds temporary data (sessions, undo tokens, caches).
#
# Usage: ./scripts/backup.sh    (set BACKUP_DIR to write somewhere else)

set -euo pipefail
umask 077 # backups contain personal data

cd "$(dirname "${BASH_SOURCE[0]}")/.."
BACKUP_DIR="${BACKUP_DIR:-$PWD/backups}"
KEEP_DAYS=30

FILE="$BACKUP_DIR/postgres_$(date +%Y%m%d_%H%M%S).sql.gz"
PARTIAL="$FILE.partial"

fail() {
    rm -f "$PARTIAL"
    echo "$(date -Iseconds) Backup FAILED: $1" >&2
    exit 1
}

mkdir -p "$BACKUP_DIR"

docker compose -f docker/docker-compose.yml exec -T db \
    sh -c 'pg_dump -U "$POSTGRES_USER" "$POSTGRES_DB"' < /dev/null | gzip > "$PARTIAL" || fail "pg_dump"

# pg_dump ends every complete dump with this line
gunzip -c "$PARTIAL" | tail -n 5 | grep "PostgreSQL database dump complete" > /dev/null || fail "incomplete dump"

mv "$PARTIAL" "$FILE"

# Only reached after a good backup, so repeated failures never delete the last good ones
find "$BACKUP_DIR" -maxdepth 1 -name "postgres_*.sql.gz" -mtime +"$KEEP_DAYS" -delete

echo "$(date -Iseconds) Backup OK: $FILE ($(du -h "$FILE" | cut -f1))"

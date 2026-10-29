#!/bin/sh
# Apply an explicit SQL migration manifest and keep checksums in schema_migrations.
# Required: MYSQL_HOST, MYSQL_USER, MYSQL_PASSWORD, MYSQL_DATABASE.
set -eu

manifest=${1:-}
if [ -z "$manifest" ] || [ ! -f "$manifest" ]; then
    echo "Usage: MYSQL_HOST=... MYSQL_USER=... MYSQL_PASSWORD=... MYSQL_DATABASE=... $0 <manifest>" >&2
    exit 2
fi

: "${MYSQL_HOST:?MYSQL_HOST is required}"
: "${MYSQL_USER:?MYSQL_USER is required}"
: "${MYSQL_PASSWORD:?MYSQL_PASSWORD is required}"
: "${MYSQL_DATABASE:?MYSQL_DATABASE is required}"
reapply=${MIGRATION_REAPPLY:-0}

case "$MYSQL_DATABASE" in
    *[!A-Za-z0-9_]*|'') echo "Unsafe MYSQL_DATABASE name" >&2; exit 1 ;;
esac

root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
mysql_args="-h$MYSQL_HOST -u$MYSQL_USER --default-character-set=utf8mb4 $MYSQL_DATABASE"
export MYSQL_PWD=$MYSQL_PASSWORD

# shellcheck disable=SC2086
mysql $mysql_args -e "CREATE TABLE IF NOT EXISTS schema_migrations (
  migration varchar(255) NOT NULL,
  checksum char(64) NOT NULL,
  applied_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (migration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci"

while IFS= read -r name || [ -n "$name" ]; do
    case "$name" in
        ''|\#*) continue ;;
    esac
    case "$name" in
        *[!A-Za-z0-9_.-]*|*..*|*_down.sql)
            echo "Unsafe migration name: $name" >&2
            exit 1
            ;;
    esac
    file="$root/db/migrations/$name"
    if [ ! -f "$file" ]; then
        echo "Migration not found: $name" >&2
        exit 1
    fi
    checksum=$(sha256sum "$file" | awk '{print $1}')
    existing=$(
        # shellcheck disable=SC2086
        mysql $mysql_args -N -B -e \
            "SELECT checksum FROM schema_migrations WHERE migration='$name' LIMIT 1"
    )
    if [ -n "$existing" ]; then
        if [ "$existing" != "$checksum" ]; then
            echo "Checksum conflict: $name existing=$existing current=$checksum" >&2
            exit 1
        fi
        if [ "$reapply" != "1" ]; then
            echo "SKIP $name (already applied, checksum match)"
            continue
        fi
        echo "REAPPLY $name (snapshot idempotency test)"
    else
        echo "APPLY $name sha256=$checksum"
    fi
    # shellcheck disable=SC2086
    mysql $mysql_args --show-warnings < "$file"
    if [ -z "$existing" ]; then
        # shellcheck disable=SC2086
        mysql $mysql_args -e \
            "INSERT INTO schema_migrations(migration,checksum) VALUES ('$name','$checksum')"
    fi
done < "$manifest"

echo "MIGRATION_MANIFEST_PASS $manifest"

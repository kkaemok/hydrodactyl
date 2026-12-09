#!/usr/bin/env bash
# L.B's existing OCI Docker Compose deployment. Run as the SSH user.
set -Eeuo pipefail
umask 077

SRC=/opt/hydrodactyl-src
DEPLOY=/opt/hydrodactyl
IMAGE=hydrodactyl-folder-upload:test
URL=https://panel.libang.online/
UPSTREAM=bb7e9f483ab74ac959f2c7a7879463837ca3c0f1
BACKUP=
fail() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
trap 'echo "Update failed; no automatic database rollback was attempted." >&2; if [[ -n "$BACKUP" ]]; then echo "Backup: $BACKUP" >&2; fi' ERR

for cmd in git docker curl gzip flock sudo; do
    command -v "$cmd" >/dev/null || fail "Missing command: $cmd"
done
[[ -d "$SRC/.git" && -d "$DEPLOY" ]] || fail "Existing L.B installation not found"
[[ "$(git -C "$SRC" remote get-url origin)" =~ ^(https://github\.com/|git@github\.com:|ssh://git@github\.com/)kkaemok/hydrodactyl(\.git)?/?$ ]] || fail "Unexpected origin"
[[ "$(git -C "$SRC" branch --show-current)" == main ]] || fail "Checkout must be on main"
exec 9>"$SRC/.git/lb-update.lock"
flock -n 9 || fail "Another update is running"
[[ -z "$(git -C "$SRC" status --porcelain)" ]] || fail "Local changes exist; refusing to overwrite them"
sudo -v
cd "$DEPLOY"
sudo docker compose config --quiet
[[ "$(sudo docker compose config --images panel)" == "$IMAGE" ]] || fail "Unexpected panel image; check Compose configuration"
CID="$(sudo docker compose ps -q panel)"
[[ -n "$CID" && "$(sudo docker inspect -f '{{.State.Running}}' "$CID")" == true ]] || fail "Existing panel must be running for backup"
PREVIOUS_IMAGE="$(sudo docker inspect -f '{{.Image}}' "$CID")"
PREVIOUS_COMMIT="$(git -C "$SRC" rev-parse HEAD)"
# Avatar and branding uploads must survive container replacement.
MOUNTS="$(sudo docker inspect -f '{{range .Mounts}}{{println .Destination}}{{end}}' "$CID")"
if ! grep -Eq '^/app(/storage(/app(/public)?)?)?/?

git -C "$SRC" fetch origin main
TARGET="$(git -C "$SRC" rev-parse origin/main)"
git -C "$SRC" merge-base --is-ancestor "$UPSTREAM" "$TARGET" || fail "Phase 1 is not merged into main yet"
git -C "$SRC" merge-base --is-ancestor HEAD "$TARGET" || fail "Local main has diverged; refusing to reset"
if [[ "$(sudo docker image inspect -f '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$PREVIOUS_IMAGE")" == "$TARGET" ]]; then
    echo "Already running $TARGET"
    exit 0
fi

STAMP="$(date -u +%Y%m%d-%H%M%S)-$$"
CANDIDATE="hydrodactyl-folder-upload:candidate-$STAMP"
OLD_TAG="hydrodactyl-folder-upload:before-$STAMP"
git -C "$SRC" merge --ff-only "$TARGET"
echo "Building candidate $TARGET; running panel is untouched."
sudo docker build --pull --label "org.opencontainers.image.revision=$TARGET" -t "$CANDIDATE" "$SRC"

# Backup after the build and before the new entrypoint runs migrations.
BACKUP="$HOME/hydrodactyl-backup-$STAMP"
mkdir -m 700 "$BACKUP"
for f in docker-compose.yml docker-compose.yaml compose.yml compose.yaml .env; do
    [[ ! -f "$f" ]] || sudo cp -p "$f" "$BACKUP/"
done
printf '%s\n' "$PREVIOUS_IMAGE" > "$BACKUP/previous-image-id.txt"
printf '%s\n' "$TARGET" > "$BACKUP/target-commit.txt"
printf '%s\n' "$PREVIOUS_COMMIT" > "$BACKUP/previous-commit.txt"
sudo docker tag "$PREVIOUS_IMAGE" "$OLD_TAG"
printf '%s\n' "$OLD_TAG" > "$BACKUP/previous-image-tag.txt"
echo "Backing up database and panel public storage."
sudo docker exec "$CID" /bin/ash -ceu '
    : "${DB_HOST:?DB_HOST not set}"
    : "${DB_USERNAME:?DB_USERNAME not set}"
    : "${DB_DATABASE:?DB_DATABASE not set}"
    dump="$(command -v mariadb-dump || command -v mysqldump)"
    export MYSQL_PWD="${DB_PASSWORD:-}"
    "$dump" --single-transaction --quick --skip-lock-tables -h "$DB_HOST" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" "$DB_DATABASE"
' | gzip -1 > "$BACKUP/database.sql.gz"
[[ -s "$BACKUP/database.sql.gz" ]] || fail "Empty database backup"
gzip -t "$BACKUP/database.sql.gz"
sudo docker cp "$CID:/app/storage/app/public" "$BACKUP/public-storage"
if sudo docker exec "$CID" test -f /app/var/.env; then
    sudo docker cp "$CID:/app/var/.env" "$BACKUP/panel.env"
fi

# Do not restart the database, cache, Wings, or game servers.
sudo docker tag "$CANDIDATE" "$IMAGE"
NEW_IMAGE="$(sudo docker image inspect -f '{{.Id}}' "$IMAGE")"
sudo docker compose up -d --no-deps --no-build --pull never --force-recreate panel

echo "Checking new container and HTTPS endpoint."
healthy=0
for ((i=0; i<30; i++)); do
    NEW_CID="$(sudo docker compose ps -q panel)"
    if [[ -n "$NEW_CID" ]] &&
       [[ "$(sudo docker inspect -f '{{.State.Running}} {{.Image}}' "$NEW_CID")" == "true $NEW_IMAGE" ]] &&
       curl --fail --silent --show-error --location --max-time 10 --output /dev/null "$URL" &&
       sudo docker exec "$NEW_CID" php artisan migrate:status --no-ansi > "$BACKUP/migration-status.txt" &&
       ! grep -qi 'Pending' "$BACKUP/migration-status.txt"; then
        healthy=$((healthy + 1))
        [[ "$healthy" -lt 2 ]] || break
    else
        healthy=0
    fi
    sleep 5
done
if [[ "$healthy" -lt 2 ]]; then
    sudo docker compose ps panel
    echo "Health check failed. Backup: $BACKUP; previous image: $OLD_TAG" >&2
    echo "Inspect panel logs and database migrations before any rollback." >&2
    exit 2
fi
echo "Updated to $TARGET"
echo "Backup: $BACKUP"
echo "Previous image: $OLD_TAG (database rollback must be reviewed separately)"
 <<< "$MOUNTS"; then
    fail "No persistent mount covers /app/storage/app/public; preserve uploaded files before updating"
fi

git -C "$SRC" fetch origin main
TARGET="$(git -C "$SRC" rev-parse origin/main)"
git -C "$SRC" merge-base --is-ancestor "$UPSTREAM" "$TARGET" || fail "Phase 1 is not merged into main yet"
git -C "$SRC" merge-base --is-ancestor HEAD "$TARGET" || fail "Local main has diverged; refusing to reset"
if [[ "$(sudo docker image inspect -f '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$PREVIOUS_IMAGE")" == "$TARGET" ]]; then
    echo "Already running $TARGET"
    exit 0
fi

STAMP="$(date -u +%Y%m%d-%H%M%S)-$$"
CANDIDATE="hydrodactyl-folder-upload:candidate-$STAMP"
OLD_TAG="hydrodactyl-folder-upload:before-$STAMP"
git -C "$SRC" merge --ff-only "$TARGET"
echo "Building candidate $TARGET; running panel is untouched."
sudo docker build --pull --label "org.opencontainers.image.revision=$TARGET" -t "$CANDIDATE" "$SRC"

# Backup after the build and before the new entrypoint runs migrations.
BACKUP="$HOME/hydrodactyl-backup-$STAMP"
mkdir -m 700 "$BACKUP"
for f in docker-compose.yml docker-compose.yaml compose.yml compose.yaml .env; do
    [[ ! -f "$f" ]] || sudo cp -p "$f" "$BACKUP/"
done
printf '%s\n' "$PREVIOUS_IMAGE" > "$BACKUP/previous-image-id.txt"
printf '%s\n' "$TARGET" > "$BACKUP/target-commit.txt"
sudo docker tag "$PREVIOUS_IMAGE" "$OLD_TAG"
printf '%s\n' "$OLD_TAG" > "$BACKUP/previous-image-tag.txt"
echo "Backing up database and panel public storage."
sudo docker exec "$CID" /bin/ash -ceu '
    : "${DB_HOST:?DB_HOST not set}"
    : "${DB_USERNAME:?DB_USERNAME not set}"
    : "${DB_DATABASE:?DB_DATABASE not set}"
    dump="$(command -v mariadb-dump || command -v mysqldump)"
    export MYSQL_PWD="${DB_PASSWORD:-}"
    "$dump" --single-transaction --quick --skip-lock-tables -h "$DB_HOST" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" "$DB_DATABASE"
' | gzip -1 > "$BACKUP/database.sql.gz"
[[ -s "$BACKUP/database.sql.gz" ]] || fail "Empty database backup"
gzip -t "$BACKUP/database.sql.gz"
sudo docker cp "$CID:/app/storage/app/public" "$BACKUP/public-storage"
if sudo docker exec "$CID" test -f /app/var/.env; then
    sudo docker cp "$CID:/app/var/.env" "$BACKUP/panel.env"
fi

# Do not restart the database, cache, Wings, or game servers.
sudo docker tag "$CANDIDATE" "$IMAGE"
NEW_IMAGE="$(sudo docker image inspect -f '{{.Id}}' "$IMAGE")"
sudo docker compose up -d --no-deps --no-build --pull never --force-recreate panel

echo "Checking new container and HTTPS endpoint."
healthy=0
for ((i=0; i<30; i++)); do
    NEW_CID="$(sudo docker compose ps -q panel)"
    if [[ -n "$NEW_CID" ]] &&
       [[ "$(sudo docker inspect -f '{{.State.Running}} {{.Image}}' "$NEW_CID")" == "true $NEW_IMAGE" ]] &&
       curl --fail --silent --show-error --location --max-time 10 --output /dev/null "$URL" &&
       sudo docker exec "$NEW_CID" php artisan migrate:status --no-ansi > "$BACKUP/migration-status.txt" &&
       ! grep -qi 'Pending' "$BACKUP/migration-status.txt"; then
        healthy=$((healthy + 1))
        [[ "$healthy" -lt 2 ]] || break
    else
        healthy=0
    fi
    sleep 5
done
if [[ "$healthy" -lt 2 ]]; then
    sudo docker compose ps panel
    echo "Health check failed. Backup: $BACKUP; previous image: $OLD_TAG" >&2
    echo "Inspect panel logs and database migrations before any rollback." >&2
    exit 2
fi
echo "Updated to $TARGET"
echo "Backup: $BACKUP"
echo "Previous image: $OLD_TAG (database rollback must be reviewed separately)"

#!/usr/bin/env bash
# Puts a new ASIREM package live in one club folder on Hostinger, or puts the
# previous version back if anything fails. It runs ON the server; the GitHub
# workflow .github/workflows/deploy-hostinger.yml uploads it and starts it.
#
#   bash remote-deploy.sh <club-folder> <package.zip> [version]
#
# 1. Checks, closes the site (maintenance page), backs up the database + .env.
# 2. Moves the old code aside and the new code in. storage/ and .env are
#    never touched: the club's data, photos and settings stay where they are.
# 3. Migrates, rebuilds the caches, reopens the site, loads /login.
# Any error in 2-3: the old code, database and .env are put back and the site
# reopens on the old version. The script then exits 1 (red run in GitHub).
#
# Backups: ~/backups/deploys/<club>/<date>/ (db.sql.gz + env), the last 3 kept.
set -Eeuo pipefail

APP_ARG=${1:?usage: remote-deploy.sh <club-folder> <package.zip> [version]}
ZIP=${2:?usage: remote-deploy.sh <club-folder> <package.zip> [version]}
VERSION=${3:-}
case "$VERSION" in *[!0-9A-Za-z.+_-]*) echo "Bad version $VERSION" >&2; exit 1 ;; esac

[ -d "$APP_ARG" ] || { echo "No folder $APP_ARG" >&2; exit 1; }
APP=$(cd "$APP_ARG" && pwd)
NAME=$(basename "$APP")
STAMP=$(date +%Y%m%d-%H%M%S)
BACKUPS="$HOME/backups/deploys/$NAME"
BK="$BACKUPS/$STAMP"
OLD="$BK/old-code"
NEW="$BK/new-code"
KEEP_BACKUPS=3

say() { printf '[%s %s] %s\n' "$NAME" "$(date +%H:%M:%S)" "$*" || true; }
die() { say "STOPPED: $*"; exit 1; }

# Top-level entries that belong to the site, never to a release.
is_site_owned() {
    case "$1" in
        storage | .env | .well-known | .user.ini | php.ini | error_log) return 0 ;;
        *) return 1 ;;
    esac
}

# ---------------------------------------------------------------- checks
[ -f "$APP/artisan" ] || die "$APP is not an ASIREM folder (no artisan file)."
[ -f "$APP/.env" ] || die "$APP has no .env."
[ -f "$ZIP" ] || die "Package $ZIP not found."
ZIP="$(cd "$(dirname "$ZIP")" && pwd)/$(basename "$ZIP")"   # absolute: the script cd's into the club folder below
DUMP=$(command -v mariadb-dump || command -v mysqldump || true)
CLIENT=$(command -v mariadb || command -v mysql || true)
[ -n "$DUMP" ] || die "No mysqldump/mariadb-dump on this server."
[ -n "$CLIENT" ] || die "No mysql/mariadb client on this server."

mkdir -p "$BK"
chmod 700 "$HOME/backups" "$HOME/backups/deploys" "$BACKUPS" "$BK"
# Whatever happens: no password file and no unpacked copy left behind. OLD is
# only removed when empty (a failed move-back leaves the old code in it), and
# BK when nothing was backed up yet.
cleanup() {
    rm -rf "$NEW" "$BK/my.cnf" "$BK/settings"
    rmdir "$OLD" "$BK" 2> /dev/null || true
}
trap cleanup EXIT
cd "$APP"

# Read the database settings and the address from .env with the app's own
# parser (quotes, # and $ in a password are handled like Laravel does).
php -r '
    require $argv[1]."/vendor/autoload.php";
    $e = Dotenv\Dotenv::createArrayBacked($argv[1])->load();
    $q = fn ($v) => "\"".addcslashes((string) $v, "\\\"")."\"";
    file_put_contents($argv[2], "[client]\nhost=".$q($e["DB_HOST"] ?? "localhost")."\nport=".((int) ($e["DB_PORT"] ?? 3306))."\nuser=".$q($e["DB_USERNAME"] ?? "")."\npassword=".$q($e["DB_PASSWORD"] ?? "")."\n");
    file_put_contents($argv[3], ($e["DB_DATABASE"] ?? "")."\n".rtrim($e["APP_URL"] ?? "", "/")."\n".($e["DB_CONNECTION"] ?? "")."\n");
' "$APP" "$BK/my.cnf" "$BK/settings"
chmod 600 "$BK/my.cnf"
DB=$(sed -n 1p "$BK/settings")
URL=$(sed -n 2p "$BK/settings")
DRIVER=$(sed -n 3p "$BK/settings")
[ "$DRIVER" = "mysql" ] || [ "$DRIVER" = "mariadb" ] || die "DB_CONNECTION is '$DRIVER'; this script backs up MySQL only."
[ -n "$DB" ] || die "DB_DATABASE is empty in .env."
mysql_run() { "$CLIENT" --defaults-extra-file="$BK/my.cnf" "$@"; }
mysql_run -e 'SELECT 1' "$DB" > /dev/null || die "Cannot connect to database $DB with the .env settings."

say "Unpacking the new version${VERSION:+ $VERSION}"
mkdir "$NEW"
php -r '$z = new ZipArchive; exit($z->open($argv[1]) === true && $z->extractTo($argv[2]) && $z->close() ? 0 : 1);' "$ZIP" "$NEW" \
    || die "Could not unpack $ZIP."
[ -f "$NEW/artisan" ] && [ -f "$NEW/vendor/autoload.php" ] && [ -f "$NEW/public/build/manifest.json" ] \
    || die "The package is incomplete (artisan, vendor or public/build missing)."

# ---------------------------------------------------------------- backup
say "Closing the site (maintenance page)"
php artisan down --retry=30 > /dev/null || die "php artisan down failed."

reopen() { php artisan up > /dev/null 2>&1 || true; }
trap 'say "Stopped before any change"; reopen' ERR

say "Backing up the database $DB"
"$DUMP" --defaults-extra-file="$BK/my.cnf" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$BK/db.sql.gz"
gunzip -t "$BK/db.sql.gz"
gunzip -c "$BK/db.sql.gz" | tail -n 1 | grep -q 'Dump completed' || { say "The database backup is incomplete."; false; }
cp -p .env "$BK/env"
chmod 600 "$BK/env"

# ---------------------------------------------------------------- swap + migrate
MOVED_OLD=()
MOVED_NEW=()
DB_TOUCHED=0

rollback() {
    trap - ERR
    set +eu
    say "FAILED (line $1). Putting the previous version back."
    php artisan down --retry=30 > /dev/null 2>&1
    local n
    for n in "${MOVED_NEW[@]}"; do rm -rf "${APP:?}/$n"; done
    for n in "${MOVED_OLD[@]}"; do mv "$OLD/$n" "$APP/" || say "Could not move back $n (it is in $OLD)."; done
    cp -p "$BK/env" "$APP/.env"
    if [ "$DB_TOUCHED" = 1 ]; then
        say "Restoring the database from the backup"
        {
            echo 'SET FOREIGN_KEY_CHECKS=0;'
            mysql_run -N -e "SELECT CONCAT('DROP TABLE IF EXISTS \`', table_name, '\`;') FROM information_schema.tables WHERE table_schema = DATABASE()" "$DB"
        } | mysql_run "$DB" && gunzip -c "$BK/db.sql.gz" | mysql_run "$DB" \
            || say "DATABASE RESTORE FAILED. Load $BK/db.sql.gz in phpMyAdmin by hand."
    fi
    php artisan optimize:clear > /dev/null 2>&1
    php artisan config:cache > /dev/null 2>&1
    php artisan route:cache > /dev/null 2>&1
    php artisan view:cache > /dev/null 2>&1
    php artisan up > /dev/null 2>&1
    say "The previous version is back online. Backup kept in $BK"
    exit 1
}
trap 'rollback $LINENO' ERR

say "Swapping the code (storage/ and .env stay)"
mkdir "$OLD"
shopt -s dotglob nullglob
for path in "$APP"/*; do
    n=$(basename "$path")
    is_site_owned "$n" && continue
    mv "$path" "$OLD/"
    MOVED_OLD+=("$n")
done
for path in "$NEW"/*; do
    n=$(basename "$path")
    is_site_owned "$n" && continue
    mv "$path" "$APP/"
    MOVED_NEW+=("$n")
done
shopt -u dotglob nullglob

if [ -n "$VERSION" ]; then
    if grep -q '^NATIVEPHP_APP_VERSION=' .env; then
        sed -i "s|^NATIVEPHP_APP_VERSION=.*|NATIVEPHP_APP_VERSION=$VERSION|" .env
    else
        printf '\nNATIVEPHP_APP_VERSION=%s\n' "$VERSION" >> .env
    fi
fi

say "Updating the database (migrate)"
DB_TOUCHED=1
php artisan migrate --force --no-interaction

say "Rebuilding the caches"
php artisan optimize:clear > /dev/null
php artisan config:cache > /dev/null
php artisan route:cache > /dev/null
php artisan view:cache > /dev/null

say "Reopening the site"
php artisan up > /dev/null

if [ -n "$URL" ] && command -v curl > /dev/null; then
    CODE=$(curl -s -o /dev/null -w '%{http_code}' --max-time 30 "$URL/login" || true)
    case "$CODE" in
        2?? | 3??) say "Check: $URL/login answers $CODE" ;;
        000) say "Check skipped: the server could not reach $URL (open it in a browser)." ;;
        *) say "Check: $URL/login answers $CODE"; false ;;
    esac
fi

# ---------------------------------------------------------------- done
trap - ERR
rm -rf "$OLD"
# Keep the last backups only (each folder name is a date, so they sort by age).
ls -1d "$BACKUPS"/*/ 2> /dev/null | sort | head -n -"$KEEP_BACKUPS" | while read -r old; do rm -rf "$old"; done || true
say "Done${VERSION:+: version $VERSION is live}. Database backup: $BK/db.sql.gz"

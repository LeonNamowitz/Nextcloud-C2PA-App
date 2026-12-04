#!/usr/bin/env sh
# SPDX-FileCopyrightText: 2026 Leon Namowitz
# SPDX-License-Identifier: MIT
#
# Self-contained installer for the "Content Credentials" Nextcloud app.
# Run it on the Docker host that runs Nextcloud:
#
#   sh contentcredentials-<version>-install.sh [--container NAME] [--scan]
#
#   --container NAME  Nextcloud container (default: nextcloud-aio-nextcloud, or the only
#                     running container whose image name contains "nextcloud")
#   --scan            afterwards scan all existing files (occ files:scan --all --generate-metadata)
#   --uninstall       disable and remove the app
#
# Installing over an existing copy upgrades it in place.
set -eu

APP=contentcredentials
VERSION=__VERSION__
CONTAINER=""
SCAN=0
UNINSTALL=0

while [ $# -gt 0 ]; do
	case $1 in
		--container) CONTAINER=$2; shift 2 ;;
		--container=*) CONTAINER=${1#*=}; shift ;;
		--scan) SCAN=1; shift ;;
		--uninstall) UNINSTALL=1; shift ;;
		-h|--help) sed -n '5,15p' "$0"; exit 0 ;;
		*) echo "unknown option: $1" >&2; exit 2 ;;
	esac
done

say() { printf '\033[1m==>\033[0m %s\n' "$*"; }
die() { printf '\033[31merror:\033[0m %s\n' "$*" >&2; exit 1; }

command -v docker >/dev/null 2>&1 || die "docker not found (run this on the Docker host)"
docker info >/dev/null 2>&1 || die "cannot talk to Docker (try sudo)"

if [ -z "$CONTAINER" ]; then
	if docker ps --format '{{.Names}}' | grep -qx nextcloud-aio-nextcloud; then
		CONTAINER=nextcloud-aio-nextcloud
	else
		# containers running a Nextcloud server image, ignoring AIO helpers and cron side-containers
		candidates=$(docker ps --format '{{.Names}} {{.Image}}' | awk '
			{ n = tolower($1); i = tolower($2) }
			i ~ /nextcloud/ && i !~ /aio-/ && n !~ /cron/ { print $1 }')
		[ "$(printf '%s\n' "$candidates" | grep -c .)" -eq 1 ] || die "could not pick the Nextcloud container automatically, use --container NAME (running: $(docker ps --format '{{.Names}}' | tr '\n' ' '))"
		CONTAINER=$candidates
	fi
fi
docker ps --format '{{.Names}}' | grep -qx "$CONTAINER" || die "container '$CONTAINER' is not running"

occ() { docker exec --user www-data "$CONTAINER" php /var/www/html/occ "$@"; }
occ status >/dev/null 2>&1 || die "'$CONTAINER' does not look like a Nextcloud container (occ failed)"

APPS_DIR=/var/www/html/custom_apps
docker exec "$CONTAINER" test -d "$APPS_DIR" || die "$APPS_DIR not found in $CONTAINER"
say "Nextcloud container: $CONTAINER ($(occ status --output=json | sed -n 's/.*"versionstring":"\([^"]*\)".*/\1/p'))"

if [ "$UNINSTALL" -eq 1 ]; then
	occ app:disable "$APP" || true
	docker exec "$CONTAINER" rm -rf "$APPS_DIR/$APP"
	say "removed $APP"
	exit 0
fi

ARCH=$(docker exec "$CONTAINER" uname -m)
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

# payload = app tarball, base64 encoded after the marker line
sed '1,/^__PAYLOAD_BELOW__$/d' "$0" | base64 -d > "$TMP/$APP.tar.gz" || die "installer payload is damaged"
tar -tzf "$TMP/$APP.tar.gz" "$APP/bin/c2pa-scan-$ARCH" >/dev/null 2>&1 \
	|| die "this package has no scanner for '$ARCH' (contains: $(tar -tzf "$TMP/$APP.tar.gz" | sed -n "s|$APP/bin/c2pa-scan-||p" | tr '\n' ' ')). Rebuild with ARCHES=\"$ARCH\" ./build.sh"

say "installing $APP $VERSION ($ARCH)"
docker cp "$TMP/$APP.tar.gz" "$CONTAINER:/tmp/$APP.tar.gz"
docker exec "$CONTAINER" sh -c "
	set -e
	rm -rf /tmp/$APP-new && mkdir -p /tmp/$APP-new
	tar -xzf /tmp/$APP.tar.gz -C /tmp/$APP-new
	rm -f /tmp/$APP.tar.gz
	rm -rf '$APPS_DIR/$APP'
	mv /tmp/$APP-new/$APP '$APPS_DIR/$APP'
	rm -rf /tmp/$APP-new
	chown -R www-data:www-data '$APPS_DIR/$APP'
	chmod 0755 '$APPS_DIR/$APP'/bin/c2pa-scan-*"

say "checking the scanner inside the container"
docker exec --user www-data "$CONTAINER" "$APPS_DIR/$APP/bin/c2pa-scan-$ARCH" --version || die "scanner binary does not run in $CONTAINER"

say "enabling app"
# applies repair steps / version bumps when upgrading (before app:enable, which otherwise
# complains that an upgrade is pending); a no-op on a fresh install
occ upgrade --no-interaction >/dev/null 2>&1 || true
occ app:enable "$APP"
occ app:list --enabled | grep -q " $APP:" || die "app did not get enabled, see: docker exec --user www-data $CONTAINER php occ app:enable $APP"

if [ "$SCAN" -eq 1 ]; then
	say "scanning existing files (can take a while)"
	occ files:scan --all --generate-metadata
fi

say "done: $APP $VERSION is enabled (code changes are live within ~1 minute, PHP opcache)."
if [ "$SCAN" -eq 0 ]; then
	say "existing files are scanned in the background by cron over the next runs; use --scan to do it right now."
fi
exit 0
__PAYLOAD_BELOW__

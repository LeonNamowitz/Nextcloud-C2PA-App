#!/usr/bin/env sh
# SPDX-FileCopyrightText: 2026 Leon Namowitz
# SPDX-License-Identifier: MIT
#
# Sets the app version everywhere it is recorded:
#   appinfo/info.xml, package.json, package-lock.json, scanner/Cargo.toml, scanner/Cargo.lock, README.md
#
#   sh bump-version.sh 0.3.1     (a leading "v" is accepted and dropped)
#   sh bump-version.sh           (shows the current version)
#
# Then commit, and push a tag v<version> to publish a release (.github/workflows/release.yml).
set -eu

cd "$(dirname "$0")"
current=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -1)

if [ $# -eq 0 ]; then
	echo "$current"
	exit 0
fi

new=${1#v}
echo "$new" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$' || { echo "error: '$1' is not a version like 1.2.3" >&2; exit 2; }
[ "$new" != "$current" ] || { echo "already at $current"; exit 0; }

# sed into a temp file instead of sed -i, which differs between GNU and BSD/macOS
subst() {
	file=$1
	shift
	sed "$@" "$file" > "$file.tmp" && cat "$file.tmp" > "$file" && rm -f "$file.tmp"
}

# only the app's own version entries, never dependencies that happen to share the number
subst appinfo/info.xml -e "s:<version>$current</version>:<version>$new</version>:"
subst package.json -e "1,10s/\"version\": \"$current\"/\"version\": \"$new\"/"
subst package-lock.json -e "1,12s/\"version\": \"$current\"/\"version\": \"$new\"/"
subst scanner/Cargo.toml -e "1,10s/^version = \"$current\"/version = \"$new\"/"
subst scanner/Cargo.lock -e "/^name = \"c2pa-scan\"\$/{n;s/^version = \"$current\"/version = \"$new\"/;}"
subst README.md -e "s/contentcredentials-$current-install/contentcredentials-$new-install/g"

# verify every file really changed
check() {
	grep -q "$2" "$1" || { echo "error: $1 was not updated (expected: $2)" >&2; exit 1; }
}
check appinfo/info.xml "<version>$new</version>"
check package.json "\"version\": \"$new\""
check package-lock.json "\"version\": \"$new\""
check scanner/Cargo.toml "^version = \"$new\""
check scanner/Cargo.lock "^version = \"$new\""

echo "version $current -> $new"
echo
echo "next:"
echo "  sh build.sh                      # optional local build/test"
echo "  git commit -am \"v$new\" && git push"
echo "  git tag v$new && git push origin v$new   # GitHub builds and publishes the release"

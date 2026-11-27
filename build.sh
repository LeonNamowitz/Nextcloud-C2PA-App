#!/usr/bin/env sh
# SPDX-FileCopyrightText: 2026 Content Credentials for Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Builds everything inside Docker (no local Rust/Node needed) and packages the app:
#   ./build.sh            -> bin/c2pa-scan-x86_64, js/, build/contentcredentials-<version>.tar.gz
#   ARCHES="x86_64 aarch64" ./build.sh   also builds the ARM64 scanner (slow under QEMU emulation)
set -eu

cd "$(dirname "$0")"
ROOT=$(pwd)
ARCHES=${ARCHES:-x86_64}
RUST_IMAGE=rust:1.99.0-alpine3.24
NODE_IMAGE=node:22-alpine
VERSION=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -1)

# Git Bash on Windows: keep /paths inside docker args untouched and hand docker a Windows path
export MSYS_NO_PATHCONV=1
if command -v cygpath >/dev/null 2>&1; then HOST_ROOT=$(cygpath -w "$ROOT"); else HOST_ROOT=$ROOT; fi

mkdir -p bin build

for arch in $ARCHES; do
	case $arch in
		x86_64) platform=linux/amd64 ;;
		aarch64) platform=linux/arm64 ;;
		*) echo "unknown arch $arch" >&2; exit 1 ;;
	esac
	echo "==> scanner ($arch)"
	docker run --rm --platform "$platform" \
		-v "$HOST_ROOT/scanner:/src" -v "$HOST_ROOT/bin:/out" \
		-v "c2pa-cargo-registry:/usr/local/cargo/registry" -v "c2pa-scan-target-$arch:/src/target" \
		-w /src "$RUST_IMAGE" sh -c "
			apk add -q musl-dev >/dev/null &&
			cargo build --release --locked --target $arch-unknown-linux-musl &&
			install -m 0755 target/$arch-unknown-linux-musl/release/c2pa-scan /out/c2pa-scan-$arch"
done

echo "==> frontend"
docker run --rm -v "$HOST_ROOT:/app" -v contentcredentials-node-modules:/app/node_modules -w /app "$NODE_IMAGE" \
	sh -c "npm ci --no-audit --no-fund && npm run -s typecheck && npm run -s build"

echo "==> package"
# packaged inside Linux so file modes (executable scanner) survive Windows checkouts
docker run --rm -v "$HOST_ROOT:/app:ro" -v "$HOST_ROOT/build:/out" alpine:3.24 sh -c "
	set -e
	S=/tmp/stage/contentcredentials
	mkdir -p \$S
	cd /app && cp -r appinfo lib img js bin README.md \$S/
	[ -f LICENSE ] && cp LICENSE \$S/ || true
	rm -f \$S/js/*.map
	find \$S -type d -exec chmod 0755 {} + && find \$S -type f -exec chmod 0644 {} +
	chmod 0755 \$S/bin/c2pa-scan-*
	tar -C /tmp/stage --numeric-owner -czf /out/contentcredentials-$VERSION.tar.gz contentcredentials
	# single-file installer: script + base64 payload
	sed 's/__VERSION__/$VERSION/' /app/installer.sh > /out/contentcredentials-$VERSION-install.sh
	base64 /out/contentcredentials-$VERSION.tar.gz >> /out/contentcredentials-$VERSION-install.sh
	chmod 0755 /out/contentcredentials-$VERSION-install.sh"
echo "built build/contentcredentials-$VERSION.tar.gz"
echo "built build/contentcredentials-$VERSION-install.sh (copy to the Docker host and run: sh contentcredentials-$VERSION-install.sh)"

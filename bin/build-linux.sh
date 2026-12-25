#!/usr/bin/env bash
# Build elephpant-linux-<architecture>: one executable file with PHP inside. It runs without an installed PHP.
# Run it on Linux (x86-64 or ARM64). It needs elephpant.phar (composer build), curl, and root rights through sudo.
set -euo pipefail
cd "$(dirname "$0")/.."

SPC_VERSION=3.0.1
PHP_SERIES=8.5
arch="$(uname -m)"
case "$arch" in
    x86_64)
        sha256=5997fa626bd625b48e677fce87e5be64183b53f3ac8cb3445c8fa187a47dbdc0 ;;
    aarch64)
        sha256=9f1b71dcc4c9e163e61af52b55a2872403cc7d011426a7e3269ec8212c4fad25 ;;
    *) echo "Unknown architecture: $arch" >&2; exit 1 ;;
esac
[ "$(uname -s)" = Linux ] || { echo "Run this script on Linux." >&2; exit 1; }
[ -f elephpant.phar ] || { echo "Build elephpant.phar first: composer build" >&2; exit 1; }

phar="$PWD/elephpant.phar"
output="$PWD/elephpant-linux-$arch"
mkdir -p build
cd build

if [ ! -f buildroot/bin/micro.sfx ]; then
    archive="spc-linux-$arch.tar.gz"
    curl -fsSLO "https://github.com/crazywhalecc/static-php-cli/releases/download/$SPC_VERSION/$archive"
    echo "$sha256  $archive" | sha256sum -c -
    tar -xzf "$archive"
    ./spc doctor --auto-fix --no-interaction
    ./spc build:php "ctype,phar,zlib" --build-micro --dl-with-php="$PHP_SERIES" --dl-retry=3 --no-interaction
fi

# Do not turn on OPcache here: with opcache.enable_cli=1, micro.sfx stops with a segmentation fault (PHP 8.5.14).
./spc micro:combine "$phar" --output="$output" --no-interaction -I "display_errors=stderr"
chmod +x "$output"
ls -l "$output"

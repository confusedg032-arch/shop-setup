#!/bin/bash
# Download the portable PHP and MariaDB builds the start scripts expect.
#
# The binaries are not in the repository (about 1.5 GB unpacked), so after a
# fresh checkout run this once before start-db.sh or start-web.sh can work.
# Downloads are checksummed and kept in tools/archives/; delete that folder
# afterwards to reclaim about 390 MB.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
TOOLS=$ROOT/tools
CACHE=$TOOLS/archives
mkdir -p "$CACHE"

PHP=$TOOLS/php
BULK=$TOOLS/phpbulk/php
MARIADB_NAME=mariadb-11.4.4-linux-systemd-x86_64
MARIADB=$TOOLS/$MARIADB_NAME

PHP_NAME=php-8.4.8-cli-linux-x86_64.tar.gz
PHP_URL=https://dl.static-php.dev/static-php-cli/common/$PHP_NAME
PHP_SHA=a1445830e2ae2f29472400692576e1f85bc2df1b6c83e804bcfd56fcd24b8709

BULK_NAME=php-8.4.23-cli-linux-x86_64.tar.gz
BULK_URL=https://dl.static-php.dev/static-php-cli/bulk/$BULK_NAME
BULK_SHA=5fa2b5f1cc9d7f79b19718926b4f4f0bb6949db52073b2fabf8ae52de3993af5

DB_NAME=$MARIADB_NAME.tar.gz
DB_URL=https://archive.mariadb.org/mariadb-11.4.4/bintar-linux-systemd-x86_64/$DB_NAME
DB_SHA=c9f26fd8c37a97458310fb577d6cc3bce44cf048c0e6ce014ee6ae157ebc1697

matches() { [ -f "$1" ] && [ "$(sha256sum "$1" | cut -d' ' -f1)" = "$2" ]; }

# fetch <archive name> <url> <sha256>: leaves a verified copy in tools/archives/.
fetch() {
  local name=$1 url=$2 sha=$3
  if matches "$CACHE/$name" "$sha"; then
    echo "  $name: already downloaded"
  elif matches "$TOOLS/$name" "$sha"; then
    echo "  $name: reusing tools/$name"
    mv -f "$TOOLS/$name" "$CACHE/$name"
  else
    echo "  $name: downloading"
    curl -fL --retry 3 -o "$CACHE/$name.part" "$url"
    mv "$CACHE/$name.part" "$CACHE/$name"
    if ! matches "$CACHE/$name" "$sha"; then
      echo "checksum mismatch for $name; delete $CACHE/$name and retry" >&2
      exit 1
    fi
  fi
}

echo "PHP 8.4.8 CLI (no GD):"
if [ -x "$PHP" ]; then
  echo "  already in place"
else
  fetch "$PHP_NAME" "$PHP_URL" "$PHP_SHA"
  tar -xzf "$CACHE/$PHP_NAME" -C "$TOOLS" php
  chmod +x "$PHP"
fi

echo "PHP 8.4.23 CLI with GD, Imagick and Redis:"
if [ -x "$BULK" ]; then
  echo "  already in place"
else
  fetch "$BULK_NAME" "$BULK_URL" "$BULK_SHA"
  mkdir -p "$TOOLS/phpbulk"
  tar -xzf "$CACHE/$BULK_NAME" -C "$TOOLS/phpbulk" php
  chmod +x "$BULK"
fi

echo "MariaDB 11.4.4 server and client:"
if [ -x "$MARIADB/bin/mariadbd" ]; then
  echo "  already in place"
else
  fetch "$DB_NAME" "$DB_URL" "$DB_SHA"
  tar -xzf "$CACHE/$DB_NAME" -C "$TOOLS"
fi

echo
"$PHP" -v | head -1
"$BULK" -r 'echo "bulk php: gd ", extension_loaded("gd") ? "yes" : "no", ", imagick ", extension_loaded("imagick") ? "yes" : "no", PHP_EOL;'
"$MARIADB/bin/mariadb" --version
echo
echo "Next: README.md, section \"Restore the setup\"."

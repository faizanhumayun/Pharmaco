#!/usr/bin/env bash
#
# Builds the kit that is installed on a shop's computer.
#
#   shop/package.sh windows     ->  dist/pharmaco-shop-windows.zip
#   shop/package.sh windows-legacy  ->  dist/pharmaco-shop-windows7-32bit.zip
#   shop/package.sh mac         ->  dist/pharmaco-shop-mac.zip
#
# windows-legacy is for a shop whose computer has 32-bit Windows 7 and cannot be
# changed. It carries older programs that no longer get security fixes, so use
# the ordinary Windows kit wherever it runs.
#
# Run on a developer's machine, from the project folder. The kit holds the
# application with everything it needs already inside it (PHP packages, the
# built screens), so the shop's computer needs no composer, no Node and no
# git. The Windows kit also carries PHP and MariaDB themselves, so it installs
# with no internet at all.
#
set -euo pipefail

OS="${1:-}"
LEGACY=""
NAME="pharmaco-shop-$OS"
case "$OS" in
  windows|mac) ;;
  windows-legacy) LEGACY=1; OS="windows"; NAME="pharmaco-shop-windows7-32bit" ;;
  *) echo "usage: shop/package.sh windows|windows-legacy|mac" >&2; exit 1 ;;
esac

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$ROOT/dist"
KIT="$DIST/$NAME"
CACHE="$DIST/cache"

# The programs the Windows kit carries. Change the versions here.
PHP_ZIP_URL="https://windows.php.net/downloads/releases/latest/php-8.4-nts-Win32-vs17-x64-latest.zip"
MARIADB_VERSION="11.4.5"
MARIADB_ZIP_URL="https://archive.mariadb.org/mariadb-$MARIADB_VERSION/winx64-packages/mariadb-$MARIADB_VERSION-winx64.zip"
MARIADB_ARCH="winx64"
VCREDIST_URL="https://aka.ms/vs/17/release/vc_redist.x64.exe"
VCREDIST="vc_redist.x64.exe"
PHP_CACHED="php-win.zip"
MARIADB_CACHED="mariadb-$MARIADB_VERSION-win.zip"

# The last ones that run on 32-bit Windows 7. Do not raise them: PHP 8.3
# needs Windows 8, and so does the 32-bit MariaDB 10.5 (its server.dll asks for
# WaitOnAddress, which Windows 7 does not have).
if [[ -n "$LEGACY" ]]; then
  LEGACY_PHP="8.2.36"
  PHP_ZIP_URL="https://windows.php.net/downloads/releases/archives/php-$LEGACY_PHP-nts-Win32-vs16-x86.zip"
  PHP_CACHED="php-$LEGACY_PHP-win32-x86.zip"
  MARIADB_VERSION="10.4.22"
  MARIADB_ARCH="win32"
  MARIADB_ZIP_URL="https://archive.mariadb.org/mariadb-$MARIADB_VERSION/win32-packages/mariadb-$MARIADB_VERSION-win32.zip"
  MARIADB_CACHED="mariadb-$MARIADB_VERSION-win32.zip"
  VCREDIST_URL="https://aka.ms/vs/16/release/vc_redist.x86.exe"
  VCREDIST="vc_redist.x86.exe"
fi
# The certificates PHP checks a secure site against. PHP on Windows carries
# none of its own, and without them it cannot send the books to the platform.
CACERT_URL="https://curl.se/ca/cacert.pem"

echo "==> Building the screens"
(cd "$ROOT" && npm run build >/dev/null)

echo "==> Copying the application"
rm -rf "$KIT"
mkdir -p "$KIT/app" "$CACHE"

rsync -a "$ROOT/" "$KIT/app/" \
  --exclude '.git' --exclude '.github' --exclude '.idea' --exclude '.claude' --exclude 'node_modules' \
  --exclude 'dist' --exclude 'tests' --exclude 'vendor' --exclude 'shop' \
  --exclude '.env' --exclude '.env.*' --exclude '/storage' --exclude 'public/hot' --exclude 'public/__shots' \
  --exclude 'docs/mockups' --exclude '/marketing' --exclude '.phpunit*' --exclude '*.mdb' --exclude '.DS_Store'
cp "$ROOT/.env.example" "$KIT/app/.env.example"

# An empty storage folder in the shape the application expects.
for dir in app/private app/public framework/cache/data framework/sessions framework/views logs; do
  mkdir -p "$KIT/app/storage/$dir"
done

echo "==> Installing PHP packages (without the development ones)"
if [[ -n "$LEGACY" ]]; then
  # The permission package is the only one that needs a newer PHP. Its version 6
  # does the same for this application; everything else stays as locked. Changed
  # in the kit's own copy, never in the project.
  # The development ones are never in a kit, but Composer would still count them.
  (cd "$KIT/app" \
    && php -r '$c = json_decode(file_get_contents("composer.json")); unset($c->{"require-dev"}); file_put_contents("composer.json", json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));' \
    && composer config platform.php "$LEGACY_PHP" \
    && composer require "spatie/laravel-permission:^6.25" --no-update --no-interaction --quiet \
    && composer update spatie/laravel-permission --no-dev --optimize-autoloader --no-interaction --no-progress --quiet)
else
  (cd "$KIT/app" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet)
fi

cp "$ROOT/shop/set-env.php" "$KIT/set-env.php"
# A short step-by-step guide for the kit's own system when there is one,
# with the full guide beside it.
if [[ -f "$ROOT/shop/$OS/READ ME FIRST.txt" ]]; then
  cp "$ROOT/docs/shop-computer.md" "$KIT/Full guide.md"
else
  cp "$ROOT/docs/shop-computer.md" "$KIT/READ ME FIRST.md"
fi
date -u +"%Y-%m-%d %H:%M UTC" > "$KIT/app/storage/app/kit-built.txt"

if [[ "$OS" == "windows" ]]; then
  fetch() { [[ -s "$CACHE/$2" ]] || { echo "==> Downloading $2"; curl -fL --retry 3 -A "Mozilla/5.0" -o "$CACHE/$2" "$1"; }; }

  fetch "$PHP_ZIP_URL" "$PHP_CACHED"
  fetch "$MARIADB_ZIP_URL" "$MARIADB_CACHED"
  fetch "$VCREDIST_URL" "$VCREDIST"
  fetch "$CACERT_URL" "cacert.pem"

  echo "==> Adding PHP and MariaDB for Windows"
  mkdir -p "$KIT/runtime/php" "$KIT/runtime"
  unzip -q "$CACHE/$PHP_CACHED" -d "$KIT/runtime/php"
  unzip -q "$CACHE/$MARIADB_CACHED" -d "$KIT/runtime"
  mv "$KIT/runtime/mariadb-$MARIADB_VERSION-$MARIADB_ARCH" "$KIT/runtime/mariadb"
  # Not needed to run it, and most of its size.
  rm -rf "$KIT/runtime/mariadb/mysql-test" "$KIT/runtime/mariadb/sql-bench" "$KIT/runtime/mariadb/include" "$KIT/runtime/mariadb/lib/"*.pdb "$KIT/runtime/mariadb/bin/"*.pdb 2>/dev/null || true
  # Microsoft's runtime installer puts Windows 7's own ones in place.
  if [[ -n "$LEGACY" ]]; then rm -f "$KIT/runtime/mariadb/bin/"[Aa][Pp][Ii]-[Mm][Ss]-*.dll "$KIT/runtime/mariadb/bin/ucrtbase.dll"; fi
  cp "$CACHE/$VCREDIST" "$KIT/runtime/$VCREDIST"
  cp "$CACHE/cacert.pem" "$KIT/runtime/cacert.pem"

  cp "$ROOT/shop/windows/"* "$KIT/"
  if [[ -n "$LEGACY" ]]; then cp "$ROOT/shop/windows-legacy/"* "$KIT/"; fi
else
  cp "$ROOT/shop/mac/"* "$KIT/"
  chmod +x "$KIT/"*.command
fi

echo "==> Zipping"
(cd "$DIST" && rm -f "$NAME.zip" && zip -qr "$NAME.zip" "$NAME")

echo
echo "Done: $DIST/$NAME.zip ($(du -h "$DIST/$NAME.zip" | cut -f1))"

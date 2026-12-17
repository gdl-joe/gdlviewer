#!/bin/bash
# Static PHP for the desktop app and the VS Code extension (static-php-cli, MIT; dl.static-php.dev), downloaded once
# into desktop/php-dist/<os>-<arch>/ — mac-arm64, mac-x64, win-x64. Contains json, SimpleXML, mbstring, ctype, zlib, zip.
#
#   deploy-config/fetch-php.sh mac|win
set -euo pipefail
DIST="$(cd "$(dirname "$0")/.." && pwd)/desktop/php-dist"
PHP_MAC="8.4.23"
PHP_WIN="8.4.20"
fetch() { # url, folder
  local url="$1" dir="$DIST/$2"
  [[ -x "$dir/php" || -f "$dir/php.exe" ]] && return
  mkdir -p "$dir"
  local file="$DIST/$(basename "$url")"
  [[ -f "$file" ]] || curl -fL --retry 3 -o "$file" "$url"
  case "$file" in
    *.tar.gz) tar -xzf "$file" -C "$dir" ;;
    *.zip) unzip -oq "$file" -d "$dir" ;;
  esac
}
case "${1:-mac}" in
  mac)
    fetch "https://dl.static-php.dev/static-php-cli/common/php-$PHP_MAC-cli-macos-aarch64.tar.gz" mac-arm64
    fetch "https://dl.static-php.dev/static-php-cli/common/php-$PHP_MAC-cli-macos-x86_64.tar.gz" mac-x64 ;;
  win)
    fetch "https://dl.static-php.dev/static-php-cli/windows/spc-max/php-$PHP_WIN-cli-win.zip" win-x64 ;;
esac

#!/bin/bash
# Self-contained VS Code extension: one package per platform with the viewer (server + interface) and a static PHP —
# no Herd, no project folder on the user's computer.
#
#   vscode-extension/build-standalone.sh        → gdl-web-viewer-darwin-arm64-<v>.vsix, -darwin-x64-, -win32-x64-
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/.." && pwd)"
"$ROOT/deploy-config/fetch-php.sh" mac
"$ROOT/deploy-config/fetch-php.sh" win
"$ROOT/deploy-config/assemble-app-server.sh" "$HERE/server-bundle"
cd "$HERE"
npm run build
VERSION="$(node -p 'require("./package.json").version')"
mkdir -p release
cp "$ROOT/LICENSE" "$ROOT/NOTICE.md" "$ROOT/GRAPHISOFT-PUBLIC-PERMISSIONS.pdf" "$HERE/"
cleanup() { rm -rf "$HERE/php" "$HERE/LICENSE" "$HERE/NOTICE.md" "$HERE/GRAPHISOFT-PUBLIC-PERMISSIONS.pdf"; }
trap cleanup EXIT
for t in darwin-arm64:mac-arm64 darwin-x64:mac-x64 win32-x64:win-x64; do
  target="${t%%:*}" php="${t##*:}"
  rm -rf php && mkdir php && cp -R "$ROOT/desktop/php-dist/$php/." php/ && cp "$ROOT/deploy-config/licenses/LICENSE-PHP.txt" php/
  npx vsce package --no-dependencies --target "$target" --out "release/gdl-web-viewer-$target-$VERSION.vsix"
done
rm -rf server-bundle
ls -la release

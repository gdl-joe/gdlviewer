#!/bin/bash
# The viewer as it runs on the user's computer, for the desktop app (desktop/build.sh) and the VS Code extension
# (vscode-extension/build-standalone.sh):  <out>/server/{src,resources,vendor,public/api.php,bin/dev-router.php,
# storage}  and  <out>/client/dist  — the router finds the interface at ../../client/dist.
# With the Archicad 27 attributes (resources/attributes-ac27.json) and their textures (public/textures), used with
# Graphisoft's permission; without libraries, config.json, tests and development tools. Storage and config come
# from GDLWEB_STORAGE/GDLWEB_CONFIG.
#
#   deploy-config/assemble-app-server.sh <out>
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="${1:?Zielordner fehlt}"
(cd "$ROOT/client" && npm run build >/dev/null)
rm -rf "$OUT"
mkdir -p "$OUT/server/public" "$OUT/server/bin" "$OUT/server/storage" "$OUT/client"
cp -R "$ROOT/server/src" "$ROOT/server/resources" "$OUT/server/"
cp "$ROOT/server/public/api.php" "$OUT/server/public/"
cp -R "$ROOT/server/public/textures" "$OUT/server/public/textures"
cp "$ROOT/server/bin/dev-router.php" "$ROOT/server/bin/sync-sources.php" "$ROOT/server/bin/import-textures.php" "$OUT/server/bin/"
mkdir -p "$OUT/server/storage/attributes"
cp -R "$ROOT/client/dist" "$OUT/client/dist"
echo '{ "upload": false }' > "$OUT/server/resources/features.json"
cp "$ROOT/server/composer.json" "$OUT/server/"
composer dump-autoload --no-dev --optimize --working-dir="$OUT/server" --quiet
rm "$OUT/server/composer.json"
find "$OUT" -name '.DS_Store' -delete
find "$OUT" -mindepth 1 -name '.*' -prune -exec rm -rf {} +

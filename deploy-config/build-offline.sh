#!/bin/bash
# Builds the offline package (own computer, Herd or MAMP) into deploy/offline/GDL-Web-Viewer-<version>-offline.zip:
# everything already built — the user only needs PHP 8.3, no Composer, no Node.js, no internet.
#
#   deploy-config/build-offline.sh
#
# Layout (as in the project, so server/public/index.php finds client/dist):
#   server/   public/ (index.php, api.php, .htaccess), src/, resources/, vendor/ (autoloader only),
#             bin/ (sync-sources, import-library), config.example.json, storage/ (attribute table, empty folders)
#   client/dist/   the built interface with the user manuals (handbuch/)
#   handbuch/      both manuals as PDF
#   INSTALLATION.md
#
# With the Archicad 27 attributes and textures (Graphisoft's permission).
# Left out: the user's own config.json and libraries, tests, development tools.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
VERSION="$(php -r 'require $argv[1]; echo GdlWeb\Version::VERSION;' "$ROOT/server/vendor/autoload.php")"
NAME="GDL-Web-Viewer-$VERSION"
WORK="$ROOT/deploy/offline/$NAME"
ZIP="$ROOT/deploy/offline/$NAME-offline.zip"

rm -rf "$WORK" "$ZIP"
mkdir -p "$WORK/server/bin" "$WORK/server/public" "$WORK/client" "$WORK/handbuch"

(cd "$ROOT/client" && npm run build >/dev/null)
cp -R "$ROOT/client/dist" "$WORK/client/dist"

S="$ROOT/server"
cp -R "$S/src" "$S/resources" "$WORK/server/"
cp "$S/public/index.php" "$S/public/api.php" "$S/public/.htaccess" "$WORK/server/public/"
cp -R "$S/public/textures" "$WORK/server/public/textures"
cp "$S/bin/sync-sources.php" "$S/bin/import-library.php" "$WORK/server/bin/"
cp "$S/composer.json" "$S/config.example.json" "$WORK/server/"
echo '{ "upload": false }' > "$WORK/server/resources/features.json"
mkdir -p "$WORK/server/storage/objects" "$WORK/server/storage/attributes"

# autoloader without development packages (no runtime packages are needed)
composer dump-autoload --no-dev --optimize --working-dir="$WORK/server" --quiet

for f in GDL-Web-Viewer_Anwender_Handbuch_DE GDL-Web-Viewer_User_Manual_EN GDL-Web-Viewer_Handbuch_DE GDL-Web-Viewer_Manual_EN; do
  cp "$ROOT/04_documentation/Handbuch/$f.pdf" "$WORK/handbuch/"
done
cp "$ROOT/deploy-config/offline-INSTALLATION.md" "$WORK/INSTALLATION.md"
cp "$ROOT/LICENSE" "$ROOT/NOTICE.md" "$ROOT/GRAPHISOFT-PUBLIC-PERMISSIONS.pdf" "$WORK/"

find "$WORK" -name '.DS_Store' -delete
# self-check: no personal configuration, no libraries, no paths of the build computer
if [[ -e "$WORK/server/config.json" ]] || ls "$WORK/server/storage/objects" | grep -q .; then
  echo "FEHLER: config.json oder Bibliotheken im Paket" >&2; exit 1
fi
if grep -rl "$HOME" "$WORK/server/src" "$WORK/server/public" "$WORK/server/vendor" "$WORK/server/resources" | grep -q .; then
  echo "FEHLER: Pfad des Bau-Rechners im Paket:" >&2; grep -rl "$HOME" "$WORK/server" >&2; exit 1
fi

(cd "$ROOT/deploy/offline" && zip -qr -X "$ZIP" "$NAME" -x '*.DS_Store')
echo "Paket: $ZIP ($(du -h "$ZIP" | cut -f1))"

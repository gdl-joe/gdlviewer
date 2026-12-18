#!/bin/bash
# Builds the upload package into deploy/<package>/ — name and the sites that may embed the viewer come
# from server/config.json ("package", "embed"; see config.example.json)
#
#   deploy-config/build-viewer.sh [--mit-texturen] [--mit-upload]
#   deploy-config/build-viewer.sh --fuer-tester   → deploy/GDL-Web-Viewer-<version>-web.zip, for download: the same web package
#       without the libraries, the attribute table of Archicad, the own embedding sites and admin password, with an empty bibliothek/,
#       bin/admin-password.php, bin/import-attributes.php, INSTALLATION.md (deploy-config/tester-INSTALLATION.md), LICENSE, NOTICE.md, GRAPHISOFT-PUBLIC-PERMISSIONS.pdf, manuals
#
# Layout (the subdomain's document root must point to public/):
#   public/      index.html, assets/, api.php, .htaccess (+ textures/ with --mit-texturen)
#   src/ resources/ vendor/ storage/   outside the web root, each with "Require all denied"
#
# Graphisoft textures are left out by default until the licence question is answered.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
# another configuration, e.g. the demo of gdlviewer.com: GDLWEB_CONFIG="$PWD/deploy-config/gdlviewer.com.json"
if [[ -n "${GDLWEB_CONFIG:-}" && ! -f "$GDLWEB_CONFIG" ]]; then
  echo "FEHLER: GDLWEB_CONFIG nicht gefunden: $GDLWEB_CONFIG" >&2; exit 1
fi
setting() { php -r 'require $argv[1]; echo GdlWeb\Settings::'"$1"';' "$ROOT/server/vendor/autoload.php"; }
OUT="$ROOT/deploy/$(setting 'package()')"
# frame-ancestors: " https://a.de https://*.a.de" (empty: only the viewer's own site)
EMBED="$(setting 'frameAncestors()')"
# the Archicad 27 textures belong to the viewer (Graphisoft's permission); --mit-texturen is still accepted
TEXTURES=1
UPLOAD=false
TESTER=0
for a in "$@"; do
  [[ "$a" == "--mit-texturen" ]] && TEXTURES=1
  [[ "$a" == "--mit-upload" ]] && UPLOAD=true
  [[ "$a" == "--fuer-tester" ]] && TESTER=1
done
if [[ $TESTER == 1 ]]; then
  VERSION="$(php -r 'require $argv[1]; echo GdlWeb\Version::VERSION;' "$ROOT/server/vendor/autoload.php")"
  OUT="$ROOT/deploy/GDL-Web-Viewer-$VERSION-web"
  EMBED=""
fi

rm -rf "$OUT"
mkdir -p "$OUT/public" "$OUT/storage/ratelimit" "$OUT/storage/cache"

(cd "$ROOT/client" && npm run build >/dev/null)
cp -R "$ROOT/client/dist/." "$OUT/public/"
cp "$ROOT/server/public/api.php" "$OUT/public/"
sed "s#__EMBED__#${EMBED}#" "$ROOT/deploy-config/public.htaccess" > "$OUT/public/.htaccess"
cp -R "$ROOT/server/public/textures" "$OUT/public/textures"

cp -R "$ROOT/server/src" "$ROOT/server/resources" "$OUT/"
# folder upload (standalone use) only when asked for; on the server the imported storage is the source
echo "{ \"upload\": $UPLOAD }" > "$OUT/resources/features.json"
# config.json of the server: no sources (the imported storage is the source), the sites that may embed, and from
# the local config.json "live" the admin password (php bin/admin-password.php) — bibliothek/ on the server
# (the admin's collections) is not part of the package and must survive every update
php -r 'require $argv[1]; $l = GdlWeb\Settings::all()["live"] ?? []; $c = ["upload" => $argv[2] === "true", "autoSync" => 0, "sources" => [], "embed" => $argv[3] === "1" ? [] : GdlWeb\Settings::embed()];
  if ($argv[3] !== "1" && is_array($l) && is_array($l["admin"] ?? null)) { $c["admin"] = $l["admin"]; }
  echo json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";' "$ROOT/server/vendor/autoload.php" "$UPLOAD" "$TESTER" > "$OUT/config.json"
if [[ $TESTER == 1 ]]; then
  # testers: no libraries — their own collections go into bibliothek/ (FTP), read on the next visit
  mkdir -p "$OUT/storage/objects" "$OUT/storage/libraries" "$OUT/bibliothek" "$OUT/bin"
  mkdir -p "$OUT/storage/attributes"
  cp "$ROOT/server/bin/admin-password.php" "$ROOT/server/bin/import-attributes.php" "$OUT/bin/"
else
  for d in objects libraries attributes; do
    cp -R "$ROOT/server/storage/$d" "$OUT/storage/$d"
  done
fi
find "$OUT/storage" -name '.gitkeep' -delete
# where an object was imported from is local information: not on the server
php -r 'foreach (array_merge(glob($argv[1] . "/objects/*/meta.json") ?: [], glob($argv[1] . "/libraries/*/library.json") ?: []) as $f) {
    $j = json_decode((string) file_get_contents($f), true);
    if (is_array($j) && isset($j["source"])) { $j["source"] = ""; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"); }
  }' "$OUT/storage"
find "$OUT" -name '.DS_Store' -delete
find "$OUT" -mindepth 1 -name '.*' ! -name '.htaccess' -prune -exec rm -rf {} +

# production autoloader (no runtime packages, no dev tools)
cp "$ROOT/server/composer.json" "$OUT/"
composer dump-autoload --no-dev --optimize --working-dir="$OUT" --quiet
rm "$OUT/composer.json"

# not in the package root: Apache applies .htaccess files of parent folders too, a "Require all
# denied" there would also lock public/ (403 for the whole site, happened 2026-10-08)
for d in "$OUT/src" "$OUT/resources" "$OUT/storage" "$OUT/vendor" "$OUT/bibliothek" "$OUT/bin"; do
  [[ -d "$d" ]] && cp "$ROOT/deploy-config/deny.htaccess" "$d/.htaccess"
done

# self-check: no path of this computer in the package
if grep -rlI "$HOME\|/$(id -un)/\|-$(id -un)-" "$OUT" | grep -q .; then
  echo "FEHLER: Pfad des Bau-Rechners im Paket" >&2; grep -rlI "$HOME\|/$(id -un)/\|-$(id -un)-" "$OUT" >&2; exit 1
fi
# self-check: no GDL source, no server code inside the web root
if find "$OUT/public" \( -name '*.gdl' -o -name 'Parameters.xml' -o -name '*.gsm' -o -name 'meta.json' \) | grep -q .; then
  echo "FEHLER: Quelltext im Webroot" >&2; exit 1
fi
if [[ $TESTER == 1 ]]; then
  if ls "$OUT/storage/objects" "$OUT/storage/libraries" "$OUT/storage/attributes" "$OUT/bibliothek" | grep -v '^$' | grep -qv ':$'; then
    echo "FEHLER: Objekte oder Attribute im Download-Paket" >&2; exit 1
  fi
  if grep -rl "$HOME" "$OUT" | grep -q . || ! grep -q '"embed": \[\]' "$OUT/config.json" || grep -q "frame-ancestors 'self' " "$OUT/public/.htaccess"; then
    echo "FEHLER: Pfad oder Domain des Bau-Rechners im Download-Paket" >&2; exit 1
  fi
  cp "$ROOT/deploy-config/tester-INSTALLATION.md" "$OUT/INSTALLATION.md"
  cp "$ROOT/LICENSE" "$ROOT/NOTICE.md" "$ROOT/GRAPHISOFT-PUBLIC-PERMISSIONS.pdf" "$OUT/"
  mkdir -p "$OUT/handbuch"
  for f in GDL-Web-Viewer_Anwender_Handbuch_DE GDL-Web-Viewer_User_Manual_EN GDL-Web-Viewer_Handbuch_DE GDL-Web-Viewer_Manual_EN; do
    cp "$ROOT/04_documentation/Handbuch/$f.pdf" "$OUT/handbuch/"
  done
  rm -f "$OUT.zip"
  (cd "$(dirname "$OUT")" && zip -qr -X "$OUT.zip" "$(basename "$OUT")" -x '*.DS_Store')
  echo "Download-Paket: $OUT.zip ($(du -h "$OUT.zip" | cut -f1))"
fi
echo "Paket: $OUT"
echo "  Objekte:  $(ls "$OUT/storage/objects" | wc -l | tr -d ' ')   Texturen: $([[ $TEXTURES == 1 ]] && echo ja || echo nein)   Ordner-Upload: $([[ $UPLOAD == true ]] && echo an || echo aus)"
echo "  Einbetten erlaubt: 'self'${EMBED}"
echo "  Verwaltung (admin.html): $(grep -q '"admin"' "$OUT/config.json" && echo 'mit Passwort' || echo 'aus – kein Passwort in config.json "live"')"
echo "  Größe:    $(du -sh "$OUT" | cut -f1)"

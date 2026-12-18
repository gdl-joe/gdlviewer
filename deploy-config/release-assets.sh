#!/bin/bash
# Collects the built packages for a GitHub release under fixed names (without version) in deploy/release-<version>/:
# gdlviewer.com links to …/releases/latest/download/<name>, so these names must never change.
#
#   deploy-config/release-assets.sh      after desktop/build.sh mac --signiert, desktop/build.sh win
#                                        and vscode-extension/build-standalone.sh
#
# Stops when a package is missing, a VSIX contains something private or a DMG is not signed and notarized.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
V="$(node -p 'require(process.argv[1]).version' "$ROOT/desktop/package.json")"
OUT="$ROOT/deploy/release-$V"
D="$ROOT/desktop/release" X="$ROOT/vscode-extension/release"
PAIRS=(
  "$D/GDL-Viewer-$V-mac-arm64.dmg|GDL-Viewer-mac-arm64.dmg"
  "$D/GDL-Viewer-$V-mac-x64.dmg|GDL-Viewer-mac-x64.dmg"
  "$D/GDL-Viewer-$V-win-x64-setup.exe|GDL-Viewer-win-x64-setup.exe"
  "$X/gdl-web-viewer-darwin-arm64-$V.vsix|GDL-Viewer-vscode-darwin-arm64.vsix"
  "$X/gdl-web-viewer-darwin-x64-$V.vsix|GDL-Viewer-vscode-darwin-x64.vsix"
  "$X/gdl-web-viewer-win32-x64-$V.vsix|GDL-Viewer-vscode-win32-x64.vsix"
)
bad=0
for p in "${PAIRS[@]}"; do
  f="${p%%|*}"
  if [[ ! -f "$f" ]]; then echo "FEHLT: $f" >&2; bad=1; continue; fi
  case "$f" in
    *.dmg) xcrun stapler validate "$f" >/dev/null 2>&1 || { echo "NICHT SIGNIERT/NOTARISIERT: $f" >&2; bad=1; } ;;
    *.vsix) "$ROOT/deploy-config/check-public.sh" "$f" >/dev/null 2>&1 || { echo "PRIVATE INHALTE: $f" >&2; bad=1; } ;;
  esac
done
[[ $bad == 0 ]] || { echo "Nichts zusammengestellt." >&2; exit 1; }
rm -rf "$OUT" && mkdir -p "$OUT"
for p in "${PAIRS[@]}"; do cp "${p%%|*}" "$OUT/${p##*|}"; done
(cd "$OUT" && shasum -a 256 GDL-Viewer-* > SHA256SUMS.txt && cat SHA256SUMS.txt)
echo "Release-Dateien: $OUT"

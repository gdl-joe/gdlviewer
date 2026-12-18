#!/bin/bash
# Collects the built packages for a GitHub release under fixed names (without version) in deploy/release-<version>/:
# gdlviewer.com links to …/releases/latest/download/<name>, so these names must never change.
#
#   deploy-config/release-assets.sh      after desktop/build.sh mac --signiert, desktop/build.sh win
#                                        and vscode-extension/build-standalone.sh
#
# Stops when a package is missing or contains something private (check-public.sh, also for the files inside the DMGs and
# the Windows setup), or when an app for macOS is not notarized or not signed by the developer's own team.
# The Windows setup is not signed (no certificate yet); SHA256SUMS.txt lists all packages.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
V="$(node -p 'require(process.argv[1]).version' "$ROOT/desktop/package.json")"
[[ "$V" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Ungültige Version: $V" >&2; exit 1; }
OUT="$ROOT/deploy/release-$V"
# the own team: from the Developer ID in the keychain, never written into the repo
TEAM="$(security find-identity -v -p codesigning | sed -nE 's/.*"Developer ID Application: .*\(([A-Z0-9]{10})\)".*/\1/p' | sort -u)"
[[ "$TEAM" =~ ^[A-Z0-9]{10}$ ]] || { echo "Kein eindeutiges Zertifikat „Developer ID Application“ im Schlüsselbund" >&2; exit 1; }
TMP="$(mktemp -d)"
trap 'hdiutil detach "$TMP/mnt" -quiet 2>/dev/null || true; rm -rf "$TMP"' EXIT
fail() { echo "$1" >&2; bad=1; }
# files of an installed app: the resources folder as a ZIP through the same check as a VSIX
check_resources() {
  rm -f "$TMP/app.zip"
  (cd "$1" && zip -qr0 "$TMP/app.zip" .) && "$ROOT/deploy-config/check-public.sh" "$TMP/app.zip" > "$TMP/check.log" 2>&1 \
    || { fail "PRIVATE INHALTE: $2"; grep -A3 FEHLER "$TMP/check.log" >&2 || true; }
}
check_dmg() {
  xcrun stapler validate "$1" >/dev/null 2>&1 || fail "NICHT NOTARISIERT: $1"
  mkdir -p "$TMP/mnt"
  hdiutil attach "$1" -readonly -nobrowse -quiet -mountpoint "$TMP/mnt" || { fail "NICHT LESBAR: $1"; return; }
  local app; app="$(find "$TMP/mnt" -maxdepth 1 -name '*.app')"
  if [[ ! -d "$app" ]]; then fail "NICHT GENAU EINE APP IN: $1"; else
    # not "codesign … | grep -q": grep ends at the first hit, codesign dies of the closed pipe, pipefail makes it an error
    local info; info="$(codesign -dv "$app" 2>&1)" || true
    codesign --verify --deep --strict "$app" 2>/dev/null && grep -q "^TeamIdentifier=$TEAM$" <<<"$info" || fail "NICHT MIT DEM EIGENEN ZERTIFIKAT SIGNIERT: $1"
    check_resources "$app/Contents/Resources" "$1"
  fi
  hdiutil detach "$TMP/mnt" -quiet
}
check_exe() {
  # electron-builder packs the setup from win-unpacked/ of the same run
  local dir="$D/win-unpacked"
  [[ -f "$dir/resources/app.asar" && ! "$dir/resources/app.asar" -nt "$1" ]] || { fail "win-unpacked passt nicht zu: $1"; return; }
  check_resources "$dir/resources" "$1"
}
D="$ROOT/desktop/release" X="$ROOT/vscode-extension/release"
PAIRS=(
  "$D/GDL-Viewer-$V-mac-arm64.dmg|GDL-Viewer-mac-arm64.dmg"
  "$D/GDL-Viewer-$V-mac-x64.dmg|GDL-Viewer-mac-x64.dmg"
  "$D/GDL-Viewer-$V-win-x64-setup.exe|GDL-Viewer-win-x64-setup.exe"
  "$X/gdl-viewer-darwin-arm64-$V.vsix|GDL-Viewer-vscode-darwin-arm64.vsix"
  "$X/gdl-viewer-darwin-x64-$V.vsix|GDL-Viewer-vscode-darwin-x64.vsix"
  "$X/gdl-viewer-win32-x64-$V.vsix|GDL-Viewer-vscode-win32-x64.vsix"
)
bad=0
for p in "${PAIRS[@]}"; do
  f="${p%%|*}"
  if [[ ! -f "$f" ]]; then fail "FEHLT: $f"; continue; fi
  case "$f" in
    *.dmg) check_dmg "$f" ;;
    *.exe) check_exe "$f" ;;
    *.vsix) "$ROOT/deploy-config/check-public.sh" "$f" >/dev/null 2>&1 || fail "PRIVATE INHALTE: $f" ;;
    *) fail "UNGEPRÜFT: $f" ;;
  esac
done
[[ $bad == 0 ]] || { echo "Nichts zusammengestellt." >&2; exit 1; }
rm -rf "$OUT" && mkdir -p "$OUT"
for p in "${PAIRS[@]}"; do cp "${p%%|*}" "$OUT/${p##*|}"; done
(cd "$OUT" && shasum -a 256 GDL-Viewer-* > SHA256SUMS.txt && cat SHA256SUMS.txt)
echo "Release-Dateien: $OUT"

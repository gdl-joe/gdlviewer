#!/bin/bash
# Builds the desktop app "GDL Viewer": desktop/release/GDL-Viewer-<version>-mac-<arch>.dmg or …-win-x64-setup.exe.
#
#   desktop/build.sh mac --signiert   # Apple Silicon + Intel, signed (Developer ID) and notarized — as GDL Downgrader:
#                                     # certificate in the keychain, notary profile "gdl-notary" (see its MACOS_SIGNING.md);
#                                     # run in your own terminal (keychain), notarizing may be silent for minutes
#   desktop/build.sh mac              # unsigned (own tests)
#   desktop/build.sh win              # Windows x64, built on the Mac, unsigned (no Windows certificate yet)
#
# Puts together app-server/ (server code with a production autoloader, Archicad 27 attributes and textures, built interface — no
# libraries, no config.json, no tests) and the static PHP of the target (php-dist/<os>-<arch>, from
# dl.static-php.dev, MIT; downloaded once).
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/.." && pwd)"
TARGET="${1:-mac}"
"$ROOT/deploy-config/fetch-php.sh" "$TARGET"

# interface and server code (shared with the VS Code extension)
"$ROOT/deploy-config/assemble-app-server.sh" "$HERE/app-server"

cd "$HERE"
[[ -d node_modules ]] || npm install --no-fund --no-audit
VERSION="$(node -p 'require("./package.json").version')"
if [[ "$TARGET" == mac && "${2:-}" == --signiert ]]; then
  # signed with the Developer ID of the keychain, the app notarized by electron-builder, then the DMGs as well
  export APPLE_KEYCHAIN_PROFILE=gdl-notary
  npx electron-builder --mac --publish never -c.mac.notarize=true
  for arch in arm64 x64; do
    dmg="$HERE/release/GDL-Viewer-$VERSION-mac-$arch.dmg"
    xcrun notarytool submit "$dmg" --keychain-profile gdl-notary --wait
    xcrun stapler staple "$dmg"
  done
else
  # unsigned: other computers warn on the first start
  export CSC_IDENTITY_AUTO_DISCOVERY=false
  if [[ "$TARGET" == mac ]]; then
    npx electron-builder --mac --publish never
  else
    npx electron-builder --win --publish never
  fi
fi
ls -la "$HERE/release" | grep -E '\.(dmg|exe|zip)$' || true

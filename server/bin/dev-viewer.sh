#!/bin/bash
# Local live preview for GDL development (e.g. inside VS Code's "Simple Browser").
#
#   server/bin/dev-viewer.sh [GDL folder] [port]
#
# Then open  http://127.0.0.1:8090/?src=auto  — shows the object whose sources were saved last
# and recalculates on every save. Or ?src=<object folder in 02_source> for a fixed object.
set -euo pipefail
# VS Code tasks may start without the login shell's PATH: Herd's PHP and Homebrew's npm
export PATH="$PATH:$HOME/Library/Application Support/Herd/bin:/opt/homebrew/bin:/usr/local/bin"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
ROOT="${1:-$HOME/GDL}"
PORT="${2:-8090}"
CLIENT="$HERE/../client"

# build the viewer if the build is missing or older than its sources
if [[ ! -f "$CLIENT/dist/index.html" ]] || [[ -n "$(find "$CLIENT/src" "$CLIENT/index.html" -newer "$CLIENT/dist/index.html" 2>/dev/null | head -1)" ]]; then
  echo "Baue den Viewer …"
  (cd "$CLIENT" && npm run build >/dev/null)
fi

# already running (e.g. started by the VS Code task before): nothing to do
if curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/api.php?action=health"; then
  echo "Vorschau-Server läuft bereits: http://127.0.0.1:$PORT/?src=auto"
  exit 0
fi

echo "Vorschau-Server läuft: http://127.0.0.1:$PORT/?src=auto   (Quellen: $ROOT)"
exec env GDLWEB_DEV_ROOT="$ROOT" php -S "127.0.0.1:$PORT" "$HERE/bin/dev-router.php"

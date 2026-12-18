#!/bin/bash
# What may go to GitHub: run before every commit, push and release.
#
#   deploy-config/check-public.sh                   everything Git would publish (tracked and new files)
#   deploy-config/check-public.sh <file.zip|.vsix>  the content of a download package
#
# Refuses: GDL objects and GDL code, textures, attribute files (except the Archicad 27 attributes and textures that come
# with the viewer, Graphisoft's permission of 2026-11), paths of this computer, personal data, access data,
# keys, addresses of servers and crons. Exit code 1 with the findings. The search words are written so that this
# file does not match itself.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
ME="$(id -un)"
fail=0
report() { echo "FEHLER – $1:" >&2; printf '%s\n' "$2" | sed 's/^/  /' >&2; fail=1; }

# viewer's own files that hold GDL or an attribute format although they are not objects (decided by the owner)
ALLOWED='^(server/resources/(context|opening-wall|opening-wall-2d)\.gdl|server/tests/fixtures/attributes-mini\.xml)$'
# Archicad 27 attributes and textures, with Graphisoft's permission (also inside packages, any folder above)
GRAPHISOFT='(^|/)(server/resources/attributes-ac27\.json|resources/attributes-ac27\.json|public/textures/[0-9a-f]{16}\.jpg)$'
# Schedule 1 of the signed agreement with Graphisoft, published unchanged (owner's decision, 2026-12-17): it names the
# developer with town and project e-mail. Only this exact file may carry them — its checksum is fixed here.
PERMISSIONS='(^|/)GRAPHISOFT-PUBLIC-PERMISSIONS\.pdf$'
PERMISSIONS_SHA256='58ed11ad8cbd78e639c29fbe777f8a7137f4ebc78b911eff18ed52e23f4154d3'

WORK=""
if [[ $# -gt 0 ]]; then
  WORK="$(mktemp -d "${TMPDIR:-/tmp}/check-public.XXXXXX")"
  trap 'rm -rf "$WORK"' EXIT
  unzip -q "$1" -d "$WORK" || { echo "Nicht lesbar: $1" >&2; exit 2; }
  # inside a package the GDL environment of the viewer is needed to run; only a repository leaves it to the owner
  LIST="$(cd "$WORK" && find . -type f | sed 's#^\./##')"
  BASE="$WORK"
else
  LIST="$(cd "$ROOT" && git ls-files -c -o --exclude-standard)"
  BASE="$ROOT"
fi
# the static PHP is a third-party program full of URL schemes and library texts: only searched for this computer below
PHP_BIN='(^|/)php/php(\.exe)?$'
files() { echo "$LIST" | grep -v -E '(^|/)(fonts\.css|LICENSE|LICENSE-PHP\.txt|package-lock\.json|composer\.lock)$' | grep -v -E "$PHP_BIN"; }

# ---- forbidden files
name_hits="$(echo "$LIST" | grep -i -E '\.(gsm|lcf|libpack|gdl|pln|pla|tif|tiff|docx?)$|(^|/)(Parameters|libpartdata|paramlist)\.xml$|(^|/)textures/|(^|/)storage/(objects|libraries|attributes)/[^/]+\.|(^|/)storage/objects/|(^|/)bibliothek/.|ac[0-9]{2}-standard|(^|/)\.env|\.(pem|p12|key)$|(^|/)config\.json$|(^|/)SESSION_|agreement[^/]*\.pdf$|vertrag[^/]*\.pdf$')"
name_hits="$(echo "$name_hits" | grep -v -E "$ALLOWED" | grep -v -E "$GRAPHISOFT" | grep -v -E '/resources/[a-z0-9-]+\.gdl$' | grep -v -E '^$|/\.gitkeep$')"
# a package needs its empty config.json and the lock of bibliothek/; their content is searched like every file below
[[ -n "$WORK" ]] && name_hits="$(echo "$name_hits" | grep -v -E '(^|/)config\.json$|/bibliothek/\.htaccess$')"
[[ -n "$name_hits" ]] && report 'verbotene Dateien (Objekte, GDL, Texturen, Attribute, Zugänge)' "$name_hits"

# ---- forbidden content; PDFs are compressed, so their text is read
search() { # <description> <pattern> [extra grep option]
  local hits="" f text
  while IFS= read -r f; do
    [[ -z "$f" || ! -f "$BASE/$f" ]] && continue
    [[ "$f" =~ $ALLOWED ]] && continue
    [[ "$f" =~ $GRAPHISOFT ]] && continue
    [[ "$1" == 'Vorname und Kontaktdaten' && "$f" =~ $PERMISSIONS ]] && continue
    if [[ "$f" == *.pdf ]]; then
      # read completely first: in a pipe "grep -q" ends at the first hit, and with pipefail the hit would count as none
      text="$(pdftotext "$BASE/$f" - 2>/dev/null; pdfinfo "$BASE/$f" 2>/dev/null)"
      grep -q -E ${3:-} "$2" <<<"$text" && hits+="$f"$'\n'
    else
      LC_ALL=C grep -q -a -E ${3:-} "$2" "$BASE/$f" && hits+="$f"$'\n'
    fi
  done < <(files)
  [[ -n "$hits" ]] && report "$1" "${hits%$'\n'}"
}
search 'Firmen- und Produktnamen' 'b-?pr[i]sma|fl[e]xi[-_ ](drain|stair|label|reno|urban|window|text|zone|universal)|sch[a]chtbauwerk|multif[e]nster|poly-fl[a]chdach' -i
search 'Pfade und Ordner dieses Rechners' "$HOME|/User[s]/|Users[/:\\\\]$ME|1_GDL_DEV[E]LOP|AA_AK[T]IV|GDL Web C[o]ntrol|/_conv[e]rt/"
search 'Vorname und Kontaktdaten' 'Joc[h]en|gdljo[e]|Haupts[t]r|3082[6]|5131 ?905[9]|DE18510624[9]|gi[t]@b-|2[5]@b-' -i
search 'Signatur-Kennung' 'KDXL76D8M[3]'
search 'Server, Zugänge und Crons' 'kasser[v]er|ft[p]://|sft[p]://|KAS-Log[i]n|zzyz[x][0-9]|cronj[o]b|webcr[o]n|cront[a]b|/cr[o]n/|cr[o]n\.php' -i
search 'Schlüssel und Passwörter' 'BEGIN [A-Z ]*PRIVATE K[E]Y|gh[p]_[A-Za-z0-9]{20,}|github_p[a]t_|s[k]-[A-Za-z0-9]{20,}|AK[I]A[0-9A-Z]{16}|\$2[aby]\$[0-9]{2}\$[./A-Za-z0-9]{40,}'
search 'Attributdaten aus Archicad' '<Attribut[e]File|ac27-stand[a]rd\.json"?,? *[0-9]|"penT[a]bles":.*(Archicad|AutoCAD)'

# the permissions must be exactly the published Schedule 1 (not the whole agreement under its name)
perm_hits="$(echo "$LIST" | grep -E "$PERMISSIONS" | while IFS= read -r f; do [[ "$(shasum -a 256 "$BASE/$f" | cut -d' ' -f1)" == "$PERMISSIONS_SHA256" ]] || echo "$f"; done)"
[[ -n "$perm_hits" ]] && report 'Graphisoft Public Permissions: nicht die freigegebene Fassung' "$perm_hits"

bin_hits="$(echo "$LIST" | grep -E "$PHP_BIN" | while IFS= read -r f; do LC_ALL=C grep -q -a -E "$HOME|Joc[h]en" "$BASE/$f" && echo "$f"; done)"
[[ -n "$bin_hits" ]] && report 'Pfad dieses Rechners im PHP-Programm' "$bin_hits"

[[ $fail == 1 ]] && { echo 'NICHT veröffentlichen – Funde beheben' >&2; exit 1; }
echo "Geprüft: $(echo "$LIST" | wc -l | tr -d ' ') Dateien, keine Funde"

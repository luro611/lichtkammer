#!/bin/bash
# Entfernt ältere Stände einer Paketart samt .sha256 und .sig (endgültig). Aufgerufen von den Bauskripten nach erfolgreichem Bau.
#   tools/alte-staende.sh <Ordner> <Art> <neue Version>     z. B. tools/alte-staende.sh dist lichtkammer 0.1.0-rc1
# Reihenfolge: 0.1.0-dev < 0.1.0-alpha1 < -beta1 < -rc1 < -rc2 < 0.1.0 < 0.1.1.
# Gleiche und neuere Versionen bleiben, ebenso Dateien mit anderem Namensaufbau.
set -euo pipefail
[[ $# -eq 3 ]] || { echo "Aufruf: tools/alte-staende.sh <Ordner> <Art> <Version>" >&2; exit 2; }
DIR=$1; ART=$2
RE='^([0-9]+)\.([0-9]+)\.([0-9]+)(-(dev|alpha|beta|rc)\.?([0-9]*))?$'

# Vergleichsschlüssel fester Breite; schlägt bei unbekanntem Aufbau fehl.
schluessel() {
  [[ "$1" =~ $RE ]] || return 1
  local rang=4
  case "${BASH_REMATCH[5]}" in dev) rang=0 ;; alpha) rang=1 ;; beta) rang=2 ;; rc) rang=3 ;; esac
  printf '%06d%06d%06d%d%06d' "$((10#${BASH_REMATCH[1]}))" "$((10#${BASH_REMATCH[2]}))" "$((10#${BASH_REMATCH[3]}))" "$rang" "$((10#${BASH_REMATCH[6]:-0}))"
}

NEU=$(schluessel "$3") || { echo "Hinweis: Version $3 nicht einzuordnen, alte Stände bleiben." >&2; exit 0; }
for f in "$DIR/$ART"-*.zip "$DIR/$ART"-*.zip.sha256 "$DIR/$ART"-*.zip.sig; do
  [[ -f "$f" ]] || continue
  v=${f#"$DIR/$ART-"}; v=${v%.zip*}
  k=$(schluessel "$v") || continue
  if [[ "$k" < "$NEU" ]]; then rm -f -- "$f"; echo "Alter Stand entfernt: $f" >&2; fi
done

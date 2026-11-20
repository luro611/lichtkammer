#!/bin/bash
# Prüft, ob ein Lichtkammer-Download von Lutz Rothe (luro) signiert ist.
#   tools/pruefen-signatur.sh lichtkammer-testpaket-0.1.0-rc1.zip [allowed_signers]
# Erwartet daneben die Datei <Zip>.sig. Ohne zweites Argument wird allowed_signers von lurohome.de geholt.
# Den Fingerabdruck in der Ausgabe (SHA256:…) bitte mit dem vergleichen, den Lutz dir auf einem zweiten Weg genannt hat.
set -euo pipefail
URL_SIGNERS="https://lurohome.de/lichtkammer/allowed_signers"
[[ $# -ge 1 && $# -le 2 ]] || { echo "Aufruf: $0 <Zip> [allowed_signers]" >&2; exit 2; }
ZIP=$1; SIG="$ZIP.sig"; SIGNERS=${2:-}
[[ -f "$ZIP" && -f "$SIG" ]] || { echo "Es fehlen $ZIP oder $SIG." >&2; exit 1; }
if [[ -z "$SIGNERS" ]]; then
  TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
  curl -fsSL "$URL_SIGNERS" -o "$TMP/allowed_signers"; SIGNERS="$TMP/allowed_signers"
fi
ssh-keygen -Y verify -f "$SIGNERS" -I lichtkammer-release -n lichtkammer -s "$SIG" < "$ZIP"

#!/bin/bash
# Signiert eine Datei (z. B. das Testpaket-Zip) mit dem Release-Schlüssel und prüft die Signatur gleich selbst.
#   tools/signieren.sh dist/lichtkammer-testpaket-0.1.0-rc1.zip   → schreibt dist/…zip.sig
# Schlüssel: ~/.ssh/lichtkammer-signatur (privat) und ….pub. Anderer Pfad: LK_SIGNATUR_SCHLUESSEL=/pfad/zum/schluessel
# Das Skript legt nie einen Schlüssel an und kennt kein Passwort: ssh-keygen fragt die Passphrase selbst ab
# (oder nimmt sie aus dem ssh-agent). Anleitung zum Anlegen: docs/betrieb/Signatur-Schluessel.md
# Format: SSH-Signatur, Namespace "lichtkammer", Kennung "lichtkammer-release".
set -euo pipefail

NAMESPACE="lichtkammer"
KENNUNG="lichtkammer-release"
KEY="${LK_SIGNATUR_SCHLUESSEL:-$HOME/.ssh/lichtkammer-signatur}"

[[ $# -eq 1 ]] || { echo "Aufruf: tools/signieren.sh <Datei>" >&2; exit 2; }
FILE=$1
[[ -f "$FILE" ]] || { echo "Abbruch: $FILE gibt es nicht." >&2; exit 1; }
[[ -f "$KEY" ]] || { echo "Abbruch: Privater Schlüssel $KEY fehlt. Anlegen: siehe docs/betrieb/Signatur-Schluessel.md (das Skript legt keinen an)." >&2; exit 1; }
[[ -f "$KEY.pub" ]] || { echo "Abbruch: Öffentlicher Schlüssel $KEY.pub fehlt (ssh-keygen -y -f \"$KEY\" > \"$KEY.pub\")." >&2; exit 1; }
command -v ssh-keygen >/dev/null || { echo "Abbruch: ssh-keygen fehlt." >&2; exit 1; }

rm -f "$FILE.sig"
echo "== Signieren (die Passphrase fragt ssh-keygen ab)"
ssh-keygen -Y sign -f "$KEY" -n "$NAMESPACE" "$FILE"
[[ -f "$FILE.sig" ]] || { echo "Abbruch: Keine Signatur entstanden." >&2; exit 1; }

echo "== Selbstprüfung"
TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
# allowed_signers aus dem öffentlichen Schlüssel (Typ und Schlüsseltext, ohne Kommentar)
echo "$KENNUNG namespaces=\"$NAMESPACE\" $(cut -d' ' -f1,2 "$KEY.pub")" > "$TMP/allowed_signers"
ssh-keygen -Y verify -f "$TMP/allowed_signers" -I "$KENNUNG" -n "$NAMESPACE" -s "$FILE.sig" < "$FILE" \
  || { echo "Abbruch: Die frisch erzeugte Signatur besteht die Prüfung nicht." >&2; rm -f "$FILE.sig"; exit 1; }

echo
echo "Fertig: $FILE.sig"
echo "Hochladen (lurohome.de/lichtkammer/download/): $(basename "$FILE"), $(basename "$FILE").sha256, $(basename "$FILE").sig"
echo "Die Zeile für allowed_signers (öffentlich, einmalig):"
cat "$TMP/allowed_signers"

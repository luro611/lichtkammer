#!/bin/bash
# Update-Pakete: Schlüssel erzeugen, Manifest bauen, Paket signieren (Entwurf 15, Abschnitt 10; Anleitung docs/betrieb/Update-Schluessel.md).
#   tools/release-sign.sh keygen release lk-release-1
#   tools/release-sign.sh manifest <Paketordner> <ISO-Zeit>
#   tools/release-sign.sh sign dist/lichtkammer-<Version>.zip --key ~/.lichtkammer-update/lk-release-1.key
# Nutzt php, falls vorhanden, sonst Docker (Image lichtkammer-test, siehe tests/Dockerfile). Schlüssel liegen unter
# ~/.lichtkammer-update (oder $LK_SIGN_DIR), nie im Repository; die Passphrase wird verdeckt abgefragt.
set -euo pipefail
cd "$(dirname "$0")/.."
if command -v php >/dev/null 2>&1; then
  exec php tools/release-sign.php "$@"
fi
command -v docker >/dev/null || { echo "Abbruch: weder php noch docker gefunden." >&2; exit 1; }
KD="${LK_SIGN_DIR:-$HOME/.lichtkammer-update}"
mkdir -p "$KD" && chmod 700 "$KD"
exec docker run --rm $([ -t 0 ] && echo -it || echo -i) -v "$PWD":/app -w /app -v "$KD":"$KD" -e LK_SIGN_DIR="$KD" -e HOME="$HOME" \
  -v "$PWD/dist":/app/dist lichtkammer-test php tools/release-sign.php "$@"

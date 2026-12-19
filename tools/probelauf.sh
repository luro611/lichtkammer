#!/bin/bash
# Probelauf „Update im Admin“: führt die Schritte 0 bis 3 und 5 aus docs/betrieb/Update-Probelauf.md aus.
# Lutz tippt nur Passphrasen (im Terminal) und klickt später im Browser. Nichts wird hochgeladen oder gepusht.
#   tools/probelauf.sh schluessel   Zweig anlegen, beide Schlüssel erzeugen, öffentliche Teile eintragen, Tests, Commit
#   tools/probelauf.sh bau100       Ausgangsstand 1.0.0 bauen und signieren (dist/vorgaenger-1.0.0.zip)
#   tools/probelauf.sh bau101       Testbau 1.0.1 (mit Kernänderung) bauen und mit beiden Schlüsseln signieren
#   tools/probelauf.sh ende         zurück auf main, Testzweig verwerfen, dist aufräumen (Schlüssel bleiben)
set -euo pipefail
cd "$(dirname "$0")/.."
KD="${LK_SIGN_DIR:-$HOME/.lichtkammer-update}"
ZWEIG=probe/update-probelauf
R=lk-release-1; W=lk-wurzel-1
fehler() { echo "Abbruch: $*" >&2; exit 1; }
tests() { docker run --rm -v "$PWD":/app -w /app lichtkammer-test php tests/run.php | tail -3; }
branch() { [[ "$(git branch --show-current)" == "$ZWEIG" ]] || fehler "Erst 'tools/probelauf.sh schluessel' (Zweig $ZWEIG)."; }
sauber() { [[ -z "$(git status --porcelain)" ]] || fehler "Es gibt nicht committete Änderungen:\n$(git status --short)"; }

case "${1:-}" in
schluessel)
  [[ "$(git branch --show-current)" == main ]] || fehler "Bitte auf main starten."
  sauber
  docker image inspect lichtkammer-test >/dev/null 2>&1 || docker build -q -t lichtkammer-test -f tests/Dockerfile tests
  [[ ! -e "$KD/$R.key" && ! -e "$KD/$W.key" ]] || fehler "Schlüssel $R/$W gibt es schon in $KD."
  git switch -c "$ZWEIG"
  echo; echo "== 1/2 Release-Schlüssel: neue Passphrase (mind. 12 Zeichen) zweimal eingeben, in den Passwort-Manager legen."
  OUT_R=$(tools/release-sign.sh keygen release "$R" | tee /dev/tty)
  echo; echo "== 2/2 Wurzelschlüssel: eine ANDERE Passphrase."
  OUT_W=$(tools/release-sign.sh keygen root "$W" | tee /dev/tty)
  PKR=$(printf '%s' "$OUT_R" | grep -oE "'$R' => '[^']+'" | sed -E "s/.*=> '([^']+)'/\1/")
  PKW=$(printf '%s' "$OUT_W" | grep -oE "'$W' => '[^']+'" | sed -E "s/.*=> '([^']+)'/\1/")
  [[ -n "$PKR" && -n "$PKW" ]] || fehler "Öffentliche Teile nicht gefunden."
  python3 - "$PKR" "$PKW" "$R" "$W" <<'PY'
import sys,re
pr,pw,r,w=sys.argv[1:]
p='app/src/Update/PublicKey.php'; s=open(p).read()
s=s.replace("'platzhalter-release' => 'PLATZHALTER_RELEASE'",f"'{r}' => '{pr}'").replace("'platzhalter-wurzel' => 'PLATZHALTER_WURZEL'",f"'{w}' => '{pw}'")
open(p,'w').write(s)
m='tools/release-manifest.json'; s=open(m).read().replace('platzhalter-release',r); open(m,'w').write(s)
PY
  tests
  git add app/src/Update/PublicKey.php tools/release-manifest.json
  git commit -q -m "Probelauf: echte öffentliche Schlüssel (nur Testzweig, nie pushen)"
  echo "Fertig. Weiter: tools/probelauf.sh bau100" ;;
bau100)
  branch; sauber
  [[ -d dist-alt ]] || { [[ -d dist ]] && mv dist dist-alt || true; }
  tools/release-zip.sh --pruefen
  echo "== Passphrase des Release-Schlüssels:"
  tools/release-sign.sh sign dist/lichtkammer-1.0.0.zip --key "$KD/$R.key"
  cp dist/lichtkammer-1.0.0.zip dist/vorgaenger-1.0.0.zip
  echo "Fertig: dist/lichtkammer-1.0.0.zip (zum Hochladen per FTP, Schritt 4) und dist/vorgaenger-1.0.0.zip." ;;
bau101)
  branch; sauber
  [[ -f dist/vorgaenger-1.0.0.zip ]] || fehler "Erst bau100."
  sed -i '' "s/VERSION = '1.0.0'/VERSION = '1.0.1'/" app/src/Config.php
  grep -q "VERSION = '1.0.1'" app/src/Config.php || fehler "Version in Config.php nicht gesetzt."
  printf '\n// Probelauf 1.0.1: Kernänderung, damit die Wurzelsignatur gebraucht wird.\n' >> app/src/Update/Version.php
  tests
  git commit -qam "Probelauf: Testbau 1.0.1 (nur Testzweig, nie pushen)"
  tools/release-zip.sh --pruefen
  echo "== Gegenprobe: ohne Wurzelschlüssel muss das hier mit root_signatur_fehlt abbrechen (Release-Passphrase)."
  tools/release-sign.sh sign dist/lichtkammer-1.0.1.zip --key "$KD/$R.key" --vorgaenger dist/vorgaenger-1.0.0.zip || echo "(erwarteter Abbruch)"
  echo "== Jetzt richtig: erst Passphrase Release-Schlüssel, dann die des Wurzelschlüssels."
  tools/release-sign.sh sign dist/lichtkammer-1.0.1.zip --key "$KD/$R.key" --root-key "$KD/$W.key" --vorgaenger dist/vorgaenger-1.0.0.zip
  echo "Fertig: dist/lichtkammer-1.0.1.zip (im Admin hochladen, Schritt 6)." ;;
ende)
  git switch main && git branch -D "$ZWEIG"
  rm -rf dist; [[ -d dist-alt ]] && mv dist-alt dist || true
  docker builder prune -af >/dev/null; docker image prune -af >/dev/null
  echo "Aufgeräumt. Die öffentlichen Schlüssel kommen als eigener Commit auf main (Claude macht das)." ;;
*) sed -n 2,8p "$0"; exit 2 ;;
esac

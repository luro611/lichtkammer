#!/usr/bin/env bash
# Holt die Sicherung einer Lichtkammer mit einem Sicherungs-Schlüssel ab (Entwurf 41, T4). Anleitung: docs/betrieb/Sicherung-Homeserver.md.
#
#   sicherung-abholen.sh [-c DATEI]                 Paket und fehlende Originale holen
#   sicherung-abholen.sh [-c DATEI] --pruefen       alle lokalen Originale gegen die Liste des Servers prüfen
#   sicherung-abholen.sh [-c DATEI] --trocken       nur zeigen, was geholt würde
#   sicherung-abholen.sh --bereitstellen PAKETORDNER ZIEL [--hart]
#                                                   vollständigen Wiederherstellungsordner als Kopie anlegen (ohne Netz)
#
# Einstellungen (Vorgabe ~/.config/lichtkammer/abholen.conf, Zeilen NAME=Wert, wird gelesen, nicht ausgeführt):
#   LK_URL, LK_ZIEL, LK_TOKEN_DATEI (Pflicht); LK_PAKETE_TAEGLICH=30, LK_PAKETE_MONATLICH=12, LK_WAECHTER_URL,
#   LK_SCHEIBE_MB=32, LK_MAX_WARTEN=1000, LK_PAUSE=5, LK_MAX_PAKET_MB=4096, LK_MAX_ORIGINAL_MB=1024
#
# Das Skript traut dem Server nicht: Liste und Paket werden gegen feste Muster geprüft, bevor etwas unter diesem Namen entsteht.
# Der Schlüssel steht nie in Argumenten oder Ausgaben. Unter originale/ wird nie etwas gelöscht.
set -u -o pipefail
set +x
umask 077
export LC_ALL=C

fehler() { printf 'FEHLER: %s\n' "$1" >&2; exit 1; }
meldung() { printf '%s\n' "$1"; }
hilfe() { sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'; }

# Eine Zeile der Liste: Nummer, SHA-256, Größe, Pfad (Tabulator-getrennt), Pfad wie Restore::ORIG_REL
LISTE_RE=$'^[1-9][0-9]{0,8}\t[0-9a-f]{64}\t(0|[1-9][0-9]{0,11})\t[0-9a-f]{2}/[0-9a-f]{24}\\.[a-z0-9]{2,5}$'
PAKET_RE='^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{6}$'

summe() { sha256sum < "$1" | cut -d' ' -f1; }
groesse() { wc -c < "$1" | tr -d ' '; }

# ------------------------------------------------------------------ Aufruf
conf="${LK_CONF:-$HOME/.config/lichtkammer/abholen.conf}"
modus=holen
paket_q='' ziel_q='' hart=0
while [ $# -gt 0 ]; do
  case $1 in
    -c) [ $# -ge 2 ] || fehler "-c braucht eine Datei"; conf=$2; shift 2 ;;
    --pruefen) modus=pruefen; shift ;;
    --trocken) modus=trocken; shift ;;
    --bereitstellen) [ $# -ge 3 ] || fehler "--bereitstellen braucht PAKETORDNER und ZIEL"; modus=bereit; paket_q=$2; ziel_q=$3; shift 3 ;;
    --hart) hart=1; shift ;;
    -h|--hilfe|--help) hilfe; exit 0 ;;
    *) fehler "unbekannte Angabe: $1 (--hilfe)" ;;
  esac
done

# ------------------------------------------------------------------ Wiederherstellungsordner (ohne Netz, ohne Einstellungen)
liste_paket_pruefen() { # $1 = originals.sha256
  local zeile re='^[0-9a-f]{64}  [0-9a-f]{2}/[0-9a-f]{24}\.[a-z0-9]{2,5}$'
  while IFS= read -r zeile || [ -n "$zeile" ]; do
    [[ $zeile =~ $re ]] || return 1
  done < "$1"
}

if [ "$modus" = bereit ]; then
  [ -f "$paket_q/MANIFEST.json" ] && [ -f "$paket_q/lichtkammer.sqlite" ] && [ -f "$paket_q/originals.sha256" ] || fehler "kein Paketordner: $paket_q"
  archiv="$(cd "$paket_q/../.." 2>/dev/null && pwd -P)/originale"
  [ -d "$archiv" ] || fehler "Archiv der Originale fehlt: $archiv"
  liste_paket_pruefen "$paket_q/originals.sha256" || fehler "originals.sha256 ist fehlerhaft"
  [ ! -e "$ziel_q" ] || [ -z "$(ls -A "$ziel_q" 2>/dev/null)" ] || fehler "Ziel ist nicht leer: $ziel_q"
  mkdir -p "$ziel_q" || fehler "Ziel lässt sich nicht anlegen"
  ziel_abs="$(cd "$ziel_q" && pwd -P)"
  case "$ziel_abs/" in "$archiv"/*) fehler "Ziel darf nicht im Archiv der Originale liegen" ;; esac
  cp -R "$paket_q/." "$ziel_abs/" || fehler "Paket kopieren fehlgeschlagen"
  n=0 schlecht=0
  while read -r sha rel || [ -n "${sha:-}" ]; do
    n=$((n + 1))
    von="$archiv/$rel" nach="$ziel_abs/originals/$rel"
    if [ ! -f "$von" ] || [ -L "$von" ]; then
      printf 'FEHLER: Original fehlt im Archiv: %s\n' "$rel" >&2; schlecht=$((schlecht + 1)); continue
    fi
    mkdir -p "$(dirname "$nach")"
    if [ "$hart" = 1 ]; then ln "$von" "$nach" 2>/dev/null || cp "$von" "$nach"; else cp "$von" "$nach"; fi
    if [ "$(summe "$nach")" != "$sha" ]; then
      printf 'FEHLER: Prüfsumme stimmt nicht: %s\n' "$rel" >&2; schlecht=$((schlecht + 1)); rm -f "$nach"
    fi
  done < "$ziel_abs/originals.sha256"
  [ "$schlecht" = 0 ] || fehler "$schlecht von $n Originalen fehlen oder sind beschädigt; der Ordner ist unvollständig: $ziel_abs"
  meldung "Wiederherstellungsordner fertig: $ziel_abs ($n Originale, Prüfsummen stimmen)"
  exit 0
fi

# ------------------------------------------------------------------ Einstellungen
[ -f "$conf" ] || fehler "Einstellungen fehlen: $conf (--hilfe)"
LK_URL='' LK_ZIEL='' LK_TOKEN_DATEI='' LK_WAECHTER_URL=''
LK_PAKETE_TAEGLICH=30 LK_PAKETE_MONATLICH=12 LK_SCHEIBE_MB=32 LK_MAX_WARTEN=1000 LK_PAUSE=5 LK_MAX_PAKET_MB=4096 LK_MAX_ORIGINAL_MB=1024
while IFS='=' read -r name wert || [ -n "$name" ]; do
  wert=${wert%%[[:space:]]#*}
  wert="${wert%"${wert##*[![:space:]]}"}"
  case $name in
    LK_URL|LK_ZIEL|LK_TOKEN_DATEI|LK_WAECHTER_URL) printf -v "$name" '%s' "$wert" ;;
    LK_PAKETE_TAEGLICH|LK_PAKETE_MONATLICH|LK_SCHEIBE_MB|LK_MAX_WARTEN|LK_PAUSE|LK_MAX_PAKET_MB|LK_MAX_ORIGINAL_MB)
      [[ $wert =~ ^[0-9]{1,6}$ ]] || fehler "$name muss eine Zahl sein"
      printf -v "$name" '%s' "$((10#$wert))" ;;
    ''|\#*) ;;
    *) fehler "unbekannte Einstellung: $name" ;;
  esac
done < "$conf"
url_re='^https://[A-Za-z0-9.-]+(:[0-9]+)?(/[A-Za-z0-9._/-]*)?$'
[[ $LK_URL =~ $url_re ]] || fehler "LK_URL muss mit https:// beginnen"
LK_URL=${LK_URL%/}
[[ $LK_ZIEL == /* ]] || fehler "LK_ZIEL muss ein absoluter Pfad sein"
[ "$LK_SCHEIBE_MB" -ge 1 ] && [ "$LK_PAKETE_TAEGLICH" -ge 1 ] || fehler "LK_SCHEIBE_MB und LK_PAKETE_TAEGLICH müssen mindestens 1 sein"
for w in curl tar sha256sum; do command -v "$w" >/dev/null || fehler "$w fehlt"; done

[ -f "$LK_TOKEN_DATEI" ] || fehler "Schlüsseldatei fehlt: $LK_TOKEN_DATEI"
rechte=$(stat -L -c %a "$LK_TOKEN_DATEI" 2>/dev/null || stat -L -f %Lp "$LK_TOKEN_DATEI")
[ "$rechte" = 600 ] || [ "$rechte" = 400 ] || fehler "Schlüsseldatei muss die Rechte 600 haben (ist $rechte)"
token=''
IFS= read -r token < "$LK_TOKEN_DATEI" || true
token=${token%$'\r'}
[[ $token =~ ^lkb_[0-9a-f]{8}_[A-Za-z0-9_-]{43}$ ]] || fehler "Schlüsseldatei enthält keinen Sicherungs-Schlüssel"

mkdir -p "$LK_ZIEL/pakete" "$LK_ZIEL/originale" || fehler "Zielordner lässt sich nicht anlegen: $LK_ZIEL"

# Sperre gegen Doppelstart
arbeit=''
sperre_dir=''
aufraeumen() {
  [ -n "$arbeit" ] && rm -rf "$arbeit"
  [ -n "$sperre_dir" ] && rmdir "$sperre_dir" 2>/dev/null
}
trap aufraeumen EXIT
trap 'exit 130' INT TERM
if command -v flock >/dev/null; then
  exec 9> "$LK_ZIEL/.sperre"
  flock -n 9 || fehler "es läuft schon ein Abruf"
else
  mkdir "$LK_ZIEL/.sperre.d" 2>/dev/null || fehler "es läuft schon ein Abruf (sonst $LK_ZIEL/.sperre.d entfernen)"
  sperre_dir="$LK_ZIEL/.sperre.d"
fi
rm -rf "$LK_ZIEL"/.arbeit.* # Reste eines hart abgebrochenen Laufs (enthalten den Schlüssel); die Sperre haben wir
arbeit=$(mktemp -d "$LK_ZIEL/.arbeit.XXXXXX") || fehler "Arbeitsordner"
printf 'header = "Authorization: Bearer %s"\n' "$token" > "$arbeit/curl.conf" # printf ist eingebaut: nicht in ps sichtbar
unset token

# ------------------------------------------------------------------ Abruf
status='' rc=0
# $1 = Weg, $2 = Zieldatei, $3 = höchste Größe in Bytes, $4 = Bereich „a-b“ oder leer
einmal() {
  local bereich=()
  [ -n "${4:-}" ] && bereich=(--range "$4")
  rm -f "$2" "$arbeit/kopf"
  # ulimit zusätzlich zu --max-filesize: das greift bei curl vor 8.4 nur, wenn der Server eine Länge nennt (Prüfung 60)
  status=$(ulimit -f $(($3 / 1024 + 64)); curl -q -sS -K "$arbeit/curl.conf" --proto '=https' --tlsv1.2 --connect-timeout 15 --max-time 55 \
    --max-filesize "$3" ${bereich[@]+"${bereich[@]}"} -D "$arbeit/kopf" -o "$2" -w '%{http_code}' "$LK_URL/admin/api/sicherung/$1" 2>"$arbeit/curl.err")
  rc=$?
  # Grenze erreicht: SIGXFSZ (128 + 25) oder doch mehr geschrieben als erlaubt
  if [ "$rc" = 153 ] || { [ -f "$2" ] && [ "$(groesse "$2")" -gt "$3" ]; }; then rc=63; rm -f "$2"; fi
}
kopfwert() { # $1 = Name in Kleinbuchstaben
  tr -d '\r' < "$arbeit/kopf" 2>/dev/null | awk -F': *' -v n="$1" 'tolower($1) == n { v = $2 } END { print v }'
}
# Wie einmal, mit Wiederholungen. Rückgabe 0 = 200/206, 4 = 404, 2 = Zeitüberschreitung (nur wenn $5 = zeit), sonst Abbruch.
holen() {
  local versuch=0 warten
  while :; do
    einmal "$1" "$2" "$3" "${4:-}"
    if [ "$rc" = 0 ]; then
      case $status in
        200|206) return 0 ;;
        404) return 4 ;;
        401) fehler "der Server lehnt den Schlüssel ab (401): abgelaufen, widerrufen oder falsch" ;;
        429|503)
          warten=$(kopfwert retry-after)
          [[ $warten =~ ^[0-9]{1,6}$ ]] || warten=60
          warten=$((10#$warten))
          [ "$warten" -le "$LK_MAX_WARTEN" ] || fehler "der Server antwortet $status und bittet um $warten Sekunden Pause; später noch einmal"
          [ "$versuch" -lt 3 ] || fehler "der Server antwortet weiter mit $status"
          meldung "Server antwortet $status, warte $warten s"
          sleep "$warten" ;;
        5??) [ "$versuch" -lt 3 ] || fehler "Serverfehler $status bei $1"; sleep $((LK_PAUSE * (versuch * 2 + 1))) ;;
        *) fehler "unerwartete Antwort $status bei $1" ;;
      esac
    else
      [ "$rc" = 28 ] && [ "${5:-}" = zeit ] && return 2
      [ "$rc" != 63 ] || fehler "Antwort von $1 ist größer als erlaubt"
      [ "$versuch" -lt 3 ] || fehler "Übertragung von $1 fehlgeschlagen: $(head -1 "$arbeit/curl.err")"
      sleep $((LK_PAUSE * (versuch * 2 + 1)))
    fi
    versuch=$((versuch + 1))
  done
}

holen ping "$arbeit/ping" 4096 || fehler "ping: 404 (kein gültiger Schlüssel auf dem Server oder falsche LK_URL)"

liste_holen() {
  holen liste "$arbeit/liste" $((64 * 1048576)) || fehler "Liste: 404"
  # Jede Zeile gegen ein festes Muster; eine falsche bricht ab (der Pfad wird sonst nie benutzt). Geprüft wird mit demselben
  # „read“ der bash, das die Zeilen später auch benutzt, und vorher auf fremde Bytes: Eine Zeile mit NUL-Byte lesen awk und bash
  # verschieden; das awk von macOS und BSD ließ so einen Pfad mit „..“ durch (Prüfung 61).
  local zeile
  [ "$(tr -d '0-9a-z\t\n/.' < "$arbeit/liste" | wc -c | tr -d ' ')" = 0 ] || fehler "die Liste des Servers enthält unerlaubte Zeichen; nichts davon wird benutzt"
  while IFS= read -r zeile || [ -n "$zeile" ]; do
    [[ $zeile =~ $LISTE_RE ]] || fehler "die Liste des Servers enthält eine unerlaubte Zeile; nichts davon wird benutzt"
  done < "$arbeit/liste"
  # Originale, die der Server selbst nicht mehr als Datei hat; sie fehlen in Liste und Paket
  serverfehlt=$(kopfwert x-lichtkammer-fehlend)
  [[ $serverfehlt =~ ^[0-9]{1,9}$ ]] || serverfehlt=0
  serverfehlt=$((10#$serverfehlt))
}

# ------------------------------------------------------------------ Prüfen und Trockenlauf
if [ "$modus" = pruefen ]; then
  liste_holen
  n=0 schlecht=0 fehlt=0
  while IFS=$'\t' read -r nr sha gr rel; do
    n=$((n + 1))
    datei="$LK_ZIEL/originale/$rel"
    if [ ! -f "$datei" ]; then
      fehlt=$((fehlt + 1)); printf 'FEHLER: Foto %s fehlt lokal (%s)\n' "$nr" "$rel" >&2
    elif [ "$(summe "$datei")" != "$sha" ]; then
      schlecht=$((schlecht + 1))
      mv "$datei" "$datei.defekt-$(date -u +%Y%m%d%H%M%S)"
      printf 'FEHLER: Prüfsumme von Foto %s stimmt nicht; beiseitegelegt, der nächste Lauf holt es neu\n' "$nr" >&2
    fi
  done < "$arbeit/liste"
  [ $((schlecht + fehlt)) = 0 ] || fehler "Prüfung: $schlecht beschädigt, $fehlt fehlen (von $n)"
  [ "$serverfehlt" = 0 ] || fehler "die $n Originale der Liste sind lokal in Ordnung, aber auf dem Server fehlen $serverfehlt Original(e) als Datei"
  meldung "Prüfung bestanden: $n Originale"
  exit 0
fi
if [ "$modus" = trocken ]; then
  liste_holen
  n=0 bytes=0
  while IFS=$'\t' read -r nr sha gr rel; do
    datei="$LK_ZIEL/originale/$rel"
    if [ ! -f "$datei" ] || [ "$(groesse "$datei")" != "$gr" ]; then n=$((n + 1)); bytes=$((bytes + gr)); fi
  done < "$arbeit/liste"
  meldung "Trockenlauf: ein Paket und $n Original(e), $bytes Bytes. Nichts geholt."
  [ "$serverfehlt" = 0 ] || printf 'HINWEIS: auf dem Server fehlen %s Original(e) als Datei\n' "$serverfehlt" >&2
  exit 0
fi

# ------------------------------------------------------------------ Paket
holen paket "$arbeit/paket.tar" $((LK_MAX_PAKET_MB * 1048576)) || fehler "Paket: 404"
laenge=$(kopfwert content-length)
[ -z "$laenge" ] || [ "$laenge" = "$(groesse "$arbeit/paket.tar")" ] || fehler "Paket ist unvollständig"
# Nur unkomprimiert: tar entpackte sonst auch gzip, xz oder zstd, und aus wenigen MB würden Terabytes. Das Paket beginnt immer mit dem Namen MANIFEST.json.
[ "$(head -c 13 "$arbeit/paket.tar" | tr -d '\0')" = MANIFEST.json ] || fehler "Paket ist kein unkomprimiertes Archiv von Lichtkammer"
tar -tf "$arbeit/paket.tar" > "$arbeit/namen" || fehler "Paket ist kein lesbares Archiv"
tar -tvf "$arbeit/paket.tar" > "$arbeit/arten" || fehler "Paket ist kein lesbares Archiv"
[ "$(grep -c . "$arbeit/namen")" = "$(grep -c '^-' "$arbeit/arten")" ] && [ "$(grep -c . "$arbeit/arten")" = "$(grep -c '^-' "$arbeit/arten")" ] \
  || fehler "Paket enthält etwas anderes als gewöhnliche Dateien"
while IFS= read -r name; do
  case $name in
    MANIFEST.json|originals.sha256|lichtkammer.sqlite) ;;
    files/*)
      [[ $name =~ ^files/[A-Za-z0-9._/-]+$ ]] && [[ $name != *..* ]] && [[ $name != *//* ]] && [[ $name != */ ]] || fehler "Paket enthält einen unerlaubten Namen" ;;
    *) fehler "Paket enthält einen unerlaubten Eintrag" ;;
  esac
done < "$arbeit/namen"
[ -z "$(sort "$arbeit/namen" | uniq -d)" ] || fehler "Paket enthält einen Namen doppelt"
for name in MANIFEST.json originals.sha256 lichtkammer.sqlite; do
  grep -qx "$name" "$arbeit/namen" || fehler "im Paket fehlt $name"
done
mkdir "$arbeit/paket" || fehler "Arbeitsordner"
tar -xf "$arbeit/paket.tar" -C "$arbeit/paket" --no-same-owner --no-same-permissions || fehler "Auspacken fehlgeschlagen"
# Nach dem Auspacken noch einmal: nur gewöhnliche Dateien und Ordner, und keine Datei größer als das Archiv selbst. Ein dünn
# besetzter Eintrag (sparse) nennt sonst Terabytes, die beim späteren Kopieren oder Einspielen wirklich geschrieben würden (Prüfung 61).
[ -z "$(find "$arbeit/paket" ! -type f ! -type d | head -n 1)" ] || fehler "Paket enthält etwas anderes als gewöhnliche Dateien"
[ -z "$(find "$arbeit/paket" -type f -size +"$(groesse "$arbeit/paket.tar")"c | head -n 1)" ] || fehler "Paket enthält eine Datei, die größer ist als das Paket selbst"
liste_paket_pruefen "$arbeit/paket/originals.sha256" || fehler "originals.sha256 im Paket ist fehlerhaft"
stempel=$(date -u +%Y-%m-%dT%H%M%S)
[ ! -e "$LK_ZIEL/pakete/$stempel" ] || fehler "Paketordner $stempel gibt es schon"
mv "$arbeit/paket" "$LK_ZIEL/pakete/$stempel" || fehler "Paket ablegen fehlgeschlagen"
rm -f "$arbeit/paket.tar"
meldung "Paket: $LK_ZIEL/pakete/$stempel"

# ------------------------------------------------------------------ Originale (nur fehlende)
liste_holen
scheibe=$((LK_SCHEIBE_MB * 1048576))
kleinste=$((4 * 1048576))
[ "$scheibe" -ge "$kleinste" ] || kleinste=$scheibe
neu=0 problem=0 weg=0
while IFS=$'\t' read -r nr sha gr rel; do
  datei="$LK_ZIEL/originale/$rel"
  [ -f "$datei" ] && [ "$(groesse "$datei")" = "$gr" ] && continue
  if [ "$gr" -gt $((LK_MAX_ORIGINAL_MB * 1048576)) ] || [ "$gr" -lt 1 ]; then
    printf 'FEHLER: Foto %s hat eine unerlaubte Größe (%s Bytes)\n' "$nr" "$gr" >&2; problem=$((problem + 1)); continue
  fi
  mkdir -p "$(dirname "$datei")"
  teil="$datei.part"
  da=0
  [ -f "$teil" ] && da=$(groesse "$teil")
  [ "$da" -le "$gr" ] || { rm -f "$teil"; da=0; }
  fort=1
  while [ "$da" -lt "$gr" ]; do
    bis=$((da + scheibe - 1))
    [ "$bis" -lt "$gr" ] || bis=$((gr - 1))
    holen "original/$nr" "$arbeit/stueck" $((bis - da + 1)) "$da-$bis" zeit
    case $? in
      0) ;;
      4) printf 'HINWEIS: Foto %s gibt es auf dem Server nicht mehr (404), übersprungen\n' "$nr" >&2; weg=$((weg + 1)); fort=0; break ;;
      2) [ "$scheibe" -gt "$kleinste" ] || fehler "Zeitüberschreitung auch mit der kleinsten Scheibe (Foto $nr)"
         scheibe=$((scheibe / 2)); [ "$scheibe" -ge "$kleinste" ] || scheibe=$kleinste
         meldung "Zeitüberschreitung, Scheiben jetzt $scheibe Bytes"; continue ;;
    esac
    [ "$status" = 206 ] && [ "$(groesse "$arbeit/stueck")" = $((bis - da + 1)) ] || fehler "unpassendes Stück von Foto $nr"
    cat "$arbeit/stueck" >> "$teil" || fehler "Schreiben fehlgeschlagen (Platte voll?)"
    da=$((bis + 1))
  done
  [ "$fort" = 1 ] || { rm -f "$teil"; continue; }
  if [ "$(summe "$teil")" != "$sha" ]; then
    printf 'FEHLER: Prüfsumme von Foto %s stimmt nicht\n' "$nr" >&2; rm -f "$teil"; problem=$((problem + 1)); continue
  fi
  [ ! -e "$datei" ] || mv "$datei" "$datei.defekt-$(date -u +%Y%m%d%H%M%S)"
  mv "$teil" "$datei" || fehler "Ablegen fehlgeschlagen"
  neu=$((neu + 1))
done < "$arbeit/liste"
meldung "Originale: $neu neu geholt, $weg nicht mehr vorhanden, $problem mit Fehler"
[ "$problem" = 0 ] || fehler "$problem Original(e) konnten nicht geholt werden"

# Vor der Aufbewahrung: solange auf dem Server Originale fehlen, wird kein älteres Paket gelöscht
[ "$serverfehlt" = 0 ] || fehler "auf dem Server fehlen $serverfehlt Original(e) als Datei; Paket und Originale sind abgelegt, aber das Paket ist unvollständig. Ältere Pakete bleiben. Bitte im Admin unter Verwaltung → Sicherung nachsehen"

# ------------------------------------------------------------------ Aufbewahrung (nur Paketordner, nie Originale)
behalten=$(
  alle=$(ls "$LK_ZIEL/pakete" | grep -E "$PAKET_RE" | sort)
  # je Tag das neueste, davon die letzten N Tage
  printf '%s\n' "$alle" | awk '{ t[substr($0, 1, 10)] = $0 } END { for (d in t) print t[d] }' | sort -r | head -n "$LK_PAKETE_TAEGLICH"
  # je Monat das erste, davon die letzten M Monate
  printf '%s\n' "$alle" | awk '!(substr($0, 1, 7) in m) { m[substr($0, 1, 7)] = 1; print }' | sort -r | head -n "$LK_PAKETE_MONATLICH"
)
[ -n "$behalten" ] || fehler "Aufbewahrung: Liste der Pakete nicht lesbar; nichts gelöscht"
for p in $(ls "$LK_ZIEL/pakete" | grep -E "$PAKET_RE"); do
  printf '%s\n' "$behalten" | grep -qx "$p" || rm -rf "${LK_ZIEL:?}/pakete/$p"
done

date -u +%Y-%m-%dT%H:%M:%SZ > "$LK_ZIEL/letzter-erfolg"
if [ -n "$LK_WAECHTER_URL" ]; then
  curl -q -fsS --proto '=https,http' --max-time 10 -o /dev/null "$LK_WAECHTER_URL" || printf 'HINWEIS: Wächter nicht erreichbar\n' >&2
fi
meldung "Fertig."

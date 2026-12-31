#!/usr/bin/env bash
# Test von tools/sicherung-abholen.sh gegen Docker-Container: App, TLS-Proxy davor (eigenes Testzertifikat), Abholer.
# Braucht nur Docker auf diesem Rechner. Nichts geht auf einen Server; alle Schlüssel sind Wegwerfwerte.
#   tools/sicherung-abholen-test.sh [--mit-probe]     --mit-probe: danach tools/restore-probe.sh mit dem bereitgestellten Ordner
set -u -o pipefail
repo=$(cd "$(dirname "$0")/.." && pwd)
mitprobe=0; [ "${1:-}" = --mit-probe ] && mitprobe=1
img=lichtkammer:probe
id=lkabholen-$$
work=$(mktemp -d "${TMPDIR:-/tmp}/lk-abholen.XXXXXX")
pass=0 failn=0
ok() { printf '  ✓ %s\n' "$1"; pass=$((pass + 1)); }
bad() { printf '  ✗ %s\n' "$1"; failn=$((failn + 1)); }
t() { local n=$1; shift; if "$@"; then ok "$n"; else bad "$n"; fi; }
cleanup() {
  docker rm -f -v $id-app $id-proxy $id-hol >/dev/null 2>&1
  docker network rm $id >/dev/null 2>&1
  rm -rf "$work"
}
trap cleanup EXIT

docker build -q -t $img --build-arg VERSION=probe "$repo" >/dev/null || exit 1
key=$(openssl rand -base64 32)
docker network create $id >/dev/null || exit 1
docker run -d --name $id-app --network $id --network-alias app -e LK_APP_KEY="$key" -e LK_BASE_URL=https://proxy -e LK_TRUST_PROXY=1 \
  -e LK_TRUSTED_PROXIES='10.0.0.0/8 172.16.0.0/12 192.168.0.0/16' $img >/dev/null || exit 1

# TLS-Proxy: Port 443 reicht an die App weiter, Port 8444 spielt einen übernommenen Server (feste Dateien).
cat > "$work/proxy.conf" <<'CONF'
ServerName proxy
Listen 443
Listen 8444
<VirtualHost *:443>
  SSLEngine on
  SSLCertificateFile /etc/proxy/cert.pem
  SSLCertificateKeyFile /etc/proxy/key.pem
  ProxyPass / http://app/
  RequestHeader set X-Forwarded-Proto https
  ProxyPreserveHost On
</VirtualHost>
<VirtualHost *:8444>
  SSLEngine on
  SSLCertificateFile /etc/proxy/cert.pem
  SSLCertificateKeyFile /etc/proxy/key.pem
  DocumentRoot /srv/fake
  <Directory /srv/fake>
    Require all granted
    AllowOverride None
  </Directory>
</VirtualHost>
CONF
docker run -d --name $id-proxy --network $id --network-alias proxy -v "$work/proxy.conf":/etc/proxy.conf:ro --entrypoint bash $img -c '
  mkdir -p /etc/proxy /srv/fake/admin/api/sicherung &&
  openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=proxy -addext subjectAltName=DNS:proxy -keyout /etc/proxy/key.pem -out /etc/proxy/cert.pem 2>/dev/null &&
  a2enmod -q ssl proxy proxy_http headers >/dev/null && a2dissite -q 000-default >/dev/null && cp /etc/proxy.conf /etc/apache2/sites-enabled/proxy.conf &&
  sed -i "/^Listen /d;s/^\s*Listen /#&/" /etc/apache2/ports.conf && exec apache2-foreground' >/dev/null || exit 1
docker run -d --name $id-hol --network $id -v "$work":/aus -v "$repo/tools":/skripte:ro --entrypoint sleep $img 3600 >/dev/null || exit 1

for i in $(seq 1 60); do docker exec $id-hol curl -sk --max-time 3 https://proxy/health 2>/dev/null | grep -q '^ok ' && break; sleep 1; done
docker exec $id-hol curl -sk --max-time 3 https://proxy/health | grep -q '^ok ' || { docker logs $id-proxy; docker logs $id-app; exit 1; }

# Testdaten: ein Administrator, zwei Originale (eines 9 MB, also mehrere Scheiben), eine private Datei, ein Schlüssel
cat > "$work/daten.php" <<'PHP'
<?php
require '/var/www/html/app/bootstrap.php';
$c = Lichtkammer\Config::load('/var/www/html/app', '/var/www/html/public', getenv());
$s = Lichtkammer\Auth\Services::create($c);
if (($argv[1] ?? '') === 'frei') { $s->db->run('DELETE FROM login_attempts'); $s->db->run('UPDATE backup_tokens SET pkg_count = 0'); exit; }
$s->db->run("INSERT INTO users(username, role, password_hash, totp_confirmed_at, totp_secret_enc, created_at, webauthn_handle) VALUES('test','admin','x',1,'x',1,'h')");
// echt verschlüsselter zweiter Faktor: die Wiederherstellung prüft daran den Schlüssel
$s->db->run('UPDATE users SET totp_secret_enc = ? WHERE id = 1', [$s->keys->encrypt('JBSWY3DPEHPK3PXP', 'users:totp:1')]);
foreach ([9 * 1048576, 12345] as $i => $n) {
    $bytes = random_bytes($n);
    $rel = 'a' . $i . '/' . bin2hex(random_bytes(12)) . '.jpg';
    @mkdir(dirname($c->originalsDir() . '/' . $rel), 0700, true);
    file_put_contents($c->originalsDir() . '/' . $rel, $bytes);
    $s->db->run("INSERT INTO photos(token, original_path, sha256, bytes, mime, created_at, updated_at) VALUES(?,?,?,?,'image/jpeg',1,1)", [bin2hex(random_bytes(12)), $rel, hash('sha256', $bytes), $n]);
}
@mkdir($c->dataDir() . '/files/ab', 0700, true);
file_put_contents($c->dataDir() . '/files/ab/privat.pdf', '%PDF-test');
echo (new Lichtkammer\Backup\Tokens($s->db, $s->clock))->create('test', 90, 1, 'einmal')['token'];
PHP
docker cp "$work/daten.php" $id-app:/tmp/daten.php
token=$(docker exec -u www-data $id-app php /tmp/daten.php) || exit 1
[[ $token == lkb_* ]] || { echo "kein Schlüssel: $token"; exit 1; }
frei() { docker exec -u www-data $id-app php /tmp/daten.php frei; sleep 1; } # sleep: Paketordner heißen nach der Sekunde, zwei Läufe in derselben wären ein Fehler

hol() { docker exec -e CURL_CA_BUNDLE=/tmp/cert.pem $id-hol "$@"; }
docker exec $id-proxy cat /etc/proxy/cert.pem | docker exec -i $id-hol tee /tmp/cert.pem >/dev/null
printf '%s\n' "$token" | docker exec -i $id-hol sh -c 'umask 077; cat > /tmp/token'
conf() { # $1 = Name, $2 = URL, $3 = Ziel
  printf 'LK_URL=%s\nLK_ZIEL=%s\nLK_TOKEN_DATEI=/tmp/token\nLK_SCHEIBE_MB=4\nLK_MAX_WARTEN=5\nLK_PAUSE=0\nLK_PAKETE_TAEGLICH=3   # Test\nLK_PAKETE_MONATLICH=2\n' "$2" "$3" | docker exec -i $id-hol tee /tmp/$1.conf >/dev/null
}
conf gut https://proxy /aus/ziel
lauf() { hol bash /skripte/sicherung-abholen.sh -c /tmp/${1}.conf "${@:2}" > "$work/out" 2>&1; }
meldet() { grep -q -- "$1" "$work/out"; }
ohne_schluessel() { ! grep -q -- "${token:13}" "$work/out"; }
pruefsummen() { hol bash -c 'cd /aus/ziel/pakete && cd "$(ls | tail -1)" && while read -r s r; do [ "$(sha256sum < ../../originale/$r | cut -d" " -f1)" = "$s" ] || exit 1; done < originals.sha256'; }

echo "== Abholen"
t "erster Lauf gelingt" lauf gut
cat "$work/out" | sed 's/^/    /'
t "Schlüssel nicht in der Ausgabe" ohne_schluessel
t "zwei Originale mit passender Prüfsumme" pruefsummen
t "Paketordner mit Datenbank und privater Datei, ohne Verknüpfung" hol bash -c 'cd /aus/ziel/pakete/* && [ -f lichtkammer.sqlite ] && [ -f files/ab/privat.pdf ] && [ -z "$(find . -type l)" ] && [ ! -e originals ]'
t "Erfolgsdatei, kein Arbeitsordner und kein .part übrig" hol bash -c '[ -s /aus/ziel/letzter-erfolg ] && ! ls -d /aus/ziel/.arbeit.* 2>/dev/null && [ -z "$(find /aus/ziel -name "*.part")" ]'
sleep 1
t "zweiter Lauf holt nichts Neues" lauf gut
t "… 0 Originale" meldet 'Originale: 0 neu'
sleep 1
lauf gut; rc=$?
t "dritter Lauf: 429 mit langer Pause bricht sauber ab" test $rc -ne 0 -a -n "$(grep 'antwortet 429' "$work/out")"
frei

echo "== Fortsetzen und Prüfen"
rel=$(hol bash -c 'cd /aus/ziel/originale && find . -type f -size +1M | head -1')
hol bash -c "mkdir /aus/ziel/.arbeit.alt && echo geheim > /aus/ziel/.arbeit.alt/curl.conf"
hol bash -c "cd /aus/ziel/originale && head -c 1000000 '$rel' > '$rel.part' && rm '$rel'"
t "Trockenlauf nennt ein fehlendes Original" eval 'lauf gut --trocken && meldet "und 1 Original"'
t "Lauf setzt die Teildatei fort" lauf gut
t "… Prüfsummen stimmen" pruefsummen
t "Arbeitsordner eines abgebrochenen Laufs (mit Schlüssel) ist weg" hol test ! -e /aus/ziel/.arbeit.alt
t "--pruefen bestanden" lauf gut --pruefen
hol bash -c "cd /aus/ziel/originale && printf X | dd of='$rel' bs=1 seek=5 conv=notrunc 2>/dev/null"
lauf gut --pruefen; rc=$?
t "--pruefen findet beschädigte Datei und legt sie beiseite" hol bash -c "[ $rc -ne 0 ] && cd /aus/ziel/originale && [ ! -e '$rel' ] && ls '$rel'.defekt-* >/dev/null"
frei
t "nächster Lauf holt sie neu" eval 'lauf gut && pruefsummen'

echo "== Aufbewahrung"
frei
hol bash -c 'cd /aus/ziel/pakete && for d in 2025-01-03T030000 2025-01-20T030000 2025-02-01T030000 2025-02-02T030000 2025-02-02T040000 2025-03-01T030000; do mkdir $d; done; mkdir fremd'
t "Lauf mit alten Ordnern" lauf gut
t "behalten: neueste Tage und Monatserste, fremde Ordner bleiben, Originale unberührt" hol bash -c 'cd /aus/ziel/pakete && ls | tr "\n" " " | tee /dev/stderr | grep -q "2025-02-02T040000 2025-03-01T030000 .*fremd" && [ ! -e 2025-01-03T030000 ] && [ ! -e 2025-02-02T030000 ] && [ "$(find ../originale -type f ! -name "*.defekt-*" | wc -l)" = 2 ]'

echo "== Original fehlt auf dem Server"
frei
o=/var/lib/lichtkammer/originals
docker exec -u www-data $id-app bash -c "cd $o && f=\$(find . -name '*.jpg' -size -100k | head -1) && echo \$f > /tmp/weg && mv \$f /tmp/weg.jpg"
hol bash -c 'mkdir /aus/ziel/pakete/2025-01-04T030000 && cp /aus/ziel/letzter-erfolg /tmp/erfolg'
vor=$(hol bash -c 'ls /aus/ziel/pakete | wc -l')
t "Lauf endet mit Fehler" eval '! lauf gut && meldet "fehlen 1 Original"'
t "… Paket abgelegt, nichts gelöscht, kein Erfolg vermerkt" hol bash -c "[ \$(ls /aus/ziel/pakete | wc -l) = $((vor + 1)) ] && [ -d /aus/ziel/pakete/2025-01-04T030000 ] && cmp -s /aus/ziel/letzter-erfolg /tmp/erfolg"
t "… auch --pruefen meldet es" eval '! lauf gut --pruefen && meldet "fehlen 1 Original"'
docker exec -u www-data $id-app bash -c "cd $o && mv /tmp/weg.jpg \$(cat /tmp/weg)"
frei
t "danach wieder ein erfolgreicher Lauf" lauf gut

echo "== Abweisen"
frei
conf http http://proxy /aus/x1
t "http wird abgelehnt" eval '! lauf http && meldet "https://"'
docker exec $id-hol chmod 644 /tmp/token
t "Schlüsseldatei mit Rechten 644 wird abgelehnt" eval '! lauf gut && meldet "Rechte 600"'
docker exec $id-hol chmod 600 /tmp/token
docker exec $id-hol flock /aus/ziel/.sperre sleep 8 & sleep 2
t "Doppelstart wird abgelehnt" eval '! lauf gut && meldet "läuft schon"'
wait
docker exec $id-hol cp /tmp/token /tmp/token.gut
printf 'lkb_00000000_%043d\n' 0 | docker exec -i $id-hol sh -c 'cat > /tmp/token'
t "falscher Schlüssel: 401, sofort Schluss" eval '! lauf gut && meldet "401"'
docker exec $id-hol cp /tmp/token.gut /tmp/token

echo "== Übernommener Server (feste Antworten)"
fake() { docker exec -i $id-proxy bash -c "$1"; }
fake 'f=/srv/fake/admin/api/sicherung; echo x > $f/ping; mkdir -p /tmp/p/files && cd /tmp/p && echo "{}" > MANIFEST.json && : > originals.sha256 && echo db > lichtkammer.sqlite && tar -cf /tmp/gut.tar MANIFEST.json originals.sha256 lichtkammer.sqlite'
conf boese https://proxy:8444 /aus/boese
versuch() { # $1 = Name, $2 = Befehl, der im Proxy $f/paket oder $f/liste baut, $3 = erwartete Meldung
  docker exec $id-hol rm -rf /aus/boese
  fake "f=/srv/fake/admin/api/sicherung; cp /tmp/gut.tar \$f/paket; : > \$f/liste; cd /tmp/p; rm -rf x files/*; $2"
  lauf boese; rc=$?
  t "$1" eval "[ $rc -ne 0 ] && meldet '$3'"
}
nichts() { hol bash -c '[ -z "$(ls /aus/boese/pakete)" ] && [ ! -e /aus/ausbruch ] && [ ! -e /tmp/ausbruch ]'; }
versuch "Verknüpfung im Paket" 'ln -s /etc/passwd files/x && tar -cf $f/paket MANIFEST.json originals.sha256 lichtkammer.sqlite files/x' 'gewöhnliche Dateien'
t "… nichts abgelegt" nichts
versuch "Pfad mit .. im Paket" 'echo a > x && tar -cf $f/paket -P --transform "s,^x\$,files/../../../ausbruch," MANIFEST.json originals.sha256 lichtkammer.sqlite x' 'unerlaubten'
t "… nichts abgelegt" nichts
versuch "absoluter Pfad im Paket" 'echo a > x && tar -cf $f/paket -P --transform "s,^x\$,/tmp/ausbruch," MANIFEST.json originals.sha256 lichtkammer.sqlite x' 'unerlaubten'
t "… nichts abgelegt" nichts
versuch "fremder Eintrag originals/ im Paket" 'echo a > x && tar -cf $f/paket --transform "s,^x\$,originals/aa/y," MANIFEST.json originals.sha256 lichtkammer.sqlite x' 'unerlaubten Eintrag'
t "… nichts abgelegt" nichts
versuch "komprimiertes Paket (Archivbombe)" 'head -c 50000000 /dev/zero > files/a.pdf && tar -czf $f/paket MANIFEST.json originals.sha256 lichtkammer.sqlite files/a.pdf' 'kein unkomprimiertes Archiv'
t "… nichts abgelegt" nichts
versuch "fehlende Datenbank" 'tar -cf $f/paket MANIFEST.json originals.sha256' 'fehlt lichtkammer.sqlite'
h=$(printf 'a%.0s' $(seq 1 64))
versuch "Liste mit Pfad nach außen" "printf '1\t$h\t4\t../../ausbruch\n' > \$f/liste" 'unerlaubte Zeile'
t "… unter originale/ entstand nichts" hol bash -c '[ -z "$(find /aus/boese/originale -mindepth 1)" ] && [ ! -e /aus/ausbruch ]'
versuch "Liste als HTML-Seite" "echo '<html>Fehler</html>' > \$f/liste" 'unerlaubte Zeichen'
# Prüfung 61: Zeile mit NUL-Byte (awk und bash lesen sie verschieden), Zeile mit zusätzlichem Feld, dünn besetzte Datei im Paket
versuch "Liste mit NUL-Byte vor einem Pfad nach außen" "printf '1\t$h\t4\tab/0123456789abcdef01234567.jpg\\0/../../../../ausbruch\n' > \$f/liste" 'unerlaubte Zeichen'
t "… unter originale/ entstand nichts" hol bash -c '[ -z "$(find /aus/boese/originale -mindepth 1)" ] && [ ! -e /aus/ausbruch ]'
versuch "Liste mit fünftem Feld" "printf '1\t$h\t4\tab/0123456789abcdef01234567.jpg\tx\n' > \$f/liste" 'unerlaubte Zeile'
versuch "dünn besetzte Datei im Paket (nennt 300 MB, belegt nichts)" 'truncate -s 300M files/a.pdf && tar -cSf $f/paket MANIFEST.json originals.sha256 lichtkammer.sqlite files/a.pdf' 'größer ist als das Paket'
t "… nichts abgelegt" nichts

echo "== Bereitstellen"
paket=$(hol bash -c 'ls -d /aus/ziel/pakete/2* | tail -1')
vorher=$(hol bash -c 'cd /aus/ziel/originale && find . -type f | sort | xargs sha256sum')
t "--bereitstellen" lauf gut --bereitstellen "$paket" /aus/wieder
t "vollständig, ohne Verknüpfungen" hol bash -c 'cd /aus/wieder && [ -f MANIFEST.json ] && [ -f lichtkammer.sqlite ] && [ "$(find originals -type f | wc -l)" = 2 ] && [ -z "$(find . -type l)" ]'
t "--bereitstellen --hart" lauf gut --bereitstellen "$paket" /aus/hart --hart
t "nicht leeres Ziel wird abgelehnt" eval '! lauf gut --bereitstellen "$paket" /aus/wieder'
t "Ziel im Archiv wird abgelehnt" eval '! lauf gut --bereitstellen "$paket" /aus/ziel/originale/neu'
t "Archiv unverändert" test "$vorher" = "$(hol bash -c 'cd /aus/ziel/originale && find . -type f | sort | xargs sha256sum')"

echo
echo "$pass bestanden, $failn fehlgeschlagen"
if [ $mitprobe = 1 ]; then
  echo "== Wiederherstellungsprobe A mit dem bereitgestellten Ordner"
  LK_APP_KEY="$key" "$repo/tools/restore-probe.sh" --probe a --ohne-bauen --ohne-varianten "$work/wieder" || failn=$((failn + 1))
fi
[ $failn = 0 ]

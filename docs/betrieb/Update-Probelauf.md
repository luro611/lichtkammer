# Probelauf „Update im Admin“ auf einer Wegwerf-Installation

Stand 19.12.2026. Vorbereitet nach Bericht 54 (Abschnitte „Bedingungen für das Hochladen“ und U0-Liste). **Nichts davon wurde ausgeführt.** Claude kennt nie eine Passphrase und erzeugt keinen echten Schlüssel: Schritte 1 bis 3 und das Signieren macht Lutz selbst im Terminal.

**Nie auf `br-foto.com` / `lichtkammer.br-foto.com`** (das ist die Produktion, eine Installation). Der Probelauf läuft auf einer eigenen Wegwerf-Subdomain beim gleichen all-inkl-Konto und mit gleicher PHP-Einstellung (das ist die Subdomain für Probe B der Wiederherstellung; sie kann beides tragen). Sie wird nach dem Probelauf gelöscht.

Offen daneben: `docs/betrieb/Update-Rettung.md` (Rettung per FTP).

## 0. Vorbereitung

- Wegwerf-Subdomain anlegen (z. B. `probe.br-foto.com`, HTTPS aktiv, PHP gleich wie Produktion). `deploy/.env` für diese Domain getrennt halten (Kopie als `deploy/.env.probe`, nicht committen; `deploy.sh` liest `deploy/.env`, also vor dem Lauf umschalten und danach zurück; nie die Produktions-Werte überschreiben).
- Arbeitszweig, nur lokal, nie pushen: `git switch -c probe/update-probelauf`. Alle Änderungen unten (echte Schlüssel, Version 1.0.1) gehören nur dorthin. Die echten Schlüssel (öffentlicher Teil) gehen später in einem eigenen Commit auf `main`, nicht der Testbau.
- Platz: `df -h /System/Volumes/Data` (mindestens 30 GB frei); nach dem Lauf `docker builder prune -af`, `docker image prune -af`.

## 1. Echte Schlüssel erzeugen (Lutz, Terminal-Tab)

Nach `docs/betrieb/Update-Schluessel.md`. Zwei **verschiedene** Passphrasen (mindestens 12 Zeichen, in den Passwort-Manager).

```bash
tools/release-sign.sh keygen release lk-release-1
```

```bash
tools/release-sign.sh keygen root lk-wurzel-1
```

Jede Ausgabe nennt die Zeile für `PublicKey.php`. Der Wurzelschlüssel gehört im Ernstfall auf den Offline-Stick; für den Probelauf liegt er vorläufig in `~/.lichtkammer-update/` und wird danach auf den Stick verschoben (und von dort gelöscht). Die Schlüsseldateien nicht in Nextcloud, nicht ins Repository, nicht in den Chat.

## 2. Öffentliche Teile eintragen (auf dem Zweig)

- `app/src/Update/PublicKey.php`: die zwei ausgegebenen Zeilen statt der Platzhalter.
- `tools/release-manifest.json`: `"key_id": "lk-release-1"`.
- Tests: `docker run --rm -v "$PWD":/app -w /app lichtkammer-test php tests/run.php` (erwartet grün).
- Commit auf dem Zweig. Version bleibt `1.0.0`.

## 3. Ausgangsstand 1.0.0 bauen und signieren

`tools/release-zip.sh --pruefen` baut aus dem letzten Commit (`dist/lichtkammer-1.0.0.zip`; ein vorhandenes echtes 1.0.0 wird überschrieben, vorher `dist/` sichern: `mv dist dist-alt`). Dann signieren, Release-Schlüssel (Passphrase eintippen):

```bash
tools/release-sign.sh sign dist/lichtkammer-1.0.0.zip --key ~/.lichtkammer-update/lk-release-1.key
```

Das Werkzeug prüft das fertige Zip am Ende mit dem Prüfer der Installationen (F7). Es muss „Prüfer: Paket 1.0.0 angenommen“ melden; bei Ablehnung bricht es ab und lässt das Zip unverändert.

Dieses Zip hebt man als `dist/vorgaenger-1.0.0.zip` auf (Kopie), es wird in Schritt 5 gebraucht.

## 4. Erste Version per FTP auf die Wegwerf-Subdomain

Der Ausgangsstand kommt wie bei der Erstinstallation per FTP, weil der Updater erst ab dieser Version existiert. Mit `deploy/.env` auf die Probe-Domain (Schritt 0):

```bash
./deploy.sh
```

Der Probelauf zeigt, was übertragen würde. Erst nach Prüfung (und Ja von Lutz) `./deploy.sh --jetzt`, dann `./deploy.sh --einrichten --probe` und `./deploy.sh --einrichten`, `/admin/setup` aufrufen, Konto mit Passwort und TOTP einrichten, `./deploy.sh --token-entfernen` (Ablauf wie `Erster-Start-Testserver.md`). Dann `/admin/system` ansehen und festhalten, was dort steht. Ein paar Seiten und Fotos anlegen und veröffentlichen, damit der Rückweg mit Datenbank etwas zum Zurückholen hat.

## 5. Testbau 1.0.1 bauen und signieren

Auf dem Zweig:

1. `app/src/Config.php`: `VERSION = '1.0.1'`; `CHANGELOG.md`: Zeile „1.0.1 Testbau Probelauf“.
2. Sichtbare Änderung außerhalb von `Update/` (z. B. ein Wort im Fuß der Systemseite oder der Version), damit man das neue Verhalten erkennt.
3. **Kern ändern**, damit die Wurzelsignatur geprüft wird (`app/src/Update/` zählt zum Vertrauenskern, Bericht 54 F3): eine reine Kommentarzeile in `app/src/Update/Version.php`.
4. Tests, Commit auf dem Zweig, `tools/release-zip.sh --pruefen`.
5. Signieren mit beiden Schlüsseln. Das Werkzeug fragt zuerst die Passphrase des Release-Schlüssels, dann die eigene des Wurzelschlüssels. `--vorgaenger` lässt den Prüfer feststellen, dass die Wurzelsignatur nötig ist:

```bash
tools/release-sign.sh sign dist/lichtkammer-1.0.1.zip --key ~/.lichtkammer-update/lk-release-1.key --root-key ~/.lichtkammer-update/lk-wurzel-1.key --vorgaenger dist/vorgaenger-1.0.0.zip
```

Erwartet: „Prüfer: Paket 1.0.1 angenommen (signiert von lk-release-1, Wurzelsignatur geprüft …)“. Ohne `--root-key` muss dasselbe Kommando mit `root_signatur_fehlt` abbrechen (Gegenprobe, einmal ausprobieren; das Zip bleibt dabei unverändert).

Optional ein zweiter Testbau `1.0.2` **ohne** Kernänderung, nur mit Release-Schlüssel (Normalfall eines Releases; ohne `--vorgaenger` fehlt dem Prüfer der Vergleich, deshalb dort das Zip von 1.0.1 angeben).

## 6. Update im Admin (Lutz, im Browser auf der Probe-Domain)

Verwaltung → Update: Zip `lichtkammer-1.0.1.zip` hochladen, Prüfung lesen, Jetzt aktualisieren (Passwort und Code), Schritte laufen lassen, Bestätigen, danach automatisch neu veröffentlichen. Prüfen: neue Version in `/admin/system`, Seite öffnet, Anmeldung geht, Bild und Galerie da, `built_version` gesetzt, Hinweisband verschwindet.

## 7. Rückweg nur Code

Neues Update 1.0.2 (oder dasselbe 1.0.1 nach Rückfall, wenn Version steigt: Testbau 1.0.2 bereitstellen) einspielen, danach „Zurück zur alten Version“, Option **nur Code**. Prüfen: alte Version läuft, Daten (Seiten, Fotos, Anmeldung) da, Band „neu veröffentlichen“ erscheint wieder.

## 8. Rückweg mit Datenbank

Vor dem Update eine **sichtbare Änderung** machen (neue Seite „Nach Update“). Update einspielen, dann zurück mit „Code und Datenbank“ (Passwort, Code, Haken). Erwartet: Die Seite „Nach Update“ ist weg (Datenbank der Zeit vor dem Update), alle Sitzungen beendet, danach `lichtkammer.sqlite.vor-ruecksicherung-<Zeit>` im Datenordner. Ist die Option nicht angeboten, weil das Schema gleich blieb, das im Bericht vermerken.

## 9. Absichtliche FTP-Rettung

1. Update starten und **mitten im Tausch abbrechen**: Schritt „Tauschen“ auslösen und sofort die Verbindung trennen (Tab schließen, Netz aus), sonst per Hand: im Webroot `app` in `app-defekt` umbenennen, `.htaccess` mit Unsinn überschreiben.
2. Zustand beschreiben: Was zeigt die Seite (nach 10 Minuten greift `index.php`, bei fehlendem `app/` sofort)? Schaltet der Guard von selbst zurück: Zeit messen.
3. Dann einmal wirklich von Hand nach `Update-Rettung.md` („Von Hand per FTP“): `app` umbenennen, `update/alt-<Kennung>/app` an die Stelle legen, aus `update/alt-<Kennung>/public` die Dateien `index.php` und `.htaccess` zurück. Kennung aus `update/state.json`. Prüfen, ob die Anleitung ohne Rätselraten reichte; Abweichungen in `Update-Rettung.md` und `INSTALL.txt` nachtragen.
4. Danach `/health`, Anmeldung, Seiten.

## 10. Messwerte eintragen (U0-Liste aus Bericht 54)

Ergebnisse in einen Bericht `docs/planung/55 Probelauf Update.md`; Vorlage:

| Nr. | Punkt | Wie messen | Ergebnis |
|---|---|---|---|
| 1 | Ordner umbenennen (Datenordner und `app/` nach `update/alt-…`) | Schritt „Tauschen“ im Update, Log `update/log.jsonl` | |
| 2 | `flock` auf `update/.lock` und `site/.lock` | `/admin/system` oder Update-Seite meldet „gesperrt“? | |
| 3 | `opcache_reset()` erlaubt; `opcache.validate_timestamps`, `revalidate_freq`; Sekunden bis neuer Code läuft | Meldung „Zwischenspeicher“ nach dem Tausch? Wie oft neu laden? | |
| 4 | `allow_url_fopen`, Selbstaufruf `LK_BASE_URL/health` (F6) | Hinweis zur Gegenprobe nach dem Tausch der `.htaccess` | |
| 5 | Rechte: Ordner 0755, Dateien 0644, `app/.env` 0600 und für PHP lesbar | FTP-Programm, Rechte nach dem Update | |
| 6 | `.htaccess`: Hoster-Zeilen (PHP-Handler) bleiben außerhalb des Blocks, neue Datei wird akzeptiert | Datei vor und nach dem Update vergleichen | |
| 7 | SQLite ≥ 3.27, `zip`, `sodium` | Update-Seite prüft vorher; `phpinfo` nicht nötig | |
| 8 | `upload_max_filesize`, `post_max_size` ≥ Paket (rund 1 MB Zip), `memory_limit`, `max_execution_time` | Update-Seite, Hochladen | |
| 9 | Datenordner außerhalb des Webroots, gleiches Dateisystem (sonst `rename_nicht_moeglich`) | Schritt „Vorbereiten“ ohne Fehler | |
| 10 | Voller Lauf: Update, Bestätigen, Neu veröffentlichen, Rückweg (Code, Code und Datenbank), FTP-Rettung | Schritte 6 bis 9 | |

Zusätzlich je Schritt die Dauer (Prüfung, Backup, Tausch, Migration), die größte Datenbank-Sicherung und die Zeit der Veröffentlichung messen.

## 11. Aufräumen

- Wegwerf-Subdomain und ihre Daten löschen (nach Rückfrage bei Lutz), `deploy/.env` wieder auf Produktion.
- Schlüssel: der Wurzelschlüssel vom Mac auf den Offline-Stick, Mac-Kopie sicher löschen; Release-Schlüssel sichern wie in `Update-Schluessel.md`.
- Echte öffentliche Schlüssel als eigener Commit auf `main` (ohne Testbau-Änderungen). Der Testbau-Zweig wird verworfen: `git switch main && git branch -D probe/update-probelauf`, `dist/` aufräumen (`dist-alt` zurück).
- Erst danach ist die Bedingung „voller Probelauf bestanden“ für das Release (Bericht 54) erfüllt. Release-Regeln F4 (Probe-Update der Vorgängerversion) und F5 (kein `backward_compatible_db=false` ohne eigene Probe) bleiben davor bestehen.

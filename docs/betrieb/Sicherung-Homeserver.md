# Sicherung vom Homeserver abholen

Der Homeserver holt die Sicherung selbst ab (Entwurf `41`). Er braucht nur ausgehendes HTTPS, keine offene Tür aus dem Netz.
Skript: `tools/sicherung-abholen.sh` (im Release-Zip und im Repository). Nötig: `bash`, `curl`, `tar`, `sha256sum`, dazu `flock` (auf Debian vorhanden).

Die Sicherung enthält alle Daten samt Originalen mit Aufnahmeort. **Der Zielordner gehört auf einen verschlüsselten Datenträger.** `LK_APP_KEY` gehört nicht dazu und liegt getrennt im Passwort-Manager.

## 1. Schlüssel erzeugen

Verwaltung → Sicherung → „Abruf für den Homeserver“: Name, Laufzeit, Passwort und Code. Der Schlüssel wird nur einmal angezeigt.

## 2. Einrichten (Debian, als root)

```bash
useradd --system --home-dir /var/lib/lichtkammer-abholen --create-home --shell /usr/sbin/nologin lichtkammer
install -D -m 755 sicherung-abholen.sh /opt/lichtkammer/sicherung-abholen.sh
install -d -m 700 -o lichtkammer -g lichtkammer /srv/sicherung/lichtkammer /etc/lichtkammer
install -m 600 -o lichtkammer -g lichtkammer /dev/null /etc/lichtkammer/token
```

Den Schlüssel mit einem Editor als einzige Zeile in `/etc/lichtkammer/token` eintragen (nicht mit `echo`, sonst steht er im Verlauf der Shell).

`/etc/lichtkammer/abholen.conf`:

```text
LK_URL=https://deine-seite.example
LK_ZIEL=/srv/sicherung/lichtkammer
LK_TOKEN_DATEI=/etc/lichtkammer/token
LK_PAKETE_TAEGLICH=30
LK_PAKETE_MONATLICH=12
# optional: wird nach jedem Erfolg aufgerufen (z. B. Push-Adresse von Uptime Kuma)
LK_WAECHTER_URL=
```

Weitere Werte mit Vorgabe: `LK_SCHEIBE_MB=32` (Stückgröße der Originale), `LK_MAX_WARTEN=1000` (längste Pause in Sekunden, die der Server verlangen darf), `LK_MAX_PAKET_MB=4096`, `LK_MAX_ORIGINAL_MB=1024`.

## 3. Ausprobieren

```bash
runuser -u lichtkammer -- /opt/lichtkammer/sicherung-abholen.sh -c /etc/lichtkammer/abholen.conf --trocken
```

Danach ohne `--trocken`. Der erste Lauf holt alle Originale und kann Stunden dauern; nach einem Abbruch macht der nächste Lauf weiter.
Pro Viertelstunde sind höchstens 2 Pakete und 600 Original-Abrufe möglich, pro Tag 6 Pakete. Bei einer kurzen Pause wartet das Skript selbst.

## 4. Täglich laufen lassen

Entweder systemd (holt verpasste Läufe nach) oder Cron.

`/etc/systemd/system/lichtkammer-abholen.service`:

```ini
[Unit]
Description=Lichtkammer: Sicherung abholen
After=network-online.target
Wants=network-online.target

[Service]
Type=oneshot
User=lichtkammer
ExecStart=/opt/lichtkammer/sicherung-abholen.sh -c /etc/lichtkammer/abholen.conf
UMask=0077
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
ReadWritePaths=/srv/sicherung/lichtkammer
```

`/etc/systemd/system/lichtkammer-abholen.timer`:

```ini
[Unit]
Description=Lichtkammer: Sicherung täglich abholen

[Timer]
OnCalendar=*-*-* 03:15:00
Persistent=true
RandomizedDelaySec=15min

[Install]
WantedBy=timers.target
```

```bash
systemctl daemon-reload && systemctl enable --now lichtkammer-abholen.timer
```

Ergebnis ansehen: `journalctl -u lichtkammer-abholen`.

Cron statt systemd, `/etc/cron.d/lichtkammer-abholen`:

```text
15 3 * * *  lichtkammer  /opt/lichtkammer/sicherung-abholen.sh -c /etc/lichtkammer/abholen.conf >> /var/lib/lichtkammer-abholen/abholen.log 2>&1
```

## 5. Was entsteht

```text
/srv/sicherung/lichtkammer/
  pakete/2026-11-21T031500/   MANIFEST.json, lichtkammer.sqlite, originals.sha256, files/
  originale/xx/…              alle Originale, gemeinsam für alle Pakete
  letzter-erfolg              Zeitpunkt (UTC)
```

Behalten werden das neueste Paket der letzten 30 Tage mit Lauf und das erste der letzten 12 Monate. Originale werden nie gelöscht, auch wenn ein Foto auf dem Server gelöscht wurde.

Weil nie gelöscht wird, wächst `originale/` nur. Das Skript prüft alles, was der Server schickt, bevor es etwas ablegt; die Menge kann es aber nicht begrenzen: Ein übernommener Webserver könnte erfundene Originale liefern, bis der Datenträger voll ist. Darum gehört der Zielordner auf ein eigenes Dateisystem (oder ein eigenes Volume im LXC), nicht auf die Systemplatte.

## 6. Prüfen (wöchentlich)

```bash
runuser -u lichtkammer -- /opt/lichtkammer/sicherung-abholen.sh -c /etc/lichtkammer/abholen.conf --pruefen
```

Vergleicht jedes Original mit der Liste des Servers. Eine beschädigte Datei wird als `….defekt-<Zeit>` beiseitegelegt; der nächste Lauf holt sie neu.

## 7. Wiederherstellen

Nie einen Paketordner oder `originale/` direkt einem Container oder Server geben: Beim Einspielen werden Originale verschoben. Erst eine Kopie bereitstellen:

```bash
/opt/lichtkammer/sicherung-abholen.sh --bereitstellen /srv/sicherung/lichtkammer/pakete/<Zeit> /srv/sicherung/wiederher
```

Das legt einen vollständigen Wiederherstellungsordner an und prüft jede Prüfsumme (`--hart`: harte Verknüpfungen statt Kopien, spart Platz auf demselben Dateisystem). Weiter nach `docs/betrieb/Wiederherstellung.md` im Repository; dort liegt auch die Probe (`tools/restore-probe.sh /srv/sicherung/wiederher`).

Der Ordner ist nur für seinen Besitzer lesbar. In einen Docker-Container kommt er am einfachsten als Strom:

```bash
tar -C /srv/sicherung/wiederher -cf - . | docker compose exec -T -u www-data lichtkammer sh -c 'mkdir -p /var/lib/lichtkammer/data/restore && tar -xf - -C /var/lib/lichtkammer/data/restore'
```

Danach den Ordner `wiederher` wieder löschen. Nach einer Wiederherstellung sind alle Sicherungs-Schlüssel ungültig: neuen erzeugen und in `/etc/lichtkammer/token` eintragen.

## Wenn etwas nicht geht

| Meldung | Bedeutung |
|---|---|
| `401` | Schlüssel abgelaufen, widerrufen oder falsch. |
| `ping: 404` | Auf dem Server gibt es keinen gültigen Schlüssel, oder `LK_URL` stimmt nicht. Sperren, Zurücksetzen oder Herabstufen des Kontos, das den Schlüssel erzeugt hat, widerruft ihn; das Band im Admin sagt es. |
| „auf dem Server fehlen … Original(e)“ | Der Server hat Fotos in der Datenbank, deren Original nicht mehr als Datei da ist. Das Paket ist abgelegt, der Lauf zählt aber nicht als Erfolg, und ältere Pakete werden nicht gelöscht. Im Admin unter Verwaltung → Sicherung nachsehen; die Originale liegen meist noch unter `originale/`. |
| `429` und lange Pause | Zu viele Abrufe; am nächsten Tag noch einmal. Warst du das nicht, im Admin nachsehen und den Schlüssel widerrufen. |
| „unerlaubte Zeile“, „unerlaubten …“ | Die Antwort des Servers sieht nicht nach Lichtkammer aus. Nichts davon wurde benutzt; Server prüfen. |

Kommt `401`, obwohl der Schlüssel stimmt: Der Webserver reicht den Kopf `Authorization` nicht durch (auf all-inkl noch nicht gemessen).

# Update im Admin: Rettung und Ablauf (für Betreiber)

Stand 18.12.2026 (Block 2, Entwurf 15 Abschnitt 10, Punkte T1 bis T6, A1 bis A4). Die Oberfläche steht unter Verwaltung → Update (Block U4, nur Administratoren); dieses Dokument beschreibt, was der Tausch auf dem Server tut und wie man ihn per FTP rückgängig macht.

## Was wo liegt

Alles Vorbereitete liegt **außerhalb des Webroots** im Daten-Ordner (`LK_DATA_DIR`) unter `update/` (Rechte 700):

| Pfad | Inhalt |
|---|---|
| `update/state.json` | Kennung, Phase, Zeit (keine Pfade) |
| `update/neu-<Kennung>/` | entpackter neuer Stand (wird beim Tausch verbraucht) |
| `update/alt-<Kennung>/app` | der **alte** Programmordner `app/` |
| `update/alt-<Kennung>/public/…` | die alten Dateien aus dem Webroot (`index.php`, `.htaccess`, `assets/…`) |
| `update/db-vor-<Kennung>.sqlite` | Datenbankkopie unmittelbar vor dem Tausch |
| `update/pending.json` | Frist (10 Minuten) bis der neue Stand bestätigt sein muss |
| `update/maintenance.json` | Wartungsmodus (erlischt nach 10 Minuten) |
| `update/log.jsonl` | ein Eintrag je Schritt (nur anhängen) |
| `update/verworfen-<Kennung>…` | der verworfene neue Stand nach einer Rückstellung |
| `<Webroot>/.lk-update` | Hinweisdatei für `index.php` (zeigt auf `update/` und `app/`); nur während der Frist |

## Phasen

`entpackt` → `gesichert` → `getauscht` → `migriert` → `bestaetigt` (oder `zurueckgestellt`, `abgebrochen`). Jeder Schritt ist wiederholbar: nach einem Abbruch (PHP-Zeitgrenze, Verbindung weg) macht der nächste Aufruf dort weiter oder stellt zurück.

## Wenn etwas schiefgeht

1. **Meist nichts tun:** Läuft der neue Stand nicht an, schaltet `index.php` nach 10 Minuten (bei fehlendem `app/` sofort) auf den alten Code zurück. Die Datenbank bleibt, wie sie ist.
2. **Von Hand per FTP**, wenn auch das nicht greift: Im Webroot `app` umbenennen; `update/alt-<Kennung>/app` an die Stelle von `app` legen; aus `update/alt-<Kennung>/public` die Dateien `index.php` und `.htaccess` (und bei Bedarf `assets/`) in den Webroot zurücklegen. Die Kennung steht in `update/state.json`.
3. **Datenbank:** Wurde schon migriert und der alte Code läuft nicht mit der neueren Datenbank (im Änderungsverlauf als „nicht rückwärtsverträglich“ genannt), steht die Kopie `update/db-vor-<Kennung>.sqlite` bereit. Sie wird **nie automatisch** eingespielt: Eingaben seit dem Update gingen dabei verloren. Das Einspielen gibt es nur im Rückweg unter Verwaltung → Update („Code und Datenbank zurück“, mit Passwort und Code, nach ausdrücklicher Bestätigung). Die ersetzte Datenbank bleibt als `lichtkammer.sqlite.vor-ruecksicherung-<Zeit>` im Datenordner liegen, alle Sitzungen werden beendet. Von Hand: Datei `update/db-vor-<Kennung>.sqlite` an die Stelle von `lichtkammer.sqlite` kopieren (vorher die Seite sperren; die Dateien `…-wal`/`…-shm` daneben entfernen). **Achtung bei diesem Weg von Hand:** Sitzungen und Sicherungs-Schlüssel aus der Kopie gelten dann wieder, auch später widerrufene. Danach unter Verwaltung → Sicherung alle Schlüssel widerrufen und neu erzeugen und bei den Konten die Sitzungen beenden.

## Was das Update nie anfasst

`app/.env` und alles Eigene in `app/`, was nicht zur installierten Version gehört, wird in den neuen Ordner **kopiert und geprüft**; fehlt die `.env`, wird nicht getauscht. Zeilen in der `.htaccess` außerhalb des Blocks `# BEGIN Lichtkammer … # END Lichtkammer` bleiben. Datenordner, Originale und `media/` werden nicht berührt.

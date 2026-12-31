# Bericht: Sicherung per Token, Block 1 (T1 und T2)

Stand: 31.12.2026. Gebaut nach Entwurf `41` einschließlich Abschnitt 12 (P1 bis P10). Sonnet 5.6. Nichts auf dem Server, nichts gepusht.
Die Nummer 57 war durch den Passkey-Entwurf belegt, daher 58.

## Was gebaut ist

- **Migration 12:** Tabelle `backup_tokens`, nur additiv.
- **Schlüssel:** `Backup/Tokens` (Erzeugen, Widerrufen, Prüfen, Zähler, Hinweise). Abschnitt „Abruf für den Homeserver“ auf `/admin/sicherung`, Hinweisband, Systemprüfung, Kopierknopf (`public/assets/js/kopieren.js`).
- **Vier Wege:** `Admin/BackupApi` (`ping`, `paket`, `liste`, `original/{id}`), eigene Hülle direkt am Router, ohne Sitzung und Cookie. Die Range-Behandlung ist eine gemeinsame Methode mit dem Browserweg (`rangeFile`).
- **Widerruf von außen:** `Restore` verwirft die Tabelle, `Update/DbRestore` löscht die Schlüssel, Zurücksetzen und Notfall-Reset widerrufen die Schlüssel des Kontos.
- **Protokoll:** fünf neue Ereignisse; im Detail steht nur die Kennung, nie der Name.
- **Tests:** `tests/sicherungstoken.php`.

## Abweichungen und Ergänzungen zum Entwurf

1. Zwei zusätzliche Spalten: `once_hash` (kein zweiter Schlüssel durch erneutes Absenden, P10) und `last_orig_at` (nötig für „einmal je Lauf“, P6).
2. „Über 24 Stunden“ (P1): Die Grenze von 6 Paketen gilt je Kalendertag (UTC, Spalten `pkg_day`, `pkg_count`). Die **Hinweise** zählen dagegen aus dem Protokoll die letzten 24 Stunden, damit der nächtliche Lauf des Homeservers sie nicht löscht.
3. „Zuletzt benutzt“ und die Spalte „Abrufe“ werden höchstens einmal je Minute fortgeschrieben (P6). „Abrufe“ zählt also ungefähr benutzte Minuten, nicht Anfragen.
4. Der Wartungsmodus wird vor der Schlüsselprüfung beantwortet (503, ohne Schreiben).
5. Der fertige Testbefehl nutzt `curl -H @kopf.txt`, der Schlüssel steht nicht im Befehl.

## Tests

2 325 Prüfungen, 0 Fehler (Docker-Image `lichtkammer-test`, `/tmp` als tmpfs, weil der Lauf bei ausgelasteter Platte sonst kaum vorankam).

### Nach roten Läufen geändert (für Opus und Fable zum Gegenlesen)

| Test | Vorher | Nachher | Grund |
|---|---|---|---|
| `tests/media.php`, „Schema: Version“ | 11 | 12 | Migration 12 ist neu. |
| „Adresswechsel ins Protokoll“ | genau 1 Eintrag insgesamt | genau 1 Eintrag **mehr** als vorher | Gegenprobe und Sperrtests rufen vorher schon von anderen Adressen ab. |
| „Zurücksetzen widerruft“ (P9) | Aufbau mit einer Konto-Nummer, die es nicht gibt | Aufbau mit zweitem Administrator; Erwartung unverändert | Fremdschlüssel-Fehler im Testaufbau. |
| Hilfen `$form`, `$count` | `$form` hielt den alten Browser fest, `$count` überschrieb den Prüfungszähler | behoben, `$count` heißt `$events` | Fehler im Testaufbau, keine Erwartung geändert. |

**Ein roter Test war ein Fehler im Code** (P1): `MAX(max_photo_id, ?)` verglich den als Text gebundenen Wert, dadurch sank die höchste Foto-Nummer und Wiederabrufe zählten nicht. Jetzt `CAST(? AS INTEGER)`; die Erwartung blieb, dazu kam ein eigener Test („höchste Foto-Nummer sinkt nicht“). Am Code für P2 bis P4 und P9 war nach den Läufen nichts zu ändern.

Schwache Stelle: Der Test „abgelaufen“ lässt 401 oder 404 zu (404, wenn zu diesem Zeitpunkt gar kein Schlüssel mehr gilt).

## Offen

- **Entscheidung für die Prüfung:** Wird ein Konto gesperrt oder zum Redakteur und später wiederhergestellt, gelten seine nicht widerrufenen Schlüssel wieder. Das entspricht 3.3 (Prüfung bei jedem Gebrauch). Soll das Sperren widerrufen, ist das eine kleine Änderung.
- `ping` und `liste` haben keine eigene Mengenbegrenzung (der Entwurf nennt keine).
- Nicht gebaut (nicht Teil des Auftrags): `tools/sicherung-abholen.sh`, `docs/betrieb/Sicherung-Homeserver.md` (T4, P7, P8), Messung auf all-inkl (T5), Versionsnummer, Release.
- Nicht im Browser angesehen (Oberfläche, Kopierknopf).
- Prüfung durch Opus, danach Fable.

## Release

Die Änderung an `app/src/Update/DbRestore.php` (Vertrauenskern) heißt: Das Release mit diesem Baustein braucht die **Wurzelsignatur**.

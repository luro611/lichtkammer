# Prüfung: Code Restpunkte und Sicherung per Token

Stand: 31.12.2026. Geprüft: Commits `a413a9f..d711b2a`, also Einzel-Upload und H3, H8, H10 (`1d5b744`) und Sicherung per Token (`1b57733`, `0a8b955`, `618517e`, `d711b2a`), gegen Entwurf `41` mit Abschnitten 12 und 13, Prüfung `56`, Bericht `58`.
**Modell:** Prüfung durch einen Opus-Agenten; die Hauptsitzung startete auf Sonnet 5.6 und wurde während der Prüfung auf Opus 5.6 umgestellt.
Kein Server, nichts hochgeladen, nichts gepusht.

## 1. Urteil

**In Ordnung, weiter zur Fable-Prüfung.** Kein Befund „hoch“. Ein Befund „mittel“ (B1) und acht „niedrige“ sind behoben; was davon keinen Test hat, steht dabei. Einen Weg an der Schlüsselprüfung vorbei habe ich nicht gefunden: Ein Schlüssel öffnet nur die vier vorgesehenen Wege, und die liefern nur aus. Offen sind Hinweise und zwei Fragen an Lutz. Vor dem ersten echten Schlüssel bleibt die Messung auf all-inkl (T5) Bedingung.

## 2. Befunde, behoben

| Nr. | Einstufung | Befund und Szenario | Lösung |
|---|---|---|---|
| B1 | mittel | **Alle Signale zu den Originalen ließen sich umgehen.** Gezählt und protokolliert wurde nur ein Abruf ab Byte 0. Ein Dieb mit gestohlenem Schlüssel fragt `Range: bytes=1-` ab, bekommt jedes Original bis auf das erste (bekannte) Byte, und es entsteht weder ein Eintrag `backup_originals` noch ein Wiederabruf. Genau dafür war P1 gedacht. | Gezählt wird jetzt auch, wenn ein **anderes** Foto als zuletzt an der Reihe ist (neue Spalte `last_orig_id`). Weitere Stücke desselben Fotos zählen wie bisher nicht. Test. |
| B2 | niedrig | **Adresswechsel: höchstens ein Eintrag je Tag.** Bekommt der Homeserver täglich eine neue Adresse (üblich am DSL-Anschluss), verbraucht er nachts den einen Eintrag; ein fremder Abruf am selben Tag hinterlässt keine Spur. | Ein Eintrag je Adresse und Tag, höchstens 10 je Schlüssel und Tag. **Abweichung vom Wortlaut in P1.** Test. |
| B3 | niedrig | **Die Sicherung konnte still enden.** Läuft der letzte Schlüssel ab oder verliert sein Konto die Rolle, gab es im Admin kein Hinweisband mehr (nur bei aktivem Schlüssel) und auf dem Homeserver nur eine Fehlermeldung im Journal. | Ohne aktiven Schlüssel sagt das Band, welcher Schlüssel nicht mehr gilt, bis er widerrufen oder ein neuer erzeugt ist. Test. |
| B4 | niedrig | **H3 war nicht vollständig.** Aus `photos.token`, `files.token`, `galleries.slug` und `pages.slug` entstehen beim Aufbereiten und Veröffentlichen Datei- und Ordnernamen. Eine veränderte Sicherung mit `slug = ../../../public/x` ließe die App eine HTML-Datei außerhalb des Bauordners schreiben. Voraussetzung wie bei H3: Einrichtungs-Token und FTPS. | Die vier Spalten werden mitgeprüft. Muster mit den Stellen verglichen, die sie schreiben (`Library`, `Files`, `slugify`). Tests. |
| B5 | niedrig | **Abbruch beim Einspielen.** `Restore` löschte Sitzungen und Schlüssel erst nach dem Tausch der Datenbank. Scheitert dazwischen die Migration (oder bricht PHP ab), läuft die eingespielte Datenbank mit allen alten, auch später widerrufenen Schlüsseln; ein zweiter Versuch ist wegen der vorhandenen Konten gesperrt. | Sitzungen, vertraute Geräte und Schlüssel werden schon aus der Arbeitskopie entfernt. Test mit absichtlich scheiternder Migration. |
| B6 | niedrig | **Abhol-Skript.** Nach Stromausfall oder `kill -9` blieb `.arbeit.…` für immer liegen: mit dem Schlüssel im Klartext (Rechte 600) und bis zu einem ganzen Paket. Außerdem: führende Nullen in der Liste des Servers brachten die Rechnung durcheinander, und bei leerer Aufbewahrungsliste wären alle Pakete gelöscht worden (nur denkbar, nicht nachgestellt). | Reste werden nach dem Setzen der Sperre entfernt (Test); Zahlen nur ohne führende Null; leere Liste bricht ab (beides ohne eigenen Test). |
| B7 | niedrig | **H10 hatte eine zweite Stelle.** Die Seite „Veröffentlichen“ setzt nach ihrem Probelauf „nichts offen“; wurde währenddessen gespeichert, verschwand das Band. Außerdem zählte schon das Ansehen dieser Seite als Speichern. | Gleicher Vergleich wie in H10; nur echtes Speichern zählt. Test nur für den zweiten Teil; das Wettrennen selbst ist nicht nachgestellt. |
| B8 | niedrig | **Migration 12 und die ganze Funktion fehlten im `CHANGELOG.md`**, obwohl Migrationen dort immer genannt werden. Der Text wird im Release und auf der Update-Seite gezeigt. | Eintrag ergänzt. |
| B9 | niedrig | **Das Testskript ließ je Lauf anonyme Docker-Volumes liegen** (`docker rm` ohne `-v`). **Und es war unzuverlässig:** Zwei Läufe in derselben Sekunde ergaben „Paketordner … gibt es schon“ (drei Läufe hintereinander rot, davor einer grün). Das Abhol-Skript verhält sich dabei richtig. | Beides behoben, Volumes nachgezählt, danach fünf Läufe grün. Die schon vorhandenen sind nicht gelöscht, das braucht ein Ja von Lutz. |

Migration 12 wurde dafür direkt ergänzt (eine Spalte). Das geht, weil sie auf keinem Server liegt und nicht gepusht ist. Eine lokale Testdatenbank mit dem alten Stand von Migration 12 muss neu angelegt werden.

## 3. Hinweise, nicht geändert

- **H-a, `DbRestore`:** Scheitert dort das Löschen der Schlüssel, steht das nur in `update/log.jsonl` (`backup_tokens_removed: false`), die Oberfläche sagt trotzdem „bitte neu erzeugen“. Sehr unwahrscheinlich (die Datei wurde gerade geschrieben), aber es scheitert offen statt geschlossen. Vor dem Tausch zu löschen wie in B5 hieße: Ein Fehler dort ließe alten Code auf neuer Datenbank. Bewusst Fable überlassen, weil Vertrauenskern.
- **H-b, Rettung von Hand:** Wer nach `Update-Rettung.md` die Datenbankkopie per FTP zurücklegt, holt Sitzungen und widerrufene Schlüssel zurück. Das kann Code nicht verhindern; die Anleitung sagt es jetzt.
- **H-c:** Wer langsam stiehlt (unter 20 Originale am Tag), fällt nur über die Adresse auf. So entworfen.
- **H-d:** `ping` und `liste` haben keine Mengengrenze. `liste` prüft jede Datei auf der Platte; das kann nur, wer einen gültigen Schlüssel hat.
- **H-e:** Ein sehr großes Paket passt nicht in 55 Sekunden (`--max-time`). Das Skript bricht dann nach Wiederholungen mit Fehler ab und verbraucht dabei Pakete der Tagesgrenze. Gehört zu T5.

## 4. Schlüssel und Rechte, alle Wege

| Weg | Ergebnis |
|---|---|
| Erzeugen | Nur Administrator, mit Passwort und Code, CSRF, Einmal-Wert; höchstens 3. In Ordnung. |
| Widerruf | Sofort wirksam, mit Protokoll. |
| Sperren | Widerruft endgültig, in derselben Transaktion (Entscheidung von Lutz). |
| Zurücksetzen, Notfall-Reset | Widerrufen (P9). |
| Löschen eines Kontos | Gibt es nicht. |
| Herabstufen | Schlüssel gilt sofort nicht mehr, **lebt aber wieder auf**, wenn das Konto später wieder Administrator wird. Frage 1. |
| Ablauf | Bei jedem Gebrauch geprüft. |
| Ratenbegrenzung | Gültiger Schlüssel wird von Fehlversuchen nie gesperrt; die Anmeldung wird nicht mitgebremst; Schreibvorgänge durch Fremde begrenzt. |
| Protokoll | Nur Kennung, nie Name oder Schlüssel; Kette heil. |
| `Authorization` unter Apache | `.htaccess` und `Request::header()` passen zusammen; im Docker-Image über einen TLS-Proxy bestätigt. Auf all-inkl nicht gemessen (T5). |
| Wartungsmodus | 503 vor der Schlüsselprüfung, ohne Schreiben. |
| Einspielen, Update-Rückweg | Verwerfen alle Schlüssel (siehe B5, H-a, H-b). |

## 5. Geänderte Testerwartungen aus Bericht 58

- Schema 11 → 12: berechtigt.
- „Adresswechsel“ von „genau 1“ auf „1 mehr als vorher“: als Aufbau berechtigt. Die Erwartung selbst schrieb aber die Schwäche B2 fest und ist jetzt anders.
- „Zurücksetzen widerruft“ mit echtem zweiten Konto: berechtigt, Erwartung unverändert.
- `$form` und `$count`: Fehler im Testaufbau, berechtigt.
- „abgelaufen: 401 oder 404“: war zu weich. Jetzt zwei genaue Prüfungen (404 ohne anderen gültigen Schlüssel, 401 mit).
- „Fortsetzen zählt nicht“ (`bytes=10-`) war richtig, deckte aber B1 nicht auf; Gegenstück ergänzt.
- `tests/medien.php` (Text „Zum Hochladen wird JavaScript gebraucht“ durch das Formular ersetzt): berechtigt.

## 6. Upload und Einspielen

- **Einzel-Upload:** Derselbe Weg wie beim Upload in Stücken, also gleiche Prüfung am Inhalt, gleiche Grenzen, Rechte und CSRF. Der Dateiname ist nur Anzeigename. Die Meldung zu `post_max_size` kommt nach der Anmeldung und nimmt nichts an. Kein Befund.
- **H8:** Sperre greift; Bilder, PDF und SVG bleiben erreichbar. Auf all-inkl nicht geprüft.
- **`restore-probe.sh`:** Der tar-Strom ist richtig, Fehler werden erkannt (`pipefail`). Mit einer echten, von Hand geladenen Sicherung nicht probiert.
- **`sicherung-abholen.sh`:** Liste und Paket werden vor der Benutzung geprüft; der Schlüssel steht nicht in Argumenten oder Ausgaben. Befunde: B6.

## 7. Lehnt ein älterer Updater das neue Paket ab?

**Ja, aber es betrifft keine bekannte Installation.**

- **Version 1.0.0 hat keinen Updater.** Tag `v1.0.0` zeigt auf `99cbe9c` (18.12.2026). `git ls-tree -r v1.0.0` enthält kein `app/src/Update/`; der Weg `/admin/update` fehlt. Der erste Commit dazu, `9beae4a`, ist kein Vorfahr des Tags.
- **Er ist nirgends veröffentlicht:** Kein Tag und kein entfernter Zweig enthält `9beae4a` (`origin/main` steht auf `32f1234`, lokaler Stand der Fernzweige).
- **Er könnte auch nichts annehmen:** `PublicKey.php` enthält bis heute nur Platzhalter, damit ist kein Paket gültig signiert.
- **Nachgestellt:** Die Regeln vor der Änderung lehnen `tools/sicherung-abholen.sh` mit `pfad_nicht_erlaubt` ab.

`br-foto.com` läuft laut `CLAUDE.md` auf 1.0.0 (nicht auf dem Server nachgesehen). Das nächste Release kommt dort ohnehin per FTP und bringt die neuen Regeln mit. Betroffen wäre nur eine Wegwerf-Installation für den Probelauf mit einem Stand zwischen `9beae4a` und `618517e`; dass es eine gibt, ist nicht belegt. Sie müsste neu aufgesetzt werden.

**Für später:** Sobald ein Release mit Updater draußen ist, bricht jeder weitere neue Pfad außerhalb von `app/` und `public/` das Update aller älteren Installationen. Neue Beilagen dann nicht mehr ins Update-Paket legen oder eine Zwischenversion vorschalten.

## 8. Tests

Die Endzahlen sind auf einem sauberen Export von Commit `0e0bb5f` gemessen, ohne die Änderungen der zweiten Opus-Sitzung (Bericht 60), die zu diesem Zeitpunkt uncommittet im Arbeitsordner lagen.

- `tests/run.php` vorher: 2 328 Prüfungen, 0 Fehler. **Nachher: 2 339 Prüfungen, 0 Fehler.**
- Gegenprobe, neue Tests gegen den alten Code: 10 Fehler. B1 bis B5 waren also echt.
- `tools/sicherung-abholen-test.sh --mit-probe`: 39 bestanden, 0 Fehler; Probe A 8 bestanden, 2 übersprungen (Schritte mit Anmeldung).
- Release-Zip aus diesem Stand gebaut (`release-zip.sh --pruefen`, in einem Klon): beide Werkzeuge liegen darin; neue Regeln 198 Dateien, 0 abgelehnt; alte Regeln 2 abgelehnt. Ohne Manifest und Signatur (kein PHP am Mac).
- Nicht geprüft: Browser (Oberfläche, Kopierknopf), all-inkl, systemd-Lauf, Halbieren der Scheibe.

## 9. Fragen an Lutz

1. **Herabstufen:** Soll es die Sicherungs-Schlüssel des Kontos auch endgültig widerrufen, wie das Sperren? Empfehlung: ja. Offene Einladungen verfallen beim Herabstufen schon heute. Eine Zeile in `Accounts::setRole` und ein Test.
2. **Gibt es schon eine Wegwerf-Installation** mit „Update im Admin“? Wenn ja, vor dem Probelauf neu aufsetzen (Abschnitt 7).

## 10. Für die Fable-Prüfung

1. B1 und B2 in `Backup/Tokens` und `Admin/BackupApi`: Reichen die Signale jetzt, und ist die Abweichung von P1 in Ordnung?
2. H-a: `Update/DbRestore` soll beim Löschen der Schlüssel offen oder geschlossen scheitern?
3. `Update/PackagePolicy`: zwei feste Pfade unter `tools/`, geprüft und nie installiert. Das Release braucht die **Wurzelsignatur** (`DbRestore` und `PackagePolicy` gehören zum Vertrauenskern).
4. `apiGuard`: Reihenfolge Transport, Methode, Wartung, „kein aktiver Schlüssel“, Prüfung; Gegenprobe über alle Wege.
5. `Restore::checkPaths` mit den vier neuen Spalten: Lehnt es irgendeine echte Sicherung ab? Vor dem Release einmal mit der echten Sicherung von br-foto probieren.
6. `sicherung-abholen.sh`: Prüfung von Liste und Paket gegen einen übernommenen Server.

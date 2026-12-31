# Prüfung (Fable): Code Sicherung per Token

Stand: 31.12.2026. **Modell: Fable 5.2** (`claude-fable-5-2`). Die Sitzung startete auf Opus 5.6 und hat dort nichts geprüft; die Prüfung lief erst nach dem Umstellen.
Geprüft: Stand `94e54e2`, Diff `423084a..94e54e2` über `Admin/BackupApi`, `Admin/BackupPages`, `Backup/*`, `Auth/*`, `Update/*`, Vorlage `admin/backup.php`, `tools/*`, `tests/sicherungstoken.php`. Maßstab: Entwurf `41` (Abschnitte 12 bis 14), Prüfung `56`, Baubericht `58`, Prüfberichte `59` und `60`.
Nichts auf einem Server, nichts gepusht, kein Tag.

## 1. Urteil

**Der Baustein darf ins Release, mit den Bedingungen aus Abschnitt 5.** Kein Befund „hoch“. Einen Weg an der Schlüsselprüfung vorbei habe ich nicht gefunden: Der Schlüssel öffnet nur die vier Wege, die liefern nur aus, und nichts davon berührt Sitzungen oder Konten.

Gefunden und behoben: ein Befund „mittel“ im Abhol-Skript (F1) und zwei „niedrige“ (F2, F3; F3 ist der offene Punkt D3 mit H-a). Eine Sache braucht eine Entscheidung von Lutz (E1).

## 2. Befunde, behoben

| Nr. | Einstufung | Befund | Lösung und Beleg |
|---|---|---|---|
| F1 | mittel | **Abhol-Skript: Die Liste des Servers wurde mit `awk` geprüft, aber mit `bash` gelesen.** Beide lesen eine Zeile mit NUL-Byte verschieden. Das `awk` von macOS und BSD hört am NUL-Byte auf und sieht einen gültigen Pfad; `bash` überliest das NUL-Byte und bekommt `ab/….jpg/../../../../irgendwo`. Ein übernommener Webserver hätte so auf dem abholenden Rechner **eine Datei mit eigenem Inhalt an beliebiger Stelle** anlegen können (alles, was das Dienstkonto schreiben darf). Auf Debian mit `mawk`, `gawk` oder `busybox awk` (der beschriebene Weg) wird die Zeile abgelehnt; dort war es nicht ausnutzbar. Betroffen: macOS (hat inzwischen `sha256sum`, das Skript läuft dort) und BSD. | Die Liste wird jetzt mit demselben `read` der `bash` geprüft, das sie später benutzt (ein Muster für die ganze Zeile, `LISTE_RE`), und vorher auf fremde Bytes. `awk` prüft die Liste nicht mehr. Nachgestellt: `awk` 20200816 von macOS und `original-awk` in Debian nehmen die Zeile an, die drei anderen lehnen ab. Zwei Tests im Skript-Test (NUL-Byte, fünftes Feld). Der Test läuft auf Debian; dort hätte auch die alte Fassung abgelehnt, die Gegenprobe gegen den alten Code gibt es also nur von Hand. |
| F2 | niedrig | **Abhol-Skript: dünn besetzte Datei im Paket.** Ein unkomprimiertes `tar` kann einen Eintrag enthalten, der Terabytes nennt und nichts belegt (sparse). Die Prüfung aus Bericht 60 (nur unkomprimiert) fängt das nicht, `tar -tvf` zeigt ihn als gewöhnliche Datei. Beim Auspacken passiert noch nichts; beim späteren Kopieren oder Einspielen würde die Größe wirklich geschrieben. | Nach dem Auspacken: nur gewöhnliche Dateien und Ordner, keine Datei größer als das Archiv selbst. Test. |
| F3 | niedrig | **Update-Rückweg (D3 aus Bericht 60, H-a aus Bericht 59).** `Update/DbRestore` ließ `trusted_devices` stehen: Ein „vertrautes Gerät“, das nach dem Update beendet wurde, galt nach dem Rückweg wieder (bis zu 24 Stunden, erspart nur den Code, nicht das Passwort). Und das Löschen von Sitzungen und Schlüsseln geschah **nach** dem Tausch und scheiterte offen: Ging es schief, stand das nur in `update/log.jsonl`, die Seite sagte trotzdem „bitte neu erzeugen“, und ein widerrufener Schlüssel galt wieder. | Sitzungen, vertraute Geräte und Schlüssel werden jetzt **in der Kopie entfernt, bevor sie an die Stelle der Datenbank tritt**, und nachgezählt. Gelingt das nicht, wird nichts ersetzt (Grund `zugaenge`, Meldung „Die Datenbank wurde nicht verändert“). Fünf Prüfungen (alle drei Tabellen leer, Sicherung im WAL-Modus, geschlossen scheitern, keine Reste, Aufbau); drei davon schlagen gegen den Stand `94e54e2` fehl. Siehe Abschnitt 3. |

Dazu zwei Textänderungen ohne Befundnummer: Die Update-Seite sagt jetzt vor und nach dem Rückweg, dass auch Sperren, Rollen und Passwörter auf den Stand vor dem Update zurückgehen und kein Gerät mehr als vertraut gilt. Die Anleitung für den Homeserver empfiehlt ein eigenes Dateisystem für den Zielordner (Hinweis N2).

## 3. Zu D3 und H-a: warum geschlossen scheitern

Bericht 59 hat die Frage offen gelassen, weil ein Fehler vor dem Tausch „alten Code auf neuer Datenbank“ hinterlässt. Das stimmt, aber diese Fehlerklasse gibt es an derselben Stelle schon: Scheitert das Kopieren der Sicherung, wird ebenfalls nichts ersetzt und die Seite sagt es. Das Entfernen der Zugänge aus der frisch geschriebenen Kopie kann praktisch nur aus denselben Gründen scheitern (Platz, Rechte), und die sind vorher geprüft. Der Preis ist also klein; der Gewinn ist eine klare Zusage: **Eine zurückgespielte Datenbank geht nie mit alten Zugängen in Betrieb.** Das ist der Sinn von P5.

Technisch: Die Kopie wird dafür in den Journal-Modus DELETE gestellt, damit nach dem Schließen alles in der einen Datei steht, die umbenannt wird (bei WAL läge es sonst in einer Nebendatei). Die App stellt ihren Modus beim nächsten Öffnen wieder ein.

Nicht zu beheben, nur zu sagen: Ein Rückweg mit Datenbank nimmt **alles** zurück, auch eine Sperre, eine Herabstufung oder einen Passwortwechsel seit dem Update. Das steht jetzt auf der Seite. Wer nach `Update-Rettung.md` die Datenbankkopie von Hand per FTP zurücklegt, umgeht auch die neue Löschung (H-b aus Bericht 59, steht in der Anleitung).

## 4. Braucht eine Entscheidung von Lutz

**E1 (mittel): Die Hinweise auf einen gestohlenen Schlüssel sind nur 24 Stunden sichtbar.**
„Ungewöhnlich oft die Sicherung geholt“ und „viele Originale erneut abgerufen“ erscheinen im Hinweisband nur, solange der Protokolleintrag jünger als 24 Stunden ist. Wer am Wochenende alles abholt, ist am Dienstag im Band nicht mehr zu sehen; es bleibt nur die Zeile im Protokoll, die niemand liest. Das ist so gebaut, wie Entwurf 41 P1 es wörtlich sagt („in 24 Stunden“), verfehlt aber dessen Zweck („ein gestohlener Schlüssel muss auffallen“), wenn mehrere Tage niemand in den Admin schaut.

Empfehlung: Beide Hinweise bleiben stehen, **bis der Schlüssel widerrufen ist** (das ist in beiden Texten ohnehin die empfohlene Handlung) **oder jemand „Hinweis ausblenden“ drückt**, mindestens aber 14 Tage. Der Knopf und die Spalte dafür sind seit D1 schon da. Aufwand: etwa eine Stunde mit Test, keine neue Migration nötig, solange Migration 12 nirgends installiert ist. Das ändert den Entwurf, darum nicht gebaut.

Das ist keine Bedingung für das Release, aber für den ersten echten Schlüssel.

## 5. Bedingungen

**Für das Release:**

1. **Wurzelsignatur.** `Update/DbRestore.php` (jetzt noch einmal geändert) und `Update/PackagePolicy.php` gehören zum Vertrauenskern.
2. **`Restore::checkPaths` einmal mit der echten Sicherung von br-foto probieren** (Probe A mit `tools/restore-probe.sh`). Die Muster stimmen mit allen Stellen überein, die diese Spalten schreiben; ich habe das für Originale, Varianten, Dateien, übernommene PDF und Adressen nachgelesen. Lehnte die Prüfung trotzdem eine echte Zeile ab, wäre die Sicherung im Ernstfall nicht einspielbar. Das lässt sich nur mit den echten Daten ausschließen.
3. Die Bedingungen aus Bericht 54 für „Update im Admin“ gelten unverändert (echte Schlüssel, Probelauf auf einer Wegwerf-Installation).

**Vor dem ersten echten Schlüssel auf `br-foto.com`:**

4. **T5, Messung auf all-inkl:** Kommt `Authorization` an, passt ein Paket in 55 Sekunden, hält die Sperre aus H8.
5. **E1** entscheiden.
6. Oberfläche einmal im Browser ansehen (Abschnitt „Abruf für den Homeserver“, Kopierknopf, „Hinweis ausblenden“). Das hat bisher niemand getan.

## 6. Die Prüfpunkte im Einzelnen

**Schlüsselprüfung.** Form streng (`lkb_`, 8 Hex, 43 Zeichen base64url, Muster mit `D`), nur der Hash in der Datenbank, Vergleich mit `hash_equals`, auch ohne Treffer gegen einen Blindwert. Die Kennung ist nicht geheim; dass eine unbekannte Kennung eine Datenbankabfrage weniger kostet, verrät nichts Nutzbares. Gültig nur, wenn nicht widerrufen, nicht abgelaufen, Konto Administrator und nicht gesperrt; das wird bei jedem Abruf geprüft.

**Router ohne Sitzung.** Die vier Wege hängen direkt am Router. Reihenfolge in `apiGuard`: Transport, Methode (alles außer `GET` ist 404, auch `HEAD`), Wartung, „kein aktiver Schlüssel“ (404, ohne Schreiben), Prüfung. Kein `fullSession()`, kein Cookie, keine Vorlage. Der Kopf `Authorization` wird nur dort gelesen. Die Gegenprobe über alle Wege ist echt: Sie vergleicht jeden eingetragenen Weg mit und ohne Schlüssel.

**Ratenbegrenzung.** Erst prüfen, dann nur Fehlversuche buchen; ein gültiger Schlüssel wird von `tokfail` und `tokglobal` nie abgewiesen. Eigene Zähler, die Anmeldung wird nicht mitgebremst. Fremde lösen höchstens 60 Buchungen je Viertelstunde aus. Je Schlüssel: 2 Pakete je Viertelstunde, 6 je Tag, 600 Originalabrufe je Viertelstunde. Alle Buchungen laufen in `BEGIN IMMEDIATE`, zwei gleichzeitige Anfragen zählen also richtig.

**Rechte.** Erzeugen: nur Administrator, CSRF, Passwort und Code, Einmal-Wert. Widerrufen und „Hinweis ausblenden“: nur Administrator, CSRF. Der Schlüssel gehört dem Konto, das ihn erzeugt hat.

**Range.** Gemeinsame Methode für Browserweg und Schlüssel, höchstens 15 Ziffern, 416 bei Unsinn. Gezählt wird ab Byte 0 und bei jedem Wechsel auf ein anderes Foto. Ich habe keinen Abruf gefunden, der ein Original liefert, ohne zu zählen; frei bleibt nur das Foto, das zuletzt an der Reihe war. Die Abweichungen von P1 (B1, B2 aus Bericht 59) sind strenger als der Wortlaut und in Ordnung.

**Protokoll.** Nur die Kennung, nie Name oder Schlüssel. In Fehlerprotokolle kommt nur die Meldung der Ausnahme.

**Änderungen aus `94e54e2`.**
- `revoke_reason` in Migration 12: nur additiv, Vorgabe leer. In Ordnung.
- `Tokens::revokeForUser`: läuft in der Transaktion des Aufrufers (Zurücksetzen, Notfall-Reset, Sperren, Herabstufen), ein Protokolleintrag je Schlüssel. Es widerruft auch schon abgelaufene Schlüssel des Kontos; das ist harmlos.
- `Accounts::setRole`: Der Widerruf steht hinter der Prüfung „letzter aktiver Administrator“ und in derselben Transaktion. Die Rolle zurückzugeben macht nichts wieder gültig (Test).
- `dismiss`: löscht nur den Hinweis, nie den Widerruf; nur über den geschützten Weg erreichbar. Ohne Protokolleintrag, das ist vertretbar.
- `warnings`: Name und Benutzername gehen durch die Ausgabe-Maskierung des Hinweisbands.
- `create`: Ein neuer Schlüssel löscht alle Hinweise auf automatisch widerrufene. So entschieden (D1).
- `X-Lichtkammer-Fehlend`: eine Zahl, nur mit gültigem Schlüssel sichtbar.
- Skript: Der Wert wird gegen ein Muster geprüft, bevor gerechnet wird; fehlt die Kopfzeile (älterer Server), gilt 0. Der Abbruch steht nach dem Ablegen von Paket und Originalen und **vor** der Aufbewahrung und vor `letzter-erfolg`. Richtig so.

**Abhol-Skript gegen einen übernommenen Server.** Außer F1 und F2: kein Folgen von Weiterleitungen, nur HTTPS, `-q` gegen eine fremde `~/.curlrc`, Schlüssel nur in einer Datei mit Rechten 600 im Arbeitsordner. Größen sind doppelt begrenzt (`--max-filesize` und `ulimit`), auch die Kopfzeilen. Im Paket nur drei feste Namen und `files/…`, keine Verknüpfungen, keine doppelten Namen, nur unkomprimiert. Jedes Original wird erst nach bestandener Prüfsumme abgelegt; eine vorhandene Datei wird nie überschrieben, sondern beiseitegelegt. Kopfzeilen werden nur als geprüfte Zahlen benutzt.

**Vertrauenskern.** `PackagePolicy` lässt genau zwei Pfade unter `tools/` zu, mit genauer Schreibweise, als „info“. Eingespielt wird nur, was „install“ ist (`PackageChecker`, `Updater`). `TrustCore` zählt alles unter `app/src/Update/`: Das Release braucht die Wurzelsignatur.

## 7. Hinweise, nicht geändert

- **N1:** Andere Methoden als `GET`, `HEAD` und `POST` (etwa `PUT`) auf den vier Adressen landen in der allgemeinen 404-Behandlung des Admin, die eine Sitzung liest. Der Schlüssel wird dort nicht gelesen. Ohne Folgen.
- **N2:** Ein übernommener Server kann den Datenträger des Homeservers mit erfundenen Originalen füllen (bis 1 GB je Stück, nie gelöscht) und beliebigen Inhalt als „Sicherung“ liefern. Das kann das Skript nicht verhindern. Die Anleitung empfiehlt jetzt ein eigenes Dateisystem. Nach 30 Tagen mit unbrauchbaren Paketen bleiben nur noch die Monatsersten; die Originale selbst gehen nie verloren.
- **N3:** `Backup::originals()` und `originalFile()` prüfen den Pfad mit `Restore::ORIG_REL` ohne `D`; ein Pfad mit Zeilenende am Schluss käme durch. Die App schreibt so etwas nie, `checkPaths` lehnt es beim Einspielen ab, und das Skript verwirft die Liste dann. Beim nächsten Anfassen `D` in die Konstante.
- **N4:** `warnings()` fragt für jeden Schlüssel, auch jeden widerrufenen, zweimal das Protokoll ab, bei jedem Seitenaufruf eines Administrators. Mit den Jahren (Rotation) werden das einige Abfragen mehr. Nur Tempo. Erledigt sich mit E1, wenn widerrufene dort ausgenommen werden.
- **N5:** Das Paket enthält die ganze Datenbank: Passwort-Hashes (Argon2), verschlüsselte zweite Faktoren (ohne `LK_APP_KEY` nutzlos), CSRF-Werte laufender Sitzungen. Sitzungen selbst, Geräte und Schlüssel stehen nur als Hash darin. Das ist beim Browserweg genauso; der Satz „an Konten und Passwörter kommt der Schlüssel nicht heran“ in Entwurf 41 gilt für das Ändern, nicht für das Lesen der Hashes.
- **N6:** Wer einen Schlüssel stiehlt, kann die 6 Pakete des Tages verbrauchen; dann scheitert der nächtliche Lauf und der Wächter schlägt an. Das ist eher ein Signal als ein Schaden.
- **N7:** Die Größengrenze ohne Längenangabe (C2 aus Bericht 60) hat weiter keinen dauerhaften Test; der nachgebaute Server liefert feste Dateien mit Länge.
- H-c, H-d, H-e aus Bericht 59 gelten weiter.

## 8. Tests

- `tests/run.php`: **2 350 Prüfungen, 0 Fehler** (vorher 2 346).
- `tools/sicherung-abholen-test.sh --mit-probe`: **50 bestanden, 0 Fehler** (vorher 45); Probe A 8 bestanden, 2 übersprungen (Schritte mit Anmeldung).
- **Eine Testerwartung geändert:** „Liste als HTML-Seite“ erwartete die Meldung „unerlaubte Zeile“. Die Liste wird jetzt schon einen Schritt früher abgewiesen („unerlaubte Zeichen“, wegen `<`, `>` und Großbuchstaben); abgelehnt wird sie wie vorher, und es entsteht nichts. Der erste Lauf nach der Korrektur war deshalb an dieser einen Stelle rot (49 von 50).
- Gegenprobe: Mit `DbRestore.php` aus `94e54e2` schlagen drei der neuen Prüfungen zu F3 fehl (2 350 Prüfungen, 3 Fehler). Zu F1 gibt es die Gegenprobe nur von Hand (Abschnitt 2).
- Nicht geprüft: all-inkl (T5), Browser, systemd-Lauf, echte Sicherung von br-foto, das Skript auf macOS im ganzen Lauf.

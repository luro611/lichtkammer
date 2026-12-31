# Prüfung: Code Sicherung per Token, zweite Runde

Stand: 31.12.2026. Opus 5.6, `/code-review high`. Geprüft: die Dateien aus `1b57733`, `0a8b955`, `618517e`, `d711b2a` mit den Korrekturen aus Bericht `59` (`ff82b1b`, `92eff9f`), gegen Entwurf `41` (Abschnitte 12 bis 14), Prüfung `56`, Bericht `58`.
Nichts auf dem Server, nichts gepusht.

**Warum eine zweite Runde:** Während dieser Auftrag lief, hatte eine andere Opus-Sitzung denselben Baustein schon geprüft (Bericht `59`, ein Befund „mittel“). Diese Prüfung ist unabhängig davon entstanden und schließt deren Korrekturen ein.

## 1. Urteil

**Die Fable-Prüfung des Codes kann starten.** Kein Befund „hoch“, kein Weg an der Schlüsselprüfung vorbei. Drei Befunde „mittel“ sind behoben, zwei „mittel“ brauchen eine Entscheidung von Lutz, einer (niedrig, älter als dieser Baustein) geht an Fable. Vor dem ersten echten Schlüssel bleibt die Messung auf all-inkl (T5) Bedingung.

## 2. Behoben

| Nr. | Einstufung | Befund | Lösung und Beleg |
|---|---|---|---|
| C1 | mittel | **Archivbombe (P7).** `tar` erkennt Kompression selbst. Ein übernommener Server konnte ein gzip-Paket mit erlaubten Namen schicken und die Platte des Homeservers füllen: 292 KB wurden zu 287 MB. | Nur ein unkomprimiertes Archiv, das mit `MANIFEST.json` beginnt. Test in `tools/sicherung-abholen-test.sh`. |
| C2 | mittel | **Größengrenze ohne Wirkung (P7).** `--max-filesize` greift bei curl vor 8.4 nur, wenn der Server eine Länge nennt. Debian 12 hat 7.88. | Zusätzlich `ulimit -f` und Größenprüfung danach. Von Hand in Debian 12 geprüft, alte und neue Fassung im Vergleich; **kein dauerhafter Test**. |
| C3 | mittel | **Band schweigt, obwohl keine Sicherung ankommt (P10).** Gemessen wurde an „Zuletzt benutzt“, das schon `ping` setzt. Scheiterte jede Nacht nur das Paket, erschien nie ein Hinweis. | Gemessen wird an der letzten vollständig gesendeten Sicherung. Zwei Tests. Eine Sicherung über den Browser zählt mit. |

## 3. Offen, braucht eine Entscheidung

1. **D1 (mittel): Automatischer Widerruf ohne Hinweis.** Wird das Konto des Erzeugers gesperrt oder zurückgesetzt, sind seine Schlüssel widerrufen und die nächtliche Sicherung endet. Das Band aus B3 (Bericht 59) nennt nur abgelaufene und durch die Rolle ungültige Schlüssel. Empfehlung: das Band auch hier zeigen, bis ein neuer Schlüssel da ist; ein von Hand widerrufener bleibt still. Dafür muss die Tabelle den Grund des Widerrufs kennen (eine Spalte in Migration 12, solange sie nirgends installiert ist).
2. **D2 (mittel): Fehlende Originale werden verschwiegen.** Liegen Originale auf dem Server nicht als Datei vor (falscher `LK_ORIGINALS_DIR`, Datenverlust), fehlen sie still in Liste und Paket, und das Skript meldet Erfolg. Das Archiv auf dem Homeserver bleibt unberührt, aber ein Ordner aus so einem Paket ist unvollständig. Empfehlung: Der Server nennt die Zahl in einer Kopfzeile, das Skript behält das Paket, endet aber mit Fehler, damit der Wächter anschlägt.
3. **Herabstufen** (Frage 1 aus Bericht 59) ist weiter offen. Ich teile die Empfehlung: endgültig widerrufen.

**Nachtrag 31.12.2026:** Lutz hat allen drei zugestimmt; gebaut in derselben Sitzung (Opus 5.6), Tests ergänzt. Tests danach: 2 346 Prüfungen ohne Fehler, Abhol-Skript 45 von 45, Probe A 8 bestanden und 2 übersprungen. Von keiner zweiten Sitzung geprüft: Fable sieht diese Änderungen mit an (`Tokens`, `Accounts::setRole`, Kopfzeile in `BackupApi`, Skript). Migration 12 hat dafür die Spalte `revoke_reason` bekommen; eine lokale Testdatenbank mit altem Stand von Migration 12 muss neu angelegt werden.

## 4. Für Fable

- **D3 (niedrig, vorher schon so):** `Update/DbRestore` löscht `trusted_devices` nicht. Vertraute Geräte, die nach dem Update beendet wurden, gelten nach dem Rückweg wieder; `Restore` löscht sie. Vertrauenskern, darum nicht geändert. Gehört zu H-a aus Bericht 59.
- Die Punkte aus Bericht 59, Abschnitt 10, dazu C1 bis C3.

## 5. Antworten auf die Prüffragen

- **Hülle, Sperre, Antworten (P2 bis P4):** Die vier Wege lesen keine Sitzung und setzen kein Cookie. Ein gültiger Schlüssel wird vor jeder Buchung geprüft und nie gesperrt; die Zähler der Anmeldung bleiben getrennt; ohne aktiven Schlüssel wird nichts geschrieben. Der Vergleich ist zeitkonstant, auch ohne Treffer. In Fehlerprotokolle kommt nur die Meldung der Ausnahme, kein Aufrufstapel.
- **Auffälligkeiten (P1):** Die Korrekturen B1 und B2 aus Bericht 59 halten. Unter 20 Wiederabrufen am Tag fällt ein Dieb nur über die Adresse auf (so entworfen).
- **Ungültig machen:** Einspielen, Update-Rückweg, Zurücksetzen, Notfall-Reset und Sperren wirken. Im Rückweg geschieht das Löschen nach dem Tausch (H-a).
- **`PackagePolicy`:** Genau die zwei Pfade, Groß- und Kleinschreibung genau, Einstufung „info“; der Updater spielt nur „install“ ein, und das `Dockerfile` kopiert nur `app` und `public`. Ein Updater von vor der Änderung lehnt das Paket ab; `v1.0.0` hat keinen. Das Release braucht die **Wurzelsignatur**.
- **`restore-probe.sh`:** Es geht nichts verloren. Inhalt, Rechte und Verknüpfungen kommen wie vorher an, der Besitzer stimmt gleich, ein Fehler auf einer der beiden Seiten lässt den Schritt scheitern (`pipefail`). Zahl und Prüfsummen der Originale prüft die Probe weiter.
- **`Restore::checkPaths`:** Muster mit allen Stellen verglichen, die Adressen und Dateinamen schreiben; eine echte Sicherung wird danach nicht abgelehnt. Mit der echten Sicherung nicht probiert.
- **Geänderte Testerwartungen (Bericht 58):** Schema 12, zweites Konto, `$form` und `$count` waren Fehler oder Folgen im Test. „Genau 1 Adresswechsel“ und „401 oder 404“ waren zu schwach und sind seit Bericht 59 genauer. Bei `MAX(max_photo_id, ?)` war der Code falsch und ist richtig behoben.

## 6. Tests

- `tests/run.php`: 2 340 Prüfungen, 0 Fehler (vorher 2 339).
- `tools/sicherung-abholen-test.sh --mit-probe`: 41 bestanden, 0 Fehler; Probe A 8 bestanden, 2 übersprungen (Schritte mit Anmeldung).
- Nicht geprüft: all-inkl (T5), systemd-Lauf, Browser.

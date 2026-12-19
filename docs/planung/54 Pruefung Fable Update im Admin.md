# Bericht 54: Pflichtprüfung „Update im Admin“ (Blöcke 1 bis 3 und Opus-Korrekturen), zweite Prüfung

Stand 19.12.2026. Geprüft: `git log 32f1234..HEAD` (`9beae4a`, `74d0c72`, `f34f011`, `e6e27af`) gegen Entwurf 15 Abschnitt 10 (10.10 gilt), Prüfung 33, Berichte 50 bis 53. Gelesen wurden `Signature`, `PublicKey`, `Manifest`, `PackageChecker`, `PackagePolicy`, `Version`, `Context`, `Updater` (ganz), `UpdateService`, `DbRestore`, `Maintenance`, `HtaccessBlock`, `UpdatePages`, Vorlage und Skript, Guard in `public/index.php`, Einbindung in `App`/`AdminController`/`Request`/`Builder`, `tools/release-sign.php`, Rettungsanleitung.

**Hinweis zur Besetzung:** Diese Sitzung lief auf Sonnet 5.5, nicht auf Fable (die Sitzung hat das in der ersten Antwort gesagt). Die Prüfung ist gründlich, ersetzt aber die verlangte Fable-Prüfung nicht in dem Sinn, dass ein anderes Modell sie unabhängig gegenliest. Wenn Lutz die Fable-Besetzung für Pflicht hält, sollte dieser Bericht mit seinen Befunden und der offenen Entscheidung F3 in einer Fable-Sitzung gegengelesen werden.

Tests: vorher 2 220 Prüfungen, 0 Fehler (bestätigt); nachher **2 222 Prüfungen, 0 Fehler**. Nichts gepusht, nichts auf einem Server.

## Ergebnis in zwei Sätzen

**Hochladen auf einen Server: ja, aber nicht auf `br-foto.com`.** `lichtkammer.br-foto.com` und `br-foto.com` sind eine Installation (Produktion): der erste Lauf des Updaters gehört auf eine **Wegwerf-Installation** (die Subdomain, die für Probe B vorgesehen ist, gleiches all-inkl-Konto und gleiche PHP-Einstellung), mit echten Schlüsseln und einem FTP-Rettungsplan; Bedingungen unten.
**Release (öffentlich, mit Update im Admin): noch nein.** Erst nach dem vollständigen Probelauf auf der Wegwerf-Installation (U0 plus ein echtes Update, ein Rückweg, eine absichtlich abgebrochene Rettung per FTP), den echten Schlüsseln und der Entscheidung zu F3.

Ich habe keinen Befund „hoch“ gefunden: Ohne den privaten Schlüssel lässt sich nach meiner Prüfung kein Code einschleusen, und ein Nicht-Administrator oder eine Sitzung ohne Passwort und Code kann weder ein Update starten noch die Datenbank zurückspielen.

## Befunde

| Nr. | Risiko | Befund | Stand |
| --- | --- | --- | --- |
| F1 | mittel | Die Vorabprobe „Umbenennen möglich“ (`preflight`) benutzte eine **Datei**. PHP weicht beim Umbenennen einer Datei über eine Dateisystemgrenze auf Kopieren aus (klappt), bei einem **Ordner** nicht („Invalid cross-device link“, in Docker nachgestellt: `/dev/shm` → `/tmp`: Datei ja, Ordner nein). Getauscht werden aber Ordner (`app/`). Liegt der Datenordner auf einem anderen Dateisystem als der Webroot, bestand die Probe, und der Tausch scheiterte erst mit eingeschaltetem Wartungsmodus und schon verteilten Assets. | **behoben** (Probe mit Ordner), Test in `tests/updatetausch.php` Abschnitt 3b; Gegenprobe mit altem Code: Test schlägt an |
| F2 | mittel | `release-sign.php sign` öffnete Release- und Wurzelschlüssel mit **derselben** Passphrase. Dann ist der Wurzelschlüssel (offline gedacht) kein zweites Geheimnis. Das war die offene Entscheidung aus Bericht 50. | **behoben:** eigene Abfrage der Wurzel-Passphrase, `--root-passfile` ohne Terminal; nur `--passfile` ohne `--root-passfile` nimmt dieselbe mit Hinweis (Tests). `Update-Schluessel.md` angepasst. Test in `tests/update.php` |
| F3 | mittel (Entwurfsfrage) | Der Wurzelschlüssel schützt **nur** den Weg „Paket ändert `PublicKey.php`“. Wer den Release-Schlüssel stiehlt, kann trotzdem ein Paket mit geändertem `PackageChecker`, `Signature`, `Updater`, `UpdateService` oder `index.php` signieren, das beim Einspielen anderen Code (und danach beliebige Schlüssel) in jede automatisch aktualisierende Installation bringt. Der Diebstahl des Release-Schlüssels ist damit gleichbedeutend mit Codeausführung auf allen Installationen, die das Update im Admin nutzen; der Wurzelschlüssel hilft nur bei der geordneten Rotation. | **behoben am 19.12.2026 nach Entscheidung von Lutz (Option A):** neue Klasse `Update/TrustCore`; Wurzelsignatur ist nötig, sobald sich `app/src/Update/*`, `app/bootstrap.php` oder `public/index.php` gegenüber der installierten Version ändern (auch hinzugefügt oder entfernt), in `PackageChecker` und beim Tausch (`Updater::verifyStored`). Versionsregeln werden jetzt vor der Wurzelprüfung gemeldet. Tests in `tests/update.php` („Vertrauenskern“), 2 230 Prüfungen. Folge: Jedes Release, das den Updater oder `index.php` ändert, braucht den Wurzelschlüssel vom Stick |
| F4 | mittel (Bedingung) | Der Schutz beim Einspielen von A nach B ist der **Guard in B**: `index.php` von B wird zuletzt eingespielt und ist es, die bei Fehlern zurückschaltet. Ein Laufzeitfehler im Guard oder in `index.php` von B (nicht Syntax: die fängt `token_get_all`) hebelt die Selbstheilung aus; dann hilft nur die FTP-Rettung. | **Bedingung:** Release-Gate „Probe-Update von der Vorgängerversion auf der Wegwerf-Installation“ vor jedem Release, das `index.php` oder `Update/` ändert |
| F5 | niedrig bis mittel | **L1 aus Bericht 53 bleibt:** Bei `backward_compatible_db=false` schaltet der Guard nie zurück, auch wenn der neue Code gar nicht anläuft und noch nicht migriert wurde. Ich habe den Guard bewusst nicht erweitert: Er ist der empfindlichste Ort, ohne echte Hoster-Probe will ich dort nichts ändern. | **offen, Release-Regel:** solche Pakete nur nach Probe und mit Hinweis im Änderungsverlauf; später Guard um Schemavergleich ergänzen |
| F6 | niedrig | Die Gegenprobe `/health` nach dem Tausch der `.htaccess` gilt ohne Antwort („nicht beurteilbar“) als bestanden. Auf einem Hoster ohne `allow_url_fopen` oder mit gesperrter Schleife würde eine fehlerhafte neue `.htaccess` (500 für alles, auch für `index.php` und damit den Guard) nicht erkannt. | offen; U0 misst, ob die Probe auf all-inkl antwortet. Fehlt die Antwort, soll die Oberfläche das als Hinweis nennen statt als Erfolg |
| F7 | niedrig | `tools/release-sign.php sign` prüft das fertige Zip nicht mit dem eigenen `PackageChecker` gegen den öffentlichen Schlüssel. Ein Paket mit veraltetem Manifest würde signiert und erst beim Einspielen abgelehnt (kein Sicherheitsproblem, aber ein verschwendeter Release). | offen; Vorschlag: `sign` ruft den Prüfer auf und bricht ab |
| F8 | niedrig | Rückweg mit Datenbank: `DbRestore::restore` benennt die laufende Datenbank um, während die eigene Anfrage (und evtl. die eines zweiten Benutzers) sie offen hat. Bei dem Standard `journal_mode=DELETE` gibt es keine WAL-Reste; der Rest ist ein Zeitfenster von Millisekunden (eine gleichzeitige Schreibanfrage könnte ein „-journal“ am alten Pfad hinterlassen). Mit `LK_SQLITE_WAL=1` wäre es schlimmer: Die alte Verbindung räumt beim Schließen `…-wal` am gemeinsamen Pfad weg, das gehört dann der neuen Datenbank. | Bedingung: auf Webspace `LK_SQLITE_WAL` aus (Standard) lassen; „Code und Datenbank zurück“ nur, wenn sonst niemand im Admin arbeitet (Text der Oberfläche dazu ergänzen) |
| F9 | niedrig | Wartungsmodus erlischt nach 10 Minuten. Wer zwischen „Sicherung“ und „Tausch“ länger pausiert (ohne Skript, Klick je Schritt), arbeitet wieder in der Datenbank, die Sicherung ist dann älter; ein Rückspielen verliert auch das. | Hinweistext genügt; der Rückweg warnt ohnehin vor Verlust seit dem Update |

Die niedrigen Befunde L2 bis L8 aus Bericht 53 sehe ich genauso: L2 (Versionsregeln nur in `prepare`) wäre nur mit Schreibzugriff auf `update/` ausnutzbar, wer den hat, hat ohnehin den Code; L3 (`.lk-update` nur durch die Punkt-Regel gesperrt) bei fremder `.htaccess` ein kleines Informationsleck des Datenpfads; L4 (OPcache) ist für U0.

### Zu F3: Optionen

- **A (klein):** Die Regel „braucht die Wurzelsignatur“ gilt für eine feste **Vertrauenskern-Liste**: `app/src/Update/*`, `public/index.php`, `app/bootstrap.php`. Jedes Release, das eine davon ändert, wird mit dem Wurzelschlüssel mitsigniert. Das macht den Wurzelschlüssel erst wirksam; Kosten: Wurzel-Stick bei jedem Release mit Änderung am Updater.
- **B:** So lassen (Wurzelschlüssel nur für Rotation) und ausdrücklich in `Update-Schluessel.md` und im Entwurf festhalten, dass der Diebstahl des Release-Schlüssels Vollzugriff bedeutet; Schlüssel auf Mac mit starker Passphrase, kein Abruf im Hintergrund.
- Empfehlung: **A**, sobald die Updater-Dateien nach dem Probelauf stabil sind; bis dahin B dokumentieren. Der Prüfer braucht dafür nur die Hash-Liste der Kerndateien aus dem installierten Manifest statt allein `PublicKey.php`.

## Antworten auf die sechs Fragen

**(1) Code einschleusen ohne privaten Schlüssel?** Nach meiner Prüfung nein.
- Reihenfolge im Prüfer stimmt: Namensliste, genau `MANIFEST.json` (≤ 256 KB) und `MANIFEST.sig` (64 Byte), **Signatur über die Rohbytes vor dem JSON**, danach erst `Manifest::parse`. Feste Vorsilbe verhindert Verwechslung von Release- und Wurzelsignatur. `key_id` im Manifest muss dem passenden Schlüssel entsprechen.
- Die Platzhalter in `PublicKey.php` (`PLATZHALTER_…`) sind kein gültiges Base64 (Unterstrich, strenge Dekodierung) und kein 32-Byte-Schlüssel: Es kann nichts gültig signiert werden. Gut so.
- Herabstufung: nur aufwärts, nicht unter die höchste gesehene Version (Datenbank **und** `version.json`), nicht unter `revoke_below`, `min_from`, Vorabversionen vergleichen mit `version_compare` (ein `-pl1` gilt als neuer als die Hauptversion, bewusst vom Muster erlaubt, nicht ausnutzbar ohne Schlüssel).
- Manifest und Dateien: jede Datei gegen das Manifest gehasht (beim Prüfen, beim Entpacken, vor dem Tausch); Dateien im Zip, die nicht im Manifest stehen, und umgekehrt führen zur Ablehnung; die Prüfung nutzt keine Pfade aus dem Zip, sondern nur die des signierten Manifests, gefiltert durch `PackagePolicy`.
- Prüfzeitpunkt gegen Benutzung: `swap` benutzt nicht das Zip, sondern `neu-<id>/`, dessen Manifest dort erneut (Signatur, ggf. Wurzel, Hashes) geprüft wird. Wer `update/` verändern kann, hat Schreibzugriff auf den Server (L2).
- Schlüsselrotation: siehe F3; Rotation braucht die Wurzelsignatur, fehlender Stand der installierten Schlüsseldatei zählt als „geändert“ (fail closed).

**(2) Nicht-Administrator oder gestohlene Sitzung?** Nein. Alle sieben Routen: Rolle `admin` und vollständige Sitzung; CSRF-Prüfung im Wrapper `add()` vor dem Handler (das Zip wird erst danach gelesen); „Jetzt aktualisieren“ und „Code und Datenbank zurück“ verlangen Passwort **und** Code (`confirmSensitive`); Upload begrenzt und ratenbegrenzt, `upload-*.zip` Rechte 600 außerhalb des Webroots, Prüfung vor jeder Wirkung. „Weiter“ (Schritt) und „Abbrechen“/„nur Code zurück“ ohne Passwort: Eine gestohlene Sitzung kann nur einen bereits mit Passwort gestarteten Vorgang weiterführen oder abbrechen, nicht neu starten. Ausgabe der Seiten überall mit `$e()` bzw. `htmlspecialchars`; Warnungen aus der URL laufen durch `array_intersect` mit fester Liste.

**(3) Dauerhaft unbrauchbar, kommt man per FTP zurück?** Die Zustandsmaschine ist plausibel und durch die Abbruchtabelle (alle Haken, je „weitermachen“ und „zurückstellen“) belegt. Ich habe die Wiederaufnahme von Hand durchgespielt: Abbruch zwischen `rename(app→alt)` und `rename(neu→app)` heilt der Guard bei der nächsten Besucheranfrage sofort (`app/` fehlt, `alt/app` da, Sperre frei), ein gleichzeitiger Admin-Aufruf bekommt die Sperre oder den Zustand „zurückgestellt“; doppeltes `rollback` ist idempotent (`restoreApp`). Die Rettung per FTP in `Update-Rettung.md` und `INSTALL.txt` ist vollständig und stimmt mit dem Code überein (Ordner `alt-<id>/app`, `index.php`, `.htaccess`; die Kennung in `state.json`). Restrisiken: F4, F5, F6. Dass der Guard bei `flock`-Ausfall nicht heilt, ist unkritisch: Ohne funktionierendes `flock` kann `prepare()` gar nicht starten (`gesperrt`).

**(4) Datenverlust?** Datenbankkopie mit `VACUUM INTO` in eine eigene Datei (Rechte 600), unter Zwischenname, dann umbenannt; Platzprüfung. `.env`: wird in den neuen Ordner kopiert, Hash verglichen, ohne `.env` kein Tausch; Rechte 600. `.htaccess`: nur der Block zwischen den Markierungen wird ersetzt, Fremdzeilen (auch die Zeilen, die der Hoster bei der PHP-Umstellung einträgt) bleiben; fremde Datei ohne Markierung bleibt unberührt und es gibt einen Hinweis. Originale und `media/` werden nie angefasst (Pfadliste erlaubt unter `public/media/` nur `.htaccess`). Rückspielen nur auf ausdrücklichen Wunsch, nach Passwort und Code, mit Prüfung der Sicherung vor dem Zurückstellen des Codes; die ersetzte Datenbank bleibt liegen, alle Sitzungen enden.

**(5) Zip-Slip, Symlinks, Zip-Bomben, Pfadtricks?** Gut abgedeckt: Namen nur `[A-Za-z0-9._-]` je Segment (kein `..`, Backslash, Nullbyte, Unicode, Prozent), Doppelte auch nach Groß-/Kleinschreibung, Sondertypen über den Unix-Modus, verschlüsselte Einträge, nie `extractTo`, Strom lesen mit eigener Bytezählung (lügende Größen brechen sofort ab), Packratenprüfung, Grenzen für Anzahl, Einzelgröße und Gesamtgröße, Schreiben mit `xb` in einen frischen Ordner mit Zufallskennung, Rechte nie aus dem Zip (0644). `.php` nur unter `app/` und genau `public/index.php`.

**(6) Was auf all-inkl ungetestet ist: Liste für U0.** Das Paket ist klein (184 Dateien, rund 4,2 MB entpackt): Die 60 Sekunden sind für Hashen und Entpacken unkritisch; jeder Schritt ist eine eigene Anfrage. Zeitkritisch wird nur `VACUUM INTO` bei sehr großer Datenbank. U0 muss auf der Wegwerf-Installation klären:
1. Ordner umbenennen: Datenordner → Webroot-Elternordner und `app/` → `update/alt-…` (nach F1 prüft das der Vorlauf jetzt richtig; trotzdem einmal wirklich tauschen).
2. `flock` auf `update/.lock` und `site/.lock` (liefert `true`?).
3. `opcache_reset()` erlaubt? `opcache.validate_timestamps` und `revalidate_freq`: Nach wie vielen Sekunden läuft der neue Code (Schritt „Datenbank prüfen“ sagt sonst „Zwischenspeicher“)?
4. `allow_url_fopen` und ob der Server sich selbst unter `LK_BASE_URL/health` erreicht (F6).
5. Dateirechte: neu angelegte Ordner 0755 und Dateien 0644 laufen unter suEXEC; `app/.env` bleibt 0600 und lesbar für PHP.
6. `.htaccess`: Zeilen des Hosters (PHP-Handler) liegen außerhalb des Blocks und bleiben; die neue Datei wird akzeptiert.
7. SQLite-Version ≥ 3.27 (`VACUUM INTO`), `zip` und `sodium` geladen (die Oberfläche prüft beides vorher).
8. `upload_max_filesize` und `post_max_size` ≥ Paketgröße, `memory_limit` für `ZipArchive`, `max_execution_time`.
9. Der Datenordner liegt wirklich außerhalb des Webroots und auf demselben Dateisystem (sonst jetzt `rename_nicht_moeglich`, vorher ein Fehler mitten im Tausch).
10. Der volle Lauf: Update, bestätigen, Neu veröffentlichen, dann dasselbe mit Rückweg (nur Code, und mit Datenbank), und einmal absichtlich per FTP zurück nach `Update-Rettung.md`.

## Mischcode (T5) und Wiederaufnahme: Beurteilung

- `preloadCode()` lädt alle Klassen aus `app/src` vor dem ersten Umbenennen (`swap`) und vor dem Zurückstellen (`rollback`, zusätzlich in `updateRollback`). Danach holt der Autoloader nichts mehr aus dem anderen Stand. Vorlagen (`include`) werden in `swap` nicht mehr gebraucht (nur Weiterleitung), im Rückweg wird eine in sich geschlossene Seite ohne Vorlagen ausgegeben. `SecurityHeaders::for` und `Response::send` laufen nach dem Handler und sind vorgeladen.
- Bleibt: **fremde Anfragen** während des Tauschfensters (zweiter Administrator, Besucher auf PHP-Wegen wie Anmeldung) können Klassen aus gemischtem Stand laden und einen Fehler bekommen; das Fenster dauert Millisekunden, Schreibzugriffe im Admin sind durch den Wartungsmodus abgewiesen, öffentliche Seiten sind fertiges HTML. Vertretbar.
- Wiederaufnahme: `appDone`, `appMoved`, `verifyPrepared` nach halbem Tausch und `inspect` aus `alt-<id>/app` sind stimmig; der Guard und ein gleichzeitiger Admin-Aufruf schließen sich über die Sperre aus.

## Geändert

`app/src/Update/Updater.php` (Ordner-Probe), `tools/release-sign.php` (eigene Wurzel-Passphrase), `docs/betrieb/Update-Schluessel.md`, `tests/updatetausch.php` (Abschnitt 3b), `tests/update.php` (Wurzel-Passphrase), dieser Bericht.

## Bedingungen für das Hochladen (Wegwerf-Installation)

1. Lutz erzeugt echte Schlüssel nach `Update-Schluessel.md` (Release- und Wurzelschlüssel mit **verschiedenen** Passphrasen), trägt die öffentlichen Teile in `PublicKey.php` ein.
2. Die erste Installation mit Updater kommt per FTP auf die Wegwerf-Subdomain, nicht auf `br-foto.com`; `Update-Rettung.md` liegt offen daneben.
3. Danach ein signiertes Folgepaket (z. B. 1.0.1-Testbau) per Admin einspielen; Messwerte und U0-Liste (oben) in einen Bericht.
4. Vor einem Einsatz auf `br-foto.com`: Entscheidung zu F3 und Ergebnis des Probelaufs.

## Bedingungen für das Release

Echte Schlüssel eingetragen und Wurzel-Stick getrennt gesichert; voller Probelauf (Punkt 10 der U0-Liste) bestanden; F3 ist entschieden und umgesetzt (Option A); Release-Regel F4 (Probe-Update der Vorgängerversion) und F5 (kein `backward_compatible_db=false` ohne eigene Probe); F7 vor dem ersten echten Signieren erledigt, sonst von Hand `PackageChecker` auf das fertige Zip laufen lassen; Hinweis zu F8/F9 in der Oberfläche.

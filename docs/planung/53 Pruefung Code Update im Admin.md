# Bericht 53: Prüfung Code „Update im Admin“ (Blöcke 1 bis 3), Opus-Runde

Stand 19.12.2026. Geprüft: Commits `9beae4a`, `74d0c72`, `f34f011` (Berichte 50 bis 52) gegen Entwurf 15 Abschnitt 10 (10.10 gilt) und Prüfung 33. Gelesen wurden `PackageChecker`, `PackagePolicy`, `Manifest`, `Signature`, `Updater` (ganz), `UpdateService`, `DbRestore`, `HtaccessBlock`, `Maintenance`, `UpdatePages`, Vorlage und Skript, der Guard in `public/index.php`, die Einbindung in `App` und `AdminController`, dazu die Tests. Tests vorher und nachher: **2 215 → 2 220 Prüfungen, 0 Fehler**. Nichts gepusht, nichts auf dem Server.

## Ergebnis

**Der Code folgt dem Entwurf (T1 bis T6, A1 bis A4, Z1, Z2, D1 bis D3, S1 bis S6, R1 bis R3, V1) in allen geprüften Punkten.** Es gab keinen Befund „hoch“. Vier Befunde mit Risiko mittel oder knapp darunter sind behoben (mit Test), der Rest ist unten genannt. Weitergeben an Fable: ja.

## Behoben (mit Test)

**B1 (mittel): Mischcode in der Antwort nach dem Umschalten (T5).** `swap()` lud vor dem ersten `rename` nur eine feste Liste von Klassen. Die Anfrage selbst braucht danach noch weitere: `Response` (für die Weiterleitung) und vor allem `SecurityHeaders::for()` in `index.php` laufen **nach** dem Controller und wurden erst dann vom Autoloader aus dem **neuen** `app/` geholt (bei der ersten Aktualisierung mit der alten `index.php` darüber). Ändert eine Version deren Signatur, endet der Tausch-Schritt mit einem Fehler, obwohl getauscht ist. Der Test „keine Klasse nach dem ersten rename“ konnte das nicht sehen, weil im Testprozess alles längst geladen ist. Jetzt lädt `Updater::preloadCode()` jede Klasse aus `app/src` über den Autoloader (92 Dateien), aufgerufen am Anfang von `swap()` und `rollback()`. Test in frischem PHP-Prozess (`tests/updatetausch.php`, Abschnitt 2): alle Klassen da, auch `SecurityHeaders`.

**B2 (mittel): „Code und Datenbank zurück“ stellte erst den Code zurück und prüfte die Sicherung danach.** War die Sicherung weg, beschädigt oder der Platz zu knapp, blieb alter Code auf der neueren Datenbank (bei `backward_compatible_db=false` ist das eine kaputte Seite bis zum Eingriff von Hand). `DbRestore::verify()` (Sicherung vorhanden, `quick_check`, Pflichttabellen, Platz) läuft jetzt vor `rollback()`; scheitert es, wird nichts zurückgestellt. Test in `tests/updateoberflaeche.php` (kaputte Sicherung → 409, Code bleibt neu, Phase unverändert). Gegenprobe mit ausgebautem Aufruf: der Test schlug an.

**B3 (niedrig bis mittel): Guard in `index.php` meldete Erfolg, wenn ein `rename` scheiterte.** Schlug das Wegräumen von `app/` fehl, wurde trotzdem Zustand „zurückgestellt“ geschrieben und die Hinweisdatei gelöscht: der neue Stand blieb liegen und der Guard war damit erledigt. Jetzt: scheitert eines der beiden `rename`, wird zurückgelegt, nichts als erledigt gemeldet, Hinweisdatei und Frist bleiben, nächster Aufruf versucht es erneut. Zwei Tests (Hindernis, dann ohne Hindernis klappt es).

**B4 (niedrig): `update/` wuchs mit jedem Update um eine ganze Datenbankkopie.** `confirm()` räumte `alt-`, `neu-`, `verworfen-`, `paket-` weg, aber nicht `db-vor-<alte Kennung>.sqlite` (Passwort-Hashes, Konten, auf Webspace mit Platzgrenze). Jetzt werden die Kopien früherer Updates entfernt, die des laufenden Vorgangs bleibt bis zum nächsten bestätigten Update. Test.

## Antworten auf die Prüfpunkte

**(1) Entwurf:** T1 (`.env` und Eigenes übernommen, Hash verglichen, ohne `.env` kein Tausch), T2 (alles unter `<Daten>/update/`, Webroot nur `.lk-*`, `.htaccess` sperrt `^app[.-]` und `\.(neu|alt)$`, `daten_im_webroot` blockiert), T3, T4, T6, A1 bis A4, Z1 (Signatur und Hashes jeder Phase neu, `state.json` ohne Pfade), Z2, D1, D3, V1, R1 bis R3 sind umgesetzt. Abweichungen sind in 51/52 benannt und unten bewertet.

**(2) Tausch und Rückfall:** Reihenfolge, Wiederaufnahme nach Abbruch (auch zwischen den zwei `rename` von `app/`), Sperre mit `flock` (zweiter Aufruf bekommt `gesperrt`), doppeltes `swap`, Rückweg aus jeder Phase sind plausibel und durch die Abbruchtabelle der Tests (alle Haken, je „weitermachen“ und „zurückstellen“) gut belegt. Der Guard heilt ein fehlendes `app/` sofort, eine kaputte neue `app/` (da, aber nicht lauffähig) nach 10 Minuten, aber nur bei `db_compatible=true` (siehe Entscheidung 2). Offene Restrisiken stehen bei „Für Fable“.

**(3) Pfad- und Zip-Sicherheit:** Gut. Namen nur `[A-Za-z0-9._-]` je Segment (kein `..`, `//`, Backslash, Nullbyte, Unicode, Prozent), Doppelte auch nach Groß/Klein, Sondertypen über den Unix-Modus, verschlüsselte Einträge, nie `extractTo`, Strom lesen mit eigener Bytezählung (lügende Größen brechen ab), jede Datei gegen das signierte Manifest gehasht, danach beim Entpacken **noch einmal** gehasht und in `verifyPrepared` ein drittes Mal. Alle späteren Pfade kommen aus dem signierten Manifest und gehen durch `PackagePolicy::classify`. Schreiben mit `xb` in einen frischen Ordner mit Zufallskennung, Rechte fest. Zeitpunkt der Prüfung gegen Benutzung: Wird das Zip zwischen Prüfung und Entpacken ausgetauscht, entsteht höchstens ein anderes, gültig signiertes Paket, dessen Versionsregeln nicht erneut geprüft werden (siehe L2). `token_get_all` läuft erst nach der Signaturprüfung.

**(4) Rechte:** Alle sieben Routen nur Rolle `admin`, CSRF im Router vor dem Handler (das Zip wird erst danach gelesen), Passwort **und** Code vor „Jetzt aktualisieren“ und vor „Code und Datenbank zurück“, Ratenbegrenzung beim Hochladen, Zähler der zweiten Stufe beim Bestätigen, fünf Audit-Ereignisse mit festen Kurzcodes, Zeile je Schritt in `update/log.jsonl`. „Abbrechen“ und „nur Code zurück“ ohne Bestätigung (Entscheidung 7): vertretbar, kein Rechtegewinn (nur die zuletzt installierte, ordentliche Version).

**(5) Entscheidungen:**

| Entscheidung | Bewertung |
| --- | --- |
| 52-1 Rückweg mit Datenbank im selben Dialog | Vertretbar, nach B2 auch in der Reihenfolge sicher. |
| 52-2 Antwort als Seite ohne Vorlagen | Vertretbar. Später auf Schrift und Siegel angleichen ist nur Kosmetik. |
| 52-3 `update_db_restored` nicht im zurückgespielten Protokoll | Vertretbar: Zeilen im Protokoll sind verkettet, rohes Einfügen bräche die Kette; Nachweis steht in der ersetzten Datenbank und in `log.jsonl`. Entwurf 15 (R3) dazu anpassen. |
| 52-4 Gegenprobe `/health` gilt ohne Antwort als bestanden | Vertretbar. Auf all-inkl in U0 messen. Eine 3xx-Antwort (Weiterleitung auf `LK_BASE_URL`) zählt als Fehler und legt die alte `.htaccess` zurück: bei richtiger Hauptadresse kein Problem. |
| 52-5 Altmanifest fehlt beim ersten Update | **Vorschlag: so lassen.** Folge ist nur, dass alte Dateien liegen bleiben und entfernte `public/`-Dateien nicht erkannt werden (harmlos, nichts lädt sie). Nach dem ersten Update hat jede Installation ein Altmanifest. Die Alternative (Manifest in `app/` ins FTP-Paket) bräuchte Änderungen am Prüfer, am Signierwerkzeug und an den Tests, ohne echten Gewinn. |
| 52-7, 52-8 | Vertretbar. |
| 51-2 Keine Zeitrückschaltung bei nicht rückwärtsverträglicher Datenbank | Vertretbar, aber siehe L1. |
| 51-3 `confirm` kommt von der Oberfläche | Richtig. |
| 51-4 `requireEnv` Standard an | Richtig; auf Webspace gehört `app/.env` immer dazu. |

**(6) Tests:** Sie sichern, was sie behaupten, mit zwei Einschränkungen: Der T5-Test war ohne frischen Prozess blind (jetzt ergänzt), und alle Dateisystem-Tests laufen als root, dadurch sind echte Rechte-Fehler nur über die Haken simuliert (bekannt, gehört in U0). Gegenprobe: mit ausgebautem `DbRestore::verify` schlägt der neue Test an (Absturz im Rückweg-Abschnitt). Die Gegenproben für `preloadCode` und die Guard-Prüfung habe ich nicht einzeln beobachtet (der Lauf brach vorher ab).

## Niedrig, nur genannt

- **L1:** Bei `backward_compatible_db=false` schaltet der Guard nie zurück, auch wenn der neue Code gar nicht anläuft und die Datenbank noch **nicht** migriert wurde (dann wäre Zurückschalten sicher). Verbesserung später: Guard liest `schema_version` aus der Datenbank und der Kopie `db-vor-<id>.sqlite` (nur PDO, klein) und schaltet bei Gleichstand auch dann zurück. Bis dahin muss die Release-Prüfung solche Pakete besonders nennen.
- **L2:** Die Versionsregeln (`min_from`, `revoke_below`, höchste gesehene Version) gelten nur in `prepare()`, nicht erneut in `swap()`. Um das auszunutzen, müsste jemand `update/upload-*.zip` (Rechte 600, außerhalb des Webroots) austauschen; auf Webspace kann das ohnehin auch den Code ändern. Billige Härtung: nach dem Entpacken prüfen, dass das abgelegte Manifest dieselbe `app_version` hat wie das geprüfte.
- **L3:** Die Hinweisdatei `.lk-update` (Pfade des Datenordners) im Webroot wird nur durch die Regel `(^|/)\.` der `.htaccess` gesperrt. Bleibt eine fremde `.htaccess` (`htaccess_manuell`) ohne diese Regel, wären die Pfade bis zu 10 Minuten abrufbar (Informationsleck, kein Zugriff auf Inhalte).
- **L4:** `opcache_reset()` kann auf Webspace gesperrt sein (`opcache.restrict_api`) oder `validate_timestamps=0` stehen; dann läuft nach dem Tausch noch der alte Code. Die Seite erklärt das („Zwischenspeicher“), nach 10 Minuten schaltet der Guard zurück. U0 muss es messen.
- **L5:** Zwei gleichzeitige Besucheranfragen beim Zeitrückschalten: die zweite bekommt für Millisekunden einen Fehler (Guard hält die Sperre nur einmal). Folgenlos.
- **L6:** `UpdateService::$test` und `Request::$filesTrusted` sind Testhaken im Produktivcode; es gibt keinen Pfad, der sie im Betrieb setzt. Fable kann das gegenlesen.
- **L7:** `PackagePolicy::DATA_EXT` erlaubt `.svg` unter `public/` (Skripte in SVG): nur relevant, wenn der Schlüssel gestohlen ist, dann ist ohnehin alles offen.
- **L8:** Die Vorlage „Notfall“ nennt den Webserver-Pfad nicht, aber `.lk-update` enthält ihn; siehe L3.

## Für Fable besonders ansehen

1. **Selbstheilung `lk_update_guard`** (läuft bei jeder Anfrage, einfachster Ausfallpunkt): Vertrauen in `.lk-update` und `pending.json`, Wettlauf mit dem Updater (Sperre), Verhalten bei teilweisem Erfolg, Entscheidung zu L1.
2. **`Updater::swap` und `rollback` als Zustandsautomat:** die Wiederaufnahme-Zweige (`$appDone`, `appMoved`, `verifyPrepared` nach halbem Tausch, `inspect` aus `alt-<id>/app`), `restoreApp`, was passiert, wenn der Abbruch genau zwischen `rename(app→alt)` und `rename(neu→app)` mit gleichzeitigem Guard und gleichzeitigem Admin-Aufruf zusammentrifft.
3. **Mischcode:** ob nach `preloadCode()` noch etwas aus dem anderen Stand nachgeladen werden kann (Vorlagen per `include`, `Config::load`, Sitzungs- und Audit-Klassen), vor allem im Rückweg nach dem Zurückstellen und beim zweiten Aufruf einer parallelen Anfrage.
4. **`DbRestore` und Rückweg mit Datenbank:** das Umbenennen der laufenden Datenbank unter offenen Verbindungen (WAL-Dateien), Anfragen anderer Besucher in dem Moment (Wartungsmodus ist beim Rückspielen schon wieder aus: `rollback()` ruft `Maintenance::off` vor `DbRestore::restore`), Verlust der Sitzungen, Reihenfolge Code/Datenbank.
5. **Signatur und Schlüssel:** Reihenfolge im Prüfer, Bindung `key_id`, Wurzelsignatur nur bei geänderter `PublicKey.php`, dass `Context::keyFileSha256` aus der Platte kommt (nicht vom Aufrufer beeinflussbar), `version_compare` mit Zusätzen wie `-pl1` (größer als die Hauptversion, vom Muster erlaubt), und die offene Entscheidung zu getrennten Passphrasen für Wurzel- und Release-Schlüssel (Bericht 50).
6. **Zeit auf all-inkl (U0):** `swap` hasht alles noch einmal; Umbenennen über Ordnergrenzen, `open_basedir`, `.htaccess`-Fremdzeilen. Ohne U0 sollte nichts auf den Server.

## Geändert

`app/src/Update/Updater.php` (`preloadCode`, Aufräumen in `confirm`), `app/src/Update/DbRestore.php` (`verify`), `app/src/Admin/UpdatePages.php` (Prüfung vor dem Zurückstellen, Vorladen), `public/index.php` (Guard prüft `rename`), `tests/updatetausch.php`, `tests/updateoberflaeche.php`.

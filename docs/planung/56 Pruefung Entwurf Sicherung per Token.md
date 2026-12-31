# Prüfung: Entwurf Sicherung per Token (E11 a)

Stand: 31.12.2026. Geprüft: `41 Entwurf Sicherung per Token (E11 a).md` (Pflichtprüfung nach Abschnitt 9 dort), vor dem Bau.
**Modell:** Fable 5.2 (`claude-fable-5-2`). Die Sitzung startete auf Sonnet 5.6 und wurde vor Beginn der Prüfung umgestellt; die gesamte Prüfung lief auf Fable.
**Geändert:** nur der Entwurf `41` (neuer Abschnitt 12, Standzeile) und dieser Bericht. Kein Code, kein Server, nichts gepusht.

## 1. Ergebnis

**Bauen: ja, mit Bedingungen.** Der Entwurf ist im Kern richtig (Abholen statt Schieben, nur lesen, Hash in der Datenbank, Erzeugen nur mit Passwort und Code, Tabelle wird bei der Wiederherstellung verworfen). Er passt aber an neun Stellen nicht zum heutigen Code oder lässt eine Lücke. Diese Punkte stehen als P1 bis P9 in Abschnitt 12 des Entwurfs und sind Bedingung für den Bau.

Bedingungen:

1. P1 bis P9 aus Entwurf 41, Abschnitt 12, werden mitgebaut (nicht nachgereicht).
2. Nach dem Bau: Opus prüft den Code, danach **Fable** (Schlüssel, Rechte, Gegenprobe über alle Wege), wie in Abschnitt 9 vorgesehen.
3. Das Release mit diesem Baustein braucht die **Wurzelsignatur**, weil P5 `app/src/Update/DbRestore.php` ändert (Vertrauenskern).
4. Vor dem ersten echten Schlüssel auf `br-foto.com`: Messung T5 (kommt `Authorization` an, 60 Sekunden, Durchsatz) mit einem Wegwerf-Schlüssel, nur nach Freigabe von Lutz.
5. Die Entscheidungen von Lutz (Abschnitt 11) gelten unverändert: Datenbank, nach dem Livegang, Hinweisband plus Wächter, ohne Ende-zu-Ende-Verschlüsselung und ohne feste Adressbindung.

## 2. Womit verglichen wurde

Gelesen (Stand Arbeitsordner 31.12.2026, Commit `a413a9f` plus uncommittete Änderungen der Bau-Sitzung): `Backup/Backup.php`, `Backup/Restore.php`, `Admin/BackupPages.php`, `Admin/AdminController.php` (Routen, Hülle `add()`, `transportOk`, `fullSession`, `confirmAdminGrant`), `Router.php`, `App.php`, `Request.php`, `Response.php`, `Auth/RateLimiter.php`, `Auth/ClientIp.php`, `Auth/Audit.php`, `Auth/Schema.php`, `Auth/SessionStore.php` (`find`), `Update/DbRestore.php`, `Update/Maintenance.php`, `public/index.php`, `public/.htaccess`, `tools/restore-probe.sh` (Stellen zu Originalen).

Seit dem Entwurf dazugekommen und berücksichtigt: Update im Admin (Wartungsmodus, Rückspielen der Datenbank, Vertrauenskern), die Prüfung der Pfadspalten in `Restore` (in Arbeit bei der Bau-Sitzung). **Schema steht bei 11**, es gibt keine Migration 12.

**Nicht gemacht:** keine Tests ausgeführt (es gibt noch keinen Code dazu), nichts auf all-inkl angesehen, `Accounts.php` und `Enrollment.php` nur an den genannten Stellen gelesen.

## 3. Antworten auf die Fragen aus Abschnitt 9

| Frage | Antwort |
|---|---|
| (a) Reichen 3.3/3.4 gegen Abfluss bei gestohlenem Schlüssel? | **Nein, nicht für das Erkennen.** Verhindern lässt sich der Abfluss ohne zweiten Faktor nicht; das ist bekannt und entschieden. Aber „zuletzt benutzt“ wird jede Nacht vom Homeserver überschrieben, ein Dieb fällt nicht auf. Dazu P1 (Adresswechsel ins Protokoll, Paketzähler je Tag, Wiederabruf-Signal). |
| (b) Sperre je Adresse richtig? | **Im Ansatz ja, in zwei Punkten falsch gebaut worden wäre:** Ein gültiger Schlüssel darf von der Fehlversuch-Sperre nie betroffen sein (sonst Aussperren aus demselben Netz), und die globale Bremse von `gate()` teilt ihren Zähler mit der Anmeldung. Dazu P3. Brute-Force ist bei 256 Bit ausgeschlossen. |
| (c) „Erzeugen nur mit Passwort und Code“ ausreichend gegen F1? | **Ja**, zusammen mit der Bindung an das Konto des Erzeugers. Ergänzt: Zurücksetzen des Erzeuger-Kontos widerruft dessen Schlüssel (P9). |
| (d) Widerruf ohne Bestätigung vertretbar? | **Ja.** Er nimmt nur Rechte weg, ist durch Sitzung und CSRF geschützt und steht im Protokoll. Schlimmster Fall: Jemand mit gestohlener Sitzung stoppt die Sicherung; das meldet das Skript (401, Rückgabewert) und nach 3 Tagen das Hinweisband. |
| (e) Ende-zu-Ende-Verschlüsselung in Version 1? | **Nein.** Die Begründung in 3.6 trägt; entschieden von Lutz. |
| (f) Tabelle bei der Wiederherstellung verwerfen? | **Ja, richtig.** Zusätzlich muss das auch der Update-Rückweg tun (P5), sonst wird ein Widerruf rückgängig gemacht. |

## 4. Befunde

Einzelheiten und die verbindliche Fassung stehen im Entwurf 41, Abschnitt 12.

| Nr. | Risiko | Befund | Lösung (kurz) |
|---|---|---|---|
| P1 | hoch | Missbrauch eines gestohlenen Schlüssels ist nicht erkennbar: Anzeige zeigt nur den letzten Abruf. | Adresswechsel ins Protokoll, Hinweisband ab 4 Paketen in 24 h (429 ab 7), Wiederabruf-Zähler über höchste geholte Foto-Nummer. |
| P2 | mittel | Die Hülle `AdminController::add()` ruft auch für öffentliche Wege `fullSession()` auf und antwortet mit HTML. Widerspricht „nie Sitzung, nie Cookie“. | Vier Wege direkt am Router mit eigener Hülle; Test, dass eine Sitzung unberührt bleibt. |
| P3 | mittel | Sperre unscharf: Gültiger Schlüssel könnte mitgesperrt werden; `gate()` mit globaler Bremse würde die Anmeldung aller Konten bremsen. | Erst prüfen, nur Fehlversuche buchen; eigene Regel `tokglobal`; ohne aktiven Schlüssel nichts schreiben. |
| P4 | mittel | `HEAD` wird wie `GET` behandelt: `VACUUM INTO` läuft, Kopie bleibt bis zu einer Stunde liegen, Zähler verbraucht. | Alles außer `GET` mit 404 abweisen, vor der Schlüsselprüfung. |
| P5 | mittel | `Update/DbRestore` spielt die alte Datenbank zurück: widerrufene Schlüssel gelten wieder. | `DbRestore` löscht `backup_tokens`; Release braucht Wurzelsignatur. |
| P6 | mittel | Je Original ein Protokolleintrag: erster Lauf erzeugt tausende, die Kettenprüfung wird langsam. Name des Schlüssels ist Eingabe. | Ein Eintrag je Lauf, Mengen in der Tabelle; nur die Kennung ins Protokoll; `last_used` höchstens einmal je Minute. |
| P7 | mittel | Skript benutzt Pfade aus der Liste und packt das Paket ungeprüft aus: Ein übernommener Webserver könnte auf dem Homeserver Dateien anlegen. | Liste und `tar`-Inhalt gegen feste Muster prüfen; `Retry-After` beachten; Scheiben verkleinern. |
| P8 | mittel | Verknüpfung `originals` im Paketordner: `Restore` verschiebt und löscht Quellen (Archiv würde geleert), `restore-probe.sh` folgt Verknüpfungen nicht. | Keine Verknüpfung; `--bereitstellen` baut eine geprüfte Kopie; Archiv nie beschreibbar einbinden. |
| P9 | mittel | Schlüssel überlebt das Zurücksetzen des Erzeuger-Kontos (Verdachtsfall). | `account_reset` und `emergency_reset` widerrufen die Schlüssel des Kontos. |

Niedrig (nur genannt, im Entwurf unter P10): Nummer der Migration (nächste freie statt fest 12); `503` während eines Updates; Hinweisband nur bei aktivem Schlüssel; kein zweiter Schlüssel durch Neu laden der Anzeige; Ziffernlänge in `Range` begrenzen; Ort der Dauersicherung (pve10 ist Testserver) entscheidet Lutz; Aufwand etwa 4 statt 3 Tage; 401 gegenüber 404 verrät, ob die Funktion benutzt wird (hingenommen).

## 5. Was am Entwurf bestätigt wird

- Abholen durch den Homeserver, keine offene Tür ins Heimnetz; FTPS-Spiegel und Push zu Recht verworfen.
- Schlüssel 256 Bit, nur SHA-256 in der Datenbank, `hash_equals`, Blindvergleich bei unbekannter Kennung.
- Nur Kopf `Authorization`, nie in der Adresse. Durchreichen ist in `.htaccess` und `Request::header()` vorhanden; ob all-inkl es tut, zeigt `ping`.
- Paketformat unverändert; `LK_APP_KEY` ist nie Teil der Sicherung.
- Erzeugen mit `confirmSensitive` nach dem Muster `confirmAdminGrant`; höchstens 3 Schlüssel; immer mit Ablauf.
- `Cross-Origin-Resource-Policy: same-origin` und die übrigen Kopfzeilen kommen schon aus `SecurityHeaders` und `backupHeaders()`.

## 6. Nächster Schritt

Lutz gibt den Bau frei (oder nicht). Dann baut Sonnet nach Entwurf 41 einschließlich Abschnitt 12, in den Teilen T1 bis T4; danach Opus, dann Fable auf den Code, dann T5.

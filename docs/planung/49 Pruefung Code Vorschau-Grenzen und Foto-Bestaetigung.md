# 49 Prüfung Code: Vorschau-Grenzen und Foto-Bestätigung

Stand 18.12.2026, Opus-Prüfung (`/code-review high`) der Commits `cddbf17` und `d15cf74`. Tests: 1 792 Prüfungen, 0 Fehler. Nichts gepusht, nichts auf dem Server.

**Ergebnis: keine Befunde mit Risiko mittel oder höher. Freigabe.** Es wurde nichts geändert.

## cddbf17 Live-Vorschau
- Grenze 600 je 15 Minuten und höchstens 3 Galerien-Blöcke (422) sind richtig eingebaut. Die Prüfung läuft nach `Blocks::parse` und vor dem Rendern, gilt also auch für `ziel=home` (gleicher `$list`). Der Test deckt 3 gut / 4 abgelehnt und die neue Ratengrenze ab.
- Die Ratenbegrenzung zählt vor der Blockprüfung; abgelehnte Anfragen zählen mit (gewollt, kein Umgehen durch 422).

## d15cf74 Bestätigung vor dem Papierkorb
Geprüft und in Ordnung:
- **Umgehung:** `bestaetigt=1` kann der Client immer setzen. Das ist eine Schutzfunktion gegen Versehen, keine Sicherheitsgrenze; wer angemeldet ist und CSRF hat, darf ohnehin löschen. Kein Befund.
- **Leere, fremde, gelöschte Nummern:** `photosBulk` bricht bei leerer Liste oder 0 vorhandenen Fotos vorher ab; in `photoUsageConfirm` werden gelöschte oder unbekannte Nummern übersprungen (`deleted_at IS NULL`), zählen nicht als „benutzt“.
- **`zurueck`:** läuft vor dem Aufruf durch `safeNext`; `$back` wird als Hidden-Feld maskiert wieder ausgegeben. Keine offene Weiterleitung.
- **CSRF:** Die Bestätigungsseite ist ein POST-Formular mit `_csrf`; die Route selbst prüft CSRF wie bisher.
- **Maskierung:** Alle Ausgaben (`what`, `note`, Namen, Nutzungs-Labels, Feldnamen und -werte, `action`, `cancel`) laufen durch `$e`. Titel mit Gänsefüßchen oder HTML bleiben harmlos.
- **Listenfelder:** `ids[]` wird richtig wiederholt (Korrektur aus Prüfung 46 B1 ist drin).
- **50+ benutzte Fotos:** Anzeige auf 50 Zeilen und „und N weitere“, je Foto höchstens 20 Nutzungen. Die Bestätigung gilt weiter für alle Nummern im Formular.

## Hinweise (Risiko niedrig, nur genannt)
- **L1 Zweiter Weg ohne Foto-Bestätigung:** `MedienPages::medienTrash` (Medien → „In den Papierkorb“) legt ausgewählte Fotos (`$ph`) und Fotos in gelöschten Ordnern ohne diese Bestätigung in den Papierkorb; dort wird nur die Dateinutzung (`usageConfirm`) geprüft. Wer Fotos über Medien statt über die Fotoliste löscht, bekommt keine Warnung. Empfehlung: `photoUsageConfirm` dort für `$ph` mitbenutzen (Rückweg und Felder anpassen). Gehört zum Rest von Entwurf 44 („Foto-Teil von Verwendet in“).
- **L2 Aufwand:** `forPhoto` liest je Foto alle Seiten-Blöcke und die Startseite (mit `str_contains`-Vorfilter). Bei sehr vielen ausgewählten Fotos (mehrere Hundert) sind das Hunderte Abfragen. Für den Verwaltungsalltag unkritisch; bei Bedarf Nutzung einmal für alle Nummern berechnen.
- **L3 Tests:** Der neue Test deckt nur ein benutztes Foto ab (Bestätigungsseite, nichts gelöscht, mit `bestaetigt=1` gelöscht). Nicht einzeln belegt: unbenutztes Foto löscht ohne Bestätigung (wird indirekt durch andere Tests mit Papierkorb abgedeckt), gemischte Auswahl, gelöschte/fremde Nummer, fremdes `zurueck`, mehr als 50 Zeilen.
- **L4:** `live` ist in der Foto-Bestätigung immer `false`, die Zeile „(auf der Live-Seite)“ erscheint also nie; die Hinweisnachricht `trashed_live` kommt nach dem Löschen weiterhin.
- **L5:** Aus der Galerieseite (`gallery.php`) löst „In den Papierkorb“ nun fast immer die Bestätigungsseite aus (die Fotos stehen ja in dieser Galerie), zusätzlich zum `data-confirm`-Dialog des Browsers. Doppelte Nachfrage, aber gewollt.

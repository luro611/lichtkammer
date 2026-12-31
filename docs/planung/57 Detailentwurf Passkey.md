# Detailentwurf: Passkey (Schritt 6)

Stand: 31.12.2026. **Nur Entwurf, nichts gebaut. Risiko „hoch“** (Anmeldung): vor dem Bau prüft Fable (ersatzweise Opus mit `/code-review max`), nach dem Bau noch einmal.

Grundlage: Plan `03` (Schritt 6), Entwürfe `05` (Abschnitt 10) und `07` (N8), Code `app/src/Auth/`.

## 1. Ziel und Grenzen

- Ein Passkey (Face ID, Touch ID, Windows Hello, Sicherheitsschlüssel) ersetzt **Passwort und TOTP in einem Schritt**.
- Er kommt **zusätzlich**. Passwort plus TOTP und die Wiederherstellungscodes bleiben für jedes Konto Pflicht. Ein Konto nur mit Passkey gibt es nicht.
- Nicht in Stufe 1: Bestätigung heikler Aktionen (Sicherung, Administrator vergeben, Update) per Passkey. Dort bleibt Passwort plus Code.
- Kein Attestation-Nachweis (`attestation: "none"`): Wir prüfen nicht, von welchem Hersteller der Schlüssel stammt.

## 2. Bibliothek oder eigener Code

Plan `03` nennt `lbuchs/WebAuthn`. Empfehlung jetzt: **eigene kleine Prüfung** (eine Klasse, etwa 200 Zeilen).

| | Eigene Prüfung (empfohlen) | `lbuchs/WebAuthn` einbinden |
|---|---|---|
| Umfang | ES256 und RS256, nur `none` | viele Attestation-Formate, CBOR, Zertifikate |
| Fremder Code im Anmeldeweg | keiner | einige tausend Zeilen, Updates selbst nachziehen |
| Voraussetzung | PHP-Erweiterung `openssl`, Browser ab 2023 | `openssl`, `mbstring` |
| Risiko | eigener Fehler in der Prüfung (dagegen: feste Prüfliste, Gegentests, Fable) | unbenutzter Code als Angriffsfläche |

Möglich wird der kurze Weg, weil der Browser den öffentlichen Schlüssel fertig liefert (`getPublicKey()`, SPKI/DER) und die `authenticatorData` einzeln (`getAuthenticatorData()`). CBOR muss der Server dann nicht lesen. Ohne Attestation ist das `attestationObject` ohnehin nicht unterschrieben, es geht also nichts verloren.

**Vor dem Bau messen:** ob `openssl` auf all-inkl geladen ist (Systemprüfung um diese Zeile erweitern). Fehlt sie, bleibt der Passkey dort ausgeblendet.

## 3. Feste Werte

- **RP-ID:** genau der Host aus `LK_BASE_URL` (nicht die übergeordnete Domain, damit keine andere Subdomain Anfragen stellen kann).
- **Erlaubte Herkunft:** genau Schema, Host und Port aus `LK_BASE_URL`. Nie aus dem `Host`-Kopf der Anfrage.
- **HTTPS** Pflicht (Ausnahme `http://localhost` für Tests).
- **`userVerification: "required"`**, das UV-Bit wird geprüft. Ohne Gerätesperre wäre der Passkey nur ein Faktor.
- **`residentKey: "required"`**, damit die Anmeldung ohne Benutzernamen geht.
- Benutzerkennung: das vorhandene `users.webauthn_handle`.
- Höchstens 10 Passkeys je Konto.

## 4. Datenmodell (Migration 12, nur additiv)

```sql
CREATE TABLE passkeys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id),
    credential_id TEXT NOT NULL UNIQUE,   -- base64url
    public_key TEXT NOT NULL,             -- PEM
    alg INTEGER NOT NULL,                 -- -7 (ES256) oder -257 (RS256)
    sign_count INTEGER NOT NULL DEFAULT 0,
    name TEXT NOT NULL,                   -- vom Nutzer, z. B. „MacBook“
    created_at INTEGER NOT NULL,
    last_used_at INTEGER
);
CREATE INDEX passkeys_user ON passkeys(user_id);
CREATE TABLE webauthn_challenges (
    id_hash TEXT PRIMARY KEY,             -- HMAC der Challenge
    purpose TEXT NOT NULL CHECK (purpose IN ('login','register')),
    user_id INTEGER,                      -- nur bei register
    bind_hash TEXT NOT NULL,              -- HMAC des Cookies (login) oder der Sitzung (register)
    expires_at INTEGER NOT NULL
);
```

**Rückweg:** Älterer Code ignoriert beide Tabellen (`Schema::migrate` tut bei neuerem Stand nichts). Vor der Migration entsteht wie immer eine Kopie der Datenbank. Eine Sicherung mit Schema 12 lässt sich nicht in eine ältere Version einspielen; das meldet die Wiederherstellung schon heute.

Der öffentliche Schlüssel ist kein Geheimnis und wird nicht verschlüsselt.

## 5. Abläufe

### 5.1 Hinzufügen (angemeldet, Seite „Mein Konto“)

1. Aktuelles Passwort **und** TOTP-Code (`Auth::confirmSensitive`). Eine Sitzung vom vertrauten Gerät reicht allein nicht.
2. Server erzeugt 32 Zufallsbytes, speichert sie (5 Minuten, an Sitzung und Konto gebunden) und gibt die Optionen zurück, samt `excludeCredentials`.
3. Browser: `navigator.credentials.create()`. Er schickt `clientDataJSON`, `authenticatorData`, öffentlichen Schlüssel, Algorithmus und Namen, mit CSRF-Token.
4. Server prüft (alles muss stimmen): Challenge vorhanden, nicht abgelaufen, **beim Lesen gelöscht**; `type = webauthn.create`; `origin` exakt; `crossOrigin` nicht `true`; `rpIdHash`; Bits UP, UV und AT; Algorithmus aus der Liste; Schlüssel lässt sich mit `openssl` laden und passt zum Algorithmus (EC P-256 bzw. RSA ab 2048 Bit); Kennung aus `authenticatorData` neu.
5. Speichern, Protokoll `passkey_added`, Hinweis im Konto.

### 5.2 Anmelden

1. Login-Seite: Knopf „Mit Passkey anmelden“ (nur mit JavaScript und Browser-Unterstützung sichtbar).
2. `POST /admin/login/passkey/start` mit dem Token vor der Anmeldung (`PreCsrf`). Challenge an das Cookie `lk_pre` gebunden. Keine Kontoliste (`allowCredentials` leer), damit nichts über Konten verraten wird.
3. `navigator.credentials.get()`.
4. `POST /admin/login/passkey`: Challenge einlösen (einmalig), Zugangsdaten über `credential_id` suchen, `userHandle` muss zum Konto passen, Konto nicht deaktiviert, `type = webauthn.get`, `origin`, `rpIdHash`, UP und UV, Signatur über `authenticatorData || SHA-256(clientDataJSON)`.
5. Zähler: Ist der gespeicherte Wert größer 0 und der neue nicht größer, ablehnen und protokollieren (`passkey_counter`). Synchronisierte Passkeys melden immer 0, das ist in Ordnung.
6. Sofort eine Sitzung `full` (neue Kennung), `noteLogin` wie bisher. Kein „vertrautes Gerät“ nötig.

Jede Ablehnung gibt dieselbe Meldung: „Anmeldung mit Passkey hat nicht geklappt. Bitte mit Passwort anmelden.“

### 5.3 Entfernen und Umbenennen

Entfernen verlangt Passwort und Code; danach enden alle anderen Sitzungen und vertrauten Geräte dieses Kontos. Umbenennen braucht nur CSRF. Administratoren sehen bei anderen Konten nur die Anzahl und können alle entfernen (mit Bestätigung).

## 6. Wiederherstellung und Sonderfälle

| Fall | Verhalten |
|---|---|
| Gerät weg | Anmelden mit Passwort und TOTP, Passkey entfernen |
| Telefon mit TOTP weg | Wiederherstellungscode wie bisher, oder Passkey nutzen und danach TOTP neu einrichten lassen |
| Konto zurücksetzen (`createReenroll`) | **alle Passkeys des Kontos sofort löschen**, wie TOTP und Codes |
| Konto deaktiviert | Anmeldung abgelehnt; Passkeys bleiben für eine spätere Freigabe |
| Passwort geändert | Passkeys bleiben; die Seite zeigt die Liste zum Prüfen |
| Adresse (`LK_BASE_URL`) wechselt | alle Passkeys unbrauchbar, Anmeldung mit Passwort und TOTP geht weiter |
| Sicherung einspielen | Passkeys kommen mit, offene Challenges werden gelöscht |

## 7. Angriffe und Gegenmaßnahmen

| Angriff | Gegenmaßnahme |
|---|---|
| Phishing-Seite | Browser bindet an die RP-ID; Server prüft `origin` |
| Antwort mitschneiden und wiederholen | Challenge einmalig, 5 Minuten, an Cookie bzw. Sitzung gebunden |
| Login-CSRF | `PreCsrf` und Bindung an `lk_pre` |
| Gestohlene Sitzung richtet eigenen Passkey ein | Passwort und TOTP nötig |
| Challenge-Flut | Grenze je IP, abgelaufene Zeilen beim Anlegen löschen, Obergrenze der Tabelle |
| Fremdes Konto sperren durch Fehlversuche | Fehlversuche zählen **je IP**, nicht auf `user2fa` (Abweichung von `05`: eine Signatur lässt sich nicht erraten, eine Kontosperre wäre nur ein Störmittel) |
| Abgeschwächter Algorithmus | Liste fest, gespeicherter `alg` zählt, nie der Wert aus der Anfrage |
| Kopierter Sicherheitsschlüssel | Zählerprüfung |
| Eingeschleustes Skript | unverändert: CSP `script-src 'self'`; ein Skript im Admin könnte trotzdem nichts ohne Passwort hinzufügen |

## 8. Bau in Stufen

1. Migration 12, Klasse `Auth/WebAuthn` (nur Prüfen), Tests.
2. „Mein Konto“: Hinzufügen, Liste, Entfernen; Rücksetzen löscht mit.
3. Anmeldung, Skript `passkey.js`, Systemprüfung, Anleitung.

Neue Dateien unter `app/src/Auth/` und geänderte Vertrauensdateien: prüfen, ob das Release die Wurzelsignatur braucht (`Update/TrustCore`).

## 9. Tests

Software-Schlüssel im Test (`openssl_pkey_new`, P-256 und RSA) erzeugt echte Antworten.

- Gut: Hinzufügen, Anmelden, zwei Passkeys, Zähler 0.
- Jede Prüfung aus 5.1 und 5.2 einzeln brechen: Challenge falsch, alt, zweimal, fremdes Cookie, falscher Zweck; `origin` mit anderem Port oder Subdomain; `rpIdHash`; ohne UV; falscher Typ; Signatur verändert; fremder `userHandle`; Konto deaktiviert; Zähler rückwärts; kaputtes JSON; überlange Felder.
- Rechte: ohne CSRF, ohne Sitzung, fremden Passkey entfernen, ohne Passwort hinzufügen.
- Migration auf Bestandsdatenbank, Rücksetzen löscht Passkeys.
- Von Hand: Safari (Mac, iPhone), Chrome, Windows Hello, je nach Gerät der zweiten Person. Auf all-inkl erst nach Freigabe.

## 10. Offene Fragen an Lutz

| Nr. | Frage | Empfehlung |
|---|---|---|
| P1 | Welche Adresse ist endgültig die Anmeldeadresse (`br-foto.com`, `www.br-foto.com` oder `lichtkammer.br-foto.com`)? Ein späterer Wechsel macht alle Passkeys ungültig. | Die Adresse, die heute in `LK_BASE_URL` steht, und dabei bleiben |
| P2 | Eigene kleine Prüfung statt `lbuchs/WebAuthn`? | Ja, eigene Prüfung |
| P3 | Sollen Passkeys auch Sicherung, Administrator-Vergabe und Update bestätigen dürfen? | Vorerst nein, später als eigener Schritt |
| P4 | Welche Geräte nutzt die zweite Person? | Nur zum Testen wichtig |
| P5 | Synchronisierte Passkeys (iCloud-Schlüsselbund, Google) zulassen? | Ja; Sicherheit hängt dann auch am Apple- bzw. Google-Konto |

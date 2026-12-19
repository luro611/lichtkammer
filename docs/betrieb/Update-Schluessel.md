# Schlüssel für Update-Pakete (Update im Admin)

Betrifft nur das spätere „Verwaltung → Update“ (Entwurf 15, Abschnitt 10). **Nicht verwechseln** mit dem SSH-Schlüssel `~/.ssh/lichtkammer-signatur`: Der signiert nur das Testpaket für lurohome.de (`docs/betrieb/Signatur-Schluessel.md`) und bleibt unberührt. Die Update-Schlüssel sind eigene libsodium-Schlüssel (ed25519).

## Zwei Schlüssel (Entscheidung von Lutz, 19.11.2026)

| Schlüssel | Wo | Wofür |
|---|---|---|
| **Release-Schlüssel** | verschlüsselt auf Lutz' Mac, Sicherung getrennt | signiert jedes Paket von Hand beim Release (`MANIFEST.sig`) |
| **Wurzelschlüssel** | offline (verschlüsselter USB-Stick im Safe plus Ausdruck der Passphrase-Hinweise), nie auf dem Mac | nötig, wenn ein Paket die Liste der öffentlichen Schlüssel ändert **oder den Vertrauenskern** (`app/src/Update/*`, `app/bootstrap.php`, `public/index.php`; `MANIFEST.root.sig`) |

Claude kennt keinen der privaten Schlüssel und keine Passphrase und erzeugt nie einen echten Schlüssel. Zum Testen nutzt der Code nur Wegwerf-Schlüssel.

## Stand im Code: Platzhalter

`app/src/Update/PublicKey.php` enthält **Platzhalter** (`platzhalter-release`, `platzhalter-wurzel`), die kein gültiger Schlüssel sind. Mit ihnen kann **kein** Paket angenommen werden. Vor dem ersten echten Update-Release trägt Lutz die echten öffentlichen Teile dort ein (und `key_id` in `tools/release-manifest.json`), dann commit.

## Einmalig: Schlüssel erzeugen (im eigenen Terminal)

Der Schlüsselordner ist `~/.lichtkammer-update` (oder `$LK_SIGN_DIR`), nie im Repository (das Werkzeug lehnt Pfade im Repository ab). Die Passphrase wird verdeckt abgefragt (mindestens 12 Zeichen, in den Passwort-Manager); der private Schlüssel liegt nur mit Argon2id verschlüsselt in der Datei (Rechte 600) und wird nie ausgegeben.

```bash
tools/release-sign.sh keygen release lk-release-1
```

Ohne `php` auf dem Mac läuft das über Docker (Image `lichtkammer-test`, `docker build -t lichtkammer-test -f tests/Dockerfile tests`); die Passphrase wird dann im Terminal-Tab eingetippt (`-it`).

Das Werkzeug druckt die Zeile für `PublicKey.php`, z. B. `'lk-release-1' => 'AbC…=',`. Genauso für die Wurzel auf dem **Offline-Rechner/Stick** (`keygen root lk-wurzel-1`), dort nur den öffentlichen Teil herausnehmen.

Die Schlüsseldatei **sichern**: verschlüsselter Datenträger, getrennt vom Mac; Passphrase im Passwort-Manager. Nicht in Nextcloud, nicht ins Repo, nicht per Mail.

## Beim Release (Paket signieren)

Ablauf nach Entwurf 15, 10.10 S1: Signiert wird nur, was Lutz selbst gebaut hat.

1. Tag lokal auschecken, `tools/release-zip.sh` lokal bauen (erzeugt `MANIFEST.json` mit; braucht `php`, sonst fehlt das Manifest und eine Warnung erscheint). Prüfsumme mit dem Zip aus GitHub Actions vergleichen; nur bei Gleichheit weiter.
2. `tools/release-sign.sh sign dist/lichtkammer-<Version>.zip --key ~/.lichtkammer-update/lk-release-1.key` (Passphrase eintippen). Das hängt `MANIFEST.sig` als zusätzlichen Eintrag ans Zip und schreibt `.sha256` neu. Ändert das Release die Schlüsselliste oder den Vertrauenskern (siehe oben), zusätzlich `--root-key <Wurzelschlüssel-Datei>` (Wurzelschlüssel vom Stick; das Werkzeug fragt die Passphrase des Wurzelschlüssels **eigens** ab, sie ist eine andere als die des Release-Schlüssels, Entscheidung aus der Fable-Prüfung, Bericht 54).
3. Das fertige Zip von Hand am GitHub-Release hochladen.

## Was geprüft wird (Prüfer `app/src/Update/PackageChecker`)

Signatur über die genauen Bytes von `MANIFEST.json` mit Vorsilbe `lichtkammer-update-v1\0` (Wurzel: `lichtkammer-update-root-v1\0`), erst danach wird das JSON gelesen; Manifest streng (feste Felder, keine doppelten Schlüssel); jede Datei gegen Größe und SHA-256; nur `app/**`, `public/**` werden installiert, `.php` nur unter `app/` und `public/index.php`; Versionsregeln (nur aufwärts, `min_from`, `revoke_below`, höchste gesehene Version), PHP-Version, Erweiterungen, neue Pflicht-Einstellungen (`requires_env`), Schemastand, Syntax jeder PHP-Datei. Das Paket wird dabei nur gelesen; es wird nichts geschrieben.

## Verlust oder Verdacht auf Missbrauch

Release-Schlüssel verloren oder gestohlen: neues Paar erzeugen, die neue Schlüsselliste mit dem **Wurzelschlüssel** signieren und als Update ausliefern; für Installationen, die dem alten Schlüssel nicht mehr trauen sollen, hilft nur das Update per FTP (Entwurf 15, Abschnitt 3). Wurzelschlüssel verloren: Schlüsselliste lässt sich dann nur noch per FTP ändern.

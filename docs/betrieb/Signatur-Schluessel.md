# Signaturschlüssel für Downloads

Mit diesem Schlüssel signiert Lutz das Testpaket (später auch Releases). Empfänger prüfen damit, dass die Datei von ihm stammt und unverändert ist. Verfahren: SSH-Signatur (`ssh-keygen -Y sign`), Namespace `lichtkammer`, Kennung `luro@lurohome.de`.

## Einmalig: Schlüssel anlegen (im eigenen Terminal)

Claude legt den Schlüssel nicht an und kennt die Passphrase nie.

```bash
ssh-keygen -t ed25519 -f ~/.ssh/lichtkammer-signatur -C "lichtkammer-release"
```

Eine **Passphrase vergeben** (Passwort-Manager). Es entstehen `lichtkammer-signatur` (privat, nie weitergeben) und `lichtkammer-signatur.pub` (öffentlich).

## Öffentlichen Teil veröffentlichen

Die Datei `allowed_signers` (eine Zeile) liegt unter `https://lurohome.de/lichtkammer/allowed_signers`. Der Inhalt liegt im Repo als `docs/betrieb/allowed_signers` (`tools/signieren.sh` prüft damit selbst) und muss dort unverändert hochgeladen werden; die Zeile sieht so aus:

```text
luro@lurohome.de namespaces="lichtkammer" ssh-ed25519 AAAA… lichtkammer-release
```

Den **Fingerabdruck** (`ssh-keygen -lf ~/.ssh/lichtkammer-signatur.pub`, beginnt mit `SHA256:`) zusätzlich auf einem zweiten Weg nennen (z. B. in der Mail an Tester), damit jemand, der die Webseite nicht allein vertrauen will, abgleichen kann.

## Privaten Schlüssel sichern

- Eine Kopie von `~/.ssh/lichtkammer-signatur` auf einen **verschlüsselten** Datenträger (z. B. verschlüsseltes Disk-Image oder USB-Stick), getrennt vom Rechner. Die Passphrase im Passwort-Manager.
- Nicht in Nextcloud, nicht ins Repo, nicht per Mail.

## Bei Verlust oder Verdacht auf Missbrauch

1. Neuen Schlüssel anlegen (wie oben), `allowed_signers` auf lurohome.de ersetzen, den neuen Fingerabdruck allen Testern mitteilen.
2. Bei Missbrauch (Schlüssel gestohlen): die Zeile des alten Schlüssels sofort aus `allowed_signers` entfernen und die Tester warnen, früher signierte Downloads erneut zu prüfen.
3. Bei bloßem Verlust ohne Verdacht: bereits ausgelieferte Pakete bleiben gültig, neu signieren geht nur mit dem neuen Schlüssel.

## Signieren und prüfen

```bash
tools/testpaket.sh                                   # baut dist/lichtkammer-testpaket-<Version>.zip
tools/signieren.sh dist/lichtkammer-testpaket-<Version>.zip    # schreibt …zip.sig und prüft sie selbst
```

Hochladen: Zip, `.sha256` und `.sig` nach `https://lurohome.de/lichtkammer/download/`. Anderer Schlüsselpfad: `LK_SIGNATUR_SCHLUESSEL=/pfad/zum/schluessel tools/signieren.sh …`.
Prüfen als Empfänger: `tools/pruefen-signatur.sh <Zip>` oder die Befehle aus der LIESMICH im Paket.

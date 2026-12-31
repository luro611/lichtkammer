<?php /** @var callable $e @var callable $asset @var callable $text @var string $csrf @var string $version @var int $schema @var ?string $unavailable @var ?array $state @var ?array $active @var $prepared @var bool $installedHasManifest @var ?string $next @var ?array $hints @var bool $migrated @var bool $canDb @var bool $needDb @var int $maxUpload @var string $maxSeen @var bool $needsBuild @var bool $rebuildPending @var bool $dirty @var int $dirtyN @var ?string $error @var ?string $notice @var $check @var ?string $uploadId @var string $pkgHash */
use Lichtkammer\Admin\SystemCheck;
$swapWarnings = $swapWarnings ?? [];
$done = $done ?? false;
$built = $built ?? false;
$retryBuild = $retryBuild ?? false;
$steps = [['entpackt', 'Paket geprüft und entpackt'], ['gesichert', 'Sicherung angelegt (Datenbank und alte Dateien)'], ['getauscht', 'Neue Dateien eingespielt'], ['migriert', 'Datenbank auf dem neuen Stand'], ['bestaetigt', 'Neue Version läuft, Update abgeschlossen']];
$order = ['entpackt' => 1, 'gesichert' => 2, 'getauscht' => 3, 'migriert' => 4, 'bestaetigt' => 5];
$reached = $active !== null ? ($order[$active['phase']] ?? 0) : 0;
$hintText = [
    'htaccess_manuell' => 'Die Datei .htaccess auf diesem Server enthält eigene Zeilen oder stammt nicht von Lichtkammer und wurde deshalb nicht angefasst. Bitte nach dem Update per FTP angleichen (Anleitung im Änderungsverlauf der neuen Version).',
    'htaccess_zurueck' => 'Der Server hat die neue Datei .htaccess nicht angenommen; die alte wurde zurückgelegt. Bitte nach dem Update per FTP angleichen.',
    'health_unklar' => 'Ob der Server die neue Datei .htaccess annimmt, ließ sich von hier aus nicht prüfen (der Server erreicht sich nicht selbst). Bitte jetzt die Seite und den Admin in einem neuen Browserfenster öffnen; kommt ein Serverfehler, per FTP die alte .htaccess aus dem Ordner alt-… zurücklegen.',
    'altmanifest_fehlt' => 'Das ist das erste Update über die Oberfläche: Die installierte Version hat keine Inhaltsliste. Dateien in app/, die Lichtkammer nicht kennt, wurden deshalb als Ihre eigenen übernommen (nichts geht verloren; Reste alter Dateien können liegen bleiben).',
];
$mb = static fn (int $b): string => SystemCheck::human($b);
?>
<section class="hero">
  <p class="eyebrow">Verwaltung</p>
  <h1>Lichtkammer <em>aktualisieren</em></h1>
  <p class="intro">Hier spielen Sie eine neue Version ein, ohne FTP: Sie laden die Datei <span class="mono">lichtkammer-&lt;Version&gt;.zip</span> von der Release-Seite auf Ihren Rechner, laden sie hier hoch und bestätigen mit Passwort und Code. Lichtkammer prüft die digitale Signatur, legt vorher eine Sicherung an und stellt bei Problemen den alten Stand wieder her. Ihre Fotos, Seiten und Einstellungen bleiben unberührt.</p>
<?php include __DIR__ . '/../partials/notices.php'; ?>
<?php if ($error !== null): ?>
  <div class="notice error" role="alert"><?= $e($error) ?></div>
<?php endif; ?>
<?php if ($notice !== null): ?>
  <div class="notice" role="status"><?= $e($notice) ?></div>
<?php endif; ?>

  <p class="small muted">Installiert: <strong>Version <?= $e($version) ?></strong> · Datenbankstand <?= (int) $schema ?><?= $maxSeen !== $version ? ' · höchste je eingespielte Version ' . $e($maxSeen) : '' ?></p>

<?php if ($unavailable !== null): ?>
  <div class="notice" role="note"><?= $e($text($unavailable)) ?></div>
  <?php if (in_array($unavailable, ['nicht_schreibbar', 'daten_im_webroot', 'erweiterung', 'entwicklung'], true)): ?>
  <p>Aktualisieren geht trotzdem: Laden Sie das Zip von der Release-Seite, entpacken Sie es und überspielen Sie <span class="mono">app/</span> und die Dateien aus <span class="mono">public/</span> per FTP (Anleitung <span class="mono">INSTALL.txt</span> im Paket, Abschnitt „Aktualisieren“). Danach unter Seiten → Veröffentlichen einmal neu veröffentlichen.</p>
  <?php endif; ?>
<?php elseif ($active !== null): ?>
  <h2 class="h-sec">Update läuft</h2>
  <div class="card form" id="upd-box">
<?php if ($prepared !== null): ?>
    <p>Von Version <strong><?= $e($version) ?></strong> auf <strong><?= $e($prepared->appVersion) ?></strong>.</p>
<?php endif; ?>
    <ol class="rows" id="upd-steps">
<?php foreach ($steps as $i => [$ph, $label]): ?>
      <li class="row"><span><?= $reached > $i ? '✔ ' : ($reached === $i ? '▸ ' : '○ ') ?><?= $e($label) ?></span></li>
<?php endforeach; ?>
    </ol>
    <p class="small muted">Während des Updates sperrt Lichtkammer das Schreiben im Admin (Wartungsmodus), aber nur für 10 Minuten. Machen Sie zwischen „Sicherung“ und „Tausch“ länger Pause, arbeitet der Admin wieder, und die Sicherung ist dann älter als Ihre letzten Eingaben; ein Zurückspielen der Datenbank verliert auch diese.</p>
<?php if ($hints !== null && isset($hints['modifiedN'])): ?>
<?php if ((int) $hints['modifiedN'] > 0): ?>
    <div class="notice" role="note"><strong>Hinweis:</strong> <?= (int) $hints['modifiedN'] ?> Datei(en) im Programmordner sind gegenüber der installierten Version verändert (z. B. <span class="mono"><?= $e(implode(', ', array_slice($hints['modified'], 0, 5))) ?></span>). Diese Änderungen werden durch das Update überschrieben. Wenn das nicht gewollt ist, brechen Sie jetzt ab.</div>
<?php endif; ?>
<?php foreach ($hints['warnings'] ?? [] as $w): if (isset($hintText[$w])): ?>
    <div class="notice" role="note"><?= $e($hintText[$w]) ?></div>
<?php endif; endforeach; ?>
<?php endif; ?>
<?php foreach ($swapWarnings as $w): ?>
    <div class="notice" role="note"><?= $e($hintText[$w]) ?></div>
<?php endforeach; ?>
<?php if ($next !== null): ?>
    <form method="post" action="/admin/update/schritt" id="upd-next" data-auto="<?= $error === null && !($hints !== null && ((int) ($hints['modifiedN'] ?? 0) > 0)) ? '1' : '0' ?>">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($active['id']) ?>">
      <button class="btn" id="upd-go" type="submit" data-busy="Einen Moment …"><?= $error !== null ? 'Erneut versuchen: ' : 'Weiter: ' ?><?= $e($next) ?></button>
    </form>
    <p class="small muted" id="upd-text" role="status">Jeder Schritt ist eine eigene kurze Anfrage. Mit Skript geht es von selbst weiter, ohne Skript klicken Sie je Schritt auf „Weiter“. Bleibt etwas stehen, einfach noch einmal „Weiter“ wählen.</p>
<?php endif; ?>
  </div>

  <h2 class="h-sec">Zurück zur alten Version</h2>
  <form class="card form" method="post" action="/admin/update/zurueck">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($active['id']) ?>">
<?php if ($active['phase'] === 'entpackt'): ?>
    <p class="muted">Bisher wurde nur vorbereitet; am laufenden Programm hat sich nichts geändert. Sie können das Update einfach abbrechen.</p>
    <button class="btn ghost" type="submit" formaction="/admin/update/abbrechen">Update abbrechen</button>
<?php else: ?>
    <p class="muted">Stellt den Programmcode auf den Stand von vor dem Update zurück. Ihre Fotos, Seiten und Einstellungen bleiben.</p>
<?php if ($canDb): ?>
    <div class="notice<?= $needDb ? ' error' : '' ?>" role="note"><strong>Die Datenbank wurde durch dieses Update verändert.</strong>
      <?= $needDb ? 'Der alte Programmcode läuft mit der neueren Datenbank nicht. Der Rückweg geht deshalb nur zusammen mit der Datenbank-Sicherung von vor dem Update.' : 'Der alte Programmcode läuft mit ihr; die Datenbank kann bleiben, wie sie ist.' ?>
      <strong>Wird die Datenbank-Sicherung zurückgespielt, gehen alle Eingaben seit dem Update verloren</strong> (neue Fotos, Änderungen an Seiten und Galerien, neue Konten, aber auch Sperren, geänderte Rollen und Passwörter), alle werden abgemeldet, kein Gerät gilt mehr als vertraut und die Schlüssel für den Homeserver werden gelöscht (bitte neu erzeugen). Das geschieht nie von selbst. Bitte nur zurückspielen, wenn gerade sonst niemand im Admin arbeitet. Die Datenbank-Sicherung ist so alt wie der Beginn des Updates.</div>
<?php if (!$needDb): ?>
    <label class="field check"><input type="radio" name="modus" value="code" checked> <span>Nur den Programmcode zurückstellen (empfohlen)</span></label>
<?php endif; ?>
    <label class="field check"><input type="radio" name="modus" value="beides"<?= $needDb ? ' checked' : '' ?>> <span>Code <strong>und Datenbank</strong> zurückstellen (Eingaben seit dem Update gehen verloren)</span></label>
    <label class="field check"><input type="checkbox" name="ack" value="1"> <span>Ich weiß, dass dabei Eingaben seit dem Update verloren gehen.</span></label>
    <label class="field"><span>Aktuelles Passwort (nur für „Code und Datenbank“)</span><input name="current_password" type="password" autocomplete="current-password"></label>
    <label class="field"><span>Aktueller Code aus der App (nur für „Code und Datenbank“)</span><input name="code" class="mono" inputmode="numeric" autocomplete="one-time-code"></label>
<?php endif; ?>
    <button class="btn ghost" type="submit">Zurück zur alten Version</button>
<?php endif; ?>
  </form>

<?php else: ?>
<?php if ($done): ?>
  <div class="notice ok" role="status"><strong>Das Update ist eingespielt.</strong> Lichtkammer läuft jetzt mit Version <?= $e($version) ?>.</div>
<?php endif; ?>
<?php if ($built): ?>
  <div class="notice ok" role="status">Die Seite wurde mit der neuen Version neu veröffentlicht.</div>
<?php endif; ?>
<?php if ($needsBuild): ?>
  <h2 class="h-sec">Seite neu veröffentlichen</h2>
<?php if ($dirty): ?>
  <div class="notice" role="note"><strong>Es wurde nicht automatisch veröffentlicht:</strong> <?= (int) $dirtyN ?> gespeicherte Änderung(en) warten noch auf „Veröffentlichen“. Damit das Update bei den Besuchern ankommt, veröffentlichen Sie selbst: <a href="/admin/veroeffentlichen">Seiten → Veröffentlichen</a>.</div>
<?php else: ?>
  <form class="card form" method="post" action="/admin/update/bauen" id="upd-next" data-auto="<?= $retryBuild ? '0' : '1' ?>">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <p>Die öffentlichen Seiten sind fertiges HTML. Damit Neuerungen bei den Besuchern ankommen, wird die Seite einmal neu veröffentlicht. Es sind keine ungespeicherten oder zurückgehaltenen Änderungen offen.</p>
    <button class="btn" id="upd-go" type="submit" data-busy="Wird veröffentlicht …"><?= $retryBuild ? 'Erneut versuchen' : 'Jetzt veröffentlichen' ?></button>
    <p class="small muted" id="upd-text" role="status">Mit Skript startet das von selbst.</p>
  </form>
<?php endif; ?>
<?php endif; ?>

<?php if ($check !== null): ?>
  <h2 class="h-sec">2. Prüfung bestanden</h2>
  <div class="card form">
    <p><strong>Neue Version <?= $e($check->version()) ?></strong> (installiert: <?= $e($version) ?>). Die Signatur stimmt<?= $check->rootSigned ? ' (auch die zweite Signatur für die Schlüsselliste)' : '' ?>, alle <?= count($check->install) + count($check->info) ?> Dateien stimmen mit der Inhaltsliste überein.</p>
    <p>Es werden <?= count($check->install) ?> Datei(en) in <span class="mono">app/</span> und im Webroot ersetzt (<?= $e($mb($check->totalBytes)) ?> entpackt). Ihre Daten, Fotos und die Datei <span class="mono">app/.env</span> bleiben unberührt.</p>
<?php if (!$check->manifest->backwardCompatibleDb): ?>
    <div class="notice error" role="alert"><strong>Achtung:</strong> Diese Version verändert die Datenbank so, dass die alte Version damit nicht mehr läuft. Ein Rückweg geht danach nur mit der Datenbank-Sicherung; Eingaben seit dem Update gingen dabei verloren.</div>
<?php endif; ?>
<?php if (!$installedHasManifest): ?>
    <div class="notice" role="note">Das ist das erste Update über die Oberfläche: Die installierte Version hat keine Inhaltsliste. Dateien in <span class="mono">app/</span>, die Lichtkammer nicht kennt, werden als Ihre eigenen übernommen.</div>
<?php endif; ?>
<?php if ($check->changelog !== ''): ?>
    <details open><summary>Was ist neu (Änderungsverlauf)</summary><pre class="mono small" style="white-space:pre-wrap;max-height:24em;overflow:auto"><?= $e(mb_substr($check->changelog, 0, 6000)) ?></pre></details>
<?php endif; ?>
  </div>

  <h2 class="h-sec">3. Bestätigen und aktualisieren</h2>
  <form class="card form" method="post" action="/admin/update/starten">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="upload" value="<?= $e((string) $uploadId) ?>"><input type="hidden" name="pkg" value="<?= $e($pkgHash) ?>">
    <p class="muted">Ein Update tauscht das Programm aus. Deshalb fragt Lichtkammer hier noch einmal nach Ihrem Passwort und dem aktuellen Code aus der App. Währenddessen sind Änderungen im Admin kurz gesperrt, die öffentliche Seite bleibt erreichbar.</p>
    <label class="field"><span>Aktuelles Passwort</span><input name="current_password" type="password" autocomplete="current-password" required></label>
    <label class="field"><span>Aktueller Code aus der App</span><input name="code" class="mono" inputmode="numeric" autocomplete="one-time-code" required></label>
    <div class="actions">
      <button class="btn" type="submit" data-busy="Wird vorbereitet …">Jetzt aktualisieren</button>
      <button class="btn ghost" type="submit" formaction="/admin/update/abbrechen" formnovalidate>Abbrechen</button>
    </div>
  </form>
<?php else: ?>
  <h2 class="h-sec">1. Paket hochladen</h2>
  <form class="card form" method="post" action="/admin/update/hochladen" enctype="multipart/form-data">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label class="field"><span>Datei <span class="mono">lichtkammer-&lt;Version&gt;.zip</span></span><input type="file" name="paket" accept=".zip,application/zip" required></label>
    <p class="small muted">Höchstens <?= $e($mb($maxUpload)) ?> (Grenze dieses Servers). Die Datei bekommen Sie auf der Release-Seite von Lichtkammer (GitHub, „Releases“); bitte nicht entpacken. Beim Prüfen wird noch nichts verändert.</p>
    <button class="btn" type="submit" data-busy="Wird geprüft …">Hochladen und prüfen</button>
  </form>
<?php endif; ?>
<?php endif; ?>

  <details class="card form">
    <summary><strong>Notfall: Nach einem Update ist weder Seite noch Admin erreichbar</strong></summary>
    <p>Meist müssen Sie nichts tun: Läuft der neue Stand nicht an, schaltet Lichtkammer nach 10 Minuten selbst auf den alten Programmcode zurück (die Datenbank bleibt, wie sie ist).</p>
    <p>Hilft das nicht: Per FTP im Webroot den Ordner <span class="mono">app</span> umbenennen und den Ordner aus <span class="mono">&lt;Datenordner&gt;/update/alt-<?= $active !== null ? $e($active['id']) : '&lt;Kennung&gt;' ?>/app</span> an seine Stelle legen, ebenso <span class="mono">index.php</span> und <span class="mono">.htaccess</span> aus <span class="mono">…/alt-…/public</span>. Die Kennung steht in <span class="mono">&lt;Datenordner&gt;/update/state.json</span>. Eine ausführliche Anleitung liegt im Paket (<span class="mono">INSTALL.txt</span>, Abschnitt „Rettung“) und unter <span class="mono">docs/betrieb/Update-Rettung.md</span>.</p>
  </details>
  <script src="<?= $e($asset('/assets/js/update.js')) ?>" defer></script>
</section>

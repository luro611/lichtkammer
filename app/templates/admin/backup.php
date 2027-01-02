<?php /** @var callable $e @var string $csrf @var ?string $error @var array<string,mixed> $sum @var bool $confirmed @var int $left @var int $now @var int $partMb */
use Lichtkammer\Admin\SystemCheck;
$h = static fn (int $b): string => SystemCheck::human($b);
$parts = $sum['parts'];
?>
<section class="hero">
  <p class="eyebrow">Verwaltung</p>
  <h1>Sicherung <em>herunterladen</em></h1>
  <p class="intro">Eine Sicherung besteht aus zwei Teilen: dem <strong>Paket</strong> (Datenbank mit allen Konten, Fotos, Galerien und Seiten, dazu private Dateien und eine Prüfsummenliste) und den <strong>Originalen</strong> der Fotos. Beides zusammen ergibt einen Ordner, aus dem sich Lichtkammer auf einem neuen Server wieder einspielen lässt (Anleitung: <span class="mono">docs/betrieb/Wiederherstellung.md</span>). Die Sicherung gehört auf einen verschlüsselten Datenträger. Der Schlüssel <span class="mono">LK_APP_KEY</span> gehört <strong>nicht</strong> dazu, er liegt getrennt im Passwort-Manager.</p>
<?php include __DIR__ . '/../partials/notices.php'; ?>
<?php if ($sum['lastAt'] === null): ?>
  <div class="notice" role="note">Es wurde noch keine Sicherung heruntergeladen.</div>
<?php else: $days = intdiv($now - (int) $sum['lastAt'], 86400); ?>
  <div class="notice<?= $days > 3 ? ' error' : ' ok' ?>" role="status">Zuletzt heruntergeladen: <?= $e(gmdate('d.m.Y H:i', (int) $sum['lastAt'])) ?> UTC<?= $days > 0 ? ' (vor ' . $days . ' Tag' . ($days === 1 ? '' : 'en') . ')' : '' ?>.</div>
<?php endif; ?>

  <h2 class="h-sec">1. Bestätigen</h2>
<?php if ($confirmed): ?>
  <div class="notice ok" role="status">Bestätigt. Die Downloads sind noch etwa <?= max(1, (int) ceil($left / 60)) ?> Minute(n) freigeschaltet.</div>
<?php else: ?>
  <form class="card form" method="post" action="/admin/sicherung/bestaetigen">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <p class="muted">Eine Sicherung enthält alle Daten. Deshalb fragt Lichtkammer hier noch einmal nach deinem Passwort und dem aktuellen Code aus der App. Danach sind die Downloads 10 Minuten freigeschaltet.</p>
    <label class="field"><span>Aktuelles Passwort</span><input name="current_password" type="password" autocomplete="current-password" required></label>
    <label class="field"><span>Aktueller Code aus der App</span><input name="code" class="mono" inputmode="numeric" autocomplete="one-time-code" required></label>
    <button class="btn" type="submit">Bestätigen</button>
  </form>
<?php endif; ?>

  <h2 class="h-sec">2. Paket</h2>
  <div class="card form">
    <p>Datenbank (<?= $h((int) $sum['dbBytes']) ?>), <?= (int) $sum['files'] ?> private Datei(en) (<?= $h((int) $sum['fileBytes']) ?>), Prüfsummenliste von <?= (int) $sum['originals'] ?> Original(en). Ohne die Originale selbst.</p>
<?php if ($confirmed): ?>
    <form method="post" action="/admin/sicherung/paket"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <button class="btn" type="submit">Paket herunterladen (.tar)</button></form>
<?php else: ?>
    <p class="small muted">Erst bestätigen (Schritt 1).</p>
<?php endif; ?>
    <p class="small muted">Die Datei lässt sich auf Mac, Windows und Linux mit einem Doppelklick entpacken. Es entsteht ein Ordner mit <span class="mono">MANIFEST.json</span>, <span class="mono">lichtkammer.sqlite</span>, <span class="mono">originals.sha256</span> und <span class="mono">files/</span>.</p>
  </div>

  <h2 class="h-sec">3. Originale</h2>
  <div class="card form">
    <p><?= (int) $sum['originals'] ?> Original(e), zusammen <?= $h((int) $sum['originalBytes']) ?>. Die Originale enthalten alle Aufnahmedaten, auch den Aufnahmeort. Sie werden nie öffentlich ausgeliefert, nur hier an Administratoren.</p>
<?php if ((int) $sum['absent'] > 0): ?>
    <div class="notice error" role="alert"><?= (int) $sum['absent'] ?> Foto(s) haben in der Datenbank ein Original, das als Datei fehlt. Diese Fotos sind in der Sicherung nicht enthalten.</div>
<?php endif; ?>
<?php if ((int) $sum['odd'] > 0): ?>
    <div class="notice error" role="alert"><?= (int) $sum['odd'] ?> Foto(s) haben einen ungewöhnlichen Pfad oder eine ungültige Prüfsumme und werden nicht gesichert.</div>
<?php endif; ?>
<?php if ($parts === []): ?>
    <p class="muted">Noch keine Originale vorhanden.</p>
<?php else: ?>
    <p class="small muted">Weil Webserver Downloads zeitlich begrenzen, gibt es die Originale in <?= count($parts) ?> Teil(en) von je etwa <?= (int) $partMb ?> MB. Jeder Teil ist ein eigenes Archiv; alle Teile in denselben Ordner entpacken. Bricht ein Download ab, genügt es, nur diesen Teil noch einmal zu laden.</p>
    <ol class="rows">
<?php foreach ($parts as $i => $pt): ?>
      <li class="row"><span>Teil <?= $i + 1 ?> von <?= count($parts) ?>: <?= (int) $pt['count'] ?> Foto(s), <?= $h((int) $pt['bytes']) ?></span>
<?php if ($confirmed): ?>
        <a class="btn ghost small" href="/admin/sicherung/originale?nach=<?= (int) $pt['after'] ?>">Herunterladen</a>
<?php endif; ?>
      </li>
<?php endforeach; ?>
    </ol>
    <p class="small muted">Einzelne Originale (mit Fortsetzen nach Abbruch) gibt es unter <span class="mono">/admin/sicherung/original/&lt;Foto-Nummer&gt;</span>.</p>
<?php endif; ?>
  </div>

  <h2 class="h-sec" id="schluessel">Abruf für den Homeserver</h2>
  <p>Mit einem Sicherungs-Schlüssel holt ein eigener Rechner die Sicherung ohne Passwort und Code ab. Der Schlüssel darf nur die Sicherung lesen. Wer ihn hat, bekommt aber <strong>alle Daten samt Originalen</strong>.</p>
<?php if (!empty($tokenError)): ?><div class="notice error" role="alert"><?= $e($tokenError) ?></div><?php endif; ?>
<?php if (!empty($newToken)): ?>
  <div class="notice ok" role="status">
    <p><strong>Dieser Schlüssel wird nur jetzt angezeigt.</strong></p>
    <p><input class="mono" id="bk-token" type="text" readonly size="62" value="<?= $e($newToken) ?>" aria-label="Sicherungs-Schlüssel"> <button class="btn ghost small" type="button" data-copy="bk-token">Kopieren</button></p>
    <p class="small">Zum Testen die Zeile <span class="mono">Authorization: Bearer &lt;Schlüssel&gt;</span> in eine Datei mit Rechten 600 legen und aufrufen:</p>
    <p class="mono wrap small">curl --proto '=https' -H @kopf.txt <?= $e($baseUrl) ?>/admin/api/sicherung/ping</p>
  </div>
  <script src="<?= $e($asset('/assets/js/kopieren.js')) ?>" defer></script>
<?php endif; ?>
<?php if ($tokens !== []): ?>
  <div class="tablewrap"><table>
    <thead><tr><th>Name</th><th>Erstellt</th><th>Läuft ab</th><th>Zuletzt benutzt</th><th>Abrufe</th><th>Status</th><th></th></tr></thead>
    <tbody>
<?php foreach ($tokens as $t): ?>
      <tr>
        <td><?= $e((string) $t['name']) ?> <span class="mono small muted"><?= $e((string) $t['token_id']) ?></span></td>
        <td><?= $e(gmdate('d.m.Y', (int) $t['created_at'])) ?> von <?= $e((string) $t['username']) ?></td>
        <td><?= $e(gmdate('d.m.Y', (int) $t['expires_at'])) ?></td>
        <td><?= $t['last_used_at'] === null ? 'noch nie' : $e(gmdate('d.m.Y H:i', (int) $t['last_used_at']) . ' UTC') . ' <span class="mono small muted">' . $e((string) $t['last_ip_prefix']) . '</span>' ?></td>
        <td><?= (int) $t['use_count'] ?><?= (int) $t['orig_count'] > 0 ? ' · ' . (int) $t['orig_count'] . ' Original(e), ' . $h((int) $t['orig_bytes']) : '' ?></td>
        <td><?= $e((string) $t['status']) ?></td>
        <td><div class="row-actions"><?php if ($t['revoked_at'] === null): ?><form method="post" action="/admin/sicherung/schluessel/<?= (int) $t['id'] ?>/widerrufen"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button class="btn ghost small" type="submit">Widerrufen</button></form><?php endif; ?><?php if ($t['revoked_at'] !== null && $t['revoke_reason'] !== ''): ?><form method="post" action="/admin/sicherung/schluessel/<?= (int) $t['id'] ?>/hinweis"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="widerruf" value="1"><button class="btn ghost small" type="submit">Hinweis ausblenden</button></form><?php endif; ?><?php if ($t['hint_many'] || $t['hint_refetch']): ?><form method="post" action="/admin/sicherung/schluessel/<?= (int) $t['id'] ?>/hinweis"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="bis" value="<?= (int) $t['hint_upto'] ?>"><button class="btn ghost small" type="submit">Hinweis ausblenden</button></form><?php endif; ?></div></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table></div>
<?php endif; ?>
  <form class="card form" method="post" action="/admin/sicherung/schluessel">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="once" value="<?= $e($once) ?>">
    <label class="field"><span>Name (z. B. homeserver)</span><input name="name" maxlength="40" required></label>
    <label class="field"><span>Gültig</span><select name="days"><option value="90">90 Tage</option><option value="365" selected>1 Jahr</option><option value="730">2 Jahre</option></select></label>
    <label class="field"><span>Aktuelles Passwort</span><input name="current_password" type="password" autocomplete="current-password" required></label>
    <label class="field"><span>Aktueller Code aus der App</span><input name="code" class="mono" inputmode="numeric" autocomplete="one-time-code" required></label>
    <button class="btn" type="submit">Schlüssel erzeugen</button>
    <p class="small muted">Höchstens 3 gültige Schlüssel. Jeder Code gilt nur einmal.</p>
  </form>

  <h2 class="h-sec">Wieder einspielen</h2>
  <p>Auf einem neuen Server beginnt das Einspielen bei der Ersteinrichtung (Link „Stattdessen eine Sicherung einspielen“). Die Originale holt <a href="/admin/wiederherstellung">diese Seite</a> danach zurück. Prüfe die Sicherung einmal auf einem Testserver, bevor du dich darauf verlässt.</p>
</section>

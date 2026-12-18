<?php
declare(strict_types=1);

// Update im Admin, Block 3 (Entwurf 15, 10.2, 10.3, 10.6, 10.10: U4 Oberfläche, U5 Merker und Bau nach dem Update).
// Echte Anfragen an die App; der Updater arbeitet auf einem nachgebauten Webspace (UpdateService::$test), das laufende Programm
// wird nie getauscht. Die Hilfen upd_package(), tw_packages(), tw_env() kommen aus tests/update.php und tests/updatetausch.php.

use Lichtkammer\Auth\ClientIp;
use Lichtkammer\Auth\RateLimiter;
use Lichtkammer\Auth\Schema;
use Lichtkammer\Request;
use Lichtkammer\Response;
use Lichtkammer\Update\UpdateService;
use Lichtkammer\Update\Updater;

if (!function_exists('tw_packages')) {
    return;
}
global $releaseKeys, $rootKeys;

$uo = lk_new_tmp($tmp, 'uiober');
$uoN = count(Schema::migrations());

/** Datei „hochladen“: setzt $_FILES-Ersatz im Browser, schickt die Anfrage, räumt auf. */
function uo_upload(TestBrowser $b, string $csrf, ?string $path, array $over = []): Response
{
    $b->files = $path === null ? ['paket' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]]
        : ['paket' => $over + ['name' => 'x.zip', 'type' => 'application/zip', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($path)]];
    $r = $b->post('/admin/update/hochladen', ['_csrf' => $csrf]);
    $b->files = [];
    return $r;
}

/** Neuer Browser mit frischem Anmeldecode. */
function uo_csrf(TestBrowser $b, string $path = '/admin/update'): string
{
    return TestBrowser::csrf($b->get($path));
}

mkdir($uo . '/pk', 0755);
$uoPk = tw_packages($uo . '/pk', ['manifest' => ['schema_version' => $uoN]]);
$E = tw_env($uo . '/env', $uoPk['old']);
@unlink($E['data'] . '/lichtkammer.sqlite'); // die Datenbank gehört der App, nicht dem Nachbau
$A = lk_make($uo . '/app', ['LK_DATA_DIR' => $E['data'], 'LK_ORIGINALS_DIR' => $uo . '/orig']);
UpdateService::$test = ['appDir' => $E['app'], 'publicDir' => $E['web'], 'releaseKeys' => $releaseKeys, 'rootKeys' => $rootKeys, 'version' => '1.0.0', 'health' => static fn (): bool => true];
$sa = lk_setup($A);
$svc = $A['app']->services();
$db = $svc->db;
$b = $sa['b'];
$uoSvc = new UpdateService($A['config'], $db, $A['clock']);
$audit = static fn (string $ev): array => array_column($db->all('SELECT detail FROM audit_log WHERE event = ? ORDER BY id', [$ev]), 'detail');
$fresh = static function () use ($A, $sa): string { // nächster, noch nicht benutzter Code
    $A['clock']->advance(31);
    return lk_totp($sa['secret'], $A['clock']);
};
$uploads = static fn (): array => glob($E['data'] . '/update/upload-*.zip') ?: [];

// ---------------------------------------------------------------- Request::uploadedFile
$rq = new Request(['REQUEST_METHOD' => 'POST'], $A['config'], [], [], null, ['paket' => ['tmp_name' => __FILE__, 'size' => 10, 'error' => 0, 'name' => 'a.zip']]);
check('Datei: eine Datei, die PHP nicht selbst angenommen hat, zählt nicht', $rq->uploadedFile('paket') === null);
$rq = new Request(['REQUEST_METHOD' => 'POST'], $A['config'], [], [], null, ['paket' => ['tmp_name' => [__FILE__], 'size' => [10], 'error' => [0], 'name' => ['a.zip']]], true);
check('Datei: Listenfelder (paket[]) gelten nicht', $rq->uploadedFile('paket') === null);
$rq = new Request(['REQUEST_METHOD' => 'POST'], $A['config'], [], [], null, ['paket' => ['tmp_name' => __FILE__, 'size' => 10, 'error' => 0, 'name' => 'a.zip']], true);
check('Datei: vertraute Datei wird gemeldet, ohne Namen des Absenders', $rq->uploadedFile('paket') === ['tmp' => __FILE__, 'size' => 10, 'error' => 0] && $rq->uploadedFile('anderes') === null);

// ---------------------------------------------------------------- Rechte
$uoPaths = ['/admin/update'];
$uoPosts = ['/admin/update/hochladen', '/admin/update/starten', '/admin/update/schritt', '/admin/update/bauen', '/admin/update/abbrechen', '/admin/update/zurueck'];
$anon = new TestBrowser($A['app'], $A['config']);
check('Update: Seite ohne Anmeldung → Umleitung zur Anmeldung', $anon->get('/admin/update')->status === 303 && str_contains($anon->last->headers['Location'] ?? '', '/admin/login'));
foreach ($uoPosts as $path) {
    check("Update: $path ohne Anmeldung abgewiesen", $anon->post($path, [])->status === 303 && $uploads() === []);
}
$db->run("INSERT INTO users(username, display_name, role, password_hash, totp_secret_enc, totp_confirmed_at, created_at, webauthn_handle) SELECT 'redaktion', '', 'editor', password_hash, totp_secret_enc, totp_confirmed_at, created_at, 'ed' || substr(webauthn_handle, 3) FROM users WHERE id = 1");
$edSess = $svc->sessions->create((int) $db->value("SELECT id FROM users WHERE username = 'redaktion'"), 'full', ClientIp::forms('203.0.113.9')['prefix'], 'TestBrowser/1');
$ed = new TestBrowser($A['app'], $A['config'], '203.0.113.9');
$ed->jar[$svc->cookies->name('lk_sid')] = $edSess['id'];
$edCsrf = TestBrowser::csrf($ed->get('/admin'));
check('Update: Seite für Redaktion → 403', $ed->get('/admin/update')->status === 403);
foreach ($uoPosts as $path) {
    $r = uo_upload($ed, $edCsrf, $uoPk['new']);
    check("Update: $path für Redaktion → 403, nichts abgelegt", $ed->post($path, ['_csrf' => $edCsrf, 'upload' => 'abcdef0123456789'])->status === 403 && $r->status === 403 && $uploads() === []);
}
check('Update: Menüpunkt „Update“ nur für Administratoren', str_contains($b->get('/admin')->body, 'href="/admin/update"') && !str_contains($ed->get('/admin')->body, 'href="/admin/update"'));

// ---------------------------------------------------------------- Seite, CSRF, kaputte Pakete
$page = $b->get('/admin/update');
check('Update: Seite für Administratoren zeigt Version, Upload-Feld und Rettungstext', $page->status === 200 && str_contains($page->body, 'Version 1.0.0') && str_contains($page->body, 'name="paket"') && str_contains($page->body, 'enctype="multipart/form-data"') && str_contains($page->body, 'Notfall') && str_contains($page->body, 'alt-'));
$csrf = TestBrowser::csrf($page);
$b->files = ['paket' => ['name' => 'x.zip', 'tmp_name' => $uoPk['new'], 'error' => 0, 'size' => 1000]];
check('Update: Hochladen ohne CSRF-Token → 403, nichts abgelegt', $b->post('/admin/update/hochladen', [])->status === 403 && $uploads() === []);
$b->files = [];
check('Update: Hochladen ohne Datei → Hinweis', str_contains(uo_upload($b, $csrf, null)->body, 'Datei lichtkammer-'));
file_put_contents($uo . '/kaputt.zip', random_bytes(3000));
$r = uo_upload($b, $csrf, $uo . '/kaputt.zip');
check('Update: kaputte Datei → 400, deutscher Grund, nichts liegen geblieben', $r->status === 400 && str_contains($r->body, 'keine gültige Zip-Datei') && $uploads() === []);
check('Update: Ablehnung steht im Protokoll (nur Kurzcode)', $audit('update_rejected') === ['reason=zip_unlesbar']);
$r = uo_upload($b, $csrf, upd_package($uo, ['sig' => 'bad']));
check('Update: falsche Signatur → 400 mit Hinweis auf die Release-Seite', $r->status === 400 && str_contains($r->body, 'Die Signatur stimmt nicht') && $uploads() === [] && ($audit('update_rejected')[1] ?? '') === 'reason=signatur_ungueltig');
$r = uo_upload($b, $csrf, upd_package($uo, ['version' => '0.9.0']));
check('Update: nicht neuere Version → 400', $r->status === 400 && str_contains($r->body, 'nicht neuer'));
$r = uo_upload($b, $csrf, $uoPk['new'], ['error' => UPLOAD_ERR_INI_SIZE, 'tmp_name' => '']);
check('Update: zu große Datei (Servergrenze) → 400 mit Größenangabe', $r->status === 400 && str_contains($r->body, 'zu groß'));
$r = uo_upload($b, $csrf, $uoPk['new'], ['size' => 999999999]);
check('Update: zu große Datei (gemeldete Größe) → 400, nichts abgelegt', $r->status === 400 && $uploads() === []);
$rq = new Request(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/update/hochladen', 'HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.7'], $A['config'], ['_csrf' => $csrf], $b->jar, null, ['paket' => ['tmp_name' => $uoPk['new'], 'size' => 100, 'error' => 0, 'name' => 'x.zip']]);
check('Update: Datei, die PHP nicht selbst angenommen hat (is_uploaded_file), wird nicht angenommen', $A['app']->handle($rq)->status === 400 && $uploads() === []);

// ---------------------------------------------------------------- Gültiges Paket: Prüfung anzeigen
$r = uo_upload($b, $csrf, $uoPk['new']);
check('Update: gültiges Paket → Weiterleitung zur Prüfung, Datei im Arbeitsordner (600)', $r->status === 303 && count($uploads()) === 1 && (fileperms($uploads()[0]) & 0777) === 0600);
preg_match('~pruefen=([0-9a-f]{16})~', (string) ($r->headers['Location'] ?? ''), $m);
$upId = $m[1] ?? '';
$chk = $b->get('/admin/update?pruefen=' . $upId);
check('Prüfung: zeigt Version, Dateizahl, Bestätigung mit Passwort und Code', $chk->status === 200 && str_contains($chk->body, 'Neue Version 1.1.0') && str_contains($chk->body, 'Die Signatur stimmt') && str_contains($chk->body, 'name="current_password"') && str_contains($chk->body, 'name="code"') && str_contains($chk->body, 'Jetzt aktualisieren'));
check('Prüfung: Änderungsverlauf wird nur als Text ausgegeben (kein Skript)', str_contains($chk->body, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($chk->body, '<script>alert(1)'));
check('Prüfung: nennt, dass Daten und .env unberührt bleiben', str_contains($chk->body, 'app/.env') && str_contains($chk->body, 'unberührt'));
check('Prüfung: ohne Warnhinweise, wenn die installierte Version eine Inhaltsliste hat', !str_contains($chk->body, 'erste Update über die Oberfläche'));
rename($E['app'] . '/MANIFEST.json', $E['app'] . '/MANIFEST.json.weg');
check('Prüfung: erstes Update ohne Altmanifest wird erklärt', str_contains($b->get('/admin/update?pruefen=' . $upId)->body, 'erste Update über die Oberfläche'));
rename($E['app'] . '/MANIFEST.json.weg', $E['app'] . '/MANIFEST.json');
check('Prüfung: unbekannte oder fremde Kennung → Hinweis, kein Absturz', str_contains($b->get('/admin/update?pruefen=0000000000000000')->body, 'gibt es nicht mehr') && str_contains($b->get('/admin/update?pruefen=../../etc')->body, 'Version 1.0.0'));
check('Prüfung: Fremde Datei im Arbeitsordner wird nicht als Paket gelesen (Kennung muss 16 Hex sein)', $uoSvc->uploadPath('../kaputt') === null && $uoSvc->uploadPath($upId) !== null);

// ---------------------------------------------------------------- Bestätigung: falsch, Ratenbegrenzung, Dateiwechsel
$hash = UpdateService::shortHash((string) $uoSvc->uploadPath($upId));
$r = $b->post('/admin/update/starten', ['_csrf' => $csrf, 'upload' => $upId, 'pkg' => $hash, 'current_password' => 'falsch-falsch-falsch', 'code' => $fresh()]);
check('Start: falsches Passwort → 400, nichts entpackt, Prüfung bleibt sichtbar', $r->status === 400 && str_contains($r->body, 'Passwort stimmt nicht') && glob($E['data'] . '/update/neu-*') === [] && $uoSvc->updater()->state() === null && str_contains($r->body, 'Jetzt aktualisieren'));
$r = $b->post('/admin/update/starten', ['_csrf' => $csrf, 'upload' => $upId, 'pkg' => $hash, 'current_password' => TEST_PASSWORD, 'code' => '000000']);
check('Start: falscher Code → 400, nichts entpackt', $r->status === 400 && str_contains($r->body, 'Code stimmt nicht') && glob($E['data'] . '/update/neu-*') === []);
$r = $b->post('/admin/update/starten', ['_csrf' => $csrf, 'upload' => $upId, 'pkg' => $hash, 'current_password' => TEST_PASSWORD, 'code' => '']);
check('Start: ohne Code → abgelehnt', $r->status === 400 && $uoSvc->updater()->state() === null);
check('Start: ohne CSRF-Token → 403', $b->post('/admin/update/starten', ['upload' => $upId, 'pkg' => $hash, 'current_password' => TEST_PASSWORD, 'code' => $fresh()])->status === 403);
$r = $b->post('/admin/update/starten', ['_csrf' => $csrf, 'upload' => $upId, 'pkg' => 'ffffffffffff', 'current_password' => TEST_PASSWORD, 'code' => $fresh()]);
check('Start: Datei seit der Prüfung ersetzt → 409, Datei gelöscht', $r->status === 409 && str_contains($r->body, 'geändert') && $uploads() === []);
$r = uo_upload($b, $csrf, $uoPk['new']);
preg_match('~pruefen=([0-9a-f]{16})~', (string) ($r->headers['Location'] ?? ''), $m);
$upId = $m[1];
$hash = UpdateService::shortHash((string) $uoSvc->uploadPath($upId));
// Ratenbegrenzung: nach LOCK_AT Fehlversuchen sperrt auch das richtige Passwort
$locked = false;
for ($i = 0; $i < RateLimiter::LOCK_AT + 2; $i++) {
    $r = $b->post('/admin/update/starten', ['_csrf' => $csrf, 'upload' => $upId, 'pkg' => $hash, 'current_password' => 'falsch-falsch-falsch', 'code' => '000000']);
    if (str_contains($r->body, 'später noch einmal')) {
        $locked = true;
        break;
    }
}
check('Ratenbegrenzung: zu viele Fehlversuche sperren die Bestätigung', $locked);
$r = $b->post('/admin/update/starten', ['_csrf' => $csrf, 'upload' => $upId, 'pkg' => $hash, 'current_password' => TEST_PASSWORD, 'code' => $fresh()]);
check('Ratenbegrenzung: auch das richtige Passwort wird dann abgelehnt, nichts entpackt', $r->status === 400 && $uoSvc->updater()->state() === null && glob($E['data'] . '/update/neu-*') === []);
$A['clock']->advance(RateLimiter::WINDOW + 60);
$csrf = uo_csrf($b);

// ---------------------------------------------------------------- Merker für das Hinweisband vorbereiten: eine Fassung veröffentlichen
$pub0 = $svc->builder->publish(1);
check('Bau: erster Bau setzt built_version auf die laufende Version', $pub0['ok'] && $uoSvc->builtVersion() === '1.0.0' && !$uoSvc->needsRebuild(true));
$db->run("INSERT INTO meta(k, v) VALUES('site_dirty', '0') ON CONFLICT(k) DO UPDATE SET v = '0'");
check('Hinweisband: nach dem Bau keines', !str_contains($b->get('/admin')->body, 'Nach dem Update neu veröffentlichen'));

// ---------------------------------------------------------------- Der ganze Ablauf
$r = $b->post('/admin/update/starten', ['_csrf' => $csrf, 'upload' => $upId, 'pkg' => $hash, 'current_password' => TEST_PASSWORD, 'code' => $fresh()]);
$st = $uoSvc->updater()->state();
check('Start: richtige Bestätigung → Phase entpackt, Weiterleitung, Upload entfernt', $r->status === 303 && $st !== null && $st['phase'] === 'entpackt' && $uploads() === [] && is_dir($E['data'] . '/update/neu-' . $st['id']));
$id = $st['id'];
check('Start: Protokoll update_started mit alter und neuer Version und Kurzprüfsumme', preg_match('/^from=1\.0\.0,to=1\.1\.0,pkg=[0-9a-f]{12}$/', $audit('update_started')[0] ?? '') === 1);
$pg = $b->get('/admin/update');
check('Ablauf: Seite zeigt die Schritte, den Knopf „Sicherung anlegen“ und lädt update.js', str_contains($pg->body, 'Update läuft') && str_contains($pg->body, 'Sicherung anlegen') && str_contains($pg->body, 'name="id" value="' . $id . '"') && str_contains($pg->body, 'update.js') && str_contains($pg->body, 'data-auto="1"') && str_contains($pg->body, 'Von Version <strong>1.0.0</strong> auf <strong>1.1.0</strong>'));
check('Ablauf: Rettungstext nennt die Kennung des laufenden Vorgangs', str_contains($pg->body, 'alt-' . $id));
$r = uo_upload($b, $csrf, $uoPk['new']);
check('Ablauf: während des Vorgangs kein zweiter Upload (409)', $r->status === 409 && $uploads() === []);
$csrf = uo_csrf($b);
check('Schritt: veraltete Seite (falsche Kennung) tut nichts', $b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => 'aaaaaaaaaaaaaaaa'])->status === 303 && $uoSvc->updater()->state()['phase'] === 'entpackt');
check('Schritt: ohne CSRF-Token → 403', $b->post('/admin/update/schritt', ['id' => $id])->status === 403);
$r = $b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => $id]);
check('Schritt 1: Sicherung → Phase gesichert, Datenbankkopie liegt da', $r->status === 303 && $uoSvc->updater()->state()['phase'] === 'gesichert' && is_file($E['data'] . '/update/db-vor-' . $id . '.sqlite') && (fileperms($E['data'] . '/update/db-vor-' . $id . '.sqlite') & 0777) === 0600);
check('Schritt 1: Wartungsmodus ist an, Veröffentlichen-Seite bleibt lesbar, Update-Seite bedienbar', $b->post('/admin/veroeffentlichen', ['_csrf' => $csrf])->status === 503 && $b->get('/admin/update')->status === 200);
$r = $b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => $id]);
check('Schritt 2: Tausch → Phase getauscht, nur Weiterleitung', $r->status === 303 && ($r->headers['Location'] ?? '') === '/admin/update' && $uoSvc->updater()->state()['phase'] === 'getauscht');
check('Schritt 2: neuer Programmcode liegt in app/, .env unverändert, Eigenes übernommen', str_contains((string) file_get_contents($E['app'] . '/src/Config.php'), "'1.1.0'") && trim((string) file_get_contents($E['app'] . '/.env')) === 'LK_APP_KEY=geheim-123' && is_file($E['app'] . '/eigen/notiz.txt'));
$r = $b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => $id]);
check('Schritt 3: läuft noch der alte Code (Zwischenspeicher) → 409 mit Warteanweisung, Phase bleibt', $r->status === 409 && str_contains($r->body, 'Der neue Stand läuft noch nicht') && $uoSvc->updater()->state()['phase'] === 'getauscht');
UpdateService::$test['version'] = '1.1.0'; // ab hier „läuft der neue Code“
$r = $b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => $id]);
check('Schritt 3: neuer Code läuft → Phase migriert', $r->status === 303 && $uoSvc->updater()->state()['phase'] === 'migriert');
check('Ablauf: Rückschaltung steht bereit, bis bestätigt ist (pending.json)', is_file($E['data'] . '/update/pending.json'));
$r = $b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => $id]);
check('Schritt 4: bestätigt, Weiterleitung mit „fertig“', $r->status === 303 && str_contains($r->headers['Location'] ?? '', 'fertig=1') && $uoSvc->updater()->state()['phase'] === 'bestaetigt');
check('Schritt 4: Frist, Wartungsmodus und Hinweisdatei sind weg', !is_file($E['data'] . '/update/pending.json') && !is_file($E['data'] . '/update/maintenance.json') && !is_file($E['web'] . '/.lk-update'));
check('Protokoll: update_installed mit Versionen', preg_match('/^from=1\.0\.0,to=1\.1\.0,pkg=[0-9a-f]{12}$/', $audit('update_installed')[0] ?? '') === 1);
check('Version: höchste gesehene Version in Datenbank und update/version.json', $uoSvc->seen()[0] === '1.1.0' && (string) $db->value("SELECT v FROM meta WHERE k = 'max_version_seen'") === '1.1.0' && (json_decode((string) file_get_contents($E['data'] . '/update/version.json'), true)['max'] ?? '') === '1.1.0' && (fileperms($E['data'] . '/update/version.json') & 0777) === 0600);
check('Version: eine zurückgespielte Datenbank senkt den Schutz nicht (Datei gilt)', (function () use ($db, $uoSvc): bool {
    $db->run("UPDATE meta SET v = '1.0.0' WHERE k = 'max_version_seen'");
    $ok = $uoSvc->seen()[0] === '1.1.0';
    $uoSvc->record('1.0.0', '0.0.0');
    return $ok && $uoSvc->seen()[0] === '1.1.0';
})());
check('Version: Herabstufung wird abgelehnt', str_contains(uo_upload($b, $csrf, upd_package($uo, ['version' => '1.0.5']))->body, 'nicht neuer'));

// ---------------------------------------------------------------- U5: Hinweisband und Bau nach dem Update
$pg = $b->get('/admin/update?fertig=1');
check('Fertig: Seite meldet das eingespielte Update und bietet das Veröffentlichen an', str_contains($pg->body, 'Das Update ist eingespielt') && str_contains($pg->body, 'Seite neu veröffentlichen') && str_contains($pg->body, 'action="/admin/update/bauen"') && str_contains($pg->body, 'data-auto="1"'));
check('Hinweisband: „Nach dem Update neu veröffentlichen“ im Admin (auch für die Redaktion)', str_contains($b->get('/admin')->body, 'Nach dem Update neu veröffentlichen') && str_contains($ed->get('/admin')->body, 'Nach dem Update neu veröffentlichen'));
// V1: gespeicherte, nicht veröffentlichte Änderungen → nicht automatisch
$db->run("INSERT INTO meta(k, v) VALUES('site_dirty', '1') ON CONFLICT(k) DO UPDATE SET v = '1'");
$db->run("INSERT INTO meta(k, v) VALUES('site_dirty_n', '3') ON CONFLICT(k) DO UPDATE SET v = '3'");
$relBefore = count($svc->builder->releases());
$csrf = uo_csrf($b);
$r = $b->post('/admin/update/bauen', ['_csrf' => $csrf]);
check('V1: warten gespeicherte Änderungen, wird nicht automatisch veröffentlicht', $r->status === 409 && str_contains($r->body, 'nicht automatisch veröffentlicht') && count($svc->builder->releases()) === $relBefore && $uoSvc->builtVersion() === '1.0.0');
$bandDirty = $b->get('/admin')->body;
check('V1: Hinweisband nennt die Zahl der wartenden Änderungen', str_contains($bandDirty, '3 gespeicherte Änderung(en) warten noch') && str_contains($bandDirty, 'nicht automatisch veröffentlicht'));
check('V1: Seite zeigt statt des automatischen Knopfs den Hinweis mit Link', !str_contains($b->get('/admin/update')->body, 'action="/admin/update/bauen"') && str_contains($b->get('/admin/update')->body, 'Es wurde nicht automatisch veröffentlicht'));
$db->run("UPDATE meta SET v = '0' WHERE k = 'site_dirty'");
// Bau scheitert: Sperre des Builders belegt
$lock = fopen($E['data'] . '/site/.lock', 'c');
flock($lock, LOCK_EX | LOCK_NB);
$r = $b->post('/admin/update/bauen', ['_csrf' => $csrf]);
flock($lock, LOCK_UN);
fclose($lock);
check('Bau scheitert (Sperre) → Meldung mit Grund, „Erneut versuchen“, alte Seite bleibt, Band bleibt', $r->status === 500 && str_contains($r->body, 'nicht neu veröffentlicht werden') && str_contains($r->body, 'Erneut versuchen') && count($svc->builder->releases()) === $relBefore && str_contains($b->get('/admin')->body, 'Nach dem Update neu veröffentlichen'));
$r = $b->post('/admin/update/bauen', ['_csrf' => $csrf]);
check('Bau: erneuter Versuch → neue Fassung, built_version = 1.1.0, Band weg', $r->status === 303 && str_contains($r->headers['Location'] ?? '', 'gebaut=1') && count($svc->builder->releases()) === $relBefore + 1 && $uoSvc->builtVersion() === '1.1.0' && !str_contains($b->get('/admin')->body, 'Nach dem Update neu veröffentlichen'));
check('Bau: Protokoll site_published', count($audit('site_published')) >= 1 && str_contains($b->get('/admin/update?gebaut=1')->body, 'neu veröffentlicht'));
check('Bau: nochmal ohne Bedarf → nur Weiterleitung, keine weitere Fassung', $b->post('/admin/update/bauen', ['_csrf' => $csrf])->status === 303 && count($svc->builder->releases()) === $relBefore + 1);
check('Systemprüfung: nennt den Update-Zustand', str_contains($b->get('/admin/system')->body, 'Update im Admin') && str_contains($b->get('/admin/system')->body, 'Version 1.1.0'));

// ---------------------------------------------------------------- Rückweg: nur Code, Datenbank unverändert
$n = static function (string $v, array $o = []) use ($uo, $uoN): string {
    $dir = $uo . '/pk' . str_replace('.', '', $v) . bin2hex(random_bytes(2));
    mkdir($dir, 0755);
    return tw_packages($dir, $o + ['version' => $v, 'manifest' => ['schema_version' => $uoN + 5]])['new'];
};
$begin = static function (string $zip) use ($b, &$csrf, $fresh, $uo, $E, $uoSvc): string { // bis „gesichert“
    $csrf = uo_csrf($b);
    $r = uo_upload($b, $csrf, $zip);
    preg_match('~pruefen=([0-9a-f]{16})~', (string) ($r->headers['Location'] ?? ''), $m);
    $up = $m[1] ?? '';
    $h = UpdateService::shortHash((string) $uoSvc->uploadPath($up));
    $b->post('/admin/update/starten', ['_csrf' => $csrf, 'upload' => $up, 'pkg' => $h, 'current_password' => TEST_PASSWORD, 'code' => $fresh()]);
    $id = (string) $uoSvc->updater()->state()['id'];
    $b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => $id]);
    return $id;
};
$id2 = $begin($n('1.2.0'));
check('Rückweg: Vorbereitung (zweites Update bis „gesichert“)', $uoSvc->updater()->state()['phase'] === 'gesichert');
$b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => $id2]); // Tausch
check('Rückweg: Tausch erfolgt, Code ist 1.2.0', str_contains((string) file_get_contents($E['app'] . '/src/Config.php'), "'1.2.0'"));
$pg = $b->get('/admin/update');
check('Rückweg: Seite zeigt „Zurück zur alten Version“, ohne Datenbank-Angebot (Schema unverändert)', str_contains($pg->body, 'Zurück zur alten Version') && !str_contains($pg->body, 'Eingaben seit dem Update'));
$r = $b->post('/admin/update/zurueck', ['_csrf' => $csrf, 'id' => $id2, 'modus' => 'code']);
check('Rückweg: Code zurück → eigene Seite ohne Vorlagen, Zustand zurückgestellt', $r->status === 200 && str_contains($r->body, 'Zurückgestellt') && !str_contains($r->body, 'class="shell"') && $uoSvc->updater()->state()['phase'] === 'zurueckgestellt');
check('Rückweg: alter Code (1.1.0) liegt wieder in app/, .env da', str_contains((string) file_get_contents($E['app'] . '/src/Config.php'), "'1.1.0'") && is_file($E['app'] . '/.env'));
check('Rückweg: Protokoll update_rolled_back, kein update_db_restored', $audit('update_rolled_back') === ['mode=code'] && $audit('update_db_restored') === []);
check('Rückweg: nach dem Zurückstellen kein Bedarf mehr (Vorgang beendet)', $b->post('/admin/update/zurueck', ['_csrf' => $csrf, 'id' => $id2, 'modus' => 'code'])->status === 303);

// Datenbank wurde verändert, alter Code verträgt sie (rückwärtsverträglich): nur anbieten
$id3 = $begin($n('1.3.0'));
$b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => $id3]); // Tausch
UpdateService::$test['version'] = '1.3.0';
$db->run("UPDATE meta SET v = ? WHERE k = 'schema_version'", [(string) ($uoN + 1)]); // „migriert“
$pg = $b->get('/admin/update');
check('Rückweg (Datenbank neuer): deutliche Warnung, beide Wege, Code zurück ist vorgewählt', str_contains($pg->body, 'Die Datenbank wurde durch dieses Update verändert') && str_contains($pg->body, 'gehen alle Eingaben seit dem Update verloren') && str_contains($pg->body, 'value="code" checked') && str_contains($pg->body, 'value="beides"'));
check('Rückweg (Datenbank neuer): Datenbank zurück ohne Bestätigungshaken → abgelehnt', $b->post('/admin/update/zurueck', ['_csrf' => $csrf, 'id' => $id3, 'modus' => 'beides', 'current_password' => TEST_PASSWORD, 'code' => $fresh()])->status === 400 && $uoSvc->updater()->state()['phase'] === 'getauscht');
check('Rückweg (Datenbank neuer): Datenbank zurück mit falschem Passwort → abgelehnt, nichts verändert', $b->post('/admin/update/zurueck', ['_csrf' => $csrf, 'id' => $id3, 'modus' => 'beides', 'ack' => '1', 'current_password' => 'falsch-falsch-falsch', 'code' => $fresh()])->status === 400 && $uoSvc->updater()->state()['phase'] === 'getauscht' && glob($E['data'] . '/lichtkammer.sqlite.vor-*') === []);
$r = $b->post('/admin/update/zurueck', ['_csrf' => $csrf, 'id' => $id3, 'modus' => 'code']);
check('Rückweg (Datenbank neuer): nur Code → Datenbank bleibt, Sicherung wird nur erwähnt, nie eingespielt', $r->status === 200 && str_contains($r->body, 'neuer als der Programmcode') && str_contains($r->body, 'db-vor-' . $id3) && glob($E['data'] . '/lichtkammer.sqlite.vor-*') === [] && (string) $db->value("SELECT v FROM meta WHERE k = 'schema_version'") === (string) ($uoN + 1));
$db->run("UPDATE meta SET v = ? WHERE k = 'schema_version'", [(string) $uoN]);
UpdateService::$test['version'] = '1.1.0';

// Datenbank nicht rückwärtsverträglich: Rückweg nur mit Datenbank
$id4 = $begin($n('1.4.0', ['manifest' => ['schema_version' => $uoN + 5, 'backward_compatible_db' => false]]));
$b->post('/admin/update/schritt', ['_csrf' => $csrf, 'id' => $id4]);
UpdateService::$test['version'] = '1.4.0';
$db->run("INSERT INTO meta(k, v) VALUES('neuer_wert', 'nach dem Update') ON CONFLICT(k) DO UPDATE SET v = excluded.v");
$db->run("UPDATE meta SET v = ? WHERE k = 'schema_version'", [(string) ($uoN + 1)]);
$pg = $b->get('/admin/update');
check('Rückweg (nicht rückwärtsverträglich): Seite erklärt, dass es nur mit Datenbank geht, „Code allein“ fehlt', str_contains($pg->body, 'läuft mit der neueren Datenbank nicht') && !str_contains($pg->body, 'value="code"') && str_contains($pg->body, 'value="beides" checked'));
$r = $b->post('/admin/update/zurueck', ['_csrf' => $csrf, 'id' => $id4, 'modus' => 'code']);
check('Rückweg (nicht rückwärtsverträglich): nur Code wird vom Server abgelehnt', $r->status === 409 && str_contains($r->body, 'nur zusammen mit der Datenbank-Sicherung') && $uoSvc->updater()->state()['phase'] === 'getauscht');
// Prüfung 53: Ist die Sicherung unbrauchbar, wird vorher abgelehnt und der Code NICHT zurückgestellt (sonst läuft alter Code auf der neueren Datenbank)
$bkFile = (string) $uoSvc->updater()->dbBackup($id4);
$bkGood = (string) file_get_contents($bkFile);
file_put_contents($bkFile, 'kein sqlite');
$codeBefore = (string) file_get_contents($E['app'] . '/src/Config.php');
$r = $b->post('/admin/update/zurueck', ['_csrf' => $csrf, 'id' => $id4, 'modus' => 'beides', 'ack' => '1', 'current_password' => TEST_PASSWORD, 'code' => $fresh()]);
check('Rückweg mit Datenbank: kaputte Sicherung → abgelehnt, Code bleibt neu, Vorgang läuft weiter', $r->status === 409 && str_contains($r->body, 'Es wurde nichts zurückgestellt') && $uoSvc->updater()->state()['phase'] === 'getauscht'
    && (string) file_get_contents($E['app'] . '/src/Config.php') === $codeBefore && glob($E['data'] . '/lichtkammer.sqlite.vor-*') === []);
file_put_contents($bkFile, $bkGood);
$liveHash = hash_file('sha256', $E['data'] . '/lichtkammer.sqlite');
$r = $b->post('/admin/update/zurueck', ['_csrf' => $csrf, 'id' => $id4, 'modus' => 'beides', 'ack' => '1', 'current_password' => TEST_PASSWORD, 'code' => $fresh()]);
check('Rückweg mit Datenbank: bestätigt → eigene Seite mit Hinweis auf verlorene Eingaben', $r->status === 200 && str_contains($r->body, 'Eingaben seit dem Update sind weg') && !str_contains($r->body, 'class="shell"') && $uoSvc->updater()->state()['phase'] === 'zurueckgestellt');
$replaced = glob($E['data'] . '/lichtkammer.sqlite.vor-ruecksicherung-*');
check('Rückweg mit Datenbank: ersetzte Datenbank bleibt liegen, Rechte 600', count($replaced) === 1 && hash_file('sha256', $replaced[0]) !== hash_file('sha256', $E['data'] . '/lichtkammer.sqlite') && (fileperms($replaced[0]) & 0777) === 0600 && (fileperms($E['data'] . '/lichtkammer.sqlite') & 0777) === 0600);
$restored = new PDO('sqlite:' . $E['data'] . '/lichtkammer.sqlite');
$ctr = new PDO('sqlite:' . $replaced[0]);
check('Rückweg mit Datenbank: Stand von vor dem Update (Schema, Eingabe seit dem Update fehlt)', (string) $restored->query("SELECT v FROM meta WHERE k = 'schema_version'")->fetchColumn() === (string) $uoN && (int) $restored->query("SELECT COUNT(*) FROM meta WHERE k = 'neuer_wert'")->fetchColumn() === 0 && (string) $ctr->query("SELECT v FROM meta WHERE k = 'neuer_wert'")->fetchColumn() === 'nach dem Update' && $restored->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
check('Rückweg mit Datenbank: alle Sitzungen verworfen', (int) $restored->query('SELECT COUNT(*) FROM sessions')->fetchColumn() === 0);
check('Rückweg mit Datenbank: update/log.jsonl nennt update_db_restored', str_contains((string) file_get_contents($E['data'] . '/update/log.jsonl'), 'update_db_restored'));
check('Rückweg mit Datenbank: Protokoll der ersetzten Datenbank enthält die Ereignisse', (int) $ctr->query("SELECT COUNT(*) FROM audit_log WHERE event = 'update_db_restored'")->fetchColumn() === 1 && (int) $ctr->query("SELECT COUNT(*) FROM audit_log WHERE event = 'update_rolled_back'")->fetchColumn() >= 1);
$restored = null;
$ctr = null;
UpdateService::$test['version'] = '1.1.0';

// ---------------------------------------------------------------- Wo Update nicht erlaubt ist (R2)
$U0 = UpdateService::$test;
foreach ([['LK_UPDATE', '0', 'abgeschaltet'], ['LK_RUNTIME', 'docker', 'Docker']] as [$k, $v, $word]) {
    $X = lk_make($uo . '/x' . $k, [$k => $v, 'LK_DATA_DIR' => $uo . '/xdata' . $k, 'LK_ORIGINALS_DIR' => $uo . '/xorig' . $k]);
    $sx = lk_setup($X);
    $pg = $sx['b']->get('/admin/update');
    $r = uo_upload($sx['b'], TestBrowser::csrf($pg), $uoPk['new']);
    check("Update nicht erlaubt ($k=$v): Seite sagt es, Hochladen → 409", $pg->status === 200 && str_contains($pg->body, $word) && !str_contains($pg->body, 'name="paket"') && $r->status === 409);
}
UpdateService::$test = null; // echte Verzeichnisse dieses Testlaufs: app/ liegt nicht im Webroot
$sx = lk_setup(lk_make($uo . '/y', ['LK_DATA_DIR' => $uo . '/ydata', 'LK_ORIGINALS_DIR' => $uo . '/yorig']));
$pg = $sx['b']->get('/admin/update');
check('Update nicht erlaubt (Entwicklungsaufbau): Hinweis auf das Update per FTP, kein Upload-Feld', str_contains($pg->body, 'Webspace') && str_contains($pg->body, 'per FTP') && !str_contains($pg->body, 'name="paket"'));
check('Update nicht erlaubt: Datenordner im Webroot', (function () use ($uo, $E, $A, $db): bool {
    mkdir($uo . '/w/web/app', 0755, true);
    $c = \Lichtkammer\Config::load($uo . '/w/web/app', $uo . '/w/web', ['LK_DATA_DIR' => $uo . '/w/web/data', 'LK_ALLOW_DATA_IN_WEBROOT' => '1']);
    UpdateService::$test = ['appDir' => $uo . '/w/web/app', 'publicDir' => $uo . '/w/web'];
    $r = (new UpdateService($c, $db, $A['clock']))->unavailable();
    UpdateService::$test = null;
    return $r === 'daten_im_webroot';
})());
check('Update nicht erlaubt: ohne Schreibrechte', (function () use ($uo, $A, $db): bool {
    mkdir($uo . '/v/web/app', 0755, true);
    $c = \Lichtkammer\Config::load($uo . '/v/web/app', $uo . '/v/web', ['LK_DATA_DIR' => $uo . '/v/data']);
    UpdateService::$test = ['appDir' => $uo . '/v/web/app', 'publicDir' => $uo . '/v/web'];
    chmod($uo . '/v/web', 0555);
    $r = (new UpdateService($c, $db, $A['clock']))->unavailable();
    chmod($uo . '/v/web', 0755);
    UpdateService::$test = null;
    return $r === 'nicht_schreibbar' || posix_geteuid() === 0; // als root sind alle Ordner beschreibbar
})());
check('Texte: jeder Ablehnungscode hat einen deutschen Satz', (function (): bool {
    foreach (['signatur_ungueltig', 'version_nicht_neuer', 'env_fehlt', 'platz', 'rename_nicht_moeglich', 'nicht_schreibbar', 'zip_unlesbar', 'db_rueckspielen'] as $c) {
        if (str_contains(UpdateService::text($c), 'Kennung ')) {
            return false;
        }
    }
    return str_contains(UpdateService::text('gibt_es_nicht'), 'Kennung gibt_es_nicht') && str_contains(UpdateService::text('env_fehlt', 'LK_X'), 'LK_X');
})());
UpdateService::$test = null;

<?php
declare(strict_types=1);

namespace Lichtkammer\Admin;

use Lichtkammer\Request;
use Lichtkammer\Response;
use Lichtkammer\Site\Builder;
use Lichtkammer\Update\DbRestore;
use Lichtkammer\Update\PackageRejected;
use Lichtkammer\Update\UpdateFailed;
use Lichtkammer\Update\Updater;
use Lichtkammer\Update\UpdateService;

/**
 * Verwaltung → Update (Entwurf 15, 10.3, 10.6, 10.10): Zip hochladen, prüfen, mit Passwort und Code bestätigen, dann Schritt für
 * Schritt einspielen. Nur Administratoren (Router), CSRF (Router), jeder Schritt ist eine eigene Anfrage. Mit Skript läuft die
 * Seite von selbst weiter (update.js), ohne Skript genügt ein Klick je Schritt.
 *
 * Wichtig (T5): Nach dem Tausch in swap() und nach dem Zurückstellen liegt anderer Code in app/ als der, der diese Anfrage
 * bedient. Dann wird nur noch umgeleitet bzw. eine in sich geschlossene Seite ohne Vorlagen ausgegeben.
 */
trait UpdatePages
{
    /** Schritte und was danach als Nächstes ansteht (Phase => Beschriftung des Knopfes). */
    private const UPDATE_NEXT = [
        'entpackt' => 'Sicherung anlegen',
        'gesichert' => 'Neue Dateien einspielen',
        'getauscht' => 'Datenbank prüfen',
        'migriert' => 'Update abschließen',
    ];

    private function updateSvc(): UpdateService
    {
        return new UpdateService($this->config, $this->s->db, $this->s->clock);
    }

    /** Merker „Hinweise zum Vorgang“ (Datenbank): Kennung, geänderter Code, Warnungen. @return array<string,mixed>|null */
    private function updateHints(string $id): ?array
    {
        $j = json_decode((string) ($this->s->db->value("SELECT v FROM meta WHERE k = 'update_hints'") ?? ''), true);
        return is_array($j) && ($j['id'] ?? '') === $id ? $j : null;
    }

    private function updateSetMeta(string $k, string $v): void
    {
        $this->s->db->run('INSERT INTO meta(k, v) VALUES(?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', [$k, $v]);
    }

    /** @param array<string,mixed> $sess @param array<string,mixed> $o */
    private function updateView(array $sess, array $o = [], int $status = 200): Response
    {
        $svc = $this->updateSvc();
        $unavailable = $svc->unavailable();
        $u = $svc->updater();
        $active = $u->active();
        $state = $u->state();
        $man = $active !== null ? $svc->preparedManifest($active['id']) : null;
        $installed = $svc->installedManifest();
        $dirty = $this->siteDirty();
        $hasRelease = $this->s->builder->current() !== null;
        $migrated = false;
        $canDb = false;
        $needDb = false;
        if ($active !== null && in_array($active['phase'], ['getauscht', 'migriert'], true)) {
            $bk = $u->dbBackup($active['id']);
            $migrated = $bk !== null && $svc->dbSchema() > $this->updateBackupSchema($bk);
            $canDb = $migrated;
            $needDb = $migrated && $man !== null && !$man->backwardCompatibleDb;
        }
        $data = $o + [
            'title' => 'Update', 'unavailable' => $unavailable, 'version' => $svc->version(), 'schema' => $svc->dbSchema(),
            'state' => $state, 'active' => $active, 'prepared' => $man, 'installedHasManifest' => $installed !== null,
            'next' => $active !== null ? (self::UPDATE_NEXT[$active['phase']] ?? null) : null,
            'hints' => $active !== null ? $this->updateHints($active['id']) : null,
            'migrated' => $migrated, 'canDb' => $canDb, 'needDb' => $needDb,
            'maxUpload' => $svc->maxUpload(), 'maxSeen' => $svc->seen()[0],
            'needsBuild' => $active === null && $unavailable === null && $svc->needsRebuild($hasRelease) && $state !== null && $state['phase'] === 'bestaetigt',
            'rebuildPending' => $svc->needsRebuild($hasRelease), 'dirty' => $dirty, 'dirtyN' => $this->dirtyCount(),
            'error' => null, 'check' => null, 'uploadId' => null, 'pkgHash' => '', 'notice' => null, 'text' => static fn (string $r, string $d = ''): string => UpdateService::text($r, $d),
        ];
        return $this->page('admin/update', $data, $status, $sess);
    }

    /** Stand der Datenbank-Sicherung (Schemaversion), 0 wenn nicht lesbar. */
    private function updateBackupSchema(string $file): int
    {
        try {
            $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $v = (int) $pdo->query("SELECT v FROM meta WHERE k = 'schema_version'")->fetchColumn();
            $pdo = null;
            return $v;
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return Response|null Abweisung, wenn hier nicht aktualisiert werden darf */
    private function updateGuard(array $sess): ?Response
    {
        return $this->updateSvc()->unavailable() !== null ? $this->updateView($sess, [], 409) : null;
    }

    public function updatePage(Request $req, array $p, ?array $sess): Response
    {
        $svc = $this->updateSvc();
        $o = [];
        $id = $req->query('pruefen');
        if ($id !== '' && $svc->unavailable() === null && $svc->updater()->active() === null) {
            $path = $svc->uploadPath($id);
            if ($path === null) {
                $o['error'] = 'Die hochgeladene Datei gibt es nicht mehr. Bitte noch einmal hochladen.';
            } else {
                try {
                    $o['check'] = $svc->checker()->check($path, $svc->context());
                    $o['uploadId'] = $id;
                    $o['pkgHash'] = UpdateService::shortHash($path);
                } catch (PackageRejected $e) {
                    $svc->discardUploads();
                    $o['error'] = UpdateService::text($e->reason, $e->detail);
                }
            }
        }
        $known = ['htaccess_manuell', 'htaccess_zurueck', 'health_unklar', 'altmanifest_fehlt'];
        $o['swapWarnings'] = array_values(array_intersect(explode(',', $req->query('w')), $known));
        $o['done'] = $req->query('fertig') === '1';
        $o['built'] = $req->query('gebaut') === '1';
        return $this->updateView($sess, $o, isset($o['error']) ? 400 : 200);
    }

    public function updateUpload(Request $req, array $p, ?array $sess): Response
    {
        if (($r = $this->updateGuard($sess)) !== null) {
            return $r;
        }
        $svc = $this->updateSvc();
        if ($svc->updater()->active() !== null) {
            return $this->updateView($sess, ['error' => UpdateService::text('vorgang_laeuft')], 409);
        }
        $g = $this->s->limiter->gate([['kind' => 'updatez', 'key' => $this->s->limiter->key('updatez', (string) (int) $sess['user_id']), 'lock' => 12, 'delay' => false]], false, 1, 1);
        if (!$g['ok']) {
            return $this->page('admin/message', ['title' => 'Bitte warten', 'heading' => 'Bitte kurz warten', 'text' => 'Es wurden in kurzer Zeit zu viele Pakete hochgeladen. In etwa ' . max(1, (int) ceil($g['retry'] / 60)) . ' Minuten geht es weiter.'], 429, $sess)
                ->withHeaders(['Retry-After' => (string) max(1, $g['retry'])]);
        }
        $f = $req->uploadedFile('paket');
        if ($f === null || ($f['error'] === UPLOAD_ERR_NO_FILE)) {
            return $this->updateView($sess, ['error' => 'Bitte zuerst die Datei lichtkammer-<Version>.zip auswählen.'], 400);
        }
        if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > $svc->maxUpload()) {
            return $this->updateView($sess, ['error' => 'Die Datei ist zu groß. Dieser Server nimmt höchstens ' . SystemCheck::human($svc->maxUpload()) . ' an.'], 400);
        }
        if ($f['error'] !== UPLOAD_ERR_OK || $f['tmp'] === '') {
            return $this->updateView($sess, ['error' => 'Das Hochladen ist nicht vollständig angekommen. Bitte noch einmal versuchen.'], 400);
        }
        $id = $svc->storeUpload($f['tmp']);
        if ($id === null) {
            return $this->updateView($sess, ['error' => 'Die Datei konnte nicht abgelegt werden. Ist im Datenordner noch Platz?'], 500);
        }
        try {
            $svc->checker()->check((string) $svc->uploadPath($id), $svc->context());
        } catch (PackageRejected $e) {
            $svc->discardUploads();
            $this->auditLog('update_rejected', $sess, 'reason=' . UpdateService::code($e->reason), $req);
            return $this->updateView($sess, ['error' => UpdateService::text($e->reason, $e->detail)], 400);
        }
        return Response::redirect('/admin/update?pruefen=' . $id);
    }

    public function updateCancel(Request $req, array $p, ?array $sess): Response
    {
        $svc = $this->updateSvc();
        $svc->discardUploads();
        $act = $svc->updater()->active();
        if ($act !== null && $act['phase'] === 'entpackt' && $req->input('id') === $act['id']) {
            try {
                $svc->updater()->rollback($act['id']); // vor dem Tausch ändert sich am Programm nichts
                $this->auditLog('update_rolled_back', $sess, 'phase=entpackt', $req);
            } catch (UpdateFailed $e) {
                return $this->updateView($sess, ['error' => UpdateService::text($e->reason, $e->detail)], 409);
            }
        }
        return Response::redirect('/admin/update');
    }

    /** Bestätigung mit Passwort und Code, dann prüfen und entpacken (Phase „entpackt“). */
    public function updateStart(Request $req, array $p, ?array $sess): Response
    {
        if (($r = $this->updateGuard($sess)) !== null) {
            return $r;
        }
        $svc = $this->updateSvc();
        $id = $req->input('upload');
        $path = $svc->uploadPath($id);
        if ($path === null) {
            return $this->updateView($sess, ['error' => 'Die hochgeladene Datei gibt es nicht mehr. Bitte noch einmal hochladen.'], 400);
        }
        $again = ['uploadId' => $id, 'pkgHash' => UpdateService::shortHash($path)];
        if (!hash_equals($again['pkgHash'], $req->input('pkg'))) {
            $svc->discardUploads();
            return $this->updateView($sess, ['error' => 'Die Datei hat sich seit der Prüfung geändert. Bitte noch einmal hochladen.'], 409);
        }
        $err = $this->s->auth->confirmSensitive((int) $sess['user_id'], $req->input('current_password'), $req->input('code'));
        if ($err !== null) {
            try {
                $again['check'] = $svc->checker()->check($path, $svc->context());
            } catch (PackageRejected) {
                $again = [];
            }
            return $this->updateView($sess, $again + ['error' => $err], 400);
        }
        $u = $svc->updater();
        try {
            $updateId = $u->prepare($path, $svc->context());
        } catch (PackageRejected $e) {
            $svc->discardUploads();
            $this->auditLog('update_rejected', $sess, 'reason=' . UpdateService::code($e->reason), $req);
            return $this->updateView($sess, ['error' => UpdateService::text($e->reason, $e->detail)], 400);
        } catch (UpdateFailed $e) {
            $this->auditLog('update_rejected', $sess, 'reason=' . UpdateService::code($e->reason), $req);
            return $this->updateView($sess, ['error' => UpdateService::text($e->reason, $e->detail)], 409);
        }
        $m = $svc->preparedManifest($updateId);
        $this->updateSetMeta('update_note', 'from=' . $svc->version() . ',to=' . ($m?->appVersion ?? 'unbekannt') . ',pkg=' . $again['pkgHash']);
        $this->updateSetMeta('update_hints', json_encode(['id' => $updateId]) ?: '{}');
        $svc->discardUploads();
        $this->auditLog('update_started', $sess, (string) $this->s->db->value("SELECT v FROM meta WHERE k = 'update_note'"), $req);
        return Response::redirect('/admin/update');
    }

    /** Genau ein Schritt, je nach Stand des Vorgangs. */
    public function updateStep(Request $req, array $p, ?array $sess): Response
    {
        $svc = $this->updateSvc();
        $u = $svc->updater();
        $act = $u->active();
        if ($act === null || $req->input('id') !== $act['id']) {
            return Response::redirect('/admin/update'); // veraltete Seite: nichts tun
        }
        $id = $act['id'];
        try {
            switch ($act['phase']) {
                case 'entpackt':
                    $res = $u->backup($id);
                    $this->updateSetMeta('update_hints', json_encode(['id' => $id, 'modified' => array_slice($res['modified'], 0, 20), 'modifiedN' => count($res['modified']),
                        'carryN' => count($res['carry']), 'removedN' => count($res['removed']), 'warnings' => $res['warnings']], JSON_UNESCAPED_UNICODE) ?: '{}');
                    return Response::redirect('/admin/update');
                case 'gesichert':
                    $r = $u->swap($id);
                    $w = array_values(array_filter($r['warnings'], static fn (string $c): bool => preg_match('/^[a-z_]{1,30}$/', $c) === 1));
                    // T5: ab hier kein Lesen aus der Datenbank, keine Vorlagen, keine neuen Klassen: nur umleiten
                    return Response::redirect('/admin/update' . ($w !== [] ? '?w=' . rawurlencode(implode(',', $w)) : ''));
                case 'getauscht':
                    $m = $svc->preparedManifest($id);
                    if ($m === null || $m->appVersion !== $svc->version()) {
                        return $this->updateView($sess, ['error' => 'Der neue Stand läuft noch nicht: Der Server verwendet noch den alten Programmcode (Zwischenspeicher). Bitte etwa eine Minute warten, die Seite neu laden und dann „Weiter“ wählen. Nach 10 Minuten ohne Fortschritt schaltet Lichtkammer von selbst auf die alte Version zurück.'], 409);
                    }
                    if (!$svc->dbCurrent()) {
                        return $this->updateView($sess, ['error' => 'Die Datenbank ist noch nicht auf dem neuen Stand. Bitte die Seite neu laden und noch einmal „Weiter“ wählen.'], 409);
                    }
                    $u->markMigrated($id);
                    return Response::redirect('/admin/update');
                case 'migriert':
                    $m = $svc->preparedManifest($id);
                    $note = (string) ($this->s->db->value("SELECT v FROM meta WHERE k = 'update_note'") ?? '');
                    $u->confirm($id);
                    if ($m !== null) {
                        $svc->record($m->appVersion, $m->revokeBelow);
                    }
                    $this->auditLog('update_installed', $sess, substr($note !== '' ? $note : 'to=' . $svc->version(), 0, 120), $req);
                    return Response::redirect('/admin/update?fertig=1');
            }
        } catch (UpdateFailed $e) {
            return $this->updateView($sess, ['error' => UpdateService::text($e->reason, $e->detail)], 409);
        } catch (PackageRejected $e) {
            return $this->updateView($sess, ['error' => UpdateService::text($e->reason, $e->detail)], 409);
        }
        return Response::redirect('/admin/update');
    }

    /** U5: nach dem Update die Seite neu veröffentlichen, aber nur, wenn nichts Gespeichertes zurückgehalten wird (V1). */
    public function updateBuild(Request $req, array $p, ?array $sess): Response
    {
        $svc = $this->updateSvc();
        if (!$svc->needsRebuild($this->s->builder->current() !== null)) {
            return Response::redirect('/admin/update');
        }
        if ($this->siteDirty()) {
            return $this->updateView($sess, ['notice' => 'Es wurde nicht automatisch veröffentlicht, weil noch gespeicherte, nicht veröffentlichte Änderungen warten.'], 409);
        }
        $res = $this->s->builder->publish((int) $sess['user_id']);
        if (!$res['ok']) {
            $why = isset(Builder::FAIL_TEXT[$res['code']]) ? Builder::FAIL_TEXT[$res['code']] : 'Ein technischer Fehler ist aufgetreten (Einzelheiten im Fehlerprotokoll des Servers).';
            return $this->updateView($sess, ['error' => 'Das Update ist eingespielt, aber die Seite konnte nicht neu veröffentlicht werden; online ist weiter die alte Fassung. ' . $why . ' Mit „Erneut versuchen“ oder unter Veröffentlichen kann es wiederholt werden.', 'retryBuild' => true], 500);
        }
        $this->auditLog('site_published', $sess, 'release=' . $res['id'], $req);
        return Response::redirect('/admin/update?gebaut=1');
    }

    /**
     * Zurück zur alten Version. Nur Code, die Datenbank wird nur auf ausdrücklichen Wunsch zurückgespielt (F4), mit Passwort und
     * Code, und ist Pflicht, wenn die neue Version die Datenbank nicht rückwärtsverträglich geändert hat (D3). Die Antwort ist eine
     * in sich geschlossene Seite: Danach liegt anderer Code in app/ (T5).
     */
    public function updateRollback(Request $req, array $p, ?array $sess): Response
    {
        $svc = $this->updateSvc();
        $u = $svc->updater();
        $act = $u->active();
        if ($act === null || $req->input('id') !== $act['id']) {
            return Response::redirect('/admin/update');
        }
        $id = $act['id'];
        $m = $svc->preparedManifest($id);
        $bk = $u->dbBackup($id);
        $changed = $bk !== null && in_array($act['phase'], ['getauscht', 'migriert'], true) && $svc->dbSchema() > $this->updateBackupSchema($bk);
        $needDb = $changed && ($m === null || !$m->backwardCompatibleDb);
        $withDb = $req->input('modus') === 'beides';
        if ($needDb && !$withDb) {
            return $this->updateView($sess, ['error' => 'Diese Version hat die Datenbank so verändert, dass der alte Programmcode damit nicht läuft. Der Rückweg geht nur zusammen mit der Datenbank-Sicherung („Code und Datenbank zurück“).'], 409);
        }
        if ($withDb) {
            if (!$changed) {
                return $this->updateView($sess, ['error' => 'Es gibt nichts zurückzuspielen: Die Datenbank wurde durch dieses Update nicht verändert.'], 409);
            }
            if ($req->input('ack') !== '1') {
                return $this->updateView($sess, ['error' => 'Bitte bestätigen Sie, dass Sie wissen, dass Eingaben seit dem Update verloren gehen.'], 400);
            }
            $err = $this->s->auth->confirmSensitive((int) $sess['user_id'], $req->input('current_password'), $req->input('code'));
            if ($err !== null) {
                return $this->updateView($sess, ['error' => $err], 400);
            }
        }
        if ($withDb) { // vor dem Code prüfen: scheitert das Rückspielen erst danach, läuft alter Code auf der neueren Datenbank
            try {
                DbRestore::verify($svc->dataDir(), (string) $bk);
            } catch (UpdateFailed $e) {
                return $this->updateView($sess, ['error' => UpdateService::text($e->reason, $e->detail) . ' Es wurde nichts zurückgestellt.'], 409);
            }
        }
        // Protokoll vor dem Rückspielen (danach ist dieses Protokoll ersetzt; die Zeile bleibt in der abgelegten Kopie und in update/log.jsonl)
        $this->auditLog('update_rolled_back', $sess, $withDb ? 'mode=beides' : 'mode=code', $req);
        if ($withDb) {
            $this->auditLog('update_db_restored', $sess, 'id=' . $id, $req);
        }
        $u->preloadCode(); // T5: alles laden, bevor der alte Stand zurückkommt (rollback() tut es auch; hier für DbRestore und updatePlain)
        $dataDir = $svc->dataDir();
        $now = $this->s->clock->now();
        try {
            $u->rollback($id);
        } catch (UpdateFailed $e) {
            return $this->updateView($sess, ['error' => UpdateService::text($e->reason, $e->detail)], 409);
        }
        $dbNote = '';
        if ($withDb) {
            try {
                DbRestore::restore($dataDir, (string) $bk, $now);
                $dbNote = '<p>Die Datenbank wurde auf den Stand vor dem Update zurückgesetzt. Alle Eingaben seit dem Update sind weg; die ersetzte Datenbank liegt zur Sicherheit im Datenordner (Name beginnt mit <code>lichtkammer.sqlite.vor-ruecksicherung-</code>). Alle Sitzungen wurden beendet und kein Gerät gilt mehr als vertraut: Sie melden sich bitte neu an. Schlüssel für den Homeserver bitte neu erzeugen (Verwaltung → Sicherung). Auch Sperren, Rollen und Passwörter stehen wieder so wie vor dem Update.</p>';
            } catch (UpdateFailed $e) {
                $dbNote = '<p><strong>Die Datenbank konnte nicht zurückgespielt werden</strong> (' . htmlspecialchars(UpdateService::text($e->reason, $e->detail), ENT_QUOTES) . '). Der Programmcode ist trotzdem zurückgestellt. Die Sicherung liegt unverändert im Datenordner unter <code>update/db-vor-' . htmlspecialchars($id, ENT_QUOTES) . '.sqlite</code>.</p>';
            }
        } elseif ($changed) {
            $dbNote = '<p>Die Datenbank ist neuer als der Programmcode, läuft aber mit ihm (die neue Version hat sie rückwärtsverträglich verändert). Die Sicherung von vor dem Update liegt weiter im Datenordner unter <code>update/db-vor-' . htmlspecialchars($id, ENT_QUOTES) . '.sqlite</code>; sie wird nie von selbst eingespielt.</p>';
        }
        return $this->updatePlain('Zurückgestellt', '<p>Der Programmcode ist wieder auf dem Stand von vor dem Update. Der neue Stand wurde verworfen.</p>' . $dbNote
            . '<p><a href="/admin">Weiter zur Verwaltung</a></p>');
    }

    /** Seite ohne Vorlagen (Entwurf 15, T5): sicher auch dann, wenn app/ gerade ausgetauscht wurde. */
    private function updatePlain(string $heading, string $bodyHtml, int $status = 200): Response
    {
        $h = htmlspecialchars($heading, ENT_QUOTES);
        $html = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . $h . '</title><style>body{font:16px/1.55 system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1rem;background:#f5f2ed;color:#242321}'
            . 'h1{font-weight:400}a{color:#a7472c}code{font-family:ui-monospace,monospace;font-size:.9em}@media(prefers-color-scheme:dark){body{background:#1d1b1a;color:#f6f0e8}a{color:#f09a76}}</style></head>'
            . '<body><h1>' . $h . '</h1>' . $bodyHtml . '</body></html>';
        return Response::html($html, $status)->withHeaders(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache', 'Referrer-Policy' => 'no-referrer']);
    }
}

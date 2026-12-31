<?php
declare(strict_types=1);

// Einzel-Upload ohne Skript (Entwurf 16) und niedrige Hinweise H3, H8, H10 (Bericht 35).

require_once __DIR__ . '/support.php';

use Lichtkammer\Backup\Restore;
use Lichtkammer\Backup\RestoreException;

$fn = lk_new_tmp($tmp, 'nachtrag');
$m = lk_make($fn . '/a');
$b = lk_setup($m)['b'];
$svc = $m['app']->services();
$db = $svc->db;
$page = $b->get('/admin/medien');
$csrf = TestBrowser::csrf($page);
$folder = $svc->folders->create(0, 'Ohne Skript');

check('Einzel-Upload: Formular auf der Medienseite (multipart, CSRF, Ordner)', str_contains($page->body, 'action="/admin/medien/hochladen" enctype="multipart/form-data"') && str_contains($page->body, 'type="file" name="datei"'));

$send = static function (TestBrowser $br, string $bytes, string $name, array $post, int $error = UPLOAD_ERR_OK) use ($fn) {
    $path = $fn . '/up-' . bin2hex(random_bytes(4));
    file_put_contents($path, $bytes);
    $br->files = ['datei' => ['name' => $name, 'tmp_name' => $error === UPLOAD_ERR_OK ? $path : '', 'size' => strlen($bytes), 'error' => $error]];
    $r = $br->post('/admin/medien/hochladen', $post);
    $br->files = [];
    return $r;
};
$photos = static fn (): int => (int) $db->value('SELECT COUNT(*) FROM photos');
$files = static fn (): int => (int) $db->value('SELECT COUNT(*) FROM files');
$in = ['_csrf' => $csrf, 'ordner' => (string) $folder];
$jpg = lk_jpeg(640, 400);

$anon = new TestBrowser($m['app'], $m['config']);
check('Einzel-Upload: ohne Anmeldung abgewiesen, nichts angenommen', $send($anon, $jpg, 'a.jpg', $in)->status === 303 && $photos() === 0);
check('Einzel-Upload: ohne oder mit falschem CSRF-Token abgelehnt', $send($b, $jpg, 'a.jpg', ['ordner' => (string) $folder])->status === 403 && $send($b, $jpg, 'a.jpg', ['_csrf' => 'falsch'])->status === 403 && $photos() === 0);

$r = $send($b, $jpg, '../../hafen.jpg', $in);
$row = $db->one('SELECT * FROM photos');
check('Einzel-Upload: Foto im Ordner, fertig aufbereitet, Name ohne Pfad', $r->status === 303 && ($r->headers['Location'] ?? '') === '/admin/medien?ordner=' . $folder . '&m=hochgeladen' && $row !== null && (int) $row['folder_id'] === $folder && $row['original_name'] === 'hafen.jpg' && $row['status'] === 'ready');
check('Einzel-Upload: Protokoll und „nicht veröffentlicht“', (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE event = 'photo_uploaded'") === 1 && $db->value("SELECT v FROM meta WHERE k = 'site_dirty'") === '1');
check('Einzel-Upload: Dublette wird gemeldet, nicht doppelt gespeichert', str_contains($send($b, $jpg, 'b.jpg', $in)->headers['Location'] ?? '', 'm=dublette') && $photos() === 1);

$send($b, lk_jpeg(300, 200), 'logo.jpg', $in + ['als_datei' => '1']);
check('Einzel-Upload: Bild „als Datei“ landet bei den Dateien', $files() === 1 && $photos() === 1);
$svgBytes = static fn (string $inner): string => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1">' . $inner . '<rect width="1" height="1"/></svg>';
$r = $send($b, $svgBytes(''), 'zeichen.svg', $in);
check('Einzel-Upload: SVG geht als Datei', str_contains($r->headers['Location'] ?? '', 'm=hochgeladen') && (int) $db->value("SELECT COUNT(*) FROM files WHERE kind = 'svg'") === 1);
check('Einzel-Upload: SVG mit Skript wird wie immer abgelehnt', $send($b, $svgBytes('<script>alert(1)</script>'), 'boese.svg', $in)->status === 400 && $files() === 2);

$n = [$photos(), $files()];
check('Einzel-Upload: PHP als .jpg wird am Inhalt abgelehnt', $send($b, '<?php echo 1;', 'x.jpg', $in)->status === 400);
check('Einzel-Upload: HTML als .pdf wird abgelehnt', $send($b, '<html><script>1</script></html>', 'x.pdf', $in)->status === 400);
check('Einzel-Upload: leere Datei, fehlende Datei, zu groß für PHP', $send($b, '', 'leer.jpg', $in)->status === 400 && $b->post('/admin/medien/hochladen', $in)->status === 400 && str_contains($send($b, 'x', 'g.jpg', $in, UPLOAD_ERR_INI_SIZE)->body, 'zu groß'));
check('Einzel-Upload: unbekannter Ordner abgelehnt', $send($b, lk_jpeg(10, 10), 'c.jpg', ['_csrf' => $csrf, 'ordner' => '99999'])->status === 400);
check('Einzel-Upload: Ablehnungen speichern nichts und lassen keine Reste', [$photos(), $files()] === $n && (int) $db->value('SELECT COUNT(*) FROM uploads') === 0 && glob($m['config']->dataDir() . '/uploads/*') === []);
$big = $b->request('POST', '/admin/medien/hochladen', [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'CONTENT_LENGTH' => (string) (1 << 40)]);
check('Einzel-Upload: über post_max_size nennt den wahren Grund', (int) ini_get('post_max_size') === 0 || ($big->status === 413 && str_contains($big->body, 'Datei zu groß')));

// --- H10: Speichern während eines Baus lässt das Hinweisband stehen ---
$b->post('/admin/seiten', ['_csrf' => $csrf, 'vorlage' => 'impressum']);
$pid = (int) $db->value('SELECT MAX(id) FROM pages');
$save = static fn (array $extra) => $b->post("/admin/seiten/$pid/speichern", $extra + ['_csrf' => $csrf, 'title' => 'Impressum', 'slug' => 'impressum', 'body' => 'Text', 'status' => 'published', 'nav' => 'footer']);
$dirty = static fn (): string => (string) $db->value("SELECT v FROM meta WHERE k = 'site_dirty'");
$save(['veroeffentlichen' => '1']);
check('H10: Speichern und veröffentlichen ohne Konkurrenz räumt das Band ab', $dirty() === '0');
$svc->builder->beforeSwitch = static function () use ($b, $csrf): void {
    $b->post('/admin/medien/ordner', ['_csrf' => $csrf, 'ordner' => '0', 'name' => 'Während des Baus']);
};
$save(['veroeffentlichen' => '1']);
$svc->builder->beforeSwitch = null;
check('H10: während des Baus gespeichert, Band bleibt', $dirty() === '1');

$seq = static fn (): int => (int) $db->value("SELECT v FROM meta WHERE k = 'save_seq'");
$before = $seq();
$b->get('/admin/veroeffentlichen');
check('H10: „Veröffentlichen“ nur ansehen zählt nicht als Speichern', $seq() === $before);

// --- H8 ---
$ht = (string) file_get_contents(__DIR__ . '/../public/media/.htaccess');
preg_match('~<FilesMatch "(\(\?i\)[^"]+)">~', $ht, $mm);
$re = '~' . ($mm[1] ?? '(?!)') . '~';
check('H8: HTML, XML und Skripte im Medienordner gesperrt', array_filter(['a.html', 'A.HTM', 'b.xhtml', 'c.shtml', 'd.xml', 'e.js', 'f.mhtml'], static fn (string $f): bool => preg_match($re, $f) !== 1) === []);
check('H8: Bilder, PDF und SVG bleiben erreichbar', array_filter(['a.jpg', 'a.webp', 'a.avif', 'a.png', 'a.pdf', 'a.svg', 'html.jpg'], static fn (string $f): bool => preg_match($re, $f) === 1) === []);

// --- H3: Pfade aus der Datenbank einer Sicherung ---
$has = static fn (PDO $pdo): Closure => static fn (string $t): bool => $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($t))->fetchColumn() !== false;
$check = new ReflectionMethod(Restore::class, 'checkPaths');
$copy = $fn . '/kopie.sqlite';
$db->pdo->exec('VACUUM INTO ' . $db->pdo->quote($copy));
$passes = static function (?string $sql) use ($copy, $fn, $has, $check, $m): bool {
    $work = $fn . '/h3.sqlite';
    copy($copy, $work);
    $pdo = new PDO('sqlite:' . $work, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    if ($sql !== null) {
        $pdo->exec($sql);
    }
    try {
        $check->invoke(new Restore($m['config']), $pdo, $has($pdo));
        return true;
    } catch (RestoreException) {
        return false;
    }
};
check('H3: echte Datenbank mit Fotos und Dateien geht durch', $passes(null));
check('H3: übernommene Alt-PDF (legacy) geht durch', $passes("UPDATE files SET public = 1, public_name = 'Flyer_2020.pdf', legacy_public_path = 'dokumente/Flyer_2020.pdf' WHERE kind = 'svg'"));
foreach ([
    "UPDATE photos SET original_path = '../../etc/passwd'",
    "UPDATE photos SET original_path = original_path || char(10)",
    "UPDATE photo_variants SET path = '../data/lichtkammer.sqlite' WHERE rowid = (SELECT MIN(rowid) FROM photo_variants)",
    "UPDATE files SET path = '../lichtkammer.sqlite' WHERE kind = 'svg'",
    "UPDATE files SET public_name = '../../index.php' WHERE kind = 'svg'",
    "UPDATE files SET legacy_public_path = 'dokumente/../../x.pdf' WHERE kind = 'svg'",
    "UPDATE photos SET token = '../../../public/x'",
    "UPDATE files SET token = '../../ab' WHERE kind = 'svg'",
    "UPDATE pages SET slug = '../../../public/x'",
    "INSERT INTO galleries(slug, title, created_at, updated_at) VALUES('../../x', 'x', 1, 1)",
] as $i => $sql) {
    check('H3: veränderter Pfad wird abgelehnt (' . ($i + 1) . ')', !$passes($sql));
}

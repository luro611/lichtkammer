<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * Welche Pfade ein Paket enthalten darf (Entwurf 15, 10.10 S4 und S6). Feste Listen, aus dem echten Paket abgeleitet.
 * Eingespielt wird nur app/** und public/**; Docker-Dateien, Wurzeldateien und die zwei Werkzeuge werden geprüft, aber nicht installiert.
 */
final class PackagePolicy
{
    public const INSTALL = 'install';
    public const INFO = 'info';

    public const ROOT_FILES = ['.dockerignore', '.env.example', 'CHANGELOG.md', 'Dockerfile', 'INSTALL.txt', 'LICENSE', 'NOTICE', 'README.md', 'VERSION', 'compose.yaml'];
    /** Werkzeuge für den Rechner, der die Sicherung abholt: nur genau diese, nie installiert (Entwurf 41). */
    public const TOOL_FILES = ['tools/sicherung-abholen.sh', 'tools/Sicherung-Homeserver.md'];
    public const SIGNATURE_FILES = ['MANIFEST.json', 'MANIFEST.sig', 'MANIFEST.root.sig'];
    /** Endungen unter app/ und public/ (ohne Punkt). Die Bilder und Schriften sind reine Daten; .php wird gesondert geregelt. */
    public const DATA_EXT = ['js', 'css', 'ttf', 'svg', 'txt', 'md', 'html', 'ini', 'png', 'ico', 'webp', 'woff2', 'otf'];
    public const DOCKER_EXT = ['conf', 'sh', 'ini'];
    public const SEGMENT = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$|^\.(htaccess|user\.ini|env\.example|dockerignore)$/D';
    public const MAX_NAME = 200;

    /** @throws PackageRejected bei einem Namen, der nicht sicher ist */
    public static function checkName(string $rel): void
    {
        if ($rel === '' || strlen($rel) > self::MAX_NAME) {
            throw new PackageRejected('name_ungueltig', 'Länge');
        }
        // Strenge Zeichenmenge: nur ASCII, keine Steuerzeichen, kein Backslash, kein Laufwerk, kein Anfang mit / (alles in einem Muster)
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || preg_match(self::SEGMENT, $seg) !== 1) {
                throw new PackageRejected('name_ungueltig', self::safe($rel));
            }
        }
    }

    /** @return 'install'|'info' @throws PackageRejected */
    public static function classify(string $rel): string
    {
        self::checkName($rel);
        $segs = explode('/', $rel);
        $base = $segs[count($segs) - 1];
        $dot = strrpos($base, '.');
        $ext = $dot === false || $dot === 0 ? '' : strtolower(substr($base, $dot + 1));
        if (count($segs) === 1) {
            if (!in_array($rel, self::ROOT_FILES, true)) {
                throw new PackageRejected('pfad_nicht_erlaubt', self::safe($rel));
            }
            return self::INFO;
        }
        $top = $segs[0];
        if (in_array($rel, self::TOOL_FILES, true)) {
            return self::INFO;
        }
        if ($top === 'docker') {
            if (!in_array($ext, self::DOCKER_EXT, true)) {
                throw new PackageRejected('endung_nicht_erlaubt', self::safe($rel));
            }
            return self::INFO;
        }
        if ($top !== 'app' && $top !== 'public') {
            throw new PackageRejected('pfad_nicht_erlaubt', self::safe($rel));
        }
        if ($rel === 'public/index.php') {
            return self::INSTALL;
        }
        if ($top === 'public' && ($segs[1] ?? '') === 'media') { // dort liegen später die Bildvarianten: nur die Sperrdatei gehört ins Paket
            if ($rel !== 'public/media/.htaccess') {
                throw new PackageRejected('pfad_nicht_erlaubt', self::safe($rel));
            }
            return self::INSTALL;
        }
        if ($base === '.htaccess') {
            return self::INSTALL;
        }
        if ($ext === 'php') {
            if ($top !== 'app') { // .php nur unter app/ und genau public/index.php
                throw new PackageRejected('endung_nicht_erlaubt', self::safe($rel));
            }
            return self::INSTALL;
        }
        if (!in_array($ext, self::DATA_EXT, true)) {
            throw new PackageRejected('endung_nicht_erlaubt', self::safe($rel));
        }
        return self::INSTALL;
    }

    /** Nur Zeichen, die im Protokoll und in der Anzeige unkritisch sind. */
    public static function safe(string $s): string
    {
        return substr(preg_replace('/[^A-Za-z0-9._\/-]/', '?', $s) ?? '', 0, 80);
    }
}

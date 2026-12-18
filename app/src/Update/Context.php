<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/** Was über die installierte Version bekannt ist (Eingabe für den Prüfer; der Prüfer liest selbst nichts vom Server). */
final class Context
{
    /**
     * @param list<string> $extensions     geladene PHP-Erweiterungen (klein geschrieben)
     * @param list<string> $envKeys        Namen der gesetzten Einstellungen (Umgebung und app/.env), keine Werte
     * @param string       $maxVersionSeen höchste je eingespielte Version (Datenbank und Datei, der höhere Wert)
     * @param string       $revokeBelow    Pakete unterhalb dieser Version werden abgelehnt (S5)
     * @param ?string      $keyFileSha256  SHA-256 der installierten app/src/Update/PublicKey.php (null: unbekannt → Wurzelsignatur nötig)
     */
    public function __construct(
        public readonly string $installedVersion,
        public readonly string $maxVersionSeen,
        public readonly string $revokeBelow,
        public readonly string $phpVersion,
        public readonly array $extensions,
        public readonly array $envKeys,
        public readonly int $dbSchemaVersion,
        public readonly ?string $keyFileSha256,
    ) {
    }

    /** Aus dem laufenden System; $maxSeen/$revokeBelow/$envKeys/$schema liefert der Aufrufer (Datenbank, Datei, Konfiguration). */
    public static function runtime(string $appDir, string $maxSeen, string $revokeBelow, array $envKeys, int $schema): self
    {
        $h = @hash_file('sha256', $appDir . '/src/Update/PublicKey.php');
        return new self(
            \Lichtkammer\Config::VERSION,
            $maxSeen,
            $revokeBelow,
            PHP_VERSION,
            array_map('strtolower', get_loaded_extensions()),
            $envKeys,
            $schema,
            $h === false ? null : $h,
        );
    }
}

<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/** Ergebnis einer bestandenen Prüfung. Es wurde nichts installiert und nichts geschrieben. */
final class CheckResult
{
    /**
     * @param list<string> $install  Pfade (relativ zur Paketwurzel), die in app/ und public/ eingespielt würden
     * @param list<string> $info     weitere geprüfte Pfade (Docker-Dateien, README …), die nicht installiert werden
     */
    public function __construct(
        public readonly Manifest $manifest,
        public readonly string $signedBy,
        public readonly bool $rootSigned,
        public readonly array $install,
        public readonly array $info,
        public readonly string $changelog,
        public readonly int $totalBytes,
    ) {
    }

    public function version(): string
    {
        return $this->manifest->appVersion;
    }
}

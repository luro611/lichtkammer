<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/** Ein Schritt des Updates ist gescheitert. $reason ist ein Kurzcode (für Meldung und Protokoll, nie Inhalte aus dem Paket). */
final class UpdateFailed extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $detail = '')
    {
        parent::__construct($reason . ($detail !== '' ? ': ' . $detail : ''));
    }
}

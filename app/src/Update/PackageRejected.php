<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * Ein Paket wurde abgelehnt. $code ist ein fester Kurzcode (nur [a-z0-9_], tauglich für das Protokoll),
 * $detail ist für die Anzeige gedacht und kann einen Pfad aus Manifest oder Zip nennen (nie Inhalte).
 */
final class PackageRejected extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $detail = '')
    {
        parent::__construct($reason . ($detail !== '' ? ': ' . $detail : ''));
    }
}

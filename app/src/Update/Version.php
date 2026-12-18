<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/** Strenges Versionsformat (Entwurf 15, 10.10 S3): 1.2.3 oder 1.2.3-rc1. */
final class Version
{
    public const PATTERN = '/^\d{1,4}\.\d{1,4}\.\d{1,4}(-[a-z0-9.]{1,20})?$/D';

    public static function valid(string $v): bool
    {
        return preg_match(self::PATTERN, $v) === 1;
    }

    /** Wie version_compare; Vorabversionen (-dev, -rc1) sind kleiner als die Hauptversion. */
    public static function compare(string $a, string $b): int
    {
        return version_compare($a, $b);
    }
}

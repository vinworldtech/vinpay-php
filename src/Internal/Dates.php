<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/** @internal */
final class Dates
{
    /** Reads an ISO 8601 time. One without an offset is taken as `$timezone`; the result is in UTC. */
    public static function iso(?string $value, string $timezone = 'UTC'): ?DateTimeImmutable
    {
        // PHP's parser also understands words such as "tomorrow", so the shape is checked first.
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}|$)/D', trim($value)) !== 1) {
            return null;
        }
        try {
            $date = new DateTimeImmutable(trim($value), new DateTimeZone($timezone));
        } catch (Exception) {
            return null;
        }
        // PHP rolls 2025-02-31 over to March and only reports it as a warning.
        $problems = DateTimeImmutable::getLastErrors();

        return $problems !== false && $problems['warning_count'] > 0
            ? null
            : $date->setTimezone(new DateTimeZone('UTC'));
    }
}

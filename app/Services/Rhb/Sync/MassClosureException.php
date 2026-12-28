<?php

namespace App\Services\Rhb\Sync;

use App\Enums\InstitutionType;
use RuntimeException;

/**
 * Thrown instead of closing an implausible share of one institution type
 * and prefecture at once. No facility of that pair has been closed.
 */
final class MassClosureException extends RuntimeException
{
    public function __construct(
        public readonly InstitutionType $institutionType,
        public readonly string $prefectureCode,
        public readonly int $missingCount,
        public readonly int $openCount,
    ) {
        parent::__construct(
            "{$missingCount} of {$openCount} open facilities ({$institutionType->name}, prefecture {$prefectureCode}) are missing from the download.",
        );
    }
}

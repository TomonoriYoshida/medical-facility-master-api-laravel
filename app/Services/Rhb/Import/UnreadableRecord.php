<?php

namespace App\Services\Rhb\Import;

/**
 * A record of the source file that a parser rejected. It is still listed
 * there, so its facility must not be taken for one that disappeared:
 * $facilityCode says which facility that is, or is null when the code
 * itself could not be read.
 */
final readonly class UnreadableRecord
{
    public function __construct(
        public int $serial,
        public ?string $facilityCode,
        public string $reason,
    ) {}
}

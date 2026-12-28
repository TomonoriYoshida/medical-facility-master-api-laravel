<?php

namespace App\Services\Rhb\Import;

use App\Enums\RhbBureau;
use App\Enums\RhbCategory;
use Generator;
use InvalidArgumentException;

/**
 * Connects RhbXlsxReader -> RecordGrouper -> InsuredFacilityRecordMapper
 * into a single stream of medical_facilities attribute arrays for one
 * .xlsx sheet. DB-free, mirrors the old Import layer's
 * FacilityDatasetRowSource role.
 *
 * A record a parser rejects comes as an UnreadableRecord in its place, so
 * that one bad row does not end the stream. A file that cannot be read at
 * all still throws.
 */
final class InsuredFacilityDatasetRowSource
{
    public function __construct(
        private readonly RecordGrouper $recordGrouper = new RecordGrouper,
        private readonly InsuredFacilityRecordMapper $recordMapper = new InsuredFacilityRecordMapper,
        private readonly FacilityCodeParser $facilityCodeParser = new FacilityCodeParser,
    ) {}

    /**
     * @return Generator<int, array<string, mixed>|UnreadableRecord>
     */
    public function rows(
        string $xlsxPath,
        RhbCategory $category,
        RhbBureau $bureau,
        string $prefectureCode,
        ?string $sheetName = null,
    ): Generator {
        $reader = new RhbXlsxReader($xlsxPath);

        foreach ($this->recordGrouper->group($reader->rows($sheetName)) as $record) {
            try {
                $mapped = $this->recordMapper->map($record, $category, $bureau, $prefectureCode);
            } catch (InvalidArgumentException $e) {
                yield new UnreadableRecord($record['serial'], $this->readableFacilityCode($record['rows']), $e->getMessage());

                continue;
            }

            yield $mapped;
        }
    }

    /**
     * @param  list<array<int, string>>  $rows
     */
    private function readableFacilityCode(array $rows): ?string
    {
        try {
            return $this->facilityCodeParser->parse($rows);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

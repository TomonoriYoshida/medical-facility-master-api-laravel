<?php

namespace App\Jobs;

use App\Enums\InstitutionType;
use App\Enums\MedicalFacilityEventOrigin;
use App\Enums\RhbBureau;
use App\Enums\RhbCategory;
use App\Models\MedicalFacility;
use App\Models\RhbDatasetDownload;
use App\Services\Rhb\Download\BundleExpanderInterface;
use App\Services\Rhb\Import\InsuredFacilityDatasetRowSource;
use App\Services\Rhb\Import\UnreadableRecord;
use App\Services\Rhb\RhbScope;
use App\Services\Rhb\Sync\FacilityClosureReconciler;
use App\Services\Rhb\Sync\FacilityUpserter;
use App\Services\Rhb\Sync\MassClosureException;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Imports every currently-known download for one (bureau, category) pair
 * end to end: expands each download into its file units (a bureau may
 * publish more than one file per category -- Hokkaido publishes hospital
 * and clinic data as two separate files, both RhbCategory::Medical),
 * upserts every row, then runs closure reconciliation once per
 * (institution type, prefecture) combination actually encountered.
 *
 * Unlike the old MHLW pipeline, there is only one job type: this data
 * source has no separate "speciality" dataset requiring a chained
 * facility-then-department job pair, so no chain/ordering dependency
 * exists between different (bureau, category) jobs -- they are fully
 * independent and can run in any order or in parallel.
 *
 * Skips the whole dataset when every current download already has
 * imported_at set (nothing new was published since the last clean import),
 * unless $force is given -- e.g. after changing a parser/normalizer, when
 * unchanged source data must still be re-imported.
 *
 * A row that cannot be read or saved is skipped and the rest imported; the
 * job then fails, so that the next daily run retries it. Too many unreadable
 * rows (rhb.max_unreadable_rows) mean the file's format changed, and stop
 * the import before anything is closed.
 *
 * $allowMassClosure lets reconciliation close an implausible share of a
 * prefecture's facilities, after a human has checked the source file.
 */
class ImportRhbFacilityListJob implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 3;

    public int $backoff = 15;

    // Real Kanto-Shinetsu Medical data (36,451 rows across 10 prefecture
    // files, all upserted within one job run) measured at ~227 rows/sec,
    // needing ~160s -- well past the worker's default 60s kill. 600s
    // leaves headroom for larger bureaus still to come (e.g. Kinki).
    public int $timeout = 600;

    public function __construct(
        public readonly RhbBureau $bureau,
        public readonly RhbCategory $category,
        public readonly bool $force = false,
        public readonly bool $allowMassClosure = false,
    ) {}

    public function handle(
        InsuredFacilityDatasetRowSource $rowSource,
        FacilityUpserter $upserter,
        FacilityClosureReconciler $reconciler,
        RhbScope $scope,
    ): void {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $downloads = RhbDatasetDownload::allFor($this->bureau, $this->category);

        if ($downloads->isEmpty()) {
            Log::warning('rhb:import: no download recorded, skipping.', [
                'bureau' => $this->bureau->name,
                'category' => $this->category->name,
            ]);

            return;
        }

        if (! $this->force && $downloads->every(fn (RhbDatasetDownload $download): bool => $download->imported_at !== null)) {
            Log::info('rhb:import: already imported, skipping.', [
                'bureau' => $this->bureau->name,
                'category' => $this->category->name,
            ]);

            return;
        }

        $expander = $this->resolveExpander();

        // Taken before any row is written: a prefecture is being tracked for
        // the first time (its whole list is the baseline, not openings) only
        // if none of its facilities of this category existed beforehand --
        // true on the very first import, and also for a prefecture added to
        // RHB_PREFECTURES later, whose bureau was already being imported.
        $trackedPrefectureCodes = MedicalFacility::query()
            ->where('bureau_code', $this->bureau)
            ->whereIn('institution_type', $this->category->institutionTypes())
            ->distinct()
            ->pluck('prefecture_code')
            ->all();

        $counts = array_fill_keys(['created', 'reopened', 'updated', 'unchanged', 'skipped'], 0);

        /** @var array<string, array{institutionType: InstitutionType, prefectureCode: string, download: RhbDatasetDownload, origin: MedicalFacilityEventOrigin}> $reconcileTargets */
        $reconcileTargets = [];

        // A skipped row is still present in the dataset, but its facility's
        // last_seen_rhb_dataset_download_id was never advanced -- left
        // alone, reconciliation would wrongly close it as "disappeared".
        // Listed by prefecture, not by institution type too: the types of
        // one category share a code series, and the facility may still be
        // stored under the type it had before.
        /** @var array<string, list<string>> $skippedFacilityCodes */
        $skippedFacilityCodes = [];

        // Prefectures with a skipped row that does not say which facility
        // it is: any facility missing there may be that one.
        /** @var array<string, true> $unidentifiedPrefectureCodes */
        $unidentifiedPrefectureCodes = [];

        $unreadableCount = 0;

        foreach ($downloads as $download) {
            foreach ($expander->expand($download) as $unit) {
                // Bureaus bundle every prefecture into one file; only the
                // in-scope ones are stored (or reconciled).
                if (! $scope->includesPrefecture($unit->prefectureCode)) {
                    continue;
                }

                $origin = $this->eventOriginFor($download, in_array($unit->prefectureCode, $trackedPrefectureCodes, true));

                foreach ($rowSource->rows($unit->xlsxPath, $unit->category, $unit->bureau, $unit->prefectureCode, $unit->sheetName) as $mapped) {
                    if ($mapped instanceof UnreadableRecord) {
                        $counts['skipped']++;
                        $unreadableCount++;

                        if ($mapped->facilityCode === null) {
                            $unidentifiedPrefectureCodes[$unit->prefectureCode] = true;
                        } else {
                            $skippedFacilityCodes[$unit->prefectureCode][] = $mapped->facilityCode;
                        }

                        Log::error('rhb:import: unreadable facility row', [
                            'bureau' => $this->bureau->name,
                            'category' => $this->category->name,
                            'prefecture_code' => $unit->prefectureCode,
                            'serial' => $mapped->serial,
                            'facility_code' => $mapped->facilityCode,
                            'reason' => $mapped->reason,
                            'rhb_dataset_download_id' => $download->id,
                        ]);

                        if ($unreadableCount > config()->integer('rhb.max_unreadable_rows')) {
                            $this->stopForUnreadableRows($unreadableCount);

                            return;
                        }

                        continue;
                    }

                    $key = "{$mapped['institution_type']->value}:{$unit->prefectureCode}";

                    try {
                        $result = $upserter->upsert($mapped, $download, $origin);
                        $counts[strtolower($result['outcome']->name)]++;

                        $reconcileTargets[$key] = [
                            'institutionType' => $mapped['institution_type'],
                            'prefectureCode' => $unit->prefectureCode,
                            'download' => $download,
                            'origin' => $origin,
                        ];
                    } catch (Throwable $e) {
                        $counts['skipped']++;
                        $skippedFacilityCodes[$unit->prefectureCode][] = $mapped['facility_code'];

                        Log::error('rhb:import: failed to upsert facility row', [
                            'bureau' => $this->bureau->name,
                            'category' => $this->category->name,
                            'facility_code' => $mapped['facility_code'] ?? null,
                            'exception' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        $withheldClosures = 0;

        foreach ($reconcileTargets as $target) {
            if (isset($unidentifiedPrefectureCodes[$target['prefectureCode']])) {
                $withheldClosures++;

                Log::error('rhb:import: a row without a readable facility code, none closed', [
                    'bureau' => $this->bureau->name,
                    'category' => $this->category->name,
                    'institution_type' => $target['institutionType']->name,
                    'prefecture_code' => $target['prefectureCode'],
                    'rhb_dataset_download_id' => $target['download']->id,
                ]);

                continue;
            }

            try {
                $reconciler->reconcile(
                    $target['institutionType'],
                    $target['prefectureCode'],
                    $target['download'],
                    excludedFacilityCodes: $skippedFacilityCodes[$target['prefectureCode']] ?? [],
                    origin: $target['origin'],
                    allowMassClosure: $this->allowMassClosure,
                );
            } catch (MassClosureException $e) {
                $withheldClosures++;

                Log::error('rhb:import: too many facilities missing, none closed', [
                    'bureau' => $this->bureau->name,
                    'category' => $this->category->name,
                    'institution_type' => $e->institutionType->name,
                    'prefecture_code' => $e->prefectureCode,
                    'missing' => $e->missingCount,
                    'open' => $e->openCount,
                    'rhb_dataset_download_id' => $target['download']->id,
                ]);
            }
        }

        Log::info('rhb:import: dataset finished', [
            'bureau' => $this->bureau->name,
            'category' => $this->category->name,
            ...$counts,
        ]);

        // Only a clean run counts as imported: leaving imported_at unset
        // when rows were skipped or closures withheld makes the next daily
        // run retry them, and rhb:status report the dataset until then.
        if ($counts['skipped'] === 0 && $withheldClosures === 0) {
            RhbDatasetDownload::query()
                ->whereKey($downloads->modelKeys())
                ->update(['imported_at' => now()]);
        }

        // Everything else is already imported and reconciled by now, so this
        // only surfaces those problems as a failed job (visible in
        // failed_jobs and the batch's failure count) instead of a log line
        // nobody reads. fail() rather than throwing: a retry would just
        // re-run the whole dataset and hit the same deterministic failures.
        if ($counts['skipped'] > 0 || $withheldClosures > 0) {
            $this->fail(new RuntimeException(
                "rhb:import: {$counts['skipped']} row(s) were skipped and closures were withheld for {$withheldClosures} prefecture list(s) for {$this->bureau->name}/{$this->category->name}; see the error log for details.",
            ));
        }
    }

    /**
     * fail() for the same reason as at the end of handle(). Rows saved so
     * far stay, and nothing has been closed yet.
     */
    private function stopForUnreadableRows(int $count): void
    {
        Log::error('rhb:import: too many unreadable rows, import stopped', [
            'bureau' => $this->bureau->name,
            'category' => $this->category->name,
            'unreadable' => $count,
        ]);

        $this->fail(new RuntimeException(
            "rhb:import: stopped after {$count} unreadable rows for {$this->bureau->name}/{$this->category->name}; see the error log for details.",
        ));
    }

    /**
     * Re-importing an already imported publication (--force) cannot surface
     * real changes -- only differences caused by our own parser or
     * normalizer changes -- so they must not read as openings or closures.
     */
    private function eventOriginFor(RhbDatasetDownload $download, bool $isPrefectureTracked): MedicalFacilityEventOrigin
    {
        // imported_at is still as loaded: this run only sets it afterwards.
        if ($this->force && $download->imported_at !== null) {
            return MedicalFacilityEventOrigin::Reprocessed;
        }

        return $isPrefectureTracked
            ? MedicalFacilityEventOrigin::Detected
            : MedicalFacilityEventOrigin::Baseline;
    }

    private function resolveExpander(): BundleExpanderInterface
    {
        foreach (config()->array('rhb.bureaus') as $meta) {
            if ($meta['bureau'] === $this->bureau) {
                return app($meta['expander']);
            }
        }

        throw new RuntimeException("No configuration found for bureau \"{$this->bureau->name}\".");
    }
}

<?php

namespace App\Services\Rhb\Sync;

use App\Enums\InstitutionType;
use App\Enums\MedicalFacilityEventOrigin;
use App\Enums\MedicalFacilityEventType;
use App\Enums\MedicalFacilityStatus;
use App\Models\MedicalFacility;
use App\Models\MedicalFacilityEvent;
use App\Models\RhbDatasetDownload;
use App\Services\Sync\AttributeDiff;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates one medical_facilities row from an
 * InsuredFacilityRecordMapper output array, and records the corresponding
 * medical_facility_events entry. Does not perform closure detection
 * (FacilityClosureReconciler's job) -- this only ever touches the one row
 * identified by (bureau_code, prefecture_code, institution_type, facility_code).
 *
 * facility_code is only unique within one (prefecture, institution_type)
 * pair, not across a whole bureau -- real Kanto-Shinetsu data confirmed
 * unrelated facilities colliding on the same 7-digit code both across
 * prefectures and, within one prefecture, across institution types (e.g. a
 * medical clinic and an unrelated dental clinic sharing a code), so both
 * must be part of the lookup or distinct facilities silently collapse into
 * one row. The exception is a hospital and a clinic, which share one code
 * series: the same code under the other of the two is the same facility
 * after a change of type (see findBeforeTypeChange()).
 */
final class FacilityUpserter
{
    /**
     * @param  array<string, mixed>  $mappedAttributes
     * @return array{facility: MedicalFacility, outcome: FacilityUpsertOutcome}
     */
    public function upsert(
        array $mappedAttributes,
        RhbDatasetDownload $download,
        MedicalFacilityEventOrigin $origin = MedicalFacilityEventOrigin::Detected,
    ): array {
        $facility = MedicalFacility::where('bureau_code', $mappedAttributes['bureau_code'])
            ->where('prefecture_code', $mappedAttributes['prefecture_code'])
            ->where('institution_type', $mappedAttributes['institution_type'])
            ->where('facility_code', $mappedAttributes['facility_code'])
            ->first()
            ?? $this->findBeforeTypeChange($mappedAttributes, $download);

        if ($facility === null) {
            return $this->create($mappedAttributes, $download, $origin);
        }

        if ($facility->status === MedicalFacilityStatus::Closed) {
            return $this->reopen($facility, $mappedAttributes, $download, $origin);
        }

        return $this->updateIfChanged($facility, $mappedAttributes, $download, $origin);
    }

    /**
     * Finds the facility this row described while it was still listed as a
     * clinic instead of a hospital, or the reverse. Both use the medical
     * score table's codes, so their medical_institution_code is the same and
     * a second row could not be stored anyway.
     *
     * Only a facility last seen in an earlier publication (or in a file the
     * bureau has replaced) qualifies: one code listed under both types at
     * once is a contradiction in the source, and must keep failing rather
     * than flip the facility back and forth on every import.
     *
     * @param  array<string, mixed>  $mappedAttributes
     */
    private function findBeforeTypeChange(array $mappedAttributes, RhbDatasetDownload $download): ?MedicalFacility
    {
        $previousType = match ($mappedAttributes['institution_type']) {
            InstitutionType::Hospital => InstitutionType::Clinic,
            InstitutionType::Clinic => InstitutionType::Hospital,
            default => null,
        };

        if ($previousType === null) {
            return null;
        }

        $facility = MedicalFacility::where('bureau_code', $mappedAttributes['bureau_code'])
            ->where('prefecture_code', $mappedAttributes['prefecture_code'])
            ->where('institution_type', $previousType)
            ->where('facility_code', $mappedAttributes['facility_code'])
            ->first();

        if ($facility?->last_seen_rhb_dataset_download_id === null) {
            return $facility;
        }

        $lastSeen = RhbDatasetDownload::query()
            ->whereKey($facility->last_seen_rhb_dataset_download_id)
            ->first();

        return $lastSeen === null
            || $lastSeen->superseded_at !== null
            || $lastSeen->published_on->toDateString() < $download->published_on->toDateString()
            ? $facility
            : null;
    }

    /**
     * @param  array<string, mixed>  $mappedAttributes
     * @return array{facility: MedicalFacility, outcome: FacilityUpsertOutcome}
     */
    private function create(array $mappedAttributes, RhbDatasetDownload $download, MedicalFacilityEventOrigin $origin): array
    {
        return DB::transaction(function () use ($mappedAttributes, $download, $origin) {
            $facility = MedicalFacility::create([
                ...$mappedAttributes,
                'last_seen_rhb_dataset_download_id' => $download->id,
            ]);

            $this->recordEvent($facility, MedicalFacilityEventType::Created, $origin, $download, [
                'name' => $facility->name,
                'address' => $facility->address,
            ]);

            return ['facility' => $facility, 'outcome' => FacilityUpsertOutcome::Created];
        });
    }

    /**
     * A facility whose status is currently Closed and reappears in a new
     * import gets a fresh Created event, not Updated -- "was this a
     * reopen" is meant to be derived later from the presence of an
     * earlier Removed event for the same facility, rather than needing a
     * dedicated event type or column. Its resulting status is whatever
     * the reappearing data says (Active or Suspended), not forced Active.
     *
     * @param  array<string, mixed>  $mappedAttributes
     * @return array{facility: MedicalFacility, outcome: FacilityUpsertOutcome}
     */
    private function reopen(MedicalFacility $facility, array $mappedAttributes, RhbDatasetDownload $download, MedicalFacilityEventOrigin $origin): array
    {
        $origin = $this->originAgainstPreviousData($facility, $download, $origin);

        return DB::transaction(function () use ($facility, $mappedAttributes, $download, $origin) {
            $facility->fill([
                ...$mappedAttributes,
                'last_seen_rhb_dataset_download_id' => $download->id,
            ]);
            $facility->save();

            $this->recordEvent($facility, MedicalFacilityEventType::Created, $origin, $download, [
                'name' => $facility->name,
                'address' => $facility->address,
            ]);

            return ['facility' => $facility, 'outcome' => FacilityUpsertOutcome::Reopened];
        });
    }

    /**
     * Covers both Active and Suspended facilities -- the Active<->Suspended
     * transition is not a special case, just an ordinary diffed change to
     * the status attribute captured in the Updated event's payload.
     *
     * @param  array<string, mixed>  $mappedAttributes
     * @return array{facility: MedicalFacility, outcome: FacilityUpsertOutcome}
     */
    private function updateIfChanged(MedicalFacility $facility, array $mappedAttributes, RhbDatasetDownload $download, MedicalFacilityEventOrigin $origin): array
    {
        $current = [];

        foreach (array_keys($mappedAttributes) as $key) {
            $current[$key] = $facility->getAttribute($key);
        }

        $changes = AttributeDiff::diff($current, $mappedAttributes);

        if ($changes === []) {
            // Deliberately not fill()-ing the mapped attributes here: MySQL
            // reorders JSON object keys on storage and Eloquent's dirty check
            // compares decoded JSON key-order-sensitively, so doing so would
            // rewrite every unchanged row on every import. Only the
            // watermark moves, and without touching updated_at, which is
            // exposed by the API as "when this facility's data last changed".
            $facility->last_seen_rhb_dataset_download_id = $download->id;
            MedicalFacility::withoutTimestamps(fn () => $facility->save());

            return ['facility' => $facility, 'outcome' => FacilityUpsertOutcome::Unchanged];
        }

        $origin = $this->originAgainstPreviousData($facility, $download, $origin);

        return DB::transaction(function () use ($facility, $mappedAttributes, $download, $changes, $origin) {
            $facility->fill([
                ...$mappedAttributes,
                'last_seen_rhb_dataset_download_id' => $download->id,
            ]);
            $facility->save();

            $this->recordEvent($facility, MedicalFacilityEventType::Updated, $origin, $download, $changes);

            return ['facility' => $facility, 'outcome' => FacilityUpsertOutcome::Updated];
        });
    }

    /**
     * A difference from what this facility already had from the same
     * publication cannot come from the source data, which is the same --
     * only from re-parsing it after a parser or normalizer change. Decided
     * per facility, since the job's run-level view (--force on an imported
     * download) misses publications whose imported_at was never set, e.g.
     * after a run with failed rows. Must run before last_seen moves. A file
     * the bureau replaced (superseded_at) shares its replacement's date but
     * not its data, so differences from it are real changes.
     */
    private function originAgainstPreviousData(
        MedicalFacility $facility,
        RhbDatasetDownload $download,
        MedicalFacilityEventOrigin $origin,
    ): MedicalFacilityEventOrigin {
        if ($facility->last_seen_rhb_dataset_download_id === null) {
            return $origin;
        }

        $previous = RhbDatasetDownload::query()
            ->whereKey($facility->last_seen_rhb_dataset_download_id)
            ->first();

        return $previous !== null
            && $previous->superseded_at === null
            && $previous->published_on->toDateString() === $download->published_on->toDateString()
            ? MedicalFacilityEventOrigin::Reprocessed
            : $origin;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordEvent(
        MedicalFacility $facility,
        MedicalFacilityEventType $type,
        MedicalFacilityEventOrigin $origin,
        RhbDatasetDownload $download,
        array $payload,
    ): void {
        MedicalFacilityEvent::create([
            'medical_facility_id' => $facility->id,
            'event_type' => $type,
            'origin' => $origin,
            'occurred_on' => $download->published_on,
            'payload' => $payload,
            'rhb_dataset_download_id' => $download->id,
        ]);
    }
}

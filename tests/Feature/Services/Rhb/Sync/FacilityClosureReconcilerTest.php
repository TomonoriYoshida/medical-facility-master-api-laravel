<?php

namespace Tests\Feature\Services\Rhb\Sync;

use App\Enums\InstitutionType;
use App\Enums\MedicalFacilityEventType;
use App\Enums\MedicalFacilityStatus;
use App\Models\MedicalFacility;
use App\Models\RhbDatasetDownload;
use App\Services\Rhb\Sync\FacilityClosureReconciler;
use App\Services\Rhb\Sync\MassClosureException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FacilityClosureReconcilerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_facility_not_touched_by_the_current_download_is_closed(): void
    {
        $previousDownload = RhbDatasetDownload::factory()->create();
        $currentDownload = RhbDatasetDownload::factory()->create(['published_on' => '2026-12-01']);

        $facility = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => $previousDownload->id,
        ]);

        $closed = (new FacilityClosureReconciler)->reconcile(InstitutionType::Hospital, '01', $currentDownload);

        $this->assertCount(1, $closed);
        $this->assertSame(MedicalFacilityStatus::Closed, $facility->fresh()->status);

        $this->assertDatabaseHas('medical_facility_events', [
            'medical_facility_id' => $facility->id,
            'event_type' => MedicalFacilityEventType::Removed,
            'occurred_on' => '2026-12-01',
            'rhb_dataset_download_id' => $currentDownload->id,
        ]);
    }

    public function test_a_suspended_facility_not_touched_by_the_current_download_is_also_closed(): void
    {
        $previousDownload = RhbDatasetDownload::factory()->create();
        $currentDownload = RhbDatasetDownload::factory()->create();

        $facility = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Suspended,
            'last_seen_rhb_dataset_download_id' => $previousDownload->id,
        ]);

        (new FacilityClosureReconciler)->reconcile(InstitutionType::Hospital, '01', $currentDownload);

        $this->assertSame(MedicalFacilityStatus::Closed, $facility->fresh()->status);
    }

    public function test_a_facility_with_no_watermark_at_all_is_closed(): void
    {
        $currentDownload = RhbDatasetDownload::factory()->create();

        $facility = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => null,
        ]);

        (new FacilityClosureReconciler)->reconcile(InstitutionType::Hospital, '01', $currentDownload);

        $this->assertSame(MedicalFacilityStatus::Closed, $facility->fresh()->status);
    }

    public function test_a_facility_touched_by_the_current_download_is_left_alone(): void
    {
        $currentDownload = RhbDatasetDownload::factory()->create();

        $facility = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => $currentDownload->id,
        ]);

        $closed = (new FacilityClosureReconciler)->reconcile(InstitutionType::Hospital, '01', $currentDownload);

        $this->assertCount(0, $closed);
        $this->assertSame(MedicalFacilityStatus::Active, $facility->fresh()->status);
        $this->assertSame(0, $facility->events()->count());
    }

    public function test_facilities_of_a_different_institution_type_are_not_affected(): void
    {
        $previousDownload = RhbDatasetDownload::factory()->create();
        $currentDownload = RhbDatasetDownload::factory()->create();

        $clinic = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Clinic,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => $previousDownload->id,
        ]);

        (new FacilityClosureReconciler)->reconcile(InstitutionType::Hospital, '01', $currentDownload);

        $this->assertSame(MedicalFacilityStatus::Active, $clinic->fresh()->status);
    }

    public function test_facilities_of_a_different_prefecture_are_not_affected(): void
    {
        // A single rhb_dataset_downloads row can bundle multiple
        // prefectures (e.g. Tohoku's one file covering 6 prefectures), so
        // the stale-watermark check alone cannot prove a given prefecture
        // was actually supposed to appear in this run -- prefecture_code
        // must additionally scope the query.
        $previousDownload = RhbDatasetDownload::factory()->create();
        $currentDownload = RhbDatasetDownload::factory()->create();

        $otherPrefecture = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '02',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => $previousDownload->id,
        ]);

        (new FacilityClosureReconciler)->reconcile(InstitutionType::Hospital, '01', $currentDownload);

        $this->assertSame(MedicalFacilityStatus::Active, $otherPrefecture->fresh()->status);
    }

    public function test_an_already_closed_facility_is_not_reprocessed(): void
    {
        $previousDownload = RhbDatasetDownload::factory()->create();
        $currentDownload = RhbDatasetDownload::factory()->create();

        $facility = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Closed,
            'last_seen_rhb_dataset_download_id' => $previousDownload->id,
        ]);

        $closed = (new FacilityClosureReconciler)->reconcile(InstitutionType::Hospital, '01', $currentDownload);

        $this->assertCount(0, $closed);
        $this->assertSame(0, $facility->events()->count());
    }

    public function test_nothing_is_closed_when_both_mass_closure_limits_are_exceeded(): void
    {
        config(['rhb.mass_closure' => ['count' => 2, 'ratio' => 0.5]]);
        $currentDownload = RhbDatasetDownload::factory()->create();
        $this->createHospitals(3, RhbDatasetDownload::factory()->create());
        $this->createHospitals(2, $currentDownload);

        try {
            (new FacilityClosureReconciler)->reconcile(InstitutionType::Hospital, '01', $currentDownload);
            $this->fail('Expected a MassClosureException.');
        } catch (MassClosureException $e) {
            $this->assertSame(3, $e->missingCount);
            $this->assertSame(5, $e->openCount);
        }

        $this->assertDatabaseMissing('medical_facilities', ['status' => MedicalFacilityStatus::Closed]);
        $this->assertDatabaseCount('medical_facility_events', 0);
    }

    #[TestWith([2, 0], 'the count is at its limit')]
    #[TestWith([3, 3], 'the ratio is at its limit')]
    public function test_facilities_are_closed_unless_both_mass_closure_limits_are_exceeded(int $missing, int $seen): void
    {
        config(['rhb.mass_closure' => ['count' => 2, 'ratio' => 0.5]]);
        $currentDownload = RhbDatasetDownload::factory()->create();
        $this->createHospitals($missing, RhbDatasetDownload::factory()->create());
        $this->createHospitals($seen, $currentDownload);

        $closed = (new FacilityClosureReconciler)->reconcile(InstitutionType::Hospital, '01', $currentDownload);

        $this->assertCount($missing, $closed);
    }

    public function test_a_mass_closure_is_applied_when_allowed(): void
    {
        config(['rhb.mass_closure' => ['count' => 2, 'ratio' => 0.5]]);
        $this->createHospitals(3, RhbDatasetDownload::factory()->create());

        $closed = (new FacilityClosureReconciler)->reconcile(
            InstitutionType::Hospital,
            '01',
            RhbDatasetDownload::factory()->create(),
            allowMassClosure: true,
        );

        $this->assertCount(3, $closed);
        $this->assertDatabaseCount('medical_facility_events', 3);
    }

    public function test_an_excluded_facility_is_left_alone_even_with_a_stale_watermark(): void
    {
        $previousDownload = RhbDatasetDownload::factory()->create();
        $currentDownload = RhbDatasetDownload::factory()->create();

        $excluded = MedicalFacility::factory()->create([
            'facility_code' => '0111000',
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => $previousDownload->id,
        ]);
        $notExcluded = MedicalFacility::factory()->create([
            'facility_code' => '0111001',
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => $previousDownload->id,
        ]);

        $closed = (new FacilityClosureReconciler)->reconcile(
            InstitutionType::Hospital,
            '01',
            $currentDownload,
            excludedFacilityCodes: ['0111000'],
        );

        $this->assertCount(1, $closed);
        $this->assertSame(MedicalFacilityStatus::Active, $excluded->fresh()->status);
        $this->assertSame(0, $excluded->events()->count());
        $this->assertSame(MedicalFacilityStatus::Closed, $notExcluded->fresh()->status);
    }

    private function createHospitals(int $count, RhbDatasetDownload $lastSeen): void
    {
        MedicalFacility::factory()->count($count)->create([
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => $lastSeen->id,
        ]);
    }
}

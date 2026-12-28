<?php

namespace Tests\Feature\Services\Rhb\Sync;

use App\Enums\DepartmentBaseCategory;
use App\Enums\InstitutionType;
use App\Enums\MedicalFacilityEventOrigin;
use App\Enums\MedicalFacilityEventType;
use App\Enums\MedicalFacilityStatus;
use App\Enums\RhbBureau;
use App\Models\MedicalFacility;
use App\Models\MedicalFacilityEvent;
use App\Models\RhbDatasetDownload;
use App\Services\Rhb\Sync\FacilityUpserter;
use App\Services\Rhb\Sync\FacilityUpsertOutcome;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FacilityUpserterTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_facility_code_creates_the_facility_and_a_created_event(): void
    {
        $download = RhbDatasetDownload::factory()->create(['published_on' => '2026-06-01']);
        $mapped = $this->mappedAttributes(['facility_code' => '0000001', 'name' => '新規病院']);

        $result = (new FacilityUpserter)->upsert($mapped, $download);

        $this->assertSame(FacilityUpsertOutcome::Created, $result['outcome']);
        $this->assertSame('0000001', $result['facility']->facility_code);
        $this->assertSame(MedicalFacilityStatus::Active, $result['facility']->status);
        $this->assertSame($download->id, $result['facility']->last_seen_rhb_dataset_download_id);

        $this->assertDatabaseHas('medical_facility_events', [
            'medical_facility_id' => $result['facility']->id,
            'event_type' => MedicalFacilityEventType::Created,
            'occurred_on' => '2026-06-01',
            'rhb_dataset_download_id' => $download->id,
        ]);
    }

    public function test_a_new_facility_can_be_created_directly_as_suspended(): void
    {
        $download = RhbDatasetDownload::factory()->create();
        $mapped = $this->mappedAttributes(['facility_code' => '0000002', 'status' => MedicalFacilityStatus::Suspended]);

        $result = (new FacilityUpserter)->upsert($mapped, $download);

        $this->assertSame(MedicalFacilityStatus::Suspended, $result['facility']->status);
        $this->assertSame(FacilityUpsertOutcome::Created, $result['outcome']);
    }

    public function test_an_unchanged_active_facility_only_touches_the_watermark_and_records_no_event(): void
    {
        $download1 = RhbDatasetDownload::factory()->create();
        $mapped = $this->mappedAttributes(['facility_code' => '0000003']);
        (new FacilityUpserter)->upsert($mapped, $download1);

        $download2 = RhbDatasetDownload::factory()->create();
        $result = (new FacilityUpserter)->upsert($mapped, $download2);

        $this->assertSame(FacilityUpsertOutcome::Unchanged, $result['outcome']);
        $this->assertSame($download2->id, $result['facility']->fresh()->last_seen_rhb_dataset_download_id);
        $this->assertSame(1, $result['facility']->events()->count());
    }

    public function test_reimporting_an_unchanged_facility_issues_no_update_even_when_mysql_reorders_json_keys(): void
    {
        // MySQL stores {"療養":…,"一般":…} as {"一般":…,"療養":…}.
        $download = RhbDatasetDownload::factory()->create();
        $mapped = $this->mappedAttributes([
            'facility_code' => '0000010',
            'bed_counts' => ['療養' => 206, '一般' => 231],
            'designation_history' => [['reason' => '新規', 'date' => '2023-03-01']],
        ]);
        (new FacilityUpserter)->upsert($mapped, $download);

        DB::enableQueryLog();
        $result = (new FacilityUpserter)->upsert($mapped, $download);

        $this->assertSame(FacilityUpsertOutcome::Unchanged, $result['outcome']);
        $this->assertSame([], array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_starts_with($query['query'], 'update'),
        ));
    }

    public function test_an_unchanged_facility_seen_in_a_new_download_keeps_its_updated_at(): void
    {
        $download1 = RhbDatasetDownload::factory()->create();
        $mapped = $this->mappedAttributes(['facility_code' => '0000011']);
        $facility = (new FacilityUpserter)->upsert($mapped, $download1)['facility'];
        MedicalFacility::whereKey($facility->id)->toBase()->update(['updated_at' => '2026-01-01 00:00:00']);

        $download2 = RhbDatasetDownload::factory()->create();
        (new FacilityUpserter)->upsert($mapped, $download2);

        $facility->refresh();
        $this->assertSame($download2->id, $facility->last_seen_rhb_dataset_download_id);
        $this->assertSame('2026-01-01 00:00:00', $facility->updated_at->toDateTimeString());
    }

    public function test_a_changed_active_facility_updates_and_records_an_updated_event_with_only_the_changed_fields(): void
    {
        $download1 = RhbDatasetDownload::factory()->create();
        $mapped = $this->mappedAttributes(['facility_code' => '0000004', 'name' => '旧名称']);
        (new FacilityUpserter)->upsert($mapped, $download1);

        $download2 = RhbDatasetDownload::factory()->create(['published_on' => '2026-12-01']);
        $updated = $this->mappedAttributes(['facility_code' => '0000004', 'name' => '新名称']);
        $result = (new FacilityUpserter)->upsert($updated, $download2);

        $this->assertSame(FacilityUpsertOutcome::Updated, $result['outcome']);
        $this->assertSame('新名称', $result['facility']->fresh()->name);

        $this->assertDatabaseHas('medical_facility_events', [
            'medical_facility_id' => $result['facility']->id,
            'event_type' => MedicalFacilityEventType::Updated,
            'occurred_on' => '2026-12-01',
        ]);

        $event = $result['facility']->events()->where('event_type', MedicalFacilityEventType::Updated)->sole();
        $this->assertEquals(['name' => ['old' => '旧名称', 'new' => '新名称']], $event->payload);
    }

    public function test_a_change_against_data_from_the_same_publication_is_recorded_as_reprocessed(): void
    {
        // e.g. a parser fix re-imported with --force, or a publication whose
        // earlier import never got imported_at set: either way the source
        // data is the same, so the difference is our own.
        $earlierRun = RhbDatasetDownload::factory()->create(['published_on' => '2026-06-01']);
        $sameDataAgain = RhbDatasetDownload::factory()->create(['published_on' => '2026-06-01']);
        (new FacilityUpserter)->upsert($this->mappedAttributes(['name' => '旧パーサーの結果']), $earlierRun);

        (new FacilityUpserter)->upsert($this->mappedAttributes(['name' => '新パーサーの結果']), $sameDataAgain, MedicalFacilityEventOrigin::Detected);

        $event = MedicalFacilityEvent::where('event_type', MedicalFacilityEventType::Updated)->sole();
        $this->assertSame(MedicalFacilityEventOrigin::Reprocessed, $event->origin);
    }

    public function test_a_change_against_an_earlier_publication_keeps_the_given_origin(): void
    {
        $may = RhbDatasetDownload::factory()->create(['published_on' => '2026-05-01']);
        $june = RhbDatasetDownload::factory()->create(['published_on' => '2026-06-01']);
        (new FacilityUpserter)->upsert($this->mappedAttributes(['name' => '旧名称']), $may);

        (new FacilityUpserter)->upsert($this->mappedAttributes(['name' => '新名称']), $june, MedicalFacilityEventOrigin::Detected);

        $event = MedicalFacilityEvent::where('event_type', MedicalFacilityEventType::Updated)->sole();
        $this->assertSame(MedicalFacilityEventOrigin::Detected, $event->origin);
    }

    public function test_a_closed_facility_that_reappears_is_reopened_with_a_created_event_not_updated(): void
    {
        $download1 = RhbDatasetDownload::factory()->create();
        $mapped = $this->mappedAttributes(['facility_code' => '0000005']);
        $first = (new FacilityUpserter)->upsert($mapped, $download1);
        $first['facility']->update(['status' => MedicalFacilityStatus::Closed]);

        $download2 = RhbDatasetDownload::factory()->create();
        $result = (new FacilityUpserter)->upsert($mapped, $download2);

        $this->assertSame(FacilityUpsertOutcome::Reopened, $result['outcome']);
        $this->assertSame(MedicalFacilityStatus::Active, $result['facility']->fresh()->status);

        $eventTypes = $result['facility']->events()->pluck('event_type')->all();
        $this->assertSame([MedicalFacilityEventType::Created, MedicalFacilityEventType::Created], $eventTypes);
    }

    public function test_a_suspended_active_transition_is_recorded_as_a_plain_updated_event(): void
    {
        $download1 = RhbDatasetDownload::factory()->create();
        $mapped = $this->mappedAttributes(['facility_code' => '0000006', 'status' => MedicalFacilityStatus::Active]);
        (new FacilityUpserter)->upsert($mapped, $download1);

        $download2 = RhbDatasetDownload::factory()->create();
        $suspended = $this->mappedAttributes(['facility_code' => '0000006', 'status' => MedicalFacilityStatus::Suspended]);
        $result = (new FacilityUpserter)->upsert($suspended, $download2);

        $this->assertSame(FacilityUpsertOutcome::Updated, $result['outcome']);
        $this->assertSame(MedicalFacilityStatus::Suspended, $result['facility']->fresh()->status);
    }

    public function test_department_categories_alone_do_not_trigger_a_false_updated_event(): void
    {
        // Regression test at the Feature level (real AsEnumCollection cast
        // round-trip), mirroring AttributeDiffTest's unit-level coverage
        // of the same bug.
        $download1 = RhbDatasetDownload::factory()->create();
        $mapped = $this->mappedAttributes([
            'facility_code' => '0000007',
            'department_categories' => [DepartmentBaseCategory::InternalMedicine, DepartmentBaseCategory::Surgery],
        ]);
        (new FacilityUpserter)->upsert($mapped, $download1);

        $download2 = RhbDatasetDownload::factory()->create();
        $result = (new FacilityUpserter)->upsert($mapped, $download2);

        $this->assertSame(FacilityUpsertOutcome::Unchanged, $result['outcome']);
    }

    public function test_the_same_facility_code_in_different_prefectures_creates_two_separate_facilities(): void
    {
        // Regression test: real Kanto-Shinetsu data confirmed facility_code
        // is only unique within one prefecture, not across a whole bureau
        // (e.g. code "0110056" is both an unrelated Ibaraki hospital and a
        // Kanagawa clinic) -- without prefecture_code in the lookup, the
        // second upsert would silently overwrite the first as an "Updated"
        // on the same row instead of creating a distinct facility.
        $download = RhbDatasetDownload::factory()->create();
        $ibaraki = $this->mappedAttributes(['facility_code' => '0110056', 'prefecture_code' => '08', 'name' => '水戸赤十字病院']);
        $kanagawa = $this->mappedAttributes(['facility_code' => '0110056', 'prefecture_code' => '14', 'name' => '鶴見皮ふ科泌尿器科']);

        $first = (new FacilityUpserter)->upsert($ibaraki, $download);
        $second = (new FacilityUpserter)->upsert($kanagawa, $download);

        $this->assertSame(FacilityUpsertOutcome::Created, $first['outcome']);
        $this->assertSame(FacilityUpsertOutcome::Created, $second['outcome']);
        $this->assertNotSame($first['facility']->id, $second['facility']->id);
        $this->assertSame('水戸赤十字病院', $first['facility']->fresh()->name);
        $this->assertSame('鶴見皮ふ科泌尿器科', $second['facility']->fresh()->name);
    }

    public function test_the_same_facility_code_in_the_same_prefecture_but_different_institution_types_creates_two_separate_facilities(): void
    {
        // Regression test: real Kanto-Shinetsu data confirmed facility_code
        // is only unique within one (prefecture, institution_type) pair --
        // a real Saitama medical clinic and an unrelated Saitama dental
        // clinic shared the same 7-digit code (verified against the real
        // Medical/Dental source files) -- without institution_type in the
        // lookup, importing Dental after Medical silently overwrote the
        // medical clinic's row instead of creating a distinct facility.
        $download = RhbDatasetDownload::factory()->create();
        $medical = $this->mappedAttributes([
            'facility_code' => '0303164', 'prefecture_code' => '11',
            'institution_type' => InstitutionType::Clinic, 'name' => '大原医院',
        ]);
        $dental = $this->mappedAttributes([
            'facility_code' => '0303164', 'prefecture_code' => '11',
            'institution_type' => InstitutionType::DentalClinic, 'name' => '岡野歯科医院',
        ]);

        $first = (new FacilityUpserter)->upsert($medical, $download);
        $second = (new FacilityUpserter)->upsert($dental, $download);

        $this->assertSame(FacilityUpsertOutcome::Created, $first['outcome']);
        $this->assertSame(FacilityUpsertOutcome::Created, $second['outcome']);
        $this->assertNotSame($first['facility']->id, $second['facility']->id);
        $this->assertSame('大原医院', $first['facility']->fresh()->name);
        $this->assertSame('岡野歯科医院', $second['facility']->fresh()->name);
    }

    #[TestWith([InstitutionType::Hospital, InstitutionType::Clinic])]
    #[TestWith([InstitutionType::Clinic, InstitutionType::Hospital])]
    public function test_a_change_between_hospital_and_clinic_updates_the_same_facility(InstitutionType $from, InstitutionType $to): void
    {
        $facility = $this->upsertPublishedOn('2026-10-01', $from)['facility'];

        $result = $this->upsertPublishedOn('2026-11-01', $to);

        $this->assertSame(FacilityUpsertOutcome::Updated, $result['outcome']);
        $this->assertSame($facility->id, $result['facility']->id);
        $this->assertSame($to, $facility->fresh()->institution_type);
        $this->assertDatabaseCount('medical_facilities', 1);

        $event = $facility->events()->where('event_type', MedicalFacilityEventType::Updated)->sole();
        $this->assertSame(MedicalFacilityEventOrigin::Detected, $event->origin);
        $this->assertEquals(['institution_type' => ['old' => $from->value, 'new' => $to->value]], $event->payload);
    }

    public function test_a_facility_closed_under_its_previous_type_is_reopened_under_the_new_one(): void
    {
        // Regression test: a real Sendai clinic was listed as a hospital in
        // its first month, closed the month after, and could never be
        // stored again (duplicate medical_institution_code).
        $facility = $this->upsertPublishedOn('2026-10-01', InstitutionType::Hospital)['facility'];
        $facility->update(['status' => MedicalFacilityStatus::Closed]);

        $result = $this->upsertPublishedOn('2026-12-01', InstitutionType::Clinic);

        $this->assertSame(FacilityUpsertOutcome::Reopened, $result['outcome']);
        $facility->refresh();
        $this->assertSame(MedicalFacilityStatus::Active, $facility->status);
        $this->assertSame(InstitutionType::Clinic, $facility->institution_type);
    }

    public function test_a_type_corrected_in_a_replaced_file_of_the_same_date_updates_the_facility(): void
    {
        $facility = $this->upsertPublishedOn('2026-10-01', InstitutionType::Hospital)['facility'];
        RhbDatasetDownload::query()->update(['superseded_at' => now()]);

        $this->upsertPublishedOn('2026-10-01', InstitutionType::Clinic);

        $this->assertSame(InstitutionType::Clinic, $facility->fresh()->institution_type);
    }

    public function test_a_code_listed_as_both_hospital_and_clinic_in_one_publication_is_rejected(): void
    {
        $facility = $this->upsertPublishedOn('2026-10-01', InstitutionType::Hospital)['facility'];

        try {
            $this->upsertPublishedOn('2026-10-01', InstitutionType::Clinic);
            $this->fail('Expected a UniqueConstraintViolationException.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(InstitutionType::Hospital, $facility->fresh()->institution_type);
        }
    }

    public function test_designated_on_alone_does_not_trigger_a_false_updated_event(): void
    {
        // Regression test at the Feature level (real `date`-cast Carbon
        // round-trip), mirroring AttributeDiffTest's unit-level coverage.
        $download1 = RhbDatasetDownload::factory()->create();
        $mapped = $this->mappedAttributes(['facility_code' => '0000008', 'designated_on' => '2010-04-01']);
        (new FacilityUpserter)->upsert($mapped, $download1);

        $download2 = RhbDatasetDownload::factory()->create();
        $result = (new FacilityUpserter)->upsert($mapped, $download2);

        $this->assertSame(FacilityUpsertOutcome::Unchanged, $result['outcome']);
    }

    /**
     * @return array{facility: MedicalFacility, outcome: FacilityUpsertOutcome}
     */
    private function upsertPublishedOn(string $publishedOn, InstitutionType $institutionType): array
    {
        return (new FacilityUpserter)->upsert(
            $this->mappedAttributes(['facility_code' => '0000012', 'institution_type' => $institutionType]),
            RhbDatasetDownload::factory()->create(['published_on' => $publishedOn]),
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function mappedAttributes(array $overrides = []): array
    {
        return array_merge([
            'facility_code' => '0000000',
            'bureau_code' => RhbBureau::Hokkaido,
            'institution_type' => InstitutionType::Hospital,
            'status' => MedicalFacilityStatus::Active,
            'name' => 'テスト病院',
            'prefecture_code' => '01',
            'postal_code' => '060-0000',
            'address' => '札幌市中央区',
            'phone_number' => '011-000-0000',
            'founder_name' => 'テスト法人',
            'administrator_name' => 'テスト太郎',
            'designated_on' => '1990-01-01',
            'designation_history' => [],
            'bed_counts' => ['一般' => 100],
            'department_categories' => [DepartmentBaseCategory::InternalMedicine],
        ], $overrides);
    }
}

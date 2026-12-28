<?php

namespace Tests\Feature\Jobs;

use App\Enums\InstitutionType;
use App\Enums\MedicalFacilityEventOrigin;
use App\Enums\MedicalFacilityEventType;
use App\Enums\MedicalFacilityStatus;
use App\Enums\RhbBureau;
use App\Enums\RhbCategory;
use App\Jobs\ImportRhbFacilityListJob;
use App\Models\MedicalFacility;
use App\Models\MedicalFacilityEvent;
use App\Models\RhbDatasetDownload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsXlsxFixture;
use Tests\TestCase;

class ImportRhbFacilityListJobTest extends TestCase
{
    use BuildsXlsxFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->cleanUpXlsxFixtures();

        parent::tearDown();
    }

    public function test_it_creates_facilities_from_the_downloaded_xlsx(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', '病院B'),
        ]);

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertDatabaseCount('medical_facilities', 2);
        $this->assertDatabaseHas('medical_facilities', [
            'facility_code' => '0111000',
            'institution_type' => InstitutionType::Hospital,
            'status' => MedicalFacilityStatus::Active,
        ]);
    }

    public function test_it_closes_a_facility_not_touched_by_this_run(): void
    {
        // The "previous" download shares the same filename as the current
        // one (Hokkaido's document IDs are stable across monthly updates)
        // but an earlier published_on -- allFor() must treat only the
        // later-published row as current.
        $previousDownload = RhbDatasetDownload::factory()->create([
            'bureau_code' => RhbBureau::Hokkaido,
            'category' => RhbCategory::Medical,
            'filename' => 'hospital.xlsx',
            'published_on' => '2026-05-01',
        ]);
        $staleFacility = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Hospital,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => $previousDownload->id,
        ]);

        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0119999', '新しい病院'),
        ], filename: 'hospital.xlsx', publishedOn: '2026-06-01');

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertSame(MedicalFacilityStatus::Closed, $staleFacility->fresh()->status);
    }

    public function test_a_previous_months_file_with_a_different_filename_is_not_reimported(): void
    {
        // Kanto-Shinetsu/Tohoku embed the month in the filename
        // ("..._r{YYMM}..."), so last month's download does not share a
        // filename with this month's -- it must still be treated as stale.
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ], filename: 'shitei_ika_r0805.xlsx', publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A改'),
            $this->hospitalRow('2', '0111001', '新規病院'),
        ], filename: 'shitei_ika_r0806.xlsx', publishedOn: '2026-06-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertDatabaseHas('medical_facilities', [
            'facility_code' => '0111000',
            'name' => '病院A改',
        ]);
        $this->assertDatabaseHas('medical_facilities', [
            'facility_code' => '0111001',
            'status' => MedicalFacilityStatus::Active,
        ]);
    }

    public function test_a_superseded_file_of_the_same_published_date_is_not_imported(): void
    {
        // A file the bureau replaced keeps the page's date ("shitei_ika_r0810.zip"
        // → "shitei_ika_r0810-1.zip"); only the replacement is current.
        $replaced = $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', '訂正で消えた病院'),
        ], filename: 'shitei_ika_r0810.xlsx', publishedOn: '2026-10-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $replaced->update(['superseded_at' => now()]);
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A（訂正）'),
        ], filename: 'shitei_ika_r0810-1.xlsx', publishedOn: '2026-10-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111000', 'name' => '病院A（訂正）']);
        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111001', 'status' => MedicalFacilityStatus::Closed]);

        // Same date, different data: the correction is a real change, not
        // the re-parsing of one publication.
        $event = MedicalFacilityEvent::where('event_type', MedicalFacilityEventType::Updated)->sole();
        $this->assertSame(MedicalFacilityEventOrigin::Detected, $event->origin);
    }

    public function test_a_clean_run_marks_every_current_download_as_imported(): void
    {
        $hospital = $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ], filename: 'hospital.xlsx');
        $clinic = $this->seedDownload(RhbCategory::Medical, [
            $this->clinicRow('1', '0121000', '診療所A'),
        ], filename: 'clinic.xlsx');

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertNotNull($hospital->fresh()->imported_at);
        $this->assertNotNull($clinic->fresh()->imported_at);
    }

    public function test_it_skips_when_every_current_download_is_already_imported(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ])->update(['imported_at' => now()]);

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertDatabaseCount('medical_facilities', 0);
    }

    public function test_it_reimports_when_only_some_current_downloads_are_imported(): void
    {
        // e.g. the clinic file failed to download yesterday and arrived
        // today with the same published_on as the already-imported one.
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ], filename: 'hospital.xlsx')->update(['imported_at' => now()]);
        $this->seedDownload(RhbCategory::Medical, [
            $this->clinicRow('1', '0121000', '診療所A'),
        ], filename: 'clinic.xlsx');

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111000']);
        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0121000']);
    }

    public function test_force_reimports_an_already_imported_download(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ])->update(['imported_at' => now()]);

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical, force: true);

        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111000']);
    }

    public function test_events_from_the_first_publication_are_recorded_as_baseline(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ]);

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $event = MedicalFacilityEvent::sole();
        $this->assertSame(MedicalFacilityEventType::Created, $event->event_type);
        $this->assertSame(MedicalFacilityEventOrigin::Baseline, $event->origin);
    }

    public function test_rows_of_a_prefecture_outside_the_scope_are_not_imported(): void
    {
        config(['rhb.scope.prefectures' => ['02']]);
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ]);

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertDatabaseCount('medical_facilities', 0);
    }

    public function test_a_prefecture_added_to_the_scope_later_starts_as_baseline_not_as_openings(): void
    {
        // The bureau's earlier publication was already processed while this
        // prefecture was out of scope, so none of its facilities exist yet.
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ], filename: 'r0805.xlsx', publishedOn: '2026-05-01')->update(['imported_at' => now()]);
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ], filename: 'r0806.xlsx', publishedOn: '2026-06-01');

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $event = MedicalFacilityEvent::sole();
        $this->assertSame(MedicalFacilityEventType::Created, $event->event_type);
        $this->assertSame(MedicalFacilityEventOrigin::Baseline, $event->origin);
    }

    public function test_changes_between_publications_are_recorded_as_detected(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', '病院B'),
        ], filename: 'r0805.xlsx', publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $june = $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A改'),
            $this->hospitalRow('2', '0111002', '新規病院'),
        ], filename: 'r0806.xlsx', publishedOn: '2026-06-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $juneEvents = MedicalFacilityEvent::where('rhb_dataset_download_id', $june->id)->get();
        $this->assertEqualsCanonicalizing(
            [MedicalFacilityEventType::Updated, MedicalFacilityEventType::Created, MedicalFacilityEventType::Removed],
            $juneEvents->pluck('event_type')->all(),
        );
        $this->assertTrue($juneEvents->every(fn (MedicalFacilityEvent $event): bool => $event->origin === MedicalFacilityEventOrigin::Detected));
    }

    public function test_changes_from_force_reimporting_an_imported_publication_are_recorded_as_reprocessed(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ]);
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        // Stands in for a parser change: the stored value no longer matches
        // what re-parsing the unchanged file produces.
        MedicalFacility::where('facility_code', '0111000')->update(['name' => '旧パーサーの病院名']);

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical, force: true);

        $event = MedicalFacilityEvent::where('event_type', MedicalFacilityEventType::Updated)->sole();
        $this->assertSame(MedicalFacilityEventOrigin::Reprocessed, $event->origin);
    }

    public function test_force_on_a_publication_not_yet_imported_still_records_detected_changes(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ], filename: 'r0805.xlsx', publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A改'),
        ], filename: 'r0806.xlsx', publishedOn: '2026-06-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical, force: true);

        $event = MedicalFacilityEvent::where('event_type', MedicalFacilityEventType::Updated)->sole();
        $this->assertSame(MedicalFacilityEventOrigin::Detected, $event->origin);
    }

    public function test_a_run_with_skipped_rows_leaves_the_download_unimported_so_it_is_retried(): void
    {
        $download = $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', str_repeat('あ', 300)),
        ]);

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertNull($download->fresh()->imported_at);
    }

    public function test_the_database_queue_retry_after_exceeds_the_job_timeout(): void
    {
        $timeout = (new ImportRhbFacilityListJob(RhbBureau::Hokkaido, RhbCategory::Medical))->timeout;

        $this->assertGreaterThan($timeout, config('queue.connections.database.retry_after'));

        // The config file's own default must hold too, for environments
        // that never set DB_QUEUE_RETRY_AFTER.
        $original = getenv('DB_QUEUE_RETRY_AFTER');
        putenv('DB_QUEUE_RETRY_AFTER');
        unset($_ENV['DB_QUEUE_RETRY_AFTER'], $_SERVER['DB_QUEUE_RETRY_AFTER']);

        try {
            $default = (require config_path('queue.php'))['connections']['database']['retry_after'];
        } finally {
            if ($original !== false) {
                putenv("DB_QUEUE_RETRY_AFTER={$original}");
                $_ENV['DB_QUEUE_RETRY_AFTER'] = $_SERVER['DB_QUEUE_RETRY_AFTER'] = $original;
            }
        }

        $this->assertGreaterThan($timeout, $default);
    }

    public function test_it_does_nothing_when_no_download_is_recorded(): void
    {
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertDatabaseCount('medical_facilities', 0);
    }

    public function test_a_malformed_row_does_not_prevent_the_rest_from_being_imported(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', str_repeat('あ', 300)),
            $this->hospitalRow('3', '0111002', '病院C'),
        ]);

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111000']);
        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111002']);
        $this->assertDatabaseMissing('medical_facilities', ['facility_code' => '0111001']);
    }

    public function test_the_job_is_marked_failed_when_any_row_fails_to_upsert(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', str_repeat('あ', 300)),
        ]);

        $job = (new ImportRhbFacilityListJob(RhbBureau::Hokkaido, RhbCategory::Medical))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertFailed();
        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111000']);
    }

    public function test_the_job_is_not_marked_failed_when_every_row_is_upserted(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ]);

        $job = (new ImportRhbFacilityListJob(RhbBureau::Hokkaido, RhbCategory::Medical))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertNotFailed();
    }

    public function test_a_facility_whose_type_changed_is_neither_closed_nor_skipped(): void
    {
        $this->seedDownload(RhbCategory::Medical, [$this->hospitalRow('1', '0111000', '医院A')], publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $download = $this->seedDownload(RhbCategory::Medical, [$this->clinicRow('1', '0111000', '医院A')]);
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $facility = MedicalFacility::sole();
        $this->assertSame(InstitutionType::Clinic, $facility->institution_type);
        $this->assertSame(MedicalFacilityStatus::Active, $facility->status);
        $this->assertNotNull($download->fresh()->imported_at);
    }

    public function test_a_truncated_file_closes_nothing_and_leaves_the_dataset_unimported(): void
    {
        $rows = array_map(
            fn (int $i): array => $this->hospitalRow((string) $i, sprintf('0111%03d', $i), "病院{$i}"),
            range(1, 20),
        );
        $this->seedDownload(RhbCategory::Medical, $rows, filename: 'hospital.xlsx', publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        // The clinic list of the same run is complete: its closure still applies.
        $closedClinic = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Clinic,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
        ]);
        $this->seedDownload(RhbCategory::Medical, [$this->clinicRow('1', '0112000', 'クリニックA')], filename: 'clinic.xlsx');
        $truncated = $this->seedDownload(RhbCategory::Medical, [
            ...array_slice($rows, 0, 4),
            $this->hospitalRow('21', '0111021', '新しい病院'),
        ], filename: 'hospital.xlsx');

        $job = (new ImportRhbFacilityListJob(RhbBureau::Hokkaido, RhbCategory::Medical))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertFailed();
        $this->assertNull($truncated->fresh()->imported_at);
        $this->assertSame(21, MedicalFacility::where('institution_type', InstitutionType::Hospital)->where('status', MedicalFacilityStatus::Active)->count());
        $this->assertSame(MedicalFacilityStatus::Closed, $closedClinic->fresh()->status);

        // Once the file has been confirmed to be right, the closures are recorded as real ones.
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical, allowMassClosure: true);

        $this->assertNotNull($truncated->fresh()->imported_at);
        $this->assertSame(16, MedicalFacility::where('institution_type', InstitutionType::Hospital)->where('status', MedicalFacilityStatus::Closed)->count());
        $this->assertSame(17, MedicalFacilityEvent::where('event_type', MedicalFacilityEventType::Removed)->where('origin', MedicalFacilityEventOrigin::Detected)->count());
    }

    public function test_an_existing_facility_whose_row_fails_to_upsert_is_not_closed(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', '病院B'),
            $this->hospitalRow('3', '0111002', '病院C'),
        ], filename: 'hospital.xlsx', publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        // 病院A is still listed but its row now fails to upsert; 病院C is
        // genuinely gone and must still be closed.
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', str_repeat('あ', 300)),
            $this->hospitalRow('2', '0111001', '病院B'),
        ], filename: 'hospital.xlsx', publishedOn: '2026-06-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $failed = MedicalFacility::where('facility_code', '0111000')->first();
        $this->assertSame(MedicalFacilityStatus::Active, $failed->status);
        $this->assertSame('病院A', $failed->name);
        $this->assertFalse($failed->events()->where('event_type', MedicalFacilityEventType::Removed)->exists());

        $this->assertDatabaseHas('medical_facilities', [
            'facility_code' => '0111002',
            'status' => MedicalFacilityStatus::Closed,
        ]);
    }

    public function test_a_row_that_cannot_be_read_is_skipped_without_closing_its_facility(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', '病院B'),
            $this->hospitalRow('3', '0111002', '消えた病院'),
        ], publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $download = $this->seedDownload(RhbCategory::Medical, [
            [3 => '住所の誤記'] + $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', '病院B改'),
        ]);
        $job = (new ImportRhbFacilityListJob(RhbBureau::Hokkaido, RhbCategory::Medical))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertFailed();
        $this->assertNull($download->fresh()->imported_at);
        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111000', 'status' => MedicalFacilityStatus::Active]);
        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111001', 'name' => '病院B改']);
        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111002', 'status' => MedicalFacilityStatus::Closed]);
    }

    /**
     * @param  array<int, string>  $brokenCells
     */
    #[DataProvider('brokenRowsOfAFacilityWhoseTypeChanged')]
    public function test_a_skipped_row_protects_its_facility_under_the_type_it_had_before(array $brokenCells): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '医院A'),
            $this->hospitalRow('2', '0111001', '病院B'),
        ], publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->seedDownload(RhbCategory::Medical, [
            $brokenCells + $this->clinicRow('1', '0111000', '医院A'),
            $this->hospitalRow('2', '0111001', '病院B'),
        ]);
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertSame(MedicalFacilityStatus::Active, MedicalFacility::where('facility_code', '0111000')->sole()->status);
    }

    /**
     * @return array<string, array{array<int, string>}>
     */
    public static function brokenRowsOfAFacilityWhoseTypeChanged(): array
    {
        return [
            'unreadable address' => [[3 => '住所の誤記']],
            'unreadable institution type' => [[9 => '']],
            'name too long to save' => [[2 => str_repeat('あ', 300)]],
        ];
    }

    public function test_a_row_without_a_readable_code_withholds_the_closures_of_its_prefecture(): void
    {
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', '病院B'),
        ], publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $download = $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '不明', '病院A'),
            $this->hospitalRow('2', '0111002', '新しい病院'),
        ]);
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertNull($download->fresh()->imported_at);
        $this->assertSame(3, MedicalFacility::where('status', MedicalFacilityStatus::Active)->count());

        // The bureau's corrected file settles it.
        $download->update(['superseded_at' => now()]);
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111002', '新しい病院'),
        ], filename: 'corrected.xlsx');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertSame('0111001', MedicalFacility::where('status', MedicalFacilityStatus::Closed)->sole()->facility_code);
    }

    public function test_too_many_unreadable_rows_stop_the_import_before_closing_anything(): void
    {
        config(['rhb.max_unreadable_rows' => 2]);
        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            $this->hospitalRow('2', '0111001', '消えた病院'),
        ], publishedOn: '2026-05-01');
        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $download = $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
            ...array_map(
                fn (int $i): array => [3 => '住所の誤記'] + $this->hospitalRow((string) $i, "011200{$i}", "病院{$i}"),
                range(2, 4),
            ),
            $this->hospitalRow('5', '0112005', '読まれない病院'),
        ]);
        $job = (new ImportRhbFacilityListJob(RhbBureau::Hokkaido, RhbCategory::Medical))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertFailed();
        $this->assertNull($download->fresh()->imported_at);
        $this->assertDatabaseMissing('medical_facilities', ['facility_code' => '0112005']);
        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111001', 'status' => MedicalFacilityStatus::Active]);
    }

    public function test_hospital_and_clinic_files_under_the_same_medical_category_are_both_processed_and_reconciled_separately(): void
    {
        // Hokkaido publishes hospital and clinic data as two separate
        // files, both RhbCategory::Medical. Both must be processed by the
        // same job invocation, and closure reconciliation must run
        // separately per institution type against each file's own
        // download -- otherwise processing the hospital file alone would
        // incorrectly close every clinic (they were never in that file).
        $previousClinicDownload = RhbDatasetDownload::factory()->create([
            'bureau_code' => RhbBureau::Hokkaido,
            'category' => RhbCategory::Medical,
            'filename' => 'clinic.xlsx',
            'published_on' => '2026-05-01',
        ]);
        $staleClinic = MedicalFacility::factory()->create([
            'institution_type' => InstitutionType::Clinic,
            'prefecture_code' => '01',
            'status' => MedicalFacilityStatus::Active,
            'last_seen_rhb_dataset_download_id' => $previousClinicDownload->id,
        ]);

        $this->seedDownload(RhbCategory::Medical, [
            $this->hospitalRow('1', '0111000', '病院A'),
        ], filename: 'hospital.xlsx', publishedOn: '2026-06-01');

        $this->seedDownload(RhbCategory::Medical, [
            $this->clinicRow('1', '0112000', 'クリニックA'),
        ], filename: 'clinic.xlsx', publishedOn: '2026-06-01');

        ImportRhbFacilityListJob::dispatch(RhbBureau::Hokkaido, RhbCategory::Medical);

        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0111000', 'institution_type' => InstitutionType::Hospital]);
        $this->assertDatabaseHas('medical_facilities', ['facility_code' => '0112000', 'institution_type' => InstitutionType::Clinic]);

        // The stale clinic (from a previous, different clinic download)
        // must be closed by the reconciliation pass for its own file.
        $this->assertSame(MedicalFacilityStatus::Closed, $staleClinic->fresh()->status);
    }

    /**
     * @return array<int, string>
     */
    private function hospitalRow(string $serial, string $code, string $name): array
    {
        return $this->buildRow($serial, $code, $name, '病院');
    }

    /**
     * @return array<int, string>
     */
    private function clinicRow(string $serial, string $code, string $name): array
    {
        return $this->buildRow($serial, $code, $name, '診療所');
    }

    /**
     * @return array<int, string>
     */
    private function buildRow(string $serial, string $code, string $name, string $typeLabel): array
    {
        return [
            0 => $serial,
            1 => $code,
            2 => $name,
            3 => '〒060－0000札幌市中央区',
            4 => '011-000-0000',
            5 => '開設者',
            6 => '管理者',
            7 => '昭50. 1. 1',
            8 => '内',
            9 => $typeLabel,
        ];
    }

    /**
     * @param  list<array<int, string>>  $rows
     */
    private function seedDownload(RhbCategory $category, array $rows, string $filename = 'test.xlsx', string $publishedOn = '2026-06-01'): RhbDatasetDownload
    {
        $tempPath = $this->createXlsx([['header'], ...$rows]);
        $localPath = "rhb/hokkaido/medical/{$filename}";

        Storage::disk('local')->put($localPath, file_get_contents($tempPath));

        return RhbDatasetDownload::factory()->create([
            'bureau_code' => RhbBureau::Hokkaido,
            'category' => $category,
            'prefecture_codes' => ['01'],
            'filename' => $filename,
            'local_path' => $localPath,
            'published_on' => $publishedOn,
        ]);
    }
}

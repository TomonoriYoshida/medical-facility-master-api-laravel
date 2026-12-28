<?php

namespace Tests\Feature\Console;

use App\Enums\InstitutionType;
use App\Enums\RhbBureau;
use App\Enums\RhbCategory;
use App\Jobs\ImportRhbFacilityListJob;
use App\Models\RhbDatasetDownload;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsXlsxFixture;
use Tests\TestCase;

class ImportRhbDatasetsTest extends TestCase
{
    use BuildsXlsxFixture;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->cleanUpXlsxFixtures();

        parent::tearDown();
    }

    public function test_it_batches_one_job_per_category_for_every_configured_bureau_when_unfiltered(): void
    {
        Bus::fake();

        $this->artisan('rhb:import')->assertExitCode(0);

        // Asserted against config('rhb.bureaus') itself (not a hardcoded
        // count) so this test doesn't need updating every time a later
        // phase adds another bureau.
        $expectedBureaus = collect(config('rhb.bureaus'))->pluck('bureau')->all();

        Bus::assertBatched(function (PendingBatch $batch) use ($expectedBureaus): bool {
            $bureausSeen = $batch->jobs->map(fn (ImportRhbFacilityListJob $job) => $job->bureau)->unique()->values()->all();

            return $batch->jobs->count() === count($expectedBureaus) * 3
                && $batch->jobs->every(fn ($job) => $job instanceof ImportRhbFacilityListJob)
                && $bureausSeen === $expectedBureaus;
        });
    }

    public function test_a_single_filtered_bureau_batches_exactly_one_job_per_category(): void
    {
        Bus::fake();

        $this->artisan('rhb:import', ['--bureau' => ['hokkaido']])->assertExitCode(0);

        Bus::assertBatched(function (PendingBatch $batch): bool {
            $categories = $batch->jobs->map(fn (ImportRhbFacilityListJob $job) => $job->category);

            return $batch->jobs->count() === 3
                && $batch->jobs->every(fn ($job) => $job instanceof ImportRhbFacilityListJob && $job->bureau === RhbBureau::Hokkaido)
                && $categories->contains(RhbCategory::Medical)
                && $categories->contains(RhbCategory::Dental)
                && $categories->contains(RhbCategory::Pharmacy);
        });
    }

    public function test_only_scoped_bureaus_and_categories_are_batched(): void
    {
        Bus::fake();
        config(['rhb.scope.prefectures' => ['02', '39'], 'rhb.scope.categories' => ['dental']]);

        $this->artisan('rhb:import')->assertExitCode(0);

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->count() === 2
            && $batch->jobs->every(fn (ImportRhbFacilityListJob $job): bool => $job->category === RhbCategory::Dental)
            && $batch->jobs->map(fn (ImportRhbFacilityListJob $job) => $job->bureau)->all() === [RhbBureau::Tohoku, RhbBureau::Shikoku]);
    }

    public function test_a_bureau_outside_the_scope_is_rejected(): void
    {
        Bus::fake();
        config(['rhb.scope.prefectures' => ['02']]);

        $this->artisan('rhb:import', ['--bureau' => ['hokkaido']])->assertExitCode(1);

        Bus::assertNothingBatched();
    }

    public function test_the_bureau_option_limits_the_batch(): void
    {
        Bus::fake();

        $this->artisan('rhb:import', ['--bureau' => ['hokkaido']])->assertExitCode(0);

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->count() === 3);
    }

    public function test_the_force_option_is_passed_to_every_job(): void
    {
        Bus::fake();

        $this->artisan('rhb:import', ['--bureau' => ['hokkaido'], '--force' => true])->assertExitCode(0);

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->every(fn (ImportRhbFacilityListJob $job): bool => $job->force));
    }

    public function test_jobs_are_not_forced_by_default(): void
    {
        Bus::fake();

        $this->artisan('rhb:import', ['--bureau' => ['hokkaido']])->assertExitCode(0);

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->every(fn (ImportRhbFacilityListJob $job): bool => ! $job->force));
    }

    public function test_mass_closures_are_allowed_only_when_asked_for(): void
    {
        Bus::fake();

        $this->artisan('rhb:import', ['--bureau' => ['hokkaido']])->assertExitCode(0);
        $this->artisan('rhb:import', ['--bureau' => ['hokkaido'], '--allow-mass-closure' => true])->assertExitCode(0);

        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->every(fn (ImportRhbFacilityListJob $job): bool => ! $job->allowMassClosure));
        Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->every(fn (ImportRhbFacilityListJob $job): bool => $job->allowMassClosure));
    }

    public function test_allowing_mass_closures_requires_a_bureau(): void
    {
        Bus::fake();

        $this->artisan('rhb:import', ['--allow-mass-closure' => true])->assertExitCode(1);

        Bus::assertNothingBatched();
    }

    public function test_an_unknown_bureau_key_is_rejected(): void
    {
        $this->artisan('rhb:import', ['--bureau' => ['unknown']])->assertExitCode(1);
    }

    public function test_it_imports_end_to_end_with_the_wait_flag(): void
    {
        Storage::fake('local');

        $path = $this->createXlsx([
            ['header'],
            [
                '1', '01,1248,9', '医療法人　愛全病院',
                '〒005－0813札幌市南区川沿１３条２丁目１番３８号', '011-571-5670',
                '医療法人　愛全会', '山田　太郎', '昭47. 3. 1', "療養\u{3000}\u{3000} 206", '病院',
            ],
        ]);
        $localPath = 'rhb/hokkaido/medical/hospital.xlsx';
        Storage::disk('local')->put($localPath, file_get_contents($path));

        RhbDatasetDownload::factory()->create([
            'bureau_code' => RhbBureau::Hokkaido,
            'category' => RhbCategory::Medical,
            'prefecture_codes' => ['01'],
            'filename' => 'hospital.xlsx',
            'local_path' => $localPath,
        ]);

        $this->artisan('rhb:import', ['--wait' => true])
            ->doesntExpectOutputToContain('WARN')
            ->assertExitCode(0);

        $this->assertDatabaseHas('medical_facilities', [
            'facility_code' => '0112489',
            'institution_type' => InstitutionType::Hospital,
        ]);
    }

    public function test_the_wait_flag_returns_failure_instead_of_hanging_when_a_job_fails(): void
    {
        Storage::fake('local');

        $path = $this->createXlsx([
            ['header'],
            [
                '1', '01,1248,9', str_repeat('あ', 300),
                '〒005－0813札幌市南区川沿１３条２丁目１番３８号', '011-571-5670',
                '医療法人　愛全会', '山田　太郎', '昭47. 3. 1', "療養\u{3000}\u{3000} 206", '病院',
            ],
        ]);
        $localPath = 'rhb/hokkaido/medical/hospital.xlsx';
        Storage::disk('local')->put($localPath, file_get_contents($path));

        RhbDatasetDownload::factory()->create([
            'bureau_code' => RhbBureau::Hokkaido,
            'category' => RhbCategory::Medical,
            'prefecture_codes' => ['01'],
            'filename' => 'hospital.xlsx',
            'local_path' => $localPath,
        ]);

        $this->artisan('rhb:import', ['--bureau' => ['hokkaido'], '--wait' => true])
            ->expectsOutputToContain('失敗')
            ->assertExitCode(1);
    }
}

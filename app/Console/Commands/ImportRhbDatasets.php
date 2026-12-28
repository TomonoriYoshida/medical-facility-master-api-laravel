<?php

namespace App\Console\Commands;

use App\Jobs\ImportRhbFacilityListJob;
use App\Services\Rhb\RhbScope;
use Illuminate\Bus\Batch;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;

/**
 * Dispatches the queued import pipeline (ImportRhbFacilityListJob) for the
 * latest downloaded regional health bureau (地方厚生局) datasets.
 * Fire-and-forget by default: this only enqueues work onto
 * QUEUE_CONNECTION, a separately-running worker performs the actual
 * import (the `worker` container in production, the `queue` service or
 * `sail composer run dev` locally).
 *
 * Unlike the old MHLW pipeline's facility/speciality job pairs, there is
 * no chain/ordering dependency between jobs here -- every (bureau,
 * category) job is fully independent, so the batch is a flat list.
 */
#[Signature('rhb:import
    {--bureau=* : 対象の局キーを絞り込む（config/rhb.phpのキー、指定なしは対象範囲内の全局、繰り返し指定可）}
    {--wait : バッチが完了するまで待機し、結果を表示する}
    {--force : 取込済みのダウンロードも再取込する（パーサー・正規化処理の変更後など）}
    {--allow-mass-closure : 大量の廃止を確認せずに反映する（元のファイルが正しいと確かめた後だけ。--bureauが必須）}')]
#[Description('Import the latest downloaded regional health bureau (地方厚生局) datasets into medical_facilities')]
class ImportRhbDatasets extends Command
{
    public function handle(RhbScope $scope): int
    {
        $bureaus = $scope->bureaus();

        /** @var list<string> $requested */
        $requested = $this->option('bureau');

        if ($requested !== []) {
            $unknown = array_diff($requested, array_keys(config()->array('rhb.bureaus')));

            if ($unknown !== []) {
                $this->components->error('未知の局キーです: '.implode(', ', $unknown));

                return Command::FAILURE;
            }

            $outOfScope = array_diff($requested, array_keys($bureaus));

            if ($outOfScope !== []) {
                $this->components->error('対象範囲（RHB_PREFECTURES）外の局です: '.implode(', ', $outOfScope));

                return Command::FAILURE;
            }

            $bureaus = Arr::only($bureaus, $requested);
        }

        if ($this->option('allow-mass-closure') && $requested === []) {
            $this->components->error('--allow-mass-closure には、確認した局を --bureau で指定してください。');

            return Command::FAILURE;
        }

        $jobs = [];

        foreach ($bureaus as $meta) {
            foreach ($scope->categories() as $category) {
                $jobs[] = new ImportRhbFacilityListJob(
                    $meta['bureau'],
                    $category,
                    force: (bool) $this->option('force'),
                    allowMassClosure: (bool) $this->option('allow-mass-closure'),
                );
            }
        }

        if ($jobs === []) {
            $this->components->warn('対象の局がありません。');

            return Command::FAILURE;
        }

        $batch = Bus::batch($jobs)
            ->name('rhb:import '.now()->toDateTimeString())
            ->allowFailures()
            ->dispatch();

        $this->components->info("取込をキューに投入しました（batch ID: {$batch->id}）。キューワーカーが処理します。");

        if (! $this->option('wait')) {
            return Command::SUCCESS;
        }

        return $this->waitForBatch($batch);
    }

    private function waitForBatch(Batch $batch): int
    {
        // finished() alone is not enough: Laravel never sets finished_at on
        // a batch with a failed job (it stays "pending" awaiting a retry),
        // so waiting on it would hang forever after any job failure.
        // pendingJobs === failedJobs means every job has run exactly once.
        while (! $batch->finished() && $batch->pendingJobs > $batch->failedJobs) {
            if (! app()->environment('testing')) {
                usleep(500_000);
            }

            $batch = $batch->fresh();

            // fresh() is null once the batch row is gone, e.g. pruned by
            // queue:prune-batches while this command was still waiting.
            if ($batch === null) {
                $this->components->error('バッチが見つかりません（削除された可能性があります）。');

                return Command::FAILURE;
            }
        }

        $this->components->twoColumnDetail('成功', (string) ($batch->totalJobs - $batch->failedJobs));
        $this->components->twoColumnDetail('失敗', (string) $batch->failedJobs);

        return $batch->failedJobs > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}

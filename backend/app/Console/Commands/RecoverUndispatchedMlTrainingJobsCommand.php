<?php

namespace App\Console\Commands;

use App\Models\MlTrainingJob;
use App\Services\MlTrainingDispatchService;
use Illuminate\Console\Command;
use Throwable;

class RecoverUndispatchedMlTrainingJobsCommand extends Command
{
    protected $signature = 'ml:recover-undispatched-training-jobs {--limit=100 : Maximum queued jobs to inspect}';

    protected $description = 'Retry delivery of queued ML training jobs whose queue dispatch is not confirmed.';

    public function handle(MlTrainingDispatchService $dispatchService): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $jobs = MlTrainingJob::query()
            ->where('status', 'queued')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $recovered = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($jobs as $job) {
            $dispatch = $job->payload['queue_dispatch'] ?? null;
            if (! is_array($dispatch) || ! in_array($dispatch['state'] ?? null, ['pending', 'dispatching'], true)) {
                continue;
            }

            try {
                if ($dispatchService->dispatch((int) $job->id)) {
                    $recovered++;
                    $this->info("Training job #{$job->id} dispatch confirmed.");
                } else {
                    $skipped++;
                    $this->line("Training job #{$job->id} was already dispatched or is being recovered.");
                }
            } catch (Throwable $exception) {
                $failed++;
                $this->error("Training job #{$job->id} remains pending; queue delivery failed (".get_class($exception).').');
            }
        }

        $this->line("Recovered: {$recovered}; skipped: {$skipped}; failed: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

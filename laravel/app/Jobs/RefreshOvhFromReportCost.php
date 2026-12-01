<?php

namespace App\Jobs;

use App\Services\GoogleSheetsProductionSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RefreshOvhFromReportCost implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(
        public readonly string $period,
        public readonly int $batchId,
        public readonly int $logId,
    ) {}

    public function handle(GoogleSheetsProductionSync $sheets): void
    {
        DB::table('d365_sync_batches')->where('id', $this->batchId)->update([
            'status' => 'running', 'started_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('d365_sync_logs')->where('id', $this->logId)->update([
            'status' => 'running', 'progress_percent' => 10,
            'message' => "Building Report Cost values for {$this->period}…", 'updated_at' => now(),
        ]);

        try {
            $result = $sheets->syncReportCostToOvh($this->period);
            $message = sprintf('%d cells updated across %d tabs.', $result['updatedCells'], count($result['sheets']));

            DB::table('d365_sync_logs')->where('id', $this->logId)->update([
                'status' => 'success', 'fetched' => $result['updatedCells'],
                'updated' => $result['updatedCells'], 'progress_percent' => 100,
                'message' => $message, 'updated_at' => now(),
            ]);
            DB::table('d365_sync_batches')->where('id', $this->batchId)->update([
                'status' => 'success', 'writeback_status' => 'success',
                'writeback_message' => $message, 'finished_at' => now(), 'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $this->markFailed($exception->getMessage());
        }
    }

    public function failed(Throwable $exception): void
    {
        $this->markFailed($exception->getMessage());
    }

    private function markFailed(string $message): void
    {
        DB::table('d365_sync_logs')->where('id', $this->logId)->update([
            'status' => 'failed', 'progress_percent' => 100,
            'message' => $message, 'updated_at' => now(),
        ]);
        DB::table('d365_sync_batches')->where('id', $this->batchId)->update([
            'status' => 'failed', 'writeback_status' => 'failed',
            'writeback_message' => $message, 'error_message' => $message,
            'finished_at' => now(), 'updated_at' => now(),
        ]);
    }
}

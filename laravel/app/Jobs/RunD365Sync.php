<?php

namespace App\Jobs;

use App\Services\D365\D365SyncService;
use App\Services\D365\D365AllocationService;
use App\Services\GoogleSheetsProductionSync;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class RunD365Sync implements ShouldQueue
{
    use Queueable;
    public int $tries = 1;
    public int $timeout = 1800;
    public function __construct(public readonly string $entityKey = 'all', public readonly ?string $dateFrom = null, public readonly ?string $dateTo = null, public readonly bool $forceFull = false, public readonly bool $includeRecentChanges = false, public readonly ?int $batchId = null, public readonly string $trigger = 'manual', public readonly ?string $overlapSince = null) {}
    public function handle(D365SyncService $sync): void
    {
        if (!$sync->client()->enabled()) return;
        $now = now();
        $batchId = $this->batchId ?? DB::table('d365_sync_batches')->insertGetId(['trigger' => $this->trigger, 'entity_key' => $this->entityKey, 'date_from' => $this->dateFrom, 'date_to' => $this->dateTo, 'date_scope' => $this->dateFrom && $this->dateTo ? 'selected_range' : 'all_available', 'status' => 'queued', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('d365_sync_batches')->where('id', $batchId)->update(['status' => 'running', 'started_at' => $now, 'updated_at' => $now]);
        $overlapSince = $this->overlapSince ?: ($this->includeRecentChanges ? $sync->changeWatermark('gl_journal_entries', false) : null);
        if ($overlapSince) DB::table('d365_sync_batches')->where('id', $batchId)->whereNull('overlap_since')->update(['overlap_since' => $overlapSince]);
        $sync->setBatchId($batchId, $overlapSince);
        try {
            $results = $this->entityKey === 'all'
                ? $sync->syncAll(null, $this->dateFrom, $this->dateTo, $this->forceFull, $this->includeRecentChanges)
                : (($entity = $sync->entityByKey($this->entityKey)) ? [$sync->syncEntity($entity, null, $this->dateFrom, $this->dateTo, $this->forceFull, $this->includeRecentChanges)] : []);
            $mainAccountsResult = collect($results)->firstWhere('entity.key', 'main_accounts') ?? collect($results)->firstWhere('entity', 'main_accounts');
            if (!$sync->stopRequested() && ($mainAccountsResult['status'] ?? null) === 'success') app(D365AllocationService::class)->syncAccountHierarchy();

            $findimResult = collect($results)->firstWhere('entity.key', 'mapping_valuation_by_findims') ?? collect($results)->firstWhere('entity', 'mapping_valuation_by_findims');
            if (!$sync->stopRequested() && ($findimResult['status'] ?? null) === 'success') {
                $mappingImport = app(D365AllocationService::class)->replaceMappingsFromFindims();
                $log = DB::table('d365_sync_logs')->where('batch_id', $batchId)->where('entity_key', 'mapping_valuation_by_findims')->latest('id')->first();
                if ($log) DB::table('d365_sync_logs')->where('id', $log->id)->update(['message' => sprintf('Replaced %d allocation rules from D365 Findim mapping.', $mappingImport['rows']), 'updated_at' => now()]);
            }

            $writebackStatus = null;
            $writebackMessage = null;
            $glImported = false;
            $glResult = collect($results)->firstWhere('entity.key', 'gl_entries') ?? collect($results)->firstWhere('entity', 'gl_entries');
            if (!$sync->stopRequested() && $glResult && ($glResult['status'] ?? null) === 'success') {
                $log = DB::table('d365_sync_logs')->where('batch_id', $batchId)->where('entity_key', 'gl_entries')->latest('id')->first();
                if ($log) DB::table('d365_sync_logs')->where('id', $log->id)->update(['status' => 'running', 'progress_percent' => 99, 'message' => 'Importing GL staging into dashboard...', 'updated_at' => now()]);
                $import = app(D365AllocationService::class)->importStaging($this->dateFrom, $this->dateTo, $this->includeRecentChanges, $overlapSince);
                $glImported = true;
                DB::table('d365_sync_batches')->where('id', $batchId)->update(['overlap_rows' => $import['overlap_rows']]);
                $message = sprintf('Imported %d GL rows (%d mapped, %d unmapped).', $import['rows'], $import['mapped'], $import['unmapped']);
                $period = $this->selectedFullMonth();
                if ($sync->stopRequested()) {
                    $writebackStatus = 'skipped';
                    $writebackMessage = 'Skipped because the D365 sync was stopped.';
                } elseif ($this->trigger !== 'auto' && $period !== null) {
                    try {
                        $writeback = app(GoogleSheetsProductionSync::class)->syncReportCostToOvh($period);
                        $writebackStatus = empty($writeback['skippedAccounts']) ? 'success' : 'partial';
                        $writebackMessage = $writeback['message'];
                        $message .= ' OVH '.$period.' updated: '.$writebackMessage;
                    } catch (\Throwable $exception) {
                        $writebackStatus = 'failed';
                        $writebackMessage = $exception->getMessage();
                        $message .= ' OVH writeback failed: '.$writebackMessage;
                    }
                }
                if ($log) DB::table('d365_sync_logs')->where('id', $log->id)->update(['status' => 'success', 'progress_percent' => 100, 'message' => $message, 'updated_at' => now()]);
            }

            if ($this->trigger === 'auto' && !$sync->stopRequested()) {
                $period = $this->automaticSheetsPeriod();
                $sheetsStatus = 'failed';
                $sheetsLogId = DB::table('d365_sync_logs')->insertGetId([
                    'batch_id' => $batchId,
                    'entity_key' => 'google_sheets_production',
                    'entity_name' => 'Google Sheets Production',
                    'status' => 'running',
                    'message' => "Refreshing production data for {$period}…",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $sourceStatuses = [];
                try {
                    $sheetsResult = app(GoogleSheetsProductionSync::class)->sync($period, fn (): bool => $sync->stopRequested());
                    $sourceStatuses = $sheetsResult['source_statuses'] ?? [];
                    $successfulSources = collect($sourceStatuses)->where('status', 'success')->count();
                    $failedSources = collect($sourceStatuses)->where('status', 'failed')->count();
                    $sheetsStatus = $successfulSources === 0 ? 'failed' : ($failedSources > 0 ? 'partial' : 'success');
                    $sourceSummary = collect($sourceStatuses)
                        ->map(fn (array $source, string $name): string => "{$name}: {$source['status']}".(!empty($source['message']) ? " ({$source['message']})" : ''))
                        ->implode('; ');
                    $sheetsMessage = sprintf(
                        '%s sync for %s: %d production rows, %d detail rows, %d inventory movements. %s',
                        $sheetsStatus === 'success' ? 'Completed' : ucfirst($sheetsStatus),
                        $period,
                        (int) ($sheetsResult['rows'] ?? 0),
                        (int) ($sheetsResult['details'] ?? 0),
                        (int) ($sheetsResult['inventory_movements'] ?? 0),
                        $sourceSummary
                    );
                    DB::table('d365_sync_logs')->where('id', $sheetsLogId)->update([
                        'status' => $sheetsStatus,
                        'fetched' => (int) ($sheetsResult['rows'] ?? 0),
                        'inserted' => (int) ($sheetsResult['rows'] ?? 0),
                        'progress_percent' => 100,
                        'message' => $sheetsMessage,
                        'updated_at' => now(),
                    ]);
                } catch (\Throwable $exception) {
                    DB::table('d365_sync_logs')->where('id', $sheetsLogId)->update([
                        'status' => 'failed',
                        'message' => $exception->getMessage(),
                        'updated_at' => now(),
                    ]);
                }

                $ovhLogId = DB::table('d365_sync_logs')->insertGetId([
                    'batch_id' => $batchId,
                    'entity_key' => 'ovh_writeback',
                    'entity_name' => 'Google Sheets OVH Writeback',
                    'status' => 'running',
                    'message' => "Preparing Report Cost MTD for {$period}…",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $writeback = [];
                if ($sync->stopRequested()) {
                    $writebackStatus = 'skipped';
                    $writebackMessage = 'Skipped because the sync was stopped before the OVH writeback.';
                } elseif (!$glImported || ($glResult['status'] ?? null) !== 'success') {
                    $writebackStatus = 'skipped';
                    $writebackMessage = 'Skipped because D365 GL sync or import did not succeed.';
                } elseif (($sourceStatuses['DB']['status'] ?? null) !== 'success') {
                    $writebackStatus = 'skipped';
                    $dbStatus = $sourceStatuses['DB']['status'] ?? 'unavailable';
                    $writebackMessage = "Skipped because Google Sheets DB sync was {$dbStatus}; OVH was not overwritten.";
                } else {
                    try {
                        $writeback = app(GoogleSheetsProductionSync::class)->syncReportCostToOvh($period);
                        $writebackStatus = empty($writeback['skippedAccounts']) ? 'success' : 'partial';
                        $writebackMessage = $writeback['message'];
                        if ($sheetsStatus !== 'success') $writebackMessage .= ' Proceeded because D365 GL and the required Google Sheets DB source succeeded; other source statuses are recorded in the sync log.';
                    } catch (\Throwable $exception) {
                        $writebackStatus = 'failed';
                        $writebackMessage = $exception->getMessage();
                    }
                }

                DB::table('d365_sync_logs')->where('id', $ovhLogId)->update([
                    'status' => $writebackStatus,
                    'fetched' => in_array($writebackStatus, ['success', 'partial'], true) ? (int) ($writeback['updatedCells'] ?? 0) : 0,
                    'updated' => in_array($writebackStatus, ['success', 'partial'], true) ? (int) ($writeback['updatedCells'] ?? 0) : 0,
                    'progress_percent' => 100,
                    'message' => $writebackMessage,
                    'updated_at' => now(),
                ]);
                DB::table('d365_sync_batches')->where('id', $batchId)->update([
                    'writeback_status' => $writebackStatus,
                    'writeback_message' => $writebackMessage,
                    'updated_at' => now(),
                ]);
            }

            $failed = DB::table('d365_sync_logs')->where('batch_id', $batchId)->whereIn('status', ['failed', 'partial'])->count();
            $status = $sync->stopRequested() ? 'stopped' : (($failed || in_array($writebackStatus, ['failed', 'partial'], true)) ? 'partial' : 'success');
            DB::table('d365_sync_batches')->where('id', $batchId)->update(['status' => $status, 'writeback_status' => $writebackStatus, 'writeback_message' => $writebackMessage, 'finished_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $exception) {
            $stopped = $sync->stopRequested();
            DB::table('d365_sync_batches')->where('id', $batchId)->update(['status' => $stopped ? 'stopped' : 'failed', 'error_message' => $exception->getMessage(), 'finished_at' => now(), 'updated_at' => now()]);
            if ($stopped) return;
            throw $exception;
        }
    }

    private function selectedFullMonth(): ?string
    {
        if (!$this->dateFrom || !$this->dateTo) return null;

        try {
            $from = Carbon::createFromFormat('!Y-m-d', $this->dateFrom);
            $to = Carbon::createFromFormat('!Y-m-d', $this->dateTo);
        } catch (\Throwable) {
            return null;
        }

        if (!$from || !$to || $from->day !== 1 || $to->format('Y-m') !== $from->format('Y-m') || $to->day !== $from->daysInMonth) return null;
        return $from->format('Y-m');
    }

    private function automaticSheetsPeriod(): string
    {
        $date = $this->dateFrom ?: now('Asia/Jakarta')->toDateString();
        return Carbon::parse($date, 'Asia/Jakarta')->format('Y-m');
    }
}

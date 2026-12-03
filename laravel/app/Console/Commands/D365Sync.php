<?php

namespace App\Console\Commands;

use App\Jobs\RunD365Sync;
use App\Services\D365\D365AllocationService;
use App\Services\D365\D365SyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class D365Sync extends Command
{
    protected $signature = 'd365:sync {--entity=all} {--limit=} {--date-from=} {--date-to=} {--queued}';
    protected $description = 'Sync data entity OData D365 ke staging';
    public function handle(D365SyncService $sync): int
    {
        if (!$sync->client()->enabled()) { $this->warn('D365 belum aktif atau credential belum lengkap.'); return self::SUCCESS; }
        $entityKey = (string) $this->option('entity');
        if ($entityKey !== 'all' && !$sync->entityByKey($entityKey)) { $this->error('Entity tidak dikenal.'); return self::FAILURE; }
        $sync->clearStop();
        if ($this->option('queued')) {
            $dateFrom = $this->option('date-from');
            $dateTo = $this->option('date-to');
            $now = now();
            $batchId = DB::table('d365_sync_batches')->insertGetId(['trigger' => 'cli', 'entity_key' => $entityKey, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'date_scope' => $dateFrom && $dateTo ? 'selected_range' : 'all_available', 'status' => 'queued', 'created_at' => $now, 'updated_at' => $now]);
            RunD365Sync::dispatch($entityKey, $dateFrom, $dateTo, false, false, $batchId, 'cli');
            $this->info('Sync masuk queue.');
            return self::SUCCESS;
        }
        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;
        $now = now();
        $dateFrom = $this->option('date-from');
        $dateTo = $this->option('date-to');
        $batchId = DB::table('d365_sync_batches')->insertGetId(['trigger' => 'cli', 'entity_key' => $entityKey, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'date_scope' => $dateFrom && $dateTo ? 'selected_range' : 'all_available', 'status' => 'running', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $sync->setBatchId($batchId);
        try {
            $rows = $entityKey === 'all' ? $sync->syncAll($limit, $dateFrom, $dateTo) : [$sync->syncEntity($sync->entityByKey($entityKey), $limit, $dateFrom, $dateTo)];
            foreach ($rows as $row) $this->line(sprintf('[%s] %s: %d rows', $row['status'], $row['entity']['key'], $row['fetched'] ?? 0));
            $glResult = collect($rows)->firstWhere('entity.key', 'gl_entries') ?? collect($rows)->firstWhere('entity', 'gl_entries');
            if ($glResult && ($glResult['status'] ?? null) === 'success') {
                $import = app(D365AllocationService::class)->importStaging($dateFrom, $dateTo);
                $this->info(sprintf('Imported %d GL rows (%d mapped, %d unmapped).', $import['rows'], $import['mapped'], $import['unmapped']));
            }
            $status = collect($rows)->contains(fn (array $row): bool => ($row['status'] ?? null) === 'failed') ? 'partial' : 'success';
            DB::table('d365_sync_batches')->where('id', $batchId)->update(['status' => $status, 'finished_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $exception) {
            DB::table('d365_sync_batches')->where('id', $batchId)->update(['status' => 'failed', 'error_message' => $exception->getMessage(), 'finished_at' => now(), 'updated_at' => now()]);
            throw $exception;
        }
        return self::SUCCESS;
    }
}

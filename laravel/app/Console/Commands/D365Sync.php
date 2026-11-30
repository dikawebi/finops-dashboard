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
        if ($this->option('queued')) { RunD365Sync::dispatch($entityKey, $this->option('date-from'), $this->option('date-to'), false, false, null, 'cli'); $this->info('Sync masuk queue.'); return self::SUCCESS; }
        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;
        $now = now();
        $batchId = DB::table('d365_sync_batches')->insertGetId(['trigger' => 'cli', 'entity_key' => $entityKey, 'date_from' => $this->option('date-from'), 'date_to' => $this->option('date-to'), 'status' => 'running', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $sync->setBatchId($batchId);
        try {
            $rows = $entityKey === 'all' ? $sync->syncAll($limit, $this->option('date-from'), $this->option('date-to')) : [$sync->syncEntity($sync->entityByKey($entityKey), $limit, $this->option('date-from'), $this->option('date-to'))];
            foreach ($rows as $row) $this->line(sprintf('[%s] %s: %d rows', $row['status'], $row['entity']['key'], $row['fetched'] ?? 0));
            $glResult = collect($rows)->firstWhere('entity.key', 'gl_entries') ?? collect($rows)->firstWhere('entity', 'gl_entries');
            if ($glResult && ($glResult['status'] ?? null) === 'success') {
                $import = app(D365AllocationService::class)->importStaging($this->option('date-from'), $this->option('date-to'));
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

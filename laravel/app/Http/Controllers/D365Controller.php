<?php

namespace App\Http\Controllers;

use App\Jobs\RunD365Sync;
use App\Jobs\RefreshOvhFromReportCost;
use App\Services\D365\D365AllocationService;
use App\Services\D365\D365SyncService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Models\SystemConfig;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;

class D365Controller extends Controller
{
    public function __construct(private readonly D365SyncService $sync, private readonly D365AllocationService $allocation) {}

    public function autoSyncSettings(): array
    {
        $settings = SystemConfig::get('d365AutoSync', []);
        if (is_string($settings)) $settings = json_decode($settings, true) ?? [];
        if (! is_array($settings)) $settings = [];

        return ['data' => [
            'enabled' => (bool) ($settings['enabled'] ?? false),
            'run_time' => (string) ($settings['run_time'] ?? '01:00'),
            'date_scope' => in_array($settings['date_scope'] ?? null, ['today', 'yesterday'], true) ? $settings['date_scope'] : 'yesterday',
            'timezone' => 'Asia/Jakarta',
            'last_run_at' => $settings['last_run_at'] ?? null,
        ]];
    }

    public function saveAutoSyncSettings(Request $request): array
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'run_time' => ['required', 'date_format:H:i'],
            'date_scope' => ['required', 'in:today,yesterday'],
        ]);
        if ($data['enabled'] && ! $this->sync->client()->enabled()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'enabled' => 'Configure and enable the D365 connection in the server environment before enabling automatic sync.',
            ]);
        }
        $settings = SystemConfig::get('d365AutoSync', []);
        if (is_string($settings)) $settings = json_decode($settings, true) ?? [];
        if (! is_array($settings)) $settings = [];
        $settings = array_merge($settings, $data);
        SystemConfig::put('d365AutoSync', $settings);

        return ['success' => true, 'data' => [
            'enabled' => (bool) $settings['enabled'],
            'run_time' => $settings['run_time'],
            'date_scope' => $settings['date_scope'],
            'timezone' => 'Asia/Jakarta',
            'last_run_at' => $settings['last_run_at'] ?? null,
        ]];
    }

    public function entities(): array { return ['entities' => $this->sync->latestStatus()]; }

    public function sync(Request $request): array
    {
        $data = $request->validate(['entity' => ['nullable', 'string'], 'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date', 'after_or_equal:date_from'], 'force_full' => ['nullable', 'boolean']]);
        $entity = $data['entity'] ?? 'all';
        abort_unless($entity === 'all' || $this->sync->entityByKey($entity), 422, 'Entity tidak dikenal.');
        $lock = Cache::lock('d365-sync-dispatch', 10);
        if (! $lock->get()) return ['queued' => false, 'already_running' => true, 'message' => 'Sync request is already being queued.'];
        try {
            $hasRunningLog = DB::table('d365_sync_logs')->where('status', 'running')->exists();
            $hasQueuedJob = DB::table('jobs')->where('queue', 'default')->where('payload', 'like', '%RunD365Sync%')->exists();
            if ($hasRunningLog) return ['queued' => false, 'already_running' => true, 'message' => 'A D365 sync is already running.'];
            if ($hasQueuedJob) {
                $this->sync->ensureQueueWorker();
                return ['queued' => false, 'already_running' => true, 'message' => 'A D365 sync is already queued; the queue worker was started.'];
            }
            $forceFull = (bool) ($data['force_full'] ?? false);
            $this->sync->clearStop();
            $batchId = DB::table('d365_sync_batches')->insertGetId(['trigger' => 'manual', 'entity_key' => $entity, 'date_from' => $data['date_from'] ?? null, 'date_to' => $data['date_to'] ?? null, 'date_scope' => !empty($data['date_from']) ? 'selected_range' : 'all_available', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
            RunD365Sync::dispatch($entity, $data['date_from'] ?? null, $data['date_to'] ?? null, $forceFull, false, $batchId, 'manual');
            $this->sync->ensureQueueWorker();
        } finally {
            $lock->release();
        }
        return ['queued' => true, 'batch_id' => $batchId, 'entity' => $entity, 'force_full' => (bool) ($data['force_full'] ?? false)];
    }

    public function refreshOvh(Request $request): JsonResponse
    {
        $data = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        $period = $data['period'];
        $start = $period.'-01';
        $end = date('Y-m-t', strtotime($start));

        if (!DB::table('gl_entries')->where('source_type', 'd365')->where('period', $period)->exists()) {
            return response()->json(['message' => "No imported D365 GL exists for {$period}; OVH was not changed."], 422);
        }

        $lock = Cache::lock('d365-sync-dispatch', 10);
        if (!$lock->get()) return response()->json(['message' => 'A sync request is already being queued.'], 409);

        try {
            if (DB::table('d365_sync_batches')->whereIn('status', ['queued', 'running'])->exists()) {
                return response()->json(['message' => 'A D365 or OVH refresh is already queued or running.'], 409);
            }

            [$batchId, $logId] = DB::transaction(function () use ($period, $start, $end): array {
                $now = now();
                $batchId = DB::table('d365_sync_batches')->insertGetId([
                    'trigger' => 'manual', 'entity_key' => 'ovh_writeback',
                    'date_from' => $start, 'date_to' => $end, 'date_scope' => 'selected_range',
                    'status' => 'queued', 'writeback_status' => 'queued',
                    'writeback_message' => "OVH refresh queued from Report Cost for {$period}.",
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $logId = DB::table('d365_sync_logs')->insertGetId([
                    'batch_id' => $batchId, 'entity_key' => 'ovh_writeback',
                    'entity_name' => 'Google Sheets OVH Writeback', 'status' => 'queued',
                    'message' => "Refresh queued from Report Cost for {$period}.",
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                return [$batchId, $logId];
            });

            RefreshOvhFromReportCost::dispatch($period, $batchId, $logId)->afterCommit();
            $this->sync->ensureQueueWorker();

            return response()->json(['success' => true, 'data' => [
                'queued' => true, 'batch_id' => $batchId, 'period' => $period,
            ]], 202);
        } finally {
            $lock->release();
        }
    }

    public function stopSync(): array
    {
        $batchIds = DB::table('d365_sync_batches')->whereIn('status', ['queued', 'running'])
            ->where('entity_key', '!=', 'ovh_writeback')->pluck('id')->all();
        if (!$batchIds) {
            $this->sync->clearStop();
            return ['stopped' => false, 'batches' => 0, 'gl_data_preserved' => true];
        }

        $this->sync->requestStop();
        $this->sync->discardBatchStaging($batchIds);
        DB::table('jobs')->where('payload', 'like', '%RunD365Sync%')->delete();

        if ($batchIds) {
            DB::table('d365_sync_logs')->whereIn('batch_id', $batchIds)->whereIn('status', ['queued', 'running'])
                ->update(['status' => 'stopped', 'message' => 'Sync dihentikan oleh user.', 'updated_at' => now()]);
            DB::table('d365_sync_batches')->whereIn('id', $batchIds)
                ->update(['status' => 'stopped', 'finished_at' => now(), 'updated_at' => now()]);
        }

        return ['stopped' => true, 'batches' => count($batchIds), 'gl_data_preserved' => true];
    }

    public function history(Request $request): array
    {
        $filters = $request->validate(['period' => ['nullable', 'date_format:Y-m'], 'status' => ['nullable', 'in:queued,running,success,partial,failed,stopped']]);
        $query = DB::table('d365_sync_batches')->orderByDesc('id');
        if (!empty($filters['period'])) {
            $start = $filters['period'].'-01';
            $end = date('Y-m-t', strtotime($start));
            $query->where(function ($range) use ($start, $end): void {
                $range->where(function ($bounded) use ($start, $end): void {
                    $bounded->whereDate('date_from', '<=', $end)->whereDate('date_to', '>=', $start);
                })->orWhere(function ($unbounded) use ($start, $end): void {
                    $unbounded->whereNull('date_from')->whereNull('date_to')->whereBetween('created_at', [$start, $end.' 23:59:59']);
                });
            });
        }
        if (!empty($filters['status'])) $query->where('status', $filters['status']);
        $batches = $query->limit(40)->get();
        $logs = DB::table('d365_sync_logs')->whereIn('batch_id', $batches->pluck('id'))->orderBy('id')->get()->groupBy('batch_id');
        return ['batches' => $batches->map(function ($batch) use ($logs): array {
            return ['id' => $batch->id, 'trigger' => $batch->trigger, 'entity_key' => $batch->entity_key, 'date_from' => $batch->date_from, 'date_to' => $batch->date_to, 'date_scope' => $batch->date_scope, 'overlap_since' => $batch->overlap_since, 'overlap_rows' => (int) $batch->overlap_rows, 'status' => $batch->status, 'writeback_status' => $batch->writeback_status, 'writeback_message' => $batch->writeback_message, 'error_message' => $batch->error_message, 'created_at' => $batch->created_at, 'started_at' => $batch->started_at, 'finished_at' => $batch->finished_at, 'logs' => ($logs->get($batch->id) ?? collect())->map(fn ($log): array => ['entity_key' => $log->entity_key, 'entity_name' => $log->entity_name, 'status' => $log->status, 'fetched' => (int) $log->fetched, 'inserted' => (int) $log->inserted, 'updated' => (int) $log->updated, 'message' => $log->message])->values()];
        })->values()];
    }

    public function progress(): array
    {
        return ['entities' => collect($this->sync->latestStatus())->map(function (array $item): array {
            $last = $item['last'];
            return ['key' => $item['key'], 'label' => $item['label'], 'status' => $last?->status ?? 'pending', 'fetched' => (int) ($last?->fetched ?? 0), 'inserted' => (int) ($last?->inserted ?? 0), 'updated' => (int) ($last?->updated ?? 0), 'progress' => (int) ($last?->progress_percent ?? 0), 'message' => $last?->message, 'staging_count' => $item['staging_count'], 'updated_at' => $last?->updated_at];
        })->values()];
    }

    public function staging(Request $request): array
    {
        $entity = (string) $request->query('entity', 'gl_entries');
        abort_unless($this->sync->entityByKey($entity), 422, 'Entity tidak dikenal.');
        $dateColumn = $entity === 'inventory_movement_entries' ? 'transaction_date' : 'accounting_date';
        $query = DB::table('d365_typed_records')->where('entity_key', $entity)->orderByDesc($dateColumn)->orderBy('source_key');
        if ($request->filled('date_from')) $query->whereDate($dateColumn, '>=', $request->date_from);
        if ($request->filled('date_to')) $query->whereDate($dateColumn, '<=', $request->date_to);
        $rows = $query->paginate(50)->withQueryString();
        if ($request->boolean('full')) {
            $rows->getCollection()->transform(function ($row): array {
                $payload = json_decode((string) $row->payload, true) ?: [];
                return [
                    'id' => $row->id,
                    'entity_key' => $row->entity_key,
                    'source_key' => $row->source_key,
                    'company' => $row->company,
                    'asset' => $row->asset,
                    'item_number' => $row->item_number,
                    'account_code' => $row->account_code,
                    'journal_number' => $row->journal_number,
                    'voucher' => $row->voucher,
                    'accounting_date' => $row->accounting_date,
                    'transaction_date' => $row->transaction_date,
                    'cost_amount' => $row->cost_amount,
                    'quantity' => $row->quantity,
                    'is_posted' => $row->is_posted,
                    'posted_at' => $row->posted_at,
                    'payload' => $payload,
                ];
            });
        }
        return ['entity' => $entity, 'rows' => $rows];
    }

    public function preview(Request $request): array
    {
        $data = $request->validate(['entity' => ['nullable', 'string'], 'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date', 'after_or_equal:date_from']]);
        return $this->allocation->preview($data['entity'] ?? 'gl_entries', $data['date_from'] ?? null, $data['date_to'] ?? null);
    }

    public function import(Request $request): array
    {
        $data = $request->validate(['entity' => ['nullable', 'string'], 'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date', 'after_or_equal:date_from']]);
        $entity = $data['entity'] ?? 'gl_entries';
        abort_unless($entity === 'gl_entries', 422, 'Hanya GL staging yang dapat diimport ke dashboard utama.');
        return $this->allocation->importStaging($data['date_from'] ?? null, $data['date_to'] ?? null);
    }

    public function mappings(): array { return ['rows' => DB::table('d365_allocation_mappings')->orderByDesc('priority')->orderBy('id')->get()]; }

    public function accountHierarchy(): array
    {
        $accounts = DB::table('d365_typed_records')
            ->where('entity_key', 'main_accounts')
            ->get(['source_key', 'account_code', 'account_name', 'payload']);
        $sourceToCode = $accounts->mapWithKeys(fn ($account): array => ['source:'.(string) $account->source_key => (string) $account->account_code]);
        $reportAccounts = DB::table('cost_accounts')->get(['account_code', 'parent_code', 'is_parent'])->keyBy('account_code');
        $parentCodes = collect();
        $rows = $accounts->map(function ($account) use ($sourceToCode, $reportAccounts, $parentCodes): array {
            $payload = json_decode((string) $account->payload, true) ?: [];
            $parentKey = (string) ($payload['ParentMainAccount'] ?? $payload['parentMainAccount'] ?? '');
            $parentCode = $parentKey !== '' && $parentKey !== '0' ? ($sourceToCode->get('source:'.$parentKey) ?: null) : null;
            if ($parentCode) $parentCodes->push($parentCode);
            $report = $reportAccounts->get((string) $account->account_code);
            return [
                'source_key' => (string) $account->source_key,
                'account_code' => (string) $account->account_code,
                'account_name' => (string) $account->account_name,
                'parent_code' => $parentCode ?: $report?->parent_code,
                'hierarchy_source' => $parentCode ? 'D365 hierarchy' : ($report?->parent_code ? 'Report Cost fallback' : 'D365 root'),
                'is_parent' => $parentCode ? $parentCodes->contains($account->account_code) : (bool) ($report?->is_parent),
                'type' => $payload['Type'] ?? null,
                'report_account' => (bool) $report,
            ];
        })->sortBy('account_code')->values();
        $parentSet = $parentCodes->unique()->flip();
        $childCounts = $rows->groupBy('parent_code')->map->count();
        $rows = $rows->map(function (array $row) use ($parentSet, $childCounts): array {
            if ($parentSet->has($row['account_code'])) $row['is_parent'] = true;
            $row['children_count'] = (int) ($childCounts->get($row['account_code']) ?? 0);
            return $row;
        });
        return ['rows' => $rows, 'summary' => [
            'total' => $rows->count(),
            'report_accounts' => $rows->where('report_account', true)->count(),
            'parents' => $rows->where('is_parent', true)->count(),
            'children' => $rows->where('is_parent', false)->count(),
            'reference_only' => $rows->where('report_account', false)->count(),
            'fallback_hierarchy' => $rows->where('hierarchy_source', 'Report Cost fallback')->count(),
        ]];
    }

    public function storeMapping(Request $request): array
    {
        $data = $request->validate($this->mappingRules());
        $id = DB::table('d365_allocation_mappings')->insertGetId($data + ['is_active' => $request->boolean('is_active', true), 'created_at' => now(), 'updated_at' => now()]);
        return ['id' => $id];
    }

    public function updateMapping(Request $request, int $id): array { $data = $request->validate($this->mappingRules()); DB::table('d365_allocation_mappings')->where('id', $id)->update($data + ['is_active' => $request->boolean('is_active'), 'updated_at' => now()]); return ['updated' => true]; }
    public function deleteMapping(int $id): array { DB::table('d365_allocation_mappings')->where('id', $id)->delete(); return ['deleted' => true]; }

    public function importMappings(Request $request): array|JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:xls,xlsx,csv,tsv,txt']]);
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        try {
            if (in_array($extension, ['csv', 'tsv', 'txt'], true)) {
                $reader = new Csv();
                $reader->setReadDataOnly(true)->setDelimiter($extension === 'csv' ? ',' : "\t");
            } else {
                $reader = IOFactory::createReaderForFile($file->getRealPath());
                $reader->setReadDataOnly(true);
            }
            $sheet = $reader->load($file->getRealPath())->getActiveSheet();
            $rows = $sheet->toArray(null, true, true, false);
        } catch (\Throwable $exception) {
            return response()->json(['message' => 'File mapping tidak dapat dibaca: '.$exception->getMessage()], 422);
        }

        $imported = 0; $skipped = 0; $errors = [];
        foreach (array_slice($rows, 1) as $index => $row) {
            $values = array_map(static fn ($value): string => trim((string) ($value ?? '')), array_values($row));
            if (count($values) < 8 || count(array_filter($values, static fn (string $value): bool => $value !== '')) === 0) continue;
            [$groupCode, $groupName, $activityCode, $activityName, $locationCode, $locationName, $valuationTo, $costingTo] = array_pad(array_slice($values, 0, 8), 8, '');
            if ($groupCode === '' || $activityCode === '' || $locationCode === '' || $valuationTo === '' || $costingTo === '') {
                $skipped++;
                if (count($errors) < 10) $errors[] = 'Baris '.($index + 2).' harus memiliki 8 kolom mapping wajib.';
                continue;
            }
            DB::table('d365_allocation_mappings')->updateOrInsert([
                'group_activity_code' => $groupCode, 'activity_code' => $activityCode, 'location_code' => $locationCode,
                'valuation_to' => $valuationTo, 'costing_to' => $costingTo,
            ], [
                'group_activity_name' => $groupName, 'activity_name' => $activityName, 'location_name' => $locationName,
                'label' => $groupName.' / '.$activityName.' / '.$locationName, 'priority' => 100, 'is_active' => true,
                'updated_at' => now(), 'created_at' => now(),
            ]);
            $imported++;
        }
        return ['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors, 'total_rows' => max(0, count($rows) - 1)];
    }

    private function mappingRules(): array
    {
        return [
            'account_code' => ['nullable', 'string', 'max:64'], 'account_prefix' => ['nullable', 'string', 'max:64'],
            'group_activity_code' => ['nullable', 'string', 'max:64'], 'group_activity_name' => ['nullable', 'string', 'max:160'],
            'activity_code' => ['nullable', 'string', 'max:64'], 'activity_name' => ['nullable', 'string', 'max:160'],
            'location_code' => ['nullable', 'string', 'max:64'], 'location_name' => ['nullable', 'string', 'max:160'],
            'activity' => ['nullable', 'string', 'max:120'], 'location' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable', 'string', 'max:120'], 'group_activity' => ['nullable', 'string', 'max:120'],
            'valuation_to' => ['required', 'string', 'max:120'], 'costing_to' => ['required', 'string', 'max:120'],
            'label' => ['nullable', 'string', 'max:255'], 'priority' => ['required', 'integer', 'min:0', 'max:10000'], 'is_active' => ['nullable', 'boolean'],
        ];
    }
}

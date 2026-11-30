<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use App\Jobs\RunD365Sync;
use App\Models\SystemConfig;
use App\Services\D365\D365SyncService;
use Carbon\Carbon;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(static function (): void {
    $settings = SystemConfig::get('d365AutoSync', []);
    if (is_string($settings)) $settings = json_decode($settings, true) ?? [];
    if (! is_array($settings) || ! ($settings['enabled'] ?? false)) return;

    $now = Carbon::now('Asia/Jakarta');
    $runTime = $settings['run_time'] ?? '01:00';
    if ($now->format('H:i') < $runTime) return;
    $runSlot = $now->toDateString().' '.$runTime;
    if (($settings['last_run_slot'] ?? null) === $runSlot) return;
    if (empty($settings['last_run_slot']) && ($settings['last_run_date'] ?? null) === $now->toDateString()) {
        $legacyRunTime = filled($settings['last_run_at'] ?? null)
            ? Carbon::parse($settings['last_run_at'])->setTimezone('Asia/Jakarta')->format('H:i')
            : null;
        if ($legacyRunTime === $runTime) return;
    }

    $lock = Cache::lock('d365-auto-sync-dispatch-'.$now->toDateString(), 120);
    if (! $lock->get()) return;

    try {
        $sync = app(D365SyncService::class);
        if (! $sync->client()->enabled()) return;

        $hasRunningLog = DB::table('d365_sync_logs')->where('status', 'running')->exists();
        $hasQueuedJob = DB::table('jobs')->where('queue', 'default')->where('payload', 'like', '%RunD365Sync%')->exists();
        if ($hasRunningLog || $hasQueuedJob) return;

        $dateScope = ($settings['date_scope'] ?? 'yesterday') === 'today' ? 'today' : 'h-1';
        $date = $dateScope === 'today'
            ? $now->toDateString()
            : $now->copy()->subDay()->toDateString();

        $sync->clearStop();
        $overlapSince = $sync->changeWatermark('gl_journal_entries', false);
        $batchId = DB::table('d365_sync_batches')->insertGetId(['trigger' => 'auto', 'entity_key' => 'all', 'date_from' => $date, 'date_to' => $date, 'date_scope' => $dateScope, 'overlap_since' => $overlapSince, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
        RunD365Sync::dispatch('all', $date, $date, false, true, $batchId, 'auto', $overlapSince);
        $sync->ensureQueueWorker();

        $settings['last_run_date'] = $now->toDateString();
        $settings['last_run_at'] = $now->toIso8601String();
        $settings['last_run_slot'] = $runSlot;
        SystemConfig::put('d365AutoSync', $settings);
    } finally {
        $lock->release();
    }
})->name('d365-auto-sync-dispatch')->everyMinute()->timezone('Asia/Jakarta')->withoutOverlapping();

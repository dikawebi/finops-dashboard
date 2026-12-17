<?php

namespace App\Http\Controllers;

use App\Models\MonthlyMetric;
use App\Models\DailyProduction;
use App\Models\CostVarianceRemark;
use App\Models\DbCostSummary;
use App\Models\DbCostRemark;
use App\Models\GlEntry;
use App\Models\SystemConfig;
use App\Services\CostMatrixService;
use App\Services\FinancialStatementService;
use App\Services\InventoryValuationService;
use App\Services\CostPerMtService;
use App\Services\EquipmentCostService;
use App\Services\GoogleSheetsProductionSync;
use App\Services\D365\D365AllocationService;
use App\Services\DailyCogpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function costMatrix(Request $request, CostMatrixService $service): JsonResponse
    {
        [$period, $mode] = $this->periodMode($request);
        $report = (string) $request->query('report', 'external');
        abort_unless(in_array($report, ['internal','external'], true), 422, 'Invalid report type.');
        $data = $service->build($period, $mode, true, $report);
        $requiredGlPeriods = array_values(array_filter($data['periods'] ?? [], static fn (string $month): bool => $month >= '2026-10'));
        $missingGlPeriods = array_values(array_diff($requiredGlPeriods, $data['d365Periods'] ?? []));
        if ($missingGlPeriods) {
            return response()->json(['success'=>false,'message'=>'Imported D365 GL is required from October 2026 onward. September uses the approved historical baseline. Missing periods: '.implode(', ', $missingGlPeriods).'.'], 409);
        }
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function updateReportCostClosing(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'closed' => ['required', 'boolean'],
        ]);
        $overrides = SystemConfig::get('report_cost_closing_overrides', []);
        if (is_string($overrides)) $overrides = json_decode($overrides, true) ?? [];
        if (!is_array($overrides)) $overrides = [];
        $overrides[$payload['period']] = (bool) $payload['closed'];
        SystemConfig::put('report_cost_closing_overrides', $overrides);

        return response()->json(['success' => true, 'data' => [
            'period' => $payload['period'],
            'closed' => (bool) $payload['closed'],
        ]]);
    }

    public function financialStatements(Request $request, FinancialStatementService $service): JsonResponse
    {
        [$period, $mode] = $this->periodMode($request);
        $data = $service->build($period, $mode);
        $requiredGlPeriods = [];
        if ($period >= '2026-10') {
            for ($month = '2026-10'; $month <= $period; $month = date('Y-m', strtotime($month.'-01 +1 month'))) $requiredGlPeriods[] = $month;
        }
        $glMonths = $data['report']['glMonths'] ?? [];
        $missingGlPeriods = array_values(array_filter($requiredGlPeriods, static fn (string $month): bool => (int) ($glMonths[$month]['rows'] ?? 0) === 0));
        if ($missingGlPeriods) {
            return response()->json(['success'=>false,'message'=>'Financial Statements require imported D365 GL from October 2026 onward. September uses the approved historical baseline. Missing periods: '.implode(', ', $missingGlPeriods).'.'], 409);
        }
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function inventory(Request $request, InventoryValuationService $service): JsonResponse
    {
        $period = (string) $request->query('period', '2026-10');
        $mode = (string) $request->query('mode', 'mtd');
        $report = (string) $request->query('report', 'external');
        abort_unless((bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period), 422, 'Invalid period.');
        abort_unless(in_array($mode, ['mtd', 'ytd'], true), 422, 'Invalid mode.');
        abort_unless(in_array($report, ['internal','external'], true), 422, 'Invalid report type.');
        $inventoryLiveStart = $report === 'external' ? '2026-11' : '2026-10';
        if ($period >= $inventoryLiveStart) {
            $requiredPeriods = [];
            for ($month = $inventoryLiveStart; $month <= $period; $month = date('Y-m', strtotime($month.'-01 +1 month'))) $requiredPeriods[] = $month;
            $missing = [];
            foreach ($requiredPeriods as $requiredPeriod) {
                $sheetsReady = \Illuminate\Support\Facades\DB::table('inventory_movements')->where('period', $requiredPeriod)->where('source', 'google_sheets')->exists()
                    && DailyProduction::query()->where('period', $requiredPeriod)->where('source', 'google_sheets')->exists();
                $d365Ready = GlEntry::query()->where('period', $requiredPeriod)->where('source_type', 'd365')->exists();
                if (!$sheetsReady || !$d365Ready) $missing[] = $requiredPeriod;
            }
            if ($missing) return response()->json(['success'=>false,'message'=>'Inventory live roll-forward is missing Google Sheets production/movement sync or D365 GL for: '.implode(', ', $missing).'. Baseline data is not used from October 2026 onward.'], 409);
        }
        try {
            $data = $service->build($period, $mode, $report);
            $data['shipping'] = app(\App\Services\PortMovementService::class)->summary($period, $mode);
            foreach ($data['stages'] ?? [] as $index => $stage) {
                $names = ['transitPort'=>'Coal in Transit to BAT','kunz'=>'ISP','transitKunz'=>'Coal in Transit from ISP','transitDirectPort'=>'Coal in Transit from BP Port to Mother Vessel'];
                if (isset($names[$stage['id']])) $data['stages'][$index]['name'] = $data['stages'][$index]['location'] = $names[$stage['id']];
            }
            return response()->json(['success'=>true,'data'=>$data]);
        } catch (\RuntimeException $exception) {
            if ($period >= '2026-10') return response()->json(['success'=>false,'message'=>$exception->getMessage()], 409);
            throw $exception;
        }
    }

    public function production(Request $request): JsonResponse
    {
        $period = (string) $request->query('period', '2026-10');
        $mode = (string) $request->query('mode', 'mtd');
        abort_unless((bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period), 422, 'Invalid period.');
        abort_unless(in_array($mode, ['mtd', 'ytd'], true), 422, 'Invalid mode.');
        $yearStart = substr($period, 0, 4).'-01';
        $syncedInPeriod = DailyProduction::query()->where('source', 'google_sheets')->where('period', $period)->exists();
        $syncedInYtd = DailyProduction::query()->where('source', 'google_sheets')->whereBetween('period', [$yearStart, $period])->exists();
        if ($period >= '2026-10' && !$syncedInPeriod) {
            return response()->json(['success'=>false,'message'=>"{$period} Executive Overview requires Google Sheets production sync. Baseline data is not used from October 2026 onward."], 409);
        }
        if (($mode === 'mtd' && !$syncedInPeriod) || ($mode === 'ytd' && !$syncedInYtd)) {
            $baselinePath = base_path("../baseline/reference_dump/production-summary_{$period}_{$mode}.json");
            if ($period < '2026-10' && is_file($baselinePath)) {
                $data = json_decode(file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR)['data'] ?? [];
                $strippingRatio = MonthlyMetric::period($period)->where('metric_key', 'strippingRatio')->value('value');
                if ($strippingRatio !== null) {
                    $data['dbMetrics']['strippingRatio'] = [
                        'label'=>'Stripping Ratio',
                        'unit'=>'ratio',
                        'value'=>(float) $strippingRatio,
                        'missingPeriods'=>[],
                    ];
                }
                return response()->json(['success' => true, 'data' => $data]);
            }
        }
        $daily = DailyProduction::query()->whereBetween('period', [$mode === 'ytd' ? $yearStart : $period, $period])
            ->where('source', 'google_sheets')->whereNotNull('coal_getting_mt')->where('coal_getting_mt', '>', 0)->orderBy('production_date')->get();
        $metrics = MonthlyMetric::period($period)->get()->keyBy('metric_key');
        if ($mode === 'ytd') {
            $metricRows = MonthlyMetric::query()->whereBetween('period', [$yearStart, $period])->orderBy('period')->get()->groupBy('metric_key');
            $metrics = $metricRows->map(function ($rows, string $key) use ($period): object {
                $available = $rows->filter(fn ($row): bool => $row->value !== null);
                $missing = $rows->filter(fn ($row): bool => $row->value === null)->pluck('period')->values()->all();
                $sample = $rows->first();
                return (object) [
                    'metric_key'=>$key,'label'=>$sample->label ?? $key,'unit'=>$sample->unit,
                    'value'=>$available->isEmpty() ? null : (string) ($key === 'strippingRatio'
                        ? ($available->firstWhere('period', $period)?->value ?? null)
                        : $available->sum(fn ($row): float => (float) $row->value)),
                    'missingPeriods'=>$missing,
                ];
            });
        }
        $fromDate = $mode === 'ytd' ? $yearStart.'-01' : $period.'-01';
        $toDate = \Carbon\Carbon::createFromFormat('Y-m', $period)->endOfMonth()->toDateString();
        $activityFlows = \Illuminate\Support\Facades\DB::table('production_activity_details')
            ->select('activity','location','activity_type','route','contractor','equipment','metric','unit')
            ->selectRaw('SUM(value) as value')
            ->whereBetween('production_date', [$fromDate, $toDate])->where('source', 'google_sheets')
            ->whereNotNull('value')
            ->groupBy('activity','location','activity_type','route','contractor','equipment','metric','unit')
            ->orderBy('activity')->orderBy('location')->orderBy('route')->get();
        $activityMonths = \Illuminate\Support\Facades\DB::table('production_activity_details')
            ->whereBetween('production_date', [$fromDate, $toDate])->where('source', 'google_sheets')
            ->selectRaw("DATE_FORMAT(production_date, '%Y-%m') as period")->distinct()->orderBy('period')->pluck('period')->all();
        return response()->json(['success' => true, 'data' => [
            'dbMetrics' => $metrics,
            'activityFlows' => $activityFlows,
            'activityDetailPeriods' => $activityMonths,
            'productionSourcePeriods' => $daily->pluck('period')->unique()->values(),
            'periodRange' => ['from'=>$fromDate, 'to'=>$toDate],
            'sheetLastSyncedAt' => \App\Models\SystemConfig::get('sheetsSync', [])['last_synced_at'] ?? null,
            'dataSource' => ($mode === 'ytd' ? $syncedInYtd : $syncedInPeriod) ? 'Google Sheets sync' : 'database',
            'dailyTrends' => $daily->map(fn (DailyProduction $row): array => [
                'date' => $row->production_date->format('Y-m-d'),
                'nettoMT' => (float) $row->coal_getting_mt,
                'count' => 0,
            ])->values(),
        ]]);
    }

    public function overviewDaily(Request $request, DailyCogpService $dailyCogp, D365AllocationService $allocation): JsonResponse
    {
        [$period, $mode] = $this->periodMode($request);
        $report = (string) $request->query('report', 'external');
        abort_unless(in_array($report, ['internal','external'], true), 422, 'Invalid report type.');
        if ($period >= '2026-10' && !DailyProduction::query()->where('period', $period)->where('source', 'google_sheets')->exists()) {
            return response()->json(['success'=>false,'message'=>"{$period} daily production requires Google Sheets sync. Baseline data is not used from October 2026 onward."], 409);
        }
        $fromPeriod = $mode === 'ytd' ? substr($period, 0, 4).'-01' : $period;
        $fromDate = $fromPeriod.'-01';
        $toDate = \Carbon\Carbon::createFromFormat('Y-m', $period)->endOfMonth()->toDateString();
        $daily = DailyProduction::query()->whereBetween('period', [$fromPeriod, $period])->where('source', 'google_sheets')
            ->whereNotNull('coal_getting_mt')->orderBy('production_date')->get(['production_date','coal_getting_mt']);
        $activities = \Illuminate\Support\Facades\DB::table('production_activity_details')->whereBetween('production_date', [$fromDate, $toDate])
            ->where('source', 'google_sheets')->where(function ($query): void {
                $query->whereNotNull('value')->orWhere('metric', 'overview_volume');
            })->get(['production_date','activity','activity_type','route','contractor','metric','value']);
        $dailyMap = [];
        $hasHaulingSummary = [];
        foreach ($daily as $row) {
            $date = $row->production_date->format('Y-m-d');
            $dailyMap[$date] = ['date'=>$date,'coal'=>(float) $row->coal_getting_mt,'ob'=>null,'hauling'=>null];
        }
        foreach ($activities as $row) {
            $date = substr((string) $row->production_date, 0, 10);
            $dailyMap[$date] ??= ['date'=>$date,'coal'=>null,'ob'=>null,'hauling'=>null];
            if ($row->activity === 'Coal Getting' && $row->metric === 'overview_volume') $dailyMap[$date]['coal'] = $row->value === null ? null : (float) $row->value;
            if ($row->activity === 'Coal Hauling' && $row->metric === 'overview_volume') {
                $dailyMap[$date]['hauling'] = $row->value === null ? null : (float) $row->value;
                $hasHaulingSummary[$date] = true;
            }
            if (strcasecmp((string) $row->activity, 'OB Removal') === 0) $dailyMap[$date]['ob'] = (float) ($dailyMap[$date]['ob'] ?? 0) + (float) $row->value;
            if (strcasecmp((string) $row->activity, 'Coal Hauling') === 0 && strcasecmp((string) $row->metric, 'quantity') === 0 && !isset($hasHaulingSummary[$date])) $dailyMap[$date]['hauling'] = (float) ($dailyMap[$date]['hauling'] ?? 0) + (float) $row->value;
        }
        // Match the reference daily COGP formula using only synced Google Sheets
        // inputs and imported D365 GL. Missing formula inputs remain unavailable.
        $activityRows = \Illuminate\Support\Facades\DB::table('production_activity_details')
            ->whereBetween('production_date', [$fromDate, $toDate])->where('source', 'google_sheets')
            ->get(['production_date','activity','activity_type','route','contractor','metric','value']);
        $periods = [];
        for ($cursor = \Carbon\Carbon::createFromFormat('Y-m', $fromPeriod); $cursor->lte(\Carbon\Carbon::createFromFormat('Y-m', $period)); $cursor->addMonth()) $periods[] = $cursor->format('Y-m');
        $accrualItems = \Illuminate\Support\Facades\DB::table('db_accrual_items')->whereIn('period', $periods)->get();
        $parameters = \Illuminate\Support\Facades\DB::table('db_daily_cogp_parameters')->whereIn('period', $periods)->get();
        $productionRows = DailyProduction::query()->whereBetween('period', [$fromPeriod, $period])->where('source', 'google_sheets')
            ->whereNotNull('coal_getting_mt')->orderBy('production_date')->get(['production_date','coal_getting_mt']);
        $miningEstimates = $dailyCogp->calculate($productionRows, $activityRows, $accrualItems, $parameters);

        // A last-day monthly hauling recap is not a daily contractor amount.
        $recapDates = [];
        foreach ($dailyMap as $date => $record) {
            if (substr($date, 0, 7) >= '2026-11' || !is_finite((float) ($record['hauling'] ?? NAN))) continue;
            $day = (int) substr($date, 8, 2);
            $lastDay = (int) \Carbon\Carbon::createFromFormat('Y-m-d', $date)->endOfMonth()->format('d');
            if ($day !== $lastDay) continue;
            $earlier = array_filter($dailyMap, static fn (array $item, string $itemDate): bool => substr($itemDate, 0, 7) === substr($date, 0, 7) && $itemDate < $date && is_finite((float) ($item['hauling'] ?? NAN)), ARRAY_FILTER_USE_BOTH);
            $sum = array_sum(array_map(static fn (array $item): float => (float) $item['hauling'], $earlier));
            if (count($earlier) >= 5 && $sum > 0 && $record['hauling'] >= $sum * 0.7 && $record['hauling'] <= $sum * 1.5) {
                $dailyMap[$date]['hauling'] = null;
                $recapDates[] = $date;
            }
        }
        $contractorCosts = $dailyCogp->calculateContractorHauling($activityRows, $accrualItems, $recapDates);

        $contractorAccounts = \Illuminate\Support\Facades\DB::table('cost_accounts')
            ->where('account_code', '5000400')
            ->orWhere('parent_code', '5000400')
            ->pluck('account_code')
            ->map(static fn ($code): string => trim((string) $code))
            ->all();
        $glRows = GlEntry::query()->where('source_type', 'd365')->whereBetween('entry_date', [$fromDate, $toDate])
            ->get(['entry_date','main_account','amount_reporting','costing_to','valuation_to','activity','location','department','group_activity']);
        $costByDate = [];
        $glMonths = [];
        $unmodeledContractorMonths = [];
        foreach ($glRows as $entry) {
            $date = $entry->entry_date?->format('Y-m-d');
            $code = trim((string) $entry->main_account);
            if (!$date || !preg_match('/^[5-9]/', $code) || !is_numeric($entry->amount_reporting)) continue;
            $amount = (float) $entry->amount_reporting;
            $month = substr($date, 0, 7);
            $glMonths[$month] = true;
            $mapping = $allocation->resolveGlEntry($entry);
            $costing = strtolower(trim((string) ($mapping['costing_to'] ?? $entry->costing_to)));
            $valuation = strtolower(trim((string) ($mapping['valuation_to'] ?? $entry->valuation_to)));
            $costingKey = preg_replace('/[\\s_-]+/', '', $costing);
            $costByDate[$date] ??= ['ga'=>0.0,'haulingGL'=>0.0];
            $isDirectHauling = preg_match('/^[56]/', $code) && !in_array($code, ['6000003','6000004'], true)
                && $costingKey === 'directexpense' && str_contains($valuation, 'haul');
            if ($isDirectHauling) {
                $costByDate[$date]['ga'] += $amount;
                continue;
            }
            if (in_array($code[0], ['7','8','9'], true) || preg_match('/direct.?expense|sell|market|mkt/i', $costing) || !str_contains($costing, 'haul')) continue;
            if (in_array($code, $contractorAccounts, true)) {
                if (!in_array($code, ['5000407','5000408','5000409','5000411'], true) && abs($amount) > 0.000001) $unmodeledContractorMonths[$month] = true;
                continue;
            }
            $costByDate[$date]['haulingGL'] += $amount;
        }

        $costDates = array_values(array_unique([...array_keys($dailyMap), ...array_keys($costByDate)]));
        sort($costDates);
        $costSeries = array_map(static function (string $date) use ($miningEstimates, $contractorCosts, $costByDate, $glMonths, $unmodeledContractorMonths, $recapDates): array {
            $mining = $miningEstimates[$date] ?? null;
            $hauling = $contractorCosts[$date] ?? null;
            $gl = $costByDate[$date] ?? ['ga'=>0.0,'haulingGL'=>0.0];
            $month = substr($date, 0, 7);
            $hasGl = isset($glMonths[$month]);
            $complete = $mining !== null && !$mining['missing'] && $hauling !== null && is_finite((float) ($hauling['amount'] ?? NAN))
                && $hasGl && !isset($unmodeledContractorMonths[$month]) && !in_array($date, $recapDates, true);
            return [
                'date'=>$date,
                'miningCogp'=>$mining && !$mining['missing'] ? $mining['cogp'] : null,
                'haulingContractor'=>$hauling['amount'] ?? null,
                'haulingGL'=>$hasGl ? $gl['haulingGL'] : null,
                'cogp'=>$complete ? $mining['cogp'] + $hauling['amount'] + $gl['haulingGL'] : null,
                'fuel'=>$mining && !$mining['missing'] ? $mining['fuel'] : null,
                'ga'=>$hasGl ? $gl['ga'] : null,
                'gaAvailable'=>$hasGl,
                'haulingMissing'=>$hauling['missing'] ?? [],
            ];
        }, $costDates);
        // The DB-sheet quantity rows are authoritative for contractor volumes.
        // In particular, BP volume is not an accrual row and must not be filtered out.
        $haulingEntities = \Illuminate\Support\Facades\DB::table('db_entity_volumes')
            ->whereBetween('period', [$fromPeriod, $period])
            ->whereIn('account_code', ['5000407', '5000408', '5000409'])
            ->get(['period', 'account_code', 'entity', 'qty']);
        $miningBreakdown = \Illuminate\Support\Facades\DB::table('db_mining_breakdown')
            ->whereBetween('period', [$fromPeriod, $period])
            ->orderBy('period')->orderBy('label')->get(['period','label','section','entity','amount_usd']);
        return response()->json(['success'=>true,'data'=>[
            'haulingEntities'=>$haulingEntities,'miningBreakdown'=>$miningBreakdown,
            'daily'=>array_values($dailyMap),'costs'=>$costSeries,
            'source'=>'Google Sheets production and DB cost parameters + D365 dated GL','reportType'=>$report,'mode'=>$mode,'period'=>$period,
            'sheetsLastSyncedAt'=>SystemConfig::get('sheetsSync', [])['last_synced_at'] ?? null,
        ]]);
    }

    public function overviewAllocation(Request $request, D365AllocationService $allocation, CostMatrixService $costMatrix): JsonResponse
    {
        [$period, $mode] = $this->periodMode($request);
        $report = (string) $request->query('report', 'external');
        abort_unless(in_array($report, ['internal','external'], true), 422, 'Invalid report type.');
        $group = (string) $request->query('group', 'account');
        abort_unless(in_array($group, ['location','activity','department'], true), 422, 'Invalid allocation grouping.');
        $from = $mode === 'ytd' ? substr($period, 0, 4).'-01' : $period;
        $rows = GlEntry::query()->where('source_type', 'd365')->whereBetween('period', [$from, $period])
            ->get(['main_account','amount_reporting','costing_to','valuation_to','activity','location','department','group_activity']);
        $totals = ['cogp'=>[],'expense'=>[],'all'=>[]];
        $mappingCache = [];
        $dimensionNames = [];
        if ($group !== 'account') {
            foreach (\Illuminate\Support\Facades\DB::table('d365_raw_records')->where('entity_key', 'dimension_values')->get(['payload']) as $record) {
                $dimension = json_decode((string) $record->payload, true);
                if (! is_array($dimension)) continue;
                $type = strtolower(trim((string) ($dimension['FinancialDimension'] ?? '')));
                $value = trim((string) ($dimension['DimensionValue'] ?? ''));
                $description = trim((string) ($dimension['Description'] ?? ''));
                if ($type !== $group || $value === '' || $description === '') continue;
                $dimensionNames[$value] ??= $description;
            }
        }
        foreach ($rows as $entry) {
            $code = (string) $entry->main_account;
            $key = implode('|', [(string)$entry->main_account,(string)$entry->activity,(string)$entry->location,(string)$entry->department,(string)$entry->group_activity]);
            $mapping = $mappingCache[$key] ??= $allocation->resolveGlEntry($entry);
            $entry->costing_to = $mapping['costing_to'] ?? $entry->costing_to;
            $entry->valuation_to = $mapping['valuation_to'] ?? $entry->valuation_to;
            if ($report === 'internal' && $code === '5000105' && preg_match('/wash|wp/i', (string) $entry->costing_to)) continue;
            $bucket = $costMatrix->reportBucket($entry);
            if ($bucket === null) continue;
            $dimensionCode = trim((string) ($entry->{$group} ?? ''));
            $dimension = $dimensionCode === ''
                ? 'Unspecified'
                : ($dimensionNames[$dimensionCode] ?? $dimensionCode);
            $amount = (float) $entry->amount_reporting;
            $totals[$bucket][$dimension] = ($totals[$bucket][$dimension] ?? 0) + $amount;
            $totals['all'][$dimension] = ($totals['all'][$dimension] ?? 0) + $amount;
        }
        return response()->json(['success'=>true,'data'=>['period'=>$period,'mode'=>$mode,'reportType'=>$report,'group'=>$group,'source'=>'D365 GL transactions','totals'=>$totals]]);
    }

    public function equipmentCost(Request $request, EquipmentCostService $service): JsonResponse
    {
        $period = (string) $request->query('period', '2026-10');
        $mode = (string) $request->query('mode', 'mtd');
        abort_unless((bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period), 422, 'Invalid period.');
        abort_unless(in_array($mode, ['mtd', 'ytd'], true), 422, 'Invalid mode.');
        return response()->json(['success'=>true,'data'=>$service->build($period, $mode)]);
    }

    public function saveEquipmentCostMapping(Request $request, string $activityCode): JsonResponse
    {
        abort_unless((bool) preg_match('/^4\d{6}$/', $activityCode), 422, 'Invalid D365 Activity code.');
        $validated = $request->validate([
            'target_activity' => ['nullable', 'string', 'max:128'],
        ]);

        \Illuminate\Support\Facades\DB::table('equipment_activity_mappings')->upsert(
            [['activity_code' => $activityCode, 'target_activity' => $validated['target_activity'] ?? null, 'created_at' => now(), 'updated_at' => now()]],
            ['activity_code'],
            ['target_activity', 'updated_at'],
        );

        return response()->json(['success' => true, 'activity_code' => $activityCode, 'target_activity' => $validated['target_activity'] ?? null]);
    }

    public function integration(): JsonResponse
    {
        $d365 = config('services.d365');
        $d365Configured = (bool) ($d365['enabled'] ?? false) && filled($d365['environment_url'] ?? null) && filled($d365['tenant_id'] ?? null) && filled($d365['client_id'] ?? null) && filled($d365['client_secret'] ?? null);
        $sheets = config('services.google_sheets');
        $sheetsConfigured = (bool) ($sheets['enabled'] ?? false) && filled($sheets['spreadsheet_id'] ?? null) && filled($sheets['credentials_path'] ?? null) && is_file($sheets['credentials_path']);
        $serviceAccountEmail = null;
        if ($sheetsConfigured) {
            try { $serviceAccountEmail = json_decode(file_get_contents($sheets['credentials_path']), true, 512, JSON_THROW_ON_ERROR)['client_email'] ?? null; } catch (\Throwable) { $sheetsConfigured = false; }
        }
        $sync = \App\Models\SystemConfig::get('sheetsSync', []);
        $autoSync = SystemConfig::get('d365AutoSync', []);
        if (is_string($autoSync)) $autoSync = json_decode($autoSync, true) ?? [];
        return response()->json(['success' => true, 'data' => ['d365' => ['status' => $d365Configured ? 'configured' : 'not-configured', 'mode' => $d365Configured ? 'environment config' : 'local snapshot', 'environmentUrl' => $d365['environment_url'] ?? null, 'entityName' => $d365['entity_name'] ?? null, 'autoSync' => (bool) ($autoSync['enabled'] ?? false)], 'googleSheets' => ['status' => $sheetsConfigured ? 'configured' : 'not-configured', 'mode' => 'Google Sheets API', 'spreadsheetId' => $sheets['spreadsheet_id'] ?? null, 'sheetName' => $sheets['sheet_name'] ?? 'Produksi', 'serviceAccountEmail' => $serviceAccountEmail, 'credentialStatus' => $sheetsConfigured ? 'Private key loaded on server' : 'Credential unavailable', 'lastSyncedAt' => $sync['last_synced_at'] ?? null, 'lastRows' => $sync['rows'] ?? null, 'automaticRefreshEnabled'=>(bool) ($sheets['auto_sync_enabled'] ?? false), 'automaticRefreshIntervalMinutes'=>(int) ($sheets['auto_sync_interval_minutes'] ?? 5), 'dynamicSnapshot'=>$sync['dynamic_snapshot'] ?? null], 'dataFreeze' => '2026-10-30', 'database' => ['glEntries' => \App\Models\GlEntry::count(), 'monthlyMetrics' => \App\Models\MonthlyMetric::count()]]]);
    }

    public function syncGoogleSheets(Request $request, GoogleSheetsProductionSync $sync): JsonResponse
    {
        $data = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        return response()->json(['success' => true, 'data' => $sync->sync($data['period'])]);
    }

    public function previewGoogleSheets(Request $request, GoogleSheetsProductionSync $sync): JsonResponse
    {
        $data = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        return response()->json(['success' => true, 'data' => $sync->preview($data['period'])]);
    }

    public function costPerMt(Request $request, CostPerMtService $service): JsonResponse
    {
        [$period, $mode] = $this->periodMode($request);
        $report = (string) $request->query('report', 'external');
        abort_unless(in_array($report, ['internal','external'], true), 422, 'Invalid report type.');
        return response()->json(['success' => true, 'data' => $service->build($period, $mode, $report)]);
    }

    public function excelCostExample(): JsonResponse
    {
        $period = (string) request()->query('period', '');
        if ($period >= '2026-10') {
            return response()->json(['success'=>true,'data'=>['abcMonthly'=>null,'cogpMonthly'=>null,'source'=>'Google Sheets sync has not imported the ABC Monthly / Calc COGP-COGS tabs for this period.','available'=>false]]);
        }
        $path = base_path('../baseline/reference_dump/excel-cost-example.static.json');
        if (!is_file($path)) {
            return response()->json(['success' => true, 'data' => ['abcMonthly' => null, 'cogpMonthly' => null]]);
        }

        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)['data'] ?? [];
        return response()->json(['success' => true, 'data' => [
            'abcMonthly' => $data['abcMonthly'] ?? null,
            'cogpMonthly' => $data['cogpMonthly'] ?? null,
        ]]);
    }

    public function dbCostSummary(Request $request, CostMatrixService $costs): JsonResponse
    {
        [$period, $mode] = $this->periodMode($request);
        $sync = SystemConfig::get('sheetsSync', []);
        $remarkValues = DbCostRemark::query()->where('period', $period)->get()
            ->mapWithKeys(static fn (DbCostRemark $remark): array => [$remark->entity_activity_key => $remark->remark])->all();
        $dashboardExcelPeriod = $sync['dashboard_excel_period'] ?? null;
        $activityRemarksByPeriod = $sync['dashboard_excel_remarks_by_period'] ?? [];
        $activityRemarks = $activityRemarksByPeriod[$period] ?? ($dashboardExcelPeriod === $period ? ($sync['dashboard_excel_remarks'] ?? []) : []);
        $yearStartLive = substr($period, 0, 4).'-10';
        $configuredPeriods = array_filter((array) ($sync['db_cost_periods'] ?? []), static fn (string $month): bool => $month >= $yearStartLive && $month <= $period);
        $storedPeriods = DbCostSummary::query()->whereBetween('period', [$yearStartLive, $period])->distinct()->orderBy('period')->pluck('period')->all();
        $syncedPeriods = array_values(array_unique(array_merge($configuredPeriods, $storedPeriods)));
        sort($syncedPeriods);
        if (in_array($period, $syncedPeriods, true)) {
            // This endpoint also feeds the month-range table, so return every
            // synchronized month through the selected period for both modes.
            $periods = array_values(array_filter($syncedPeriods, static fn (string $month): bool =>
                str_starts_with($month, substr($period, 0, 4).'-') && $month <= $period
            ));
            sort($periods);
            if (!$periods) $periods = [$period];
            $records = DbCostSummary::query()->whereIn('period', $periods)->get();
            $groups = [];
            foreach ($records as $record) {
                $key = json_encode([$record->entity, $record->activity], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!isset($groups[$key])) $groups[$key] = ['entity'=>$record->entity,'activity'=>$record->activity,'months'=>[],'sourceMonths'=>[],'glMonths'=>[]];
                $groups[$key]['months'][$record->period] = (float) ($groups[$key]['months'][$record->period] ?? 0) + (float) $record->amount;
                $groups[$key]['sourceMonths'][$record->period] = (float) ($groups[$key]['sourceMonths'][$record->period] ?? 0) + (float) $record->amount;
            }
            $volumeGroups = [];
            foreach (\Illuminate\Support\Facades\DB::table('db_entity_volumes')->whereIn('period', $periods)->get() as $volume) {
                $key = json_encode([$volume->entity, $volume->activity], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!isset($volumeGroups[$key])) $volumeGroups[$key] = ['entity'=>$volume->entity,'activity'=>$volume->activity,'months'=>[],'sourceMonths'=>[]];
                $volumeGroups[$key]['months'][$volume->period] = (float) $volume->qty;
                $volumeGroups[$key]['sourceMonths'][$volume->period] = 'Google Sheets DB';
            }
            $putVolume = static function (string $month, string $activity, string $entity, mixed $qty) use (&$volumeGroups): void {
                if ($qty === null || !is_numeric($qty)) return;
                $key = json_encode([$entity, $activity], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!isset($volumeGroups[$key])) $volumeGroups[$key] = ['entity'=>$entity,'activity'=>$activity,'months'=>[],'sourceMonths'=>[]];
                if (!array_key_exists($month, $volumeGroups[$key]['months'])) {
                    $volumeGroups[$key]['months'][$month] = (float) $qty;
                    $volumeGroups[$key]['sourceMonths'][$month] = 'Google Sheets DB';
                }
            };
            $loadingActivities = [
                'Coal Hauling BUA to WP'=>'Coal Loading at ROM to WP',
                'Coal Hauling BUA to Port'=>'Coal Loading at ROM to Port',
                'Coal Hauling WP to Port'=>'Coal Loading at WP to Port',
            ];
            foreach (\Illuminate\Support\Facades\DB::table('db_accrual_items')->whereIn('period', $periods)->where('account_code', '5000411')->whereNotNull('qty')->get(['period','entity','category','qty']) as $item) {
                $activity = $loadingActivities[$item->category] ?? null;
                if ($activity) $putVolume($item->period, $activity, $item->entity, $item->qty);
            }
            $loadingDetailRows = \Illuminate\Support\Facades\DB::table('production_activity_details')
                ->whereBetween('production_date', [$periods[0].'-01', \Carbon\Carbon::createFromFormat('Y-m', end($periods))->endOfMonth()->toDateString()])
                ->where('source', 'google_sheets')->where('activity', 'Coal Loading WP to Port')
                ->where('metric', 'quantity')->where('unit', 'MT')->whereNotNull('value')
                ->get(['production_date','contractor','value']);
            $loadingDetailVolumes = [];
            foreach ($loadingDetailRows as $row) {
                $entity = strtoupper((string) preg_replace('/^PT[.\s]*/i', '', trim((string) $row->contractor)));
                if ($entity !== 'BP') continue;
                $month = substr((string) $row->production_date, 0, 7);
                $key = $month.'|'.$entity;
                $loadingDetailVolumes[$key] = ($loadingDetailVolumes[$key] ?? 0.0) + (float) $row->value;
            }
            foreach ($loadingDetailVolumes as $key => $qty) {
                [$month, $entity] = explode('|', $key, 2);
                $putVolume($month, 'Coal Loading at WP to Port', $entity, $qty);
            }
            $this->mergeProductionHaulingVolumes($volumeGroups, $periods);
            $washMetrics = \Illuminate\Support\Facades\DB::table('monthly_metrics')->whereIn('period', $periods)->where('metric_key', 'washCoal')->get(['period','value']);
            foreach ($washMetrics as $metric) {
                $bpWashCost = $groups[json_encode(['BP','Washplant'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)] ?? null;
                if ($bpWashCost) $putVolume($metric->period, 'Washplant', 'BP', $metric->value);
            }
            $glPeriods = GlEntry::query()->whereIn('period', $periods)->where('period', '>=', '2026-10')->distinct()->pluck('period')->all();
            foreach ($glPeriods as $glPeriod) {
                $grand = $costs->build($glPeriod, 'mtd')['grandTotal'];
                foreach ([['Washplant', (float) $grand['valWP']], ['Loading BLC', (float) $grand['valPort']]] as [$activity, $amount]) {
                    foreach ($groups as &$group) {
                        if ($group['entity'] !== 'BP' || $group['activity'] !== $activity) continue;
                        $existing = (float) ($group['months'][$glPeriod] ?? 0);
                        $group['months'][$glPeriod] = $existing + $amount;
                        $group['glMonths'][$glPeriod] = (float) ($group['glMonths'][$glPeriod] ?? 0) + $amount;
                        break;
                    }
                    unset($group);
                }
            }
            $rows = [];
            foreach ($groups as $key => $group) {
                $amount = $mode === 'ytd'
                    ? array_sum(array_map('floatval', $group['months']))
                    : (float) ($group['months'][$period] ?? 0);
                $id = json_encode(['entity', $group['entity'], $group['activity']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $sourceAmount = $mode === 'ytd' ? array_sum(array_map('floatval', $group['sourceMonths'])) : (float) ($group['sourceMonths'][$period] ?? 0);
                $glAmount = $mode === 'ytd' ? array_sum(array_map('floatval', $group['glMonths'])) : (float) ($group['glMonths'][$period] ?? 0);
                $rows[] = ['id'=>$id,'entity'=>$group['entity'],'activity'=>$group['activity'],'component'=>1,'amount'=>$amount,'months'=>$group['months'],'sourceAmount'=>$sourceAmount,'sourceMonths'=>$group['sourceMonths'],'glAmount'=>$glAmount,'glMonths'=>$group['glMonths']];
            }
            $overheadAllocations = \Illuminate\Support\Facades\DB::table('google_sheets_inventory_cost_allocations')
                ->whereIn('period', $periods)->orderBy('period')->get()
                ->map(static fn ($allocation): array => [
                    'period'=>$allocation->period,
                    'poolUSD'=>(float) $allocation->overhead_pool_usd,
                    'ispRentUSD'=>(float) $allocation->isp_rent_usd,
                    'allocatedBuaUSD'=>(float) $allocation->allocated_bua_usd,
                    'allocatedWashUSD'=>(float) $allocation->allocated_wash_usd,
                    'allocatedPortUSD'=>(float) $allocation->allocated_port_usd,
                    'allocatedIspUSD'=>(float) $allocation->allocated_isp_usd,
                    'source'=>$allocation->source_sheet,
                    'sourceSyncedAt'=>$allocation->source_synced_at,
                ])->all();
            $rowPeriodsWithGl = array_values($glPeriods);
            return response()->json(['success'=>true,'data'=>[
                'period'=>$period,'mode'=>$mode,'dataSource'=>'Google Sheets DB sync','rows'=>$rows,'entityVolumes'=>array_values($volumeGroups),
                'overheadAllocations'=>$overheadAllocations,'remarks'=>$remarkValues,'activityRemarks'=>$activityRemarks,
                'dashboardExcelPeriod'=>$dashboardExcelPeriod,'glOverheadPeriods'=>$rowPeriodsWithGl,'syncedPeriods'=>$syncedPeriods,
            ]]);
        }

        if ($period >= '2026-10') {
            return response()->json(['success'=>true,'data'=>[
                'period'=>$period,'mode'=>$mode,'dataSource'=>'live-data-not-synced','rows'=>[],
                'overheadAllocations'=>[],'remarks'=>$remarkValues,'activityRemarks'=>$activityRemarks,
                'dashboardExcelPeriod'=>$dashboardExcelPeriod,'glOverheadPeriods'=>[],'syncedPeriods'=>$syncedPeriods,
            ]]);
        }

        $path = base_path("../baseline/reference_dump/db-cost-summary_{$period}_{$mode}.json");
        if (!is_file($path)) {
            return response()->json(['success' => true, 'data' => ['period' => $period, 'mode' => $mode, 'dataSource' => 'baseline', 'rows' => [], 'remarks' => $remarkValues, 'activityRemarks' => []]]);
        }

        $payload = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)['data'] ?? [];
        $rows = array_map(function (array $row) use ($period, $mode): array {
            $months = $row['months'] ?? [];
            if ($mode === 'ytd') {
                $amount = array_sum(array_map('floatval', array_filter($months, static fn ($value, $month): bool => $month <= $period, ARRAY_FILTER_USE_BOTH)));
            } else {
                $amount = (float) ($months[$period] ?? 0);
            }
            return [
                'id' => $row['id'] ?? null,
                'entity' => $row['entity'] ?? null,
                'activity' => $row['activity'] ?? null,
                'component' => $row['component'] ?? null,
                'amount' => $amount,
                'months' => $months,
            ];
        }, $payload['rows'] ?? []);
        $volumePeriods = $mode === 'ytd'
            ? array_map(static fn (int $month): string => substr($period, 0, 4).'-'.str_pad((string) $month, 2, '0', STR_PAD_LEFT), range(1, (int) substr($period, 5, 2)))
            : [$period];
        $volumeGroups = [];
        foreach (DB::table('db_entity_volumes')->whereIn('period', $volumePeriods)->get(['period','entity','activity','qty']) as $volume) {
            $key = json_encode([$volume->entity, $volume->activity], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!isset($volumeGroups[$key])) $volumeGroups[$key] = ['entity'=>$volume->entity,'activity'=>$volume->activity,'months'=>[],'sourceMonths'=>[]];
            $volumeGroups[$key]['months'][$volume->period] = (float) ($volumeGroups[$key]['months'][$volume->period] ?? 0) + (float) $volume->qty;
            $volumeGroups[$key]['sourceMonths'][$volume->period] = 'Google Sheets DB';
        }
        $this->mergeProductionHaulingVolumes($volumeGroups, $volumePeriods);

        return response()->json(['success' => true, 'data' => [
            'period' => $period,
            'mode' => $mode,
            'dataSource' => 'db-cost-summary baseline',
            'rows' => $rows,
            'entityVolumes' => array_values($volumeGroups),
            'remarks' => array_merge($payload['remarks'] ?? [], $remarkValues),
            'activityRemarks' => [],
            'glOverheadPeriods' => $payload['glOverheadPeriods'] ?? [],
        ]]);
    }

    /** Prefer contractor-level Production sheet hauling quantities, with DB entity volumes as fallback. */
    private function mergeProductionHaulingVolumes(array &$volumeGroups, array $periods): void
    {
        if (!$periods) return;
        $routes = [
            'bua to washing plant' => 'Coal Hauling ROM BUA to WP',
            'bua to port' => 'Coal Hauling ROM BUA to Port',
            'washing plant to port' => 'Coal Hauling WP to Port',
        ];
        $rows = DB::table('production_activity_details')
            ->whereBetween('production_date', [reset($periods).'-01', \Carbon\Carbon::createFromFormat('Y-m', end($periods))->endOfMonth()->toDateString()])
            ->where('source', 'google_sheets')
            ->where('activity', 'Coal Hauling')
            ->where('metric', 'quantity')
            ->where('unit', 'MT')
            ->whereNotNull('value')
            ->get(['production_date','route','contractor','value']);

        $daily = [];
        foreach ($rows as $row) {
            $routeKey = strtolower(trim(preg_replace('/\\s+/', ' ', (string) $row->route)));
            $activity = $routes[$routeKey] ?? null;
            if (!$activity || !is_numeric($row->value)) continue;
            $entity = strtoupper(trim((string) preg_replace('/^PT[.\\s]*/i', '', (string) $row->contractor)));
            $entity = trim((string) preg_replace('/\\s*\\(WP\\)\\s*$/i', '', $entity));
            if (!in_array($entity, ['HRS','BP','SMA'], true)) continue;
            $date = (string) $row->production_date;
            $month = substr((string) $row->production_date, 0, 7);
            $daily[$date] ??= ['period'=>$month,'entities'=>[],'routes'=>[]];
            $daily[$date]['entities'][$activity][$entity] = ($daily[$date]['entities'][$activity][$entity] ?? 0.0) + (float) $row->value;
            $daily[$date]['routes'][$activity] = ($daily[$date]['routes'][$activity] ?? 0.0) + (float) $row->value;
        }

        $coalByDate = DB::table('production_activity_details')
            ->whereBetween('production_date', [reset($periods).'-01', \Carbon\Carbon::createFromFormat('Y-m', end($periods))->endOfMonth()->toDateString()])
            ->where('source', 'google_sheets')->where('activity', 'Coal Getting')
            ->where('metric', 'overview_volume')->where('unit', 'MT')->pluck('value', 'production_date')->all();

        ksort($daily);
        $monthly = $observed = [];
        foreach ($daily as $date => $entry) {
            $period = $entry['period'];
            $routeValues = $entry['routes'];
            $total = array_sum($routeValues);
            $before = $observed[$period] ?? [];
            $matches = 0;
            foreach (array_values($routes) as $activity) {
                $value = $routeValues[$activity] ?? 0;
                $previous = $before[$activity] ?? 0;
                if ($value > 0 && $previous > 0 && $value >= $previous * 0.7 && $value <= $previous * 1.5) $matches++;
            }
            $isLastDay = \Carbon\Carbon::parse($date)->endOfMonth()->toDateString() === $date;
            $rawCoal = $coalByDate[$date] ?? null;
            $isRecap = $period < '2026-11' && $total > 0 && $isLastDay && ($rawCoal === null || $matches >= 2);
            if ($isRecap) {
                $monthly[$period] = $entry['entities'];
                continue;
            }
            foreach ($entry['entities'] as $activity => $entities) foreach ($entities as $entity => $qty) {
                $monthly[$period][$activity][$entity] = ($monthly[$period][$activity][$entity] ?? 0.0) + $qty;
            }
            foreach ($routeValues as $activity => $qty) $observed[$period][$activity] = ($observed[$period][$activity] ?? 0.0) + $qty;
        }

        foreach ($monthly as $month => $activities) foreach ($activities as $activity => $entities) foreach ($entities as $entity => $qty) {
            $key = json_encode([$entity, $activity], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!isset($volumeGroups[$key])) $volumeGroups[$key] = ['entity'=>$entity,'activity'=>$activity,'months'=>[],'sourceMonths'=>[]];
            $volumeGroups[$key]['months'][$month] = $qty;
            $volumeGroups[$key]['sourceMonths'][$month] = 'Google Sheets Production';
        }
    }

    public function saveDbCostRemark(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => ['required', 'string', 'max:500'],
            'period' => ['required', 'date_format:Y-m'],
            'remark' => ['nullable', 'string', 'max:2000'],
        ]);
        if (trim((string) ($validated['remark'] ?? '')) === '') {
            DbCostRemark::query()->where('period', $validated['period'])->where('entity_activity_key', $validated['id'])->delete();
            return response()->json(['success' => true, 'data' => $validated]);
        }
        DbCostRemark::updateOrCreate(
            ['period'=>$validated['period'], 'entity_activity_key'=>$validated['id']],
            ['remark'=>$validated['remark']]
        );
        return response()->json(['success' => true, 'data' => $validated]);
    }

    public function variance(Request $request, CostMatrixService $service): JsonResponse
    {
        [$period, $mode] = $this->periodMode($request);
        $report = (string) $request->query('report', 'external');
        abort_unless(in_array($report, ['internal','external'], true), 422, 'Invalid report type.');
        $previous = date('Y-m', strtotime($period . '-01 -1 month'));
        // Variance is a month-to-month report. The global MTD/YTD toggle must
        // not turn the current side into YTD while the previous side stays MTD.
        $current = $service->build($period, 'mtd', true, $report);
        $prior = $service->build($previous, 'mtd', true, $report);
        $variance = [];
        $location = trim((string) $request->query('location', 'allCost'));
        $currentRows = collect($current['rows'])->keyBy('code');
        $priorRows = collect($prior['rows'])->keyBy('code');
        $hasCurrent = ($current['dataSource'] ?? 'none') !== 'none' || !empty($current['accrualPeriods']);
        $hasPrevious = ($prior['dataSource'] ?? 'none') !== 'none' || !empty($prior['accrualPeriods']);
        $varianceFields = ['allCost', 'costMining', 'costHaulingBUAToWP', 'costHaulingBUAToPort', 'costHaulingWPToPort', 'costWP', 'costPort', 'valMining', 'valHauling', 'valWP', 'valPort', 'directGA', 'sellingExpense', 'financeCost', 'royaltyCost'];
        abort_unless(in_array($location, $varianceFields, true), 422, 'Invalid variance category.');
        $remarks = CostVarianceRemark::period($period)->where('category', $location)->get()->keyBy('account_code');
        $cogpFields = ['costMining', 'costHaulingBUAToWP', 'costHaulingBUAToPort', 'costHaulingWPToPort', 'costWP', 'costPort'];
        // Valuation allocations are Direct Expense columns. directGA already
        // includes Not Valuated, so do not add valNotValuated a second time.
        $directFields = ['valMining', 'valHauling', 'valWP', 'valPort', 'directGA', 'sellingExpense', 'financeCost', 'royaltyCost'];
        $sumFields = static fn (array $source, array $fields): float => array_sum(array_map(static fn (string $field): float => (float) ($source[$field] ?? 0), $fields));
        foreach ($currentRows->keys()->merge($priorRows->keys())->unique() as $code) {
            $row = $currentRows->get($code);
            $old = $priorRows->get($code);
            $sourceRow = $row ?? $old;
            $base = $hasPrevious ? (float) ($old[$location] ?? 0) : null;
            $currentValue = $hasCurrent ? (float) ($row[$location] ?? 0) : null;
            $delta = $base !== null && $currentValue !== null ? $currentValue - $base : null;
            $variance[] = ['code' => $code, 'name' => $sourceRow['name'], 'current' => $currentValue, 'previous' => $base, 'change' => $delta, 'changePct' => $delta === null || $base == 0.0 ? null : $delta / abs($base) * 100,
                'categories' => ['current'=>['cogp'=>$hasCurrent ? $sumFields($row ?? [], $cogpFields) : null,'direct'=>$hasCurrent ? $sumFields($row ?? [], $directFields) : null], 'previous'=>['cogp'=>$hasPrevious ? $sumFields($old ?? [], $cogpFields) : null,'direct'=>$hasPrevious ? $sumFields($old ?? [], $directFields) : null]],
                'remark' => $remarks->get($code)?->remark, 'isParent' => $sourceRow['isParent']];
        }
        $locationOptions = $varianceFields;
        return response()->json(['success' => true, 'data' => ['period' => $period, 'previousPeriod' => $previous, 'reportType'=>$report, 'current' => $current, 'previous' => $prior, 'hasCurrent'=>$hasCurrent, 'hasPrevious'=>$hasPrevious, 'rows' => $variance, 'locations' => $locationOptions]]);
    }

    public function saveVarianceRemark(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'category' => ['required', 'in:allCost,costMining,costHaulingBUAToWP,costHaulingBUAToPort,costHaulingWPToPort,costWP,costPort,valMining,valHauling,valWP,valPort,directGA,sellingExpense,financeCost,royaltyCost'],
            'account_code' => ['required', 'string', 'max:20'],
            'remark' => ['nullable', 'string', 'max:2000'],
        ]);
        $remark = CostVarianceRemark::updateOrCreate(
            ['period' => $validated['period'], 'category' => $validated['category'], 'account_code' => $validated['account_code']],
            ['remark' => $validated['remark'] ?? '']
        );
        return response()->json(['success' => true, 'data' => ['id' => $remark->id, 'updated_at' => $remark->updated_at]]);
    }

    private function periodMode(Request $request): array
    {
        $period = (string) $request->query('period', '2026-10');
        $mode = (string) $request->query('mode', 'mtd');
        abort_unless((bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period), 422, 'Invalid period.');
        abort_unless(in_array($mode, ['mtd', 'ytd'], true), 422, 'Invalid mode.');
        return [$period, $mode];
    }
}

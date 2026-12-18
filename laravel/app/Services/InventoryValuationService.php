<?php

namespace App\Services;

use App\Models\InventoryManualInput;
use App\Models\InventoryOpening;
use App\Models\GlEntry;
use Illuminate\Support\Facades\DB;

class InventoryValuationService
{
    public function build(string $period, string $mode = 'mtd', string $reportType = 'external'): array
    {
        $reportType = $reportType === 'internal' ? 'internal' : 'external';
        if ($reportType === 'external' && $period === '2026-10' && in_array($mode, ['mtd', 'ytd'], true)) {
            return $this->closedExternalOctoberSnapshot($mode);
        }
        if ($reportType === 'internal') {
            $internal = app(InternalWaInventoryService::class)->build($period, $mode);
            if ($internal['available']) return $internal;
            if ($period >= '2026-10') throw new \RuntimeException("{$period} Internal Inventory Valuation requires synced Google Sheets WA COGP-COGS data for every month from January. Missing: ".implode(', ', $internal['missingPeriods']).'.');
        }
        if ($period >= '2026-10' && in_array($mode, ['mtd', 'ytd'], true)) {
            $dynamic = $this->buildLiveFromSources($period, $mode, $reportType);
            if ($dynamic !== null) return $dynamic;
            throw new \RuntimeException("{$period} inventory overview requires live opening balances, Google Sheets movements, and imported D365 GL data. Baseline data is not used from October 2026 onward.");
        }
        $baseline = base_path("../baseline/reference_dump/inventory-valuation_{$period}_{$mode}.json");
        if (is_file($baseline)) {
            $data = json_decode(file_get_contents($baseline), true, 512, JSON_THROW_ON_ERROR)['data'];
            $data = $this->applyManualInputs($data, $period, $mode);
            $data['reportType'] = $reportType;
            return $data;
        }
        $source = base_path('../data_snapshot/extracted/inventory_movements.json');
        $movements = is_file($source) ? json_decode(file_get_contents($source), true, 512, JSON_THROW_ON_ERROR)['periods'] ?? [] : [];
        $balances = [];
        foreach (InventoryOpening::all() as $opening) {
            $balances[$opening->location] = ['location' => $opening->location, 'qtyMT' => (float) $opening->qty_mt, 'valueUSD' => (float) $opening->value_usd];
        }
        foreach ($movements as $month => $data) {
            if ($month > $period) break;
            $this->add($balances, 'bua', $data['coalMinedMT'] ?? 0, $data['buaAdjustments']['coalProduced']['valueUSD'] ?? 0);
            $this->move($balances, 'bua', 'nonWash', $data['buaToNonWashMT'] ?? 0);
            $this->move($balances, 'bua', 'washed', $data['washFeedMT'] ?? 0);
            $this->move($balances, 'bua', 'port', $data['buaToPortMT'] ?? 0);
            $this->move($balances, 'nonWash', 'port', $data['nonWashToPortMT'] ?? 0);
            $this->move($balances, 'washed', 'port', $data['washedToPortMT'] ?? 0);
            $this->add($balances, 'washed', -($data['washRejectMT'] ?? 0));
            $this->add($balances, 'highAsh', ($data['washRejectToHighAshMT'] ?? 0) - ($data['highAshDisposalMT'] ?? 0));
            $this->add($balances, 'port', -($data['portSalesMT'] ?? 0) - ($data['portToMgmMT'] ?? 0) - ($data['portToKunzMT'] ?? 0));
            $this->add($balances, 'kunz', $data['portToKunzMT'] ?? 0);
            $this->add($balances, 'kunz', -($data['kunzSalesMT'] ?? 0));
        }
        foreach ($balances as &$balance) $balance['costPerMT'] = $balance['qtyMT'] == 0.0 ? null : $balance['valueUSD'] / $balance['qtyMT'];
        $data = $this->applyManualInputs(['currency' => 'USD', 'period' => $period, 'dataSource' => 'workbook', 'locations' => array_values($balances)], $period, $mode);
        $data['reportType'] = $reportType;
        return $data;
    }

    /** Roll inventory forward from the September historical close using only live month data. */
    private function buildLiveFromSources(string $period, string $mode, string $reportType = 'external'): ?array
    {
        $cutover = '2026-10';
        if ($period < $cutover) return null;
        if ($reportType === 'external' && $period === '2026-10') return $this->closedExternalOctoberSnapshot('mtd');
        if ($period === $cutover) {
            $september = base_path('../baseline/reference_dump/inventory-valuation_2026-09_mtd.json');
            if (!is_file($september)) return null;
            $openingData = json_decode(file_get_contents($september), true, 512, JSON_THROW_ON_ERROR)['data'];
        } else {
            $previousPeriod = date('Y-m', strtotime($period.'-01 -1 month'));
            $openingData = $this->buildLiveFromSources($previousPeriod, 'mtd', $reportType);
            if ($openingData === null) return null;
        }
        $month = $this->buildLiveMonthFromSources($period, $openingData, $reportType);
        if ($month === null || $mode === 'mtd') return $month;
        return $this->buildLiveYtdFromSources($period, $month, $reportType);
    }

    /** Return the approved closed October workbook snapshot without reapplying live GL or manual inputs. */
    private function closedExternalOctoberSnapshot(string $mode): array
    {
        $snapshotPath = base_path('../baseline/reference_dump/inventory-valuation_2026-10_external_closed.json');
        $contents = is_file($snapshotPath) ? file_get_contents($snapshotPath) : false;
        if ($contents === false) throw new \RuntimeException('The October External closed-period snapshot from the 1.1 handover is missing.');
        $snapshot = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $contents), true, 512, JSON_THROW_ON_ERROR);
        $baselinePath = base_path('../baseline/reference_dump/inventory-valuation_2026-09_ytd.json');
        $baseline = is_file($baselinePath) ? json_decode(file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR)['data'] : [];
        $baselineStages = collect($baseline['stages'] ?? [])->keyBy('id');
        $monthlyStages = collect($snapshot['stages'] ?? [])->keyBy('id');
        $periodStages = [];
        foreach ($monthlyStages as $id => $raw) {
            $rows = $raw['rows'] ?? [];
            $available = collect($rows)->firstWhere('type', 'available') ?? [];
            $stage = $raw;
            $stage['location'] = $raw['name'] ?? $id;
            $stage['includedInQuantityTotal'] = (bool) ($raw['includedInTotal'] ?? true);
            $stage['includedInValueTotal'] = (bool) ($raw['includedInTotal'] ?? true);
            $stage['availableQtyMT'] = (float) ($available['qtyMT'] ?? 0);
            $stage['availableValueUSD'] = (float) ($available['valueUSD'] ?? 0);
            $stage['movingAverageRateUSD'] = (float) ($available['rateUSD'] ?? ($stage['endingQtyMT'] ? $stage['endingValueUSD'] / $stage['endingQtyMT'] : 0));
            $stage['endingRateUSD'] = (float) ($stage['endingQtyMT'] ? $stage['endingValueUSD'] / $stage['endingQtyMT'] : 0);
            $stage['costSource'] = 'workbook';
            $stage['quantitySource'] = 'workbook';
            $rows = $stage['rows'];
            if ($mode === 'ytd') {
                $prior = $baselineStages->get($id, []);
                foreach (['inflowQtyMT','receiptValueUSD','addedCostUSD','outflowQtyMT','outflowValueUSD','adjustmentQtyMT','adjustmentValueUSD'] as $field) {
                    $stage[$field] = (float) ($prior[$field] ?? 0) + (float) ($stage[$field] ?? 0);
                }
                $stage['beginningQtyMT'] = (float) ($prior['beginningQtyMT'] ?? $stage['beginningQtyMT'] ?? 0);
                $stage['beginningValueUSD'] = (float) ($prior['beginningValueUSD'] ?? $stage['beginningValueUSD'] ?? 0);
                $stage['rows'] = array_merge($prior['rows'] ?? [], array_map(static function (array $row): array {
                    $row['label'] = '2026-10 — '.($row['label'] ?? 'Movement');
                    return $row;
                }, array_values(array_filter($rows, static fn (array $row): bool => !in_array($row['type'] ?? '', ['opening','closing'], true)))));
                $stage['rows'][] = ['label'=>'Closing balance','qtyMT'=>$stage['endingQtyMT'],'valueUSD'=>$stage['endingValueUSD'],'rateUSD'=>$stage['endingRateUSD'],'type'=>'closing'];
            }
            $periodStages[] = $stage;
        }

        $history = array_values(array_filter($baseline['history'] ?? [], static fn (array $row): bool => ($row['period'] ?? '') < '2026-10'));
        $history[] = ['period'=>'2026-10','totalEndingQtyMT'=>(float) ($snapshot['totalEndingQtyMT'] ?? 0),
            'totalEndingValueUSD'=>(float) ($snapshot['totalEndingValueUSD'] ?? 0),'cogsShippedQtyMT'=>0,'cogsShippedValUSD'=>0,
            'hasCostData'=>true,'costSource'=>'workbook','quantitySource'=>'workbook','issues'=>$snapshot['issues'] ?? []];
        $bua = collect($periodStages)->firstWhere('id', 'bua') ?? [];
        $bua['period'] = '2026-10';
        $buaHistory = array_values(array_filter($baseline['buaHistory'] ?? [], static fn (array $row): bool => ($row['period'] ?? '') < '2026-10'));
        if ($bua) $buaHistory[] = $bua;

        $manualInputs = InventoryManualInput::query()->where('period','2026-10')->where('status','active')->get()->map(static fn (InventoryManualInput $input): array => [
            'id'=>$input->id,'period'=>$input->period,'location'=>$input->location,'type'=>$input->input_type,
            'input_type'=>$input->input_type,'qty_mt'=>(float) $input->qty_mt,'qtyMT'=>(float) $input->qty_mt,
            'adjustment_usd'=>(float) ($input->adjustment_usd ?? 0),'valueUSD'=>(float) ($input->adjustment_usd ?? 0),
            'reference'=>$input->reference,'position'=>$input->position,'status'=>$input->status,
            'reconciliationStatus'=>'Retained; not applied to the closed-period snapshot',
        ])->all();

        return array_merge($snapshot, [
            'period'=>'2026-10','periodKey'=>'2026-10','mode'=>$mode,'reportType'=>'external',
            'startPeriod'=>'2026-01','rangeStart'=>$mode === 'ytd' ? '2026-01' : '2026-10',
            'stages'=>$periodStages,'history'=>$history,'buaHistory'=>$buaHistory,
            'dataSource'=>'1.1-closed-period-workbook-snapshot','quantitySource'=>'workbook','costSource'=>'workbook',
            'dynamicSourceStatus'=>'closed-snapshot','shippingApplied'=>false,
            'reportBasis'=>'External October 2026 uses the closed-period snapshot from the 15 December 2026 handover package. The exported snapshot itself retains isProvisional=true; that source status is preserved. Live movements, D365 GL, and stored manual adjustments do not recalculate this month.',
            'manualInputs'=>$manualInputs,'manualAdjustmentReconciliation'=>$manualInputs,
            'totalEndingQtyMT'=>(float) ($snapshot['totalEndingQtyMT'] ?? 0),
            'totalEndingValueUSD'=>(float) ($snapshot['totalEndingValueUSD'] ?? 0),
        ]);
    }

    private function buildLiveMonthFromSources(string $period, array $openingData, string $reportType = 'external'): ?array
    {
        $template = $openingData;
        $movementRows = DB::table('inventory_movements')->where('period', $period)->where('source', 'google_sheets')->get();
        $productionRows = DB::table('daily_production')->where('period', $period)->where('source', 'google_sheets')->count();
        $glRows = GlEntry::where('period', $period)->where('source_type', 'd365')->count();
        if ($movementRows->isEmpty() || $productionRows === 0 || $glRows === 0) return null;

        // Inventory costing in the reference uses only synced GL rows; monthly
        // DB-derived auto accruals belong in Report Cost/Financial Statements.
        $costMatrix = app(CostMatrixService::class)->build($period, 'mtd', false, $reportType);
        $cost = $costMatrix['grandTotal'];
        $costs = [
            'bua' => (float) ($cost['costMining'] ?? 0),
            'nonWash' => (float) ($cost['costHaulingBUAToWP'] ?? 0),
            'washed' => (float) ($cost['costWP'] ?? 0),
            'port' => (float) ($cost['costHaulingBUAToPort'] ?? 0) + (float) ($cost['costHaulingWPToPort'] ?? 0) + (float) ($cost['costPort'] ?? 0),
        ];
        $opening = collect($openingData['stages'] ?? [])->keyBy('id');
        $stages = collect($template['stages'] ?? [])->keyBy('id');
        // Route quantities that have left BUA/Wash but have not reached BP PORT
        // are still company inventory. Keep them as their own visible locations
        // so totals and the composition chart include them exactly once.
        foreach ([
            'transitBuaWp' => 'In Transit BUA to WP',
            'transitBuaPort' => 'In Transit BUA to Port',
            'transitWpPort' => 'In Transit WP to Port',
            'transitDirectPort' => 'Coal in Transit from BP Port to Mother Vessel',
        ] as $id => $name) {
            if (!$stages->has($id)) {
                $prototype = $stages->get('transitPort') ?? $stages->get('port') ?? [];
                $stages->put($id, array_merge($prototype, [
                    'id' => $id,
                    'name' => $name,
                    'location' => $name,
                    'includedInQuantityTotal' => true,
                    'includedInValueTotal' => true,
                ]));
            }
        }
        $qty = $amount = [];
        foreach ($stages as $id => $stage) {
            $prior = $opening->get($id);
            $qty[$id] = (float) ($prior['endingQtyMT'] ?? 0);
            $amount[$id] = (float) ($prior['endingValueUSD'] ?? 0);
        }
        $transitOpenings = $openingData['liveTransitBalances'] ?? [];
        foreach (['transitBuaWp','transitBuaPort','transitWpPort','transitDirectPort'] as $id) {
            $qty[$id] = (float) ($transitOpenings[$id]['qtyMT'] ?? 0);
            $amount[$id] = (float) ($transitOpenings[$id]['valueUSD'] ?? 0);
        }
        $availableSnapshots = [];
        $activity = [
            'bua'=>['in'=>0.0,'receipt'=>0.0,'cost'=>0.0,'out'=>0.0,'outValue'=>0.0,'adjust'=>0.0,'adjustValue'=>0.0],
            'nonWash'=>['in'=>0.0,'receipt'=>0.0,'cost'=>0.0,'out'=>0.0,'outValue'=>0.0,'adjust'=>0.0,'adjustValue'=>0.0],
            'washed'=>['in'=>0.0,'receipt'=>0.0,'cost'=>0.0,'out'=>0.0,'outValue'=>0.0,'adjust'=>0.0,'adjustValue'=>0.0],
            'highAsh'=>['in'=>0.0,'receipt'=>0.0,'cost'=>0.0,'out'=>0.0,'outValue'=>0.0,'adjust'=>0.0,'adjustValue'=>0.0],
            'port'=>['in'=>0.0,'receipt'=>0.0,'cost'=>0.0,'out'=>0.0,'outValue'=>0.0,'adjust'=>0.0,'adjustValue'=>0.0],
            'transitBuaWp'=>['in'=>0.0,'receipt'=>0.0,'cost'=>0.0,'out'=>0.0,'outValue'=>0.0,'adjust'=>0.0,'adjustValue'=>0.0],
            'transitBuaPort'=>['in'=>0.0,'receipt'=>0.0,'cost'=>0.0,'out'=>0.0,'outValue'=>0.0,'adjust'=>0.0,'adjustValue'=>0.0],
            'transitWpPort'=>['in'=>0.0,'receipt'=>0.0,'cost'=>0.0,'out'=>0.0,'outValue'=>0.0,'adjust'=>0.0,'adjustValue'=>0.0],
        ];
        foreach ($stages as $id => $_stage) $activity[$id] ??= ['in'=>0.0,'receipt'=>0.0,'cost'=>0.0,'out'=>0.0,'outValue'=>0.0,'adjust'=>0.0,'adjustValue'=>0.0];
        $manualAdjustments = InventoryManualInput::query()
            ->where('period', $period)->where('status', 'active')->where('input_type', 'adjustment')
            ->orderBy('id')->get()->groupBy('location');
        $manualRows = [];
        $closingAdjustmentLocations = array_fill_keys(['bua','nonWash','washed','port'], true);
        $closingAdjustments = [];
        $applyManualAdjustment = function (string $id, string $position) use (&$qty, &$amount, &$activity, &$manualRows, &$closingAdjustments, $closingAdjustmentLocations, $manualAdjustments): void {
            foreach ($manualAdjustments->get($id, collect()) as $input) {
                $inputPosition = $input->position ?: (in_array($id, ['kunz', 'transitPort', 'transitKunz', 'transitBuaWp', 'transitBuaPort', 'transitWpPort'], true) ? 'before' : 'after');
                if ($inputPosition !== $position) continue;
                $adjustmentQty = (float) $input->qty_mt;
                $adjustmentValue = (float) ($input->adjustment_usd ?? 0);
                $qty[$id] = ($qty[$id] ?? 0.0) + $adjustmentQty;
                $amount[$id] = ($amount[$id] ?? 0.0) + $adjustmentValue;
                $activity[$id]['adjust'] += $adjustmentQty;
                $activity[$id]['adjustValue'] += $adjustmentValue;
                if ($position === 'after' && isset($closingAdjustmentLocations[$id])) {
                    $closingAdjustments[$id]['qty'] = ($closingAdjustments[$id]['qty'] ?? 0.0) + $adjustmentQty;
                    $closingAdjustments[$id]['value'] = ($closingAdjustments[$id]['value'] ?? 0.0) + $adjustmentValue;
                }
                $manualRows[$id][] = ['label'=>'Manual adjustment · '.$input->reference,'qtyMT'=>$adjustmentQty,'valueUSD'=>$adjustmentValue,'rateUSD'=>abs($adjustmentQty) > 0.000001 ? $adjustmentValue / $adjustmentQty : null,'type'=>'adjustment','source'=>'manual_input','position'=>$position];
            }
        };

        $sum = fn (callable $filter): float => (float) $movementRows->filter($filter)->sum(fn ($row) => (float) $row->qty_mt);
        $routeQty = function (string $location, string $route, string $type) use ($movementRows): float {
            return (float) $movementRows->filter(function ($row) use ($location, $route, $type): bool {
                $meta = json_decode((string) $row->metadata, true) ?: [];
                return $row->location === $location && $row->movement_type === $type && ($meta['route'] ?? '') === $route;
            })->sum(fn ($row) => abs((float) $row->qty_mt));
        };
        $sheetCoalGetting = DB::table('monthly_metrics')->where('metric_key', 'coalGetting')->where('period', $period)->value('value');
        $mined = max(0, $sheetCoalGetting !== null ? (float) $sheetCoalGetting : $sum(fn ($r) => $r->location === 'bua' && $r->movement_type === 'coalMined'));
        // The same route quantity is recorded once at each location: out at BUA,
        // in at Non Wash. It is a single transfer in the stock flow.
        $buaToWp = $routeQty('bua', 'BUA to Washing Plant', 'transfer_out'); // hauled/arrived quantity
        $loadingBuaWpMetric = DB::table('monthly_metrics')->where('metric_key', 'loadingBuaWp')->where('period', $period)->value('value');
        $buaLoadedWp = max(0, $loadingBuaWpMetric !== null ? (float) $loadingBuaWpMetric : 0.0);
        $buaLoadedPort = $routeQty('bua', 'BUA to Port', 'transfer_out');
        $buaArrivedPort = $routeQty('transitBuaPort', 'BUA to Port', 'transfer_out');
        $wpLoadedPort = $routeQty('washed', 'Washing Plant to Port', 'transfer_out');
        $wpArrivedPort = $routeQty('transitWpPort', 'Washing Plant to Port', 'transfer_out');
        $feed = max(0, -$sum(fn ($r) => $r->location === 'nonWash' && $r->movement_type === 'washFeed'));
        $sheetClean = DB::table('monthly_metrics')->where('metric_key', 'washCoal')->where('period', $period)->value('value');
        if ($sheetClean === null) {
            $sheetClean = DB::table('production_activity_details')->whereBetween('production_date', [$period.'-01', date('Y-m-t', strtotime($period.'-01'))])
                ->where('source', 'google_sheets')->where('activity', 'Coal Wash')->where('metric', 'Clean Cooking')->sum('value');
        }
        $clean = max(0, $sheetClean !== null ? (float) $sheetClean : $sum(fn ($r) => $r->location === 'washed' && $r->movement_type === 'washOutput'));
        // Synced reject is the operational transfer to High Ash. Live periods use
        // the moving-average value, matching the 3000 reference for October onward.
        $reject = max(0, $sum(fn ($r) => $r->movement_type === 'washReject' && in_array($r->location, ['washed','highAsh'], true)));
        $barging = max(0, -$sum(fn ($r) => $r->location === 'port' && $r->movement_type === 'barging'));
        $buaArrivedWp = $routeQty('nonWash', 'BUA to Washing Plant', 'transfer_in');
        $qty['bua'] += $mined;
        $amount['bua'] += $costs['bua'];
        $activity['bua']['in'] = $mined; $activity['bua']['receipt'] = $costs['bua'];
        $applyManualAdjustment('bua', 'before');
        $availableSnapshots['bua'] = ['qty'=>$qty['bua'],'value'=>$amount['bua']];
        $buaRate = $qty['bua'] > 0 ? $amount['bua'] / $qty['bua'] : 0;
        $buaOut = $buaLoadedWp + $buaLoadedPort;
        $activity['bua']['out'] = $buaOut; $activity['bua']['outValue'] = $buaOut * $buaRate;
        $amount['bua'] -= $activity['bua']['outValue'];
        $qty['bua'] -= $buaOut;
        $applyManualAdjustment('bua', 'after');

        // Loading and hauling BUA→WP are distinct movements. Keep coal in transit
        // until the synced hauling quantity arrives at Non Wash.
        $qty['transitBuaWp'] += $buaLoadedWp;
        $amount['transitBuaWp'] += $buaLoadedWp * $buaRate;
        $activity['transitBuaWp']['in'] = $buaLoadedWp; $activity['transitBuaWp']['receipt'] = $buaLoadedWp * $buaRate;
        $applyManualAdjustment('transitBuaWp', 'before');
        $availableSnapshots['transitBuaWp'] = ['qty'=>$qty['transitBuaWp'],'value'=>$amount['transitBuaWp']];
        $transitBuaWpRate = $qty['transitBuaWp'] > 0 ? $amount['transitBuaWp'] / $qty['transitBuaWp'] : 0;
        $buaWpArrivalValue = $buaArrivedWp * $transitBuaWpRate;
        $qty['transitBuaWp'] -= $buaArrivedWp;
        $amount['transitBuaWp'] -= $buaWpArrivalValue;
        $activity['transitBuaWp']['out'] = $buaArrivedWp; $activity['transitBuaWp']['outValue'] = $buaWpArrivalValue;
        $applyManualAdjustment('transitBuaWp', 'after');
        $qty['nonWash'] += $buaArrivedWp;
        $amount['nonWash'] += $buaWpArrivalValue + $costs['nonWash'];
        $activity['nonWash']['in'] = $buaArrivedWp; $activity['nonWash']['receipt'] = $buaWpArrivalValue; $activity['nonWash']['cost'] = $costs['nonWash'];
        $applyManualAdjustment('nonWash', 'before');
        $nonWashAvailable = $qty['nonWash'];
        $nonWashRate = $qty['nonWash'] > 0 ? $amount['nonWash'] / $qty['nonWash'] : 0;
        $availableSnapshots['nonWash'] = ['qty'=>$qty['nonWash'],'value'=>$amount['nonWash']];
        // Preserve the full reported feed. A shortfall must remain visible as negative stock.
        $washFeedApplied = $feed;
        $feedValue = $washFeedApplied * $nonWashRate;
        $qty['nonWash'] -= $washFeedApplied;
        $amount['nonWash'] -= $feedValue;
        $activity['nonWash']['out'] = $washFeedApplied; $activity['nonWash']['outValue'] = $feedValue;
        $applyManualAdjustment('nonWash', 'after');

        $qty['washed'] += $feed;
        // Carry the feed value and Washing Plant cost into the Wash moving-average pool.
        $amount['washed'] += $feedValue + $costs['washed'];
        $activity['washed']['in'] = $feed; $activity['washed']['receipt'] = $feedValue; $activity['washed']['cost'] = $costs['washed'];
        $applyManualAdjustment('washed', 'before');
        $availableSnapshots['washed'] = ['qty'=>$qty['washed'],'value'=>$amount['washed']];
        $washedRate = $qty['washed'] > 0 ? $amount['washed'] / $qty['washed'] : 0;
        // Transfer at the Wash moving-average rate. Historical periods that use
        // quantity-only treatment are served by their approved baseline snapshots.
        $rejectValue = $reject * $washedRate;
        $qty['washed'] -= $reject;
        $amount['washed'] -= $rejectValue;
        $activity['washed']['out'] = $reject;
        $activity['washed']['outValue'] = $rejectValue;
        $applyManualAdjustment('highAsh', 'before');
        $qty['highAsh'] += $reject;
        $amount['highAsh'] += $rejectValue;
        $activity['highAsh']['in'] += $reject;
        $activity['highAsh']['receipt'] += $rejectValue;
        $availableSnapshots['highAsh'] = ['qty'=>$qty['highAsh'],'value'=>$amount['highAsh']];
        $washedRate = $qty['washed'] > 0 ? $amount['washed'] / $qty['washed'] : 0;
        $washedOut = $wpLoadedPort;
        $washedValue = $washedOut * $washedRate;
        $qty['washed'] -= $washedOut;
        $amount['washed'] -= $washedValue;
        $activity['washed']['out'] += $washedOut; $activity['washed']['outValue'] += $washedValue;
        $applyManualAdjustment('washed', 'after');

        $qty['transitBuaPort'] += $buaLoadedPort;
        $amount['transitBuaPort'] += $buaLoadedPort * $buaRate;
        $activity['transitBuaPort']['in'] = $buaLoadedPort; $activity['transitBuaPort']['receipt'] = $buaLoadedPort * $buaRate;
        $applyManualAdjustment('transitBuaPort', 'before');
        $transitBuaRate = $qty['transitBuaPort'] > 0 ? $amount['transitBuaPort'] / $qty['transitBuaPort'] : 0;
        $transitBuaPortValue = $buaArrivedPort * $transitBuaRate;
        $qty['transitBuaPort'] -= $buaArrivedPort; $amount['transitBuaPort'] -= $transitBuaPortValue;
        $activity['transitBuaPort']['out'] = $buaArrivedPort; $activity['transitBuaPort']['outValue'] = $transitBuaPortValue;
        $applyManualAdjustment('transitBuaPort', 'after');
        $qty['transitWpPort'] += $wpLoadedPort;
        $amount['transitWpPort'] += $wpLoadedPort * $washedRate;
        $activity['transitWpPort']['in'] = $wpLoadedPort; $activity['transitWpPort']['receipt'] = $wpLoadedPort * $washedRate;
        $applyManualAdjustment('transitWpPort', 'before');
        $transitWpRate = $qty['transitWpPort'] > 0 ? $amount['transitWpPort'] / $qty['transitWpPort'] : 0;
        $transitWpPortValue = $wpArrivedPort * $transitWpRate;
        $qty['transitWpPort'] -= $wpArrivedPort; $amount['transitWpPort'] -= $transitWpPortValue;
        $activity['transitWpPort']['out'] = $wpArrivedPort; $activity['transitWpPort']['outValue'] = $transitWpPortValue;
        $applyManualAdjustment('transitWpPort', 'after');

        // KUNZ and ISP transit adjustments belong before their available balance
        // and rate, as specified in the inventory valuation handover.
        $portAvailableQty = $qty['port'] + $buaArrivedPort + $wpArrivedPort;
        $portAvailableValue = $amount['port'] + $transitBuaPortValue + $transitWpPortValue + $costs['port'];
        $qty['port'] = $portAvailableQty;
        $amount['port'] = $portAvailableValue;
        $activity['port']['in'] = $buaArrivedPort + $wpArrivedPort; $activity['port']['receipt'] = $transitBuaPortValue + $transitWpPortValue; $activity['port']['cost'] = $costs['port'];
        $applyManualAdjustment('port', 'before');
        $portAvailableQty = $qty['port'];
        $portAvailableValue = $amount['port'];
        $availableSnapshots['port'] = ['qty'=>$portAvailableQty,'value'=>$portAvailableValue];
        $portRate = $portAvailableQty > 0 ? $portAvailableValue / $portAvailableQty : 0;
        $shippingService = app(PortMovementService::class);
        $shippingSource = $shippingService->summary($period, 'mtd');
        $shipping = $shippingService->reconciledTransfers($period, $qty['transitPort'], $qty['transitKunz'], $qty['transitDirectPort']);
        if ($shipping !== null) {
            $shippingSource ??= [];
            $shippingSource['directDeparture'] = $shipping['directDeparture'];
            $shippingSource['reported']['directDeparture'] = true;
            $shippingSource['reportedDays']['directDeparture'] = max(1, (int) ($shippingSource['reportedDays']['directDeparture'] ?? 0));
        }
        if ($shipping !== null) $barging = $shipping['departPort'];
        elseif ($period >= '2026-11') $barging = 0.0;
        $bargingValue = $barging * $portRate;
        $qty['port'] = $portAvailableQty - $barging;
        $amount['port'] = $portAvailableValue - $bargingValue;
        $activity['port']['out'] = $barging; $activity['port']['outValue'] = $bargingValue;
        $applyManualAdjustment('port', 'after');
        $shippingRows = [];
        if ($shipping !== null) {
            foreach ([
                ['transitPort',$shipping['batDeparture'],'Barging Port to BAT / ISP'],
                ['transitDirectPort',$shipping['directDeparture'],'Barging Port direct to Mother Vessel'],
            ] as [$to,$volume,$label]) {
                $value = $volume * $portRate;
                $qty[$to] += $volume; $amount[$to] += $value;
                $activity[$to]['in'] += $volume; $activity[$to]['receipt'] += $value;
                $shippingRows[$to][] = ['label'=>$label,'qtyMT'=>$volume,'valueUSD'=>$value,'rateUSD'=>$portRate,'type'=>'receipt','source'=>'port'];
            }
            $applyManualAdjustment('transitPort', 'before');
            $applyManualAdjustment('transitDirectPort', 'before');
            $availableSnapshots['transitDirectPort'] = ['qty'=>$qty['transitDirectPort'],'value'=>$amount['transitDirectPort']];
            $directSales = (float) ($shipping['portTransitSalesMT'] ?? 0);
            if ($directSales > 0) {
                $rate = $qty['transitDirectPort'] > 0 ? $amount['transitDirectPort'] / $qty['transitDirectPort'] : 0.0;
                $value = $directSales * $rate;
                $qty['transitDirectPort'] -= $directSales; $amount['transitDirectPort'] -= $value;
                $activity['transitDirectPort']['out'] += $directSales; $activity['transitDirectPort']['outValue'] += $value;
                $shippingRows['transitDirectPort'][] = ['label'=>'Sales from BP Port transit','qtyMT'=>-$directSales,'valueUSD'=>-$value,'rateUSD'=>$rate,'type'=>'outflow','source'=>'sale'];
                $availableSnapshots['transitDirectPort'] = ['qty'=>$qty['transitDirectPort'],'value'=>$amount['transitDirectPort']];
            }
            $shippingRows['port'][] = ['label'=>'Barging Port · total departures','qtyMT'=>-$barging,'valueUSD'=>-$bargingValue,'rateUSD'=>$portRate,'type'=>'outflow','source'=>'transit'];
            foreach ([['transitPort','kunz','arriveIsp','Loaded ISP'],['kunz','transitKunz','departIsp','Barging ISP']] as [$from,$to,$key,$label]) {
                if ($from === 'kunz') $applyManualAdjustment('kunz', 'before');
                $availableSnapshots[$from] = ['qty'=>$qty[$from],'value'=>$amount[$from]];
                $rate = $qty[$from] > 0 ? $amount[$from] / $qty[$from] : 0;
                $volume = $shipping[$key];
                $value = $volume * $rate;
                $qty[$from] -= $volume;
                $amount[$from] -= $value;
                $qty[$to] += $volume;
                $amount[$to] += $value;
                $activity[$from]['out'] += $volume;
                $activity[$from]['outValue'] += $value;
                $activity[$to]['in'] += $volume;
                $activity[$to]['receipt'] += $value;
                $shippingRows[$from][] = ['label'=>$label,'qtyMT'=>-$volume,'valueUSD'=>-$value,'rateUSD'=>$rate,'type'=>'outflow','source'=>$to];
                $shippingRows[$to][] = ['label'=>$label,'qtyMT'=>$volume,'valueUSD'=>$value,'rateUSD'=>$rate,'type'=>'receipt','source'=>$from];
                $applyManualAdjustment($from, 'after');
            }
            $applyManualAdjustment('transitPort', 'after');
            $applyManualAdjustment('transitKunz', 'before');
            $ispTransitSales = (float) ($shipping['ispTransitSalesMT'] ?? 0);
            if ($ispTransitSales > 0) {
                $rate = $qty['transitKunz'] > 0 ? $amount['transitKunz'] / $qty['transitKunz'] : 0.0;
                $value = $ispTransitSales * $rate;
                $qty['transitKunz'] -= $ispTransitSales; $amount['transitKunz'] -= $value;
                $activity['transitKunz']['out'] += $ispTransitSales; $activity['transitKunz']['outValue'] += $value;
                $shippingRows['transitKunz'][] = ['label'=>'Sales from ISP transit','qtyMT'=>-$ispTransitSales,'valueUSD'=>-$value,'rateUSD'=>$rate,'type'=>'outflow','source'=>'sale'];
            }
            $applyManualAdjustment('transitKunz', 'after');
            $applyManualAdjustment('transitDirectPort', 'after');
            $availableSnapshots['transitKunz'] = ['qty'=>$qty['transitKunz'],'value'=>$amount['transitKunz']];
        } else {
            foreach (['kunz','transitPort','transitKunz','transitDirectPort'] as $id) {
                $applyManualAdjustment($id, 'before');
                $availableSnapshots[$id] = ['qty'=>$qty[$id] ?? 0.0,'value'=>$amount[$id] ?? 0.0];
                $applyManualAdjustment($id, 'after');
            }
        }
        $applyManualAdjustment('highAsh', 'after');

        foreach ($stages as $id => $stage) {
            $begin = $opening->get($id);
            $transitOpening = $transitOpenings[$id] ?? [];
            $beginQty = (float) ($begin['endingQtyMT'] ?? $transitOpening['qtyMT'] ?? 0);
            $beginValue = (float) ($begin['endingValueUSD'] ?? $transitOpening['valueUSD'] ?? 0);
            $stage['beginningQtyMT'] = $beginQty;
            $stage['beginningValueUSD'] = $beginValue;
            $stage['endingQtyMT'] = $qty[$id] ?? 0.0;
            $stage['endingValueUSD'] = $amount[$id] ?? 0.0;
            $stage['endingRateUSD'] = abs($stage['endingQtyMT']) > 0.000001 ? $stage['endingValueUSD'] / $stage['endingQtyMT'] : 0;
            $stage['movingAverageRateUSD'] = $stage['endingRateUSD'];
            $flow = $activity[$id] ?? ['in'=>0,'receipt'=>0,'cost'=>0,'out'=>0,'outValue'=>0,'adjust'=>0,'adjustValue'=>0];
            $stage['inflowQtyMT'] = $flow['in']; $stage['receiptValueUSD'] = $flow['receipt']; $stage['addedCostUSD'] = $flow['cost'];
            $stage['outflowQtyMT'] = $flow['out']; $stage['outflowValueUSD'] = $flow['outValue']; $stage['adjustmentQtyMT'] = $flow['adjust']; $stage['adjustmentValueUSD'] = $flow['adjustValue'];
            $stage['closingSurveyAdjustmentQtyMT'] = (float) ($closingAdjustments[$id]['qty'] ?? 0);
            $stage['closingSurveyAdjustmentValueUSD'] = (float) ($closingAdjustments[$id]['value'] ?? 0);
            $availableQty = (float) ($availableSnapshots[$id]['qty'] ?? ($beginQty + $flow['in'] + $flow['adjust']));
            $availableValue = (float) ($availableSnapshots[$id]['value'] ?? ($beginValue + $flow['receipt'] + $flow['cost'] + $flow['adjustValue']));
            $stage['availableQtyMT'] = $availableQty; $stage['availableValueUSD'] = $availableValue;
            $stage['movingAverageRateUSD'] = $availableQty > 0 ? $availableValue / $availableQty : 0;
            $stage['quantitySource'] = 'google-sheets';
            $stage['costSource'] = 'd365-gl';
            $openingRow = ['label'=>'Opening balance','qtyMT'=>$beginQty,'valueUSD'=>$beginValue,'rateUSD'=>$beginQty ? $beginValue / $beginQty : 0,'type'=>'opening'];
            $availableRow = ['label'=>'Available at moving average','qtyMT'=>$availableQty,'valueUSD'=>$availableValue,'rateUSD'=>$stage['movingAverageRateUSD'],'type'=>'available'];
            $closingRow = ['label'=>'Closing balance','qtyMT'=>$stage['endingQtyMT'],'valueUSD'=>$stage['endingValueUSD'],'rateUSD'=>$stage['endingRateUSD'],'type'=>'closing'];
            $movement = static fn (string $label, float $movementQty, float $value, string $type, ?string $source = null): array => array_filter(['label'=>$label,'qtyMT'=>$movementQty,'valueUSD'=>$value,'rateUSD'=>abs($movementQty) > 0.000001 ? abs($value / $movementQty) : null,'type'=>$type,'source'=>$source], static fn ($v) => $v !== null);
            $manualAt = static fn (string $location, string $position): array => array_values(array_filter($manualRows[$location] ?? [], static fn (array $row): bool => ($row['position'] ?? 'after') === $position));
            $stage['rows'] = match ($id) {
                'bua' => [$openingRow,$movement('Coal mined — COGP Mining', $mined, $costs['bua'], 'receipt', 'Google Sheets + D365 GL'),...$manualAt('bua','before'),$availableRow,$movement('Loaded to Wash Plant',-$buaLoadedWp,-$buaLoadedWp*$buaRate,'outflow','Google Sheets'),$movement('Loaded to BP PORT',-$buaLoadedPort,-$buaLoadedPort*$buaRate,'outflow','Google Sheets'),...$manualAt('bua','after'),$closingRow],
                'nonWash' => [$openingRow,$movement('Received from BUA to Washing Plant',$buaArrivedWp,$buaWpArrivalValue,'receipt','Google Sheets'),$movement('Add cost — Coal Hauling BUA to WP',0,$costs['nonWash'],'cost','D365 GL'),...$manualAt('nonWash','before'),$availableRow,$movement('Washing Plant Feed',-$washFeedApplied,-$feedValue,'outflow','Google Sheets'),...$manualAt('nonWash','after'),$closingRow],
                'washed' => [$openingRow,$movement('Feed received from Non Wash',$feed,$feedValue,'receipt','Google Sheets'),$movement('Add cost — COGP Washing Plant',0,$costs['washed'],'cost','D365 GL'),...$manualAt('washed','before'),$availableRow,$movement('Reject transferred to High Ash',-$reject,-$rejectValue,'outflow','Google Sheets'),$movement('Loaded to BP PORT',-$washedOut,-$washedValue,'outflow','Google Sheets'),...$manualAt('washed','after'),$closingRow],
                'highAsh' => [$openingRow,...$manualAt('highAsh','before'),$movement('Reject received from Wash',$reject,$rejectValue,'receipt','Google Sheets'),$availableRow,...$manualAt('highAsh','after'),$closingRow],
                'port' => [$openingRow,$movement('Received from BUA to Port',$buaArrivedPort,$transitBuaPortValue,'receipt','Google Sheets'),$movement('Received from Washing Plant to Port',$wpArrivedPort,$transitWpPortValue,'receipt','Google Sheets'),$movement('Add cost — hauling routes + COGP BP PORT',0,$costs['port'],'cost','D365 GL'),...$manualAt('port','before'),$availableRow,...($shippingRows['port'] ?? [$movement('Barging',-$barging,-$bargingValue,'outflow','Google Sheets')]),...$manualAt('port','after'),$closingRow],
                'transitBuaWp' => [$openingRow,$movement('Loaded at BUA',$buaLoadedWp,$buaLoadedWp*$buaRate,'receipt','Google Sheets'),...$manualAt('transitBuaWp','before'),$availableRow,$movement('Arrived at Washing Plant',-$buaArrivedWp,-$buaWpArrivalValue,'outflow','Google Sheets'),...$manualAt('transitBuaWp','after'),$closingRow],
                'transitBuaPort' => [$openingRow,$movement('Loaded at BUA',$buaLoadedPort,$buaLoadedPort*$buaRate,'receipt','Google Sheets'),...$manualAt('transitBuaPort','before'),$availableRow,$movement('Arrived at BP PORT',-$buaArrivedPort,-$transitBuaPortValue,'outflow','Google Sheets'),...$manualAt('transitBuaPort','after'),$closingRow],
                'transitWpPort' => [$openingRow,$movement('Loaded at Washing Plant',$wpLoadedPort,$wpLoadedPort*$washedRate,'receipt','Google Sheets'),...$manualAt('transitWpPort','before'),$availableRow,$movement('Arrived at BP PORT',-$wpArrivedPort,-$transitWpPortValue,'outflow','Google Sheets'),...$manualAt('transitWpPort','after'),$closingRow],
                'transitPort','kunz','transitKunz','transitDirectPort' => [$openingRow,...$manualAt($id,'before'),...($shippingRows[$id] ?? []),$availableRow,...$manualAt($id,'after'),$closingRow],
                default => [$openingRow,...($manualRows[$id] ?? []),$closingRow],
            };
            $stages->put($id, $stage);
        }
        $included = $stages->filter(fn ($s) => ($s['includedInQuantityTotal'] ?? true) !== false);
        $template['shippingApplied'] = $shipping !== null;
        $template['shippingSource'] = $shippingSource;
        $template['stages'] = $stages->values()->all();
        $template['periodKey'] = $period;
        $template['period'] = $period;
        $template['dataSource'] = 'google-sheets+d365-gl';
        $template['reportType'] = $reportType;
        $template['reportBasis'] = $reportType === 'internal'
            ? 'Internal report view using the 8000 synced Google Sheets movements and D365 GL costs; Wash Plant Rent is excluded from COGP. The localhost:3000 WA COGP-COGS snapshot is not imported here.'
            : 'External inventory moving-average stock flow using synced Google Sheets movements and D365 GL costs.';
        $template['quantitySource'] = 'google-sheets';
        $template['totalEndingQtyMT'] = $included->sum(fn ($s) => (float) $s['endingQtyMT']);
        $template['totalEndingValueUSD'] = $stages->filter(fn ($s) => ($s['includedInValueTotal'] ?? true) !== false)->sum(fn ($s) => (float) $s['endingValueUSD']);
        $template['costMapping'] = ['hasData'=>true,'source'=>'d365-gl','buaUSD'=>$costs['bua'],'washingUSD'=>$costs['washed'],'portUSD'=>(float) ($cost['costPort'] ?? 0),'haulingTotalUSD'=>$costs['nonWash'] + (float) ($cost['costHaulingBUAToPort'] ?? 0) + (float) ($cost['costHaulingWPToPort'] ?? 0),'haulingBUAToWPUSD'=>$costs['nonWash'],'haulingBUAToPortUSD'=>(float) ($cost['costHaulingBUAToPort'] ?? 0),'haulingWPToPortUSD'=>(float) ($cost['costHaulingWPToPort'] ?? 0),'quantityReconciliationMT'=>round($feed-$clean-$reject, 6),'source'=>'D365 GL allocation: COGP Mining, Coal Hauling routes, Washing Plant, BP PORT'];
        $template['dynamicSourceStatus'] = 'active';
        $template['sourceRowCounts'] = ['productionDays'=>$productionRows,'inventoryMovements'=>$movementRows->count(),'d365GlRows'=>$glRows];
        $template['liveMovements'] = compact('mined','buaToWp','buaLoadedWp','buaArrivedWp','buaLoadedPort','buaArrivedPort','wpLoadedPort','wpArrivedPort','feed','clean','reject','barging');
        $template['liveTransitBalances'] = [
            'transitBuaWp'=>['qtyMT'=>(float) ($qty['transitBuaWp'] ?? 0),'valueUSD'=>(float) ($amount['transitBuaWp'] ?? 0)],
            'transitBuaPort'=>['qtyMT'=>(float) ($qty['transitBuaPort'] ?? 0),'valueUSD'=>(float) ($amount['transitBuaPort'] ?? 0)],
            'transitWpPort'=>['qtyMT'=>(float) ($qty['transitWpPort'] ?? 0),'valueUSD'=>(float) ($amount['transitWpPort'] ?? 0)],
        ];
        $template['validationWarnings'] = [];
        if ($loadingBuaWpMetric === null) $template['validationWarnings'][] = 'Loading BUA to WP is missing; transit is not estimated and inventory is provisional.';
        if ($loadingBuaWpMetric !== null && $buaArrivedWp > $buaLoadedWp + 0.001) $template['validationWarnings'][] = 'Hauling BUA to WP exceeds loading; transit balance is negative and requires reconciliation.';
        if ($buaArrivedPort > $buaLoadedPort + 0.001) $template['validationWarnings'][] = 'Hauling BUA to Port exceeds loading; transit balance is negative and requires reconciliation.';
        if ($wpArrivedPort > $wpLoadedPort + 0.001) $template['validationWarnings'][] = 'Hauling WP to Port exceeds loading; transit balance is negative and requires reconciliation.';
        if (($shipping['unallocatedSalesMT'] ?? 0) > 0.001) $template['validationWarnings'][] = 'Sales could not be assigned unambiguously to BP Port or ISP transit; the quantity remains unreconciled and was not deducted from inventory.';
        if (abs($feed - $clean - $reject) > 0.001) $template['validationWarnings'][] = 'Coal Wash quantity does not reconcile: Feed differs from Clean Cooking plus Reject by '.number_format($feed - $clean - $reject, 3, '.', '').' MT.';
        if ($washedOut > (float) ($opening->get('washed')['endingQtyMT'] ?? 0) + $feed - $reject) $template['validationWarnings'][] = 'Washing Plant to Port loading exceeds Wash stock available for the period; negative stock is retained for reconciliation.';
        if ($template['validationWarnings']) $template['isProvisional'] = true;
        $template['history'] = array_values(array_filter($template['history'] ?? [], fn ($r) => ($r['period'] ?? '') !== $period));
        $template['history'][] = ['period'=>$period,'totalEndingQtyMT'=>$template['totalEndingQtyMT'],'totalEndingValueUSD'=>$template['totalEndingValueUSD'],'cogsShippedQtyMT'=>0,'cogsShippedValUSD'=>0,'hasCostData'=>true,'costSource'=>'d365-gl','quantitySource'=>'google-sheets','issues'=>[]];
        $template['buaHistory'] = array_values(array_filter($template['buaHistory'] ?? [], fn ($r) => ($r['period'] ?? '') !== $period));
        $template['buaHistory'][] = $this->buaHistoryRow($stages->get('bua'), $mined, $costs['bua'], $period);
        return $template;
    }

    private function buildLiveYtdFromSources(string $period, array $currentMonth, string $reportType = 'external'): ?array
    {
        $year = (int) substr($period, 0, 4);
        if ($year === 2026) {
            $ytdPath = base_path('../baseline/reference_dump/inventory-valuation_2026-09_ytd.json');
            if (!is_file($ytdPath)) return null;
            $ytd = json_decode(file_get_contents($ytdPath), true, 512, JSON_THROW_ON_ERROR)['data'];
            $firstLiveMonth = '2026-10';
            $dataSource = 'baseline-through-september+google-sheets+d365-gl';
            $quantitySource = 'baseline-through-september+google-sheets';
        } else {
            $priorDecember = sprintf('%04d-12', $year - 1);
            $ytd = $this->buildLiveFromSources($priorDecember, 'mtd', $reportType);
            if ($ytd === null) return null;
            $ytd['stages'] = array_map(static function (array $stage): array {
                $stage['beginningQtyMT'] = (float) ($stage['endingQtyMT'] ?? 0);
                $stage['beginningValueUSD'] = (float) ($stage['endingValueUSD'] ?? 0);
                foreach (['inflowQtyMT','receiptValueUSD','addedCostUSD','outflowQtyMT','outflowValueUSD','adjustmentQtyMT','adjustmentValueUSD'] as $field) $stage[$field] = 0.0;
                return $stage;
            }, $ytd['stages'] ?? []);
            $ytd['history'] = [];
            $ytd['buaHistory'] = [];
            $firstLiveMonth = sprintf('%04d-01', $year);
            $dataSource = 'live-prior-year-close+google-sheets+d365-gl';
            $quantitySource = 'live-prior-year-close+google-sheets';
        }
        $months = [];
        for ($month = $firstLiveMonth; $month <= $period; $month = date('Y-m', strtotime($month.'-01 +1 month'))) {
            $monthData = $month === $period ? $currentMonth : $this->buildLiveFromSources($month, 'mtd', $reportType);
            if ($monthData === null) return null;
            $months[$month] = $monthData;
            if ($month === $period) $currentMonth = $monthData;
        }
        $baselineStages = collect($ytd['stages'] ?? [])->keyBy('id');
        $lastStages = collect($currentMonth['stages'] ?? [])->keyBy('id');
        $flows = ['inflowQtyMT','receiptValueUSD','addedCostUSD','outflowQtyMT','outflowValueUSD','adjustmentQtyMT','adjustmentValueUSD','closingSurveyAdjustmentQtyMT','closingSurveyAdjustmentValueUSD'];
        $ytd['stages'] = array_map(function (array $stage) use ($baselineStages, $lastStages, $months, $flows): array {
            $base = $baselineStages->get($stage['id']);
            $last = $lastStages->get($stage['id']);
            if (!$last) return $stage;
            $stage['beginningQtyMT'] = (float) ($base['beginningQtyMT'] ?? $base['endingQtyMT'] ?? 0);
            $stage['beginningValueUSD'] = (float) ($base['beginningValueUSD'] ?? $base['endingValueUSD'] ?? 0);
            foreach ($flows as $field) {
                $stage[$field] = (float) ($base[$field] ?? 0);
                foreach ($months as $monthData) {
                    $monthStage = collect($monthData['stages'] ?? [])->firstWhere('id', $stage['id']);
                    $stage[$field] += (float) ($monthStage[$field] ?? 0);
                }
            }
            $stage['endingQtyMT'] = (float) $last['endingQtyMT'];
            $stage['endingValueUSD'] = (float) $last['endingValueUSD'];
            $stage['endingRateUSD'] = $stage['endingQtyMT'] != 0.0 ? $stage['endingValueUSD'] / $stage['endingQtyMT'] : 0;
            $stage['availableQtyMT'] = $stage['beginningQtyMT'] + $stage['inflowQtyMT'] + $stage['adjustmentQtyMT'] - $stage['closingSurveyAdjustmentQtyMT'];
            $stage['availableValueUSD'] = $stage['beginningValueUSD'] + $stage['receiptValueUSD'] + $stage['addedCostUSD'] + $stage['adjustmentValueUSD'] - $stage['closingSurveyAdjustmentValueUSD'];
            $stage['movingAverageRateUSD'] = $stage['availableQtyMT'] > 0 ? $stage['availableValueUSD'] / $stage['availableQtyMT'] : 0;
            $stage['rows'] = [
                ['label'=>'YTD opening balance','qtyMT'=>$stage['beginningQtyMT'],'valueUSD'=>$stage['beginningValueUSD'],'rateUSD'=>$stage['beginningQtyMT'] ? $stage['beginningValueUSD'] / $stage['beginningQtyMT'] : 0,'type'=>'opening'],
                ['label'=>'October onward live movements and allocated costs','qtyMT'=>$stage['endingQtyMT']-$stage['beginningQtyMT'],'valueUSD'=>$stage['endingValueUSD']-$stage['beginningValueUSD'],'rateUSD'=>null,'type'=>'movement','source'=>'Google Sheets + D365 GL'],
                ['label'=>'Closing balance','qtyMT'=>$stage['endingQtyMT'],'valueUSD'=>$stage['endingValueUSD'],'rateUSD'=>$stage['endingRateUSD'],'type'=>'closing'],
            ];
            return $stage;
        }, $currentMonth['stages']);

        $ytd['periodKey'] = $period;
        $ytd['period'] = $period;
        $ytd['reportType'] = $reportType;
        $ytd['reportBasis'] = $reportType === 'internal'
            ? 'Internal report view using the 8000 synced Google Sheets movements and D365 GL costs; Wash Plant Rent is excluded from COGP. The localhost:3000 WA COGP-COGS snapshot is not imported here.'
            : 'External inventory moving-average stock flow using synced Google Sheets movements and D365 GL costs.';
        $ytd['dataSource'] = $dataSource;
        $ytd['quantitySource'] = $quantitySource;
        $cost = app(CostMatrixService::class)->build($period, 'ytd', false, $reportType)['grandTotal'];
        $ytd['costMapping'] = [
            'hasData'=>true,'buaUSD'=>(float) ($cost['costMining'] ?? 0),
            'washingUSD'=>(float) ($cost['costWP'] ?? 0),'portUSD'=>(float) ($cost['costPort'] ?? 0),
            'haulingTotalUSD'=>(float) ($cost['costHaulingBUAToWP'] ?? 0) + (float) ($cost['costHaulingBUAToPort'] ?? 0) + (float) ($cost['costHaulingWPToPort'] ?? 0),
            'haulingBUAToWPUSD'=>(float) ($cost['costHaulingBUAToWP'] ?? 0),
            'haulingBUAToPortUSD'=>(float) ($cost['costHaulingBUAToPort'] ?? 0),
            'haulingWPToPortUSD'=>(float) ($cost['costHaulingWPToPort'] ?? 0),
            'quantityReconciliationMT'=>$currentMonth['costMapping']['quantityReconciliationMT'] ?? null,
            'source'=>'D365 GL allocation: COGP Mining, Coal Hauling routes, Washing Plant, BP PORT',
        ];
        $ytd['totalEndingQtyMT'] = $currentMonth['totalEndingQtyMT'];
        $ytd['totalEndingValueUSD'] = $currentMonth['totalEndingValueUSD'];
        $ytd['dynamicSourceStatus'] = 'active';
        $ytd['sourceRowCounts'] = array_reduce($months, static function (array $totals, array $monthData): array {
            foreach ($monthData['sourceRowCounts'] ?? [] as $key => $value) $totals[$key] = ($totals[$key] ?? 0) + (int) $value;
            return $totals;
        }, []);
        $ytd['liveMovements'] = $currentMonth['liveMovements'];
        $ytd['manualInputs'] = array_merge(...array_values(array_map(static fn (array $data): array => $data['manualInputs'] ?? [], $months)));
        $ytd['manualSalesQtyMT'] = array_sum(array_map(static fn (array $data): float => (float) ($data['manualSalesQtyMT'] ?? 0), $months));
        $ytd['manualSalesRevenueUSD'] = array_sum(array_map(static fn (array $data): float => (float) ($data['manualSalesRevenueUSD'] ?? 0), $months));
        $ytd['validationWarnings'] = array_values(array_unique(array_merge(...array_values(array_map(static fn (array $data): array => $data['validationWarnings'] ?? [], $months)))));
        $ytd['history'] = array_values(array_filter($ytd['history'] ?? [], static fn (array $row): bool => ($row['period'] ?? '') < $firstLiveMonth));
        $ytd['buaHistory'] = array_values(array_filter($ytd['buaHistory'] ?? [], static fn (array $row): bool => ($row['period'] ?? '') < $firstLiveMonth));
        foreach ($months as $month => $monthData) {
            foreach (['history','buaHistory'] as $key) {
                $row = collect($monthData[$key] ?? [])->firstWhere('period', $month);
                if ($row) $ytd[$key][] = $row;
            }
        }
        $ytd['shippingApplied'] = $currentMonth['shippingApplied'] ?? false;
        $ytd['shippingSource'] = app(PortMovementService::class)->summary($period, 'ytd');
        return $ytd;
    }

    private function buaHistoryRow(?array $stage, float $mined, float $miningCost, string $period): array
    {
        $stage ??= [];
        $stage['period'] = $period;
        $stage['id'] = 'bua';
        $stage['name'] = 'BUA / Mine Site';
        $stage['location'] = 'BUA / Mine Site';
        $stage['costSource'] = 'gl';
        $stage['quantitySource'] = 'google-sheets';
        $stage['rows'] = [
            ['label'=>'Coal mined — COGP BUA','qtyMT'=>$mined,'valueUSD'=>$miningCost,'rateUSD'=>$mined > 0 ? $miningCost / $mined : null,'type'=>'receipt','source'=>'COGP BUA'],
        ];
        return $stage;
    }

    private function applyManualInputs(array $data, string $period, string $mode, ?array $types = null): array
    {
        $yearStart = substr($period, 0, 4).'-01';
        $query = InventoryManualInput::query()->where('status', 'active');
        if ($mode === 'ytd') $query->whereBetween('period', [$yearStart, $period]);
        else $query->where('period', $period);
        if ($types !== null) $query->whereIn('input_type', $types);
        $inputs = $query->orderBy('period')->orderBy('id')->get();
        $stages = collect($data['stages'] ?? [])->keyBy('id');
        $salesQty = 0.0;
        $salesRevenue = 0.0;
        $salesCost = 0.0;
        $inputRows = [];

        foreach ($inputs as $input) {
            $stage = $stages->get($input->location);
            if (!$stage) continue;
            $qty = (float) $input->qty_mt;
            $rate = (float) ($stage['endingRateUSD'] ?? 0);
            $value = (float) $input->adjustment_usd;

            if ($input->input_type === 'sale') {
                $qty = min(max(0, $qty), max(0, (float) ($stage['endingQtyMT'] ?? 0)));
                $value = $qty * $rate;
                $stage['endingQtyMT'] = (float) $stage['endingQtyMT'] - $qty;
                $stage['endingValueUSD'] = (float) $stage['endingValueUSD'] - $value;
                $stage['outflowQtyMT'] = (float) ($stage['outflowQtyMT'] ?? 0) + $qty;
                $stage['outflowValueUSD'] = (float) ($stage['outflowValueUSD'] ?? 0) + $value;
                $salesQty += $qty;
                $salesRevenue += $qty * (float) $input->sale_price_usd_per_mt;
                $salesCost += $value;
                $row = ['label' => 'Manual sale · '.$input->reference, 'qtyMT' => -$qty, 'valueUSD' => -$value, 'rateUSD' => $rate, 'type' => 'outflow', 'source' => 'manual_input'];
            } else {
                $stage['endingQtyMT'] = (float) $stage['endingQtyMT'] + $qty;
                $stage['endingValueUSD'] = (float) $stage['endingValueUSD'] + $value;
                $stage['adjustmentQtyMT'] = (float) ($stage['adjustmentQtyMT'] ?? 0) + $qty;
                $stage['adjustmentValueUSD'] = (float) ($stage['adjustmentValueUSD'] ?? 0) + $value;
                $row = ['label' => 'Manual adjustment · '.$input->reference, 'qtyMT' => $qty, 'valueUSD' => $value, 'rateUSD' => abs($qty) > 0.000001 ? $value / $qty : null, 'type' => 'adjustment', 'source' => 'manual_input'];
            }
            $stage['endingRateUSD'] = abs((float) $stage['endingQtyMT']) > 0.000001 ? (float) $stage['endingValueUSD'] / (float) $stage['endingQtyMT'] : null;
            $stage['rows'] = array_values(array_filter($stage['rows'] ?? [], fn (array $item) => ($item['type'] ?? null) !== 'closing'));
            $stage['rows'][] = $row;
            $stage['rows'][] = ['label' => 'Closing balance after manual inputs', 'qtyMT' => (float) $stage['endingQtyMT'], 'valueUSD' => (float) $stage['endingValueUSD'], 'rateUSD' => $stage['endingRateUSD'], 'type' => 'closing', 'source' => 'manual_input'];
            $inputRows[] = ['id' => $input->id, 'reference' => $input->reference, 'period' => $input->period, 'type' => $input->input_type, 'location' => $input->location, 'qtyMT' => $qty, 'valueUSD' => $value];
            $stages->put($input->location, $stage);
        }

        if ($inputs->isNotEmpty()) {
            $data['stages'] = $stages->values()->all();
            $includedQty = $stages->filter(fn (array $stage) => ($stage['includedInQuantityTotal'] ?? true) !== false)->sum(fn (array $stage) => (float) ($stage['endingQtyMT'] ?? 0));
            $includedValue = $stages->filter(fn (array $stage) => ($stage['includedInValueTotal'] ?? true) !== false)->sum(fn (array $stage) => (float) ($stage['endingValueUSD'] ?? 0));
            $data['totalEndingQtyMT'] = $includedQty;
            $data['totalEndingValueUSD'] = $includedValue;
            foreach ($data['history'] ?? [] as &$historyRow) {
                if (($historyRow['period'] ?? null) === $period) {
                    $historyRow['totalEndingQtyMT'] = $includedQty;
                    $historyRow['totalEndingValueUSD'] = $includedValue;
                    $historyRow['cogsShippedValUSD'] = (float) ($historyRow['cogsShippedValUSD'] ?? 0) + $salesCost;
                }
            }
            unset($historyRow);
        }
        $data['manualInputs'] = $inputRows;
        $data['manualSalesQtyMT'] = $salesQty;
        $data['manualSalesRevenueUSD'] = $salesRevenue;
        $data['manualInputsValuationBasis'] = 'Applied at the baseline closing weighted-average rate; historical transaction timing is not available in snapshots.';
        return $data;
    }

    private function add(array &$balances, string $location, float $qty, float $value = 0): void
    {
        if (!isset($balances[$location])) $balances[$location] = ['location' => $location, 'qtyMT' => 0.0, 'valueUSD' => 0.0];
        $balances[$location]['qtyMT'] += $qty;
        $balances[$location]['valueUSD'] += $value;
    }
    private function move(array &$balances, string $from, string $to, float $qty): void { $this->add($balances, $from, -$qty); $this->add($balances, $to, $qty); }
}

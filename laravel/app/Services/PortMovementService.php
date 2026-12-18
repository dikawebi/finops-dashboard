<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class PortMovementService
{
    public const HEADERS = [
        'departPort'=>'Barging Port', 'bat'=>'Coal in transit to BAT',
        'arriveIsp'=>'Loaded ISP', 'departIsp'=>'Barging ISP',
        'ispTransit'=>'Coal in transit from ISP', 'direct'=>'Coal in transit from BP Port',
        'sales'=>'Sales', 'price'=>'Sales Price',
    ];

    public function reconciledTransfers(string $period, float $openingBat, float $openingIspTransit, float $openingDirectTransit): ?array
    {
        $s = $this->summary($period, 'mtd', $openingIspTransit, $openingDirectTransit);
        if (!$s || !is_numeric($s['departPort'] ?? null)) return null;

        // BA, BB, BC, BD, BE and BF are period movement volumes. Keep them
        // separate from the carried opening balances when reconciling the month.
        $directSales = (float) ($s['portTransitSalesMT'] ?? 0.0);
        $ispSales = (float) ($s['ispTransitSalesMT'] ?? 0.0);
        // BF is the direct BP Port transit closing balance. Back-solve its
        // dispatch from opening stock and sales; do not sum BF as new volume.
        if (is_numeric($s['direct'] ?? null)) {
            $directDeparture = (float) $s['direct'] - $openingDirectTransit + $directSales;
        } elseif (is_numeric($s['bat'] ?? null)) {
            $directDeparture = $s['departPort'] - (float) $s['bat'];
        } else {
            return null;
        }
        $batDeparture = $s['departPort'] - $directDeparture;
        if ($directDeparture < -0.001 || $batDeparture < -0.001) return null;
        $arriveIsp = is_numeric($s['arriveIsp'] ?? null) ? (float) $s['arriveIsp'] : 0.0;
        $departIsp = is_numeric($s['departIsp'] ?? null) ? (float) $s['departIsp'] : 0.0;
        $batClosing = $openingBat + $batDeparture - $arriveIsp;
        $ispTransitClosing = $openingIspTransit + $departIsp - $ispSales;
        if (is_numeric($s['bat'] ?? null) && abs($batClosing - $s['bat']) > 0.001) return null;
        if (is_numeric($s['ispTransit'] ?? null) && abs($ispTransitClosing - $s['ispTransit']) > 0.001) return null;
        return array_merge($s, [
            'arriveIsp'=>$arriveIsp,
            'departIsp'=>$departIsp,
            'batClosing'=>$batClosing,
            'ispTransitClosing'=>$ispTransitClosing,
            'directClosing'=>$openingDirectTransit + $directDeparture - $directSales,
            'directDeparture'=>max(0, $directDeparture),
            'batDeparture'=>max(0, $batDeparture),
            'portTransitSalesMT'=>(float) ($s['portTransitSalesMT'] ?? 0),
            'ispTransitSalesMT'=>(float) ($s['ispTransitSalesMT'] ?? 0),
            'unallocatedSalesMT'=>(float) ($s['unallocatedSalesMT'] ?? 0),
        ]);
    }

    public function summary(string $period, string $mode, float $openingIspTransit = 0.0, float $openingDirectTransit = 0.0): ?array
    {
        // Physical shipping movements remain part of the inventory roll-forward
        // even after a period is marked closed for accounting adjustments.
        if ($period < '2026-11') return null;
        $end = date('Y-m-t', strtotime($period.'-01'));
        $start = $mode === 'ytd' ? max('2026-11-01', substr($period, 0, 4).'-01-01') : $period.'-01';
        $rows = DB::table('production_activity_details')->where('source','google_sheets')
            ->where('activity','Port & ISP movements')->whereBetween('production_date',[$start,$end])
            ->orderBy('production_date')->get(['production_date','metric','value']);
        $days = [];
        foreach ($rows as $row) {
            $days[$row->production_date][$row->metric] = $row->value === null ? null : (float) $row->value;
        }
        $summary = ['mode'=>$mode,'from'=>$start,'through'=>$end,'daily'=>[]];
        $ispBalance = $openingIspTransit;
        $directBalance = $openingDirectTransit;
        $directBalanceKnown = true;
        foreach ($days as $date => $day) {
            $reported = [];
            foreach (['departPort','bat','arriveIsp','departIsp','ispTransit','direct','sales','price'] as $field) {
                $reported[$field] = array_key_exists($field, $day) && is_numeric($day[$field]);
            }
            $portDispatch = is_numeric($day['departPort'] ?? null) && is_numeric($day['bat'] ?? null)
                ? max(0.0, (float) $day['departPort'] - (float) $day['bat']) : 0.0;
            if (is_numeric($day['departPort'] ?? null) && is_numeric($day['bat'] ?? null)) $directBalance += $portDispatch;
            elseif (is_numeric($day['departPort'] ?? null) && (float) $day['departPort'] > 0.001) $directBalanceKnown = false;
            if (is_numeric($day['departIsp'] ?? null)) $ispBalance += max(0.0, (float) $day['departIsp']);

            $saleQty = is_numeric($day['sales'] ?? null) ? max(0.0, (float) $day['sales']) : 0.0;
            $hasPortOrigin = is_numeric($day['direct'] ?? null) && (float) $day['direct'] > 0.001;
            $hasIspOrigin = (is_numeric($day['departIsp'] ?? null) && (float) $day['departIsp'] > 0.001)
                || (is_numeric($day['ispTransit'] ?? null) && (float) $day['ispTransit'] > 0.001);
            $route = $hasPortOrigin && !$hasIspOrigin ? 'port'
                : ($hasIspOrigin && !$hasPortOrigin ? 'isp' : 'unallocated');
            if ($route === 'unallocated' && $directBalanceKnown && !($hasPortOrigin && $hasIspOrigin)) {
                $candidates = [];
                if ($ispBalance >= $saleQty - 0.000001 && $ispBalance > 0) $candidates[] = 'isp';
                if ($directBalance >= $saleQty - 0.000001 && $directBalance > 0) $candidates[] = 'port';
                if (count($candidates) === 1) $route = $candidates[0];
            }
            $portTransitSales = $saleQty > 0 && $route === 'port' ? $saleQty : 0.0;
            $ispTransitSales = $saleQty > 0 && $route === 'isp' ? $saleQty : 0.0;
            $unallocatedSales = $saleQty - $portTransitSales - $ispTransitSales;
            $directBalance -= $portTransitSales;
            $ispBalance -= $ispTransitSales;
            $summary['daily'][] = array_merge([
                'date'=>$date,'reported'=>$reported,'qty'=>$day['sales'] ?? null,'revenue'=>null,
                'portTransitSalesMT'=>$portTransitSales,'ispTransitSalesMT'=>$ispTransitSales,
                'unallocatedSalesMT'=>$unallocatedSales,
            ], $day);
        }
        $valuesFor = static fn (string $field): array => array_map(static fn (array $day) => $day[$field] ?? null, array_values($days));
        foreach (['departPort','arriveIsp','departIsp','sales'] as $field) {
            $numbers = array_filter($valuesFor($field), 'is_numeric');
            $summary[$field] = $numbers ? array_sum($numbers) : null;
        }
        foreach (['bat','ispTransit','direct'] as $field) {
            $numbers = array_filter($valuesFor($field), 'is_numeric');
            $summary[$field] = $numbers ? array_sum($numbers) : null;
        }
        foreach (['portTransitSalesMT','ispTransitSalesMT','unallocatedSalesMT'] as $field) {
            $summary[$field] = array_sum(array_column($summary['daily'], $field));
        }
        $summary['sourceDays'] = count($days);
        foreach (['departPort','bat','arriveIsp','departIsp','ispTransit','direct','sales'] as $field) {
            $reportedDays = count(array_filter($valuesFor($field), 'is_numeric'));
            $summary['reportedDays'][$field] = $reportedDays;
            $summary['reported'][$field] = $summary['sourceDays'] > 0 && $reportedDays === $summary['sourceDays'];
        }
        $revenue = 0;
        $priced = true;
        foreach ($days as $date=>$day) {
            if (!isset($day['sales'])) continue;
            $amount = isset($day['price']) ? $day['sales'] * $day['price'] : null;
            if ($amount === null) $priced = false;
            $revenue += $amount ?? 0;
            $summary['daily'][array_search($date, array_column($summary['daily'], 'date'), true)]['revenue'] = $amount;
        }
        $summary['revenue'] = $priced && $summary['sales'] !== null ? $revenue : null;
        return $summary;
    }
}

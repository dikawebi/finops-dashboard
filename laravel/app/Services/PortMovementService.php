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

        // BA, BB, BC and BD are period movements. BE and BF are closing-balance
        // controls, so summary() keeps the latest reported value for those fields.
        $directSales = (float) ($s['portTransitSalesMT'] ?? 0.0);
        $ispSales = (float) ($s['ispTransitSalesMT'] ?? 0.0);
        $bbReported = is_numeric($s['bat'] ?? null);
        $bfReported = is_numeric($s['direct'] ?? null);

        // BB is the explicit dispatch to BAT. If BA is also present, its
        // remainder is the direct BP Port route. BF is only a fallback when
        // the explicit BB movement is missing; it must not override BB.
        if ($bbReported) {
            $batDeparture = (float) $s['bat'];
            $directDeparture = $s['directDeparture'] ?? null;
            if (!is_numeric($directDeparture)) return null;
            $directDeparture = (float) $directDeparture;
        } elseif ($bfReported) {
            $directDeparture = (float) $s['direct'] - $openingDirectTransit + $directSales;
            $batDeparture = (float) $s['departPort'] - $directDeparture;
        } else {
            return null;
        }
        if ($directDeparture < -0.001 || $batDeparture < -0.001) return null;
        $arriveIsp = is_numeric($s['arriveIsp'] ?? null) ? (float) $s['arriveIsp'] : 0.0;
        $departIsp = is_numeric($s['departIsp'] ?? null) ? (float) $s['departIsp'] : 0.0;
        $batClosing = $openingBat + $batDeparture - $arriveIsp;
        $ispTransitClosing = $openingIspTransit + $departIsp - $ispSales;
        // BE and BF are closing-balance checks, not additional receipts.
        if (is_numeric($s['ispTransit'] ?? null) && abs($ispTransitClosing - $s['ispTransit']) > 0.001) return null;
        $directClosing = $openingDirectTransit + $directDeparture - $directSales;
        if ($bbReported && $bfReported && abs($directClosing - (float) $s['direct']) > 0.001) return null;
        return array_merge($s, [
            'arriveIsp'=>$arriveIsp,
            'departIsp'=>$departIsp,
            'batClosing'=>$batClosing,
            'ispTransitClosing'=>$ispTransitClosing,
            'directClosing'=>$directClosing,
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
            $dailyDirectDeparture = is_numeric($day['departPort'] ?? null) && is_numeric($day['bat'] ?? null)
                ? (float) $day['departPort'] - (float) $day['bat'] : null;
            $reported['directDeparture'] = $dailyDirectDeparture !== null && $dailyDirectDeparture >= -0.001;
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
                'directDeparture'=>$reported['directDeparture'] ? max(0.0, $dailyDirectDeparture) : null,
                'portTransitSalesMT'=>$portTransitSales,'ispTransitSalesMT'=>$ispTransitSales,
                'unallocatedSalesMT'=>$unallocatedSales,
            ], $day);
        }
        $valuesFor = static fn (string $field): array => array_map(static fn (array $day) => $day[$field] ?? null, array_values($days));
        foreach (['departPort','arriveIsp','departIsp','sales'] as $field) {
            $numbers = array_filter($valuesFor($field), 'is_numeric');
            $summary[$field] = $numbers ? array_sum($numbers) : null;
        }
        // BB is a dated dispatch movement and is summed. BE and BF are
        // inventory balance controls: carry the last reported value only.
        foreach (['bat'] as $field) {
            $numbers = array_filter($valuesFor($field), 'is_numeric');
            $summary[$field] = $numbers ? array_sum($numbers) : null;
        }
        foreach (['ispTransit','direct'] as $field) {
            $numbers = array_values(array_filter($valuesFor($field), 'is_numeric'));
            $summary[$field] = $numbers ? $numbers[array_key_last($numbers)] : null;
        }
        foreach (['portTransitSalesMT','ispTransitSalesMT','unallocatedSalesMT'] as $field) {
            $summary[$field] = array_sum(array_column($summary['daily'], $field));
        }
        $pairedDispatchDays = array_filter($summary['daily'], static fn (array $day): bool =>
            is_numeric($day['departPort'] ?? null) && is_numeric($day['bat'] ?? null)
        );
        $dispatchSourceDays = array_filter($summary['daily'], static fn (array $day): bool =>
            is_numeric($day['departPort'] ?? null) || is_numeric($day['bat'] ?? null)
        );
        $bbReportedDays = count(array_filter($valuesFor('bat'), 'is_numeric'));
        $summary['directDeparture'] = null;
        if ($bbReportedDays > 0 && count($pairedDispatchDays) === count($dispatchSourceDays) && $dispatchSourceDays) {
            $summary['directDeparture'] = array_sum(array_map(
                static fn (array $day): float => (float) $day['departPort'] - (float) $day['bat'],
                $pairedDispatchDays
            ));
        } elseif ($bbReportedDays === 0 && is_numeric($summary['direct'] ?? null)) {
            $summary['directDeparture'] = (float) $summary['direct'] - $openingDirectTransit + (float) $summary['portTransitSalesMT'];
        }
        $summary['sourceDays'] = count($days);
        foreach (['departPort','bat','arriveIsp','departIsp','ispTransit','direct','sales'] as $field) {
            $reportedDays = count(array_filter($valuesFor($field), 'is_numeric'));
            $summary['reportedDays'][$field] = $reportedDays;
            $summary['reported'][$field] = $summary['sourceDays'] > 0 && $reportedDays === $summary['sourceDays'];
        }
        $summary['reportedDays']['directDeparture'] = count($pairedDispatchDays);
        $summary['reported']['directDeparture'] = is_numeric($summary['directDeparture'] ?? null)
            && (float) $summary['directDeparture'] >= -0.001
            && ($bbReportedDays === 0 || count($pairedDispatchDays) === count($dispatchSourceDays));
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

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
        $s = $this->summary($period, 'mtd');
        if (!$s || !is_numeric($s['departPort'] ?? null)) return null;
        if (is_numeric($s['sales'] ?? null) && abs($s['sales']) > 0.001) return null;

        // BA, BB, BC, BD, BE and BF are period movement volumes. Keep them
        // separate from the carried opening balances when reconciling the month.
        $directDeparture = is_numeric($s['direct'] ?? null) ? (float) $s['direct'] : 0.0;
        $batDeparture = $s['departPort'] - $directDeparture;
        if ($directDeparture < -0.001 || $batDeparture < -0.001) return null;
        $arriveIsp = is_numeric($s['arriveIsp'] ?? null) ? (float) $s['arriveIsp'] : 0.0;
        $departIsp = is_numeric($s['departIsp'] ?? null) ? (float) $s['departIsp'] : 0.0;
        $batMovement = $batDeparture - $arriveIsp;
        if (is_numeric($s['bat'] ?? null) && abs($batMovement - $s['bat']) > 0.001) return null;
        if (is_numeric($s['ispTransit'] ?? null) && abs($departIsp - $s['ispTransit']) > 0.001) return null;
        $batClosing = $openingBat + $batMovement;
        $ispTransitClosing = $openingIspTransit + $departIsp;
        return array_merge($s, [
            'arriveIsp'=>$arriveIsp,
            'departIsp'=>$departIsp,
            'batClosing'=>$batClosing,
            'ispTransitClosing'=>$ispTransitClosing,
            'directClosing'=>$openingDirectTransit + $directDeparture,
            'directDeparture'=>max(0, $directDeparture),
            'batDeparture'=>max(0, $batDeparture),
        ]);
    }

    public function summary(string $period, string $mode): ?array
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
        foreach ($days as $date => $day) {
            $reported = [];
            foreach (['departPort','bat','arriveIsp','departIsp','ispTransit','direct','sales','price'] as $field) {
                $reported[$field] = array_key_exists($field, $day) && is_numeric($day[$field]);
            }
            $summary['daily'][] = array_merge(['date'=>$date,'reported'=>$reported,'qty'=>$day['sales'] ?? null,'revenue'=>null], $day);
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

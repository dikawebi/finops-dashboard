<?php

namespace Database\Seeders;

use App\Models\FinancialBaseline;
use App\Models\SystemConfig;
use Illuminate\Database\Seeder;
use RuntimeException;

class FinancialReferenceSeeder extends Seeder
{
    public function run(): void
    {
        $baselinePath = database_path('seed-data/financial_statement_baseline_reference.json');
        $waReferencePath = database_path('seed-data/internal_wa_approved_reference.json');
        if (!is_file($baselinePath) || !is_file($waReferencePath)) {
            throw new RuntimeException('Financial reference seed files are missing.');
        }

        $baselineReference = json_decode(file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR);
        $waReference = json_decode(file_get_contents($waReferencePath), true, 512, JSON_THROW_ON_ERROR);
        $baseline = FinancialBaseline::query()->where('year', $baselineReference['year'])->orderBy('version')->first();
        if (!$baseline) throw new RuntimeException('Financial baseline must be seeded before financial references.');

        $sections = $baseline->sections ?? [];
        $referenceRows = collect($baselineReference['profitLoss'])->keyBy('id');
        foreach ($sections['profitLoss'] ?? [] as &$row) {
            $reference = $referenceRows->get($row['id'] ?? '');
            if (!$reference || ($row['kind'] ?? '') === 'heading') continue;
            $row['comparative'] = $reference['comparative'];
            $row['baselineYTD'] = $reference['baselineYTD'];
            foreach ($reference['months'] as $period=>$value) $row['months'][$period] = $value;
        }
        unset($row);

        $policy = is_array($baseline->policy) ? $baseline->policy : ['statementPolicy'=>(string) $baseline->policy];
        $policy['profitLossMappingReference'] = $baselineReference['profitLossMappingReference'];
        $baseline->sections = $sections;
        $baseline->policy = $policy;
        $baseline->save();

        SystemConfig::put('internal_wa_approved_reference', $waReference);
    }
}

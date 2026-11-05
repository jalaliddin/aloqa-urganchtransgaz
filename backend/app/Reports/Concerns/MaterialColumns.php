<?php

declare(strict_types=1);

namespace App\Reports\Concerns;

use App\Models\MaterialType;

/**
 * One report column per composition material (from the dictionary, so a newly added type appears without
 * code changes). Values are in the material's own unit; null is shown as "noma'lum", never as 0.
 */
trait MaterialColumns
{
    /** @return array{key: string, label: string, type: string, unit: string} */
    protected function materialColumn(MaterialType $material, string $key, string $what): array
    {
        return ['key' => $key, 'label' => "{$material->name} ({$what}), {$material->unit}", 'type' => 'quantity', 'unit' => $material->unit];
    }

    /** @return list<array{key: string, label: string, type: string, unit: string}> */
    protected function compositionColumns(string $what, string $prefix = 'm_'): array
    {
        return MaterialType::forComposition()->map(fn (MaterialType $m) => $this->materialColumn($m, $prefix.$m->code, $what))->values()->all();
    }

    /** @return list<string> */
    protected function compositionKeys(string $prefix = 'm_'): array
    {
        return MaterialType::forComposition()->map(fn (MaterialType $m) => $prefix.$m->code)->values()->all();
    }

    /**
     * Totals from MetalMassCalculator::summarise(): the figure when complete, otherwise null
     * (a partial sum is never presented as the total). No segments at all: nothing there, 0.
     *
     * @param  array<string, array<string, mixed>>|null  $totals
     * @return array<string, ?string>
     */
    protected function compositionValues(?array $totals, string $prefix = 'm_'): array
    {
        $values = [];
        foreach (MaterialType::forComposition() as $material) {
            $total = $totals[$material->code] ?? null;
            $values[$prefix.$material->code] = $totals === null ? '0.000' : ($total !== null && $total['complete'] ? $total['known'] : null);
        }

        return $values;
    }

    /** Segments with an unknown value for at least one material. */
    protected function unknownSegmentsCount(?array $totals): int
    {
        return $totals === null ? 0 : collect($totals)->flatMap(fn ($t) => $t['unknown_segments'])->unique()->count();
    }
}

<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\CableLine;
use App\Models\MaterialType;
use App\Models\User;
use App\Reports\Concerns\MaterialColumns;
use App\Services\MetalMassCalculator;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Theoretical aluminium / lead / copper mass per line: length_m × kg/m, with grand totals. */
final class MetalContentReport extends Report
{
    use MaterialColumns;

    public function __construct(private readonly MetalMassCalculator $calculator) {}

    public function key(): string
    {
        return 'metal_content';
    }

    public function title(): string
    {
        return 'Kabel tarkibidagi materiallar: nazariy miqdor';
    }

    public function statusFilter(): ?string
    {
        return 'dismantling_status';
    }

    public function columns(User $user): array
    {
        $columns = [
            ['key' => 'registry_number', 'label' => 'Reyestr raqami', 'type' => 'text'],
            ['key' => 'name', 'label' => 'Liniya', 'type' => 'text'],
            ['key' => 'cable_type', 'label' => 'Kabel turi', 'type' => 'text'],
            ['key' => 'organization', 'label' => 'MGQB', 'type' => 'text'],
            ['key' => 'length_m', 'label' => 'Trassa uzunligi, m', 'type' => 'length'],
            ['key' => 'physical_length_m', 'label' => 'Fizik kabel uzunligi, kabel-m', 'type' => 'length'],
        ];
        foreach (MaterialType::forComposition() as $material) {
            $columns[] = ['key' => 'per_m_'.$material->code, 'label' => "{$material->name}, {$material->perMetreUnit()}", 'type' => 'kg_per_m', 'unit' => $material->perMetreUnit()];
        }
        array_push($columns, ...$this->compositionColumns('nazariy'));
        $columns[] = ['key' => 'complete', 'label' => "Hisob to'liq", 'type' => 'bool'];
        $columns[] = ['key' => 'unknown', 'label' => "Tarkibi noma'lum uchastkalar", 'type' => 'text'];

        return $columns;
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $query = CableLine::query()->visibleTo($user)
            ->with(['organization:id,name,short_name', 'cableType:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('dismantling_status', $s))
            ->orderBy('registry_number');

        return $this->applyOrganization($query, $filters);
    }

    public function mapRow(mixed $row, User $user): array
    {
        /** @var CableLine $row */
        $summary = $this->calculator->forLine($row);
        $segments = collect($summary['segments']);
        $lengths = $segments->pluck('length_m');
        $physical = $segments->pluck('physical_length_m');

        $data = [
            'registry_number' => $row->registry_number,
            'name' => $row->name,
            'cable_type' => $row->cableType?->name ?? $row->brand,
            'organization' => $row->organization?->short_name ?? $row->organization?->name,
            'length_m' => $lengths->contains(null) ? null : Decimal::sum($lengths),
            'physical_length_m' => $physical->contains(null) ? null : Decimal::sum($physical),
        ];

        foreach (MaterialType::forComposition() as $material) {
            $values = $segments->map(fn ($s) => $s['materials'][$material->code]['mixed'] ? 'mixed' : $s['materials'][$material->code]['quantity_per_m'])->unique()->values();
            // A single value for the whole line, "varies" when segments or cables differ, null when unknown
            $data['per_m_'.$material->code] = $values->count() > 1 || $values->first() === 'mixed' ? 'turlicha (uchastka/kabel bo\'yicha)' : $values->first();
        }
        // Never present a partial sum as the line's quantity
        $data += $this->compositionValues($summary['totals']);
        $data['complete'] = $summary['complete'];
        $data['unknown'] = collect($summary['totals'])
            ->filter(fn ($t) => ! $t['complete'])
            ->map(fn ($t) => $t['name'].': '.implode(', ', $t['unknown_segments']))
            ->join('; ');

        return $data;
    }

    public function totalColumns(): array
    {
        return ['length_m', 'physical_length_m', ...$this->compositionKeys()];
    }
}

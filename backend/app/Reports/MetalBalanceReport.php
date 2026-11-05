<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\DismantlingOrder;
use App\Models\MaterialType;
use App\Models\User;
use App\Services\MetalMassCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Per dismantling order and metal: theoretical vs. dismantling act vs. warehouse — three separate figures. */
final class MetalBalanceReport extends Report
{
    public function __construct(private readonly MetalMassCalculator $calculator) {}

    public function key(): string
    {
        return 'metal_balance';
    }

    public function title(): string
    {
        return 'Materiallar balansi: nazariy, dalolatnoma va ombor';
    }

    public function statusFilter(): ?string
    {
        return 'dismantling_order_status';
    }

    public function dateLabel(): ?string
    {
        return 'Demontaj tugagan sana';
    }

    public function columns(User $user): array
    {
        $columns = [
            ['key' => 'number', 'label' => "Demontaj topshirig'i", 'type' => 'text'],
            ['key' => 'organization', 'label' => 'MGQB', 'type' => 'text'],
            ['key' => 'status', 'label' => 'Holat', 'type' => 'enum:dismantling_order_status'],
            ['key' => 'extracted_length_m', 'label' => 'Chiqarilgan kabel, kabel-m', 'type' => 'length'],
        ];
        foreach (MaterialType::forComposition() as $m) {
            $q = fn (string $key, string $what) => ['key' => "{$m->code}_{$key}", 'label' => "{$m->name}: {$what}, {$m->unit}", 'type' => 'quantity', 'unit' => $m->unit];
            array_push(
                $columns,
                $q('theoretical', 'nazariy'),
                $q('act', 'dalolatnoma'),
                $q('warehouse', 'ombor'),
                $q('act_diff', 'dalolatnoma − nazariy'),
                ['key' => "{$m->code}_act_diff_pct", 'label' => "{$m->name}: dalolatnoma − nazariy, %", 'type' => 'percent'],
                $q('wh_diff', 'ombor − dalolatnoma'),
                ['key' => "{$m->code}_wh_diff_pct", 'label' => "{$m->name}: ombor − dalolatnoma, %", 'type' => 'percent'],
            );
        }

        return $columns;
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $query = DismantlingOrder::query()->visibleTo($user)
            ->where(fn ($q) => $q->where('actual_length_m', '>', 0)->orWhereNotNull('act_masses_recorded_at'))
            ->with('organization:id,name,short_name')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id');
        $this->applyOrganization($query, $filters);

        return $this->applyDateRange($query, 'actual_end', $filters);
    }

    public function mapRow(mixed $row, User $user): array
    {
        /** @var DismantlingOrder $row */
        $balance = $this->calculator->orderBalance($row);
        $data = [
            'number' => $row->number,
            'organization' => $row->organization?->short_name ?? $row->organization?->name,
            'status' => $row->status->value,
            'extracted_length_m' => $balance['extracted_length_m'],
        ];

        foreach ($balance['materials'] as $code => $m) {
            $data += [
                "{$code}_theoretical" => $m['theoretical'],
                "{$code}_act" => $m['act'],
                "{$code}_warehouse" => $m['warehouse'],
                "{$code}_act_diff" => $m['act_vs_theoretical']['value'],
                "{$code}_act_diff_pct" => $m['act_vs_theoretical']['percent'],
                "{$code}_wh_diff" => $m['warehouse_vs_act']['value'],
                "{$code}_wh_diff_pct" => $m['warehouse_vs_act']['percent'],
            ];
        }

        return $data;
    }

    public function totalColumns(): array
    {
        $columns = [];
        foreach (MaterialType::forComposition() as $m) {
            array_push($columns, "{$m->code}_theoretical", "{$m->code}_act", "{$m->code}_warehouse");
        }

        return $columns;
    }
}

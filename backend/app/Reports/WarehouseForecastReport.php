<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\DismantlingEstimate;
use App\Models\MaterialItem;
use App\Models\User;
use App\Models\WarehouseRecoveryEstimate;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Warehouse forecast per estimate and material: theoretical, expected at the warehouse, then — for linked
 * orders — what the dismantling acts record and what the warehouse accepted. Four separate figures.
 */
final class WarehouseForecastReport extends Report
{
    public function key(): string
    {
        return 'warehouse_forecast';
    }

    public function title(): string
    {
        return 'Omborga topshirish prognozi va fakt';
    }

    public function availableTo(User $user): bool
    {
        return $user->can('estimates.view');
    }

    public function columns(User $user): array
    {
        return [
            ['key' => 'estimate', 'label' => 'Smeta', 'type' => 'text'],
            ['key' => 'version', 'label' => 'Versiya', 'type' => 'number'],
            ['key' => 'material', 'label' => 'Material', 'type' => 'text'],
            ['key' => 'unit', 'label' => 'Birlik', 'type' => 'text'],
            ['key' => 'theoretical', 'label' => 'Nazariy (prognoz)', 'type' => 'quantity'],
            ['key' => 'expected_warehouse', 'label' => 'Omborga kutilayotgan', 'type' => 'quantity'],
            ['key' => 'unit_price', 'label' => 'Birlik bahosi', 'type' => 'money'],
            ['key' => 'value', 'label' => 'Kutilayotgan qiymat', 'type' => 'money'],
            ['key' => 'act', 'label' => 'Dalolatnoma bo\'yicha (fakt)', 'type' => 'quantity'],
            ['key' => 'warehouse', 'label' => 'Ombor qabul qilgan (fakt)', 'type' => 'quantity'],
        ];
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $query = DismantlingEstimate::query()->visibleTo($user)->with(['currentVersion.recovery.materialType', 'orders.actMaterials'])->orderByDesc('id');
        $this->applyOrganization($query, $filters);

        return $query->get()->flatMap(function (DismantlingEstimate $e) {
            $orderIds = $e->orders->pluck('id');

            return $e->currentVersion->recovery->map(function (WarehouseRecoveryEstimate $r) use ($e, $orderIds) {
                $linked = $orderIds->isNotEmpty();

                return [
                    'estimate' => $e->number.($e->variant_label ? " ({$e->variant_label})" : ''),
                    'version' => $e->currentVersion->version_no,
                    'material' => $r->materialType->name,
                    'unit' => $r->unit === 'pcs' ? 'dona' : $r->unit,
                    'theoretical' => $r->theoretical_quantity,
                    'expected_warehouse' => $r->expected_warehouse_quantity,
                    'unit_price' => $r->unit_price,
                    'value' => $r->value,
                    // Facts only for orders linked to the estimate; none linked = no fact yet
                    'act' => $linked ? Decimal::sum($e->orders->flatMap->actMaterials->where('material_type_id', $r->material_type_id)->pluck('quantity'), 3) : null,
                    'warehouse' => $linked ? Decimal::sum(MaterialItem::query()->where('material_type_id', $r->material_type_id)->where('unit', $r->unit)
                        ->whereHas('receipt', fn ($q) => $q->whereIn('dismantling_order_id', $orderIds))->pluck('accepted_quantity'), 3) : null,
                ];
            });
        })->values();
    }

    public function mapRow(mixed $row, User $user): array
    {
        return $row;
    }
}

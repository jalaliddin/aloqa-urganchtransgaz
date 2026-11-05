<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\DismantlingEstimate;
use App\Models\DismantlingExpenseCategory;
use App\Models\MaterialType;
use App\Models\User;
use App\Services\EstimateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Pre-dismantling estimates for management: remaining cable metres, cost by category, cost per cable-metre and the
 * expected materials of the current version of every estimate. An estimate, not actual expenses.
 */
final class EstimatesReport extends Report
{
    public function __construct(private readonly EstimateService $estimates) {}

    public function key(): string
    {
        return 'estimates';
    }

    public function title(): string
    {
        return 'Demontajdan oldingi smetalar (taxminiy hisob-kitob)';
    }

    public function statusFilter(): ?string
    {
        return 'estimate_status';
    }

    public function availableTo(User $user): bool
    {
        return $user->can('estimates.view');
    }

    public function columns(User $user): array
    {
        $currency = config('aloqa.expenses.currency');

        return [
            ['key' => 'number', 'label' => 'Smeta', 'type' => 'text'],
            ['key' => 'title', 'label' => 'Nomi / variant', 'type' => 'text'],
            ['key' => 'organization', 'label' => 'MGQB', 'type' => 'text'],
            ['key' => 'version', 'label' => 'Versiya', 'type' => 'number'],
            ['key' => 'status', 'label' => 'Holat', 'type' => 'enum:estimate_status'],
            ['key' => 'route_m', 'label' => 'Trassa, m', 'type' => 'length'],
            ['key' => 'cable_count', 'label' => 'Kabellar', 'type' => 'number'],
            ['key' => 'remaining_m', 'label' => 'Demontaj uchun qoldiq, kabel-m', 'type' => 'length'],
            ...DismantlingExpenseCategory::query()->ordered()->get()->map(fn ($c) => ['key' => 'c_'.$c->code, 'label' => "{$c->name}, {$currency}", 'type' => 'money'])->all(),
            ['key' => 'cost_total', 'label' => "Jami smeta, {$currency}", 'type' => 'money'],
            ['key' => 'cost_per_cable_m', 'label' => "1 kabel-metr, {$currency}/m", 'type' => 'money_per_m'],
            ...MaterialType::forComposition()->map(fn ($m) => ['key' => 'm_'.$m->code, 'label' => "{$m->name} (kutilayotgan), {$m->unit}", 'type' => 'quantity', 'unit' => $m->unit])->all(),
            ['key' => 'warnings', 'label' => 'Ogohlantirishlar', 'type' => 'number'],
        ];
    }

    public function totalColumns(): array
    {
        return ['route_m', 'cable_count', 'remaining_m', ...DismantlingExpenseCategory::query()->pluck('code')->map(fn ($c) => 'c_'.$c)->all(), 'cost_total'];
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $query = DismantlingEstimate::query()->visibleTo($user)->with(['organization:id,name,short_name', 'currentVersion.recovery.materialType', 'currentVersion.lines'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->whereHas('currentVersion', fn ($w) => $w->where('status', $s)))
            ->orderByDesc('id');
        $this->applyOrganization($query, $filters);

        return $query->get()->map(function (DismantlingEstimate $e) {
            $v = $e->currentVersion;
            $s = $this->estimates->summary($v);
            $t = $v->snapshot['totals'] ?? [];
            $row = [
                'number' => $e->number,
                'title' => $e->title.($e->variant_label ? " ({$e->variant_label})" : ''),
                'organization' => $e->organization ? ($e->organization->short_name ?? $e->organization->name) : 'Markaziy',
                'version' => $v->version_no,
                'status' => $v->status->value,
                'route_m' => $t['route_m'] ?? null,
                'cable_count' => $t['cable_count'] ?? 0,
                'remaining_m' => $t['remaining_m'] ?? null,
            ];
            foreach (DismantlingExpenseCategory::query()->get() as $c) {
                $cat = collect($s['by_category'])->firstWhere('category_id', $c->id);
                // A category with an unpriced line is incomplete: null, not a partial sum
                $row['c_'.$c->code] = $cat === null ? '0.00' : $cat['amount'];
            }
            $row['cost_total'] = $s['cost_total'];
            $row['cost_per_cable_m'] = $s['cost_per_cable_m'];
            foreach (MaterialType::forComposition() as $m) {
                $r = $v->recovery->firstWhere('material_type_id', $m->id);
                $row['m_'.$m->code] = $r?->theoretical_quantity !== null ? (string) $r->theoretical_quantity : null;
            }
            $row['warnings'] = count($v->snapshot['warnings'] ?? []);

            return $row;
        });
    }

    public function mapRow(mixed $row, User $user): array
    {
        return $row;
    }
}

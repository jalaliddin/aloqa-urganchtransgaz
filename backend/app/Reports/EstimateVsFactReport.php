<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\DismantlingEstimate;
use App\Models\User;
use App\Services\EstimateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Plan (approved estimate) against fact (linked orders): costs by category, cable metres, with reasons. */
final class EstimateVsFactReport extends Report
{
    public function __construct(private readonly EstimateService $estimates) {}

    public function key(): string
    {
        return 'estimate_vs_fact';
    }

    public function title(): string
    {
        return 'Smeta va fakt taqqoslash';
    }

    public function availableTo(User $user): bool
    {
        return $user->can('estimates.view');
    }

    public function columns(User $user): array
    {
        return [
            ['key' => 'estimate', 'label' => 'Smeta', 'type' => 'text'],
            ['key' => 'orders', 'label' => 'Topshiriqlar', 'type' => 'text'],
            ['key' => 'label', 'label' => "Ko'rsatkich", 'type' => 'text'],
            ['key' => 'plan', 'label' => 'Reja', 'type' => 'number'],
            ['key' => 'fact', 'label' => 'Fakt', 'type' => 'number'],
            ['key' => 'difference', 'label' => 'Farq (fakt − reja)', 'type' => 'number'],
            ['key' => 'percent', 'label' => 'Farq, %', 'type' => 'percent'],
            ['key' => 'note', 'label' => 'Farq sababi', 'type' => 'text'],
        ];
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $query = DismantlingEstimate::query()->visibleTo($user)->with('currentVersion')->whereHas('orders')->orderByDesc('id');
        $this->applyOrganization($query, $filters);

        return $query->get()->flatMap(function (DismantlingEstimate $e) {
            $pf = $this->estimates->planVsFact($e);
            $orders = collect($pf['orders'])->pluck('number')->join(', ');

            return collect([...$pf['costs'], $pf['length']])->map(fn ($r) => [
                'estimate' => "{$e->number} (v{$pf['version_no']})",
                'orders' => $orders,
                'label' => $r['label'],
                'plan' => $r['plan'],
                'fact' => $r['fact'],
                'difference' => $r['difference'],
                'percent' => $r['percent'],
                'note' => $r['note'],
            ]);
        })->values();
    }

    public function mapRow(mixed $row, User $user): array
    {
        return $row;
    }
}

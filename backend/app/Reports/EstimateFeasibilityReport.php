<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\DismantlingEstimate;
use App\Models\User;
use App\Services\FeasibilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Does dismantling pay off — one row per estimate (its current version): value and cost of one metre of cable,
 * the verdict for own forces, the net result of every variant, the recommendation and the exchange answer.
 */
final class EstimateFeasibilityReport extends Report
{
    public function __construct(private readonly FeasibilityService $feasibility) {}

    public function key(): string
    {
        return 'estimate_feasibility';
    }

    public function title(): string
    {
        return "Demontaj o'zini oqlaydimi: variantlar va xulosa";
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
        $c = config('aloqa.expenses.currency');

        return [
            ['key' => 'number', 'label' => 'Smeta', 'type' => 'text'],
            ['key' => 'title', 'label' => 'Nomi / variant', 'type' => 'text'],
            ['key' => 'organization', 'label' => 'MGQB', 'type' => 'text'],
            ['key' => 'status', 'label' => 'Holat', 'type' => 'enum:estimate_status'],
            ['key' => 'remaining_m', 'label' => 'Qoldiq, kabel-m', 'type' => 'length'],
            ['key' => 'value_per_m', 'label' => "1 m dan olinadi, {$c}/m", 'type' => 'money_per_m'],
            ['key' => 'cost_per_m', 'label' => "1 m ga sarflanadi, {$c}/m", 'type' => 'money_per_m'],
            ['key' => 'net_per_m', 'label' => "1 m natija, {$c}/m", 'type' => 'money_per_m'],
            ['key' => 'own_verdict', 'label' => "O'z kuchimiz bilan", 'type' => 'text'],
            ['key' => 'own_net', 'label' => "O'z kuchimiz: sof natija, {$c}", 'type' => 'money'],
            ['key' => 'contractor_net', 'label' => "Pudratchi: sof natija, {$c}", 'type' => 'money'],
            ['key' => 'exchange_net', 'label' => "Birja: tushum, {$c}", 'type' => 'money'],
            ['key' => 'leave_net', 'label' => "Joyida qoldirish, {$c}", 'type' => 'money'],
            ['key' => 'recommended', 'label' => 'Tavsiya', 'type' => 'text'],
            ['key' => 'exchange', 'label' => 'Birjaga chiqarish', 'type' => 'text'],
        ];
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $query = DismantlingEstimate::query()->visibleTo($user)->with(['organization:id,name,short_name', 'currentVersion'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->whereHas('currentVersion', fn ($w) => $w->where('status', $s)))
            ->orderByDesc('id');
        $this->applyOrganization($query, $filters);

        return $query->get()->map(function (DismantlingEstimate $e) {
            $f = $this->feasibility->analyse($e->currentVersion);
            $variants = collect($f['variants'])->keyBy('key');
            // Only exact figures in the table; a range is not presented as a number
            $net = fn (string $k) => $variants[$k]['net_exact'] ? $variants[$k]['net_lo'] : null;

            return [
                'number' => $e->number,
                'title' => $e->title.($e->variant_label ? " ({$e->variant_label})" : ''),
                'organization' => $e->organization ? ($e->organization->short_name ?? $e->organization->name) : 'Markaziy',
                'status' => $e->currentVersion->status->value,
                'remaining_m' => $f['remaining_m'],
                'value_per_m' => $f['per_metre']['value_complete'] ? $f['per_metre']['value_lo'] : null,
                'cost_per_m' => $f['per_metre']['cost_complete'] ? $f['per_metre']['cost_lo'] : null,
                'net_per_m' => $f['per_metre']['net'],
                'own_verdict' => $f['own_verdict_label'],
                'own_net' => $net('own'),
                'contractor_net' => $net('contractor'),
                'exchange_net' => $net('exchange'),
                'leave_net' => $net('leave'),
                'recommended' => $f['recommended'] === null ? "aniqlab bo'lmaydi" : $variants[$f['recommended']]['label'],
                'exchange' => $f['exchange']['answer_label'],
            ];
        });
    }

    public function mapRow(mixed $row, User $user): array
    {
        return $row;
    }
}

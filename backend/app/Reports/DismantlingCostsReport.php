<?php

declare(strict_types=1);

namespace App\Reports;

use App\Enums\ExpenseStatus;
use App\Models\DismantlingExpense;
use App\Models\DismantlingExpenseCategory;
use App\Models\DismantlingOrder;
use App\Models\User;
use App\Services\ExpenseService;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Dismantling costs per order: approved amounts by category (one column per category of the dictionary),
 * not-yet-approved amounts separately, the unallocated part and cost per physical cable metre.
 * Filtered by a segment, amounts are the parts allocated to that segment and metres are its dismantled metres.
 * Kept apart from metal and material values.
 */
final class DismantlingCostsReport extends Report
{
    public function __construct(private readonly ExpenseService $expenses) {}

    public function key(): string
    {
        return 'dismantling_costs';
    }

    public function title(): string
    {
        return 'Demontaj xarajatlari va 1 kabel-metr tannarxi';
    }

    public function dateLabel(): ?string
    {
        return 'Xarajat sanasi';
    }

    public function extraFilters(): array
    {
        return ['dismantling_order_id', 'cable_type_id', 'cable_segment_id', 'category_id'];
    }

    public function availableTo(User $user): bool
    {
        return $user->can('expenses.view');
    }

    /** @return EloquentCollection<int, DismantlingExpenseCategory> */
    private function categories(): EloquentCollection
    {
        return once(fn () => DismantlingExpenseCategory::query()->ordered()->get());
    }

    public function columns(User $user): array
    {
        $currency = config('aloqa.expenses.currency');

        return [
            ['key' => 'number', 'label' => 'Topshiriq', 'type' => 'text'],
            ['key' => 'organization', 'label' => 'MGQB', 'type' => 'text'],
            ['key' => 'line', 'label' => 'Liniya', 'type' => 'text'],
            ['key' => 'cable_type', 'label' => 'Kabel turi', 'type' => 'text'],
            ['key' => 'status', 'label' => 'Topshiriq holati', 'type' => 'enum:dismantling_order_status'],
            ['key' => 'dismantled_length_m', 'label' => 'Demontaj qilingan kabel, kabel-m', 'type' => 'length'],
            ...$this->categories()->map(fn ($c) => ['key' => 'c_'.$c->code, 'label' => "{$c->name}, {$currency}", 'type' => 'money'])->all(),
            ['key' => 'approved_total', 'label' => "Tasdiqlangan xarajat, jami, {$currency}", 'type' => 'money'],
            ['key' => 'cost_per_cable_m', 'label' => "1 kabel-metr tannarxi, {$currency}/m", 'type' => 'money_per_m'],
            ['key' => 'unallocated_total', 'label' => "Taqsimlanmagan, {$currency}", 'type' => 'money'],
            ['key' => 'pending_total', 'label' => "Tasdiqlanmagan (qoralama/ko'rib chiqilmoqda), {$currency}", 'type' => 'money'],
        ];
    }

    public function totalColumns(): array
    {
        return ['dismantled_length_m', ...$this->categories()->map(fn ($c) => 'c_'.$c->code)->all(), 'approved_total', 'unallocated_total', 'pending_total'];
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $expenseFilter = function ($q) use ($filters): void {
            $q->where('status', '!=', ExpenseStatus::Cancelled->value)
                ->when($filters['category_id'] ?? null, fn ($w, $id) => $w->where('category_id', $id))
                ->when($filters['cable_segment_id'] ?? null, fn ($w, $id) => $w->whereHas('allocations', fn ($a) => $a->where('cable_segment_id', $id)));
            $this->applyDateRange($q, 'expense_date', $filters);
        };

        $query = DismantlingOrder::query()->visibleTo($user)
            ->with(['organization:id,name,short_name', 'cableLine:id,registry_number,name,cable_type_id', 'cableLine.cableType:id,name'])
            ->whereHas('expenses', $expenseFilter)
            ->when($filters['dismantling_order_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->when($filters['cable_type_id'] ?? null, fn ($q, $id) => $q->whereHas('cableLine', fn ($l) => $l->where('cable_type_id', $id)))
            ->when($filters['cable_segment_id'] ?? null, fn ($q, $id) => $q->whereHas('segments', fn ($s) => $s->where('cable_segments.id', $id)))
            ->orderByDesc('id');
        $this->applyOrganization($query, $filters);

        $orders = $query->get();
        $expenses = DismantlingExpense::query()
            ->whereIn('dismantling_order_id', $orders->pluck('id'))
            ->where($expenseFilter)
            ->with(['allocations', 'category:id,code'])
            ->get()
            ->groupBy('dismantling_order_id');

        return $orders->map(fn (DismantlingOrder $o) => $this->row($o, $expenses[$o->id] ?? collect(), $filters));
    }

    /**
     * @param  Collection<int, DismantlingExpense>  $lines
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function row(DismantlingOrder $order, Collection $lines, array $filters): array
    {
        $segmentId = isset($filters['cable_segment_id']) ? (int) $filters['cable_segment_id'] : null;
        $approved = $lines->where('status', ExpenseStatus::Approved);
        // With a segment filter only the part allocated to that segment counts
        $value = fn (DismantlingExpense $e) => $segmentId === null
            ? (string) $e->amount
            : Decimal::sum($e->allocations->where('cable_segment_id', $segmentId)->pluck('amount'));

        $total = Decimal::sum($approved->map($value));
        $metres = $segmentId === null
            ? (string) $order->actual_length_m
            : ($this->expenses->dismantledBySegment($order)[$segmentId] ?? '0.00');

        $row = [
            'number' => $order->number,
            'organization' => $order->organization?->short_name ?? $order->organization?->name,
            'line' => $order->cableLine?->registry_number.' — '.$order->cableLine?->name,
            'cable_type' => $order->cableLine?->cableType?->name,
            'status' => $order->status->value,
            'dismantled_length_m' => $metres,
        ];
        foreach ($this->categories() as $c) {
            $row['c_'.$c->code] = Decimal::sum($approved->where('category_id', $c->id)->map($value));
        }

        return $row + [
            'approved_total' => $total,
            // Null ("hisoblab bo'lmaydi") when nothing is dismantled yet — never 0
            'cost_per_cable_m' => $this->expenses->perMetre($total, $metres),
            'unallocated_total' => $segmentId === null
                ? Decimal::diff($total, Decimal::sum($approved->flatMap(fn ($e) => $e->allocations->pluck('amount'))))
                : null,
            'pending_total' => Decimal::sum($lines->whereIn('status', [ExpenseStatus::Draft, ExpenseStatus::InReview])->map($value)),
        ];
    }

    public function mapRow(mixed $row, User $user): array
    {
        return $row;
    }
}

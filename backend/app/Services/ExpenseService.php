<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertType;
use App\Enums\DismantlingEventType;
use App\Enums\DismantlingOrderStatus;
use App\Enums\DocumentType;
use App\Enums\ExpenseAllocationMethod;
use App\Enums\ExpenseStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\DismantlingExpense;
use App\Models\DismantlingExpenseCategory;
use App\Models\DismantlingOrder;
use App\Models\User;
use App\Support\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dismantling expenses: entry, review, approval and allocation over the order's segments.
 *
 * Rules:
 * - amount = quantity × unit price, computed here (never taken from the client), 2 decimals, half-up;
 * - only a draft is edited; an approved line is immutable — a correction is a new line referring to it;
 * - the person who entered or submitted a line cannot approve it;
 * - allocations add up to the amount exactly; what cannot be allocated yet is reported as unallocated;
 * - cost per cable metre uses approved lines only and is not computed for zero / unknown length.
 */
final class ExpenseService
{
    private const EDITABLE = [
        'category_id', 'description', 'unit_id', 'quantity', 'unit_price', 'expense_date', 'cable_segment_id',
        'parallel_cable_instance_id', 'allocation_method', 'responsible_person', 'note',
    ];

    public function __construct(
        private readonly SequenceService $sequences,
        private readonly AuditLogger $audit,
        private readonly AlertService $alerts,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(DismantlingOrder $order, array $data, User $user, ?DismantlingExpense $corrects = null): DismantlingExpense
    {
        if ($order->status === DismantlingOrderStatus::Cancelled) {
            throw new BusinessRuleException("Bekor qilingan topshiriqqa xarajat kiritib bo'lmaydi.", rule: 'invalid_status');
        }
        $data = $this->normalise($order, $data, $corrects);

        $expense = DB::transaction(function () use ($order, $data, $user, $corrects): DismantlingExpense {
            $expense = $order->expenses()->create([
                ...Arr::only($data, self::EDITABLE),
                'number' => $this->sequences->next('XR', 5),
                'organization_id' => $order->organization_id,
                'currency' => config('aloqa.expenses.currency'),
                'amount' => $this->amount($data['quantity'], $data['unit_price']),
                'status' => ExpenseStatus::Draft,
                'corrects_expense_id' => $corrects?->id,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $this->allocate($expense, $data['shares'] ?? null);

            return $expense;
        });
        $this->audit->log($corrects ? 'expense_correction_created' : 'expense_created', $expense, null, $this->snapshot($expense), null, $expense->organization_id);

        return $expense;
    }

    /** @param array<string, mixed> $data */
    public function update(DismantlingExpense $expense, array $data, User $user): DismantlingExpense
    {
        if (! $expense->isEditable()) {
            throw new BusinessRuleException("Faqat qoralama holatidagi xarajat tahrirlanadi. Tasdiqlangan xarajat o'zgarmaydi — tuzatish yozuvini kiriting.", rule: 'expense_locked');
        }
        $data = $this->normalise($expense->order, [...$this->current($expense), ...$data], $expense->corrects);
        $old = $this->snapshot($expense);

        DB::transaction(function () use ($expense, $data, $user): void {
            $expense->update([
                ...Arr::only($data, self::EDITABLE),
                'amount' => $this->amount($data['quantity'], $data['unit_price']),
                'updated_by' => $user->id,
            ]);
            $this->allocate($expense, $data['shares'] ?? null);
        });
        $this->audit->log('expense_updated', $expense, $old, $this->snapshot($expense), null, $expense->organization_id);

        return $expense;
    }

    public function submit(DismantlingExpense $expense, User $user): DismantlingExpense
    {
        $this->assertStatus($expense, [ExpenseStatus::Draft]);
        $expense->update(['status' => ExpenseStatus::InReview, 'submitted_by' => $user->id, 'submitted_at' => now(), 'updated_by' => $user->id]);
        $this->audit->log('expense_submitted', $expense, ['status' => ExpenseStatus::Draft->value], ['status' => ExpenseStatus::InReview->value], null, $expense->organization_id);

        return $expense;
    }

    /** Reviewer sends a line back to the author for changes. */
    public function returnToDraft(DismantlingExpense $expense, string $reason, User $user): DismantlingExpense
    {
        $this->assertStatus($expense, [ExpenseStatus::InReview]);
        $expense->update(['status' => ExpenseStatus::Draft, 'submitted_by' => null, 'submitted_at' => null, 'updated_by' => $user->id]);
        $this->audit->log('expense_returned', $expense, ['status' => ExpenseStatus::InReview->value], ['status' => ExpenseStatus::Draft->value], $reason, $expense->organization_id);

        return $expense;
    }

    public function approve(DismantlingExpense $expense, User $user, ?string $comment = null): DismantlingExpense
    {
        $this->assertStatus($expense, [ExpenseStatus::InReview]);
        if (in_array($user->id, array_filter([$expense->created_by, $expense->submitted_by]), true)) {
            $this->alerts->raise(
                AlertType::SegregationOfDuties,
                sprintf("Xarajatni kiritgan foydalanuvchi (%s) uni o'zi tasdiqlashga urindi: %s.", $user->name, $expense->number),
                $expense,
                data: ['user_id' => $user->id, 'action' => 'expense_approval'],
                organizationId: $expense->organization_id,
                fingerprintSuffix: 'user:'.$user->id,
            );

            throw new BusinessRuleException("Xarajatni kiritgan yoki tekshiruvga yuborgan shaxs uni o'zi tasdiqlay olmaydi.", rule: 'segregation_of_duties');
        }
        $hasBasis = $expense->documents()->whereNull('voided_at')
            ->whereIn('type', array_map(fn (DocumentType $t) => $t->value, DocumentType::expenseBasis()))->exists();
        if (! $hasBasis) {
            throw new BusinessRuleException(
                "Tasdiqlash uchun asos hujjat biriktiring: tabel/naryad, yo'l varaqasi, yoqilg'i cheki/hisob-faktura, xizmat dalolatnomasi, shartnoma yoki to'lov hujjati.",
                rule: 'expense_document_required',
            );
        }
        if ($expense->corrects !== null) {
            $this->assertCorrectionKeepsTotalPositive($expense);
        }

        DB::transaction(function () use ($expense, $user): void {
            $expense->update(['status' => ExpenseStatus::Approved, 'approved_by' => $user->id, 'approved_at' => now(), 'updated_by' => $user->id]);
            // Proportional shares follow the cable metres dismantled so far
            if ($expense->allocation_method === ExpenseAllocationMethod::Proportional) {
                $this->allocate($expense);
            }
        });
        $this->audit->log('expense_approved', $expense, ['status' => ExpenseStatus::InReview->value], ['status' => ExpenseStatus::Approved->value, 'amount' => (string) $expense->amount], $comment, $expense->organization_id);

        return $expense;
    }

    public function cancel(DismantlingExpense $expense, string $reason, User $user): DismantlingExpense
    {
        $this->assertStatus($expense, [ExpenseStatus::Draft, ExpenseStatus::InReview]);
        $from = $expense->status;
        $expense->update(['status' => ExpenseStatus::Cancelled, 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => $reason, 'updated_by' => $user->id]);
        $this->audit->log('expense_cancelled', $expense, ['status' => $from->value], ['status' => ExpenseStatus::Cancelled->value], $reason, $expense->organization_id);

        return $expense;
    }

    /** @param array<string, mixed> $data */
    public function correct(DismantlingExpense $original, array $data, User $user): DismantlingExpense
    {
        if ($original->status !== ExpenseStatus::Approved || $original->corrects_expense_id !== null) {
            throw new BusinessRuleException('Tuzatish faqat tasdiqlangan asosiy xarajat yozuviga kiritiladi.', rule: 'invalid_status');
        }

        return $this->create($original->order, [
            'category_id' => $original->category_id,
            'unit_id' => $original->unit_id,
            'cable_segment_id' => $original->cable_segment_id,
            'parallel_cable_instance_id' => $original->parallel_cable_instance_id,
            'allocation_method' => $original->allocation_method->value,
            'shares' => $original->allocation_method === ExpenseAllocationMethod::Manual
                ? $original->allocations->map(fn ($a) => ['cable_segment_id' => $a->cable_segment_id, 'parallel_cable_instance_id' => $a->parallel_cable_instance_id, 'share_percent' => (string) $a->share_percent])->all()
                : null,
            ...$data,
        ], $user, $original);
    }

    /** Recomputes proportional allocations of an order after new progress (approved lines included: shares are derived figures). */
    public function reallocateOrder(DismantlingOrder $order): void
    {
        $order->expenses()
            ->where('allocation_method', ExpenseAllocationMethod::Proportional->value)
            ->where('status', '!=', ExpenseStatus::Cancelled->value)
            ->get()
            ->each(fn (DismantlingExpense $e) => $this->allocate($e));
    }

    /**
     * Totals of an order: approved amounts by category, pending (not yet approved) separately,
     * unallocated part and cost per cable metre.
     *
     * @return array<string, mixed>
     */
    public function summary(DismantlingOrder $order): array
    {
        $expenses = $order->expenses()->with(['category:id,code,name', 'allocations'])->get();
        $approved = $expenses->where('status', ExpenseStatus::Approved);
        $pending = $expenses->whereIn('status', [ExpenseStatus::Draft, ExpenseStatus::InReview]);
        $total = Decimal::sum($approved->pluck('amount'));
        $allocated = Decimal::sum($approved->flatMap(fn ($e) => $e->allocations->pluck('amount')));
        $metres = (string) $order->actual_length_m;

        return [
            'currency' => config('aloqa.expenses.currency'),
            'approved_total' => $total,
            'pending_total' => Decimal::sum($pending->pluck('amount')),
            'pending_count' => $pending->count(),
            'by_category' => DismantlingExpenseCategory::query()->ordered()->get()
                ->map(fn ($c) => ['category_id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'amount' => Decimal::sum($approved->where('category_id', $c->id)->pluck('amount'))])
                ->filter(fn ($row) => ! Decimal::of($row['amount'])->isZero())
                ->values(),
            'allocated_total' => $allocated,
            'unallocated_total' => Decimal::diff($total, $allocated),
            'dismantled_length_m' => $metres,
            'cost_per_cable_m' => $this->perMetre($total, $metres),
        ];
    }

    /** Cost per metre, or null ("hisoblab bo'lmaydi") when the length is zero or unknown. */
    public function perMetre(?string $amount, ?string $metres): ?string
    {
        if ($amount === null || $metres === null || Decimal::of($metres)->isZero() || Decimal::of($metres)->isNegative()) {
            return null;
        }

        return (string) Decimal::of($amount)->dividedBy(Decimal::of($metres), 2, RoundingMode::HalfUp);
    }

    public function amount(string|int|float $quantity, string|int|float $unitPrice): string
    {
        return (string) Decimal::of($quantity, 3)->multipliedBy(Decimal::of($unitPrice, 2))->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Dismantled cable metres per segment of the order (progress records). When the order has a single
     * segment, progress without a segment belongs to it; otherwise such metres stay unassigned.
     *
     * @return Collection<int, string> segment id => cable metres
     */
    public function dismantledBySegment(DismantlingOrder $order): Collection
    {
        $segmentIds = $order->segments()->pluck('cable_segments.id');
        $events = $order->events()->where('type', DismantlingEventType::Progress->value)->get(['cable_segment_id', 'extracted_length_m']);
        $single = $segmentIds->count() === 1 ? $segmentIds->first() : null;

        return $segmentIds->mapWithKeys(fn ($id) => [$id => Decimal::sum(
            $events->filter(fn ($e) => (int) $e->cable_segment_id === (int) $id || ($single !== null && $e->cable_segment_id === null))->pluck('extracted_length_m'),
        )]);
    }

    /**
     * Writes the allocation rows of an expense. Rounding remainder goes to the largest share,
     * so a fully allocated expense adds up exactly.
     *
     * @param  list<array{cable_segment_id: int, parallel_cable_instance_id?: ?int, share_percent: string}>|null  $shares  manual method only
     */
    public function allocate(DismantlingExpense $expense, ?array $shares = null): void
    {
        $order = $expense->order;
        $amount = BigDecimal::of((string) $expense->amount);
        $rows = [];

        switch ($expense->allocation_method) {
            case ExpenseAllocationMethod::Direct:
                $rows[] = ['cable_segment_id' => $expense->cable_segment_id, 'parallel_cable_instance_id' => $expense->parallel_cable_instance_id, 'share' => BigDecimal::of(100), 'basis' => null];
                break;

            case ExpenseAllocationMethod::Manual:
                $shares ??= $expense->allocations->map(fn ($a) => ['cable_segment_id' => $a->cable_segment_id, 'parallel_cable_instance_id' => $a->parallel_cable_instance_id, 'share_percent' => (string) $a->share_percent])->all();
                foreach ($shares as $s) {
                    $rows[] = ['cable_segment_id' => $s['cable_segment_id'], 'parallel_cable_instance_id' => $s['parallel_cable_instance_id'] ?? null, 'share' => Decimal::of($s['share_percent'], 4), 'basis' => null];
                }
                break;

            case ExpenseAllocationMethod::Proportional:
                $metres = $this->dismantledBySegment($order);
                $total = Decimal::of((string) $order->actual_length_m);
                if (! $total->isZero()) {
                    foreach ($metres as $segmentId => $m) {
                        if (! Decimal::of($m)->isZero()) {
                            $rows[] = ['cable_segment_id' => $segmentId, 'parallel_cable_instance_id' => null, 'share' => Decimal::of($m)->multipliedBy(100)->dividedBy($total, 4, RoundingMode::HalfUp), 'basis' => $m];
                        }
                    }
                }
                break;
        }

        $parts = array_map(fn ($r) => $amount->multipliedBy($r['share'])->dividedBy(100, 2, RoundingMode::HalfUp), $rows);
        $shareSum = array_reduce($rows, fn (BigDecimal $c, $r) => $c->plus($r['share']), BigDecimal::zero());
        // Fully allocated (100 %): the rounding remainder goes to the largest part so the sum is exact
        if ($rows !== [] && $shareSum->isEqualTo(100)) {
            $remainder = $amount->minus(array_reduce($parts, fn (BigDecimal $c, BigDecimal $p) => $c->plus($p), BigDecimal::zero()));
            $largest = 0;
            foreach ($rows as $i => $r) {
                if ($r['share']->isGreaterThan($rows[$largest]['share'])) {
                    $largest = $i;
                }
            }
            $parts[$largest] = $parts[$largest]->plus($remainder);
        }

        $expense->allocations()->delete();
        foreach ($rows as $i => $r) {
            $expense->allocations()->create([
                'cable_segment_id' => $r['cable_segment_id'],
                'parallel_cable_instance_id' => $r['parallel_cable_instance_id'],
                'share_percent' => (string) $r['share']->toScale(4),
                'amount' => (string) $parts[$i]->toScale(2),
                'basis_length_m' => $r['basis'],
            ]);
        }
        $expense->unsetRelation('allocations');
    }

    /**
     * Validates references against the order and the dictionaries; returns data with normalised values.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalise(DismantlingOrder $order, array $data, ?DismantlingExpense $corrects): array
    {
        $category = DismantlingExpenseCategory::query()->with('units')->find($data['category_id'] ?? 0);
        if ($category === null || (! $category->is_active && $corrects === null)) {
            throw ValidationException::withMessages(['category_id' => ['Faol xarajat toifasini tanlang.']]);
        }
        if (! $category->allowsUnit((int) $data['unit_id'])) {
            throw ValidationException::withMessages(['unit_id' => ["Bu toifa uchun o'lchov birligi mos emas: ".$category->units->pluck('name')->join(', ').'.']]);
        }
        if (Decimal::of($data['quantity'], 3)->isZero()) {
            throw ValidationException::withMessages(['quantity' => ["Miqdor noldan farqli bo'lishi kerak."]]);
        }
        if ($corrects === null && Decimal::of($data['quantity'], 3)->isNegative()) {
            throw ValidationException::withMessages(['quantity' => ["Manfiy miqdor faqat tasdiqlangan xarajatni tuzatish (storno) yozuvida bo'ladi."]]);
        }

        $orderSegments = $order->segments()->pluck('cable_segments.id');
        $orderCables = $order->cables()->get(['parallel_cable_instances.id', 'parallel_cable_instances.cable_segment_id'])->pluck('cable_segment_id', 'id');
        $assertTarget = function (?int $segmentId, ?int $cableId, string $field) use ($orderSegments, $orderCables): void {
            if ($segmentId === null || ! $orderSegments->contains($segmentId)) {
                throw ValidationException::withMessages([$field => ['Uchastka ushbu demontaj topshirig\'iga kirmaydi.']]);
            }
            if ($cableId !== null && ($orderCables[$cableId] ?? null) !== $segmentId) {
                throw ValidationException::withMessages([$field => ['Kabel ushbu uchastkada topshiriqqa kiritilmagan.']]);
            }
        };

        $method = ExpenseAllocationMethod::from($data['allocation_method'] ?? ExpenseAllocationMethod::Proportional->value);
        $data['allocation_method'] = $method->value;
        if ($method === ExpenseAllocationMethod::Direct) {
            $data['cable_segment_id'] ??= $orderSegments->count() === 1 ? $orderSegments->first() : null;
            $assertTarget(isset($data['cable_segment_id']) ? (int) $data['cable_segment_id'] : null, isset($data['parallel_cable_instance_id']) ? (int) $data['parallel_cable_instance_id'] : null, 'cable_segment_id');
        } else {
            $data['cable_segment_id'] = null;
            $data['parallel_cable_instance_id'] = null;
        }

        if ($method === ExpenseAllocationMethod::Manual) {
            $shares = $data['shares'] ?? [];
            if ($shares === []) {
                throw ValidationException::withMessages(['shares' => ["Qo'lda taqsimlash uchun uchastkalar ulushini kiriting."]]);
            }
            $keys = [];
            $sum = BigDecimal::zero();
            foreach ($shares as $i => $s) {
                $assertTarget((int) $s['cable_segment_id'], isset($s['parallel_cable_instance_id']) ? (int) $s['parallel_cable_instance_id'] : null, "shares.{$i}.cable_segment_id");
                $key = $s['cable_segment_id'].':'.($s['parallel_cable_instance_id'] ?? '');
                if (isset($keys[$key])) {
                    throw ValidationException::withMessages(["shares.{$i}.cable_segment_id" => ['Bir uchastka (kabel) ikki marta ko\'rsatilgan: xarajat ikki marta hisoblanadi.']]);
                }
                $keys[$key] = true;
                $sum = $sum->plus(Decimal::of($s['share_percent'], 4));
            }
            if (! $sum->isEqualTo(100)) {
                throw ValidationException::withMessages(['shares' => ["Ulushlar yig'indisi 100% bo'lishi kerak (hozir {$sum->toScale(4)}%)."]]);
            }
        } else {
            $data['shares'] = null;
        }

        return $data;
    }

    private function assertCorrectionKeepsTotalPositive(DismantlingExpense $correction): void
    {
        $original = $correction->corrects;
        $after = Decimal::sum([
            (string) $original->amount,
            ...$original->corrections()->approved()->pluck('amount')->map(fn ($a) => (string) $a)->all(),
            (string) $correction->amount,
        ]);
        if (Decimal::of($after)->isNegative()) {
            throw new BusinessRuleException("Tuzatishdan keyin xarajat summasi manfiy bo'lib qoladi ({$after}).", rule: 'expense_negative_total');
        }
    }

    /** @param list<ExpenseStatus> $allowed */
    private function assertStatus(DismantlingExpense $expense, array $allowed): void
    {
        if (! in_array($expense->status, $allowed, true)) {
            throw new BusinessRuleException("Xarajat holati bu amalga mos emas ({$expense->status->label()}).", rule: 'invalid_status');
        }
    }

    /** @return array<string, mixed> */
    private function current(DismantlingExpense $expense): array
    {
        return [
            ...Arr::only($expense->only(self::EDITABLE), self::EDITABLE),
            'allocation_method' => $expense->allocation_method->value,
            'expense_date' => $expense->expense_date?->toDateString(),
            'quantity' => (string) $expense->quantity,
            'unit_price' => (string) $expense->unit_price,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(DismantlingExpense $expense): array
    {
        return [
            'category_id' => $expense->category_id,
            'description' => $expense->description,
            'unit_id' => $expense->unit_id,
            'quantity' => (string) $expense->quantity,
            'unit_price' => (string) $expense->unit_price,
            'amount' => (string) $expense->amount,
            'currency' => $expense->currency,
            'expense_date' => $expense->expense_date?->toDateString(),
            'allocation_method' => $expense->allocation_method->value,
            'cable_segment_id' => $expense->cable_segment_id,
            'allocations' => $expense->allocations()->get()->map(fn ($a) => [$a->cable_segment_id, $a->parallel_cable_instance_id, (string) $a->share_percent, (string) $a->amount])->all(),
        ];
    }
}

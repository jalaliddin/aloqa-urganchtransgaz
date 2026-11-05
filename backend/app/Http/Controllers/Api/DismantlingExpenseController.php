<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ExpenseAllocationMethod;
use App\Enums\ExpenseStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\DismantlingExpenseResource;
use App\Models\DismantlingExpense;
use App\Models\DismantlingOrder;
use App\Services\ExpenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Expense lines of a dismantling order; amounts only for users with expenses.view. */
class DismantlingExpenseController extends Controller
{
    public function __construct(private readonly ExpenseService $expenses) {}

    public function index(Request $request, DismantlingOrder $dismantlingOrder): JsonResponse
    {
        $this->authorize('view', $dismantlingOrder);
        $this->authorize('viewAny', DismantlingExpense::class);
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(ExpenseStatus::class)],
            'category_id' => ['nullable', 'integer'],
        ]);

        $lines = $dismantlingOrder->expenses()
            ->with(['category:id,code,name', 'unit:id,code,name', 'segment:id,code', 'allocations.segment:id,code', 'creator:id,name', 'submitter:id,name', 'approver:id,name', 'canceller:id,name', 'corrects:id,number', 'corrections'])
            ->withCount(['documents' => fn ($q) => $q->whereNull('voided_at')])
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v))
            ->orderByDesc('expense_date')->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => DismantlingExpenseResource::collection($lines)->resolve(),
            'summary' => $this->expenses->summary($dismantlingOrder),
            'can' => ['create' => $request->user()->can('createFor', [DismantlingExpense::class, $dismantlingOrder])],
        ]);
    }

    public function store(Request $request, DismantlingOrder $dismantlingOrder): JsonResponse
    {
        $this->authorize('createFor', [DismantlingExpense::class, $dismantlingOrder]);
        $expense = $this->expenses->create($dismantlingOrder, $this->validated($request, true), $request->user());

        return $this->show($expense)->response()->setStatusCode(201);
    }

    public function show(DismantlingExpense $expense): DismantlingExpenseResource
    {
        $this->authorize('view', $expense);

        return new DismantlingExpenseResource($expense->load(['order:id,number', 'category:id,code,name', 'unit:id,code,name', 'segment:id,code', 'allocations.segment:id,code', 'creator:id,name', 'submitter:id,name', 'approver:id,name', 'canceller:id,name', 'corrects:id,number', 'corrections'])
            ->loadCount(['documents' => fn ($q) => $q->whereNull('voided_at')]));
    }

    public function update(Request $request, DismantlingExpense $expense): DismantlingExpenseResource
    {
        $this->authorize('update', $expense);

        return $this->show($this->expenses->update($expense, $this->validated($request, false), $request->user()));
    }

    public function submit(Request $request, DismantlingExpense $expense): DismantlingExpenseResource
    {
        $this->authorize('submit', $expense);

        return $this->show($this->expenses->submit($expense, $request->user()));
    }

    public function approve(Request $request, DismantlingExpense $expense): DismantlingExpenseResource
    {
        $this->authorize('approve', $expense);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:1000']]);

        return $this->show($this->expenses->approve($expense, $request->user(), $data['comment'] ?? null));
    }

    public function returnToDraft(Request $request, DismantlingExpense $expense): DismantlingExpenseResource
    {
        $this->authorize('approve', $expense);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->show($this->expenses->returnToDraft($expense, $data['reason'], $request->user()));
    }

    public function cancel(Request $request, DismantlingExpense $expense): DismantlingExpenseResource
    {
        $this->authorize('cancel', $expense);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->show($this->expenses->cancel($expense, $data['reason'], $request->user()));
    }

    public function correct(Request $request, DismantlingExpense $expense): JsonResponse
    {
        $this->authorize('correct', $expense);
        $data = $request->validate([
            'description' => ['required', 'string', 'min:3', 'max:500'],
            // Negative quantity reverses (part of) the approved line
            'quantity' => ['required', 'numeric', 'decimal:0,3', 'between:-99999999,99999999'],
            'unit_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'expense_date' => ['required', 'date', 'before_or_equal:today'],
            'responsible_person' => ['nullable', 'string', 'max:255'],
            'note' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        return $this->show($this->expenses->correct($expense->load('allocations'), $data, $request->user()))->response()->setStatusCode(201);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'category_id' => [$required, 'integer'],
            'description' => [$required, 'string', 'min:3', 'max:500'],
            'unit_id' => [$required, 'integer', Rule::exists('measurement_units', 'id')->where('is_active', true)],
            'quantity' => [$required, 'numeric', 'decimal:0,3', 'gt:0', 'max:99999999'],
            'unit_price' => [$required, 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'currency' => ['sometimes', Rule::in([config('aloqa.expenses.currency')])],
            'expense_date' => [$required, 'date', 'before_or_equal:today'],
            'allocation_method' => [$required, Rule::enum(ExpenseAllocationMethod::class)],
            'cable_segment_id' => ['nullable', 'integer'],
            'parallel_cable_instance_id' => ['nullable', 'integer'],
            'shares' => ['nullable', 'array', 'max:500'],
            'shares.*.cable_segment_id' => ['required', 'integer'],
            'shares.*.parallel_cable_instance_id' => ['nullable', 'integer'],
            'shares.*.share_percent' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:100'],
            'responsible_person' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], [
            'quantity.gt' => "Miqdor musbat bo'lishi kerak (kamaytirish — tasdiqlangan xarajatga tuzatish orqali).",
            'expense_date.before_or_equal' => "Xarajat sanasi kelajakda bo'lmaydi.",
        ]);
    }
}

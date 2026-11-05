<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DismantlingExpense;
use App\Models\DismantlingExpenseCategory;
use App\Models\MeasurementUnit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Expense categories and measurement units. Read by everyone who works with expenses, changed with
 * expense_dictionaries.manage. Nothing is deleted: a used entry is deactivated so history stays intact.
 */
class ExpenseDictionaryController extends Controller
{
    public function categories(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('expenses.view') || $request->user()->can('expense_dictionaries.manage'), 403);

        return response()->json(['data' => DismantlingExpenseCategory::query()->with(['units:id', 'defaultUnit:id,name'])->ordered()->get()->map(fn ($c) => $this->category($c))]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('expense_dictionaries.manage'), 403);
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,31}$/', Rule::unique('dismantling_expense_categories', 'code')],
            ...$this->categoryRules(),
        ]);
        $category = DismantlingExpenseCategory::query()->create([...collect($data)->except('unit_ids')->all(), 'is_system' => false]);
        $category->units()->sync($data['unit_ids'] ?? []);

        return response()->json(['data' => $this->category($category->load('units:id', 'defaultUnit:id,name'))], 201);
    }

    public function updateCategory(Request $request, DismantlingExpenseCategory $category): JsonResponse
    {
        abort_unless($request->user()->can('expense_dictionaries.manage'), 403);
        $data = $request->validate($this->categoryRules());
        $category->update(collect($data)->except('unit_ids')->all());
        $category->units()->sync($data['unit_ids'] ?? []);

        return response()->json(['data' => $this->category($category->load('units:id', 'defaultUnit:id,name'))]);
    }

    public function units(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('expenses.view') || $request->user()->can('expense_dictionaries.manage'), 403);

        return response()->json(['data' => MeasurementUnit::query()->ordered()->get(['id', 'code', 'name', 'is_active', 'sort_order'])]);
    }

    public function storeUnit(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('expense_dictionaries.manage'), 403);
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,31}$/', Rule::unique('measurement_units', 'code')],
            'name' => ['required', 'string', 'max:64', Rule::unique('measurement_units', 'name')],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        return response()->json(['data' => MeasurementUnit::query()->create($data)], 201);
    }

    public function updateUnit(Request $request, MeasurementUnit $unit): JsonResponse
    {
        abort_unless($request->user()->can('expense_dictionaries.manage'), 403);
        $data = $request->validate([
            // A unit already used by expense lines keeps its meaning: only deactivation and order change
            'name' => [DismantlingExpense::query()->where('unit_id', $unit->id)->exists() ? Rule::in([$unit->name]) : 'required', 'string', 'max:64', Rule::unique('measurement_units', 'name')->ignore($unit->id)],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], ['name.in' => "Bu birlik xarajatlarda ishlatilgan: nomini o'zgartirib bo'lmaydi, yangi birlik qo'shing."]);
        $unit->update($data);

        return response()->json(['data' => $unit]);
    }

    /** @return array<string, mixed> */
    private function categoryRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'default_unit_id' => ['nullable', 'integer', Rule::exists('measurement_units', 'id')],
            'unit_ids' => ['nullable', 'array'],
            'unit_ids.*' => ['integer', 'distinct', Rule::exists('measurement_units', 'id')],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, mixed> */
    private function category(DismantlingExpenseCategory $c): array
    {
        return [
            'id' => $c->id,
            'code' => $c->code,
            'name' => $c->name,
            'default_unit_id' => $c->default_unit_id,
            'default_unit' => $c->defaultUnit?->name,
            'unit_ids' => $c->units->pluck('id')->values(),
            'is_active' => $c->is_active,
            'is_system' => $c->is_system,
            'sort_order' => $c->sort_order,
            'notes' => $c->notes,
        ];
    }
}

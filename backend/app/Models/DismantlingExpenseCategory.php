<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Expense category (labour, vehicles, fuel, …). Deactivated, never deleted once used. */
class DismantlingExpenseCategory extends Model
{
    use Auditable;

    protected $fillable = ['code', 'name', 'default_unit_id', 'is_active', 'is_system', 'sort_order', 'notes'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_system' => 'boolean', 'sort_order' => 'integer'];
    }

    public function defaultUnit(): BelongsTo
    {
        return $this->belongsTo(MeasurementUnit::class, 'default_unit_id');
    }

    /** Units an expense of this category may use; empty = any active unit. */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(MeasurementUnit::class, 'dismantling_expense_category_units', 'category_id', 'unit_id');
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    public function allowsUnit(int $unitId): bool
    {
        $allowed = $this->units->pluck('id');

        return $allowed->isEmpty() || $allowed->contains($unitId);
    }
}

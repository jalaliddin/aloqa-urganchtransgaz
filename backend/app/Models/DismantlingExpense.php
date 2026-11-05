<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExpenseAllocationMethod;
use App\Enums\ExpenseStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * One expense line of a dismantling order. The amount is always quantity × unit price computed on the server.
 * Approved lines are immutable; a correction is a separate line pointing at the corrected one.
 */
class DismantlingExpense extends Model
{
    use Auditable, BelongsToOrganization;

    protected $fillable = [
        'number', 'organization_id', 'dismantling_order_id', 'category_id', 'description', 'unit_id', 'quantity',
        'unit_price', 'currency', 'amount', 'expense_date', 'cable_segment_id', 'parallel_cable_instance_id',
        'allocation_method', 'responsible_person', 'note', 'status', 'corrects_expense_id',
        'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'cancelled_by', 'cancelled_at', 'cancel_reason',
        'created_by', 'updated_by', 'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
            'expense_date' => 'date',
            'status' => ExpenseStatus::class,
            'allocation_method' => ExpenseAllocationMethod::class,
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(DismantlingOrder::class, 'dismantling_order_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(DismantlingExpenseCategory::class, 'category_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(MeasurementUnit::class, 'unit_id');
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(CableSegment::class, 'cable_segment_id');
    }

    public function cable(): BelongsTo
    {
        return $this->belongsTo(ParallelCableInstance::class, 'parallel_cable_instance_id');
    }

    public function corrects(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_expense_id');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(self::class, 'corrects_expense_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(DismantlingExpenseAllocation::class, 'expense_id');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', ExpenseStatus::Approved->value);
    }

    public function isEditable(): bool
    {
        return $this->status === ExpenseStatus::Draft;
    }

    public function auditLabel(): string
    {
        return "Xarajat {$this->number}";
    }
}

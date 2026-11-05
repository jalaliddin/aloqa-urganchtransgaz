<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Part of an expense assigned to a segment (and optionally one of its cables). */
class DismantlingExpenseAllocation extends Model
{
    protected $fillable = ['expense_id', 'cable_segment_id', 'parallel_cable_instance_id', 'share_percent', 'amount', 'basis_length_m'];

    protected function casts(): array
    {
        return ['share_percent' => 'decimal:4', 'amount' => 'decimal:2', 'basis_length_m' => 'decimal:2'];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(DismantlingExpense::class, 'expense_id');
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(CableSegment::class, 'cable_segment_id');
    }

    public function cable(): BelongsTo
    {
        return $this->belongsTo(ParallelCableInstance::class, 'parallel_cable_instance_id');
    }
}

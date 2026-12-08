<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstimateStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A calculated version of an estimate; frozen (snapshot, lines, prices) once approved. */
class DismantlingEstimateVersion extends Model
{
    use Auditable;

    protected $fillable = [
        'estimate_id', 'version_no', 'status', 'selection', 'snapshot', 'feasibility', 'calculated_at', 'currency', 'notes', 'prepared_by',
        'submitted_by', 'submitted_at', 'technical_checked_by', 'technical_checked_at', 'technical_comment', 'prices_checked_by',
        'prices_checked_at', 'prices_comment', 'approved_by', 'approved_at', 'approval_comment', 'returned_by', 'returned_at', 'return_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => EstimateStatus::class,
            'selection' => 'array',
            'snapshot' => 'array',
            'feasibility' => 'array',
            'calculated_at' => 'datetime',
            'submitted_at' => 'datetime',
            'technical_checked_at' => 'datetime',
            'prices_checked_at' => 'datetime',
            'approved_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(DismantlingEstimate::class, 'estimate_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DismantlingEstimateLine::class, 'version_id')->orderBy('sort_order')->orderBy('id');
    }

    public function recovery(): HasMany
    {
        return $this->hasMany(WarehouseRecoveryEstimate::class, 'version_id');
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function technicalChecker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technical_checked_by');
    }

    public function pricesChecker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prices_checked_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    public function auditLabel(): string
    {
        return "Smeta versiyasi {$this->version_no}";
    }
}

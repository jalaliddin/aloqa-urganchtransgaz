<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstimateProtocolStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Commission protocol (bayonnoma) on an estimate version: whether dismantling pays off and which variant is chosen.
 * Based on a frozen copy of the feasibility analysis; final once signed (approved estimate + signed scan attached).
 */
class EstimateProtocol extends Model
{
    use Auditable;

    protected $fillable = [
        'number', 'estimate_id', 'version_id', 'organization_id', 'status', 'meeting_date', 'place', 'members', 'agenda', 'heard',
        'analysis', 'chosen_variant', 'recommended_variant', 'decision_reason', 'decisions', 'signed_at', 'signed_by',
        'cancelled_at', 'cancelled_by', 'cancel_reason', 'created_by', 'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'status' => EstimateProtocolStatus::class,
            'meeting_date' => 'date',
            'members' => 'array',
            'analysis' => 'array',
            'decisions' => 'array',
            'signed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(DismantlingEstimate::class, 'estimate_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(DismantlingEstimateVersion::class, 'version_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function directives(): HasMany
    {
        return $this->hasMany(EstimateDirective::class, 'protocol_id')->orderBy('id');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    public function isDraft(): bool
    {
        return $this->status === EstimateProtocolStatus::Draft;
    }

    public function auditLabel(): string
    {
        return "Bayonnoma {$this->number}";
    }
}

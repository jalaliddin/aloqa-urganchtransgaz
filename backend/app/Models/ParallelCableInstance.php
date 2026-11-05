<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DismantlingStatus;
use App\Enums\TechnicalCondition;
use App\Enums\UsageStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * One of the cables laid in parallel along a segment's route. Its length is the segment's route length;
 * dismantling is tracked per cable, so removing one leaves the others in place. Type, condition and usage
 * are NULL while they follow the line / segment.
 */
class ParallelCableInstance extends Model
{
    use Auditable;

    protected $fillable = [
        'cable_segment_id', 'sequence', 'label', 'cable_type_id', 'core_count',
        'technical_condition', 'usage_status', 'dismantling_status', 'notes',
    ];

    protected $attributes = [
        'dismantling_status' => 'not_planned',
    ];

    protected function casts(): array
    {
        return [
            'technical_condition' => TechnicalCondition::class,
            'usage_status' => UsageStatus::class,
            'dismantling_status' => DismantlingStatus::class,
        ];
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(CableSegment::class, 'cable_segment_id');
    }

    /** Own type when it differs from the line; null means the line's type. */
    public function cableType(): BelongsTo
    {
        return $this->belongsTo(CableType::class)->withTrashed();
    }

    public function compositions(): MorphMany
    {
        return $this->morphMany(CableMetalComposition::class, 'scope')->latest('id');
    }

    public function dismantlingOrders(): BelongsToMany
    {
        return $this->belongsToMany(DismantlingOrder::class, 'dismantling_order_cables')->withTimestamps();
    }

    /** Historical dismantling and other reductions of this cable (before the platform). */
    public function historicalDismantlings(): HasMany
    {
        return $this->hasMany(HistoricalDismantling::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(DismantlingEvent::class);
    }

    public function effectiveTechnicalCondition(): TechnicalCondition
    {
        return $this->technical_condition ?? $this->segment->technical_condition;
    }

    public function effectiveUsageStatus(): UsageStatus
    {
        return $this->usage_status ?? $this->segment->usage_status;
    }

    public function displayName(): string
    {
        return $this->label ?: "{$this->sequence}-kabel";
    }

    /** Organisation of the owning segment (for scoping and alerts). */
    public function getOrganizationIdAttribute(): ?int
    {
        return $this->segment?->organization_id;
    }

    public function auditLabel(): string
    {
        return ($this->segment?->code ?? '?').' / '.$this->displayName();
    }
}

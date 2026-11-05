<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CompositionSourceType;
use App\Enums\CompositionStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One version of the per-metre composition of a cable type, line, segment or parallel cable (its lines are
 * in cable_material_compositions). A material without a line inherits from the less specific level; a line
 * with NULL means "unknown here"; 0 means "checked, none". Only one approved version per scope is current.
 */
class CableMetalComposition extends Model
{
    use Auditable;

    protected $fillable = [
        'scope_type', 'scope_id', 'source_type', 'source_reference',
        'document_id', 'note', 'effective_from', 'status', 'entered_by', 'entered_at', 'decided_by', 'decided_at', 'decision_comment',
        'superseded_at', 'superseded_by_id', 'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'source_type' => CompositionSourceType::class,
            'status' => CompositionStatus::class,
            'entered_at' => 'datetime',
            'decided_at' => 'datetime',
            'superseded_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function scope(): MorphTo
    {
        return $this->morphTo();
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** The material lines of this version. */
    public function items(): HasMany
    {
        return $this->hasMany(CableMaterialComposition::class, 'composition_id');
    }

    /** Line for a material, if this version says anything about it. */
    public function itemFor(int $materialTypeId): ?CableMaterialComposition
    {
        return $this->items->firstWhere('material_type_id', $materialTypeId);
    }

    /** Organisation of the scoped record; cable types are shared reference data (null). */
    public function organizationId(): ?int
    {
        $scope = $this->scope;

        return match (true) {
            $scope instanceof CableType => null,
            $scope instanceof ParallelCableInstance => $scope->segment?->organization_id,
            default => $scope?->organization_id,
        };
    }
}

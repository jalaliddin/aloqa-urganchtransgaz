<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstimateDirectiveStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Order (buyruq) generated from a signed commission protocol. The number and date are those of the registered,
 * signed order; until then it is a draft for printing and signing.
 */
class EstimateDirective extends Model
{
    use Auditable;

    protected $fillable = [
        'protocol_id', 'estimate_id', 'organization_id', 'status', 'number', 'order_date', 'place', 'title', 'preamble', 'items',
        'basis', 'signer_position', 'signer_name', 'issued_at', 'issued_by', 'cancelled_at', 'cancelled_by', 'cancel_reason',
        'created_by', 'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'status' => EstimateDirectiveStatus::class,
            'order_date' => 'date',
            'items' => 'array',
            'issued_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function protocol(): BelongsTo
    {
        return $this->belongsTo(EstimateProtocol::class, 'protocol_id');
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(DismantlingEstimate::class, 'estimate_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function isDraft(): bool
    {
        return $this->status === EstimateDirectiveStatus::Draft;
    }

    public function auditLabel(): string
    {
        return 'Buyruq '.($this->number ?? "loyihasi #{$this->id}");
    }
}

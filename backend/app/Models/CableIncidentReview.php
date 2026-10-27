<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\IncidentReviewDecision;
use App\Enums\IncidentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One verification decision on an incident: who decided, when, what changed and why. */
class CableIncidentReview extends Model
{
    protected $fillable = ['cable_incident_id', 'decision', 'status_before', 'status_after', 'comment', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return [
            'decision' => IncidentReviewDecision::class,
            'status_before' => IncidentStatus::class,
            'status_after' => IncidentStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(CableIncident::class, 'cable_incident_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

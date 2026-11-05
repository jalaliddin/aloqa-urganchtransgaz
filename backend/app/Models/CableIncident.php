<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DocumentType;
use App\Enums\GeometrySource;
use App\Enums\IncidentStatus;
use App\Enums\IncidentVerificationStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A stolen or missing part of a cable segment, recorded next to (never instead of) the segment.
 * Its length and metal are reported on their own and are never added to dismantled or
 * warehouse figures. Records are not deleted: a mistaken one is dismissed through verification.
 */
class CableIncident extends Model
{
    use Auditable, BelongsToOrganization;

    protected $fillable = [
        'number', 'organization_id', 'cable_line_id', 'cable_segment_id', 'parallel_cable_instance_id', 'cable_type_id', 'status', 'verification_status',
        'detected_on', 'start_point', 'end_point', 'length_m',
        'geometry', 'geometry_length_m', 'bbox_min_lat', 'bbox_min_lng', 'bbox_max_lat', 'bbox_max_lng',
        'geometry_source', 'geometry_source_note', 'description', 'responsible_user_id', 'verified_by', 'verified_at',
        'is_demo', 'created_by', 'updated_by',
    ];

    /** Geometry can be large; the audit log keeps its derived length and source instead. */
    protected array $auditExclude = ['geometry', 'bbox_min_lat', 'bbox_min_lng', 'bbox_max_lat', 'bbox_max_lng'];

    protected function casts(): array
    {
        return [
            'status' => IncidentStatus::class,
            'verification_status' => IncidentVerificationStatus::class,
            'detected_on' => 'date',
            'length_m' => 'decimal:2',
            'geometry' => 'array',
            'geometry_length_m' => 'decimal:2',
            'geometry_source' => GeometrySource::class,
            'verified_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function cableLine(): BelongsTo
    {
        return $this->belongsTo(CableLine::class);
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(CableSegment::class, 'cable_segment_id');
    }

    /** The one parallel cable the part belongs to (null: not specified / single-cable segment). */
    public function cable(): BelongsTo
    {
        return $this->belongsTo(ParallelCableInstance::class, 'parallel_cable_instance_id');
    }

    public function cableType(): BelongsTo
    {
        return $this->belongsTo(CableType::class)->withTrashed();
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CableIncidentReview::class)->latest('decided_at')->latest('id');
    }

    /** Active documents that can support a theft (see DocumentType::incidentBasis()). */
    public function basisDocuments(): MorphMany
    {
        return $this->documents()->whereNull('voided_at')
            ->whereIn('type', array_map(fn (DocumentType $t) => $t->value, DocumentType::incidentBasis()));
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', '!=', IncidentStatus::Dismissed->value);
    }

    /** Details may change only while the case is open (not confirmed or dismissed). */
    public function isEditable(): bool
    {
        return in_array($this->status, IncidentStatus::registrable(), true);
    }

    public function hasGeometry(): bool
    {
        return ! empty($this->geometry);
    }
}

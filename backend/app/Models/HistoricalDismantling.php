<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DatePrecision;
use App\Enums\GeometrySource;
use App\Enums\HistoricalDismantlingKind;
use App\Enums\HistoricalDismantlingStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Dismantling done before the platform (or another justified reduction) of one parallel cable.
 * Reduces the cable's remaining length only when approved and its length is known.
 */
class HistoricalDismantling extends Model
{
    use Auditable, BelongsToOrganization;

    protected $fillable = [
        'number', 'organization_id', 'cable_line_id', 'cable_segment_id', 'parallel_cable_instance_id', 'kind', 'status',
        'dismantled_on', 'date_precision', 'from_m', 'to_m', 'route_length_m', 'physical_length_m', 'start_point', 'end_point',
        'geometry', 'geometry_length_m', 'bbox_min_lat', 'bbox_min_lng', 'bbox_max_lat', 'bbox_max_lng', 'geometry_source',
        'geometry_source_note', 'cable_type_id', 'executor', 'information_source', 'act_number', 'act_date', 'order_number',
        'order_date', 'warehouse_document', 'notes', 'review_flags', 'review_resolution', 'import_batch_id', 'import_row',
        'created_by', 'updated_by', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'reject_reason', 'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'kind' => HistoricalDismantlingKind::class,
            'status' => HistoricalDismantlingStatus::class,
            'date_precision' => DatePrecision::class,
            'dismantled_on' => 'date',
            'act_date' => 'date',
            'order_date' => 'date',
            'from_m' => 'decimal:2',
            'to_m' => 'decimal:2',
            'route_length_m' => 'decimal:2',
            'physical_length_m' => 'decimal:2',
            'geometry' => 'array',
            'geometry_length_m' => 'decimal:2',
            'geometry_source' => GeometrySource::class,
            'review_flags' => 'array',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(CableLine::class, 'cable_line_id');
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(CableSegment::class, 'cable_segment_id');
    }

    public function cable(): BelongsTo
    {
        return $this->belongsTo(ParallelCableInstance::class, 'parallel_cable_instance_id');
    }

    public function cableType(): BelongsTo
    {
        return $this->belongsTo(CableType::class)->withTrashed();
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(HistoricalImportBatch::class, 'import_batch_id');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', HistoricalDismantlingStatus::Approved->value);
    }

    public function hasGeometry(): bool
    {
        return ! empty($this->geometry);
    }

    public function isApproved(): bool
    {
        return $this->status === HistoricalDismantlingStatus::Approved;
    }

    public function auditLabel(): string
    {
        return "Tarixiy demontaj {$this->number}";
    }
}

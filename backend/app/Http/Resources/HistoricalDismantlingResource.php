<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\HistoricalDismantling;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin HistoricalDismantling */
class HistoricalDismantlingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $d = fn ($v) => $v === null ? null : (string) $v;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'organization_id' => $this->organization_id,
            'organization' => $this->whenLoaded('organization', fn () => $this->organization?->short_name ?? $this->organization?->name),
            'cable_line_id' => $this->cable_line_id,
            'line' => $this->whenLoaded('line', fn () => ['id' => $this->line->id, 'registry_number' => $this->line->registry_number, 'name' => $this->line->name]),
            'cable_segment_id' => $this->cable_segment_id,
            'segment' => $this->whenLoaded('segment', fn () => ['id' => $this->segment->id, 'code' => $this->segment->code, 'parallel_cable_count' => $this->segment->parallel_cable_count, 'has_geometry' => $this->segment->hasGeometry()]),
            'parallel_cable_instance_id' => $this->parallel_cable_instance_id,
            'cable_name' => $this->whenLoaded('cable', fn () => $this->cable?->displayName()),
            'kind' => $this->kind->value,
            'status' => $this->status->value,
            'dismantled_on' => $this->dismantled_on?->toDateString(),
            'date_precision' => $this->date_precision->value,
            'from_m' => $d($this->from_m),
            'to_m' => $d($this->to_m),
            'route_length_m' => $d($this->route_length_m),
            'physical_length_m' => $d($this->physical_length_m),
            'start_point' => $this->start_point,
            'end_point' => $this->end_point,
            'has_geometry' => $this->hasGeometry(),
            'geometry' => $this->when($request->routeIs('historical.show'), fn () => $this->geometry),
            'geometry_length_m' => $d($this->geometry_length_m),
            'cable_type_id' => $this->cable_type_id,
            'cable_type' => $this->whenLoaded('cableType', fn () => $this->cableType?->name),
            'executor' => $this->executor,
            'information_source' => $this->information_source,
            'act_number' => $this->act_number,
            'act_date' => $this->act_date?->toDateString(),
            'order_number' => $this->order_number,
            'order_date' => $this->order_date?->toDateString(),
            'warehouse_document' => $this->warehouse_document,
            'notes' => $this->notes,
            'review_flags' => $this->review_flags ?? [],
            'review_resolution' => $this->review_resolution,
            'import_batch_id' => $this->import_batch_id,
            'import_row' => $this->import_row,
            'documents_count' => $this->whenCounted('documents'),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'created_by_id' => $this->created_by,
            'approved_by' => $this->whenLoaded('approver', fn () => $this->approver?->name),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'rejected_by' => $this->whenLoaded('rejecter', fn () => $this->rejecter?->name),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'reject_reason' => $this->reject_reason,
            'is_demo' => $this->is_demo,
            'created_at' => $this->created_at?->toIso8601String(),
            'can' => $this->when($user !== null, fn () => [
                'update' => $user->can('update', $this->resource) && ! in_array($this->status->value, ['approved', 'rejected'], true),
                'approve' => $user->can('approve', $this->resource) && $this->status->value === 'pending_approval' && $this->created_by !== $user->id,
                'reject' => $user->can('approve', $this->resource) && in_array($this->status->value, ['documents_incomplete', 'pending_approval'], true),
                'revise' => $user->can('approve', $this->resource) && $this->status->value === 'approved',
                'attach_documents' => $user->can('attachDocuments', $this->resource),
            ]),
        ];
    }
}

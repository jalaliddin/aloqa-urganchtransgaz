<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CableIncident;
use App\Services\CableLengthService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CableIncident */
class CableIncidentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status->value,
            'verification_status' => $this->verification_status->value,
            'detected_on' => $this->detected_on?->toDateString(),
            'start_point' => $this->start_point,
            'end_point' => $this->end_point,
            'length_m' => $this->length_m,
            'description' => $this->description,
            'organization_id' => $this->organization_id,
            'organization' => $this->whenLoaded('organization', fn () => [
                'id' => $this->organization->id, 'name' => $this->organization->name, 'short_name' => $this->organization->short_name,
            ]),
            'cable_line_id' => $this->cable_line_id,
            'line' => $this->whenLoaded('cableLine', fn () => [
                'id' => $this->cableLine->id, 'registry_number' => $this->cableLine->registry_number, 'name' => $this->cableLine->name,
            ]),
            'cable_segment_id' => $this->cable_segment_id,
            // One of the parallel cables of the segment, or null when it is not known which one
            'parallel_cable_instance_id' => $this->parallel_cable_instance_id,
            'cable_name' => $this->whenLoaded('cable', fn () => $this->cable?->displayName()),
            'segment' => $this->whenLoaded('segment', fn () => [
                'id' => $this->segment->id,
                'code' => $this->segment->code,
                'name' => $this->segment->name,
                'book_length_m' => $this->segment->bookLength(),
                'has_geometry' => $this->segment->hasGeometry(),
                'parallel_cable_count' => $this->segment->parallel_cable_count,
                'physical_length_m' => app(CableLengthService::class)->physical($this->segment),
                'cables' => $this->segment->relationLoaded('cables')
                    ? $this->segment->cables->map(fn ($c) => ['id' => $c->id, 'name' => $c->displayName()])->values()
                    : [],
            ]),
            // Type recorded with the incident (the line's type may change later)
            'cable_type' => $this->whenLoaded('cableType', fn () => $this->cableType ? [
                'id' => $this->cableType->id, 'name' => $this->cableType->name, 'brand' => $this->cableType->brand,
            ] : null),
            'has_geometry' => $this->hasGeometry(),
            'geometry' => $this->when($request->routeIs('incidents.show', 'incidents.store', 'incidents.update', 'incidents.review'), fn () => $this->geometry),
            'geometry_length_m' => $this->geometry_length_m,
            'geometry_source' => $this->geometry_source?->value,
            'geometry_source_note' => $this->geometry_source_note,
            'responsible_user_id' => $this->responsible_user_id,
            'responsible' => $this->whenLoaded('responsible', fn () => $this->responsible?->name),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'verified_by' => $this->whenLoaded('verifier', fn () => $this->verifier?->name),
            'verified_at' => $this->verified_at?->toIso8601String(),
            'documents_count' => $this->whenCounted('documents'),
            'basis_documents_count' => $this->whenCounted('basisDocuments'),
            'reviews' => $this->whenLoaded('reviews', fn () => $this->reviews->map(fn ($r) => [
                'id' => $r->id,
                'decision' => $r->decision->value,
                'status_before' => $r->status_before->value,
                'status_after' => $r->status_after->value,
                'comment' => $r->comment,
                'decided_by' => $r->decider?->name,
                'decided_at' => $r->decided_at->toIso8601String(),
            ])),
            // Theoretical metal of this part only; never part of dismantled or warehouse masses
            'metal' => $this->when(isset($this->resource->metal), fn () => $this->resource->metal),
            'is_demo' => $this->is_demo,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'can' => [
                'update' => $user?->can('update', $this->resource) ?? false,
                'verify' => $user?->can('verify', $this->resource) ?? false,
                'attach_documents' => $user?->can('attachDocuments', $this->resource) ?? false,
            ],
        ];
    }
}

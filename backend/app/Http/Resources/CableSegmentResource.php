<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CableSegment;
use App\Services\CableLengthService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CableSegment */
class CableSegmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cable_line_id' => $this->cable_line_id,
            'organization_id' => $this->organization_id,
            'sequence' => $this->sequence,
            'code' => $this->code,
            'name' => $this->name,
            'start_point' => $this->start_point,
            'end_point' => $this->end_point,
            'location_description' => $this->location_description,
            'laying_type' => $this->laying_type->value,
            'depth_m' => $this->depth_m,
            'design_length_m' => $this->design_length_m,
            'measured_length_m' => $this->measured_length_m,
            // Route metres (what the map draws once) and cable metres (route × parallel cables)
            'route_length_m' => app(CableLengthService::class)->route($this->resource),
            'parallel_cable_count' => $this->parallel_cable_count,
            'physical_length_m' => app(CableLengthService::class)->physical($this->resource),
            'cables' => $this->whenLoaded('cables', fn () => $this->cables->map(fn ($c) => [
                'id' => $c->id,
                'sequence' => $c->sequence,
                'name' => $c->displayName(),
                'label' => $c->label,
                'cable_type_id' => $c->cable_type_id,
                'cable_type' => $c->cableType ? ['id' => $c->cableType->id, 'name' => $c->cableType->name] : null,
                'core_count' => $c->core_count,
                // Own values when set; otherwise the segment's (inspections record them per segment)
                'technical_condition' => $c->technical_condition?->value,
                'usage_status' => $c->usage_status?->value,
                'effective_technical_condition' => $c->effectiveTechnicalCondition()->value,
                'effective_usage_status' => $c->effectiveUsageStatus()->value,
                'dismantling_status' => $c->dismantling_status->value,
                'notes' => $c->notes,
            ])),
            'geometry_length_m' => $this->geometry_length_m,
            'geometry' => $this->geometry,
            'geometry_source' => $this->geometry_source?->value,
            'geometry_source_note' => $this->geometry_source_note,
            'geometry_updated_at' => $this->geometry_updated_at?->toIso8601String(),
            'technical_condition' => $this->technical_condition->value,
            'usage_status' => $this->usage_status->value,
            'risk_level' => $this->risk_level->value,
            'complexity_flags' => $this->complexity_flags ?? [],
            'is_complex' => $this->isComplex(),
            'inspection_status' => $this->inspection_status->value,
            'dismantling_status' => $this->dismantling_status->value,
            'notes' => $this->notes,
            'line' => $this->whenLoaded('cableLine', fn () => [
                'id' => $this->cableLine->id,
                'registry_number' => $this->cableLine->registry_number,
                'name' => $this->cableLine->name,
            ]),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

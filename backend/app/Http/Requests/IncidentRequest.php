<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\GeometrySource;
use App\Enums\IncidentStatus;
use App\Models\CableIncident;
use App\Models\CableLine;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class IncidentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $incident = $this->route('incident');

        return $incident === null
            ? $this->user()->can('create', CableIncident::class)
            : $this->user()->can('update', $incident);
    }

    public function rules(): array
    {
        /** @var CableIncident|null $incident */
        $incident = $this->route('incident');
        $creating = $incident === null;
        $required = $creating ? 'required' : 'sometimes';
        $lineId = $creating ? $this->integer('cable_line_id') : $incident->cable_line_id;

        return [
            // The main line is fixed once recorded; the part may be moved to another segment of it
            'cable_line_id' => $creating ? ['required', 'integer'] : ['prohibited'],
            'cable_segment_id' => [$required, 'integer', Rule::exists('cable_segments', 'id')->whereNull('deleted_at')->where('cable_line_id', $lineId)],
            // One of the segment's parallel cables, when the part concerns a single cable
            'parallel_cable_instance_id' => ['nullable', 'integer'],
            // Any value is accepted here so that an attempt to set a verification status is recorded by the service
            'status' => [$required, Rule::enum(IncidentStatus::class)],
            'detected_on' => [$required, 'date', 'before_or_equal:today'],
            'start_point' => ['nullable', 'string', 'max:255'],
            'end_point' => ['nullable', 'string', 'max:255'],
            'length_m' => [$required, 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'description' => ['nullable', 'string', 'max:5000'],
            'responsible_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'geometry' => ['nullable', 'array'],
            // Coordinates come only from a survey, a drawing on the map or an import — never invented
            'geometry_source' => ['required_with:geometry', 'nullable', Rule::in([GeometrySource::Manual->value, GeometrySource::Gps->value, GeometrySource::Import->value])],
            'geometry_source_note' => ['nullable', 'string', 'max:255'],
            'is_demo' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'cable_segment_id.exists' => 'Uchastka tanlangan liniyaga tegishli emas.',
            'geometry_source.required_with' => "Koordinatalar manbasini ko'rsating (GPS o'lchov, xaritada chizilgan yoki import).",
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $user = $this->user();
                /** @var CableIncident|null $incident */
                $incident = $this->route('incident');

                // Same message for "missing" and "not allowed" so lines of other organisations cannot be probed
                $line = $incident?->cableLine ?? CableLine::query()->visibleTo($user)->find($this->integer('cable_line_id'));
                if ($line === null) {
                    $validator->errors()->add('cable_line_id', "Kabel liniyasi topilmadi yoki unga ruxsatingiz yo'q.");

                    return;
                }

                $responsibleId = $this->input('responsible_user_id');
                if ($responsibleId !== null && ! User::query()->find($responsibleId)?->canAccessOrganization($line->organization_id)) {
                    $validator->errors()->add('responsible_user_id', "Mas'ul foydalanuvchi ushbu MGQB ma'lumotlariga kira olmaydi.");
                }
            },
        ];
    }
}

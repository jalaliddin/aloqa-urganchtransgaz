<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\CompositionSourceType;
use App\Models\CableMetalComposition;
use App\Services\MetalCompositionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A composition version: one line per material (quantity per metre in the material's unit). A material left
 * out inherits from the less specific level; a line with NULL means "unknown here" and is never turned into 0;
 * 0 is an explicit, verified "none".
 */
class MetalCompositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $scope = app(MetalCompositionService::class)->resolveScope((string) $this->input('scope_type'), (int) $this->input('scope_id'));

        return $this->user()->can('submitFor', [CableMetalComposition::class, $scope]);
    }

    public function rules(): array
    {
        return [
            'scope_type' => ['required', Rule::in(array_keys(MetalCompositionService::SCOPES))],
            'scope_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            // Only active types counted in cable composition
            'items.*.material_type_id' => ['required', 'integer', 'distinct', Rule::exists('material_types', 'id')->where('is_composition', true)->where('is_active', true)],
            'items.*.quantity_per_m' => ['present', 'nullable', 'numeric', 'min:0', 'max:1000', 'decimal:0,6'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
            'source_type' => ['required', Rule::enum(CompositionSourceType::class)],
            'source_reference' => ['required', 'string', 'min:3', 'max:255'],
            'document_id' => [
                Rule::requiredIf($this->input('source_type') === CompositionSourceType::SupportingDocument->value),
                'nullable', 'integer',
            ],
            'note' => ['nullable', 'string', 'max:2000'],
            'effective_from' => ['nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.*.quantity_per_m.decimal' => "Qiymat ko'pi bilan 6 kasr xonali bo'lishi kerak.",
            'items.*.material_type_id.exists' => 'Material turi faol emas yoki kabel tarkibida hisoblanmaydi.',
            'items.required' => "Kamida bitta material bo'yicha qiymat kiriting (tekshirilgan nol uchun 0, noma'lum uchun bo'sh).",
            'document_id.required' => 'Manba "tasdiqlovchi hujjat" bo\'lsa, hujjatni tanlang.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                // A type-level version is the base of inheritance: a version with only unknowns says nothing useful there
                if ($this->input('scope_type') === 'cable_type'
                    && collect($this->input('items', []))->every(fn ($item) => ($item['quantity_per_m'] ?? null) === null)) {
                    $validator->errors()->add('items', "Kamida bitta material qiymatini kiriting (tekshirilgan nol uchun 0). Bo'sh qoldirilgan qiymat \"noma'lum\" degani.");
                }
            },
        ];
    }

    public function attributes(): array
    {
        return [
            'items.*.quantity_per_m' => '1 metrga miqdor',
            'items.*.material_type_id' => 'Material turi',
            'source_type' => 'Manba turi',
            'source_reference' => 'Manba',
        ];
    }
}

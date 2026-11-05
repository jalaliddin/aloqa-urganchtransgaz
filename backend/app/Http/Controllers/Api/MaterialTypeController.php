<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CableMaterialComposition;
use App\Models\DismantlingActMaterial;
use App\Models\MaterialItem;
use App\Models\MaterialType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Material dictionary: an administrator adds a material (e.g. steel armour, zinc) without code changes.
 * Types are never deleted — a type with history is deactivated. Code and unit are fixed once the type
 * is used, because stored quantities are expressed in that unit.
 */
class MaterialTypeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        return response()->json(['data' => MaterialType::query()->ordered()->get()->map(fn (MaterialType $m) => $this->present($m))]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,31}$/', Rule::unique('material_types', 'code')],
            ...$this->rules(),
        ]);

        $type = MaterialType::query()->create([...$data, 'is_system' => false]);

        return response()->json(['data' => $this->present($type)], 201);
    }

    public function update(Request $request, MaterialType $materialType): JsonResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);
        $data = $request->validate($this->rules());

        $used = $this->isUsed($materialType);
        if (($used || $materialType->is_system) && $data['unit'] !== $materialType->unit) {
            throw ValidationException::withMessages(['unit' => "Bu material bo'yicha ma'lumotlar kiritilgan: o'lchov birligini o'zgartirib bo'lmaydi. Yangi material turini qo'shing."]);
        }
        if ($materialType->is_system && $data['category'] !== $materialType->category) {
            throw ValidationException::withMessages(['category' => "Tizim material turining toifasi o'zgarmaydi."]);
        }

        $materialType->update($data);

        return response()->json(['data' => $this->present($materialType)]);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', Rule::in(MaterialType::CATEGORIES)],
            'unit' => ['required', Rule::in(MaterialType::UNITS)],
            'is_composition' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function isUsed(MaterialType $type): bool
    {
        return CableMaterialComposition::query()->where('material_type_id', $type->id)->exists()
            || DismantlingActMaterial::query()->where('material_type_id', $type->id)->exists()
            || MaterialItem::query()->where('material_type_id', $type->id)->exists();
    }

    /** @return array<string, mixed> */
    private function present(MaterialType $m): array
    {
        return [
            'id' => $m->id,
            'code' => $m->code,
            'name' => $m->name,
            'category' => $m->category,
            'unit' => $m->unit,
            'is_composition' => $m->is_composition,
            'is_active' => $m->is_active,
            'sort_order' => $m->sort_order,
            'is_system' => $m->is_system,
            'notes' => $m->notes,
            'in_use' => $this->isUsed($m),
        ];
    }
}

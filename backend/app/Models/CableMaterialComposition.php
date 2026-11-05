<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a composition version: quantity of a material per metre of cable. A NULL quantity means
 * "unknown at this level" (not inherited, never 0); a missing line means the level says nothing about it.
 */
class CableMaterialComposition extends Model
{
    protected $fillable = ['composition_id', 'material_type_id', 'quantity_per_m', 'unit', 'note'];

    protected function casts(): array
    {
        return ['quantity_per_m' => 'decimal:6'];
    }

    public function composition(): BelongsTo
    {
        return $this->belongsTo(CableMetalComposition::class, 'composition_id');
    }

    public function materialType(): BelongsTo
    {
        return $this->belongsTo(MaterialType::class);
    }
}

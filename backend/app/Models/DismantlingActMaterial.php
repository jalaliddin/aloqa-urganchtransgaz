<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quantity of a material actually recovered according to the dismantling act. */
class DismantlingActMaterial extends Model
{
    protected $fillable = ['dismantling_order_id', 'material_type_id', 'quantity', 'unit'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(DismantlingOrder::class, 'dismantling_order_id');
    }

    public function materialType(): BelongsTo
    {
        return $this->belongsTo(MaterialType::class);
    }
}

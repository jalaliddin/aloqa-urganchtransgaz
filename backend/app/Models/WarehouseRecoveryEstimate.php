<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Expected material of an estimate version; a money value only when a unit price was entered. */
class WarehouseRecoveryEstimate extends Model
{
    protected $fillable = [
        'version_id', 'material_type_id', 'unit', 'theoretical_quantity', 'theoretical_known_part', 'expected_recovery_percent',
        'expected_warehouse_quantity', 'unit_price', 'price_currency', 'price_source', 'price_date', 'value', 'note',
    ];

    protected function casts(): array
    {
        return [
            'theoretical_quantity' => 'decimal:3',
            'theoretical_known_part' => 'decimal:3',
            'expected_recovery_percent' => 'decimal:2',
            'expected_warehouse_quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'value' => 'decimal:2',
            'price_date' => 'date',
        ];
    }

    public function materialType(): BelongsTo
    {
        return $this->belongsTo(MaterialType::class);
    }
}

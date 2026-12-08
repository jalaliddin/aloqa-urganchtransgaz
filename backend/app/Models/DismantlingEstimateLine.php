<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstimateQuantityMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One cost line of an estimate version; amount = quantity × unit price, NULL while either is unknown. */
class DismantlingEstimateLine extends Model
{
    protected $fillable = [
        'version_id', 'category_id', 'description', 'unit_id', 'quantity_method', 'norm_value', 'norm_source', 'quantity',
        'quantity_scope_m', 'unit_price', 'price_source', 'price_date', 'amount', 'basis', 'responsible_organization_id', 'note', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'quantity_method' => EstimateQuantityMethod::class,
            'norm_value' => 'decimal:6',
            'quantity' => 'decimal:3',
            'quantity_scope_m' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
            'price_date' => 'date',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(DismantlingEstimateVersion::class, 'version_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(DismantlingExpenseCategory::class, 'category_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(MeasurementUnit::class, 'unit_id');
    }

    public function responsibleOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'responsible_organization_id');
    }
}

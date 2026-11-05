<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Once;

/**
 * Dictionary of materials: metals in cable composition (aluminium, lead, copper and any added later),
 * cable and scrap handed to the warehouse. Deactivated types keep their history but are not offered.
 */
class MaterialType extends Model
{
    use Auditable;

    public const CATEGORIES = ['metal', 'cable', 'scrap', 'other'];

    /** Same values as MaterialUnit, so warehouse items can be matched to the dictionary unit. */
    public const UNITS = ['kg', 'm', 'pcs'];

    protected $fillable = ['code', 'name', 'category', 'unit', 'is_composition', 'is_active', 'sort_order', 'is_system', 'notes'];

    protected static function booted(): void
    {
        // forComposition() is memoised; a changed dictionary must be visible at once
        static::saved(fn () => Once::flush());
    }

    protected function casts(): array
    {
        return [
            'is_composition' => 'boolean',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Types counted in the per-metre composition of cables. */
    public function scopeComposition(Builder $query): Builder
    {
        return $query->where('is_composition', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    /** Unit of the per-metre composition value, e.g. kg/m. */
    public function perMetreUnit(): string
    {
        return $this->unit.'/m';
    }

    /** Composition types in calculations and reports (active ones), cached for the request. */
    public static function forComposition(): Collection
    {
        return once(fn () => static::query()->composition()->active()->ordered()->get());
    }
}

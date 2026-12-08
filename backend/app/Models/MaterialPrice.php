<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Price of a material (per kg of metal, per metre of whole cable) from a stated source and date.
 * Never edited: a new price is a new row, so earlier estimates keep their basis.
 * organization_id NULL = company-wide price; otherwise the price of that organization (an MGQB's own buyers and contracts).
 */
class MaterialPrice extends Model
{
    use Auditable;

    protected $fillable = ['material_type_id', 'organization_id', 'price', 'currency', 'valid_from', 'source', 'note', 'created_by', 'is_demo'];

    protected function casts(): array
    {
        return ['organization_id' => 'integer', 'price' => 'decimal:2', 'valid_from' => 'date', 'is_demo' => 'boolean'];
    }

    public function materialType(): BelongsTo
    {
        return $this->belongsTo(MaterialType::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Company-wide prices and those of the organizations the user sees; never another MGQB's prices. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $ids = $user->visibleOrganizationIds();

        return $ids === null ? $query : $query->where(fn (Builder $q) => $q->whereNull('organization_id')->orWhereIn('organization_id', $ids));
    }

    /**
     * Price valid today per material id for an organization: its own price first, then that of its parent
     * organizations, then the company-wide one. Within one level the latest valid_from not in the future wins
     * (the newest entry on a tie). Without an organization (consolidated estimate) only company-wide prices apply.
     *
     * @return Collection<int, MaterialPrice>
     */
    public static function current(string $currency, ?int $organizationId = null): Collection
    {
        $chain = self::organizationChain($organizationId);
        $rows = static::query()
            ->with('organization:id,short_name,name')
            ->where('currency', $currency)
            ->whereDate('valid_from', '<=', now()->toDateString())
            ->where(fn (Builder $q) => $q->whereNull('organization_id')->orWhereIn('organization_id', $chain))
            ->orderByDesc('valid_from')->orderByDesc('id')
            ->get();

        return $rows->groupBy('material_type_id')->map(function (Collection $prices) use ($chain) {
            foreach ([...$chain, null] as $level) {
                $price = $prices->first(fn (MaterialPrice $p) => $p->organization_id === $level);
                if ($price !== null) {
                    return $price;
                }
            }

            return null;
        })->filter();
    }

    /** @return list<int> the organization and its parents, nearest first */
    private static function organizationChain(?int $organizationId): array
    {
        $chain = [];
        while ($organizationId !== null && ! in_array($organizationId, $chain, true) && count($chain) < 10) {
            $chain[] = $organizationId;
            $parent = Organization::query()->whereKey($organizationId)->value('parent_id');
            $organizationId = $parent === null ? null : (int) $parent;
        }

        return $chain;
    }

    /** Where the price comes from, as written next to it in an estimate. */
    public function levelLabel(): string
    {
        return $this->organization === null ? 'kompaniya bo\'yicha' : ($this->organization->short_name ?: $this->organization->name);
    }

    public function auditLabel(): string
    {
        return "Material narxi #{$this->id}";
    }
}

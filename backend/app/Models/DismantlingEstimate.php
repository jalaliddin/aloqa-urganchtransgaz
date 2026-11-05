<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One estimate variant (a scope idea: one segment, a whole line, chosen cables, stage by stage …).
 * organization_id NULL = consolidated estimate of the central office.
 */
class DismantlingEstimate extends Model
{
    use Auditable;

    protected $fillable = ['number', 'title', 'variant_label', 'organization_id', 'current_version_id', 'description', 'variance_notes', 'created_by', 'is_demo'];

    protected function casts(): array
    {
        return ['variance_notes' => 'array', 'is_demo' => 'boolean'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(DismantlingEstimateVersion::class, 'estimate_id')->orderBy('version_no');
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(DismantlingEstimateVersion::class, 'current_version_id');
    }

    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(DismantlingOrder::class, 'dismantling_estimate_orders', 'estimate_id', 'dismantling_order_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** MGQB estimates within the user's organisations; consolidated ones only for users who see all MGQBs. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $ids = $user->visibleOrganizationIds();

        return $ids === null ? $query : $query->whereIn('organization_id', $ids);
    }

    public function isVisibleTo(User $user): bool
    {
        $ids = $user->visibleOrganizationIds();

        return $ids === null || ($this->organization_id !== null && in_array($this->organization_id, $ids, true));
    }

    public function auditLabel(): string
    {
        return "Smeta {$this->number}";
    }
}

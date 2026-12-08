<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\OrganizationType;
use App\Http\Controllers\Controller;
use App\Models\MaterialPrice;
use App\Models\MaterialType;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Material price list (per kg of scrap metal, per metre of whole cable). Prices are never edited: a new price is a new
 * row with its date and source, so an estimate calculated earlier keeps the price it was based on.
 *
 * Every MGQB keeps its own prices (its buyers, its contracts); they apply to its estimates before the company-wide
 * price entered centrally. An MGQB sees the company-wide prices and its own, never another MGQB's.
 */
class MaterialPriceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('estimates.view') || $user->can('material_prices.manage'), 403);
        $organizations = $this->organizations($user);
        $requested = $request->query('organization_id');
        // The prices that apply to one organization; central users may look at the company-wide list
        $selected = $requested === null || $requested === ''
            ? ($user->canViewAllOrganizations() ? null : $organizations->first()?->id)
            : (int) $requested;
        abort_if($selected !== null && ! $organizations->contains('id', $selected), 403);
        abort_if($selected === null && ! $user->canViewAllOrganizations(), 403);

        $currency = config('aloqa.expenses.currency');
        $current = MaterialPrice::current($currency, $selected);
        $company = $selected === null ? $current : MaterialPrice::current($currency);
        $history = MaterialPrice::query()->visibleTo($user)
            ->when($selected !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('organization_id')->orWhere('organization_id', $selected)))
            ->with(['materialType:id,code,name,unit', 'creator:id,name', 'organization:id,short_name,name'])
            ->latest('valid_from')->latest('id')->limit(500)->get();

        return response()->json([
            'data' => MaterialType::query()->active()->ordered()->get()->map(fn (MaterialType $m) => [
                'material_type_id' => $m->id,
                'code' => $m->code,
                'name' => $m->name,
                'unit' => $m->unit,
                'category' => $m->category,
                'current' => isset($current[$m->id]) ? $this->present($current[$m->id]) : null,
                // For comparison when the organization has its own price
                'company' => isset($company[$m->id]) ? $this->present($company[$m->id]) : null,
            ])->values(),
            'history' => $history->map(fn (MaterialPrice $p) => [...$this->present($p), 'material' => $p->materialType?->name, 'unit' => $p->materialType?->unit])->values(),
            'currency' => $currency,
            'selected_organization_id' => $selected,
            'organizations' => $organizations->map(fn (Organization $o) => ['id' => $o->id, 'name' => $o->short_name ?: $o->name])->values(),
            'can' => [
                // Central office: switch between the company-wide list and any MGQB
                'view_all' => $user->canViewAllOrganizations(),
                'manage' => $user->can('material_prices.manage'),
                // Company-wide prices are entered centrally only
                'manage_company' => $user->can('material_prices.manage') && $user->canViewAllOrganizations(),
            ],
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('material_prices.manage'), 403);
        $data = $request->validate([
            'material_type_id' => ['required', 'integer', Rule::exists('material_types', 'id')->where('is_active', true)],
            'organization_id' => ['nullable', 'integer'],
            'price' => ['required', 'numeric', 'gt:0', 'max:999999999999', 'decimal:0,2'],
            'valid_from' => ['required', 'date', 'before_or_equal:'.now()->addYear()->toDateString()],
            'source' => ['required', 'string', 'min:3', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['source.required' => 'Narx manbasini kiriting (birja kotirovkasi, xarid shartnomasi, buxgalteriya xati).']);

        $organizations = $this->organizations($user);
        $organizationId = $data['organization_id'] ?? null;
        if ($organizationId === null && ! $user->canViewAllOrganizations()) {
            // An MGQB enters prices for itself
            $organizationId = $user->organization_id;
        }
        if ($organizationId !== null && ! $organizations->contains('id', (int) $organizationId)) {
            throw ValidationException::withMessages(['organization_id' => ["Bu tashkilot uchun narx kiritishga ruxsat yo'q."]]);
        }
        if ($organizationId === null && ! $user->canViewAllOrganizations()) {
            throw ValidationException::withMessages(['organization_id' => ['Kompaniya bo\'yicha narxni faqat markaziy apparat kiritadi.']]);
        }

        $price = MaterialPrice::query()->create([...$data, 'organization_id' => $organizationId, 'currency' => config('aloqa.expenses.currency'), 'created_by' => $user->id]);
        $audit->log('material_price_added', $price, null, [
            'material_type_id' => $price->material_type_id, 'organization_id' => $price->organization_id, 'price' => (string) $price->price,
            'valid_from' => $price->valid_from->toDateString(), 'source' => $price->source,
        ]);

        return response()->json(['data' => $this->present($price->load(['creator:id,name', 'organization:id,short_name,name']))], 201);
    }

    /**
     * Organizations whose prices the user sees and (with the permission) enters: all MGQBs for the central office,
     * otherwise the user's own organization and its sub-units. The head office itself uses the company-wide prices.
     *
     * @return Collection<int, Organization>
     */
    private function organizations(User $user): Collection
    {
        $ids = $user->visibleOrganizationIds();

        return Organization::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->when($ids === null, fn ($q) => $q->where('type', '!=', OrganizationType::Head->value)->where('is_active', true))
            ->orderBy('name')
            ->get(['id', 'name', 'short_name', 'type'])
            // The user's own organization first: it is the default for an MGQB
            ->sortBy(fn (Organization $o) => $o->id === $user->organization_id ? 0 : 1)
            ->values();
    }

    /** @return array<string, mixed> */
    private function present(MaterialPrice $p): array
    {
        return [
            'id' => $p->id,
            'material_type_id' => $p->material_type_id,
            'organization_id' => $p->organization_id,
            'organization' => $p->organization_id === null ? null : ($p->organization?->short_name ?: $p->organization?->name),
            'price' => (string) $p->price,
            'currency' => $p->currency,
            'valid_from' => $p->valid_from->toDateString(),
            'source' => $p->source,
            'note' => $p->note,
            'created_by' => $p->creator?->name,
            'created_at' => $p->created_at?->toIso8601String(),
            'is_demo' => $p->is_demo,
        ];
    }
}

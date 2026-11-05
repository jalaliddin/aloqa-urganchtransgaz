<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\IncidentReviewDecision;
use App\Enums\IncidentStatus;
use App\Enums\IncidentVerificationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\IncidentRequest;
use App\Http\Resources\CableIncidentResource;
use App\Models\CableIncident;
use App\Services\IncidentService;
use App\Services\MetalMassCalculator;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Stolen / missing cable parts ("o'g'irlik va kamomad hodisalari"). */
class CableIncidentController extends Controller
{
    private const SORTABLE = ['number', 'detected_on', 'length_m', 'status', 'created_at'];

    public function __construct(
        private readonly IncidentService $incidents,
        private readonly MetalMassCalculator $calculator,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', CableIncident::class);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::enum(IncidentStatus::class)],
            'verification_status' => ['nullable', 'array'],
            'verification_status.*' => [Rule::enum(IncidentVerificationStatus::class)],
            'organization_id' => ['nullable', 'integer'],
            'cable_line_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'without_basis' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(self::SORTABLE)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:200'],
        ]);

        $query = CableIncident::query()->visibleTo($request->user())
            ->with(['organization:id,name,short_name', 'cableLine:id,registry_number,name', 'segment', 'cableType:id,name,brand', 'responsible:id,name'])
            ->withCount(['documents' => fn ($q) => $q->whereNull('voided_at'), 'basisDocuments'])
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->whereIn('status', $v))
            ->when($filters['verification_status'] ?? null, fn ($q, $v) => $q->whereIn('verification_status', $v))
            ->when($filters['organization_id'] ?? null, fn ($q, $v) => $q->where('organization_id', $v))
            ->when($filters['cable_line_id'] ?? null, fn ($q, $v) => $q->where('cable_line_id', $v))
            ->when($filters['date_from'] ?? null, fn ($q, $v) => $q->whereDate('detected_on', '>=', $v))
            ->when($filters['date_to'] ?? null, fn ($q, $v) => $q->whereDate('detected_on', '<=', $v))
            ->when($filters['without_basis'] ?? false, fn ($q) => $q->whereDoesntHave('basisDocuments'))
            ->when(filled($filters['q'] ?? null), function (Builder $q) use ($filters): void {
                $term = '%'.addcslashes(trim($filters['q']), '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('number', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhereHas('cableLine', fn ($l) => $l->where('registry_number', 'like', $term)->orWhere('name', 'like', $term))
                    ->orWhereHas('segment', fn ($s) => $s->where('code', 'like', $term)));
            })
            ->orderBy($filters['sort'] ?? 'detected_on', $filters['direction'] ?? 'desc')
            ->orderByDesc('id');

        return CableIncidentResource::collection($query->paginate($filters['per_page'] ?? 25)->withQueryString());
    }

    /**
     * Count, length and theoretical metal per status. Statuses are never added together:
     * a confirmed theft, a suspicion and a shortage are different facts.
     */
    public function summary(Request $request): JsonResponse
    {
        $this->authorize('viewAny', CableIncident::class);
        $filters = $request->validate(['organization_id' => ['nullable', 'integer'], 'cable_line_id' => ['nullable', 'integer']]);

        $incidents = CableIncident::query()->visibleTo($request->user())
            ->with(['cableLine', 'segment.cables'])
            ->withCount('basisDocuments')
            ->when($filters['organization_id'] ?? null, fn ($q, $v) => $q->where('organization_id', $v))
            ->when($filters['cable_line_id'] ?? null, fn ($q, $v) => $q->where('cable_line_id', $v))
            ->get();
        $metals = $incidents->isEmpty() ? [] : $this->calculator->forIncidents($incidents);

        $rows = array_map(function (IncidentStatus $status) use ($incidents, $metals): array {
            $group = $incidents->filter(fn (CableIncident $i) => $i->status === $status);
            $totals = [];
            foreach ($this->calculator->materials() as $material) {
                $values = $group->map(fn (CableIncident $i) => $metals[$i->id]['materials'][$material->code]['theoretical']);
                $known = $values->filter(fn ($v) => $v !== null);
                $totals[$material->code] = [
                    'material_type_id' => $material->id,
                    'name' => $material->name,
                    'unit' => $material->unit,
                    // null: not a single part of this status has a known composition (unknown, not 0)
                    'known' => $known->isEmpty() && $group->isNotEmpty() ? null : Decimal::sum($known->all(), 3),
                    'complete' => $values->every(fn ($v) => $v !== null),
                ];
            }

            return [
                'status' => $status->value,
                'count' => $group->count(),
                'length_m' => Decimal::sum($group->pluck('length_m')->all()),
                'without_basis' => $group->where('basis_documents_count', 0)->count(),
                'materials' => $totals,
            ];
        }, IncidentStatus::cases());

        return response()->json(['data' => $rows]);
    }

    public function store(IncidentRequest $request): JsonResponse
    {
        $incident = $this->incidents->create($request->validated(), $request->user());

        return (new CableIncidentResource($this->loadDetails($incident)))->response()->setStatusCode(201);
    }

    public function show(CableIncident $incident): CableIncidentResource
    {
        $this->authorize('view', $incident);

        return new CableIncidentResource($this->loadDetails($incident));
    }

    public function update(IncidentRequest $request, CableIncident $incident): CableIncidentResource
    {
        return new CableIncidentResource($this->loadDetails($this->incidents->update($incident, $request->validated(), $request->user())));
    }

    public function review(Request $request, CableIncident $incident): CableIncidentResource
    {
        $this->authorize('verify', $incident);
        $data = $request->validate([
            'decision' => ['required', Rule::enum(IncidentReviewDecision::class)],
            'comment' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $incident = $this->incidents->review($incident, IncidentReviewDecision::from($data['decision']), $data['comment'], $request->user());

        return new CableIncidentResource($this->loadDetails($incident));
    }

    private function loadDetails(CableIncident $incident): CableIncident
    {
        $incident->load([
            'organization:id,name,short_name', 'cableLine', 'segment.cables', 'cable', 'cableType:id,name,brand',
            'responsible:id,name', 'creator:id,name', 'verifier:id,name', 'reviews.decider:id,name',
        ])->loadCount(['documents' => fn ($q) => $q->whereNull('voided_at'), 'basisDocuments']);
        $incident->metal = $this->calculator->forIncident($incident);

        return $incident;
    }
}

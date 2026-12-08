<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\EstimateQuantityMethod;
use App\Enums\EstimateStatus;
use App\Exports\EstimateExport;
use App\Exports\FeasibilityExport;
use App\Http\Controllers\Controller;
use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\DismantlingEstimate;
use App\Models\DismantlingEstimateLine;
use App\Models\DismantlingEstimateVersion;
use App\Models\Organization;
use App\Models\ParallelCableInstance;
use App\Models\User;
use App\Models\WarehouseRecoveryEstimate;
use App\Services\AuditLogger;
use App\Services\EstimateService;
use App\Services\FeasibilityService;
use App\Support\Format;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/** Pre-dismantling estimates: variants, versions, cost lines, expected materials, checks, approval, exports. */
class DismantlingEstimateController extends Controller
{
    public function __construct(private readonly EstimateService $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', DismantlingEstimate::class);
        $f = $request->validate([
            'organization_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(EstimateStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $page = DismantlingEstimate::query()->visibleTo($request->user())
            ->with(['organization:id,name,short_name', 'currentVersion', 'creator:id,name'])
            ->when($f['organization_id'] ?? null, fn ($q, $v) => $q->where('organization_id', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->whereHas('currentVersion', fn ($w) => $w->where('status', $v)))
            ->when($f['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('number', 'like', "%{$t}%")->orWhere('title', 'like', "%{$t}%")->orWhere('variant_label', 'like', "%{$t}%")))
            ->latest('id')
            ->paginate($f['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn (DismantlingEstimate $e) => $this->brief($e)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'can' => ['create' => $request->user()->can('create', DismantlingEstimate::class), 'consolidated' => $request->user()->visibleOrganizationIds() === null],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', DismantlingEstimate::class);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:255'],
            'variant_label' => ['nullable', 'string', 'max:120'],
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'description' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            ...$this->selectionRules(true),
        ]);
        $estimate = $this->service->create($data, $request->user());

        return response()->json(['data' => $this->present($estimate, $estimate->currentVersion, $request->user())], 201);
    }

    public function show(Request $request, DismantlingEstimate $estimate): JsonResponse
    {
        $this->authorize('view', $estimate);
        $versionId = $request->integer('version') ?: $estimate->current_version_id;
        $version = $estimate->versions()->findOrFail($versionId);

        return response()->json(['data' => $this->present($estimate, $version, $request->user())]);
    }

    public function updateVersion(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $this->authorize('update', $estimate);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'min:3', 'max:255'],
            'variant_label' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            ...$this->selectionRules(false),
        ]);

        return $this->respond($estimate, $this->service->updateVersion($version, $data, $request->user()), $request->user());
    }

    public function calculate(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $this->authorize('update', $estimate);

        return $this->respond($estimate, $this->service->calculate($version, $request->user()), $request->user());
    }

    public function storeLine(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $this->authorize('update', $estimate);
        $this->service->saveLine($version, $this->lineRules($request, true));

        return $this->respond($estimate, $version->refresh(), $request->user(), 201);
    }

    public function updateLine(Request $request, DismantlingEstimateLine $line): JsonResponse
    {
        $estimate = $line->version->estimate;
        $this->authorize('update', $estimate);
        $this->service->saveLine($line->version, $this->lineRules($request, false), $line);

        return $this->respond($estimate, $line->version->refresh(), $request->user());
    }

    public function destroyLine(Request $request, DismantlingEstimateLine $line): JsonResponse
    {
        $version = $line->version;
        $this->authorize('update', $version->estimate);
        $this->service->deleteLine($line);

        return $this->respond($version->estimate, $version->refresh(), $request->user());
    }

    public function updateRecovery(Request $request, WarehouseRecoveryEstimate $recovery): JsonResponse
    {
        $version = DismantlingEstimateVersion::query()->with('estimate')->findOrFail($recovery->version_id);
        $this->authorize('update', $version->estimate);
        $data = $request->validate([
            'expected_recovery_percent' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
            'price_currency' => ['nullable', 'string', 'size:3'],
            'price_source' => ['nullable', 'string', 'max:255'],
            'price_date' => ['nullable', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->service->updateRecovery($recovery, $data);

        return $this->respond($version->estimate, $version->refresh(), $request->user());
    }

    public function submit(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $this->authorize('update', $estimate);

        return $this->respond($estimate, $this->service->submit($version, $request->user()), $request->user());
    }

    public function checkTechnical(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $this->authorize('checkTechnical', $estimate);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);

        return $this->respond($estimate, $this->service->checkTechnical($version, $request->user(), $data['comment'] ?? null), $request->user());
    }

    public function checkPrices(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $this->authorize('checkPrices', $estimate);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);

        return $this->respond($estimate, $this->service->checkPrices($version, $request->user(), $data['comment'] ?? null), $request->user());
    }

    public function approve(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $this->authorize('approve', $estimate);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);

        return $this->respond($estimate, $this->service->approve($version, $request->user(), $data['comment'] ?? null), $request->user());
    }

    public function returnVersion(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $this->authorize('review', $estimate);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);

        return $this->respond($estimate, $this->service->returnVersion($version, $request->user(), $data['reason']), $request->user());
    }

    public function newVersion(Request $request, DismantlingEstimate $estimate): JsonResponse
    {
        $this->authorize('update', $estimate);

        return $this->respond($estimate, $this->service->newVersion($estimate, $request->user()), $request->user(), 201);
    }

    public function variant(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $this->authorize('update', $estimate);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'min:3', 'max:255'],
            'variant_label' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            ...$this->selectionRules(false),
        ]);
        $copy = $this->service->copyAsVariant($version, $data, $request->user());

        return response()->json(['data' => $this->present($copy, $copy->currentVersion, $request->user())], 201);
    }

    public function linkOrders(Request $request, DismantlingEstimate $estimate): JsonResponse
    {
        $this->authorize('update', $estimate);
        $data = $request->validate(['order_ids' => ['present', 'array'], 'order_ids.*' => ['integer', 'distinct']]);
        $this->service->linkOrders($estimate, $data['order_ids'], $request->user());

        return response()->json(['data' => $this->service->planVsFact($estimate->refresh())]);
    }

    public function varianceNote(Request $request, DismantlingEstimate $estimate): JsonResponse
    {
        $this->authorize('update', $estimate);
        $data = $request->validate(['key' => ['required', 'string', 'max:64'], 'note' => ['nullable', 'string', 'max:2000']]);
        $this->service->setVarianceNote($estimate, $data['key'], $data['note'] ?? null);

        return response()->json(['data' => $this->service->planVsFact($estimate->refresh())]);
    }

    public function planVsFact(DismantlingEstimate $estimate): JsonResponse
    {
        $this->authorize('view', $estimate);

        return response()->json(['data' => $this->service->planVsFact($estimate)]);
    }

    public function compare(Request $request): JsonResponse
    {
        $this->authorize('viewAny', DismantlingEstimate::class);
        $data = $request->validate(['ids' => ['required', 'array', 'min:2', 'max:6'], 'ids.*' => ['integer']]);
        $estimates = DismantlingEstimate::query()->visibleTo($request->user())->with('currentVersion')->whereKey($data['ids'])->get();
        abort_if($estimates->count() !== count(array_unique($data['ids'])), 404);

        return response()->json(['data' => $this->service->compare($estimates)]);
    }

    /** Does dismantling pay off: per metre, per variant, break-even, exchange sale, conclusion. */
    public function feasibility(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version, FeasibilityService $feasibility): JsonResponse
    {
        $this->authorize('view', $estimate);

        return $this->feasibilityResponse($estimate, $version, $feasibility, $request->user());
    }

    public function updateFeasibility(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version, FeasibilityService $feasibility): JsonResponse
    {
        $this->authorize('update', $estimate);
        $money = ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'];
        $data = $request->validate([
            'value_basis' => ['sometimes', Rule::in(['metals', 'cable_whole'])],
            'margin_percent' => ['sometimes', 'numeric', 'min:0', 'max:50', 'decimal:0,2'],
            'contractor_price_per_m' => $money,
            'contractor_price_source' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn () => filled($request->input('contractor_price_per_m')))],
            'contractor_supervision_cost' => $money,
            'exchange_commission_percent' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
            'exchange_own_costs' => $money,
            'exchange_buyer_cost_per_m' => $money,
            'exchange_buyer_margin_percent' => ['nullable', 'numeric', 'min:0', 'max:99', 'decimal:0,2'],
            'leave_annual_cost' => $money,
            'leave_years' => ['nullable', 'integer', 'min:1', 'max:50'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['contractor_price_source.required' => 'Pudratchi narxining manbasini kiriting (taklif, tender, shartnoma).']);
        $this->service->updateFeasibility($version, $data, $request->user());

        return $this->feasibilityResponse($estimate, $version->refresh(), $feasibility, $request->user());
    }

    public function feasibilityExport(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version, FeasibilityService $feasibility, AuditLogger $audit): Response
    {
        $this->authorize('view', $estimate);
        abort_unless($request->user()->can('reports.export'), 403);
        $format = $request->validate(['format' => ['required', 'in:pdf,xlsx']])['format'];
        $payload = ['estimate' => $this->brief($estimate), 'version' => $version, 'selection' => $this->selectionLabels($version->selection ?? []), 'f' => $feasibility->analyse($version)];
        $audit->log('estimate_feasibility_exported', $version, null, ['format' => $format, 'version_no' => $version->version_no], null, $estimate->organization_id);
        $name = "iqtisodiy-asoslash-{$estimate->number}-v{$version->version_no}";

        if ($format === 'pdf') {
            return Pdf::loadView('pdf.feasibility', $payload)->setPaper('a4', 'landscape')->download("{$name}.pdf");
        }

        return Excel::download(new FeasibilityExport($payload), "{$name}.xlsx");
    }

    private function feasibilityResponse(DismantlingEstimate $estimate, DismantlingEstimateVersion $version, FeasibilityService $feasibility, User $user): JsonResponse
    {
        return response()->json([
            'data' => $feasibility->analyse($version),
            'can' => [
                'update' => $version->status->isEditable() && $user->can('update', $estimate),
                'export' => $user->can('reports.export'),
            ],
        ]);
    }

    public function export(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version, AuditLogger $audit): Response
    {
        $this->authorize('view', $estimate);
        abort_unless($request->user()->can('reports.export'), 403);
        $format = $request->validate(['format' => ['required', 'in:pdf,xlsx']])['format'];
        $payload = $this->present($estimate, $version, $request->user());
        $audit->log('estimate_exported', $version, null, ['format' => $format, 'version_no' => $version->version_no], null, $estimate->organization_id);
        $name = "smeta-{$estimate->number}-v{$version->version_no}";

        if ($format === 'pdf') {
            return Pdf::loadView('pdf.estimate', ['e' => $payload])->setPaper('a4', 'landscape')->download("{$name}.pdf");
        }

        return Excel::download(new EstimateExport($payload), "{$name}.xlsx");
    }

    // ── Presentation ────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function brief(DismantlingEstimate $e): array
    {
        $v = $e->currentVersion;
        $summary = $v ? $this->service->summary($v) : null;

        return [
            'id' => $e->id,
            'number' => $e->number,
            'title' => $e->title,
            'variant_label' => $e->variant_label,
            'organization_id' => $e->organization_id,
            'organization' => $e->organization ? ($e->organization->short_name ?? $e->organization->name) : 'Markaziy (umumlashtirilgan)',
            'version_no' => $v?->version_no,
            'status' => $v?->status->value,
            'remaining_m' => $v?->snapshot['totals']['remaining_m'] ?? null,
            'route_m' => $v?->snapshot['totals']['route_m'] ?? null,
            'cost_total' => $summary['cost_total'] ?? null,
            'cost_known_part' => $summary['cost_known_part'] ?? null,
            'cost_complete' => $summary['cost_complete'] ?? false,
            'cost_per_cable_m' => $summary['cost_per_cable_m'] ?? null,
            'warnings_count' => count($v?->snapshot['warnings'] ?? []),
            'created_by' => $e->creator?->name,
            'is_demo' => $e->is_demo,
            'updated_at' => ($v?->updated_at ?? $e->updated_at)?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function present(DismantlingEstimate $e, DismantlingEstimateVersion $v, User $user): array
    {
        $e->loadMissing(['organization:id,name,short_name', 'creator:id,name', 'orders:id,number,status']);
        $v->load(['lines.category:id,code,name', 'lines.unit:id,code,name', 'lines.responsibleOrganization:id,name,short_name', 'recovery.materialType:id,code,name,category',
            'preparer:id,name', 'technicalChecker:id,name', 'pricesChecker:id,name', 'approver:id,name', 'returner:id,name']);
        $preparer = in_array($user->id, array_filter([$v->prepared_by, $v->submitted_by]), true);
        $inReview = $v->status === EstimateStatus::InReview;
        $editable = $v->status->isEditable();
        $d = fn ($x) => $x === null ? null : (string) $x;

        return [
            ...$this->brief($e),
            'description' => $e->description,
            'variance_notes' => $e->variance_notes ?? [],
            'orders' => $e->orders->map(fn ($o) => ['id' => $o->id, 'number' => $o->number, 'status' => $o->status->value])->values(),
            'versions' => $e->versions()->get(['id', 'version_no', 'status', 'approved_at', 'calculated_at'])->map(fn ($x) => [
                'id' => $x->id, 'version_no' => $x->version_no, 'status' => $x->status->value, 'approved_at' => $x->approved_at?->toIso8601String(),
            ])->values(),
            'version' => [
                'id' => $v->id,
                'version_no' => $v->version_no,
                'status' => $v->status->value,
                'currency' => $v->currency,
                'notes' => $v->notes,
                'selection' => $v->selection,
                'selection_labels' => $this->selectionLabels($v->selection ?? []),
                'snapshot' => $v->snapshot,
                'calculated_at' => $v->calculated_at?->toIso8601String(),
                'lines' => $v->lines->map(fn (DismantlingEstimateLine $l) => [
                    'id' => $l->id,
                    'category_id' => $l->category_id,
                    'category' => $l->category?->name,
                    'description' => $l->description,
                    'unit_id' => $l->unit_id,
                    'unit' => $l->unit?->name,
                    'quantity_method' => $l->quantity_method->value,
                    'norm_value' => $d($l->norm_value),
                    'norm_source' => $l->norm_source,
                    'quantity' => $d($l->quantity),
                    // The volume (remaining cable-m) a hand-entered quantity was entered for; review when it differs
                    'quantity_scope_m' => $d($l->quantity_scope_m),
                    'needs_review' => EstimateService::needsReview($l, $v->snapshot['totals']['remaining_m'] ?? null),
                    'unit_price' => $d($l->unit_price),
                    'price_source' => $l->price_source,
                    'price_date' => $l->price_date?->toDateString(),
                    'amount' => $d($l->amount),
                    'basis' => $l->basis,
                    'formula' => $this->formula($l, $v),
                    'responsible_organization_id' => $l->responsible_organization_id,
                    'responsible_organization' => $l->responsibleOrganization ? ($l->responsibleOrganization->short_name ?? $l->responsibleOrganization->name) : null,
                    'note' => $l->note,
                    'sort_order' => $l->sort_order,
                ])->values(),
                'recovery' => $v->recovery->sortBy(fn ($r) => $r->materialType->category === 'cable' ? 0 : 1)->map(fn (WarehouseRecoveryEstimate $r) => [
                    'id' => $r->id,
                    'material_type_id' => $r->material_type_id,
                    'code' => $r->materialType->code,
                    'name' => $r->materialType->name,
                    'unit' => $r->unit,
                    'theoretical_quantity' => $d($r->theoretical_quantity),
                    'theoretical_known_part' => $d($r->theoretical_known_part),
                    'expected_recovery_percent' => $d($r->expected_recovery_percent),
                    'expected_warehouse_quantity' => $d($r->expected_warehouse_quantity),
                    'unit_price' => $d($r->unit_price),
                    'price_currency' => $r->price_currency,
                    'price_source' => $r->price_source,
                    'price_date' => $r->price_date?->toDateString(),
                    'value' => $d($r->value),
                    'note' => $r->note,
                ])->values(),
                'summary' => $this->service->summary($v),
                'prepared_by' => $v->preparer?->name,
                'created_at' => $v->created_at?->toIso8601String(),
                'submitted_at' => $v->submitted_at?->toIso8601String(),
                'technical_checked_by' => $v->technicalChecker?->name,
                'technical_checked_at' => $v->technical_checked_at?->toIso8601String(),
                'technical_comment' => $v->technical_comment,
                'prices_checked_by' => $v->pricesChecker?->name,
                'prices_checked_at' => $v->prices_checked_at?->toIso8601String(),
                'prices_comment' => $v->prices_comment,
                'approved_by' => $v->approver?->name,
                'approved_at' => $v->approved_at?->toIso8601String(),
                'approval_comment' => $v->approval_comment,
                'returned_by' => $v->returner?->name,
                'returned_at' => $v->returned_at?->toIso8601String(),
                'return_reason' => $v->return_reason,
            ],
            'can' => [
                'update' => $editable && $user->can('update', $e),
                'submit' => $editable && $user->can('update', $e),
                'check_technical' => $inReview && ! $preparer && $v->technical_checked_at === null && $user->can('checkTechnical', $e),
                'check_prices' => $inReview && ! $preparer && $v->prices_checked_at === null && $user->can('checkPrices', $e),
                'approve' => $inReview && ! $preparer && $v->technical_checked_at !== null && $v->prices_checked_at !== null && $user->can('approve', $e),
                'return' => $inReview && ! $preparer && $user->can('review', $e),
                'new_version' => ! $e->versions()->whereIn('status', ['draft', 'in_review', 'returned'])->exists() && $user->can('update', $e),
                'variant' => $user->can('update', $e),
                'link_orders' => $user->can('update', $e),
                'export' => $user->can('reports.export'),
            ],
        ];
    }

    /** How the quantity was found, in words a reader can check: "0,03 kishi-kun × 10 068 kabel-m = 302,04 kishi-kun". */
    private function formula(DismantlingEstimateLine $l, DismantlingEstimateVersion $v): string
    {
        $n = fn ($x, int $d) => $x === null ? "noma'lum" : Format::number((string) $x, $d);
        $unit = $l->unit?->name ?? '';
        $qty = $l->quantity === null ? "noma'lum" : trim($n($l->quantity, 3).' '.$unit);
        $totals = $v->snapshot['totals'] ?? [];

        return match ($l->quantity_method) {
            EstimateQuantityMethod::PerPhysicalMetre => sprintf('%s %s × %s kabel-m = %s', $n($l->norm_value, 6), $unit, $n($totals['remaining_m'] ?? null, 2), $qty),
            EstimateQuantityMethod::PerRouteMetre => sprintf('%s %s × %s trassa-m = %s', $n($l->norm_value, 6), $unit, $n(EstimateService::workRoute($totals), 2), $qty),
            default => $l->quantity === null ? 'Miqdor kiritilmagan' : "{$qty} (qo'lda kiritilgan)",
        };
    }

    /**
     * @param  array<string, list<int>>  $s
     * @return array<string, list<string>>
     */
    private function selectionLabels(array $s): array
    {
        return [
            'organizations' => Organization::query()->whereKey($s['organization_ids'] ?? [])->get()->map(fn ($o) => $o->short_name ?? $o->name)->all(),
            'lines' => CableLine::query()->whereKey($s['line_ids'] ?? [])->get()->map(fn ($l) => "{$l->registry_number} — {$l->name}")->all(),
            'segments' => CableSegment::query()->whereKey($s['segment_ids'] ?? [])->pluck('code')->all(),
            'cables' => ParallelCableInstance::query()->with('segment:id,code')->whereKey($s['cable_ids'] ?? [])->get()->map(fn ($c) => "{$c->segment->code}, {$c->displayName()}")->all(),
        ];
    }

    private function respond(DismantlingEstimate $e, DismantlingEstimateVersion $v, User $user, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->present($e->refresh(), $v, $user)], $status);
    }

    /** @return array<string, mixed> */
    private function selectionRules(bool $required): array
    {
        return [
            'selection' => [$required ? 'required' : 'sometimes', 'array'],
            'selection.organization_ids' => ['nullable', 'array'],
            'selection.organization_ids.*' => ['integer'],
            'selection.line_ids' => ['nullable', 'array'],
            'selection.line_ids.*' => ['integer'],
            'selection.segment_ids' => ['nullable', 'array'],
            'selection.segment_ids.*' => ['integer'],
            'selection.cable_ids' => ['nullable', 'array'],
            'selection.cable_ids.*' => ['integer'],
        ];
    }

    /** @return array<string, mixed> */
    private function lineRules(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'category_id' => [$required, 'integer', Rule::exists('dismantling_expense_categories', 'id')->where('is_active', true)],
            'description' => [$required, 'string', 'min:3', 'max:500'],
            'unit_id' => [$required, 'integer', Rule::exists('measurement_units', 'id')->where('is_active', true)],
            'quantity_method' => ['sometimes', Rule::enum(EstimateQuantityMethod::class)],
            'norm_value' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,6'],
            'norm_source' => ['nullable', 'string', 'max:255'],
            'quantity' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'decimal:0,3'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,2'],
            'price_source' => ['nullable', 'string', 'max:255'],
            'price_date' => ['nullable', 'date'],
            'basis' => ['nullable', 'string', 'max:500'],
            'responsible_organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'note' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);
    }
}

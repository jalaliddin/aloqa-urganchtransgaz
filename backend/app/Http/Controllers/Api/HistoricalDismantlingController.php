<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\DatePrecision;
use App\Enums\GeometrySource;
use App\Enums\HistoricalDismantlingKind;
use App\Enums\HistoricalDismantlingStatus;
use App\Exports\ArrayExport;
use App\Http\Controllers\Controller;
use App\Http\Resources\HistoricalDismantlingResource;
use App\Models\CableLine;
use App\Models\HistoricalDismantling;
use App\Services\CableBalanceService;
use App\Services\HistoricalDismantlingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Historical (pre-platform) dismantling register, its Excel import and the cable balance of a line. */
class HistoricalDismantlingController extends Controller
{
    public function __construct(private readonly HistoricalDismantlingService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', HistoricalDismantling::class);
        $f = $request->validate([
            'status' => ['nullable', Rule::enum(HistoricalDismantlingStatus::class)],
            'kind' => ['nullable', Rule::enum(HistoricalDismantlingKind::class)],
            'organization_id' => ['nullable', 'integer'],
            'cable_line_id' => ['nullable', 'integer'],
            'cable_segment_id' => ['nullable', 'integer'],
            'import_batch_id' => ['nullable', 'integer'],
            'flagged' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = HistoricalDismantling::query()->visibleTo($request->user())
            ->with(['organization:id,name,short_name', 'line:id,registry_number,name', 'segment:id,code,parallel_cable_count,geometry', 'cable', 'creator:id,name', 'approver:id,name'])
            ->withCount(['documents' => fn ($q) => $q->whereNull('voided_at')])
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['organization_id'] ?? null, fn ($q, $v) => $q->where('organization_id', $v))
            ->when($f['cable_line_id'] ?? null, fn ($q, $v) => $q->where('cable_line_id', $v))
            ->when($f['cable_segment_id'] ?? null, fn ($q, $v) => $q->where('cable_segment_id', $v))
            ->when($f['import_batch_id'] ?? null, fn ($q, $v) => $q->where('import_batch_id', $v))
            ->when($f['flagged'] ?? false, fn ($q) => $q->whereNotNull('review_flags'))
            ->when($f['q'] ?? null, fn ($q, $term) => $q->where(fn ($w) => $w->where('number', 'like', "%{$term}%")
                ->orWhere('act_number', 'like', "%{$term}%")->orWhere('order_number', 'like', "%{$term}%")
                ->orWhereHas('line', fn ($l) => $l->where('registry_number', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"))))
            ->latest('id');

        return HistoricalDismantlingResource::collection($query->paginate($f['per_page'] ?? 25)->withQueryString());
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', HistoricalDismantling::class);
        $data = $this->validated($request, true);
        $line = CableLine::query()->whereHas('segments', fn ($q) => $q->whereKey($data['cable_segment_id']))->first();
        abort_unless($line && $line->isVisibleTo($request->user()), 403);

        $record = $this->service->create($data, $request->user());

        return $this->show($record)->response()->setStatusCode(201);
    }

    public function show(HistoricalDismantling $historical): HistoricalDismantlingResource
    {
        $this->authorize('view', $historical);

        return new HistoricalDismantlingResource($historical->load([
            'organization:id,name,short_name', 'line:id,registry_number,name', 'segment', 'cable', 'cableType:id,name', 'creator:id,name', 'approver:id,name', 'rejecter:id,name',
        ])->loadCount(['documents' => fn ($q) => $q->whereNull('voided_at')]));
    }

    public function update(Request $request, HistoricalDismantling $historical): HistoricalDismantlingResource
    {
        $this->authorize('update', $historical);

        return $this->show($this->service->update($historical, $this->validated($request, false), $request->user()));
    }

    public function approve(Request $request, HistoricalDismantling $historical): HistoricalDismantlingResource
    {
        $this->authorize('approve', $historical);
        $data = $request->validate(['resolution' => ['nullable', 'string', 'max:2000']]);

        return $this->show($this->service->approve($historical, $request->user(), $data['resolution'] ?? null));
    }

    public function reject(Request $request, HistoricalDismantling $historical): HistoricalDismantlingResource
    {
        $this->authorize('approve', $historical);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);

        return $this->show($this->service->reject($historical, $data['reason'], $request->user()));
    }

    public function revise(Request $request, HistoricalDismantling $historical): HistoricalDismantlingResource
    {
        $this->authorize('approve', $historical);
        $data = $this->validated($request, false);
        $meta = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000'], 'document_id' => ['required', 'integer']]);

        return $this->show($this->service->revise($historical, $data, $meta['reason'], (int) $meta['document_id'], $request->user()));
    }

    /** Empty Excel template with the expected columns and one example row. */
    public function template(): BinaryFileResponse
    {
        $this->authorize('create', HistoricalDismantling::class);

        return Excel::download(new ArrayExport('Tarixiy demontaj', HistoricalDismantlingService::IMPORT_COLUMNS, [[
            'KL-2026-00001', 'KL-2026-00001-U01', 1, 'demontaj', '15.03.2019', 'aniq', 0, 700, 700, 700, '12-tayanch', '19-tayanch',
            'MGQB brigadasi', 'Arxiv buyrug\'i', 'DA-17', '15.03.2019', 'B-112', '01.03.2019', 'OK-0045', 'Namuna satr — o\'chirib yuboring',
        ]]), 'tarixiy-demontaj-shablon.xlsx');
    }

    public function import(Request $request): JsonResponse
    {
        $this->authorize('create', HistoricalDismantling::class);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'extensions:xlsx,xls,csv'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        return response()->json(['data' => $this->service->import($request->file('file'), $request->user(), (bool) ($data['dry_run'] ?? false))]);
    }

    /** Historical layer of the map: dismantled parts with a drawn geometry, inside the viewport. */
    public function features(Request $request): JsonResponse
    {
        $this->authorize('viewAny', HistoricalDismantling::class);
        $f = $request->validate(['bbox' => ['nullable', 'string', 'regex:/^-?\d+(\.\d+)?(,-?\d+(\.\d+)?){3}$/'], 'cable_line_id' => ['nullable', 'integer']]);

        $query = HistoricalDismantling::query()->visibleTo($request->user())->whereNotNull('geometry')
            ->where('status', '!=', HistoricalDismantlingStatus::Rejected->value)
            ->with(['line:id,registry_number,name', 'segment:id,code', 'cable'])
            ->when($f['cable_line_id'] ?? null, fn ($q, $v) => $q->where('cable_line_id', $v));
        if (! empty($f['bbox'])) {
            [$west, $south, $east, $north] = array_map('floatval', explode(',', $f['bbox']));
            $query->where('bbox_max_lat', '>=', $south)->where('bbox_min_lat', '<=', $north)->where('bbox_max_lng', '>=', $west)->where('bbox_min_lng', '<=', $east);
        }

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $query->limit(2000)->get()->map(fn (HistoricalDismantling $h) => [
                'type' => 'Feature',
                'id' => $h->id,
                'geometry' => $h->geometry,
                'properties' => [
                    'historical_id' => $h->id,
                    'number' => $h->number,
                    'status' => $h->status->value,
                    'kind' => $h->kind->value,
                    'line_id' => $h->cable_line_id,
                    'registry_number' => $h->line?->registry_number,
                    'segment_code' => $h->segment?->code,
                    'cable_name' => $h->cable?->displayName(),
                    'physical_length_m' => $h->physical_length_m !== null ? (string) $h->physical_length_m : null,
                    'dismantled_on' => $h->dismantled_on?->toDateString(),
                    'date_precision' => $h->date_precision->value,
                    'is_demo' => $h->is_demo,
                ],
            ])->values(),
        ]);
    }

    /** Remaining-cable ledger of a line: per segment and cable, route and cable metres apart. */
    public function lineBalance(CableLine $cableLine, CableBalanceService $balance): JsonResponse
    {
        $this->authorize('view', $cableLine);

        return response()->json(['data' => $balance->forSegments($cableLine->segments()->orderBy('sequence')->get())]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'cable_segment_id' => [$required, 'integer'],
            'parallel_cable_instance_id' => ['nullable', 'integer'],
            'kind' => ['sometimes', Rule::enum(HistoricalDismantlingKind::class)],
            'dismantled_on' => ['nullable', 'date', 'before_or_equal:today'],
            'date_precision' => ['sometimes', Rule::enum(DatePrecision::class)],
            'from_m' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'to_m' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'route_length_m' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'physical_length_m' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'],
            'start_point' => ['nullable', 'string', 'max:255'],
            'end_point' => ['nullable', 'string', 'max:255'],
            'geometry' => ['nullable', 'array'],
            'geometry_source' => ['nullable', Rule::enum(GeometrySource::class)],
            'geometry_source_note' => ['nullable', 'string', 'max:255'],
            'cable_type_id' => ['nullable', 'integer', 'exists:cable_types,id'],
            'executor' => ['nullable', 'string', 'max:255'],
            'information_source' => ['nullable', 'string', 'max:255'],
            'act_number' => ['nullable', 'string', 'max:100'],
            'act_date' => ['nullable', 'date', 'before_or_equal:today'],
            'order_number' => ['nullable', 'string', 'max:100'],
            'order_date' => ['nullable', 'date', 'before_or_equal:today'],
            'warehouse_document' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
    }
}

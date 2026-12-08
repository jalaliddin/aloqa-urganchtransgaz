<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DismantlingEstimate;
use App\Models\DismantlingEstimateVersion;
use App\Models\EstimateDirective;
use App\Models\EstimateProtocol;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\EstimateDecisionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Commission protocol (bayonnoma) on an estimate and the order (buyruq) generated from it.
 * Seen with the estimate; prepared and registered with decisions.manage within the estimate's organization.
 */
class EstimateDecisionController extends Controller
{
    public function __construct(private readonly EstimateDecisionService $service) {}

    public function index(Request $request, DismantlingEstimate $estimate): JsonResponse
    {
        $this->authorize('view', $estimate);
        $user = $request->user();
        $protocols = EstimateProtocol::query()->where('estimate_id', $estimate->id)
            ->with(['version:id,version_no,status,approved_at', 'creator:id,name', 'signer:id,name', 'directives.issuer:id,name'])
            ->orderByDesc('id')->get();

        return response()->json([
            'data' => $protocols->map(fn (EstimateProtocol $p) => $this->protocol($p, $user))->values(),
            'can' => ['create' => $user->can('decisions.manage') && $estimate->isVisibleTo($user)],
        ]);
    }

    public function store(Request $request, DismantlingEstimate $estimate, DismantlingEstimateVersion $version): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('decisions.manage') && $estimate->isVisibleTo($user), 403);
        $protocol = $this->service->createProtocol($version, $request->validate($this->protocolRules()), $user);

        return response()->json(['data' => $this->protocol($protocol->fresh(), $user)], 201);
    }

    public function update(Request $request, EstimateProtocol $protocol): JsonResponse
    {
        $this->authorize('manage', $protocol);
        $data = $request->validate($this->protocolRules());
        if (isset($data['decisions'])) {
            $data['decisions'] = array_values(array_filter(array_map(fn ($d) => trim((string) $d), $data['decisions']), fn ($d) => $d !== ''));
        }
        $this->service->updateProtocol($protocol, $data, $request->user());

        return response()->json(['data' => $this->protocol($protocol->fresh(), $request->user())]);
    }

    public function refresh(Request $request, EstimateProtocol $protocol): JsonResponse
    {
        $this->authorize('manage', $protocol);
        $this->service->refreshProtocol($protocol, $request->user());

        return response()->json(['data' => $this->protocol($protocol->fresh(), $request->user())]);
    }

    public function sign(Request $request, EstimateProtocol $protocol): JsonResponse
    {
        $this->authorize('manage', $protocol);
        $this->service->signProtocol($protocol, $request->user());

        return response()->json(['data' => $this->protocol($protocol->fresh(), $request->user())]);
    }

    public function cancel(Request $request, EstimateProtocol $protocol): JsonResponse
    {
        $this->authorize('manage', $protocol);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        $this->service->cancelProtocol($protocol, $data['reason'], $request->user());

        return response()->json(['data' => $this->protocol($protocol->fresh(), $request->user())]);
    }

    public function protocolPdf(Request $request, EstimateProtocol $protocol, AuditLogger $audit): Response
    {
        $this->authorize('view', $protocol);
        $protocol->load(['estimate.organization', 'version', 'signer:id,name']);
        $audit->log('estimate_protocol_exported', $protocol, null, ['format' => 'pdf']);

        return Pdf::loadView('pdf.estimate-protocol', ['p' => $protocol])->setPaper('a4')->download("bayonnoma-{$protocol->number}.pdf");
    }

    public function storeDirective(Request $request, EstimateProtocol $protocol): JsonResponse
    {
        $this->authorize('manage', $protocol);
        $directive = $this->service->createDirective($protocol, $request->user());

        return response()->json(['data' => $this->directive($directive->fresh(), $request->user())], 201);
    }

    public function updateDirective(Request $request, EstimateDirective $directive): JsonResponse
    {
        $this->authorize('manage', $directive);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'min:5', 'max:255'],
            'preamble' => ['sometimes', 'required', 'string', 'max:5000'],
            'items' => ['sometimes', 'array', 'max:40'],
            'items.*.text' => ['required', 'string', 'max:3000'],
            'items.*.responsible' => ['nullable', 'string', 'max:255'],
            'items.*.deadline' => ['nullable', 'date'],
            'basis' => ['sometimes', 'required', 'string', 'max:2000'],
            'place' => ['sometimes', 'nullable', 'string', 'max:255'],
            'signer_position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'signer_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        if (isset($data['items'])) {
            $data['items'] = array_values(array_map(fn ($i) => [
                'text' => trim($i['text']), 'responsible' => $i['responsible'] ?? null, 'deadline' => $i['deadline'] ?? null,
            ], $data['items']));
        }
        $this->service->updateDirective($directive, $data, $request->user());

        return response()->json(['data' => $this->directive($directive->fresh(), $request->user())]);
    }

    public function issueDirective(Request $request, EstimateDirective $directive): JsonResponse
    {
        $this->authorize('manage', $directive);
        $data = $request->validate([
            'number' => ['required', 'string', 'max:64'],
            'order_date' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $this->service->issueDirective($directive, ['number' => trim($data['number']), 'order_date' => substr($data['order_date'], 0, 10)], $request->user());

        return response()->json(['data' => $this->directive($directive->fresh(), $request->user())]);
    }

    public function cancelDirective(Request $request, EstimateDirective $directive): JsonResponse
    {
        $this->authorize('manage', $directive);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        $this->service->cancelDirective($directive, $data['reason'], $request->user());

        return response()->json(['data' => $this->directive($directive->fresh(), $request->user())]);
    }

    public function directivePdf(Request $request, EstimateDirective $directive, AuditLogger $audit): Response
    {
        $this->authorize('view', $directive);
        $directive->load(['estimate.organization', 'protocol']);
        $audit->log('estimate_directive_exported', $directive, null, ['format' => 'pdf']);
        $name = $directive->number ? preg_replace('/[^A-Za-z0-9\-]+/', '-', $directive->number) : "loyiha-{$directive->id}";

        return Pdf::loadView('pdf.estimate-directive', ['d' => $directive])->setPaper('a4')->download("buyruq-{$name}.pdf");
    }

    /** @return array<string, mixed> */
    private function protocolRules(): array
    {
        return [
            'meeting_date' => ['sometimes', 'required', 'date', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYear()->toDateString()],
            'place' => ['sometimes', 'nullable', 'string', 'max:255'],
            'members' => ['sometimes', 'array', 'max:30'],
            'members.*.full_name' => ['required', 'string', 'max:255'],
            'members.*.position' => ['nullable', 'string', 'max:255'],
            'members.*.role' => ['required', Rule::in(['chair', 'member', 'secretary'])],
            'members.*.opinion' => ['nullable', Rule::in(['agree', 'dissent'])],
            'members.*.note' => ['nullable', 'string', 'max:2000'],
            'agenda' => ['sometimes', 'required', 'string', 'max:5000'],
            'heard' => ['sometimes', 'required', 'string', 'max:20000'],
            'chosen_variant' => ['sometimes', 'nullable', Rule::in(EstimateDecisionService::VARIANTS)],
            'decision_reason' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'decisions' => ['sometimes', 'array', 'max:30'],
            'decisions.*' => ['nullable', 'string', 'max:3000'],
        ];
    }

    /** @return array<string, mixed> */
    private function protocol(EstimateProtocol $p, User $user): array
    {
        $p->loadMissing(['version:id,version_no,status,approved_at', 'creator:id,name', 'signer:id,name', 'directives.issuer:id,name', 'estimate']);
        $a = $p->analysis ?? [];
        $manage = $user->can('manage', $p);
        $draft = $p->isDraft();

        return [
            'id' => $p->id,
            'number' => $p->number,
            'status' => $p->status->value,
            'version' => ['id' => $p->version->id, 'version_no' => $p->version->version_no, 'status' => $p->version->status->value, 'approved_at' => $p->version->approved_at?->toIso8601String()],
            'meeting_date' => $p->meeting_date->toDateString(),
            'place' => $p->place,
            'members' => $p->members ?? [],
            'agenda' => $p->agenda,
            'heard' => $p->heard,
            'chosen_variant' => $p->chosen_variant,
            'recommended_variant' => $p->recommended_variant,
            'decision_reason' => $p->decision_reason,
            'decisions' => $p->decisions ?? [],
            // The figures the protocol is based on
            'analysis' => [
                'currency' => $a['currency'] ?? null,
                'remaining_m' => $a['remaining_m'] ?? null,
                'per_metre' => $a['per_metre'] ?? null,
                'own_verdict' => $a['own_verdict'] ?? null,
                'own_verdict_label' => $a['own_verdict_label'] ?? null,
                'recommendation' => $a['recommendation'] ?? null,
                'exchange_answer_label' => $a['exchange']['answer_label'] ?? null,
                'variants' => collect($a['variants'] ?? [])->map(fn ($v) => collect($v)->only(['key', 'label', 'verdict', 'verdict_label', 'net_lo', 'net_hi', 'net_exact'])->all())->values(),
            ],
            'issues' => $draft ? $this->service->protocolIssues($p) : [],
            'signed_at' => $p->signed_at?->toIso8601String(),
            'signed_by' => $p->signer?->name,
            'cancelled_at' => $p->cancelled_at?->toIso8601String(),
            'cancel_reason' => $p->cancel_reason,
            'created_by' => $p->creator?->name,
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
            'is_demo' => $p->is_demo,
            'directives' => $p->directives->map(fn (EstimateDirective $d) => $this->directive($d, $user))->values(),
            'can' => [
                'update' => $manage && $draft,
                'create_directive' => $manage && $p->status->value === 'signed' && ! $p->directives->contains(fn ($d) => $d->status->value !== 'cancelled'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function directive(EstimateDirective $d, User $user): array
    {
        $draft = $d->isDraft();

        return [
            'id' => $d->id,
            'protocol_id' => $d->protocol_id,
            'status' => $d->status->value,
            'number' => $d->number,
            'order_date' => $d->order_date?->toDateString(),
            'place' => $d->place,
            'title' => $d->title,
            'preamble' => $d->preamble,
            'items' => $d->items ?? [],
            'basis' => $d->basis,
            'signer_position' => $d->signer_position,
            'signer_name' => $d->signer_name,
            'issues' => $draft ? $this->service->directiveIssues($d) : [],
            'issued_at' => $d->issued_at?->toIso8601String(),
            'issued_by' => $d->issuer?->name,
            'cancelled_at' => $d->cancelled_at?->toIso8601String(),
            'cancel_reason' => $d->cancel_reason,
            'updated_at' => $d->updated_at?->toIso8601String(),
            'is_demo' => $d->is_demo,
            'can' => ['update' => $draft && $user->can('manage', $d)],
        ];
    }
}

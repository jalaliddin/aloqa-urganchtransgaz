<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\ApprovalType;
use App\Enums\DismantlingEventType;
use App\Enums\DismantlingOrderStatus;
use App\Enums\DismantlingStatus;
use App\Enums\DocumentType;
use App\Enums\MetalCalculationTrigger;
use App\Enums\SegmentInspectionStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Approval;
use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\DismantlingEvent;
use App\Models\DismantlingOrder;
use App\Models\Document;
use App\Models\MaterialType;
use App\Models\ParallelCableInstance;
use App\Models\User;
use App\Support\Decimal;
use App\Support\Format;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dismantling planning and tracking.
 *
 * Safety boundary: the system never grants a work permit and never chooses an
 * excavation method. It only records reviews, agreements and permits entered by
 * authorised people, and refuses status changes that lack them.
 */
final class DismantlingWorkflow
{
    /** Order fields editable while the order is not finished. */
    private const EDITABLE = [
        'work_plan_number', 'order_number', 'order_date', 'brigade_name', 'work_supervisor_id', 'work_supervisor_name',
        'planned_start', 'planned_end', 'notes',
    ];

    /** Approval type → permission required to record it. */
    private const APPROVAL_PERMISSIONS = [
        'safety_agreement' => 'approvals.record_safety',
        'operation_agreement' => 'approvals.record_safety',
        'specialist_review' => 'approvals.record_specialist',
        'leave_in_place_decision' => 'dismantling.authorize',
    ];

    public function __construct(
        private readonly SequenceService $sequences,
        private readonly CableLineAggregator $aggregator,
        private readonly AlertService $alerts,
        private readonly AuditLogger $audit,
        private readonly IncidentService $incidents,
        private readonly CableLengthService $lengths,
        private readonly ExpenseService $expenses,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(array $data, User $user): DismantlingOrder
    {
        $line = CableLine::query()->findOrFail($data['cable_line_id']);
        $segments = $this->resolveSegments($line, $data['segments']);
        $this->assertNoDuplicates($segments);

        return DB::transaction(function () use ($data, $user, $line, $segments): DismantlingOrder {
            $order = DismantlingOrder::query()->create([
                ...Arr::only($data, self::EDITABLE),
                'number' => $this->sequences->next('DM', 4),
                'organization_id' => $line->organization_id,
                'cable_line_id' => $line->id,
                'status' => DismantlingOrderStatus::Draft,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            $this->syncSegments($order, $segments);
            $this->event($order, DismantlingEventType::StatusChange, $user, ['to_status' => DismantlingOrderStatus::Draft]);

            return $order->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    public function update(DismantlingOrder $order, array $data, User $user): DismantlingOrder
    {
        if ($order->status->isTerminal()) {
            throw new BusinessRuleException("Yakunlangan topshiriqni tahrirlab bo'lmaydi.", rule: 'invalid_status');
        }

        $segments = null;
        if (array_key_exists('segments', $data)) {
            if (! in_array($order->status, [DismantlingOrderStatus::Draft, DismantlingOrderStatus::PendingReview], true)) {
                throw new BusinessRuleException("Uchastkalar tarkibini faqat qoralama yoki ko'rik bosqichida o'zgartirish mumkin.", rule: 'invalid_status');
            }
            $segments = $this->resolveSegments($order->cableLine, $data['segments']);
            $this->assertNoDuplicates($segments, $order->id);
        }

        return DB::transaction(function () use ($order, $data, $user, $segments): DismantlingOrder {
            $order->fill([...Arr::only($data, self::EDITABLE), 'updated_by' => $user->id])->save();

            if ($segments !== null) {
                $this->syncSegments($order, $segments);
            }

            return $order->refresh();
        });
    }

    public function transition(DismantlingOrder $order, DismantlingOrderStatus $target, User $user, ?string $reason = null): DismantlingOrder
    {
        $from = $order->status;

        if (! $from->canTransitionTo($target)) {
            $this->flagAttempt($order, $user, $target, ["'{$from->label()}' holatidan '{$target->label()}' holatiga o'tish mumkin emas."]);

            throw new BusinessRuleException(
                sprintf("'%s' holatidan '%s' holatiga o'tish mumkin emas.", $from->label(), $target->label()),
                ['status' => ['Ruxsat etilmagan holat o\'zgarishi.']],
                'invalid_transition',
            );
        }

        if (in_array($target, [DismantlingOrderStatus::Approved, DismantlingOrderStatus::LeftInPlace], true)
            && ! $user->can('dismantling.authorize')) {
            $this->flagAttempt($order, $user, $target, ['Foydalanuvchida ruxsat berish vakolati yo\'q.']);

            throw new AuthorizationException;
        }

        $missing = $this->missingPreconditions($order, $target, $reason);
        if ($missing !== []) {
            if (in_array($target, [DismantlingOrderStatus::Approved, DismantlingOrderStatus::InProgress, DismantlingOrderStatus::Completed, DismantlingOrderStatus::LeftInPlace], true)) {
                $this->flagAttempt($order, $user, $target, $missing);
            }

            throw new BusinessRuleException(
                sprintf("'%s' holatiga o'tish uchun shartlar bajarilmagan.", $target->label()),
                ['status' => $missing],
                'preconditions_not_met',
            );
        }

        DB::transaction(function () use ($order, $from, $target, $user, $reason): void {
            $changes = ['status' => $target, 'updated_by' => $user->id];

            if ($target === DismantlingOrderStatus::InProgress && $order->actual_start === null) {
                $changes['actual_start'] = now()->toDateString();
            }
            if (in_array($target, [DismantlingOrderStatus::Completed, DismantlingOrderStatus::LeftInPlace], true)) {
                $changes['actual_end'] = now()->toDateString();
            }
            if ($target === DismantlingOrderStatus::Suspended) {
                $changes['suspension_reason'] = $reason;
            }

            $order->update($changes);
            $this->applySegmentStatus($order, $target);
            $this->event($order, DismantlingEventType::StatusChange, $user, [
                'from_status' => $from, 'to_status' => $target, 'description' => $reason,
            ]);
            $this->audit->log('status_changed', $order, ['status' => $from->value], ['status' => $target->value], $reason);
        });

        if ($target === DismantlingOrderStatus::Completed) {
            $this->checkCompletedLength($order);
        }

        return $order->refresh();
    }

    /** @param array<string, mixed> $data */
    public function recordApproval(DismantlingOrder $order, array $data, User $user): Approval
    {
        $type = ApprovalType::from($data['type']);

        if (! $user->can(self::APPROVAL_PERMISSIONS[$type->value])) {
            throw new AuthorizationException;
        }
        if ($order->status->isTerminal()) {
            throw new BusinessRuleException("Yakunlangan topshiriqqa kelishuv qo'shib bo'lmaydi.", rule: 'invalid_status');
        }
        if (! empty($data['document_id'])) {
            $belongs = Document::query()->whereKey($data['document_id'])
                ->where('documentable_type', $order->getMorphClass())
                ->where('documentable_id', $order->id)
                ->whereNull('voided_at')
                ->exists();
            if (! $belongs) {
                throw ValidationException::withMessages(['document_id' => ['Hujjat ushbu topshiriqqa biriktirilmagan.']]);
            }
        }

        $approval = $order->approvals()->create([
            ...Arr::only($data, ['type', 'decision', 'reference_number', 'reference_date', 'external_party', 'comment', 'document_id']),
            'decided_by' => $user->id,
            'decided_at' => now(),
        ]);
        $this->audit->log('approval_recorded', $order, null, [
            'approval_id' => $approval->id, 'type' => $type->value, 'decision' => $approval->decision->value,
        ], $approval->comment);

        return $approval;
    }

    public function revokeApproval(Approval $approval, string $reason, User $user): Approval
    {
        if (! $user->can(self::APPROVAL_PERMISSIONS[$approval->type->value]) || $approval->revoked_at !== null) {
            throw new AuthorizationException;
        }

        $approval->update(['revoked_at' => now(), 'revoked_by' => $user->id, 'revoke_reason' => $reason]);
        $order = $approval->approvable;
        $this->audit->log('approval_revoked', $order, null, ['approval_id' => $approval->id, 'type' => $approval->type->value], $reason);

        if ($order instanceof DismantlingOrder && in_array($order->status, [DismantlingOrderStatus::Approved, DismantlingOrderStatus::InProgress, DismantlingOrderStatus::PartiallyCompleted], true)) {
            $this->alerts->raise(
                AlertType::UnauthorizedStatusChange,
                sprintf("%s: '%s' bekor qilindi, ammo topshiriq '%s' holatida. Ishni davom ettirish asosini tekshirish talab qilinadi.", $order->number, $approval->type->label(), $order->status->label()),
                $order,
                AlertSeverity::Critical,
                ['approval_id' => $approval->id],
                fingerprintSuffix: 'revoked:'.$approval->id,
            );
        }

        return $approval;
    }

    /** @param array<string, mixed> $data */
    public function recordEvent(DismantlingOrder $order, array $data, User $user): DismantlingEvent
    {
        $type = DismantlingEventType::from($data['type']);

        if ($type === DismantlingEventType::StatusChange) {
            throw ValidationException::withMessages(['type' => ["Holat o'zgarishi alohida amal orqali bajariladi."]]);
        }

        if ($type === DismantlingEventType::Progress) {
            if (! $order->status->acceptsProgress()) {
                throw new BusinessRuleException('Bajarilgan ish faqat "Jarayonda" yoki "Qisman bajarilgan" holatida kiritiladi.', rule: 'invalid_status');
            }
            $data = $this->resolveProgressCable($order, $data);
        }

        $event = DB::transaction(function () use ($order, $type, $data, $user): DismantlingEvent {
            $event = $this->event($order, $type, $user, Arr::only($data, ['occurred_at', 'cable_segment_id', 'parallel_cable_instance_id', 'extracted_length_m', 'description']));

            if ($type === DismantlingEventType::Progress) {
                $order->update([
                    'actual_length_m' => Decimal::sum($order->events()->where('type', DismantlingEventType::Progress->value)->pluck('extracted_length_m')),
                    'updated_by' => $user->id,
                ]);
                // Proportional expense shares follow the dismantled cable metres
                $this->expenses->reallocateOrder($order);
            }

            return $event;
        });

        if ($type === DismantlingEventType::Progress) {
            $order->refresh();
            if (Decimal::of($order->actual_length_m)->isGreaterThan(Decimal::of($order->planned_length_m))
                && Decimal::exceedsTolerance($order->planned_length_m, $order->actual_length_m, (float) config('aloqa.tolerance.length_m'), (float) config('aloqa.tolerance.length_percent'))) {
                $this->alerts->raise(
                    AlertType::LengthDiscrepancy,
                    sprintf('%s: amalda chiqarilgan uzunlik (%s) rejalashtirilgan (%s) dan ortiq. Tekshirish talab qilinadi.', $order->number, Format::metres($order->actual_length_m), Format::metres($order->planned_length_m)),
                    $order,
                    data: ['planned_length_m' => $order->planned_length_m, 'actual_length_m' => $order->actual_length_m],
                    fingerprintSuffix: 'progress',
                );
            }
            // Extracted cable and a part recorded as stolen must not overlap on one segment
            if ($event->cable_segment_id !== null) {
                $this->incidents->checkSegmentBalance($event->segment);
            }
            if ($event->parallel_cable_instance_id !== null) {
                $this->checkCableExtraction($event->cable);
            }
        }

        return $event;
    }

    /**
     * Masses actually recovered according to the dismantling act. Stored separately from the
     * theoretical figure; a correction of earlier values needs a reason and stays in the audit log.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordActMasses(DismantlingOrder $order, array $data, User $user): DismantlingOrder
    {
        $allowed = [DismantlingOrderStatus::InProgress, DismantlingOrderStatus::PartiallyCompleted, DismantlingOrderStatus::Completed];
        if (! in_array($order->status, $allowed, true)) {
            throw new BusinessRuleException('Dalolatnoma massasi faqat bajarilayotgan yoki bajarilgan topshiriq uchun kiritiladi.', rule: 'invalid_status');
        }

        $document = Document::query()->whereKey($data['document_id'])
            ->where('documentable_type', $order->getMorphClass())
            ->where('documentable_id', $order->id)
            ->where('type', DocumentType::DismantlingAct->value)
            ->whereNull('voided_at')
            ->first();
        if ($document === null) {
            throw ValidationException::withMessages(['document_id' => ['Ushbu topshiriqqa biriktirilgan demontaj dalolatnomasini tanlang.']]);
        }

        $isCorrection = $order->act_masses_recorded_at !== null;
        if ($isCorrection && blank($data['reason'] ?? null)) {
            throw ValidationException::withMessages(['reason' => ['Avval kiritilgan miqdorni tuzatish uchun sabab kiritilishi shart.']]);
        }

        $old = $this->actSnapshot($order);
        DB::transaction(function () use ($order, $data, $user, $document, $old, $isCorrection): void {
            // The act is restated as a whole: every material it names, in the material's own unit
            $types = MaterialType::query()->whereIn('id', collect($data['items'])->pluck('material_type_id'))->get()->keyBy('id');
            $order->actMaterials()->delete();
            foreach ($data['items'] as $item) {
                $order->actMaterials()->create([
                    'material_type_id' => $item['material_type_id'],
                    'quantity' => $item['quantity'],
                    'unit' => $types[$item['material_type_id']]->unit,
                ]);
            }
            $order->forceFill([
                'act_masses_document_id' => $document->id,
                'act_masses_recorded_by' => $user->id,
                'act_masses_recorded_at' => now(),
                'updated_by' => $user->id,
            ])->saveQuietly();

            $this->audit->log(
                $isCorrection ? 'act_masses_corrected' : 'act_masses_recorded',
                $order,
                $isCorrection ? $old : null,
                [...$this->actSnapshot($order), 'act_masses_document_id' => $document->id],
                $data['reason'] ?? null,
            );
            app(MetalMassCalculator::class)->snapshotOrder($order, MetalCalculationTrigger::ActRecorded, $user);
        });

        $this->checkMetalBalance($order->refresh());

        return $order;
    }

    /** Raises a review alert for every material whose act / warehouse quantity differs beyond the tolerance. */
    public function checkMetalBalance(DismantlingOrder $order): void
    {
        $balance = app(MetalMassCalculator::class)->orderBalance($order);

        foreach ($balance['materials'] as $code => $row) {
            foreach (['act_vs_theoretical' => ['act', 'theoretical', 'dalolatnoma', 'nazariy'], 'warehouse_vs_act' => ['warehouse', 'act', 'ombor', 'dalolatnoma']] as $key => [$a, $b, $labelA, $labelB]) {
                if ($row[$key]['exceeds'] !== true) {
                    continue;
                }
                $unit = $row['unit'];
                $this->alerts->raise(
                    AlertType::MetalDiscrepancy,
                    sprintf(
                        "%s, %s: %s bo'yicha %s %s, %s bo'yicha %s %s (farq %s %s, %s%%). Tekshirish talab qilinadi.",
                        $order->number, $row['name'], $labelA, Format::number($row[$a], 3), $unit, $labelB, Format::number($row[$b], 3), $unit,
                        Format::number($row[$key]['value'], 3), $unit, $row[$key]['percent'] === null ? '—' : Format::number($row[$key]['percent'], 2),
                    ),
                    $order,
                    data: ['material' => $code, 'unit' => $unit, 'comparison' => $key, ...$row[$key]],
                    fingerprintSuffix: $code.':'.$key,
                );
            }
        }
    }

    /** @return array<string, string> material code => quantity in the act */
    private function actSnapshot(DismantlingOrder $order): array
    {
        return $order->actMaterials()->with('materialType:id,code')->get()
            ->mapWithKeys(fn ($m) => [$m->materialType->code => (string) $m->quantity])->all();
    }

    /**
     * Preconditions for entering $target. Returns human-readable missing items.
     *
     * @return list<string>
     */
    public function missingPreconditions(DismantlingOrder $order, DismantlingOrderStatus $target, ?string $reason = null): array
    {
        $missing = [];
        $needsReason = [
            DismantlingOrderStatus::Suspended, DismantlingOrderStatus::Cancelled, DismantlingOrderStatus::LeaveInPlacePending,
        ];

        if (in_array($target, $needsReason, true) && blank($reason)) {
            $missing[] = 'Sabab (izoh) kiritilishi shart.';
        }

        if ($target === DismantlingOrderStatus::PendingAgreement) {
            $notInspected = $order->segments()->where('inspection_status', '!=', SegmentInspectionStatus::Inspected->value)->pluck('code');
            if ($notInspected->isNotEmpty()) {
                $missing[] = 'Uchastkalar tasdiqlangan inventarizatsiyadan o\'tmagan: '.$notInspected->join(', ');
            }
        }

        $needsAgreements = $target === DismantlingOrderStatus::Approved
            || ($target === DismantlingOrderStatus::InProgress && $order->status === DismantlingOrderStatus::Suspended);

        if ($needsAgreements) {
            foreach ($this->requiredApprovals($order) as $type) {
                if (! $order->hasValidApproval($type)) {
                    $missing[] = "Tasdiqlangan \"{$type->label()}\" mavjud emas.";
                }
            }
            if (! $order->hasActiveDocument(DocumentType::WorkPermit->value)) {
                $missing[] = 'Ishga ruxsat hujjati (naryad-dopusk) biriktirilmagan.';
            }
        }

        if ($target === DismantlingOrderStatus::Completed) {
            if (Decimal::of($order->actual_length_m)->isZero()) {
                $missing[] = 'Amalda chiqarilgan uzunlik kiritilmagan.';
            }
            if (! $order->hasActiveDocument(DocumentType::DismantlingAct->value)) {
                $missing[] = 'Demontaj dalolatnomasi biriktirilmagan.';
            }
        }

        if ($target === DismantlingOrderStatus::LeftInPlace) {
            if (! $order->hasValidApproval(ApprovalType::LeaveInPlaceDecision)) {
                $missing[] = "Tasdiqlangan \"Joyida qoldirish to'g'risidagi qaror\" mavjud emas.";
            }
            if (! $order->hasActiveDocument(DocumentType::LeaveInPlaceDecision->value)) {
                $missing[] = 'Joyida qoldirish qarori va asosi hujjati biriktirilmagan.';
            }
        }

        return $missing;
    }

    /** @return list<ApprovalType> */
    public function requiredApprovals(DismantlingOrder $order): array
    {
        $required = [ApprovalType::SafetyAgreement, ApprovalType::OperationAgreement];
        if ($order->is_complex) {
            $required[] = ApprovalType::SpecialistReview;
        }

        return $required;
    }

    /**
     * Segments and the cables of each to remove. Without cable_ids every cable still in the ground is taken;
     * a parallel cable left out stays where it is.
     *
     * @param  list<array{id: int, planned_length_m?: string|float|null, cable_ids?: list<int>|null}>  $input
     * @return Collection<int, array{segment: CableSegment, cables: Collection<int, ParallelCableInstance>, planned_length_m: string}>
     */
    private function resolveSegments(CableLine $line, array $input): Collection
    {
        $byId = collect($input)->keyBy(fn ($row) => (int) $row['id']);
        $segments = $line->segments()->with('cables')->whereIn('id', $byId->keys())->get();

        if ($segments->count() !== $byId->count()) {
            throw ValidationException::withMessages(['segments' => ['Uchastkalar tanlangan liniyaga tegishli bo\'lishi kerak.']]);
        }

        $finished = fn (ParallelCableInstance $c) => in_array($c->dismantling_status, [DismantlingStatus::Completed, DismantlingStatus::LeftInPlace], true);

        return $segments->map(function (CableSegment $segment) use ($byId, $finished): array {
            $row = $byId[$segment->id];
            $requested = isset($row['cable_ids']) ? array_map('intval', (array) $row['cable_ids']) : null;

            if ($requested === null) {
                $cables = $segment->cables->reject($finished)->values();
            } else {
                $cables = $segment->cables->whereIn('id', $requested)->values();
                if ($cables->count() !== count(array_unique($requested))) {
                    throw ValidationException::withMessages(['segments' => ["{$segment->code}: tanlangan kabel ushbu uchastkaga tegishli emas."]]);
                }
                if ($cables->contains($finished)) {
                    throw ValidationException::withMessages(['segments' => ["{$segment->code}: demontaji yakunlangan kabelni qayta kiritib bo\'lmaydi."]]);
                }
            }

            if ($cables->isEmpty()) {
                throw ValidationException::withMessages(['segments' => ["Demontaji yakunlangan uchastka: {$segment->code}"]]);
            }

            // Planned cable metres: what is left of each chosen cable (historical dismantling and documented losses
            // are not planned again); the route per cable when a length is unknown; or the value given explicitly
            $remaining = app(CableBalanceService::class)->forCables($cables->each(fn ($c) => $c->setRelation('segment', $segment)));
            $left = collect($remaining)->pluck('remaining_m');

            return [
                'segment' => $segment,
                'cables' => $cables,
                'planned_length_m' => (string) ($row['planned_length_m']
                    ?? ($left->contains(null) ? $this->lengths->forCables($segment, $cables->count()) : Decimal::sum($left))
                    ?? '0'),
            ];
        })->values();
    }

    /** One cable may belong to only one active order (its parallel neighbour may be in another). */
    private function assertNoDuplicates(Collection $segments, ?int $exceptOrderId = null): void
    {
        $ids = $segments->flatMap(fn ($row) => $row['cables']->pluck('id'));

        $conflicts = DismantlingOrder::query()
            ->active()
            ->when($exceptOrderId, fn ($q) => $q->whereKeyNot($exceptOrderId))
            ->whereHas('cables', fn ($q) => $q->whereIn('parallel_cable_instances.id', $ids))
            ->with(['cables' => fn ($q) => $q->whereIn('parallel_cable_instances.id', $ids), 'cables.segment:id,code'])
            ->get();

        if ($conflicts->isEmpty()) {
            return;
        }

        $details = $conflicts->map(fn (DismantlingOrder $o) => $o->number.': '.$o->cables->map(fn ($c) => $c->segment->code.' '.$c->displayName())->join(', '))->join('; ');
        $segmentIds = $conflicts->flatMap->cables->pluck('cable_segment_id')->unique();

        foreach ($segments->pluck('segment')->whereIn('id', $segmentIds) as $segment) {
            $this->alerts->raise(
                AlertType::DuplicateDismantlingOrder,
                "{$segment->code}: kabel uchun takroriy demontaj topshirig'i yaratishga urinish qayd etildi ({$details}).",
                $segment,
                data: ['active_orders' => $conflicts->pluck('number')],
            );
        }

        throw ValidationException::withMessages(['segments' => ["Kabellar boshqa faol demontaj topshirig'iga kiritilgan: {$details}"]]);
    }

    /** @param Collection<int, array{segment: CableSegment, cables: Collection<int, ParallelCableInstance>, planned_length_m: string}> $segments */
    private function syncSegments(DismantlingOrder $order, Collection $segments): void
    {
        $previousCables = $order->cables()->get();

        $order->segments()->sync($segments->mapWithKeys(fn ($row) => [
            $row['segment']->id => ['planned_length_m' => $row['planned_length_m']],
        ])->all());
        $cableIds = $segments->flatMap(fn ($row) => $row['cables']->pluck('id'))->all();
        $order->cables()->sync($cableIds);

        $order->update([
            'planned_length_m' => Decimal::sum($segments->pluck('planned_length_m')),
            'is_complex' => $segments->contains(fn ($row) => $row['segment']->isComplex()),
        ]);

        // Cables taken out of the order go back to "not planned"
        foreach ($previousCables->whereNotIn('id', $cableIds) as $removed) {
            $removed->update(['dismantling_status' => DismantlingStatus::NotPlanned]);
            $this->aggregator->refreshSegment($removed->segment);
        }

        $this->applySegmentStatus($order, $order->status);
    }

    /** The order's status goes to its cables; each segment then follows its cables. */
    private function applySegmentStatus(DismantlingOrder $order, DismantlingOrderStatus $status): void
    {
        $cables = $order->cables()->with('segment')->get();
        foreach ($cables as $cable) {
            $cable->update(['dismantling_status' => $status->segmentStatus()]);
        }
        foreach ($cables->pluck('segment')->unique('id') as $segment) {
            $this->aggregator->refreshSegment($segment);
        }

        $this->aggregator->refresh($order->cableLine()->first());
    }

    /** @param array<string, mixed> $attributes */
    private function event(DismantlingOrder $order, DismantlingEventType $type, User $user, array $attributes): DismantlingEvent
    {
        return $order->events()->create([
            'type' => $type,
            'occurred_at' => $attributes['occurred_at'] ?? now(),
            'user_id' => $user->id,
            ...Arr::except($attributes, ['occurred_at']),
        ]);
    }

    /** @param list<string> $missing */
    private function flagAttempt(DismantlingOrder $order, User $user, DismantlingOrderStatus $target, array $missing): void
    {
        $this->alerts->raise(
            AlertType::UnauthorizedStatusChange,
            sprintf("%s: '%s' holatiga shartlarsiz o'tishga urinish qayd etildi. %s", $order->number, $target->label(), implode(' ', $missing)),
            $order,
            $target === DismantlingOrderStatus::Approved ? AlertSeverity::Critical : AlertSeverity::Warning,
            ['target' => $target->value, 'missing' => $missing, 'user_id' => $user->id],
            fingerprintSuffix: $target->value,
        );
    }

    /**
     * Progress is recorded per cable. A segment with one cable in the order needs no choice; with several
     * the cable must be named, so removing one parallel cable is never booked against the other.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveProgressCable(DismantlingOrder $order, array $data): array
    {
        $cableId = $data['parallel_cable_instance_id'] ?? null;
        $segmentId = $data['cable_segment_id'] ?? null;

        if ($cableId !== null) {
            $cable = $order->cables()->whereKey($cableId)->first();
            if ($cable === null || ($segmentId !== null && (int) $segmentId !== $cable->cable_segment_id)) {
                throw ValidationException::withMessages(['parallel_cable_instance_id' => ['Kabel ushbu topshiriqqa kiritilmagan.']]);
            }

            return [...$data, 'cable_segment_id' => $cable->cable_segment_id];
        }

        if ($segmentId === null) {
            return $data;
        }
        if (! $order->segments()->whereKey($segmentId)->exists()) {
            throw ValidationException::withMessages(['cable_segment_id' => ['Uchastka ushbu topshiriqqa kiritilmagan.']]);
        }

        $cables = $order->cables()->where('cable_segment_id', $segmentId)->get();
        if ($cables->count() > 1) {
            throw ValidationException::withMessages(['parallel_cable_instance_id' => ['Uchastkada bir nechta parallel kabel bor — qaysi kabeldan chiqarilganini tanlang.']]);
        }

        return [...$data, 'parallel_cable_instance_id' => $cables->first()?->id];
    }

    /** More taken out of one cable than its route length is flagged — the rest must belong to another cable. */
    /**
     * The cable cannot give more than it has: extracted now + historical dismantling + recorded losses
     * above its recorded length means something is counted twice or belongs to the other cable.
     */
    private function checkCableExtraction(ParallelCableInstance $cable): void
    {
        $row = app(CableBalanceService::class)->forCables(collect([$cable->loadMissing('segment')]))[$cable->id];
        if ($row['baseline_m'] === null) {
            return;
        }
        $taken = Decimal::sum([$row['platform_m'], $row['historical_m'], $row['other_m'], $row['theft_m']]);

        if (Decimal::of($row['overrun_m'])->isPositive()
            && Decimal::exceedsTolerance($row['baseline_m'], $taken, (float) config('aloqa.tolerance.length_m'), (float) config('aloqa.tolerance.length_percent'))) {
            $this->alerts->raise(
                AlertType::LengthDiscrepancy,
                sprintf(
                    "%s, %s: chiqarilgan (%s), avval tarixiy demontaj qilingan (%s) va yo'qotilgan (%s) jami kabel uzunligidan (%s) ortiq. Boshqa parallel kabelga tegishli qism yoki takroriy hisob bo'lishi mumkin — tekshirish talab qilinadi.",
                    $cable->segment->code, $cable->displayName(), Format::metres($row['platform_m']), Format::metres(Decimal::sum([$row['historical_m'], $row['other_m']])),
                    Format::metres($row['theft_m']), Format::metres($row['baseline_m']),
                ),
                $cable,
                data: ['route_length_m' => $row['baseline_m'], 'extracted_length_m' => $row['platform_m'], 'historical_m' => $row['historical_m'], 'theft_m' => $row['theft_m']],
                organizationId: $cable->segment->organization_id,
                fingerprintSuffix: 'cable_progress',
            );
        }
    }

    private function checkCompletedLength(DismantlingOrder $order): void
    {
        // Cable metres of the cables in the order (a parallel cable left in the ground is not expected out)
        // Expected: what each cable had before this order (recorded − historical − losses − other orders)
        $cables = $order->cables()->with('segment')->get();
        $rows = app(CableBalanceService::class)->forCables($cables);
        $own = $order->events()->where('type', DismantlingEventType::Progress->value)->whereNotNull('parallel_cable_instance_id')
            ->get(['parallel_cable_instance_id', 'extracted_length_m'])->groupBy('parallel_cable_instance_id');
        $book = Decimal::sum($cables->map(function ($c) use ($rows, $own) {
            $r = $rows[$c->id];
            if ($r['baseline_m'] === null) {
                return '0';
            }
            $before = Decimal::diff(Decimal::diff($r['baseline_m'], Decimal::sum([$r['historical_m'], $r['other_m'], $r['theft_m'], $r['platform_m']])), '0');

            return Decimal::sum([$before, Decimal::sum(($own[$c->id] ?? collect())->pluck('extracted_length_m'))]);
        }));

        if (Decimal::exceedsTolerance($book, $order->actual_length_m, (float) config('aloqa.tolerance.length_m'), (float) config('aloqa.tolerance.length_percent'))) {
            $this->alerts->raise(
                AlertType::LengthDiscrepancy,
                sprintf('%s: hisobdagi uzunlik %s, amalda chiqarilgan %s (farq %s). Tekshirish talab qilinadi.', $order->number, Format::metres($book), Format::metres($order->actual_length_m), Format::metres(Decimal::diff($order->actual_length_m, $book))),
                $order,
                data: ['book_length_m' => $book, 'actual_length_m' => $order->actual_length_m],
                fingerprintSuffix: 'completed',
            );
        }
    }
}

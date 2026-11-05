<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertType;
use App\Enums\DismantlingEventType;
use App\Enums\DismantlingOrderStatus;
use App\Enums\DocumentType;
use App\Enums\GeometrySource;
use App\Enums\IncidentReviewDecision;
use App\Enums\IncidentStatus;
use App\Enums\IncidentVerificationStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\CableIncident;
use App\Models\CableSegment;
use App\Models\DismantlingEvent;
use App\Models\User;
use App\Support\Decimal;
use App\Support\Format;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stolen / missing cable parts. The system never decides that a theft happened:
 * a record starts as a shortage or a suspicion and becomes a confirmed theft only
 * through verification by another authorised person, backed by a document.
 * The part is counted on its own — never as dismantled or received material,
 * and never twice on the same segment.
 */
final class IncidentService
{
    private const EDITABLE = ['status', 'detected_on', 'start_point', 'end_point', 'length_m', 'description', 'responsible_user_id', 'parallel_cable_instance_id'];

    public function __construct(
        private readonly SequenceService $sequences,
        private readonly GeometryService $geometry,
        private readonly AlertService $alerts,
        private readonly AuditLogger $audit,
        private readonly CableLengthService $lengths,
    ) {}

    /** @param array<string, mixed> $data validated data */
    public function create(array $data, User $user): CableIncident
    {
        $segment = CableSegment::query()->with('cableLine')->findOrFail($data['cable_segment_id']);
        $this->guardStatus($data['status'], null, $segment->cableLine->organization_id);
        $this->assertCable($segment, $data['parallel_cable_instance_id'] ?? null);
        $this->assertLengthFits($segment, (string) $data['length_m'], $data['parallel_cable_instance_id'] ?? null);
        $geometry = $this->geometryAttributes($data, $segment);

        $incident = DB::transaction(fn (): CableIncident => CableIncident::query()->create([
            ...Arr::only($data, self::EDITABLE),
            ...$geometry,
            'number' => $this->sequences->next('HD', 4),
            'organization_id' => $segment->cableLine->organization_id,
            'cable_line_id' => $segment->cable_line_id,
            'cable_segment_id' => $segment->id,
            'cable_type_id' => $segment->cableLine->cable_type_id,
            'verification_status' => IncidentVerificationStatus::Pending,
            'responsible_user_id' => $data['responsible_user_id'] ?? $user->id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]));

        $this->checkSegmentBalance($segment);

        return $incident;
    }

    /** @param array<string, mixed> $data validated data */
    public function update(CableIncident $incident, array $data, User $user): CableIncident
    {
        if (! $incident->isEditable()) {
            throw new BusinessRuleException("Tekshiruvdan o'tgan hodisani tahrirlab bo'lmaydi.", rule: 'invalid_status');
        }
        if (isset($data['status'])) {
            $this->guardStatus($data['status'], $incident, $incident->organization_id);
        }

        $segment = isset($data['cable_segment_id'])
            ? CableSegment::query()->with('cableLine')->findOrFail($data['cable_segment_id'])
            : $incident->segment;
        $cableId = array_key_exists('parallel_cable_instance_id', $data) ? $data['parallel_cable_instance_id'] : $incident->parallel_cable_instance_id;
        $this->assertCable($segment, $cableId);
        $this->assertLengthFits($segment, (string) ($data['length_m'] ?? $incident->length_m), $cableId, $incident->id);
        $geometry = $this->geometryAttributes($data, $segment, $incident);

        DB::transaction(function () use ($incident, $data, $segment, $geometry, $user): void {
            $incident->fill([
                ...Arr::only($data, self::EDITABLE),
                ...$geometry,
                'cable_segment_id' => $segment->id,
                'updated_by' => $user->id,
            ]);
            // Corrections after a return go back to the verifier
            if ($incident->verification_status === IncidentVerificationStatus::Returned) {
                $incident->verification_status = IncidentVerificationStatus::Pending;
            }
            $incident->save();
        });

        $this->checkSegmentBalance($segment);

        return $incident->refresh();
    }

    /**
     * Verification by another authorised person: confirm (needs a supporting document),
     * dismiss, or return for corrections. Every decision is kept with its reason.
     */
    public function review(CableIncident $incident, IncidentReviewDecision $decision, string $comment, User $user): CableIncident
    {
        if (in_array($user->id, [$incident->created_by, $incident->responsible_user_id], true)) {
            $this->alerts->raise(
                AlertType::SegregationOfDuties,
                sprintf("%s: hodisani qayd etgan yoki unga mas'ul foydalanuvchi (%s) uni o'zi tekshirishga urindi.", $incident->number, $user->name),
                $incident,
                data: ['user_id' => $user->id, 'action' => 'incident_review'],
                fingerprintSuffix: 'user:'.$user->id,
            );

            throw new BusinessRuleException("Hodisani qayd etgan yoki unga mas'ul shaxs uni o'zi tekshira olmaydi — boshqa vakolatli foydalanuvchi tekshirishi kerak.", rule: 'segregation_of_duties');
        }

        $before = $incident->status;
        [$status, $verification] = match ($decision) {
            IncidentReviewDecision::Confirm => [IncidentStatus::Confirmed, IncidentVerificationStatus::Verified],
            IncidentReviewDecision::Dismiss => [IncidentStatus::Dismissed, IncidentVerificationStatus::Verified],
            IncidentReviewDecision::Return => [$before, IncidentVerificationStatus::Returned],
        };

        if ($decision !== IncidentReviewDecision::Dismiss && ! $incident->isEditable()) {
            throw new BusinessRuleException("Hodisa allaqachon tekshirilgan: {$before->label()}.", rule: 'invalid_status');
        }
        if ($before === IncidentStatus::Dismissed) {
            throw new BusinessRuleException("Hodisa allaqachon yopilgan: {$before->label()}.", rule: 'invalid_status');
        }
        if ($decision === IncidentReviewDecision::Confirm && ! $incident->basisDocuments()->exists()) {
            $types = implode(', ', array_map(fn (DocumentType $t) => $t->label(), DocumentType::incidentBasis()));

            throw new BusinessRuleException(
                "O'g'irlikni tasdiqlash uchun kamida bitta asoslovchi hujjat ilova qilinishi kerak: {$types}.",
                ['documents' => ['Asoslovchi hujjat ilova qilinmagan.']],
                rule: 'basis_document_missing',
            );
        }

        return DB::transaction(function () use ($incident, $decision, $comment, $user, $before, $status, $verification): CableIncident {
            $incident->reviews()->create([
                'decision' => $decision,
                'status_before' => $before,
                'status_after' => $status,
                'comment' => $comment,
                'decided_by' => $user->id,
                'decided_at' => now(),
            ]);

            $final = $decision !== IncidentReviewDecision::Return;
            $incident->update([
                'status' => $status,
                'verification_status' => $verification,
                'verified_by' => $final ? $user->id : $incident->verified_by,
                'verified_at' => $final ? now() : $incident->verified_at,
                'updated_by' => $user->id,
            ]);
            $this->audit->log('incident_reviewed', $incident, ['status' => $before->value], ['status' => $status->value, 'decision' => $decision->value], $comment);

            return $incident;
        });
    }

    /**
     * A segment's dismantled length plus the length recorded as stolen / missing may not exceed
     * the segment itself — otherwise part of it is counted twice. Raised as a check, not an accusation.
     */
    public function checkSegmentBalance(CableSegment $segment): void
    {
        // Cable metres: two parallel cables of 1 000 m route hold 2 000 m
        $book = $this->lengths->physical($segment);
        if ($book === null) {
            return;
        }

        $missing = (string) (CableIncident::query()->active()->where('cable_segment_id', $segment->id)->sum('length_m') ?: '0');
        $extracted = (string) (DismantlingEvent::query()
            ->where('cable_segment_id', $segment->id)
            ->where('type', DismantlingEventType::Progress->value)
            ->whereHas('order', fn ($q) => $q->where('status', '!=', DismantlingOrderStatus::Cancelled->value))
            ->sum('extracted_length_m') ?: '0');

        if (Decimal::of($missing)->isZero() || Decimal::of($extracted)->isZero()) {
            return;
        }

        $total = Decimal::sum([$missing, $extracted]);
        if (Decimal::of($total)->isGreaterThan(Decimal::of($book))
            && Decimal::exceedsTolerance($book, $total, (float) config('aloqa.tolerance.length_m'), (float) config('aloqa.tolerance.length_percent'))) {
            $this->alerts->raise(
                AlertType::QuantityMixing,
                sprintf(
                    "%s: demontaj qilingan (%s) va o'g'irlangan/kamomad deb qayd etilgan (%s) uzunliklar yig'indisi uchastka uzunligidan (%s) oshadi. Bir qism ikki marta hisoblanmaganini tekshiring.",
                    $segment->code, Format::metres($extracted), Format::metres($missing), Format::metres($book),
                ),
                $segment,
                data: ['book_length_m' => $book, 'extracted_length_m' => $extracted, 'incident_length_m' => $missing],
                fingerprintSuffix: 'incident_balance',
            );
        }
    }

    /** Statuses beyond shortage / suspicion come only from verification; an attempt is recorded. */
    private function guardStatus(string $status, ?CableIncident $incident, int $organizationId): void
    {
        if (in_array(IncidentStatus::tryFrom($status), IncidentStatus::registrable(), true)) {
            return;
        }

        $this->alerts->raise(
            AlertType::UnauthorizedStatusChange,
            sprintf('%s: "%s" holatini tekshiruvsiz o\'rnatishga urinish.', $incident?->number ?? 'Yangi hodisa', IncidentStatus::tryFrom($status)?->label() ?? $status),
            $incident,
            data: ['status' => $status, 'action' => 'incident_status'],
            organizationId: $organizationId,
            fingerprintSuffix: 'status:'.$status,
        );

        throw ValidationException::withMessages([
            'status' => ["Hodisa faqat \"kamomad\" yoki \"gumon\" sifatida qayd etiladi. O'g'irlikni tasdiqlash yoki rad etish faqat tekshiruv orqali bajariladi."],
        ]);
    }

    /** A named cable must be one of the segment's parallel cables. */
    private function assertCable(CableSegment $segment, mixed $cableId): void
    {
        if ($cableId !== null && ! $segment->cables()->whereKey($cableId)->exists()) {
            throw ValidationException::withMessages(['parallel_cable_instance_id' => ['Kabel tanlangan uchastkaga tegishli emas.']]);
        }
    }

    /**
     * The recorded length must fit into what is left after the other open records: of the named cable
     * (its route length), otherwise of the segment's cable metres.
     */
    private function assertLengthFits(CableSegment $segment, string $length, mixed $cableId = null, ?int $exceptId = null): void
    {
        $book = $cableId !== null ? $this->lengths->perCable($segment) : $this->lengths->physical($segment);
        if ($book === null) {
            return;
        }

        $others = (string) (CableIncident::query()->active()
            ->where('cable_segment_id', $segment->id)
            ->when($cableId, fn ($q, $id) => $q->where(fn ($w) => $w->where('parallel_cable_instance_id', $id)->orWhereNull('parallel_cable_instance_id')))
            ->when($exceptId, fn ($q, $id) => $q->whereKeyNot($id))
            ->sum('length_m') ?: '0');
        $remaining = Decimal::diff($book, $others);

        if (Decimal::of($length)->isGreaterThan(Decimal::of($remaining))) {
            throw ValidationException::withMessages(['length_m' => [sprintf(
                "Uchastka uzunligi %s, unda boshqa hodisalar bo'yicha %s qayd etilgan — qo'shimcha %s dan oshmasligi kerak (bir qism ikki marta hisoblanmaydi).",
                Format::metres($book), Format::metres($others), Format::metres($remaining),
            )]]);
        }
    }

    /**
     * Geometry of the part, drawn along its segment's route (the route itself never changes).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function geometryAttributes(array $data, CableSegment $segment, ?CableIncident $incident = null): array
    {
        if (! array_key_exists('geometry', $data)) {
            // Moving to another segment invalidates a drawing made along the old one
            return $incident && $incident->cable_segment_id !== $segment->id && $incident->hasGeometry() ? $this->clearedGeometry() : [];
        }
        if ($data['geometry'] === null) {
            return $this->clearedGeometry();
        }

        $geometry = $this->geometry->normalize($data['geometry']);
        if (! $segment->hasGeometry()) {
            throw ValidationException::withMessages(['geometry' => [
                "Uchastka trassasi xaritada kiritilmagan — hodisa geometriyasini trassaga bog'lab bo'lmaydi. Avval uchastka geometriyasini kiriting.",
            ]]);
        }

        $offset = $this->geometry->maxOffsetFrom($geometry, $segment->geometry);
        $limit = (float) config('aloqa.geometry.incident_max_offset_m');
        if ($offset > $limit) {
            throw ValidationException::withMessages(['geometry' => [sprintf(
                "Geometriya uchastka trassasidan %s m gacha uzoqlashgan (ruxsat: %s m). O'g'irlangan qism asosiy trassa bo'ylab chiziladi.",
                number_format($offset, 0, ',', ' '), number_format($limit, 0, ',', ' '),
            )]]);
        }

        return [
            ...$this->geometry->derivedAttributes($geometry),
            'geometry_source' => GeometrySource::from($data['geometry_source']),
            'geometry_source_note' => $data['geometry_source_note'] ?? null,
        ];
    }

    /** @return array<string, null> */
    private function clearedGeometry(): array
    {
        return array_fill_keys(['geometry', 'geometry_length_m', 'bbox_min_lat', 'bbox_min_lng', 'bbox_max_lat', 'bbox_max_lng', 'geometry_source', 'geometry_source_note'], null);
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertType;
use App\Enums\DatePrecision;
use App\Enums\DocumentType;
use App\Enums\GeometrySource;
use App\Enums\HistoricalDismantlingKind;
use App\Enums\HistoricalDismantlingStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\HistoricalDismantling;
use App\Models\HistoricalImportBatch;
use App\Models\ParallelCableInstance;
use App\Models\User;
use App\Support\Decimal;
use App\Support\Format;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * Historical dismantling (before the platform) and other justified reductions of a cable.
 *
 * - a record concerns one parallel cable of one segment; its length is cable metres of that cable;
 * - status: documents incomplete → pending approval → approved | rejected; only approved records reduce the balance;
 * - approval needs a known length, a basis document, another person and room on the cable (nothing counted twice);
 * - overlapping spans or a repeated act on the same cable are flagged for review before approval;
 * - an approved record changes only through a revision with a reason and a document, by an approver.
 */
final class HistoricalDismantlingService
{
    /** Documents that support a historical fact. */
    public const BASIS_DOCUMENTS = [
        DocumentType::DismantlingAct, DocumentType::CompanyOrder, DocumentType::UztransgazOrder, DocumentType::WarehouseReceipt,
        DocumentType::WriteOff, DocumentType::OfficialDecision, DocumentType::CommissionProtocol,
    ];

    private const EDITABLE = [
        'kind', 'dismantled_on', 'date_precision', 'from_m', 'to_m', 'route_length_m', 'physical_length_m', 'start_point', 'end_point',
        'cable_type_id', 'executor', 'information_source', 'act_number', 'act_date', 'order_number', 'order_date', 'warehouse_document', 'notes',
    ];

    public const IMPORT_COLUMNS = [
        'reyestr_raqami', 'uchastka_kodi', 'kabel_raqami', 'turi', 'sana', 'sana_aniqligi', 'boshlanish_m', 'tugash_m',
        'trassa_m', 'kabel_m', 'boshlanish_joyi', 'tugash_joyi', 'bajaruvchi', 'manba', 'dalolatnoma_raqami', 'dalolatnoma_sanasi',
        'buyruq_raqami', 'buyruq_sanasi', 'ombor_hujjati', 'izoh',
    ];

    public function __construct(
        private readonly SequenceService $sequences,
        private readonly CableBalanceService $balance,
        private readonly CableLengthService $lengths,
        private readonly GeometryService $geometry,
        private readonly AuditLogger $audit,
        private readonly AlertService $alerts,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(array $data, User $user, ?HistoricalImportBatch $batch = null, ?int $row = null): HistoricalDismantling
    {
        [$segment, $cable] = $this->target($data);
        $values = $this->normalise($data, $segment, $cable);

        $record = DB::transaction(function () use ($values, $segment, $cable, $data, $user, $batch, $row): HistoricalDismantling {
            $record = HistoricalDismantling::query()->create([
                ...$values,
                ...$this->geometryAttributes($data, $segment),
                'number' => $this->sequences->next('TD', 5),
                'organization_id' => $segment->organization_id,
                'cable_line_id' => $segment->cable_line_id,
                'cable_segment_id' => $segment->id,
                'parallel_cable_instance_id' => $cable->id,
                'status' => HistoricalDismantlingStatus::DocumentsIncomplete,
                'import_batch_id' => $batch?->id,
                'import_row' => $row,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $this->flag($record);

            return $record;
        });
        $this->audit->log('historical_dismantling_created', $record, null, $this->snapshot($record), null, $record->organization_id);

        return $record;
    }

    /** @param array<string, mixed> $data */
    public function update(HistoricalDismantling $record, array $data, User $user): HistoricalDismantling
    {
        if ($record->isApproved() || $record->status === HistoricalDismantlingStatus::Rejected) {
            throw new BusinessRuleException("Tasdiqlangan yoki rad etilgan yozuv oddiy tahrirlanmaydi. Tasdiqlangan yozuvni o'zgartirish — sabab va hujjat bilan qayta ko'rib chiqish orqali.", rule: 'historical_locked');
        }
        $old = $this->snapshot($record);
        $this->apply($record, $data, $user);
        $this->audit->log('historical_dismantling_updated', $record, $old, $this->snapshot($record), null, $record->organization_id);

        return $record;
    }

    /** Status follows the documents while the record is open. */
    public function refreshStatus(HistoricalDismantling $record): HistoricalDismantling
    {
        if (in_array($record->status, [HistoricalDismantlingStatus::DocumentsIncomplete, HistoricalDismantlingStatus::PendingApproval], true)) {
            $record->forceFill(['status' => $this->hasBasis($record) ? HistoricalDismantlingStatus::PendingApproval : HistoricalDismantlingStatus::DocumentsIncomplete])->saveQuietly();
        }

        return $record;
    }

    public function approve(HistoricalDismantling $record, User $user, ?string $resolution = null): HistoricalDismantling
    {
        if ($record->status !== HistoricalDismantlingStatus::PendingApproval) {
            throw new BusinessRuleException($record->status === HistoricalDismantlingStatus::DocumentsIncomplete
                ? 'Avval asos hujjatini biriktiring (dalolatnoma, buyruq, ombor kirimi, hisobdan chiqarish hujjati yoki qaror).'
                : 'Bu holatdagi yozuvni tasdiqlab bo\'lmaydi.', rule: 'invalid_status');
        }
        if ($record->created_by === $user->id) {
            $this->alerts->raise(AlertType::SegregationOfDuties, sprintf("Tarixiy demontaj yozuvini kiritgan foydalanuvchi (%s) uni o'zi tasdiqlashga urindi: %s.", $user->name, $record->number), $record,
                data: ['user_id' => $user->id, 'action' => 'historical_approval'], fingerprintSuffix: 'user:'.$user->id);

            throw new BusinessRuleException("Yozuvni kiritgan shaxs uni o'zi tasdiqlay olmaydi.", rule: 'segregation_of_duties');
        }
        if ($record->physical_length_m === null) {
            throw new BusinessRuleException("Kabel uzunligi noma'lum: qoldiqqa ta'sir qilish uchun aniq uzunlik kiritilishi kerak. Taxmin bilan to'ldirmang.", rule: 'length_unknown');
        }
        $this->flag($record);
        if (! empty($record->review_flags) && blank($resolution)) {
            throw ValidationException::withMessages(['resolution' => ['Yozuv boshqa yozuv bilan ustma-ust tushadi yoki takrorlanadi: tekshiruv natijasini (nega ikki marta hisoblanmasligini) yozing.']]);
        }
        $this->assertFits($record);

        DB::transaction(function () use ($record, $user, $resolution): void {
            $record->forceFill([
                'status' => HistoricalDismantlingStatus::Approved,
                'approved_by' => $user->id,
                'approved_at' => now(),
                'review_resolution' => $resolution ?: $record->review_resolution,
                'updated_by' => $user->id,
            ])->saveQuietly();
        });
        $this->audit->log('historical_dismantling_approved', $record, ['status' => HistoricalDismantlingStatus::PendingApproval->value], ['status' => 'approved', 'physical_length_m' => (string) $record->physical_length_m], $resolution, $record->organization_id);

        return $record;
    }

    public function reject(HistoricalDismantling $record, string $reason, User $user): HistoricalDismantling
    {
        if (! in_array($record->status, [HistoricalDismantlingStatus::DocumentsIncomplete, HistoricalDismantlingStatus::PendingApproval], true)) {
            throw new BusinessRuleException('Faqat tasdiqlanmagan yozuv rad etiladi.', rule: 'invalid_status');
        }
        $from = $record->status->value;
        $record->forceFill(['status' => HistoricalDismantlingStatus::Rejected, 'rejected_by' => $user->id, 'rejected_at' => now(), 'reject_reason' => $reason, 'updated_by' => $user->id])->saveQuietly();
        $this->audit->log('historical_dismantling_rejected', $record, ['status' => $from], ['status' => 'rejected'], $reason, $record->organization_id);

        return $record;
    }

    /**
     * Change of an approved record: reason and a basis document of this record are required; the person
     * revising becomes the approver of the new values. Old values stay in the audit trail.
     *
     * @param  array<string, mixed>  $data
     */
    public function revise(HistoricalDismantling $record, array $data, string $reason, int $documentId, User $user): HistoricalDismantling
    {
        if (! $record->isApproved()) {
            throw new BusinessRuleException('Qayta ko\'rib chiqish faqat tasdiqlangan yozuv uchun.', rule: 'invalid_status');
        }
        $document = $record->documents()->whereKey($documentId)->whereNull('voided_at')->first();
        if ($document === null) {
            throw ValidationException::withMessages(['document_id' => ["O'zgarish asosi bo'lgan hujjatni avval shu yozuvga biriktiring va tanlang."]]);
        }
        $old = $this->snapshot($record);
        DB::transaction(function () use ($record, $data, $user): void {
            $this->apply($record, $data, $user);
            if ($record->physical_length_m === null) {
                throw ValidationException::withMessages(['physical_length_m' => ["Tasdiqlangan yozuvda uzunlik noma'lum bo'lishi mumkin emas."]]);
            }
            $this->assertFits($record);
            $record->forceFill(['approved_by' => $user->id, 'approved_at' => now()])->saveQuietly();
        });
        $this->audit->log('historical_dismantling_revised', $record, $old, [...$this->snapshot($record), 'document_id' => $documentId], $reason, $record->organization_id);

        return $record;
    }

    /**
     * Bulk import from the Excel template. Every row is validated on its own; nothing is approved automatically.
     * With $dryRun nothing is saved: the report shows what would happen.
     *
     * @return array{batch_id: ?int, total: int, accepted: int, rejected: int, review: int, rows: list<array<string, mixed>>}
     */
    public function import(UploadedFile $file, User $user, bool $dryRun): array
    {
        $sheet = Excel::toArray(new class implements ToArray
        {
            public function array(array $array): void {}
        }, $file)[0] ?? [];
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $sheet[0] ?? []);
        $missing = array_diff(['reyestr_raqami', 'uchastka_kodi', 'kabel_m'], $header);
        if ($missing !== []) {
            throw ValidationException::withMessages(['file' => ['Shablon ustunlari topilmadi: '.implode(', ', $missing).'. Shablonni yuklab oling.']]);
        }

        $rows = [];
        $batch = null;
        $runner = function () use ($sheet, $header, $user, $dryRun, $file, &$rows, &$batch): void {
            if (! $dryRun) {
                $batch = HistoricalImportBatch::query()->create(['organization_id' => $user->organization_id, 'original_name' => $file->getClientOriginalName(), 'created_by' => $user->id]);
            }
            $seen = [];
            foreach (array_slice($sheet, 1) as $index => $raw) {
                $line = $index + 2;
                if (collect($raw)->filter(fn ($v) => $v !== null && $v !== '')->isEmpty()) {
                    continue;
                }
                $row = array_combine($header, array_pad(array_slice($raw, 0, count($header)), count($header), null));
                try {
                    $data = $this->fromImportRow($row, $user);
                    // The same cable and span twice in one file
                    $key = implode('|', [$data['parallel_cable_instance_id'] ?? '', $data['from_m'] ?? '', $data['to_m'] ?? '', $data['act_number'] ?? '', $data['physical_length_m'] ?? '']);
                    if (isset($seen[$key])) {
                        throw ValidationException::withMessages(['row' => ["Fayldagi {$seen[$key]}-satr bilan bir xil."]]);
                    }
                    $seen[$key] = $line;

                    if ($dryRun) {
                        [$segment, $cable] = $this->target($data);
                        $this->normalise($data, $segment, $cable);
                        $flags = $this->issues(new HistoricalDismantling([...$data, 'cable_segment_id' => $segment->id, 'parallel_cable_instance_id' => $cable->id]));
                        $rows[] = ['row' => $line, 'status' => $flags === [] ? 'accepted' : 'review', 'messages' => array_column($flags, 'message'), 'record_id' => null];
                    } else {
                        $record = $this->create($data, $user, $batch, $line);
                        $rows[] = ['row' => $line, 'status' => empty($record->review_flags) ? 'accepted' : 'review', 'messages' => array_column($record->review_flags ?? [], 'message'), 'record_id' => $record->id, 'number' => $record->number];
                    }
                } catch (ValidationException $e) {
                    $rows[] = ['row' => $line, 'status' => 'rejected', 'messages' => collect($e->errors())->flatten()->values()->all(), 'record_id' => null];
                } catch (BusinessRuleException $e) {
                    $rows[] = ['row' => $line, 'status' => 'rejected', 'messages' => [$e->getMessage()], 'record_id' => null];
                }
            }
            if ($batch !== null) {
                $counts = collect($rows)->countBy('status');
                $batch->update([
                    'rows_total' => count($rows), 'rows_accepted' => $counts['accepted'] ?? 0, 'rows_rejected' => $counts['rejected'] ?? 0,
                    'rows_review' => $counts['review'] ?? 0, 'report' => $rows,
                ]);
                $this->audit->log('historical_import', $batch, null, ['file' => $batch->original_name, 'rows' => count($rows)], null, $user->organization_id);
            }
        };
        $dryRun ? $runner() : DB::transaction($runner);
        $counts = collect($rows)->countBy('status');

        return [
            'batch_id' => $batch?->id,
            'total' => count($rows),
            'accepted' => $counts['accepted'] ?? 0,
            'rejected' => $counts['rejected'] ?? 0,
            'review' => $counts['review'] ?? 0,
            'rows' => $rows,
        ];
    }

    /**
     * Overlap and duplicate findings for a record (not saved).
     *
     * @return list<array{type: string, message: string, with?: string}>
     */
    public function issues(HistoricalDismantling $record): array
    {
        $others = HistoricalDismantling::query()
            ->where('parallel_cable_instance_id', $record->parallel_cable_instance_id)
            ->where('status', '!=', HistoricalDismantlingStatus::Rejected->value)
            ->when($record->exists, fn ($q) => $q->whereKeyNot($record->id))
            ->get();
        $flags = [];
        foreach ($others as $other) {
            if ($record->from_m !== null && $record->to_m !== null && $other->from_m !== null && $other->to_m !== null
                && Decimal::of($record->from_m)->isLessThan(Decimal::of($other->to_m)) && Decimal::of($other->from_m)->isLessThan(Decimal::of($record->to_m))) {
                $flags[] = ['type' => 'overlap', 'with' => $other->number, 'message' => sprintf(
                    '%s yozuvi bilan bir kabelda oraliq ustma-ust tushadi (%s–%s m va %s–%s m).',
                    $other->number, Format::number($record->from_m), Format::number($record->to_m), Format::number($other->from_m), Format::number($other->to_m),
                )];
            } elseif (filled($record->act_number) && $record->act_number === $other->act_number
                && optional($record->act_date)->toDateString() === optional($other->act_date)->toDateString()) {
                $flags[] = ['type' => 'duplicate', 'with' => $other->number, 'message' => "{$other->number} yozuvida ham shu dalolatnoma ({$record->act_number}) ko'rsatilgan — takroriy yozuv bo'lishi mumkin."];
            }
        }

        // Approved reductions + this one above the cable's recorded length
        if ($record->physical_length_m !== null && $record->parallel_cable_instance_id) {
            $cable = ParallelCableInstance::query()->with('segment')->find($record->parallel_cable_instance_id);
            $baseline = $cable ? $this->lengths->perCable($cable->segment) : null;
            if ($baseline !== null) {
                $taken = Decimal::sum([$this->balance->appliedReductions($cable, $record->exists && $record->isApproved() ? $record->id : null), (string) $record->physical_length_m]);
                if (Decimal::of($taken)->isGreaterThan(Decimal::of($baseline))) {
                    $flags[] = ['type' => 'exceeds', 'message' => sprintf(
                        'Shu kabel bo\'yicha jami chegirma (%s) kabel uzunligidan (%s) oshadi: platformadagi demontaj yoki yo\'qotish bilan ikki marta hisoblanishi mumkin.',
                        Format::metres($taken), Format::metres($baseline),
                    )];
                }
            }
        }

        return $flags;
    }

    /** @return list<string> */
    public static function basisTypes(): array
    {
        return array_map(fn (DocumentType $t) => $t->value, self::BASIS_DOCUMENTS);
    }

    private function hasBasis(HistoricalDismantling $record): bool
    {
        return $record->documents()->whereNull('voided_at')->whereIn('type', self::basisTypes())->exists();
    }

    /** Stores current findings; a new finding raises an alert for review. */
    private function flag(HistoricalDismantling $record): void
    {
        $flags = $this->issues($record);
        $record->forceFill(['review_flags' => $flags === [] ? null : $flags])->saveQuietly();
        if ($flags !== []) {
            $this->alerts->raise(
                AlertType::OverlappingDismantling,
                "{$record->number}: ".implode(' ', array_column($flags, 'message')).' Tasdiqlashdan oldin tekshirish talab qilinadi.',
                $record,
                data: ['flags' => $flags],
                organizationId: $record->organization_id,
            );
        }
    }

    private function assertFits(HistoricalDismantling $record): void
    {
        foreach ($this->issues($record) as $issue) {
            if ($issue['type'] === 'exceeds') {
                throw new BusinessRuleException($issue['message'].' Uzunlikni tekshiring.', rule: 'exceeds_cable_length');
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function apply(HistoricalDismantling $record, array $data, User $user): void
    {
        $merged = [...$record->only([...self::EDITABLE, 'cable_segment_id', 'parallel_cable_instance_id']), ...$data];
        foreach (['dismantled_on', 'act_date', 'order_date'] as $date) {
            if ($merged[$date] instanceof Carbon) {
                $merged[$date] = $merged[$date]->toDateString();
            }
        }
        $merged['kind'] = $merged['kind'] instanceof HistoricalDismantlingKind ? $merged['kind']->value : $merged['kind'];
        $merged['date_precision'] = $merged['date_precision'] instanceof DatePrecision ? $merged['date_precision']->value : $merged['date_precision'];
        [$segment, $cable] = $this->target($merged);
        $values = $this->normalise($merged, $segment, $cable);

        DB::transaction(function () use ($record, $values, $segment, $cable, $data, $user): void {
            $record->fill([
                ...$values,
                ...$this->geometryAttributes($data, $segment),
                'organization_id' => $segment->organization_id,
                'cable_line_id' => $segment->cable_line_id,
                'cable_segment_id' => $segment->id,
                'parallel_cable_instance_id' => $cable->id,
                'updated_by' => $user->id,
            ])->save();
            $this->flag($record);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: CableSegment, 1: ParallelCableInstance}
     */
    private function target(array $data): array
    {
        $segment = CableSegment::query()->with('cables')->find($data['cable_segment_id'] ?? 0);
        if ($segment === null) {
            throw ValidationException::withMessages(['cable_segment_id' => ['Uchastkani tanlang.']]);
        }
        $cableId = $data['parallel_cable_instance_id'] ?? null;
        if ($cableId === null) {
            if ($segment->cables->count() !== 1) {
                throw ValidationException::withMessages(['parallel_cable_instance_id' => ['Uchastkada bir nechta parallel kabel bor: qaysi kabel demontaj qilinganini tanlang.']]);
            }
            $cable = $segment->cables->first();
        } else {
            $cable = $segment->cables->firstWhere('id', (int) $cableId);
            if ($cable === null) {
                throw ValidationException::withMessages(['parallel_cable_instance_id' => ['Kabel shu uchastkaga tegishli emas.']]);
            }
        }

        return [$segment, $cable->setRelation('segment', $segment)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalise(array $data, CableSegment $segment, ParallelCableInstance $cable): array
    {
        $values = Arr::only($data, self::EDITABLE);
        $values['kind'] ??= HistoricalDismantlingKind::Dismantled->value;
        $values['date_precision'] ??= ($values['dismantled_on'] ?? null) ? DatePrecision::Exact->value : DatePrecision::Unknown->value;
        if ($values['date_precision'] === DatePrecision::Unknown->value) {
            // Unknown stays unknown — no placeholder date
            $values['dismantled_on'] = null;
        } elseif (empty($values['dismantled_on'])) {
            throw ValidationException::withMessages(['dismantled_on' => ['Sanani kiriting yoki "sana noma\'lum" ni tanlang.']]);
        }

        $route = $this->lengths->route($segment);
        $from = isset($values['from_m']) && $values['from_m'] !== '' ? (string) $values['from_m'] : null;
        $to = isset($values['to_m']) && $values['to_m'] !== '' ? (string) $values['to_m'] : null;
        if (($from === null) !== ($to === null)) {
            throw ValidationException::withMessages(['to_m' => ["Oraliqning boshi va oxirini birga kiriting (yoki ikkalasini bo'sh qoldiring)."]]);
        }
        if ($from !== null) {
            if (! Decimal::of($from)->isLessThan(Decimal::of($to))) {
                throw ValidationException::withMessages(['to_m' => ['Oraliq oxiri boshidan katta bo\'lishi kerak.']]);
            }
            if ($route !== null && Decimal::of($to)->isGreaterThan(Decimal::of($route))) {
                throw ValidationException::withMessages(['to_m' => ['Oraliq uchastka trassasidan ('.Format::metres($route).') tashqariga chiqadi.']]);
            }
            $values['route_length_m'] ??= Decimal::diff($to, $from);
        }
        $values['from_m'] = $from;
        $values['to_m'] = $to;

        $perCable = $this->lengths->perCable($segment);
        if (isset($values['physical_length_m']) && $values['physical_length_m'] !== '' && $values['physical_length_m'] !== null) {
            if ($perCable !== null && Decimal::of($values['physical_length_m'])->isGreaterThan(Decimal::of($perCable))) {
                throw ValidationException::withMessages(['physical_length_m' => [sprintf("Bitta kabeldan uning uzunligidan (%s) ko'p olib bo'lmaydi. Ikkinchi kabel uchun alohida yozuv kiriting.", Format::metres($perCable))]]);
            }
        } else {
            // Unknown length stays unknown (it never reduces the balance until entered and approved)
            $values['physical_length_m'] = null;
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function geometryAttributes(array $data, CableSegment $segment): array
    {
        if (! array_key_exists('geometry', $data)) {
            return [];
        }
        if ($data['geometry'] === null) {
            return array_fill_keys(['geometry', 'geometry_length_m', 'bbox_min_lat', 'bbox_min_lng', 'bbox_max_lat', 'bbox_max_lng', 'geometry_source', 'geometry_source_note'], null);
        }
        $geometry = $this->geometry->normalize($data['geometry']);
        if ($segment->hasGeometry()) {
            $offset = $this->geometry->maxOffsetFrom($geometry, $segment->geometry);
            $limit = (float) config('aloqa.geometry.incident_max_offset_m');
            if ($offset > $limit) {
                throw ValidationException::withMessages(['geometry' => [sprintf("Geometriya uchastka trassasidan %s m uzoqlashgan (ruxsat: %s m): demontaj qilingan qism trassa bo'ylab chiziladi.", number_format($offset, 0, ',', ' '), number_format($limit, 0, ',', ' '))]]);
            }
        }

        return [
            ...$this->geometry->derivedAttributes($geometry),
            'geometry_source' => GeometrySource::from($data['geometry_source'] ?? GeometrySource::Manual->value),
            'geometry_source_note' => $data['geometry_source_note'] ?? null,
        ];
    }

    /**
     * Row of the Excel template → record data (validates formats; cable/segment resolved by codes).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function fromImportRow(array $row, User $user): array
    {
        $date = function ($value, string $field): ?string {
            if ($value === null || $value === '') {
                return null;
            }
            if (is_numeric($value)) {
                return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
            }
            foreach (['Y-m-d', 'd.m.Y', 'd/m/Y'] as $format) {
                try {
                    return Carbon::createFromFormat('!'.$format, trim((string) $value))->toDateString();
                } catch (\Throwable) {
                }
            }
            throw ValidationException::withMessages([$field => ["Sana formati noto'g'ri: {$value} (kutilgan: KK.OO.YYYY)."]]);
        };
        $line = CableLine::query()->visibleTo($user)->where('registry_number', trim((string) $row['reyestr_raqami']))->first();
        if ($line === null) {
            throw ValidationException::withMessages(['reyestr_raqami' => ["Liniya topilmadi yoki ruxsat yo'q: {$row['reyestr_raqami']}."]]);
        }
        $segment = $line->segments()->where('code', trim((string) $row['uchastka_kodi']))->first();
        if ($segment === null) {
            throw ValidationException::withMessages(['uchastka_kodi' => ["Uchastka topilmadi: {$row['uchastka_kodi']}."]]);
        }
        $cable = null;
        if (filled($row['kabel_raqami'] ?? null)) {
            $cable = $segment->cables()->where('sequence', (int) $row['kabel_raqami'])->first();
            if ($cable === null) {
                throw ValidationException::withMessages(['kabel_raqami' => ["Uchastkada {$row['kabel_raqami']}-kabel yo'q (kabellar soni: {$segment->parallel_cable_count})."]]);
            }
        }

        $data = [
            'cable_segment_id' => $segment->id,
            'parallel_cable_instance_id' => $cable?->id,
            'kind' => ($row['turi'] ?? null) === 'boshqa' ? HistoricalDismantlingKind::OtherReduction->value : HistoricalDismantlingKind::Dismantled->value,
            'dismantled_on' => $date($row['sana'] ?? null, 'sana'),
            'date_precision' => match (mb_strtolower(trim((string) ($row['sana_aniqligi'] ?? '')))) {
                'oy' => DatePrecision::Month->value,
                'yil' => DatePrecision::Year->value,
                "noma'lum", 'nomalum' => DatePrecision::Unknown->value,
                default => null,
            },
            'from_m' => $row['boshlanish_m'] ?? null,
            'to_m' => $row['tugash_m'] ?? null,
            'route_length_m' => $row['trassa_m'] ?? null,
            'physical_length_m' => $row['kabel_m'] ?? null,
            'start_point' => $row['boshlanish_joyi'] ?? null,
            'end_point' => $row['tugash_joyi'] ?? null,
            'executor' => $row['bajaruvchi'] ?? null,
            'information_source' => $row['manba'] ?? null,
            'act_number' => isset($row['dalolatnoma_raqami']) ? (string) $row['dalolatnoma_raqami'] : null,
            'act_date' => $date($row['dalolatnoma_sanasi'] ?? null, 'dalolatnoma_sanasi'),
            'order_number' => isset($row['buyruq_raqami']) ? (string) $row['buyruq_raqami'] : null,
            'order_date' => $date($row['buyruq_sanasi'] ?? null, 'buyruq_sanasi'),
            'warehouse_document' => $row['ombor_hujjati'] ?? null,
            'notes' => $row['izoh'] ?? null,
        ];
        Validator::make($data, [
            'from_m' => ['nullable', 'numeric', 'min:0'],
            'to_m' => ['nullable', 'numeric', 'min:0'],
            'route_length_m' => ['nullable', 'numeric', 'min:0'],
            'physical_length_m' => ['nullable', 'numeric', 'gt:0'],
            'kind' => [Rule::enum(HistoricalDismantlingKind::class)],
        ], [], ['physical_length_m' => 'kabel_m', 'from_m' => 'boshlanish_m', 'to_m' => 'tugash_m', 'route_length_m' => 'trassa_m'])->validate();

        return $data;
    }

    /** @return array<string, mixed> */
    private function snapshot(HistoricalDismantling $record): array
    {
        return [
            'cable' => $record->parallel_cable_instance_id,
            'kind' => $record->kind?->value,
            'dismantled_on' => $record->dismantled_on?->toDateString(),
            'date_precision' => $record->date_precision?->value,
            'from_m' => $record->from_m !== null ? (string) $record->from_m : null,
            'to_m' => $record->to_m !== null ? (string) $record->to_m : null,
            'physical_length_m' => $record->physical_length_m !== null ? (string) $record->physical_length_m : null,
            'act_number' => $record->act_number,
            'status' => $record->status?->value,
        ];
    }
}

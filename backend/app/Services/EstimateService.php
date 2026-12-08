<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertType;
use App\Enums\EstimateQuantityMethod;
use App\Enums\EstimateStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\CableSegment;
use App\Models\DismantlingEstimate;
use App\Models\DismantlingEstimateLine;
use App\Models\DismantlingEstimateVersion;
use App\Models\DismantlingExpense;
use App\Models\DismantlingExpenseCategory;
use App\Models\DismantlingOrder;
use App\Models\MaterialItem;
use App\Models\MaterialPrice;
use App\Models\MaterialType;
use App\Models\ParallelCableInstance;
use App\Models\User;
use App\Models\WarehouseRecoveryEstimate;
use App\Support\Decimal;
use App\Support\Format;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pre-dismantling estimate ("SMETA / TAXMINIY HISOB-KITOB").
 *
 * - The scope is resolved to parallel cables; only their remaining cable metres (CableBalanceService) are planned:
 *   historical dismantling, platform dismantling and documented losses are never planned again.
 * - Two independent parts: cost lines (category, unit, quantity, unit price) and the expected materials
 *   (remaining cable-m × quantity per metre). A missing price is "narx kiritilmagan", never 0; a value of
 *   materials only with an entered price; a net result only when both sides are complete, checked and comparable.
 * - A calculation stores a snapshot (lengths, cables, compositions, formulas, warnings). An approved version is
 *   frozen; any change is a new version. Variants are independent estimates that can be compared.
 */
final class EstimateService
{
    private const LINE_FIELDS = [
        'category_id', 'description', 'unit_id', 'quantity_method', 'norm_value', 'norm_source', 'quantity', 'unit_price', 'price_source',
        'price_date', 'basis', 'responsible_organization_id', 'note', 'sort_order',
    ];

    public const FORMULAS = [
        'physical' => 'Fizik kabel uzunligi = trassa uzunligi × parallel kabellar soni',
        'remaining' => "Demontaj uchun qoldiq = boshlang'ich − tarixiy demontaj − platformadagi demontaj − tasdiqlangan o'g'irlik/yo'qotish − boshqa kamaytirishlar",
        'material' => 'Nazariy material miqdori = qoldiq kabel-metr × 1 metrga material miqdori',
        'line' => 'Satr summasi = miqdor × birlik narxi (narx kiritilmagan satr summaga qo\'shilmaydi)',
        'norm' => 'Normativ miqdor = norma × qoldiq kabel-metr (yoki ish trassasi, trassa-metr)',
        'work_route' => "Ish trassasi = har bir uchastkada trassa uzunligi × undagi kabellarning eng katta qoldiq ulushi (parallel kabellar bitta transheyada); kabeli qolmagan uchastka qo'shilmaydi",
        'manual' => "Qo'lda kiritilgan miqdor qaysi hajm (qoldiq kabel-metr) uchun kiritilgani saqlanadi; hajm o'zgarsa miqdor qayta ko'rib chiqilmaguncha smeta tekshiruvga yuborilmaydi",
        'per_metre' => '1 kabel-metr xarajati = jami smeta / qoldiq kabel-metr',
    ];

    /** Prefix of a recovery price taken from the price list: such prices follow the list until the version is frozen. */
    public const PRICE_LIST_SOURCE = "Narxlar ma'lumotnomasi";

    /** Inputs of the variant comparison that a user may change (FeasibilityService). */
    public const FEASIBILITY_FIELDS = [
        'value_basis', 'margin_percent', 'contractor_price_per_m', 'contractor_price_source', 'contractor_supervision_cost',
        'exchange_commission_percent', 'exchange_own_costs', 'exchange_buyer_cost_per_m', 'exchange_buyer_margin_percent',
        'leave_annual_cost', 'leave_years', 'note',
    ];

    public function __construct(
        private readonly SequenceService $sequences,
        private readonly CableBalanceService $balance,
        private readonly MetalMassCalculator $calculator,
        private readonly AuditLogger $audit,
        private readonly AlertService $alerts,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(array $data, User $user): DismantlingEstimate
    {
        $organizationId = $data['organization_id'] ?? null;
        $this->assertOrganization($organizationId, $user);

        $estimate = DB::transaction(function () use ($data, $user, $organizationId): DismantlingEstimate {
            $estimate = DismantlingEstimate::query()->create([
                'number' => $this->sequences->next('SM', 4),
                'title' => $data['title'],
                'variant_label' => $data['variant_label'] ?? null,
                'organization_id' => $organizationId,
                'description' => $data['description'] ?? null,
                'created_by' => $user->id,
            ]);
            $version = $estimate->versions()->create([
                'version_no' => 1,
                'status' => EstimateStatus::Draft,
                'selection' => $this->selection($data['selection'] ?? [], $estimate, $user),
                'currency' => config('aloqa.expenses.currency'),
                'notes' => $data['notes'] ?? null,
                'prepared_by' => $user->id,
            ]);
            $estimate->forceFill(['current_version_id' => $version->id])->save();
            $this->calculate($version, $user);

            return $estimate;
        });
        $this->audit->log('estimate_created', $estimate, null, ['title' => $estimate->title, 'selection' => $estimate->currentVersion?->selection], null, $estimate->organization_id);

        return $estimate;
    }

    /** @param array<string, mixed> $data */
    public function updateVersion(DismantlingEstimateVersion $version, array $data, User $user): DismantlingEstimateVersion
    {
        $this->assertEditable($version);
        DB::transaction(function () use ($version, $data, $user): void {
            if (array_key_exists('selection', $data)) {
                $version->selection = $this->selection($data['selection'], $version->estimate, $user);
            }
            $version->fill(Arr::only($data, ['notes']))->save();
            $version->estimate->fill(Arr::only($data, ['title', 'variant_label', 'description']))->save();
            $this->calculate($version, $user);
        });

        return $version;
    }

    /**
     * Snapshot of the scope at this moment and recomputed norm quantities, amounts and expected materials.
     */
    public function calculate(DismantlingEstimateVersion $version, ?User $user = null): DismantlingEstimateVersion
    {
        $this->assertEditable($version);
        $cables = $this->cables($version);
        $rows = $this->balance->forCables($cables);
        $resolved = $this->calculator->resolve($cables);
        $materials = $this->calculator->materials();

        $segments = $cables->pluck('segment')->unique('id');
        $route = $segments->map(fn (CableSegment $s) => app(CableLengthService::class)->route($s));
        $remaining = collect($rows)->pluck('remaining_m');
        $knownRemaining = Decimal::sum($remaining->filter(fn ($v) => $v !== null));

        $cableRows = $cables->map(function (ParallelCableInstance $c) use ($rows, $resolved, $materials) {
            $row = $rows[$c->id];

            return [
                ...Arr::only($row, ['cable_id', 'cable_name', 'segment_id', 'segment_code', 'baseline_m', 'historical_m', 'other_m', 'platform_m', 'theft_m', 'present_m', 'remaining_m', 'uncertain_m', 'left_in_place', 'pending_historical_count']),
                'line_registry_number' => $c->segment->cableLine?->registry_number,
                'route_m' => app(CableLengthService::class)->route($c->segment),
                'cable_type' => $c->cableType?->name ?? $c->segment->cableLine?->cableType?->name,
                // For the feasibility check of an exchange sale and for per-segment conclusions
                'usage_status' => $c->effectiveUsageStatus()->value,
                'inspection_status' => $c->segment->inspection_status?->value,
                'is_complex' => $c->segment->isComplex(),
                'risk_level' => $c->segment->risk_level?->value,
                'per_metre' => $materials->mapWithKeys(fn (MaterialType $m) => [$m->code => $resolved[$c->id][$m->id]['quantity']])->all(),
            ];
        })->values();

        // Theoretical materials of the remaining cable: never a guess for an unknown composition or length
        $materialRows = [];
        foreach ($materials as $m) {
            $parts = $cableRows->map(fn ($r) => $r['remaining_m'] === null || $r['per_metre'][$m->code] === null ? false : $this->calculator->mass($r['remaining_m'], $r['per_metre'][$m->code]));
            $materialRows[$m->code] = [
                'material_type_id' => $m->id, 'code' => $m->code, 'name' => $m->name, 'unit' => $m->unit,
                'theoretical' => $parts->contains(false) ? null : Decimal::sum($parts, 3),
                'known_part' => Decimal::sum($parts->filter(fn ($p) => $p !== false), 3),
                'complete' => ! $parts->contains(false),
                'unknown_cables' => $cableRows->filter(fn ($r) => $r['per_metre'][$m->code] === null)->map(fn ($r) => "{$r['segment_code']} {$r['cable_name']}")->values()->all(),
            ];
        }

        // Route that still has cable to take out (for norms per trench metre): per segment, its route × the largest
        // remaining share among its cables — parallel cables lie in one trench. A segment with nothing left adds nothing;
        // an unknown length leaves the whole figure unknown (never guessed).
        $workRoute = $cableRows->groupBy('segment_id')->map(function (Collection $group) {
            $route = $group->first()['route_m'];
            $shares = $group->map(fn (array $r) => $r['remaining_m'] === null || $r['baseline_m'] === null ? null
                : (Decimal::of($r['baseline_m'])->isPositive() ? Decimal::of($r['remaining_m'])->dividedBy(Decimal::of($r['baseline_m']), 6, RoundingMode::HalfUp) : BigDecimal::zero()));
            if ($route === null || $shares->contains(null)) {
                return null;
            }
            $largest = $shares->reduce(fn (BigDecimal $carry, BigDecimal $share) => $share->isGreaterThan($carry) ? $share : $carry, BigDecimal::zero());

            return (string) Decimal::of($route)->multipliedBy(BigDecimal::min($largest, BigDecimal::one()))->toScale(2, RoundingMode::HalfUp);
        });

        $totals = [
            'segments_count' => $segments->count(),
            'cable_count' => $cables->count(),
            'route_m' => $route->contains(null) ? null : Decimal::sum($route),
            'work_route_m' => $workRoute->contains(null) ? null : Decimal::sum($workRoute),
            ...collect(['baseline_m', 'historical_m', 'other_m', 'platform_m', 'theft_m', 'present_m', 'remaining_m', 'uncertain_m'])
                ->mapWithKeys(fn ($k) => [$k => in_array($k, ['baseline_m', 'present_m', 'remaining_m'], true) && collect($rows)->pluck($k)->contains(null)
                    ? null
                    : Decimal::sum(collect($rows)->pluck($k)->filter(fn ($v) => $v !== null))])->all(),
            'known_remaining_m' => $knownRemaining,
            'pending_historical_count' => (int) collect($rows)->sum('pending_historical_count'),
            'left_in_place_count' => collect($rows)->where('left_in_place', true)->count(),
        ];

        DB::transaction(function () use ($version, $cableRows, $materialRows, $totals, $materials): void {
            $version->forceFill([
                'snapshot' => [
                    'calculated_at' => now()->toIso8601String(),
                    'totals' => $totals,
                    'cables' => $cableRows->all(),
                    'materials' => $materialRows,
                    'formulas' => self::FORMULAS,
                ],
                'calculated_at' => now(),
                // Defaults stored once, so a later configuration change does not alter this version's conclusion
                'feasibility' => [
                    'value_basis' => 'metals',
                    'margin_percent' => (string) config('aloqa.feasibility.margin_percent'),
                    ...($version->feasibility ?? []),
                ],
            ])->save();

            foreach ($version->lines()->get() as $line) {
                $this->computeLine($line, $version)->save();
            }
            $this->syncRecovery($version, $materialRows, $totals, $materials);
            $version->forceFill(['snapshot' => [...$version->snapshot, 'warnings' => $this->warnings($version->refresh())]])->save();
        });

        return $version->refresh();
    }

    /** @param array<string, mixed> $data */
    public function saveLine(DismantlingEstimateVersion $version, array $data, ?DismantlingEstimateLine $line = null): DismantlingEstimateLine
    {
        $this->assertEditable($version);
        $category = DismantlingExpenseCategory::query()->with('units')->find($data['category_id'] ?? $line?->category_id);
        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => ['Xarajat toifasini tanlang.']]);
        }
        if (! $category->allowsUnit((int) ($data['unit_id'] ?? $line?->unit_id))) {
            throw ValidationException::withMessages(['unit_id' => ["Bu toifa uchun o'lchov birligi mos emas: ".$category->units->pluck('name')->join(', ').'.']]);
        }
        $line ??= new DismantlingEstimateLine(['version_id' => $version->id]);
        $line->fill(Arr::only($data, self::LINE_FIELDS));
        $method = $line->quantity_method ?? EstimateQuantityMethod::Manual;
        if ($method !== EstimateQuantityMethod::Manual && $line->norm_value === null) {
            throw ValidationException::withMessages(['norm_value' => ['Normativ usulda normani (1 metrga miqdor) va uning manbasini kiriting.']]);
        }
        if ($method !== EstimateQuantityMethod::Manual && blank($line->norm_source)) {
            throw ValidationException::withMessages(['norm_source' => ['Norma manbasini kiriting (tasdiqlangan normativ hujjat).']]);
        }
        if ($line->unit_price !== null && blank($line->price_source)) {
            throw ValidationException::withMessages(['price_source' => ['Narx manbasini kiriting (tarif, shartnoma, prays-list).']]);
        }
        // A quantity entered by hand is entered (or confirmed) for the current volume of work
        $line->quantity_scope_m = $method === EstimateQuantityMethod::Manual && $line->quantity !== null
            ? ($version->snapshot['totals']['remaining_m'] ?? null) : null;
        $this->computeLine($line, $version)->save();
        $this->refreshWarnings($version);

        return $line;
    }

    /**
     * Lines whose quantity was entered by hand for another volume of work than the current one (a variant with another
     * scope, a new version after registry changes): the quantity is not scaled silently, someone has to look at it.
     *
     * @return Collection<int, DismantlingEstimateLine>
     */
    public function linesToReview(DismantlingEstimateVersion $version): Collection
    {
        $remaining = $version->snapshot['totals']['remaining_m'] ?? null;
        if ($remaining === null) {
            return collect();
        }

        return $version->lines()->get()->filter(fn (DismantlingEstimateLine $l) => self::needsReview($l, $remaining))->values();
    }

    public static function needsReview(DismantlingEstimateLine $line, ?string $remaining): bool
    {
        return $remaining !== null && $line->quantity_method === EstimateQuantityMethod::Manual && $line->quantity !== null
            && $line->quantity_scope_m !== null && Decimal::of((string) $line->quantity_scope_m)->compareTo(Decimal::of($remaining)) !== 0;
    }

    public function deleteLine(DismantlingEstimateLine $line): void
    {
        $version = $line->version;
        $this->assertEditable($version);
        $line->delete();
        $this->refreshWarnings($version);
    }

    /** @param array<string, mixed> $data */
    public function updateRecovery(WarehouseRecoveryEstimate $row, array $data): WarehouseRecoveryEstimate
    {
        $version = DismantlingEstimateVersion::query()->findOrFail($row->version_id);
        $this->assertEditable($version);
        $row->fill(Arr::only($data, ['expected_recovery_percent', 'unit_price', 'price_currency', 'price_source', 'price_date', 'note']));
        if ($row->unit_price !== null && (blank($row->price_source) || $row->price_date === null)) {
            throw ValidationException::withMessages(['price_source' => ['Material bahosining manbasi va sanasini kiriting (buxgalteriya yoki ombor tasdig\'i).']]);
        }
        $row->price_currency ??= $row->unit_price !== null ? config('aloqa.expenses.currency') : null;
        $this->computeRecovery($row)->save();
        $this->refreshWarnings($version);

        return $row;
    }

    // ── Workflow ────────────────────────────────────────────────────────────

    public function submit(DismantlingEstimateVersion $version, User $user): DismantlingEstimateVersion
    {
        $this->assertEditable($version);
        if (! $version->lines()->exists()) {
            throw new BusinessRuleException("Smetada xarajat satri yo'q: kamida bitta satr kiriting.", rule: 'estimate_empty');
        }
        // What reviewers check is the calculation at submission
        $this->calculate($version, $user);
        $stale = $this->linesToReview($version);
        if ($stale->isNotEmpty()) {
            throw new BusinessRuleException(
                "Qo'lda kiritilgan miqdorlar boshqa hajm uchun kiritilgan: ".$stale->map(fn ($l) => "«{$l->description}» (".Format::number((string) $l->quantity_scope_m, 2).' kabel-m uchun)')->join(', ')
                .'. Hozirgi hajm '.Format::number($version->snapshot['totals']['remaining_m'], 2).' kabel-m: har bir satrni ochib, miqdorni tekshiring va saqlang.',
                rule: 'manual_quantity_review',
            );
        }
        $from = $version->status;
        $version->forceFill([
            'status' => EstimateStatus::InReview, 'submitted_by' => $user->id, 'submitted_at' => now(),
            'technical_checked_by' => null, 'technical_checked_at' => null, 'technical_comment' => null,
            'prices_checked_by' => null, 'prices_checked_at' => null, 'prices_comment' => null,
        ])->save();
        $this->log('estimate_submitted', $version, $from, null);

        return $version;
    }

    public function checkTechnical(DismantlingEstimateVersion $version, User $user, ?string $comment): DismantlingEstimateVersion
    {
        return $this->check($version, $user, $comment, 'technical');
    }

    public function checkPrices(DismantlingEstimateVersion $version, User $user, ?string $comment): DismantlingEstimateVersion
    {
        return $this->check($version, $user, $comment, 'prices');
    }

    public function approve(DismantlingEstimateVersion $version, User $user, ?string $comment): DismantlingEstimateVersion
    {
        $this->assertStatus($version, EstimateStatus::InReview);
        $this->assertNotPreparer($version, $user, 'approval');
        if ($version->technical_checked_at === null || $version->prices_checked_at === null) {
            throw new BusinessRuleException('Tasdiqlashdan oldin texnik tekshiruv (uzunlik, kabellar, tarkib) va narx tekshiruvi (buxgalteriya) bajarilishi kerak.', rule: 'checks_missing');
        }
        DB::transaction(function () use ($version, $user, $comment): void {
            $version->estimate->versions()->where('status', EstimateStatus::Approved->value)->whereKeyNot($version->id)
                ->update(['status' => EstimateStatus::Superseded->value]);
            $version->forceFill(['status' => EstimateStatus::Approved, 'approved_by' => $user->id, 'approved_at' => now(), 'approval_comment' => $comment])->save();
            $version->estimate->forceFill(['current_version_id' => $version->id])->save();
        });
        $this->log('estimate_approved', $version, EstimateStatus::InReview, $comment);

        return $version;
    }

    public function returnVersion(DismantlingEstimateVersion $version, User $user, string $reason): DismantlingEstimateVersion
    {
        $this->assertStatus($version, EstimateStatus::InReview);
        $version->forceFill([
            'status' => EstimateStatus::Returned, 'returned_by' => $user->id, 'returned_at' => now(), 'return_reason' => $reason,
            'technical_checked_by' => null, 'technical_checked_at' => null, 'prices_checked_by' => null, 'prices_checked_at' => null,
        ])->save();
        $this->log('estimate_returned', $version, EstimateStatus::InReview, $reason);

        return $version;
    }

    /** A new version from the latest one: same scope, lines and inputs, recalculated on today's registry. */
    public function newVersion(DismantlingEstimate $estimate, User $user): DismantlingEstimateVersion
    {
        $open = $estimate->versions()->whereIn('status', [EstimateStatus::Draft->value, EstimateStatus::InReview->value, EstimateStatus::Returned->value])->first();
        if ($open !== null) {
            throw new BusinessRuleException("{$open->version_no}-versiya hali yakunlanmagan: avval uni tasdiqlang yoki shu versiyada davom eting.", rule: 'open_version');
        }
        $source = $estimate->versions()->orderByDesc('version_no')->firstOrFail();

        $version = DB::transaction(function () use ($estimate, $source, $user): DismantlingEstimateVersion {
            $version = $estimate->versions()->create([
                'version_no' => $source->version_no + 1,
                'status' => EstimateStatus::Draft,
                'selection' => $source->selection,
                'currency' => $source->currency,
                'notes' => $source->notes,
                'prepared_by' => $user->id,
            ]);
            $this->copyInputs($source, $version);
            $estimate->forceFill(['current_version_id' => $version->id])->save();

            return $this->calculate($version, $user);
        });
        $this->audit->log('estimate_version_created', $version, null, ['version_no' => $version->version_no, 'from' => $source->version_no], null, $estimate->organization_id);

        return $version;
    }

    /**
     * Another variant (independent estimate) from an existing version, with its own scope.
     *
     * @param  array<string, mixed>  $data
     */
    public function copyAsVariant(DismantlingEstimateVersion $source, array $data, User $user): DismantlingEstimate
    {
        $estimate = $source->estimate;

        return DB::transaction(function () use ($source, $estimate, $data, $user): DismantlingEstimate {
            $copy = $this->create([
                'title' => $data['title'] ?? $estimate->title,
                'variant_label' => $data['variant_label'] ?? null,
                'organization_id' => $estimate->organization_id,
                'description' => $data['description'] ?? $estimate->description,
                'selection' => $data['selection'] ?? $source->selection,
                'notes' => $source->notes,
            ], $user);
            $version = $copy->currentVersion;
            $this->copyInputs($source, $version);
            $this->calculate($version, $user);

            return $copy->refresh();
        });
    }

    /** @param list<int> $orderIds */
    public function linkOrders(DismantlingEstimate $estimate, array $orderIds, User $user): void
    {
        $orders = DismantlingOrder::query()->visibleTo($user)->whereKey($orderIds)
            ->when($estimate->organization_id, fn ($q, $id) => $q->where('organization_id', $id))
            ->pluck('id');
        if ($orders->count() !== count(array_unique($orderIds))) {
            throw ValidationException::withMessages(['order_ids' => ['Topshiriq topilmadi yoki smeta tashkilotiga tegishli emas.']]);
        }
        $estimate->orders()->sync($orders->all());
        $this->audit->log('estimate_orders_linked', $estimate, null, ['order_ids' => $orders->all()], null, $estimate->organization_id);
    }

    public function setVarianceNote(DismantlingEstimate $estimate, string $key, ?string $note): void
    {
        $notes = $estimate->variance_notes ?? [];
        $notes[$key] = $note;
        $estimate->forceFill(['variance_notes' => array_filter($notes, fn ($v) => filled($v))])->save();
    }

    // ── Figures ─────────────────────────────────────────────────────────────

    /**
     * Totals of a version: per category, cost per cable-metre, expected materials and (only when comparable) the net result.
     *
     * @return array<string, mixed>
     */
    public function summary(DismantlingEstimateVersion $version): array
    {
        $version->loadMissing(['lines.category:id,code,name', 'lines.unit:id,name', 'recovery.materialType:id,code,name,category']);
        $remaining = $version->snapshot['totals']['remaining_m'] ?? null;
        $perMetre = fn (?string $amount) => $amount === null || $remaining === null || Decimal::of($remaining)->isZero() ? null
            : (string) Decimal::of($amount)->dividedBy(Decimal::of($remaining), 2, RoundingMode::HalfUp);

        $byCategory = $version->lines->groupBy('category_id')->map(function (Collection $lines) use ($perMetre) {
            $complete = $lines->every(fn ($l) => $l->amount !== null);
            $known = Decimal::sum($lines->pluck('amount')->filter(fn ($v) => $v !== null));

            return [
                'category_id' => $lines->first()->category_id,
                'code' => $lines->first()->category?->code,
                'name' => $lines->first()->category?->name,
                'amount' => $complete ? $known : null,
                'known_part' => $known,
                'complete' => $complete,
                'unpriced_lines' => $lines->whereNull('unit_price')->count(),
                'per_cable_m' => $complete ? $perMetre($known) : null,
            ];
        })->values();

        $costComplete = $version->lines->isNotEmpty() && $version->lines->every(fn ($l) => $l->amount !== null);
        $costKnown = Decimal::sum($version->lines->pluck('amount')->filter(fn ($v) => $v !== null));
        // The cable sold whole and the metals inside it are the same material: value one way or the other, never both.
        // Complete = the whole cable is valued alone, or every material with an expected (or unknown) quantity is valued.
        $cableRows = $version->recovery->filter(fn ($r) => $r->materialType?->category === 'cable');
        $materialRows = $version->recovery->reject(fn ($r) => $r->materialType?->category === 'cable')
            ->filter(fn ($r) => $r->theoretical_quantity === null || ! Decimal::of((string) $r->theoretical_quantity, 3)->isZero());
        $cableValued = $cableRows->contains(fn ($r) => $r->value !== null);
        $materialsValued = $materialRows->contains(fn ($r) => $r->value !== null);
        $doubleValued = $cableValued && $materialsValued;
        $valueComplete = ! $doubleValued && (
            ($cableValued && ! $materialsValued)
            || ($materialRows->isNotEmpty() && $materialRows->every(fn ($r) => $r->value !== null))
        );
        $valueKnown = Decimal::sum($version->recovery->pluck('value')->filter(fn ($v) => $v !== null));
        $currencies = $version->recovery->pluck('price_currency')->filter()->unique();
        $comparable = $costComplete && $valueComplete && $version->prices_checked_at !== null
            && ($currencies->isEmpty() || ($currencies->count() === 1 && $currencies->first() === $version->currency));

        return [
            'currency' => $version->currency,
            'remaining_m' => $remaining,
            'by_category' => $byCategory->all(),
            'cost_total' => $costComplete ? $costKnown : null,
            'cost_known_part' => $costKnown,
            'cost_complete' => $costComplete,
            'unpriced_lines' => $version->lines->whereNull('unit_price')->count(),
            // Not computable for zero / unknown remaining length or an incomplete total — never 0
            'cost_per_cable_m' => $costComplete ? $perMetre($costKnown) : null,
            'recovery_value_total' => $valueComplete ? $valueKnown : null,
            'recovery_value_known_part' => $valueKnown,
            'recovery_value_complete' => $valueComplete,
            // Only when both sides are priced, checked by accounting and in one currency
            'net_result' => $comparable ? Decimal::diff($valueKnown, $costKnown) : null,
            'recovery_double_valued' => $doubleValued,
            'net_result_reason' => $comparable ? null : ($doubleValued
                ? 'Kabel butun holatda ham, tarkibidagi materiallar ham baholangan — bir material ikki marta hisoblanadi. Bittasini qoldiring.'
                : "Sof natija ko'rsatilmaydi: barcha xarajat satrlari va kutilayotgan materiallar baholangan, buxgalteriya tekshirgan va bir valyutada bo'lishi kerak."),
        ];
    }

    /**
     * Plan (approved version) vs fact of the linked orders.
     *
     * @return array<string, mixed>
     */
    public function planVsFact(DismantlingEstimate $estimate): array
    {
        $version = $estimate->versions()->where('status', EstimateStatus::Approved->value)->latest('version_no')->first()
            ?? $estimate->currentVersion;
        $summary = $this->summary($version);
        $orders = $estimate->orders()->get();
        $orderIds = $orders->pluck('id');
        $expenses = DismantlingExpense::query()->whereIn('dismantling_order_id', $orderIds)->approved()->get(['category_id', 'amount']);
        $categories = DismantlingExpenseCategory::query()->ordered()->get();

        $costRows = $categories->map(function ($c) use ($summary, $expenses) {
            $plan = collect($summary['by_category'])->firstWhere('category_id', $c->id);
            $fact = Decimal::sum($expenses->where('category_id', $c->id)->pluck('amount'));
            if ($plan === null && Decimal::of($fact)->isZero()) {
                return null;
            }

            return $this->difference("cost:{$c->code}", $c->name, $plan['amount'] ?? ($plan === null ? '0.00' : null), $fact, 'money');
        })->filter()->values();
        $costRows->push($this->difference('cost:total', 'Jami xarajat', $summary['cost_total'], Decimal::sum($expenses->pluck('amount')), 'money'));

        $lengthRow = $this->difference('length', 'Demontaj qilingan fizik kabel, kabel-m', $version->snapshot['totals']['remaining_m'] ?? null, Decimal::sum($orders->pluck('actual_length_m')), 'length');

        $materialRows = $version->recovery()->with('materialType')->get()->map(function (WarehouseRecoveryEstimate $r) use ($orders) {
            $act = Decimal::sum($orders->flatMap(fn ($o) => $o->actMaterials()->where('material_type_id', $r->material_type_id)->pluck('quantity')), 3);
            // Accepted by the warehouse in the material's own unit (cable in metres, metals in kg)
            $warehouse = Decimal::sum(MaterialItem::query()->where('material_type_id', $r->material_type_id)->where('unit', $r->unit)
                ->whereHas('receipt', fn ($q) => $q->whereIn('dismantling_order_id', $orders->pluck('id')))->pluck('accepted_quantity'), 3);

            return [
                'key' => "material:{$r->materialType->code}",
                'label' => $r->materialType->name,
                'unit' => $r->unit,
                'expected' => $r->theoretical_quantity !== null ? (string) $r->theoretical_quantity : null,
                'expected_warehouse' => $r->expected_warehouse_quantity !== null ? (string) $r->expected_warehouse_quantity : null,
                'act' => $act,
                'warehouse' => $warehouse,
                'difference' => $r->theoretical_quantity === null ? null : Decimal::diff($warehouse, (string) $r->theoretical_quantity, 3),
            ];
        });
        $notes = $estimate->variance_notes ?? [];

        return [
            'version_no' => $version->version_no,
            'version_status' => $version->status->value,
            'orders' => $orders->map(fn ($o) => ['id' => $o->id, 'number' => $o->number, 'status' => $o->status->value])->values(),
            'costs' => $costRows->map(fn ($r) => [...$r, 'note' => $notes[$r['key']] ?? null])->values(),
            'length' => [...$lengthRow, 'note' => $notes['length'] ?? null],
            'materials' => $materialRows->map(fn ($r) => [...$r, 'note' => $notes[$r['key']] ?? null])->values(),
        ];
    }

    /**
     * Side by side: key figures of the current version of several variants.
     *
     * @param  Collection<int, DismantlingEstimate>  $estimates
     * @return list<array<string, mixed>>
     */
    public function compare(Collection $estimates): array
    {
        return $estimates->map(function (DismantlingEstimate $e) {
            $version = $e->currentVersion;
            $summary = $this->summary($version);

            return [
                'id' => $e->id,
                'number' => $e->number,
                'title' => $e->title,
                'variant_label' => $e->variant_label,
                'version_no' => $version->version_no,
                'status' => $version->status->value,
                'totals' => $version->snapshot['totals'] ?? [],
                'summary' => $summary,
                // What a manager compares first: does it pay off, which variant, can it go to the exchange
                'feasibility' => (function () use ($version) {
                    $f = app(FeasibilityService::class)->analyse($version);

                    return [
                        'own_verdict' => $f['own_verdict'],
                        'own_verdict_label' => $f['own_verdict_label'],
                        'value_per_m' => $f['per_metre']['value_lo'],
                        'value_complete' => $f['per_metre']['value_complete'],
                        'cost_per_m' => $f['per_metre']['cost_lo'],
                        'net_per_m' => $f['per_metre']['net'],
                        'variants' => collect($f['variants'])->map(fn ($v) => ['key' => $v['key'], 'label' => $v['label'], 'net_lo' => $v['net_lo'], 'net_hi' => $v['net_hi'], 'net_exact' => $v['net_exact'], 'verdict' => $v['verdict'], 'verdict_label' => $v['verdict_label']])->all(),
                        'recommended' => $f['recommended'],
                        'exchange_answer' => $f['exchange']['answer'],
                        'exchange_answer_label' => $f['exchange']['answer_label'],
                    ];
                })(),
                'materials' => $version->recovery()->with('materialType:id,code,name')->get()->map(fn ($r) => [
                    'code' => $r->materialType->code, 'name' => $r->materialType->name, 'unit' => $r->unit,
                    'theoretical' => $r->theoretical_quantity !== null ? (string) $r->theoretical_quantity : null,
                ])->values(),
            ];
        })->values()->all();
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Cables in the scope of a version (visible to the estimate's organisation).
     *
     * @return Collection<int, ParallelCableInstance>
     */
    public function cables(DismantlingEstimateVersion $version): Collection
    {
        $s = $version->selection ?? [];
        $estimate = $version->estimate;
        $query = ParallelCableInstance::query()
            ->with(['segment.cableLine:id,registry_number,cable_type_id,organization_id', 'segment.cableLine.cableType:id,name', 'cableType:id,name'])
            ->whereHas('segment.cableLine', fn ($q) => $q->when($estimate->organization_id, fn ($w, $id) => $w->where('organization_id', $id)))
            ->where(function ($q) use ($s) {
                $q->whereKey($s['cable_ids'] ?? [])
                    ->orWhereIn('cable_segment_id', $s['segment_ids'] ?? [])
                    ->orWhereHas('segment', fn ($w) => $w->whereIn('cable_line_id', $s['line_ids'] ?? []))
                    ->orWhereHas('segment.cableLine', fn ($w) => $w->whereIn('organization_id', $s['organization_ids'] ?? []));
            })
            ->orderBy('cable_segment_id')->orderBy('sequence');

        return $query->get();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, list<int>>
     */
    private function selection(array $input, DismantlingEstimate $estimate, User $user): array
    {
        $selection = collect(['organization_ids', 'line_ids', 'segment_ids', 'cable_ids'])
            ->mapWithKeys(fn ($k) => [$k => array_values(array_unique(array_map('intval', $input[$k] ?? [])))])->all();
        if (collect($selection)->flatten()->isEmpty()) {
            throw ValidationException::withMessages(['selection' => ['Smeta uchun liniya, uchastka, kabel yoki MGQB tanlang.']]);
        }
        $visible = $user->visibleOrganizationIds();
        foreach ($selection['organization_ids'] as $orgId) {
            if (($visible !== null && ! in_array($orgId, $visible, true)) || ($estimate->organization_id !== null && $orgId !== $estimate->organization_id)) {
                throw ValidationException::withMessages(['selection' => ["Tanlangan MGQB ma'lumotiga ruxsat yo'q yoki smeta tashkilotiga mos emas."]]);
            }
        }
        $version = new DismantlingEstimateVersion(['selection' => $selection]);
        $version->setRelation('estimate', $estimate);
        $found = $this->cables($version);
        if ($found->isEmpty()) {
            throw ValidationException::withMessages(['selection' => ['Tanlangan obyektlarda kabel topilmadi (yoki smeta tashkilotiga tegishli emas).']]);
        }
        if ($visible !== null && $found->contains(fn ($c) => ! in_array($c->segment->cableLine->organization_id, $visible, true))) {
            throw ValidationException::withMessages(['selection' => ['Boshqa tashkilot obyektlari tanlangan.']]);
        }

        return $selection;
    }

    private function computeLine(DismantlingEstimateLine $line, DismantlingEstimateVersion $version): DismantlingEstimateLine
    {
        $totals = $version->snapshot['totals'] ?? [];
        $method = $line->quantity_method ?? EstimateQuantityMethod::Manual;
        if ($method !== EstimateQuantityMethod::Manual) {
            $metres = $method === EstimateQuantityMethod::PerPhysicalMetre ? ($totals['remaining_m'] ?? null) : self::workRoute($totals);
            $line->quantity = $metres === null || $line->norm_value === null ? null
                : (string) Decimal::of((string) $line->norm_value, 6)->multipliedBy(Decimal::of($metres))->toScale(3, RoundingMode::HalfUp);
        }
        // A missing quantity or price leaves the amount unknown (never 0)
        $line->amount = $line->quantity === null || $line->unit_price === null ? null
            : (string) Decimal::of((string) $line->quantity, 3)->multipliedBy(Decimal::of((string) $line->unit_price, 2))->toScale(2, RoundingMode::HalfUp);

        return $line;
    }

    /**
     * Trench metres a norm per route metre applies to. Snapshots made before the work route was kept use the full route.
     *
     * @param  array<string, mixed>  $totals
     */
    public static function workRoute(array $totals): ?string
    {
        return array_key_exists('work_route_m', $totals) ? $totals['work_route_m'] : ($totals['route_m'] ?? null);
    }

    private function computeRecovery(WarehouseRecoveryEstimate $row): WarehouseRecoveryEstimate
    {
        $row->expected_warehouse_quantity = $row->theoretical_quantity === null || $row->expected_recovery_percent === null ? null
            : (string) Decimal::of((string) $row->theoretical_quantity, 3)->multipliedBy(Decimal::of((string) $row->expected_recovery_percent, 2))->dividedBy(100, 3, RoundingMode::HalfUp);
        $row->value = $row->expected_warehouse_quantity === null || $row->unit_price === null ? null
            : (string) Decimal::of((string) $row->expected_warehouse_quantity, 3)->multipliedBy(Decimal::of((string) $row->unit_price, 2))->toScale(2, RoundingMode::HalfUp);

        return $row;
    }

    /**
     * Expected materials: every composition material plus the cable itself (whole cable, metres).
     *
     * @param  array<string, array<string, mixed>>  $materialRows
     * @param  array<string, mixed>  $totals
     */
    private function syncRecovery(DismantlingEstimateVersion $version, array $materialRows, array $totals, Collection $materials): void
    {
        $cable = MaterialType::query()->where('code', 'cable_whole')->first();
        $targets = collect($materialRows)->map(fn ($m) => ['id' => $m['material_type_id'], 'unit' => $m['unit'], 'theoretical' => $m['theoretical'], 'known' => $m['known_part']]);
        if ($cable) {
            $targets->prepend(['id' => $cable->id, 'unit' => $cable->unit, 'theoretical' => $totals['remaining_m'], 'known' => $totals['known_remaining_m']], 'cable_whole');
        }
        // The estimate's own organization prices first (an MGQB's buyers and contracts), then the company-wide ones
        $prices = MaterialPrice::current($version->currency, $version->estimate->organization_id);
        foreach ($targets as $t) {
            $row = WarehouseRecoveryEstimate::query()->firstOrNew(['version_id' => $version->id, 'material_type_id' => $t['id']]);
            $row->fill(['unit' => $t['unit'], 'theoretical_quantity' => $t['theoretical'], 'theoretical_known_part' => $t['known']]);
            // A price from the price list fills an empty price and follows the list; a price entered by hand is kept
            $listed = $prices[$t['id']] ?? null;
            $fromList = $row->unit_price === null || str_starts_with((string) $row->price_source, self::PRICE_LIST_SOURCE);
            if ($fromList && $listed !== null) {
                $row->fill([
                    'unit_price' => (string) $listed->price,
                    'price_currency' => $listed->currency,
                    'price_source' => self::PRICE_LIST_SOURCE.' ('.$listed->levelLabel().'): '.$listed->source,
                    'price_date' => $listed->valid_from->toDateString(),
                ]);
            }
            $this->computeRecovery($row)->save();
        }
        $version->recovery()->whereNotIn('material_type_id', $targets->pluck('id'))->delete();
    }

    /** @return list<array{level: string, message: string}> */
    private function warnings(DismantlingEstimateVersion $version): array
    {
        $snapshot = $version->snapshot ?? [];
        $totals = $snapshot['totals'] ?? [];
        $cables = collect($snapshot['cables'] ?? []);
        $warnings = [];
        $unknownLength = $cables->whereNull('baseline_m');
        if ($unknownLength->isNotEmpty()) {
            $warnings[] = ['level' => 'warning', 'message' => "Uzunligi noma'lum kabellar: ".$unknownLength->map(fn ($c) => "{$c['segment_code']} {$c['cable_name']}")->join(', ').'. Qoldiq va material miqdori to\'liq emas.'];
        }
        foreach ($snapshot['materials'] ?? [] as $m) {
            if (! $m['complete']) {
                $warnings[] = ['level' => 'warning', 'message' => "{$m['name']}: tarkib noma'lum (".implode(', ', array_slice($m['unknown_cables'], 0, 6)).(count($m['unknown_cables']) > 6 ? ' …' : '').") — nazariy miqdor to'liq emas, 0 deb olinmagan."];
            }
        }
        if (($totals['left_in_place_count'] ?? 0) > 0) {
            $warnings[] = ['level' => 'info', 'message' => "{$totals['left_in_place_count']} ta kabel joyida qoldirish qarori bilan — smetaga kiritilmagan."];
        }
        if (($totals['pending_historical_count'] ?? 0) > 0) {
            $warnings[] = ['level' => 'warning', 'message' => "{$totals['pending_historical_count']} ta tarixiy demontaj yozuvi hali tasdiqlanmagan: tasdiqlansa qoldiq kamayadi."];
        }
        if (isset($totals['uncertain_m']) && Decimal::of($totals['uncertain_m'])->isPositive()) {
            $warnings[] = ['level' => 'warning', 'message' => 'Noaniq / tekshiruv talab qiladigan miqdor: '.Format::metres($totals['uncertain_m']).' — qoldiqdan ayirilmagan.'];
        }
        if (isset($totals['remaining_m']) && $totals['remaining_m'] !== null && Decimal::of($totals['remaining_m'])->isZero()) {
            $warnings[] = ['level' => 'warning', 'message' => "Demontaj uchun qoldiq 0: 1 kabel-metr xarajatini hisoblab bo'lmaydi."];
        }
        $unpriced = $version->lines()->whereNull('unit_price')->count();
        if ($unpriced > 0) {
            $warnings[] = ['level' => 'warning', 'message' => "{$unpriced} ta satrda narx kiritilmagan: jami smeta to'liq emas (0 so'm deb olinmagan)."];
        }
        $stale = $this->linesToReview($version);
        if ($stale->isNotEmpty()) {
            $warnings[] = ['level' => 'warning', 'message' => $stale->count()." ta satrda qo'lda kiritilgan miqdor boshqa hajm uchun (".$stale->map(fn ($l) => Format::number((string) $l->quantity_scope_m, 2))->unique()->join(', ')
                .' kabel-m) kiritilgan, hozir '.Format::number($totals['remaining_m'], 2).' kabel-m: miqdorlarni tekshiring (avtomatik o\'zgartirilmaydi).'];
        }
        $workRoute = self::workRoute($totals);
        if ($workRoute !== null && ($totals['route_m'] ?? null) !== null && Decimal::of($workRoute)->isLessThan(Decimal::of($totals['route_m']))
            && $version->lines()->where('quantity_method', EstimateQuantityMethod::PerRouteMetre->value)->exists()) {
            $warnings[] = ['level' => 'info', 'message' => 'Trassa-metr normalari faqat kabel qolgan qismga qo\'llandi: ish trassasi '.Format::metres($workRoute).' (to\'liq trassa '.Format::metres($totals['route_m']).').'];
        }
        $noQuantity = $version->lines()->whereNull('quantity')->count();
        if ($noQuantity > 0) {
            $warnings[] = ['level' => 'warning', 'message' => "{$noQuantity} ta satrda miqdor aniqlanmagan (norma uchun uzunlik noma'lum)."];
        }

        return $warnings;
    }

    private function refreshWarnings(DismantlingEstimateVersion $version): void
    {
        $version->refresh();
        $version->forceFill(['snapshot' => [...($version->snapshot ?? []), 'warnings' => $this->warnings($version)]])->save();
    }

    /**
     * Inputs of the variant comparison (contractor price, exchange terms, leave-in-place costs). Money and percentages
     * are kept as decimal strings; an empty value is "not entered", never 0.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateFeasibility(DismantlingEstimateVersion $version, array $data, User $user): DismantlingEstimateVersion
    {
        $this->assertEditable($version);
        $old = $version->feasibility;
        $values = collect(Arr::only($data, self::FEASIBILITY_FIELDS))
            ->map(fn ($v) => $v === '' ? null : (is_numeric($v) && ! is_string($v) ? (string) $v : $v))
            ->all();
        $version->forceFill(['feasibility' => [...($version->feasibility ?? []), ...$values]])->save();
        $this->audit->log('estimate_feasibility_updated', $version, $old, $version->feasibility, null, $version->estimate->organization_id);

        return $version;
    }

    private function copyInputs(DismantlingEstimateVersion $source, DismantlingEstimateVersion $target): void
    {
        $target->forceFill(['feasibility' => $source->feasibility])->save();
        $sourceRemaining = $source->snapshot['totals']['remaining_m'] ?? null;
        foreach ($source->lines()->get() as $line) {
            $manual = $line->quantity_method === EstimateQuantityMethod::Manual && $line->quantity !== null;
            $target->lines()->create([
                ...Arr::only($line->getAttributes(), [...self::LINE_FIELDS, 'amount']),
                // The volume a hand-entered quantity belongs to travels with it: the target's own volume may differ
                'quantity_scope_m' => $manual ? ($line->quantity_scope_m ?? $sourceRemaining) : null,
            ]);
        }
        foreach ($source->recovery()->get() as $row) {
            // Only the user's inputs; quantities come from the target's own calculation
            WarehouseRecoveryEstimate::query()->updateOrCreate(
                ['version_id' => $target->id, 'material_type_id' => $row->material_type_id],
                ['unit' => $row->unit, ...Arr::only($row->getAttributes(), ['expected_recovery_percent', 'unit_price', 'price_currency', 'price_source', 'price_date', 'note'])],
            );
        }
    }

    private function check(DismantlingEstimateVersion $version, User $user, ?string $comment, string $kind): DismantlingEstimateVersion
    {
        $this->assertStatus($version, EstimateStatus::InReview);
        $this->assertNotPreparer($version, $user, "{$kind}_check");
        $version->forceFill(["{$kind}_checked_by" => $user->id, "{$kind}_checked_at" => now(), "{$kind}_comment" => $comment])->save();
        $this->audit->log("estimate_{$kind}_checked", $version, null, ['version_no' => $version->version_no], $comment, $version->estimate->organization_id);

        return $version;
    }

    private function assertNotPreparer(DismantlingEstimateVersion $version, User $user, string $action): void
    {
        if (in_array($user->id, array_filter([$version->prepared_by, $version->submitted_by]), true)) {
            $this->alerts->raise(AlertType::SegregationOfDuties, sprintf("Smetani tayyorlagan foydalanuvchi (%s) uni o'zi tekshirish/tasdiqlashga urindi: %s, %d-versiya.", $user->name, $version->estimate->number, $version->version_no),
                $version->estimate, data: ['user_id' => $user->id, 'action' => $action], organizationId: $version->estimate->organization_id, fingerprintSuffix: 'user:'.$user->id);

            throw new BusinessRuleException("Smetani tayyorlagan yoki yuborgan shaxs uni o'zi tekshira yoki tasdiqlay olmaydi.", rule: 'segregation_of_duties');
        }
    }

    private function assertEditable(DismantlingEstimateVersion $version): void
    {
        if (! $version->status->isEditable()) {
            throw new BusinessRuleException("Bu versiya o'zgartirilmaydi ({$version->status->label()}). O'zgarish uchun yangi versiya yarating.", rule: 'estimate_locked');
        }
    }

    private function assertStatus(DismantlingEstimateVersion $version, EstimateStatus $status): void
    {
        if ($version->status !== $status) {
            throw new BusinessRuleException("Versiya holati bu amalga mos emas ({$version->status->label()}).", rule: 'invalid_status');
        }
    }

    private function assertOrganization(?int $organizationId, User $user): void
    {
        $visible = $user->visibleOrganizationIds();
        if ($organizationId === null && $visible !== null) {
            throw ValidationException::withMessages(['organization_id' => ['MGQB ni tanlang: umumlashtirilgan smetani faqat markaziy apparat tuzadi.']]);
        }
        if ($organizationId !== null && $visible !== null && ! in_array($organizationId, $visible, true)) {
            throw ValidationException::withMessages(['organization_id' => ["Bu tashkilot uchun smeta tuzishga ruxsat yo'q."]]);
        }
    }

    /** @return array<string, mixed> */
    private function difference(string $key, string $label, ?string $plan, ?string $fact, string $type): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'plan' => $plan,
            'fact' => $fact,
            'difference' => $plan === null || $fact === null ? null : Decimal::diff($fact, $plan),
            'percent' => $plan === null || $fact === null ? null : Decimal::percent(Decimal::diff($fact, $plan), $plan, 1),
        ];
    }

    private function log(string $event, DismantlingEstimateVersion $version, EstimateStatus $from, ?string $reason): void
    {
        $this->audit->log($event, $version, ['status' => $from->value], ['status' => $version->status->value, 'version_no' => $version->version_no], $reason, $version->estimate->organization_id);
    }
}

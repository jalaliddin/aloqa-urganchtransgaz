<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EstimateStatus;
use App\Models\DismantlingEstimateVersion;
use App\Models\WarehouseRecoveryEstimate;
use App\Support\Decimal;
use App\Support\Format;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Does dismantling pay off? Economic justification of an estimate version, per metre of cable and per variant.
 *
 *   value of 1 m   = Σ material per metre × expected recovery × price      (what the cable gives)
 *   cost of 1 m    = estimate cost / remaining cable metres                 (what dismantling takes)
 *
 * Variants: A — own forces (the estimate's cost lines), B — contractor (price per metre), C — exchange sale of the
 * cable in the ground (the buyer dismantles: what can a buyer pay), D — leave in place (baseline).
 *
 * Unknown figures are never 0. A value with unknown parts is a lower bound (more materials only add value), a cost
 * with unpriced lines is a lower bound too; a conclusion is given only when it holds for every possible value of
 * the unknowns, otherwise "aniqlab bo'lmaydi" with what is missing. Assumptions (e.g. 100 % recovery when none was
 * entered) are listed with the conclusion. The result is a recommendation; the decision is management's.
 */
final class FeasibilityService
{
    public const PRICE_STEPS = [-30, -20, -10, 0, 10, 20, 30];

    public const COST_STEPS = [-20, -10, 0, 10, 20];

    public const VERDICT_LABELS = [
        'profitable' => "O'zini oqlaydi",
        'marginal' => 'Chegarada',
        'unprofitable' => "O'zini oqlamaydi",
        'indeterminate' => "Aniqlab bo'lmaydi",
        'not_entered' => "Ma'lumot kiritilmagan",
        'baseline' => 'Taqqoslash asosi',
    ];

    public const EXCHANGE_ANSWERS = [
        'yes' => 'Ha — iqtisodiy jihatdan maqsadga muvofiq',
        'conditional' => 'Shartli — avval ayrim talablarni bajarish kerak',
        'no' => "Yo'q — hozirgi narxlarda xaridor uchun foydasiz",
        'unknown' => "Aniqlab bo'lmaydi — ma'lumot yetishmaydi",
    ];

    public function __construct(private readonly EstimateService $estimates) {}

    /** @return array<string, mixed> */
    public function analyse(DismantlingEstimateVersion $version): array
    {
        $version->loadMissing(['recovery.materialType', 'lines']);
        $in = $this->inputs($version);
        $margin = BigDecimal::of($in['margin_percent'])->dividedBy(100, 4, RoundingMode::HalfUp);
        $totals = $version->snapshot['totals'] ?? [];
        $remaining = $totals['remaining_m'] ?? null;
        $hasLength = $remaining !== null && Decimal::of($remaining)->isPositive();
        $summary = $this->estimates->summary($version);

        $value = $this->value($version, $in['value_basis'], $remaining);
        $cost = [
            'lo' => $summary['cost_known_part'],
            'hi' => $summary['cost_complete'] ? $summary['cost_known_part'] : null,
            'entered' => $version->lines->isNotEmpty(),
        ];
        $perM = fn (?string $total) => $total === null || ! $hasLength ? null : (string) Decimal::of($total)->dividedBy(Decimal::of($remaining), 2, RoundingMode::HalfUp);

        $variants = [
            $this->ownForces($value, $cost, $margin, $hasLength),
            $this->contractor($in, $value, $remaining, $margin, $hasLength),
            $this->exchange($in, $value, $cost, $remaining, $margin, $hasLength),
            $this->leaveInPlace($in),
        ];
        foreach ($variants as &$v) {
            $v['net_per_m_lo'] = $perM($v['net_lo']);
            $v['net_per_m_hi'] = $perM($v['net_hi']);
            $v['verdict_label'] = self::VERDICT_LABELS[$v['verdict']];
        }
        unset($v);
        $recommended = $this->recommend($variants, $value['complete']);

        $own = $variants[0];
        $exact = $value['complete'] && $cost['hi'] !== null && $cost['entered'] && $hasLength;
        // With unknown materials the known value is a lower bound: break-even and sensitivity are still shown, as
        // conservative figures (the real position can only be better), and say so
        $costKnown = $cost['hi'] !== null && $cost['entered'] && $hasLength;
        $breakEven = $costKnown ? $this->breakEven($value, $cost['hi'], $remaining) : null;
        $sensitivity = $costKnown ? $this->sensitivity($value['lo'], $value['complete'], $cost['hi'], $margin) : null;
        $exchange = $this->exchangeAnswer($version, $variants[2], $value);
        $assumptions = $this->assumptions($in, $value, $variants);

        $result = [
            'inputs' => $in,
            'currency' => $version->currency,
            'remaining_m' => $remaining,
            'route_m' => $totals['route_m'] ?? null,
            'cable_count' => $totals['cable_count'] ?? 0,
            'value_basis' => $in['value_basis'],
            'per_metre' => [
                'value_lo' => $perM($value['lo']),
                'value_complete' => $value['complete'],
                'cost_lo' => $perM($cost['lo']),
                'cost_complete' => $cost['hi'] !== null && $cost['entered'],
                'net' => $exact ? $perM(Decimal::diff($value['lo'], $cost['hi'])) : null,
                'net_lo' => $costKnown ? $perM(Decimal::diff($value['lo'], $cost['hi'])) : null,
                'coverage_percent' => $exact && ! Decimal::of($cost['hi'])->isZero() ? Decimal::percent($value['lo'], $cost['hi'], 1) : null,
                'alternative' => $value['alternative'],
            ],
            'materials' => $this->materialRows($value['rows'], $cost, $remaining),
            'costs' => collect($summary['by_category'])->map(fn ($c) => [
                'name' => $c['name'], 'amount' => $c['amount'], 'known_part' => $c['known_part'], 'complete' => $c['complete'], 'per_m' => $c['per_cable_m'],
                'share_percent' => $c['amount'] !== null && $cost['hi'] !== null && ! Decimal::of($cost['hi'])->isZero() ? Decimal::percent($c['amount'], $cost['hi'], 1) : null,
            ])->values()->all(),
            'missing' => [...$value['missing'], ...($cost['entered'] ? [] : ['Xarajat satrlari kiritilmagan']), ...($summary['unpriced_lines'] > 0 ? ["{$summary['unpriced_lines']} ta xarajat satrida narx kiritilmagan"] : []), ...($hasLength ? [] : ["Demontaj uchun qoldiq uzunlik noma'lum yoki 0"])],
            'variants' => $variants,
            'recommended' => $recommended['key'],
            'recommendation' => $recommended['text'],
            'break_even' => $breakEven,
            'sensitivity' => $sensitivity,
            'exchange' => $exchange,
            'segments' => $this->segments($version, $in['value_basis'], $cost, $margin),
            'assumptions' => $assumptions,
            'own_verdict' => $own['verdict'],
            'own_verdict_label' => $own['verdict_label'],
        ];
        $result['conclusions'] = $this->conclusions($result, $version);

        return $result;
    }

    /** @return array<string, mixed> stored inputs with defaults */
    public function inputs(DismantlingEstimateVersion $version): array
    {
        $f = $version->feasibility ?? [];

        return [
            'value_basis' => in_array($f['value_basis'] ?? null, ['metals', 'cable_whole'], true) ? $f['value_basis'] : 'metals',
            'margin_percent' => (string) ($f['margin_percent'] ?? config('aloqa.feasibility.margin_percent')),
            ...collect(EstimateService::FEASIBILITY_FIELDS)->reject(fn ($k) => in_array($k, ['value_basis', 'margin_percent'], true))
                ->mapWithKeys(fn ($k) => [$k => $f[$k] ?? null])->all(),
        ];
    }

    // ── Value of the material ───────────────────────────────────────────────

    /**
     * Value of what the remaining cable gives, on the chosen basis: separated materials (metals) or whole cable.
     *
     * @return array{rows: list<array<string, mixed>>, lo: string, complete: bool, full: string, missing: list<string>, recovery_assumed: list<string>, alternative: ?array<string, mixed>}
     */
    private function value(DismantlingEstimateVersion $version, string $basis, ?string $remaining): array
    {
        $isCable = fn (WarehouseRecoveryEstimate $r) => $r->materialType?->category === 'cable';
        $metals = $version->recovery->reject($isCable)->values();
        $cable = $version->recovery->filter($isCable)->filter(fn ($r) => $r->materialType->code === 'cable_whole')->values();

        $chosen = $this->valueOf($basis === 'cable_whole' ? $cable : $metals, $remaining);
        $other = $this->valueOf($basis === 'cable_whole' ? $metals : $cable, $remaining);
        $otherHasPrice = collect($other['rows'])->contains(fn ($r) => $r['price'] !== null);
        $chosen['alternative'] = $otherHasPrice ? [
            'basis' => $basis === 'cable_whole' ? 'metals' : 'cable_whole',
            'value_lo' => $other['lo'],
            'complete' => $other['complete'],
            'per_m' => $remaining !== null && Decimal::of($remaining)->isPositive() ? (string) Decimal::of($other['lo'])->dividedBy(Decimal::of($remaining), 2, RoundingMode::HalfUp) : null,
        ] : null;
        if ($basis === 'cable_whole' && $cable->isEmpty()) {
            $chosen['complete'] = false;
            $chosen['missing'][] = "Butun kabel material turi ma'lumotnomada yo'q";
        }

        return $chosen;
    }

    /**
     * @param  Collection<int, WarehouseRecoveryEstimate>  $rows
     * @return array{rows: list<array<string, mixed>>, lo: string, complete: bool, full: string, missing: list<string>, recovery_assumed: list<string>}
     */
    private function valueOf(Collection $rows, ?string $remaining): array
    {
        $out = [];
        $missing = [];
        $assumed = [];
        foreach ($rows as $r) {
            $theoretical = $r->theoretical_quantity !== null ? (string) $r->theoretical_quantity : null;
            $quantity = $theoretical ?? (string) ($r->theoretical_known_part ?? '0');
            // A material checked to be absent (0) adds nothing and needs no price
            $relevant = $theoretical === null || ! Decimal::of($theoretical, 3)->isZero();
            $percent = $r->expected_recovery_percent !== null ? (string) $r->expected_recovery_percent : null;
            $effective = (string) Decimal::of($quantity, 3)->multipliedBy(Decimal::of($percent ?? '100', 2))->dividedBy(100, 3, RoundingMode::HalfUp);
            $price = $r->unit_price !== null ? (string) $r->unit_price : null;
            $value = $price === null ? null : (string) Decimal::of($effective, 3)->multipliedBy(Decimal::of($price))->toScale(2, RoundingMode::HalfUp);
            $full = $price === null ? null : (string) Decimal::of($quantity, 3)->multipliedBy(Decimal::of($price))->toScale(2, RoundingMode::HalfUp);
            $name = $r->materialType->name;

            if ($relevant && $theoretical === null) {
                $missing[] = Decimal::of($quantity, 3)->isZero() ? "{$name}: tarkib noma'lum" : "{$name}: tarkib qisman noma'lum (".Format::number($quantity, 3)." {$r->unit} ma'lum qismi)";
            }
            if ($relevant && $price === null) {
                $missing[] = "{$name}: narx kiritilmagan";
            }
            if ($relevant && $percent === null) {
                $assumed[] = $name;
            }
            $out[] = [
                'material_type_id' => $r->material_type_id,
                'code' => $r->materialType->code,
                'name' => $name,
                'unit' => $r->unit,
                'theoretical' => $theoretical,
                'known_quantity' => $quantity,
                'relevant' => $relevant,
                'recovery_percent' => $percent ?? '100.00',
                'recovery_assumed' => $relevant && $percent === null,
                'quantity' => $effective,
                'price' => $price,
                'price_source' => $r->price_source,
                'price_date' => $r->price_date?->toDateString(),
                'value' => $relevant ? $value : '0.00',
                'full_value' => $relevant ? $full : '0.00',
                'complete' => ! $relevant || ($theoretical !== null && $price !== null),
            ];
        }
        $collection = collect($out);

        return [
            'rows' => $out,
            'lo' => Decimal::sum($collection->pluck('value')->filter(fn ($v) => $v !== null)),
            'complete' => $collection->isNotEmpty() && $collection->every(fn ($r) => $r['complete']),
            'full' => Decimal::sum($collection->pluck('full_value')->filter(fn ($v) => $v !== null)),
            'missing' => $missing,
            'recovery_assumed' => $assumed,
        ];
    }

    // ── Variants ────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $value
     * @param  array{lo: string, hi: ?string, entered: bool}  $cost
     * @return array<string, mixed>
     */
    private function ownForces(array $value, array $cost, BigDecimal $margin, bool $hasLength): array
    {
        $v = $this->variant('own', "O'z kuchimiz bilan (xo'jalik usuli)", "Smetadagi xarajat satrlari: ish haqi, transport, yoqilg'i, texnika va boshqalar.");
        if (! $cost['entered']) {
            return [...$v, 'verdict' => 'not_entered', 'notes' => ['Smetada xarajat satrlari yo\'q.']];
        }
        $valueHi = $value['complete'] ? $value['lo'] : null;

        return [
            ...$v,
            'income_lo' => $value['lo'], 'income_hi' => $valueHi,
            'cost_lo' => $cost['lo'], 'cost_hi' => $cost['hi'],
            ...$this->net($value['lo'], $valueHi, $cost['lo'], $cost['hi']),
            'cmp_worst' => $cost['hi'] === null ? null : Decimal::diff($value['lo'], $cost['hi']),
            'cmp_best' => Decimal::diff($value['lo'], $cost['lo']),
            'slope' => '1',
            'verdict' => $hasLength ? $this->ratioVerdict($value['lo'], $valueHi, $cost['lo'], $cost['hi'], $margin) : 'indeterminate',
            'coverage_percent' => $valueHi !== null && $cost['hi'] !== null && ! Decimal::of($cost['hi'])->isZero() ? Decimal::percent($valueHi, $cost['hi'], 1) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function contractor(array $in, array $value, ?string $remaining, BigDecimal $margin, bool $hasLength): array
    {
        $v = $this->variant('contractor', 'Pudratchi orqali', 'Demontajni pudratchi tashkilot 1 kabel-metr narxi bo\'yicha bajaradi, materiallar bizda qoladi.');
        if ($in['contractor_price_per_m'] === null) {
            return [...$v, 'verdict' => 'not_entered', 'notes' => ['Pudratchining 1 kabel-metr narxi kiritilmagan (taklif yoki tender natijasi).']];
        }
        if (! $hasLength) {
            return [...$v, 'verdict' => 'indeterminate', 'notes' => ["Qoldiq uzunlik noma'lum."]];
        }
        $cost = Decimal::sum([
            (string) Decimal::of($in['contractor_price_per_m'])->multipliedBy(Decimal::of($remaining))->toScale(2, RoundingMode::HalfUp),
            $in['contractor_supervision_cost'] ?? '0',
        ]);
        $valueHi = $value['complete'] ? $value['lo'] : null;
        $notes = [];
        if ($in['contractor_supervision_cost'] === null) {
            $notes[] = 'Pudratchi ishlarini nazorat qilish xarajati kiritilmagan — hisobga olinmagan.';
        }

        return [
            ...$v,
            'income_lo' => $value['lo'], 'income_hi' => $valueHi,
            'cost_lo' => $cost, 'cost_hi' => $cost,
            ...$this->net($value['lo'], $valueHi, $cost, $cost),
            'cmp_worst' => Decimal::diff($value['lo'], $cost),
            'cmp_best' => Decimal::diff($value['lo'], $cost),
            'slope' => '1',
            'verdict' => $this->ratioVerdict($value['lo'], $valueHi, $cost, $cost, $margin),
            'coverage_percent' => $valueHi !== null && ! Decimal::of($cost)->isZero() ? Decimal::percent($valueHi, $cost, 1) : null,
            'notes' => $notes,
        ];
    }

    /**
     * Exchange sale of the cable in the ground: the buyer dismantles and takes the material. A rational buyer pays at most
     * value − his dismantling cost; that is what makes a lot sellable.
     *
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $value
     * @param  array{lo: string, hi: ?string, entered: bool}  $cost
     * @return array<string, mixed>
     */
    private function exchange(array $in, array $value, array $cost, ?string $remaining, BigDecimal $margin, bool $hasLength): array
    {
        $v = $this->variant('exchange', "Birja savdosi (xaridor o'zi demontaj qiladi)", 'Kabel joyida turgan holda birja orqali sotiladi; demontaj xaridor hisobidan, bizning nazoratimizda.');
        if (! $hasLength) {
            return [...$v, 'verdict' => 'indeterminate', 'notes' => ["Qoldiq uzunlik noma'lum."]];
        }
        $notes = [];
        // Buyer's dismantling cost: entered, or assumed equal to ours
        if ($in['exchange_buyer_cost_per_m'] !== null) {
            $buyerLo = $buyerHi = (string) Decimal::of($in['exchange_buyer_cost_per_m'])->multipliedBy(Decimal::of($remaining))->toScale(2, RoundingMode::HalfUp);
        } elseif ($cost['entered']) {
            [$buyerLo, $buyerHi] = [$cost['lo'], $cost['hi']];
            $notes[] = 'Xaridorning demontaj xarajati bizning smetamizga teng deb olindi.';
        } else {
            return [...$v, 'verdict' => 'indeterminate', 'notes' => ["Xaridorning demontaj xarajati noma'lum: smeta satrlari yoki xaridor uchun 1 kabel-metr xarajatini kiriting."]];
        }
        $valueHi = $value['complete'] ? $value['lo'] : null;
        $maxLo = $buyerHi === null ? null : Decimal::diff($value['lo'], $buyerHi);
        $maxHi = $valueHi === null ? null : Decimal::diff($valueHi, $buyerLo);
        if ($in['exchange_buyer_margin_percent'] === null) {
            $notes[] = "Xaridor foydasi kiritilmagan: boshlang'ich narx — xaridor to'lashi mumkin bo'lgan eng yuqori narx.";
        }
        if ($in['exchange_commission_percent'] === null) {
            $notes[] = "Birja yig'imi kiritilmagan — hisobga olinmagan.";
        }
        if ($in['exchange_own_costs'] === null) {
            $notes[] = 'Bizning tayyorlash va nazorat xarajatlarimiz kiritilmagan — hisobga olinmagan.';
        }
        $proceeds = function (?string $max) use ($in): ?string {
            if ($max === null) {
                return null;
            }
            $start = Decimal::of($max)->isNegative() ? BigDecimal::zero()
                : Decimal::of($max)->multipliedBy(BigDecimal::of(100)->minus(Decimal::of($in['exchange_buyer_margin_percent'] ?? '0')))->dividedBy(100, 2, RoundingMode::HalfUp);
            $commission = $start->multipliedBy(Decimal::of($in['exchange_commission_percent'] ?? '0'))->dividedBy(100, 2, RoundingMode::HalfUp);

            return (string) $start->minus($commission)->minus(Decimal::of($in['exchange_own_costs'] ?? '0'))->toScale(2);
        };
        $start = fn (?string $max) => $max === null ? null : (Decimal::of($max)->isNegative() ? '0.00'
            : (string) Decimal::of($max)->multipliedBy(BigDecimal::of(100)->minus(Decimal::of($in['exchange_buyer_margin_percent'] ?? '0')))->dividedBy(100, 2, RoundingMode::HalfUp));
        $exact = $maxLo !== null && $maxHi !== null;

        return [
            ...$v,
            'income_lo' => $start($maxLo) ?? '0.00', 'income_hi' => $start($maxHi),
            'cost_lo' => null, 'cost_hi' => null,
            'buyer_value_lo' => $value['lo'], 'buyer_value_hi' => $valueHi,
            'buyer_cost_lo' => $buyerLo, 'buyer_cost_hi' => $buyerHi,
            'max_price_lo' => $maxLo, 'max_price_hi' => $maxHi,
            // From the lowest possible value: with unknown materials a safe (low) starting price
            'start_price' => $maxLo === null ? null : $start($maxLo),
            'start_price_per_m' => $maxLo === null ? null : (string) Decimal::of($start($maxLo))->dividedBy(Decimal::of($remaining), 2, RoundingMode::HalfUp),
            'start_price_exact' => $exact,
            'net_lo' => $proceeds($maxLo) ?? (string) Decimal::of($in['exchange_own_costs'] ?? '0')->negated()->toScale(2),
            'net_hi' => $proceeds($maxHi),
            'net_exact' => $exact,
            'cmp_worst' => $proceeds($maxLo) ?? (string) Decimal::of($in['exchange_own_costs'] ?? '0')->negated()->toScale(2),
            'cmp_best' => $proceeds(Decimal::diff($value['lo'], $buyerLo)),
            // Our share of each extra so'm of value: what is left after the buyer's margin and the exchange fee
            'slope' => (string) BigDecimal::of(100)->minus(Decimal::of($in['exchange_buyer_margin_percent'] ?? '0'))
                ->multipliedBy(BigDecimal::of(100)->minus(Decimal::of($in['exchange_commission_percent'] ?? '0')))->dividedBy(10000, 6, RoundingMode::HalfUp),
            // Whether buyers have a reason to bid: the same thresholds, from the buyer's side
            'verdict' => $this->ratioVerdict($value['lo'], $valueHi, $buyerLo, $buyerHi, $margin),
            'coverage_percent' => $valueHi !== null && $buyerHi !== null && ! Decimal::of($buyerHi)->isZero() ? Decimal::percent($valueHi, $buyerHi, 1) : null,
            'notes' => $notes,
        ];
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private function leaveInPlace(array $in): array
    {
        $v = $this->variant('leave', 'Joyida qoldirish', "Demontaj qilinmaydi: material olinmaydi, kabel joyida qoladi (o'g'irlik xavfi va nazorat xarajati saqlanadi).");
        $notes = ["Joyida qolgan kabel o'g'irlanishi mumkin — bu xavf pul bilan baholanmagan."];
        if ($in['leave_annual_cost'] !== null && $in['leave_years'] !== null) {
            $cost = (string) Decimal::of($in['leave_annual_cost'])->multipliedBy((int) $in['leave_years'])->toScale(2);
        } else {
            $cost = '0.00';
            $notes[] = "Joyida qoldirishdagi yillik nazorat/qo'riqlash xarajati kiritilmagan — 0 deb ko'rsatildi.";
        }

        $net = $this->net('0.00', '0.00', $cost, $cost);

        return [...$v, 'income_lo' => '0.00', 'income_hi' => '0.00', 'cost_lo' => $cost, 'cost_hi' => $cost, ...$net, 'cmp_worst' => $net['net_lo'], 'cmp_best' => $net['net_lo'], 'slope' => '0', 'verdict' => 'baseline', 'coverage_percent' => null, 'notes' => $notes];
    }

    /** @return array<string, mixed> */
    private function variant(string $key, string $label, string $description): array
    {
        return [
            'key' => $key, 'label' => $label, 'description' => $description,
            'income_lo' => null, 'income_hi' => null, 'cost_lo' => null, 'cost_hi' => null,
            'net_lo' => null, 'net_hi' => null, 'net_exact' => false, 'coverage_percent' => null, 'notes' => [],
            // For the recommendation: net at the lowest possible material value, with the worst / best cost, and
            // how much the net grows with each so'm of material value not yet known (own, contractor 1; exchange < 1)
            'cmp_worst' => null, 'cmp_best' => null, 'slope' => '0',
        ];
    }

    /** Net = income − cost as a range; a null bound is unbounded (an unknown part). @return array<string, mixed> */
    private function net(string $incomeLo, ?string $incomeHi, string $costLo, ?string $costHi): array
    {
        return [
            'net_lo' => $costHi === null ? null : Decimal::diff($incomeLo, $costHi),
            'net_hi' => $incomeHi === null ? null : Decimal::diff($incomeHi, $costLo),
            'net_exact' => $incomeHi !== null && $costHi !== null,
        ];
    }

    /**
     * Coverage = value / cost. Pays off when it is at least 1 + margin, does not pay off at 1 − margin or less,
     * borderline in between — decided only if it holds for every value the unknown parts may take.
     */
    private function ratioVerdict(string $valueLo, ?string $valueHi, string $costLo, ?string $costHi, BigDecimal $margin): string
    {
        $one = BigDecimal::one();
        if ($costHi !== null && Decimal::of($costHi)->isZero()) {
            return Decimal::of($valueLo)->isPositive() ? 'profitable' : 'indeterminate';
        }
        if ($costHi !== null && Decimal::of($valueLo)->isGreaterThanOrEqualTo(Decimal::of($costHi)->multipliedBy($one->plus($margin)))) {
            return 'profitable';
        }
        if ($valueHi !== null && Decimal::of($costLo)->isPositive() && Decimal::of($valueHi)->isLessThanOrEqualTo(Decimal::of($costLo)->multipliedBy($one->minus($margin)))) {
            return 'unprofitable';
        }

        return $valueHi !== null && $costHi !== null ? 'marginal' : 'indeterminate';
    }

    /**
     * The best variant only when it stays best for every value the unknowns may take. The material value not yet known
     * is the same for every variant, so it cancels out as long as the candidate gains from it at least as much as the
     * other (slope); unknown costs are taken at their worst for the candidate and their best for the others.
     *
     * @param  list<array<string, mixed>>  $variants
     * @return array{key: ?string, text: string}
     */
    private function recommend(array $variants, bool $valueComplete): array
    {
        // A lot no rational buyer takes is not an option at all: the cable would simply stay in the ground
        $compared = array_values(array_filter($variants, fn ($v) => $v['verdict'] !== 'not_entered' && $v['cmp_best'] !== null
            && ! ($v['key'] === 'exchange' && $v['verdict'] === 'unprofitable')));
        $unknown = array_values(array_filter($variants, fn ($v) => $v['verdict'] === 'not_entered'));
        // On equal nets leaving the cable in place is preferred (no work near the pipeline). A loss-making dismantling can
        // still be the best choice when leaving the cable costs more (guarding over the years).
        // A variant whose own pay-off cannot be decided is not recommended (it may only look best through unentered fees)
        $candidates = collect($compared)
            ->reject(fn ($v) => $v['verdict'] === 'indeterminate')
            ->sortBy(fn ($v) => $v['key'] === 'leave' ? 0 : 1)
            ->values();
        foreach ($candidates as $c) {
            if ($c['cmp_worst'] === null) {
                continue;
            }
            $dominates = collect($compared)->every(fn ($o) => $o['key'] === $c['key']
                || (Decimal::of($c['cmp_worst'])->isGreaterThanOrEqualTo(Decimal::of($o['cmp_best']))
                    && ($valueComplete || BigDecimal::of($c['slope'])->isGreaterThanOrEqualTo(BigDecimal::of($o['slope'])))));
            if ($dominates) {
                $text = Decimal::of($c['cmp_worst'])->isNegative() && $c['key'] !== 'leave'
                    ? "Tavsiya: {$c['label']} — barcha variantlar zararli, bunda zarar eng kam (".$this->money($c['cmp_worst']).').'
                    : "Tavsiya: {$c['label']}. Sof natija ".$this->money($c['cmp_worst']).($c['net_exact'] ? '' : ' yoki undan yuqori').'.';
                if (! $valueComplete) {
                    $text .= " Noma'lum materiallar barcha variantlarga bir xil qo'shiladi va tavsiyani o'zgartirmaydi.";
                }
                if ($unknown !== []) {
                    $text .= ' Taqqoslanmadi: '.collect($unknown)->pluck('label')->join(', ').' (ma\'lumot kiritilmagan).';
                }

                return ['key' => $c['key'], 'text' => $text];
            }
        }

        return ['key' => null, 'text' => "Eng yaxshi variantni aniqlab bo'lmaydi: noma'lum qiymatlar natijani o'zgartirishi mumkin. Yetishmayotgan ma'lumotlarni kiriting."];
    }

    // ── Break-even, sensitivity ─────────────────────────────────────────────

    /** @param array<string, mixed> $value @return array<string, mixed> */
    private function breakEven(array $value, string $cost, string $remaining): array
    {
        $v = Decimal::of($value['lo']);
        $c = Decimal::of($cost);
        $r = Decimal::of($remaining);
        $full = Decimal::of($value['full']);

        return [
            'value_per_m' => (string) $v->dividedBy($r, 2, RoundingMode::HalfUp),
            'cost_per_m' => (string) $c->dividedBy($r, 2, RoundingMode::HalfUp),
            // Highest dismantling cost per metre the material still covers
            'max_cost_per_m' => (string) $v->dividedBy($r, 2, RoundingMode::HalfUp),
            // How much material prices must change for the value to equal the cost
            'price_change_percent' => $v->isZero() ? null : $c->multipliedBy(100)->dividedBy($v, 1, RoundingMode::HalfUp)->minus(100)->toFloat(),
            // Share of the theoretical material that must reach the warehouse to cover the cost (over 100 % = never)
            'recovery_percent' => $full->isZero() ? null : $c->multipliedBy(100)->dividedBy($full, 1, RoundingMode::HalfUp)->toFloat(),
            'remaining_m' => $remaining,
            // false: unknown materials are left out, so the true break-even is better than shown
            'value_complete' => $value['complete'],
        ];
    }

    /** Net of own-forces dismantling if prices / costs change: rows = material price change, columns = cost change. @return array<string, mixed> */
    private function sensitivity(string $value, bool $valueComplete, string $cost, BigDecimal $margin): array
    {
        $rows = [];
        foreach (self::PRICE_STEPS as $p) {
            $cells = [];
            foreach (self::COST_STEPS as $c) {
                $v = (string) Decimal::of($value)->multipliedBy(100 + $p)->dividedBy(100, 2, RoundingMode::HalfUp);
                $k = (string) Decimal::of($cost)->multipliedBy(100 + $c)->dividedBy(100, 2, RoundingMode::HalfUp);
                $cells[] = ['net' => Decimal::diff($v, $k), 'verdict' => $this->ratioVerdict($v, $valueComplete ? $v : null, $k, $k, $margin)];
            }
            $rows[] = ['price_change' => $p, 'cells' => $cells];
        }

        return ['cost_steps' => self::COST_STEPS, 'rows' => $rows, 'value_complete' => $valueComplete];
    }

    // ── Exchange ────────────────────────────────────────────────────────────

    /**
     * "Can it be sold on the exchange?" — economics of the buyer plus readiness of the lot from registry data.
     * Readiness is informational: the legal procedure of an exchange sale is outside this system.
     *
     * @param  array<string, mixed>  $variant
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function exchangeAnswer(DismantlingEstimateVersion $version, array $variant, array $value): array
    {
        $cables = collect($version->snapshot['cables'] ?? []);
        $totals = $version->snapshot['totals'] ?? [];
        $check = fn (string $key, string $label, string $status, string $detail) => compact('key', 'label', 'status', 'detail');
        $usage = $cables->pluck('usage_status');
        $notInUse = $usage->isNotEmpty() && $usage->every(fn ($u) => $u === 'not_in_use');
        $inspected = $cables->pluck('inspection_status');
        $complex = $cables->where('is_complex', true)->pluck('segment_code')->unique();

        $checklist = [
            $usage->contains(null)
                ? $check('usage', 'Kabel aloqa tizimida ishlatilmasligi tasdiqlangan', 'warning', "Bu hisob-kitobda foydalanish holati yo'q — qayta hisoblang.")
                : $check('usage', 'Kabel aloqa tizimida ishlatilmasligi tasdiqlangan', $notInUse ? 'ok' : 'blocker', $notInUse
                    ? 'Barcha kabellar "ishlatilmaydi" deb tasdiqlangan.'
                    : $usage->reject(fn ($u) => $u === 'not_in_use')->count()." ta kabel ishlatiladi yoki holati noma'lum — sotib bo'lmaydi."),
            $check('inspection', 'Uzunlik inventarizatsiyada aniqlangan', $inspected->isNotEmpty() && $inspected->every(fn ($s) => $s === 'inspected') ? 'ok' : 'warning',
                $inspected->every(fn ($s) => $s === 'inspected') ? 'Barcha uchastkalar tekshirilgan.' : "Ayrim uchastkalar uzunligi hisob bo'yicha — lot hajmi aniqlashtiriladi."),
            $check('composition', "Lot tarkibi (material miqdori) ma'lum", $value['complete'] ? 'ok' : 'warning',
                $value['complete'] ? 'Material tarkibi va narxlari to\'liq.' : 'To\'liq emas: '.implode('; ', array_slice($value['missing'], 0, 4))),
            $check('quantities', "Miqdorlar bo'yicha noaniqlik yo'q", Decimal::of($totals['uncertain_m'] ?? '0')->isPositive() || ($totals['pending_historical_count'] ?? 0) > 0 ? 'warning' : 'ok',
                Decimal::of($totals['uncertain_m'] ?? '0')->isPositive() ? 'Noaniq miqdor: '.Format::metres($totals['uncertain_m']).'.' : 'Noaniq miqdor yo\'q.'),
            $check('complex', 'Murakkab uchastkalar', $complex->isEmpty() ? 'ok' : 'warning',
                $complex->isEmpty() ? "Murakkab uchastka yo'q." : $complex->join(', ').": xaridor ishlari mutaxassislar ko'rigi va nazoratimizda bo'lishi shart."),
            $check('pipeline', 'Gaz quvuri yaqinidagi ishlar', 'info', 'Xaridor ishlari ekspluatatsiya qiluvchi tashkilot ruxsati, naryad-dopusk va bizning nazoratimizda bajariladi.'),
            $check('prices', 'Narxlarni buxgalteriya tekshirgan', $version->prices_checked_at !== null ? 'ok' : 'warning',
                $version->prices_checked_at !== null ? 'Tekshirilgan.' : 'Hali tekshirilmagan.'),
            $check('approval', 'Smeta tasdiqlangan', $version->status === EstimateStatus::Approved ? 'ok' : 'warning',
                $version->status === EstimateStatus::Approved ? 'Tasdiqlangan.' : 'Tasdiqlanmagan.'),
        ];
        $blockers = collect($checklist)->where('status', 'blocker');
        $answer = match ($variant['verdict']) {
            'indeterminate' => 'unknown',
            'unprofitable' => 'no',
            'profitable' => $blockers->isEmpty() ? 'yes' : 'conditional',
            'marginal' => 'conditional',
            default => 'unknown',
        };
        $metal = collect($value['rows'])->filter(fn ($r) => $r['unit'] === 'kg' && $r['relevant']);
        // A starting price is stated only for a lot buyers would bid on
        $start = $answer !== 'no' && ($variant['start_price'] ?? null) !== null && Decimal::of($variant['start_price'])->isPositive();

        return [
            'answer' => $answer,
            'answer_label' => self::EXCHANGE_ANSWERS[$answer],
            'text' => match ($answer) {
                'yes' => "Xaridor uchun material qiymati demontaj xarajatidan sezilarli yuqori: lotni boshlang'ich narx bilan birjaga chiqarish mumkin.",
                'conditional' => $variant['verdict'] === 'marginal'
                    ? 'Xaridor foydasi juda kichik: lot past narxda sotilishi yoki xaridor topilmasligi mumkin.'
                    : 'Iqtisodiy jihatdan foydali, lekin avval: '.$blockers->pluck('detail')->join(' '),
                'no' => "Material qiymati demontaj xarajatini qoplamaydi: xaridor bunday lotni ijobiy narxda olmaydi (yoki faqat to'lov evaziga demontaj qiladi).",
                default => "Material qiymati yoki demontaj xarajati noma'lum: avval yetishmayotgan ma'lumotlarni kiriting.",
            },
            'start_price' => $start ? $variant['start_price'] : null,
            'start_price_per_m' => $start ? $variant['start_price_per_m'] : null,
            'start_price_exact' => $start && $variant['start_price_exact'],
            'max_price' => $variant['max_price_lo'] ?? null,
            'lot_metal_kg' => $metal->isEmpty() ? null : Decimal::sum($metal->pluck('quantity'), 3),
            'lot_metal_complete' => $metal->every(fn ($r) => $r['theoretical'] !== null),
            'checklist' => $checklist,
            'disclaimer' => 'Bu faqat iqtisodiy asoslash. Birja savdosiga chiqarish tartibi, hujjatlari va ruxsatlari amaldagi qonunchilik va kompaniya tartibiga muvofiq hal qilinadi.',
        ];
    }

    // ── Tables ──────────────────────────────────────────────────────────────

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array{lo: string, hi: ?string, entered: bool}  $cost
     * @return list<array<string, mixed>>
     */
    private function materialRows(array $rows, array $cost, ?string $remaining): array
    {
        $hasLength = $remaining !== null && Decimal::of($remaining)->isPositive();

        return collect($rows)->filter(fn ($r) => $r['relevant'])->map(fn ($r) => [
            ...$r,
            'quantity_per_m' => $hasLength ? (string) Decimal::of($r['quantity'], 3)->dividedBy(Decimal::of($remaining), 4, RoundingMode::HalfUp) : null,
            'value_per_m' => $hasLength && $r['value'] !== null ? (string) Decimal::of($r['value'])->dividedBy(Decimal::of($remaining), 2, RoundingMode::HalfUp) : null,
            // What this material alone pays of the dismantling cost
            // Only a fully known material: an unknown composition is never shown as covering 0 %
            'cost_share_percent' => $r['complete'] && $r['value'] !== null && $cost['hi'] !== null && $cost['entered'] && ! Decimal::of($cost['hi'])->isZero() ? Decimal::percent($r['value'], $cost['hi'], 1) : null,
        ])->sortByDesc(fn ($r) => (float) ($r['value'] ?? 0))->values()->all();
    }

    /**
     * Per segment: its cable metres and material, with the average cost per metre of the estimate.
     *
     * @param  array{lo: string, hi: ?string, entered: bool}  $cost
     * @return list<array<string, mixed>>
     */
    private function segments(DismantlingEstimateVersion $version, string $basis, array $cost, BigDecimal $margin): array
    {
        $cables = collect($version->snapshot['cables'] ?? []);
        $remaining = $version->snapshot['totals']['remaining_m'] ?? null;
        if ($cables->isEmpty()) {
            return [];
        }
        $recovery = $version->recovery->keyBy(fn ($r) => $r->materialType->code);
        $costPerM = $cost['entered'] && $cost['hi'] !== null && $remaining !== null && Decimal::of($remaining)->isPositive()
            ? Decimal::of($cost['hi'])->dividedBy(Decimal::of($remaining), 4, RoundingMode::HalfUp) : null;

        // Value of one metre of one cable, on the chosen basis; null part when composition or price is unknown
        $perMetre = function (array $c) use ($basis, $recovery): array {
            $parts = $basis === 'cable_whole'
                ? [isset($recovery['cable_whole']) ? ['qty' => '1', 'r' => $recovery['cable_whole']] : ['qty' => null, 'r' => null]]
                : $recovery->reject(fn ($r) => $r->materialType->category === 'cable')->map(fn ($r) => ['qty' => $c['per_metre'][$r->materialType->code] ?? null, 'r' => $r])->values()->all();
            $known = BigDecimal::zero();
            $complete = true;
            foreach ($parts as $p) {
                if ($p['qty'] !== null && Decimal::of($p['qty'], 6)->isZero()) {
                    continue;
                }
                if ($p['qty'] === null || $p['r']?->unit_price === null) {
                    $complete = false;

                    continue;
                }
                $known = $known->plus(Decimal::of($p['qty'], 6)->multipliedBy(Decimal::of((string) ($p['r']->expected_recovery_percent ?? '100')))
                    ->dividedBy(100, 6, RoundingMode::HalfUp)->multipliedBy(Decimal::of((string) $p['r']->unit_price)));
            }

            return ['value' => $known, 'complete' => $complete];
        };

        return $cables->groupBy('segment_code')->map(function (Collection $group, string $code) use ($perMetre, $costPerM, $margin) {
            $length = $group->pluck('remaining_m');
            $lengthKnown = ! $length->contains(null);
            $metres = Decimal::sum($length->filter(fn ($v) => $v !== null));
            $value = BigDecimal::zero();
            $complete = $lengthKnown;
            foreach ($group as $c) {
                if ($c['remaining_m'] === null) {
                    continue;
                }
                $pm = $perMetre($c);
                $complete = $complete && $pm['complete'];
                $value = $value->plus($pm['value']->multipliedBy(Decimal::of($c['remaining_m'])));
            }
            $value = (string) $value->toScale(2, RoundingMode::HalfUp);
            $segmentCost = $costPerM === null ? null : (string) $costPerM->multipliedBy(Decimal::of($metres))->toScale(2, RoundingMode::HalfUp);
            $hasMetres = Decimal::of($metres)->isPositive();

            return [
                'segment_code' => $code,
                'line' => $group->first()['line_registry_number'] ?? null,
                'cable_count' => $group->count(),
                'remaining_m' => $lengthKnown ? $metres : null,
                'value' => $complete ? $value : null,
                'value_known_part' => $value,
                'value_per_m' => $hasMetres ? (string) Decimal::of($value)->dividedBy(Decimal::of($metres), 2, RoundingMode::HalfUp) : null,
                'cost' => $segmentCost,
                'net' => $complete && $segmentCost !== null ? Decimal::diff($value, $segmentCost) : null,
                'net_lo' => $segmentCost !== null ? Decimal::diff($value, $segmentCost) : null,
                'verdict' => ! $hasMetres || $segmentCost === null ? 'indeterminate'
                    : $this->ratioVerdict($value, $complete ? $value : null, $segmentCost, $segmentCost, $margin),
                'is_complex' => $group->contains(fn ($c) => ($c['is_complex'] ?? false) === true),
                'risk_level' => $group->pluck('risk_level')->filter()->sortByDesc(fn ($r) => ['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4][$r] ?? 0)->first(),
                'left_in_place' => $group->every(fn ($c) => $c['left_in_place'] ?? false),
            ];
        })->values()->map(fn ($s) => [...$s, 'verdict_label' => self::VERDICT_LABELS[$s['verdict']]])->all();
    }

    // ── Text ────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $value
     * @param  list<array<string, mixed>>  $variants
     * @return list<string>
     */
    private function assumptions(array $in, array $value, array $variants): array
    {
        $list = [];
        if ($value['recovery_assumed'] !== []) {
            $list[] = 'Omborga yetib borish ulushi kiritilmagan materiallar uchun 100 % olindi ('.implode(', ', $value['recovery_assumed']).') — bu eng optimistik holat; amalda yo\'qotishlar bo\'ladi.';
        }
        $list[] = $in['value_basis'] === 'cable_whole'
            ? 'Qiymat butun kabel narxi bo\'yicha (metallarga ajratilmasdan) hisoblandi.'
            : 'Qiymat kabel tarkibidagi materiallar (metallarga ajratib topshirish) narxi bo\'yicha hisoblandi; ajratish xarajati smeta satrlarida bo\'lishi kerak.';
        $list[] = "Xulosa chegarasi ±{$in['margin_percent']} %: qiymat xarajatdan shuncha yuqori bo'lsa \"o'zini oqlaydi\", shuncha past bo'lsa \"o'zini oqlamaydi\", oraliqda \"chegarada\".";
        foreach ($variants as $v) {
            foreach ($v['notes'] as $n) {
                if (str_contains($n, 'kiritilmagan') || str_contains($n, 'deb olindi')) {
                    $list[] = "{$v['label']}: {$n}";
                }
            }
        }

        return $list;
    }

    /**
     * Plain-language conclusion for management, built only from the figures above.
     *
     * @param  array<string, mixed>  $r
     * @return list<string>
     */
    private function conclusions(array $r, DismantlingEstimateVersion $version): array
    {
        $out = [];
        $pm = $r['per_metre'];
        $own = $r['variants'][0];
        $currency = $r['currency'];
        if ($pm['value_lo'] !== null && $pm['cost_lo'] !== null && $own['verdict'] !== 'not_entered') {
            $value = ($pm['value_complete'] ? '' : 'kamida ').$this->money($pm['value_lo'], $currency);
            $cost = ($pm['cost_complete'] ? '' : 'kamida ').$this->money($pm['cost_lo'], $currency);
            $sentence = "1 metr kabeldan {$value} qiymatli material olinadi, 1 metrni demontaj qilishga {$cost} sarflanadi";
            $out[] = $sentence.match ($own['verdict']) {
                'profitable' => ": o'z kuchimiz bilan demontaj o'zini oqlaydi".($pm['net'] !== null ? ' (har metrdan +'.$this->money($pm['net'], $currency).')' : '').'.',
                'unprofitable' => ": o'z kuchimiz bilan demontaj o'zini oqlamaydi".($pm['net'] !== null ? ' (har metrdan '.$this->money((string) Decimal::of($pm['net'])->abs(), $currency).' zarar)' : '').'.',
                'marginal' => ': natija zararsizlik chegarasida (qoplash '.$this->pct($pm['coverage_percent'])."), kichik narx o'zgarishi natijani o'zgartiradi.",
                default => ". Ma'lumot to'liq emasligi sababli xulosa aniq emas.",
            };
        } elseif ($own['verdict'] === 'not_entered') {
            $out[] = "Smetada xarajat satrlari yo'q: demontaj xarajatini kiriting, shundan keyin solishtirish mumkin.";
        }

        $materials = collect($r['materials'])->filter(fn ($m) => $m['cost_share_percent'] !== null);
        if ($materials->isNotEmpty()) {
            $out[] = 'Har bir material xarajatning qancha qismini qoplaydi: '.$materials->map(fn ($m) => "{$m['name']} ".$this->pct($m['cost_share_percent']))->join(', ').'.';
        }
        if ($r['break_even'] !== null) {
            $b = $r['break_even'];
            // With unknown materials the figures come from the known part only: they are upper limits of what is
            // needed, so only the "it is enough" direction may be stated
            $complete = $b['value_complete'];
            $known = $complete ? '' : 'Faqat ma\'lum materiallar hisobida: ';
            if ($b['price_change_percent'] !== null && $b['price_change_percent'] > 0) {
                $out[] = $complete
                    ? "O'zini oqlashi uchun material narxlari kamida ".$this->pct($b['price_change_percent']).' oshishi yoki 1 metr demontaj xarajati '.$this->money($b['max_cost_per_m'], $currency).' dan oshmasligi kerak.'
                    : $known.'narxlar '.$this->pct($b['price_change_percent']).' oshsa yoki 1 metr demontaj xarajati '.$this->money($b['max_cost_per_m'], $currency)." gacha tushsa, xarajat albatta qoplanadi; noma'lum materiallar bu chegarani yaxshilaydi.";
            } elseif ($b['price_change_percent'] !== null) {
                $out[] = ($complete ? 'Material' : $known.'material').' narxlari '.$this->pct(abs($b['price_change_percent'])).' gacha tushsa ham xarajat qoplanadi.';
            }
            if ($b['recovery_percent'] !== null) {
                if ($complete) {
                    $out[] = $b['recovery_percent'] > 100
                        ? 'Hatto materialning 100 % i omborga yetib borsa ham xarajat qoplanmaydi (kerak: '.$this->pct($b['recovery_percent']).').'
                        : 'Xarajat qoplanishi uchun nazariy materialning kamida '.$this->pct($b['recovery_percent']).' i omborga topshirilishi kerak.';
                } else {
                    $out[] = $b['recovery_percent'] > 100
                        ? $known."ularning 100 % i topshirilganda ham xarajat qoplanmaydi — natija noma'lum materiallar qiymatiga bog'liq."
                        : $known.'nazariy materialning '.$this->pct($b['recovery_percent']).' i omborga yetib borsa xarajat qoplanadi.';
                }
            }
        }
        if ($r['per_metre']['alternative'] !== null && $r['per_metre']['alternative']['per_m'] !== null) {
            $alt = $r['per_metre']['alternative'];
            $out[] = ($alt['basis'] === 'cable_whole' ? 'Butun kabel sifatida' : 'Metallarga ajratib').' topshirilsa 1 metr qiymati '.($alt['complete'] ? '' : 'kamida ').$this->money($alt['per_m'], $currency).' bo\'ladi.';
        }
        $segments = collect($r['segments']);
        $good = $segments->where('verdict', 'profitable');
        $bad = $segments->where('verdict', 'unprofitable');
        if ($good->isNotEmpty() && $bad->isNotEmpty()) {
            $out[] = "Uchastkalar bo'yicha farq bor: o'zini oqlaydi — ".$good->pluck('segment_code')->join(', ').'; oqlamaydi — '.$bad->pluck('segment_code')->join(', ').'. Bosqichma-bosqich (faqat foydali uchastkalar) varianti alohida smeta sifatida ko\'rib chiqilishi mumkin.';
        }
        $out[] = 'Birja savdosi: '.$r['exchange']['answer_label'].'. '.$r['exchange']['text'];
        if ($r['exchange']['start_price'] !== null) {
            $out[] = "Taxminiy boshlang'ich narx: ".($r['exchange']['start_price_exact'] ? '' : 'kamida ').$this->money($r['exchange']['start_price'], $currency)
                .' ('.$this->money($r['exchange']['start_price_per_m'], $currency).'/m)'.($r['exchange']['start_price_exact'] ? '.' : " — noma'lum materiallarsiz hisoblangan.");
        }
        $out[] = $r['recommendation'];
        $out[] = 'Bu hisob-kitob taxminiy (smeta); yakuniy qaror rahbariyat tomonidan, xavfsizlik talablari va amaldagi tartibga muvofiq qabul qilinadi.';

        return $out;
    }

    private function pct(float|int|null $value): string
    {
        return $value === null ? '—' : Format::number($value, 1).' %';
    }

    private function money(?string $value, string $currency = 'UZS'): string
    {
        $label = $currency === 'UZS' ? "so'm" : $currency;

        return $value === null ? '—' : Format::number($value, 2)." {$label}";
    }
}

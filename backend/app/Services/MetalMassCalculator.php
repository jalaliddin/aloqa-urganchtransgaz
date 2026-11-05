<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CompositionStatus;
use App\Enums\DismantlingEventType;
use App\Enums\MetalCalculationTrigger;
use App\Models\CableIncident;
use App\Models\CableLine;
use App\Models\CableMetalComposition;
use App\Models\CableSegment;
use App\Models\DismantlingOrder;
use App\Models\MaterialItem;
use App\Models\MaterialType;
use App\Models\MetalMassCalculation;
use App\Models\ParallelCableInstance;
use App\Models\User;
use App\Support\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Theoretical quantity of every composition material: cable metres × quantity per metre.
 *
 * Rules:
 * - Materials come from the dictionary (aluminium, lead, copper and any type added later).
 * - Each cable takes, per material, the most specific approved version that has a line for it:
 *   parallel cable → segment → line → cable type (the cable's own type, otherwise the line's).
 *   No line = the level says nothing (inherit); a line with NULL = unknown at that level, never 0.
 * - Lengths are cable metres: each parallel cable runs the segment's route (CableLengthService).
 * - An unknown quantity per metre or length gives an unknown (null) result; totals with unknown
 *   parts are returned as incomplete and must not be presented as reliable.
 * - Theoretical, dismantling-act and warehouse quantities are separate figures; nothing here
 *   writes one into another.
 */
final class MetalMassCalculator
{
    private const SCALE = 3;

    private const CHAIN = ['parallel_cable', 'cable_segment', 'cable_line', 'cable_type'];

    public function __construct(private readonly CableLengthService $lengths) {}

    /** @return EloquentCollection<int, MaterialType> */
    public function materials(): EloquentCollection
    {
        return MaterialType::forComposition();
    }

    /**
     * Effective composition line per cable and material (bulk: one query for all versions).
     *
     * @param  Collection<int, ParallelCableInstance>  $cables
     * @param  array<int, ?int>  $typeOverride  cable id => cable type to use instead (e.g. recorded with an incident)
     * @return array<int, array<int, array{quantity: ?string, known: bool, scope: ?string, composition_id: ?int}>>
     */
    public function resolve(Collection $cables, array $typeOverride = []): array
    {
        if ($cables->isEmpty()) {
            return [];
        }

        $cables = new EloquentCollection($cables->all());
        $cables->loadMissing('segment.cableLine:id,cable_type_id,organization_id');
        $chains = $cables->mapWithKeys(fn (ParallelCableInstance $c) => [$c->id => [
            'parallel_cable' => $c->id,
            'cable_segment' => $c->cable_segment_id,
            'cable_line' => $c->segment?->cable_line_id,
            'cable_type' => array_key_exists($c->id, $typeOverride) ? $typeOverride[$c->id] : ($c->cable_type_id ?? $c->segment?->cableLine?->cable_type_id),
        ]]);

        $versions = CableMetalComposition::query()
            ->where('status', CompositionStatus::Approved->value)
            ->where(function ($q) use ($chains): void {
                foreach (self::CHAIN as $scope) {
                    $ids = $chains->pluck($scope)->filter()->unique()->values();
                    if ($ids->isNotEmpty()) {
                        $q->orWhere(fn ($w) => $w->where('scope_type', $scope)->whereIn('scope_id', $ids));
                    }
                }
            })
            ->with('items')
            ->get()
            ->keyBy(fn (CableMetalComposition $c) => $c->scope_type.':'.$c->scope_id);

        $result = [];
        foreach ($chains as $cableId => $chain) {
            foreach ($this->materials() as $material) {
                $found = ['quantity' => null, 'known' => false, 'scope' => null, 'composition_id' => null];
                foreach (self::CHAIN as $scope) {
                    $version = $chain[$scope] ? ($versions[$scope.':'.$chain[$scope]] ?? null) : null;
                    $item = $version?->itemFor($material->id);
                    if ($item !== null) {
                        $quantity = $item->quantity_per_m === null ? null : (string) $item->quantity_per_m;
                        $found = ['quantity' => $quantity, 'known' => $quantity !== null, 'scope' => $scope, 'composition_id' => $version->id];
                        break;
                    }
                }
                $result[$cableId][$material->id] = $found;
            }
        }

        return $result;
    }

    /** Theoretical quantity; null when either factor is unknown. */
    public function mass(?string $lengthM, ?string $perMetre): ?string
    {
        if ($lengthM === null || $perMetre === null) {
            return null;
        }

        return (string) BigDecimal::of($lengthM)->multipliedBy(BigDecimal::of($perMetre))->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * One cable over a length (its route by default).
     *
     * @param  array<int, array{quantity: ?string, known: bool, scope: ?string, composition_id: ?int}>  $resolved
     * @return array<string, mixed>
     */
    public function forCable(ParallelCableInstance $cable, array $resolved, ?string $lengthM = null): array
    {
        $length = $lengthM ?? $this->lengths->perCable($cable->segment);
        $materials = [];
        foreach ($this->materials() as $material) {
            $r = $resolved[$material->id];
            $value = $this->mass($length, $r['quantity']);
            $materials[$material->code] = [
                ...$this->describe($material),
                'quantity_per_m' => $r['quantity'],
                'theoretical' => $value,
                'known' => $value !== null,
                'scope' => $r['scope'],
                'composition_id' => $r['composition_id'],
            ];
        }

        return [
            'cable_id' => $cable->id,
            'name' => $cable->displayName(),
            'length_m' => $length,
            'complete' => collect($materials)->every(fn ($m) => $m['known']),
            'materials' => $materials,
        ];
    }

    /**
     * A segment: the sum over its parallel cables (cable metres = route × cables).
     *
     * @param  array<int, array<int, array<string, mixed>>>|null  $resolved  from resolve() for its cables
     * @return array<string, mixed>
     */
    public function forSegment(CableSegment $segment, ?array $resolved = null): array
    {
        $cables = $segment->cables;
        $resolved ??= $this->resolve($cables);
        $rows = $cables->map(fn (ParallelCableInstance $c) => $this->forCable($c->setRelation('segment', $segment), $resolved[$c->id]))->values();

        $materials = [];
        foreach ($this->materials() as $material) {
            $parts = $rows->map(fn ($row) => $row['materials'][$material->code]);
            $known = $parts->every(fn ($p) => $p['known']) && $parts->isNotEmpty();
            $perMetre = $parts->pluck('quantity_per_m')->unique();
            $scopes = $parts->pluck('scope')->unique();
            $materials[$material->code] = [
                ...$this->describe($material),
                // One value when every cable has the same; otherwise null with "mixed"
                'quantity_per_m' => $perMetre->count() === 1 ? $perMetre->first() : null,
                'mixed' => $perMetre->count() > 1,
                'theoretical' => $known ? Decimal::sum($parts->pluck('theoretical'), self::SCALE) : null,
                'known_part' => Decimal::sum($parts->pluck('theoretical')->filter(fn ($v) => $v !== null), self::SCALE),
                'known' => $known,
                'scope' => $scopes->count() === 1 ? $scopes->first() : null,
                'composition_id' => $parts->pluck('composition_id')->unique()->count() === 1 ? $parts->first()['composition_id'] : null,
            ];
        }

        return [
            'segment_id' => $segment->id,
            'code' => $segment->code,
            'length_m' => $this->lengths->route($segment),
            'parallel_cable_count' => $segment->parallel_cable_count,
            'physical_length_m' => $this->lengths->physical($segment),
            'complete' => collect($materials)->every(fn ($m) => $m['known']),
            'materials' => $materials,
            'cables' => $rows->all(),
        ];
    }

    /**
     * Segment rows and per-material totals for a line.
     *
     * @return array{segments: list<array<string, mixed>>, totals: array<string, array<string, mixed>>, complete: bool}
     */
    public function forLine(CableLine $line): array
    {
        return $this->summarise($line->segments()->with(['cables', 'cableLine:id,cable_type_id,organization_id'])->get());
    }

    /**
     * @param  Collection<int, CableSegment>  $segments
     * @return array{segments: list<array<string, mixed>>, totals: array<string, array<string, mixed>>, complete: bool}
     */
    public function summarise(Collection $segments): array
    {
        $segments = new EloquentCollection($segments->all());
        $segments->loadMissing(['cables', 'cableLine:id,cable_type_id,organization_id']);
        $cables = $segments->flatMap(fn (CableSegment $s) => $s->cables->each(fn ($c) => $c->setRelation('segment', $s)));
        $resolved = $this->resolve($cables);

        $totals = [];
        foreach ($this->materials() as $material) {
            $totals[$material->code] = [...$this->describe($material), 'known' => '0.000', 'complete' => true, 'unknown_segments' => []];
        }

        $rows = [];
        foreach ($segments as $segment) {
            $row = $this->forSegment($segment, $resolved);
            $rows[] = $row;
            foreach ($row['materials'] as $code => $values) {
                $totals[$code]['known'] = Decimal::sum([$totals[$code]['known'], $values['known_part']], self::SCALE);
                if (! $values['known']) {
                    $totals[$code]['complete'] = false;
                    $totals[$code]['unknown_segments'][] = $segment->code;
                }
            }
        }

        return [
            'segments' => $rows,
            'totals' => $totals,
            'complete' => collect($totals)->every(fn ($t) => $t['complete']),
        ];
    }

    /**
     * Theoretical (for the extracted cable metres), dismantling-act and warehouse quantities of an order,
     * with differences per material. Missing figures stay null.
     *
     * @return array<string, mixed>
     */
    public function orderBalance(DismantlingOrder $order): array
    {
        $cables = $order->cables()->with(['segment.cableLine:id,cable_type_id,organization_id'])->get();
        $resolved = $this->resolve($cables);
        $tolerance = app(SettingsService::class)->metalTolerancePercent();
        $plannedBySegment = $order->segments()->get()->mapWithKeys(fn (CableSegment $s) => [$s->id => $s->pivot->planned_length_m]);

        // Extracted cable metres per cable from progress records; the rest is unassigned
        $progress = $order->events()->where('type', DismantlingEventType::Progress->value)->get();
        $assigned = $progress->whereNotNull('parallel_cable_instance_id')->groupBy('parallel_cable_instance_id')
            ->map(fn ($events) => Decimal::sum($events->pluck('extracted_length_m')));
        $unassigned = Decimal::diff($order->actual_length_m, Decimal::sum($assigned->values()));
        if (Decimal::of($unassigned)->isNegative()) {
            $unassigned = '0.00';
        }

        $acts = $order->actMaterials()->get()->keyBy('material_type_id');
        $warehouse = $this->warehouseQuantities($order);
        $materials = [];

        foreach ($this->materials() as $material) {
            $perMetre = fn (ParallelCableInstance $c) => $resolved[$c->id][$material->id]['quantity'];
            $cablesInSegment = $cables->countBy('cable_segment_id');

            $planned = $this->sumKnown($cables->map(function (ParallelCableInstance $c) use ($perMetre, $plannedBySegment, $cablesInSegment) {
                $segmentPlan = $plannedBySegment[$c->cable_segment_id] ?? null;
                $length = $segmentPlan !== null
                    ? (string) Decimal::of((string) $segmentPlan)->dividedBy($cablesInSegment[$c->cable_segment_id], 2, RoundingMode::HalfUp)
                    : $this->lengths->perCable($c->segment);

                return $this->mass($length, $perMetre($c)) ?? false;
            }));

            // Extracted: per cable, plus the unassigned part only if every cable has the same known value
            $parts = $cables->map(fn (ParallelCableInstance $c) => isset($assigned[$c->id])
                ? ($this->mass($assigned[$c->id], $perMetre($c)) ?? false)
                : '0.000');
            $values = $cables->map($perMetre)->unique();
            if (! Decimal::of($unassigned)->isZero()) {
                $parts->push($values->count() === 1 && $values->first() !== null ? $this->mass($unassigned, $values->first()) : false);
            }
            $extracted = $this->sumKnown($parts);

            $act = isset($acts[$material->id]) ? (string) $acts[$material->id]->quantity : null;
            $stock = $warehouse[$material->id];
            $theory = $extracted['complete'] ? $extracted['value'] : null;

            $materials[$material->code] = [
                ...$this->describe($material),
                'theoretical_planned' => $planned['complete'] ? $planned['value'] : null,
                'theoretical' => $theory,
                'theoretical_known_part' => $extracted['value'],
                'theoretical_complete' => $extracted['complete'],
                'act' => $act,
                'warehouse' => $stock,
                'act_vs_theoretical' => $this->difference($act, $theory, $tolerance),
                'warehouse_vs_act' => $this->difference($stock, $act, $tolerance),
                'warehouse_vs_theoretical' => $this->difference($stock, $theory, $tolerance),
            ];
        }

        return [
            'extracted_length_m' => (string) $order->actual_length_m,
            'unassigned_length_m' => $unassigned,
            'tolerance_percent' => $tolerance,
            'act_recorded_at' => $order->act_masses_recorded_at?->toIso8601String(),
            'materials' => $materials,
        ];
    }

    /**
     * Accepted warehouse quantity per composition material (in the material's own unit) for an order;
     * null when nothing has been received yet.
     *
     * @return array<int, ?string>
     */
    public function warehouseQuantities(DismantlingOrder $order): array
    {
        $hasReceipts = $order->materialReceipts()->exists();
        $items = MaterialItem::query()
            ->whereHas('receipt', fn ($q) => $q->where('dismantling_order_id', $order->id))
            ->get(['material_type_id', 'unit', 'accepted_quantity']);

        $result = [];
        foreach ($this->materials() as $material) {
            $result[$material->id] = $hasReceipts
                ? Decimal::sum($items->filter(fn ($i) => $i->material_type_id === $material->id && $i->unit->value === $material->unit)->pluck('accepted_quantity'), self::SCALE)
                : null;
        }

        return $result;
    }

    /**
     * Difference "actual − reference" and % of the reference; null when either is unknown.
     *
     * @return array{value: ?string, percent: ?float, exceeds: ?bool}
     */
    public function difference(?string $actual, ?string $reference, float $tolerancePercent): array
    {
        if ($actual === null || $reference === null) {
            return ['value' => null, 'percent' => null, 'exceeds' => null];
        }

        $value = Decimal::diff($actual, $reference, self::SCALE);
        $zero = Decimal::of($reference, self::SCALE)->isZero();

        return [
            'value' => $value,
            'percent' => $zero ? null : Decimal::percent($value, $reference, 2),
            'exceeds' => $zero ? ! Decimal::of($value, self::SCALE)->isZero() : Decimal::exceedsTolerance($reference, $actual, 0, $tolerancePercent, self::SCALE),
        ];
    }

    /**
     * Theoretical material in a stolen / missing part: its own length × the quantity per metre of its cable
     * (or, without a named cable, the value all cables of the segment share), with the cable type recorded
     * with the incident. Reported separately — never added to dismantled or warehouse quantities.
     *
     * @return array<string, mixed>
     */
    public function forIncident(CableIncident $incident): array
    {
        return $this->forIncidents(collect([$incident]))[$incident->id];
    }

    /**
     * @param  Collection<int, CableIncident>  $incidents
     * @return array<int, array<string, mixed>> keyed by incident id
     */
    public function forIncidents(Collection $incidents): array
    {
        $incidents = new EloquentCollection($incidents->all());
        $incidents->loadMissing(['segment.cables', 'cableLine:id,cable_type_id,organization_id']);
        $result = [];

        foreach ($incidents as $incident) {
            $segment = $incident->segment->setRelation('cableLine', $incident->cableLine);
            $cables = $incident->parallel_cable_instance_id
                ? $segment->cables->where('id', $incident->parallel_cable_instance_id)->values()
                : $segment->cables;
            $cables->each(fn ($c) => $c->setRelation('segment', $segment));
            // The type at registration time for cables that follow the line
            $override = $cables->filter(fn ($c) => $c->cable_type_id === null)->mapWithKeys(fn ($c) => [$c->id => $incident->cable_type_id ?? $segment->cableLine->cable_type_id])->all();
            $resolved = $this->resolve($cables, $override);

            $materials = [];
            foreach ($this->materials() as $material) {
                $values = $cables->map(fn ($c) => $resolved[$c->id][$material->id]['quantity'])->unique();
                $perMetre = $values->count() === 1 ? $values->first() : null;
                $value = $this->mass((string) $incident->length_m, $perMetre);
                $materials[$material->code] = [...$this->describe($material), 'quantity_per_m' => $perMetre, 'theoretical' => $value, 'known' => $value !== null];
            }

            $result[$incident->id] = [
                'length_m' => (string) $incident->length_m,
                'complete' => collect($materials)->every(fn ($m) => $m['known']),
                'materials' => $materials,
            ];
        }

        return $result;
    }

    /** Stores a calculation snapshot for a segment (history when length or composition changes). */
    public function snapshotSegment(CableSegment $segment, MetalCalculationTrigger $trigger, ?User $user = null, array $details = []): MetalMassCalculation
    {
        $segment->loadMissing(['cables', 'cableLine:id,cable_type_id,organization_id']);
        $calc = $this->forSegment($segment);

        return $segment->massCalculations()->create([
            'composition_id' => collect($calc['materials'])->pluck('composition_id')->filter()->unique()->count() === 1
                ? collect($calc['materials'])->pluck('composition_id')->filter()->first()
                : null,
            'trigger' => $trigger,
            'length_m' => $calc['physical_length_m'],
            'materials' => $this->snapshotMaterials($calc['materials'], 'theoretical'),
            'is_complete' => $calc['complete'],
            'details' => ['route_length_m' => $calc['length_m'], 'parallel_cable_count' => $calc['parallel_cable_count'], ...$details],
            'calculated_by' => ($user ?? Auth::user())?->id,
        ]);
    }

    /**
     * History entry when a segment's length or cable count changes (only if a composition applies to it).
     *
     * @param  array<string, mixed>  $previous  length figures before the change
     */
    public function recordLengthChange(CableSegment $segment, array $previous): void
    {
        $segment->loadMissing(['cables', 'cableLine:id,cable_type_id,organization_id']);
        $resolved = $this->resolve($segment->cables->each(fn ($c) => $c->setRelation('segment', $segment)));
        if (! collect($resolved)->flatten(1)->contains(fn ($r) => $r['scope'] !== null)) {
            return;
        }

        $this->snapshotSegment($segment, MetalCalculationTrigger::LengthChanged, null, ['previous' => $previous]);
    }

    public function snapshotOrder(DismantlingOrder $order, MetalCalculationTrigger $trigger, ?User $user = null): MetalMassCalculation
    {
        $balance = $this->orderBalance($order);

        return $order->massCalculations()->create([
            'trigger' => $trigger,
            'length_m' => $order->actual_length_m,
            'materials' => $this->snapshotMaterials($balance['materials'], 'theoretical'),
            'is_complete' => collect($balance['materials'])->every(fn ($m) => $m['theoretical_complete']),
            'details' => ['balance' => $balance['materials']],
            'calculated_by' => ($user ?? Auth::user())?->id,
        ]);
    }

    /** @return array{material_type_id: int, code: string, name: string, unit: string} */
    private function describe(MaterialType $material): array
    {
        return ['material_type_id' => $material->id, 'code' => $material->code, 'name' => $material->name, 'unit' => $material->unit];
    }

    /**
     * @param  array<string, array<string, mixed>>  $materials
     * @return array<string, array<string, mixed>>
     */
    private function snapshotMaterials(array $materials, string $key): array
    {
        return array_map(fn ($m) => [
            'material_type_id' => $m['material_type_id'],
            'unit' => $m['unit'],
            'quantity_per_m' => $m['quantity_per_m'] ?? null,
            'theoretical' => $m[$key],
        ], $materials);
    }

    /**
     * @param  Collection<int, string|false>  $parts  false marks an unknown part
     * @return array{value: string, complete: bool}
     */
    private function sumKnown(Collection $parts): array
    {
        return [
            'value' => Decimal::sum($parts->filter(fn ($p) => $p !== false), self::SCALE),
            'complete' => ! $parts->contains(false),
        ];
    }
}

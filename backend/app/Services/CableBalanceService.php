<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DismantlingEventType;
use App\Enums\DismantlingOrderStatus;
use App\Enums\DismantlingStatus;
use App\Enums\HistoricalDismantlingKind;
use App\Enums\HistoricalDismantlingStatus;
use App\Enums\IncidentStatus;
use App\Models\CableIncident;
use App\Models\CableSegment;
use App\Models\DismantlingEvent;
use App\Models\HistoricalDismantling;
use App\Models\ParallelCableInstance;
use App\Support\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Cable balance ledger — the one place where the remaining cable is computed (no stored counters).
 *
 * Per parallel cable, in cable metres:
 *   baseline     = route length of its segment (measured ?? design) — the recorded length;
 *   historical   = approved historical dismantling (before the platform);
 *   other        = approved other justified reductions;
 *   platform     = cable metres extracted in dismantling orders (not cancelled);
 *   theft        = parts recorded as stolen / lost with documents (confirmed incidents);
 *   present      = baseline − all of the above (never below 0; an excess is reported as overrun);
 *   remaining    = present, or 0 for a cable left in place by decision — what an estimate may still plan;
 *   uncertain    = what cannot be applied yet: unapproved historical records, unconfirmed incidents,
 *                  amounts not tied to a cable, overrun. Shown apart, never subtracted.
 * Identity: baseline + overrun = present + historical + other + platform + theft.
 */
final class CableBalanceService
{
    private const KEYS = ['baseline_m', 'historical_m', 'other_m', 'platform_m', 'theft_m', 'present_m', 'remaining_m', 'uncertain_m', 'overrun_m'];

    public function __construct(private readonly CableLengthService $lengths) {}

    /**
     * Balance rows per cable (keyed by cable id) for the given cables.
     *
     * @param  Collection<int, ParallelCableInstance>  $cables  with their segment loaded
     * @return array<int, array<string, mixed>>
     */
    public function forCables(Collection $cables): array
    {
        if ($cables->isEmpty()) {
            return [];
        }
        $ids = $cables->pluck('id')->all();
        $segmentCables = $cables->groupBy('cable_segment_id')->map->count();

        $historical = HistoricalDismantling::query()->whereIn('parallel_cable_instance_id', $ids)
            ->where('status', '!=', HistoricalDismantlingStatus::Rejected->value)
            ->get(['parallel_cable_instance_id', 'kind', 'status', 'physical_length_m']);
        $platform = DismantlingEvent::query()->whereIn('parallel_cable_instance_id', $ids)
            ->where('type', DismantlingEventType::Progress->value)
            ->whereHas('order', fn ($q) => $q->where('status', '!=', DismantlingOrderStatus::Cancelled->value))
            ->get(['parallel_cable_instance_id', 'extracted_length_m'])
            ->groupBy('parallel_cable_instance_id');
        $incidents = CableIncident::query()->active()
            ->whereIn('cable_segment_id', $cables->pluck('cable_segment_id')->unique())
            ->get(['cable_segment_id', 'parallel_cable_instance_id', 'status', 'length_m']);

        $rows = [];
        foreach ($cables as $cable) {
            $segment = $cable->segment;
            $baseline = $this->lengths->perCable($segment);
            $own = $historical->where('parallel_cable_instance_id', $cable->id);
            $approved = $own->where('status', HistoricalDismantlingStatus::Approved)->whereNotNull('physical_length_m');
            // An incident without a cable belongs to this one only when the trench has a single cable
            $mine = $incidents->filter(fn ($i) => $i->parallel_cable_instance_id === $cable->id
                || ($i->parallel_cable_instance_id === null && $i->cable_segment_id === $cable->cable_segment_id && ($segmentCables[$cable->cable_segment_id] ?? 0) === 1 && $segment->parallel_cable_count === 1));

            $row = [
                'cable_id' => $cable->id,
                'cable_name' => $cable->displayName(),
                'segment_id' => $segment->id,
                'segment_code' => $segment->code,
                'line_id' => $segment->cable_line_id,
                'dismantling_status' => $cable->dismantling_status->value,
                'baseline_m' => $baseline,
                'historical_m' => Decimal::sum($approved->where('kind', HistoricalDismantlingKind::Dismantled)->pluck('physical_length_m')),
                'other_m' => Decimal::sum($approved->where('kind', HistoricalDismantlingKind::OtherReduction)->pluck('physical_length_m')),
                'platform_m' => Decimal::sum(($platform[$cable->id] ?? collect())->pluck('extracted_length_m')),
                'theft_m' => Decimal::sum($mine->where('status', IncidentStatus::Confirmed)->pluck('length_m')),
                // Not approved yet / not confirmed: shown, never subtracted
                'pending_historical_m' => Decimal::sum($own->where('status', '!=', HistoricalDismantlingStatus::Approved)->whereNotNull('physical_length_m')->pluck('physical_length_m')),
                'pending_historical_count' => $own->where('status', '!=', HistoricalDismantlingStatus::Approved)->count(),
                'unconfirmed_incidents_m' => Decimal::sum($mine->whereIn('status', [IncidentStatus::Shortage, IncidentStatus::Suspected])->pluck('length_m')),
            ];
            $rows[$cable->id] = $this->settle($row, $cable->dismantling_status === DismantlingStatus::LeftInPlace);
        }

        return $rows;
    }

    /**
     * A segment: its cables, plus amounts that cannot be tied to one of its cables.
     *
     * @return array<string, mixed>
     */
    public function forSegment(CableSegment $segment): array
    {
        return $this->forSegments(new EloquentCollection([$segment]))['segments'][0];
    }

    /**
     * Balance of many segments: per segment (with cables) and grand totals. Route metres and cable metres apart.
     *
     * @param  Collection<int, CableSegment>  $segments
     * @return array{segments: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function forSegments(Collection $segments): array
    {
        $segments = new EloquentCollection($segments->all());
        $segments->loadMissing('cables');
        $cables = $segments->flatMap(fn (CableSegment $s) => $s->cables->each(fn ($c) => $c->setRelation('segment', $s)));
        $rows = $this->forCables($cables);

        $segmentIds = $segments->pluck('id');
        // Progress without a cable (older records) and incidents not tied to one of several cables
        $loose = DismantlingEvent::query()->whereIn('cable_segment_id', $segmentIds)->whereNull('parallel_cable_instance_id')
            ->where('type', DismantlingEventType::Progress->value)
            ->whereHas('order', fn ($q) => $q->where('status', '!=', DismantlingOrderStatus::Cancelled->value))
            ->get(['cable_segment_id', 'extracted_length_m'])->groupBy('cable_segment_id');
        $looseIncidents = CableIncident::query()->active()->whereIn('cable_segment_id', $segmentIds)->whereNull('parallel_cable_instance_id')
            ->get(['cable_segment_id', 'length_m', 'status'])->groupBy('cable_segment_id');

        $result = [];
        foreach ($segments as $segment) {
            $cableRows = $segment->cables->map(fn ($c) => $rows[$c->id])->values();
            $sum = $this->sum($cableRows);
            $single = $segment->cables->count() === 1 && $segment->parallel_cable_count === 1;
            $unassigned = Decimal::sum([
                Decimal::sum(($loose[$segment->id] ?? collect())->pluck('extracted_length_m')),
                // a single-cable segment already took its incidents into the cable row
                $single ? '0' : Decimal::sum(($looseIncidents[$segment->id] ?? collect())->pluck('length_m')),
            ]);
            $sum['unassigned_m'] = $unassigned;
            $sum['uncertain_m'] = Decimal::sum([$sum['uncertain_m'], $unassigned]);

            $result[] = [
                'segment_id' => $segment->id,
                'segment_code' => $segment->code,
                'line_id' => $segment->cable_line_id,
                'route_m' => $this->lengths->route($segment),
                'parallel_cable_count' => $segment->parallel_cable_count,
                ...$sum,
                'cables' => $cableRows->all(),
            ];
        }

        $totals = $this->sum(collect($result), withRoute: true);
        // Progress recorded on an order without naming a segment: only lines whose every segment is included
        $lineIds = $segments->pluck('cable_line_id')->unique();
        $complete = $lineIds->filter(fn ($lineId) => CableSegment::query()->where('cable_line_id', $lineId)->count() === $segments->where('cable_line_id', $lineId)->count());
        $orderLevel = $complete->isEmpty() ? '0.00' : Decimal::sum(DismantlingEvent::query()->whereNull('cable_segment_id')
            ->where('type', DismantlingEventType::Progress->value)
            ->whereHas('order', fn ($q) => $q->whereIn('cable_line_id', $complete)->where('status', '!=', DismantlingOrderStatus::Cancelled->value))
            ->pluck('extracted_length_m'));
        $totals['unassigned_m'] = Decimal::sum([$totals['unassigned_m'], $orderLevel]);
        $totals['uncertain_m'] = Decimal::sum([$totals['uncertain_m'], $orderLevel]);

        return ['segments' => $result, 'totals' => $totals];
    }

    /**
     * Total of reductions already applied to a cable (cable metres), optionally ignoring one historical record —
     * used to refuse a record that would take more cable than there is.
     */
    public function appliedReductions(ParallelCableInstance $cable, ?int $exceptHistoricalId = null): string
    {
        $row = $this->forCables(collect([$cable->loadMissing('segment')]))[$cable->id];
        $reductions = Decimal::sum([$row['historical_m'], $row['other_m'], $row['platform_m'], $row['theft_m']]);
        if ($exceptHistoricalId !== null) {
            $own = HistoricalDismantling::query()->whereKey($exceptHistoricalId)->approved()->value('physical_length_m');
            $reductions = Decimal::diff($reductions, $own ?? '0');
        }

        return $reductions;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function settle(array $row, bool $leftInPlace): array
    {
        $reductions = BigDecimal::of(Decimal::sum([$row['historical_m'], $row['other_m'], $row['platform_m'], $row['theft_m']]));
        $overrun = '0.00';
        if ($row['baseline_m'] === null) {
            // Length unknown: nothing can be said about what is left
            $present = null;
        } else {
            $left = Decimal::of($row['baseline_m'])->minus($reductions);
            if ($left->isNegative()) {
                $overrun = (string) $left->abs()->toScale(2);
                $present = '0.00';
            } else {
                $present = (string) $left->toScale(2);
            }
        }

        return $row + [
            'present_m' => $present,
            'remaining_m' => $present === null ? null : ($leftInPlace ? '0.00' : $present),
            'left_in_place' => $leftInPlace,
            'overrun_m' => $overrun,
            'uncertain_m' => Decimal::sum([$row['pending_historical_m'], $row['unconfirmed_incidents_m'], $overrun]),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function sum(Collection $rows, bool $withRoute = false): array
    {
        $out = [];
        foreach ([...self::KEYS, 'pending_historical_m', 'unconfirmed_incidents_m', ...($withRoute ? ['unassigned_m'] : [])] as $key) {
            $values = $rows->pluck($key);
            // An unknown baseline makes the derived totals unknown as well, never 0
            $out[$key] = in_array($key, ['baseline_m', 'present_m', 'remaining_m'], true) && $values->contains(null)
                ? null
                : Decimal::sum($values->filter(fn ($v) => $v !== null));
        }
        $out['pending_historical_count'] = (int) $rows->sum('pending_historical_count');
        $out['unknown_length_count'] = $rows->filter(fn ($r) => array_key_exists('baseline_m', $r) && $r['baseline_m'] === null)->count();
        if ($withRoute) {
            $route = $rows->pluck('route_m');
            $out['route_m'] = $route->contains(null) ? null : Decimal::sum($route);
            $out['cable_count'] = (int) $rows->sum('parallel_cable_count');
            $out['known_baseline_m'] = Decimal::sum($rows->pluck('baseline_m')->filter(fn ($v) => $v !== null));
            $out['known_remaining_m'] = Decimal::sum($rows->pluck('remaining_m')->filter(fn ($v) => $v !== null));
        }

        return $out;
    }
}

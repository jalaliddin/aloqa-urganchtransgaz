<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CableSegment;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * The one place where route metres become cable metres. A segment's length (measured, otherwise design)
 * is its route — what the map draws once. Physical cable length = route × cables laid in parallel; metal,
 * dismantling and cost per metre work with physical length, the map and route coverage with the route.
 */
final class CableLengthService
{
    /** Route metres of a segment; null when neither measured nor design length is known. */
    public function route(CableSegment $segment): ?string
    {
        return $segment->bookLength();
    }

    /** Length of one of the segment's cables (each runs the whole route; otherwise the segment is split). */
    public function perCable(CableSegment $segment): ?string
    {
        return $this->route($segment);
    }

    /** Cable metres of a segment: route × parallel cable count; null when the route length is unknown. */
    public function physical(CableSegment $segment): ?string
    {
        $route = $this->route($segment);

        return $route === null ? null : (string) Decimal::of($route)->multipliedBy(max(1, (int) $segment->parallel_cable_count))->toScale(2);
    }

    /** Cable metres of the given cables of one segment. */
    public function forCables(CableSegment $segment, int $cables): ?string
    {
        $route = $this->route($segment);

        return $route === null ? null : (string) Decimal::of($route)->multipliedBy($cables)->toScale(2);
    }

    /**
     * @param  Collection<int, CableSegment>  $segments
     * @return array{route_m: string, physical_m: string}
     */
    public function totals(Collection $segments): array
    {
        return [
            'route_m' => Decimal::sum($segments->map(fn (CableSegment $s) => $this->route($s))),
            'physical_m' => Decimal::sum($segments->map(fn (CableSegment $s) => $this->physical($s))),
        ];
    }
}

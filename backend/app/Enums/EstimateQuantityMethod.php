<?php

declare(strict_types=1);

namespace App\Enums;

/** How an estimate line's quantity is obtained; norm-based quantities show their formula. */
enum EstimateQuantityMethod: string
{
    use HasOptions;

    case Manual = 'manual';
    /** norm per cable-metre × remaining physical cable metres */
    case PerPhysicalMetre = 'per_physical_metre';
    /** norm per route metre × route metres of the selection */
    case PerRouteMetre = 'per_route_metre';
}

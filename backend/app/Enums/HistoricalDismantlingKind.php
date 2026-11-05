<?php

declare(strict_types=1);

namespace App\Enums;

enum HistoricalDismantlingKind: string
{
    use HasOptions;

    /** Dismantled before the platform (by order / act). */
    case Dismantled = 'dismantled';
    /** Other justified reduction: destroyed in construction, removed by another organisation, … */
    case OtherReduction = 'other_reduction';
}

<?php

declare(strict_types=1);

namespace App\Enums;

/** How exactly a historical date is known; an unknown date is never guessed. */
enum DatePrecision: string
{
    use HasOptions;

    case Exact = 'exact';
    case Month = 'month';
    case Year = 'year';
    case Unknown = 'unknown';
}

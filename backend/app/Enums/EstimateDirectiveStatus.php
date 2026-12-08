<?php

declare(strict_types=1);

namespace App\Enums;

/** Order generated from a protocol: draft (edited, printed for signing) → issued (number, date, scan) | cancelled. */
enum EstimateDirectiveStatus: string
{
    use HasOptions;

    case Draft = 'draft';
    case Issued = 'issued';
    case Cancelled = 'cancelled';

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Issued => 'teal',
            self::Cancelled => 'red',
        };
    }
}

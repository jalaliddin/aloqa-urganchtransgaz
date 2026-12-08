<?php

declare(strict_types=1);

namespace App\Enums;

/** Commission protocol: draft (edited, printed for signing) → signed (scan attached, final) | cancelled (draft only). */
enum EstimateProtocolStatus: string
{
    use HasOptions;

    case Draft = 'draft';
    case Signed = 'signed';
    case Cancelled = 'cancelled';

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Signed => 'teal',
            self::Cancelled => 'red',
        };
    }
}

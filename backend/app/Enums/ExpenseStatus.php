<?php

declare(strict_types=1);

namespace App\Enums;

/** Dismantling expense workflow: draft → in review → approved | cancelled. */
enum ExpenseStatus: string
{
    use HasOptions;

    case Draft = 'draft';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Cancelled = 'cancelled';

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::InReview => 'blue',
            self::Approved => 'teal',
            self::Cancelled => 'red',
        };
    }
}

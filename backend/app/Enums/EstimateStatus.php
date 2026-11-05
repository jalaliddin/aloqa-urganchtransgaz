<?php

declare(strict_types=1);

namespace App\Enums;

/** Estimate version: draft → in review (technical + price checks) → approved | returned; a newer approved version supersedes. */
enum EstimateStatus: string
{
    use HasOptions;

    case Draft = 'draft';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Returned = 'returned';
    case Superseded = 'superseded';

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::InReview => 'blue',
            self::Approved => 'teal',
            self::Returned => 'orange',
            self::Superseded => 'gray',
        };
    }

    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::Returned], true);
    }
}

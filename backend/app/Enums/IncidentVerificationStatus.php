<?php

declare(strict_types=1);

namespace App\Enums;

enum IncidentVerificationStatus: string
{
    use HasOptions;

    case Pending = 'pending';
    case Verified = 'verified';
    case Returned = 'returned';

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'blue',
            self::Verified => 'teal',
            self::Returned => 'orange',
        };
    }
}

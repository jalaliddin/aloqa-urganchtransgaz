<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What is known about a missing cable part. The three open statuses are kept apart:
 * only a verified record with a supporting document may become "confirmed".
 */
enum IncidentStatus: string
{
    use HasOptions;

    case Shortage = 'shortage';
    case Suspected = 'suspected';
    case Confirmed = 'confirmed';
    case Dismissed = 'dismissed';

    public function color(): string
    {
        return match ($this) {
            self::Shortage => 'yellow',
            self::Suspected => 'orange',
            self::Confirmed => 'red',
            self::Dismissed => 'gray',
        };
    }

    /** Statuses a record may be registered or edited with; the rest are set only by verification. */
    public static function registrable(): array
    {
        return [self::Shortage, self::Suspected];
    }

    /** Still counts as a missing part (dismissed records no longer do). */
    public function isActive(): bool
    {
        return $this !== self::Dismissed;
    }
}

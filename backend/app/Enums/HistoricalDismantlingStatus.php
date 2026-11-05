<?php

declare(strict_types=1);

namespace App\Enums;

/** A historical record reduces the remaining cable only once approved. */
enum HistoricalDismantlingStatus: string
{
    use HasOptions;

    case DocumentsIncomplete = 'documents_incomplete';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function color(): string
    {
        return match ($this) {
            self::DocumentsIncomplete => 'orange',
            self::PendingApproval => 'blue',
            self::Approved => 'teal',
            self::Rejected => 'red',
        };
    }
}

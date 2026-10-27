<?php

declare(strict_types=1);

namespace App\Enums;

enum IncidentReviewDecision: string
{
    use HasOptions;

    /** Theft confirmed on the basis of the attached documents */
    case Confirm = 'confirm';
    /** Not a theft (e.g. measurement error, part found) */
    case Dismiss = 'dismiss';
    /** Sent back for more documents or corrections */
    case Return = 'return';

    public function color(): string
    {
        return match ($this) {
            self::Confirm => 'red',
            self::Dismiss => 'gray',
            self::Return => 'orange',
        };
    }
}

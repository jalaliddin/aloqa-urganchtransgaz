<?php

declare(strict_types=1);

namespace App\Enums;

/** How an expense is spread over the order's segments and cables. */
enum ExpenseAllocationMethod: string
{
    use HasOptions;

    /** The whole amount belongs to one segment (or one cable). */
    case Direct = 'direct';
    /** In proportion to the dismantled cable metres of each segment / cable. */
    case Proportional = 'proportional';
    /** Shares (%) entered by the user; they must add up to 100 %. */
    case Manual = 'manual';
}

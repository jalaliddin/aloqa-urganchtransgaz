<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\HistoricalDismantling;
use App\Models\User;

/** Historical records of a cable: within the user's organisations; approval by a separate permission. */
class HistoricalDismantlingPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('historical.view');
    }

    public function view(User $user, HistoricalDismantling $record): bool
    {
        return $user->can('historical.view') && $record->isVisibleTo($user);
    }

    public function create(User $user): bool
    {
        return $user->can('historical.manage');
    }

    public function update(User $user, HistoricalDismantling $record): bool
    {
        return $user->can('historical.manage') && $record->isVisibleTo($user);
    }

    public function approve(User $user, HistoricalDismantling $record): bool
    {
        return $user->can('historical.approve') && $record->isVisibleTo($user);
    }

    public function attachDocuments(User $user, HistoricalDismantling $record): bool
    {
        return $user->can('documents.upload') && ($user->can('historical.manage') || $user->can('historical.approve')) && $record->isVisibleTo($user);
    }
}

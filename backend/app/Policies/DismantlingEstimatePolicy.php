<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DismantlingEstimate;
use App\Models\User;

/**
 * An MGQB prepares its own estimates; the central office sees and approves all, and alone prepares
 * consolidated ones. Amounts are part of the estimate, so viewing needs estimates.view.
 */
class DismantlingEstimatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('estimates.view');
    }

    public function view(User $user, DismantlingEstimate $estimate): bool
    {
        return $user->can('estimates.view') && $estimate->isVisibleTo($user);
    }

    public function create(User $user): bool
    {
        return $user->can('estimates.manage');
    }

    public function update(User $user, DismantlingEstimate $estimate): bool
    {
        return $user->can('estimates.manage') && $estimate->isVisibleTo($user);
    }

    public function checkTechnical(User $user, DismantlingEstimate $estimate): bool
    {
        return $user->can('estimates.check_technical') && $estimate->isVisibleTo($user);
    }

    public function checkPrices(User $user, DismantlingEstimate $estimate): bool
    {
        return $user->can('estimates.check_prices') && $estimate->isVisibleTo($user);
    }

    public function approve(User $user, DismantlingEstimate $estimate): bool
    {
        return $user->can('estimates.approve') && $estimate->isVisibleTo($user);
    }

    /** Return for rework: anyone who checks or approves. */
    public function review(User $user, DismantlingEstimate $estimate): bool
    {
        return ($user->can('estimates.approve') || $user->can('estimates.check_technical') || $user->can('estimates.check_prices')) && $estimate->isVisibleTo($user);
    }
}

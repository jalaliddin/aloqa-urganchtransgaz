<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\EstimateDirective;
use App\Models\EstimateProtocol;
use App\Models\User;

/**
 * Commission protocols and orders of an estimate: seen by whoever sees the estimate, prepared and registered by
 * users with decisions.manage within the estimate's organization (an MGQB for itself, the central office for all).
 */
class EstimateDecisionPolicy
{
    public function view(User $user, EstimateProtocol|EstimateDirective $record): bool
    {
        return $user->can('estimates.view') && $record->estimate->isVisibleTo($user);
    }

    public function manage(User $user, EstimateProtocol|EstimateDirective $record): bool
    {
        return $user->can('decisions.manage') && $record->estimate->isVisibleTo($user);
    }

    /** The signed scan is attached while the document is still a draft. */
    public function attachDocuments(User $user, EstimateProtocol|EstimateDirective $record): bool
    {
        return $this->manage($user, $record);
    }
}

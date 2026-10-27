<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CableIncident;
use App\Models\User;

class CableIncidentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('incidents.view');
    }

    public function view(User $user, CableIncident $incident): bool
    {
        return $user->can('incidents.view') && $incident->isVisibleTo($user);
    }

    public function create(User $user): bool
    {
        return $user->can('incidents.manage');
    }

    public function update(User $user, CableIncident $incident): bool
    {
        return $user->can('incidents.manage') && $incident->isVisibleTo($user) && $incident->isEditable();
    }

    public function verify(User $user, CableIncident $incident): bool
    {
        return $user->can('incidents.verify') && $incident->isVisibleTo($user);
    }

    /** Supporting documents may still arrive after a decision (e.g. the authorities' reply). */
    public function attachDocuments(User $user, CableIncident $incident): bool
    {
        return ($user->can('incidents.manage') || $user->can('incidents.verify')) && $incident->isVisibleTo($user);
    }
}

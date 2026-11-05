<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ExpenseStatus;
use App\Models\DismantlingExpense;
use App\Models\DismantlingOrder;
use App\Models\User;

/** Amounts are visible only with expenses.view; every action is limited to the user's organisations. */
class DismantlingExpensePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('expenses.view');
    }

    public function view(User $user, DismantlingExpense $expense): bool
    {
        return $user->can('expenses.view') && $expense->isVisibleTo($user);
    }

    public function createFor(User $user, DismantlingOrder $order): bool
    {
        return $user->can('expenses.manage') && $order->isVisibleTo($user);
    }

    /** Status rules (only a draft changes) are enforced by ExpenseService with an explanatory message. */
    public function update(User $user, DismantlingExpense $expense): bool
    {
        return $user->can('expenses.manage') && $expense->isVisibleTo($user);
    }

    public function submit(User $user, DismantlingExpense $expense): bool
    {
        return $this->update($user, $expense);
    }

    public function approve(User $user, DismantlingExpense $expense): bool
    {
        return $user->can('expenses.approve') && $expense->isVisibleTo($user);
    }

    /** The author cancels a draft or a line in review; a reviewer may cancel what is in review. */
    public function cancel(User $user, DismantlingExpense $expense): bool
    {
        return $expense->isVisibleTo($user) && ($user->can('expenses.manage') || $user->can('expenses.approve'));
    }

    public function correct(User $user, DismantlingExpense $expense): bool
    {
        return $user->can('expenses.manage') && $expense->isVisibleTo($user) && $expense->status === ExpenseStatus::Approved;
    }

    public function attachDocuments(User $user, DismantlingExpense $expense): bool
    {
        return $user->can('documents.upload') && $user->can('expenses.manage') && $expense->isVisibleTo($user)
            && $expense->status !== ExpenseStatus::Cancelled;
    }
}

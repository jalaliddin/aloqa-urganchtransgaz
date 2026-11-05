<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\ExpenseStatus;
use App\Models\DismantlingExpense;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DismantlingExpense */
class DismantlingExpenseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $status = $this->status;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'organization_id' => $this->organization_id,
            'dismantling_order_id' => $this->dismantling_order_id,
            'order_number' => $this->whenLoaded('order', fn () => $this->order?->number),
            'category' => $this->whenLoaded('category', fn () => ['id' => $this->category->id, 'code' => $this->category->code, 'name' => $this->category->name]),
            'category_id' => $this->category_id,
            'description' => $this->description,
            'unit' => $this->whenLoaded('unit', fn () => ['id' => $this->unit->id, 'code' => $this->unit->code, 'name' => $this->unit->name]),
            'unit_id' => $this->unit_id,
            'quantity' => (string) $this->quantity,
            'unit_price' => (string) $this->unit_price,
            'currency' => $this->currency,
            'amount' => (string) $this->amount,
            'expense_date' => $this->expense_date?->toDateString(),
            'cable_segment_id' => $this->cable_segment_id,
            'segment_code' => $this->whenLoaded('segment', fn () => $this->segment?->code),
            'parallel_cable_instance_id' => $this->parallel_cable_instance_id,
            'allocation_method' => $this->allocation_method->value,
            'allocations' => $this->whenLoaded('allocations', fn () => $this->allocations->map(fn ($a) => [
                'cable_segment_id' => $a->cable_segment_id,
                'segment_code' => $a->relationLoaded('segment') ? $a->segment?->code : null,
                'parallel_cable_instance_id' => $a->parallel_cable_instance_id,
                'share_percent' => (string) $a->share_percent,
                'amount' => (string) $a->amount,
                'basis_length_m' => $a->basis_length_m !== null ? (string) $a->basis_length_m : null,
            ])->values()),
            'responsible_person' => $this->responsible_person,
            'note' => $this->note,
            'status' => $this->status->value,
            'corrects_expense_id' => $this->corrects_expense_id,
            'corrects_number' => $this->whenLoaded('corrects', fn () => $this->corrects?->number),
            'corrections' => $this->whenLoaded('corrections', fn () => $this->corrections->map(fn ($c) => ['id' => $c->id, 'number' => $c->number, 'status' => $c->status->value, 'amount' => (string) $c->amount])->values()),
            'documents_count' => $this->whenCounted('documents'),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'submitted_by' => $this->whenLoaded('submitter', fn () => $this->submitter?->name),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_by' => $this->whenLoaded('approver', fn () => $this->approver?->name),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'cancelled_by' => $this->whenLoaded('canceller', fn () => $this->canceller?->name),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'can' => $this->when($user !== null, fn () => [
                'update' => $status === ExpenseStatus::Draft && $user->can('update', $this->resource),
                'submit' => $status === ExpenseStatus::Draft && $user->can('submit', $this->resource),
                // The author cannot approve their own line (segregation of duties)
                'approve' => $status === ExpenseStatus::InReview && $user->can('approve', $this->resource)
                    && ! in_array($user->id, array_filter([$this->created_by, $this->submitted_by]), true),
                'cancel' => in_array($status, [ExpenseStatus::Draft, ExpenseStatus::InReview], true) && $user->can('cancel', $this->resource),
                'correct' => $user->can('correct', $this->resource) && $this->corrects_expense_id === null,
                'attach_documents' => $user->can('attachDocuments', $this->resource),
            ]),
        ];
    }
}

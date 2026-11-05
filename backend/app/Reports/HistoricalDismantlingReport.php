<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\HistoricalDismantling;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Register of dismantling done before the platform (and other reductions), with documents and approval. */
final class HistoricalDismantlingReport extends Report
{
    public function key(): string
    {
        return 'historical_dismantlings';
    }

    public function title(): string
    {
        return 'Tarixiy demontaj reyestri';
    }

    public function statusFilter(): ?string
    {
        return 'historical_dismantling_status';
    }

    public function dateLabel(): ?string
    {
        return 'Demontaj sanasi';
    }

    public function availableTo(User $user): bool
    {
        return $user->can('historical.view');
    }

    public function columns(User $user): array
    {
        return [
            ['key' => 'number', 'label' => 'Raqam', 'type' => 'text'],
            ['key' => 'organization', 'label' => 'MGQB', 'type' => 'text'],
            ['key' => 'line', 'label' => 'Liniya', 'type' => 'text'],
            ['key' => 'segment', 'label' => 'Uchastka', 'type' => 'text'],
            ['key' => 'cable', 'label' => 'Kabel nusxasi', 'type' => 'text'],
            ['key' => 'kind', 'label' => 'Turi', 'type' => 'enum:historical_dismantling_kind'],
            ['key' => 'status', 'label' => 'Holat', 'type' => 'enum:historical_dismantling_status'],
            ['key' => 'date', 'label' => 'Sana', 'type' => 'text'],
            ['key' => 'span', 'label' => 'Trassa oralig\'i, m', 'type' => 'text'],
            ['key' => 'route_length_m', 'label' => 'Trassa, m', 'type' => 'length'],
            ['key' => 'physical_length_m', 'label' => 'Kabel, kabel-m', 'type' => 'length'],
            ['key' => 'act', 'label' => 'Dalolatnoma / buyruq', 'type' => 'text'],
            ['key' => 'warehouse_document', 'label' => 'Ombor hujjati', 'type' => 'text'],
            ['key' => 'documents_count', 'label' => 'Hujjatlar', 'type' => 'number'],
            ['key' => 'flags', 'label' => 'Tekshiruv belgilari', 'type' => 'text'],
            ['key' => 'approved_by', 'label' => 'Tasdiqlagan', 'type' => 'text'],
        ];
    }

    public function totalColumns(): array
    {
        return ['route_length_m', 'physical_length_m'];
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $query = HistoricalDismantling::query()->visibleTo($user)
            ->with(['organization:id,name,short_name', 'line:id,registry_number,name', 'segment:id,code', 'cable', 'approver:id,name'])
            ->withCount(['documents' => fn ($q) => $q->whereNull('voided_at')])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['cable_segment_id'] ?? null, fn ($q, $id) => $q->where('cable_segment_id', $id))
            ->orderBy('cable_line_id')->orderBy('id');
        $this->applyOrganization($query, $filters);

        return $this->applyDateRange($query, 'dismantled_on', $filters);
    }

    public function mapRow(mixed $row, User $user): array
    {
        /** @var HistoricalDismantling $row */
        $date = match ($row->date_precision->value) {
            'unknown' => "noma'lum",
            'year' => $row->dismantled_on?->format('Y'),
            'month' => $row->dismantled_on?->format('m.Y'),
            default => $row->dismantled_on?->format('d.m.Y'),
        };

        return [
            'number' => $row->number,
            'organization' => $row->organization?->short_name ?? $row->organization?->name,
            'line' => $row->line?->registry_number,
            'segment' => $row->segment?->code,
            'cable' => $row->cable?->displayName(),
            'kind' => $row->kind->value,
            'status' => $row->status->value,
            'date' => $date,
            'span' => $row->from_m !== null ? "{$row->from_m}–{$row->to_m}" : null,
            'route_length_m' => $row->route_length_m,
            // NULL = not known (shown as such, not 0)
            'physical_length_m' => $row->physical_length_m,
            'act' => collect([$row->act_number ? "DA {$row->act_number}" : null, $row->order_number ? "B {$row->order_number}" : null])->filter()->join(', '),
            'warehouse_document' => $row->warehouse_document,
            'documents_count' => $row->documents_count,
            'flags' => collect($row->review_flags ?? [])->pluck('type')->join(', '),
            'approved_by' => $row->approver?->name,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\CableIncident;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Register of stolen / missing parts. Lengths are listed per record, never added to dismantling. */
final class IncidentsReport extends Report
{
    public function key(): string
    {
        return 'incidents';
    }

    public function title(): string
    {
        return "O'g'irlangan va kamomad deb qayd etilgan kabel qismlari";
    }

    public function availableTo(User $user): bool
    {
        return $user->can('incidents.view');
    }

    public function statusFilter(): ?string
    {
        return 'incident_status';
    }

    public function dateLabel(): ?string
    {
        return 'Aniqlangan sana';
    }

    public function columns(User $user): array
    {
        return [
            ['key' => 'number', 'label' => 'Hodisa', 'type' => 'text'],
            ['key' => 'organization', 'label' => 'MGQB', 'type' => 'text'],
            ['key' => 'line', 'label' => 'Asosiy liniya', 'type' => 'text'],
            ['key' => 'segment', 'label' => 'Uchastka', 'type' => 'text'],
            ['key' => 'cable_type', 'label' => 'Kabel turi', 'type' => 'text'],
            ['key' => 'detected_on', 'label' => 'Aniqlangan sana', 'type' => 'date'],
            ['key' => 'length_m', 'label' => 'Uzunlik, m', 'type' => 'length'],
            ['key' => 'status', 'label' => 'Holat', 'type' => 'enum:incident_status'],
            ['key' => 'verification_status', 'label' => 'Tekshiruv', 'type' => 'enum:incident_verification_status'],
            ['key' => 'location', 'label' => 'Xaritadagi joylashuv', 'type' => 'text'],
            ['key' => 'documents_count', 'label' => 'Hujjatlar', 'type' => 'number'],
            ['key' => 'has_basis', 'label' => 'Asoslovchi hujjat', 'type' => 'bool'],
            ['key' => 'responsible', 'label' => "Mas'ul", 'type' => 'text'],
        ];
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $query = CableIncident::query()->visibleTo($user)
            ->with(['organization:id,name,short_name', 'cableLine:id,registry_number,name', 'segment:id,code', 'cableType:id,name', 'responsible:id,name'])
            ->withCount(['documents' => fn ($q) => $q->whereNull('voided_at'), 'basisDocuments'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('detected_on')
            ->orderByDesc('id');

        $this->applyOrganization($query, $filters);

        return $this->applyDateRange($query, 'detected_on', $filters);
    }

    public function mapRow(mixed $row, User $user): array
    {
        /** @var CableIncident $row */
        $start = $row->hasGeometry() ? ($row->geometry['type'] === 'LineString' ? $row->geometry['coordinates'][0] : $row->geometry['coordinates'][0][0]) : null;

        return [
            'number' => $row->number,
            'organization' => $row->organization?->short_name ?? $row->organization?->name,
            'line' => $row->cableLine ? $row->cableLine->registry_number.' — '.$row->cableLine->name : null,
            'segment' => $row->segment?->code,
            'cable_type' => $row->cableType?->name,
            'detected_on' => $row->detected_on?->toDateString(),
            'length_m' => $row->length_m,
            'status' => $row->status->value,
            'verification_status' => $row->verification_status->value,
            // Start of the part as "lat, lng"; no geometry is stated plainly, never guessed
            'location' => $start ? sprintf('%.5f, %.5f', $start[1], $start[0]) : 'Geometriya kiritilmagan',
            'documents_count' => $row->documents_count,
            'has_basis' => $row->basis_documents_count > 0,
            'responsible' => $row->responsible?->name,
        ];
    }
}

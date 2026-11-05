<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\CableIncident;
use App\Models\User;
use App\Reports\Concerns\MaterialColumns;
use App\Services\MetalMassCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Theoretical non-ferrous metal in stolen / missing parts, on its own: it is never added to
 * dismantling acts or warehouse receipts. Dismissed records are excluded; filter by status to
 * get the total of one kind (a confirmed theft and a suspicion are different facts).
 */
final class IncidentMetalReport extends Report
{
    use MaterialColumns;

    public function __construct(private readonly MetalMassCalculator $calculator) {}

    public function key(): string
    {
        return 'incident_metals';
    }

    public function title(): string
    {
        return "O'g'irlangan va kamomad qismlarning hisobiy metall miqdori";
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
            ['key' => 'cable_type', 'label' => 'Kabel turi', 'type' => 'text'],
            ['key' => 'status', 'label' => 'Holat', 'type' => 'enum:incident_status'],
            ['key' => 'length_m', 'label' => 'Uzunlik, m', 'type' => 'length'],
            ...$this->compositionColumns('hisobiy'),
        ];
    }

    public function totalColumns(): array
    {
        return ['length_m', ...$this->compositionKeys()];
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $query = CableIncident::query()->visibleTo($user)->active()
            ->with(['organization:id,name,short_name', 'cableLine', 'segment', 'cableType:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('detected_on')
            ->orderByDesc('id');
        $this->applyOrganization($query, $filters);
        $incidents = $this->applyDateRange($query, 'detected_on', $filters)->get();

        $metals = $incidents->isEmpty() ? [] : $this->calculator->forIncidents($incidents);

        return $incidents->map(fn (CableIncident $i) => [
            'number' => $i->number,
            'organization' => $i->organization?->short_name ?? $i->organization?->name,
            'line' => $i->cableLine->registry_number.' — '.$i->cableLine->name,
            'cable_type' => $i->cableType?->name,
            'status' => $i->status->value,
            'length_m' => $i->length_m,
            // NULL = composition unknown — shown as "noma'lum", never as 0
            ...collect($metals[$i->id]['materials'])->mapWithKeys(fn ($m, $code) => ['m_'.$code => $m['theoretical']])->all(),
        ])->values();
    }

    public function mapRow(mixed $row, User $user): array
    {
        return $row;
    }
}

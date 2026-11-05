<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\User;
use App\Services\CableBalanceService;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Remaining cable per line: recorded length, historical and platform dismantling, documented losses,
 * present and remaining for dismantling. Route metres and cable metres in separate columns.
 */
final class CableBalanceReport extends Report
{
    public function __construct(private readonly CableBalanceService $balance) {}

    public function key(): string
    {
        return 'cable_balance';
    }

    public function title(): string
    {
        return "Kabel qoldig'i balansi";
    }

    public function extraFilters(): array
    {
        return ['cable_type_id'];
    }

    public function columns(User $user): array
    {
        return [
            ['key' => 'registry_number', 'label' => 'Reyestr raqami', 'type' => 'text'],
            ['key' => 'name', 'label' => 'Liniya', 'type' => 'text'],
            ['key' => 'organization', 'label' => 'MGQB', 'type' => 'text'],
            ['key' => 'route_m', 'label' => 'Trassa uzunligi, m', 'type' => 'length'],
            ['key' => 'cable_count', 'label' => 'Kabellar soni', 'type' => 'number'],
            ['key' => 'baseline_m', 'label' => "Boshlang'ich fizik uzunlik, kabel-m", 'type' => 'length'],
            ['key' => 'historical_m', 'label' => 'Platformagacha tarixiy demontaj, kabel-m', 'type' => 'length'],
            ['key' => 'platform_m', 'label' => 'Platformada demontaj, kabel-m', 'type' => 'length'],
            ['key' => 'theft_m', 'label' => "Hujjat bilan tasdiqlangan o'g'irlik/yo'qotish, kabel-m", 'type' => 'length'],
            ['key' => 'other_m', 'label' => 'Boshqa asoslangan kamaytirish, kabel-m', 'type' => 'length'],
            ['key' => 'present_m', 'label' => 'Joyida mavjud, kabel-m', 'type' => 'length'],
            ['key' => 'remaining_m', 'label' => 'Demontaj uchun qoldiq, kabel-m', 'type' => 'length'],
            ['key' => 'uncertain_m', 'label' => 'Noaniq / tekshiruv talab qiladi, kabel-m', 'type' => 'length'],
            ['key' => 'pending_historical_count', 'label' => 'Tasdiqlanmagan tarixiy yozuvlar', 'type' => 'number'],
        ];
    }

    public function totalColumns(): array
    {
        return ['route_m', 'cable_count', 'baseline_m', 'historical_m', 'platform_m', 'theft_m', 'other_m', 'present_m', 'remaining_m', 'uncertain_m', 'pending_historical_count'];
    }

    public function source(User $user, array $filters): Builder|Collection
    {
        $lines = CableLine::query()->visibleTo($user)->with('organization:id,name,short_name')
            ->when($filters['cable_type_id'] ?? null, fn ($q, $id) => $q->where('cable_type_id', $id))
            ->orderBy('registry_number');
        $this->applyOrganization($lines, $filters);
        $lines = $lines->get();
        $segments = CableSegment::query()->whereIn('cable_line_id', $lines->pluck('id'))->with('cables')->get();
        $rows = collect($this->balance->forSegments($segments)['segments'])->groupBy('line_id');

        return $lines->map(function (CableLine $line) use ($rows) {
            $own = $rows[$line->id] ?? collect();
            $sum = fn (string $k) => $own->pluck($k)->contains(null) ? null : Decimal::sum($own->pluck($k));

            return [
                'registry_number' => $line->registry_number,
                'name' => $line->name,
                'organization' => $line->organization?->short_name ?? $line->organization?->name,
                'route_m' => $sum('route_m'),
                'cable_count' => (int) $own->sum('parallel_cable_count'),
                ...collect(['baseline_m', 'historical_m', 'platform_m', 'theft_m', 'other_m', 'present_m', 'remaining_m', 'uncertain_m'])->mapWithKeys(fn ($k) => [$k => $sum($k)])->all(),
                'pending_historical_count' => (int) $own->sum('pending_historical_count'),
            ];
        });
    }

    public function mapRow(mixed $row, User $user): array
    {
        return $row;
    }
}

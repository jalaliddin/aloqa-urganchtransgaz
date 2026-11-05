<?php

declare(strict_types=1);

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Estimate for management in Excel: summary, cost lines, expected materials, objects and warnings.
 * Marked "SMETA / TAXMINIY HISOB-KITOB" — not actual expenses or warehouse receipts.
 */
final class EstimateExport implements Export, WithMultipleSheets
{
    /** @param array<string, mixed> $e presented estimate (controller payload) */
    public function __construct(private readonly array $e) {}

    public function sheets(): array
    {
        // The payload mixes arrays and collections: plain arrays from here on
        $e = json_decode(json_encode($this->e), true);
        $v = $e['version'];
        $t = $v['snapshot']['totals'] ?? [];
        $s = $v['summary'];
        $n = fn ($x) => $x === null ? "noma'lum" : (is_numeric($x) ? (float) $x : $x);
        $money = fn ($x, string $missing = 'narx kiritilmagan') => $x === null ? $missing : (float) $x;

        $summary = [
            ['SMETA / TAXMINIY HISOB-KITOB — amalda bajarilgan xarajat yoki ombor kirimi emas', ''],
            ['Smeta', "{$e['number']} — {$e['title']}".($e['variant_label'] ? " ({$e['variant_label']})" : '')],
            ['Tashkilot', $e['organization']],
            ['Versiya / holat', "{$v['version_no']} / {$v['status']}"],
            ['Hisob-kitob sanasi', $v['calculated_at']],
            ['Trassa uzunligi, m', $n($t['route_m'] ?? null)],
            ['Kabellar soni', $t['cable_count'] ?? 0],
            ["Boshlang'ich fizik uzunlik, kabel-m", $n($t['baseline_m'] ?? null)],
            ['Tarixiy demontaj, kabel-m', $n($t['historical_m'] ?? null)],
            ['Platformada demontaj qilingan, kabel-m', $n($t['platform_m'] ?? null)],
            ["O'g'irlangan / yo'qolgan (tasdiqlangan), kabel-m", $n($t['theft_m'] ?? null)],
            ['Boshqa kamaytirishlar, kabel-m', $n($t['other_m'] ?? null)],
            ['Demontaj uchun qoldiq, kabel-m', $n($t['remaining_m'] ?? null)],
            ['Noaniq / tekshiruv talab qiladi, kabel-m', $n($t['uncertain_m'] ?? null)],
            ["Jami smeta, {$s['currency']}", $s['cost_total'] === null ? "to'liq emas (ma'lum qismi: {$s['cost_known_part']})" : (float) $s['cost_total']],
            ["1 kabel-metr xarajati, {$s['currency']}/m", $s['cost_per_cable_m'] === null ? "hisoblab bo'lmaydi" : (float) $s['cost_per_cable_m']],
            ["Material qiymati (narx kiritilganlari), {$s['currency']}", $s['recovery_value_total'] === null ? "to'liq emas / narx kiritilmagan" : (float) $s['recovery_value_total']],
            ['Sof natija', $s['net_result'] === null ? $s['net_result_reason'] : (float) $s['net_result']],
            ['Tayyorladi', ($v['prepared_by'] ?? '').' '.($v['created_at'] ?? '')],
            ['Texnik tekshirdi', ($v['technical_checked_by'] ?? '________').' '.($v['technical_checked_at'] ?? '')],
            ['Narxlarni tekshirdi', ($v['prices_checked_by'] ?? '________').' '.($v['prices_checked_at'] ?? '')],
            ['Tasdiqladi', ($v['approved_by'] ?? '________').' '.($v['approved_at'] ?? '')],
        ];
        foreach ($s['by_category'] as $c) {
            $summary[] = ["{$c['name']}: summa", $c['amount'] === null ? "to'liq emas ({$c['known_part']})" : (float) $c['amount']];
            $summary[] = ["{$c['name']}: 1 kabel-m", $c['per_cable_m'] === null ? "hisoblab bo'lmaydi" : (float) $c['per_cable_m']];
        }

        $lines = array_map(fn ($l) => [
            $l['category'], $l['description'], $l['unit'], $l['quantity_method'], $n($l['quantity']), $money($l['unit_price']),
            $l['amount'] === null ? 'hisoblanmagan' : (float) $l['amount'], $l['formula'], $l['norm_source'], $l['price_source'], $l['price_date'],
            $l['basis'], $l['responsible_organization'], $l['note'],
        ], $v['lines']);

        $materials = array_map(fn ($r) => [
            $r['name'], $r['unit'], $n($r['theoretical_quantity']), $r['theoretical_known_part'] === null ? '' : (float) $r['theoretical_known_part'],
            $r['expected_recovery_percent'] === null ? 'kiritilmagan' : (float) $r['expected_recovery_percent'],
            $n($r['expected_warehouse_quantity']), $money($r['unit_price']), $r['price_currency'], $r['price_source'], $r['price_date'],
            $r['value'] === null ? '—' : (float) $r['value'],
        ], $v['recovery']);

        $cables = array_map(fn ($c) => [
            $c['line_registry_number'], $c['segment_code'], $c['cable_name'], $c['cable_type'], $n($c['route_m']), $n($c['baseline_m']),
            (float) $c['historical_m'], (float) $c['platform_m'], (float) $c['theft_m'], (float) $c['other_m'], $n($c['remaining_m']),
            (float) $c['uncertain_m'], $c['left_in_place'] ? 'joyida qoldirilgan' : '',
        ], $v['snapshot']['cables'] ?? []);

        $warnings = array_map(fn ($w) => [$w['level'], $w['message']], $v['snapshot']['warnings'] ?? []);
        foreach ($v['snapshot']['formulas'] ?? [] as $formula) {
            $warnings[] = ['formula', $formula];
        }

        return [
            new ArrayExport('Xulosa', ["Ko'rsatkich", 'Qiymat'], $summary),
            new ArrayExport('Xarajatlar', ['Toifa', 'Tavsif', 'Birlik', 'Miqdor usuli', 'Miqdor', 'Birlik narxi', 'Summa', 'Formula', 'Norma manbasi', 'Narx manbasi', 'Narx sanasi', 'Asos', "Mas'ul tashkilot", 'Izoh'], $lines),
            new ArrayExport('Materiallar', ['Material', 'Birlik', 'Nazariy miqdor', "Ma'lum qismi", 'Qaytarish %', 'Omborga kutilayotgan', 'Birlik bahosi', 'Valyuta', 'Baho manbasi', 'Baho sanasi', 'Qiymat'], $materials),
            new ArrayExport('Obyektlar', ['Liniya', 'Uchastka', 'Kabel', 'Kabel turi', 'Trassa, m', "Boshlang'ich, kabel-m", 'Tarixiy', 'Platforma', "O'g'irlik", 'Boshqa', 'Qoldiq', 'Noaniq', 'Izoh'], $cables),
            new ArrayExport('Ogohlantirishlar', ['Daraja', 'Matn'], $warnings),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Economic justification of dismantling in Excel: conclusion, one metre of cable, variants, exchange sale,
 * segments and sensitivity. Marked as an estimate — not actual expenses or receipts.
 */
final class FeasibilityExport implements Export, WithMultipleSheets
{
    /** @param array<string, mixed> $payload estimate brief, version, selection labels, analysis */
    public function __construct(private readonly array $payload) {}

    public function sheets(): array
    {
        $f = json_decode(json_encode($this->payload['f']), true);
        $e = $this->payload['estimate'];
        $v = $this->payload['version'];
        $num = fn ($x) => $x === null ? "noma'lum" : (float) $x;
        $range = fn ($lo, $hi, $exact) => $exact ? (float) $lo : ($lo === null ? "noma'lum" : '≥ '.$lo).($hi === null ? '' : " … {$hi}");

        $summary = [
            ['SMETA / TAXMINIY HISOB-KITOB — iqtisodiy asoslash, amaldagi xarajat emas', ''],
            ['Smeta', "{$e['number']} — {$e['title']}".($e['variant_label'] ? " ({$e['variant_label']})" : '').", {$v->version_no}-versiya"],
            ['Tashkilot', $e['organization']],
            ['Obyektlar', collect($this->payload['selection'])->flatten()->join('; ')],
            ['Demontaj uchun qoldiq, kabel-m', $num($f['remaining_m'])],
            ['Trassa uzunligi, m', $num($f['route_m'])],
            ["1 m dan olinadigan qiymat, {$f['currency']}/m", ($f['per_metre']['value_complete'] ? '' : '≥ ').($f['per_metre']['value_lo'] ?? "noma'lum")],
            ["1 m demontaj xarajati, {$f['currency']}/m", ($f['per_metre']['cost_complete'] ? '' : '≥ ').($f['per_metre']['cost_lo'] ?? "noma'lum")],
            ["1 m natija, {$f['currency']}/m", $num($f['per_metre']['net'])],
            ['Qoplash, %', $num($f['per_metre']['coverage_percent'])],
            ["O'z kuchimiz bilan", $f['own_verdict_label']],
            ['Birja savdosi', $f['exchange']['answer_label']],
            ['Tavsiya', $f['recommendation']],
            ['', ''],
            ['XULOSA', ''],
            ...array_map(fn ($c) => ['', $c], $f['conclusions']),
            ['', ''],
            ['FARAZLAR', ''],
            ...array_map(fn ($a) => ['', $a], $f['assumptions']),
            ...($f['missing'] === [] ? [] : [['', ''], ['YETISHMAYOTGAN MA\'LUMOT', ''], ...array_map(fn ($m) => ['', $m], $f['missing'])]),
        ];

        $metre = [
            ['OLINADI (1 metr kabeldan)', '', '', '', '', '', ''],
            ...array_map(fn ($m) => [$m['name'], $m['unit'], $num($m['quantity_per_m']), $m['recovery_percent'].($m['recovery_assumed'] ? ' (faraz)' : ''), $m['price'] === null ? 'narx kiritilmagan' : (float) $m['price'], $num($m['value_per_m']), $num($m['cost_share_percent'])], $f['materials']),
            ['', '', '', '', '', '', ''],
            ['SARFLANADI (1 metr demontajga)', '', '', '', '', '', ''],
            ...array_map(fn ($c) => [$c['name'], '', '', '', '', $c['per_m'] === null ? "to'liq emas" : (float) $c['per_m'], $num($c['share_percent'])], $f['costs']),
        ];

        $variants = array_map(fn ($x) => [
            $x['label'], $x['verdict_label'], $range($x['income_lo'], $x['income_hi'], $x['income_lo'] !== null && $x['income_lo'] === $x['income_hi']),
            $range($x['cost_lo'], $x['cost_hi'], $x['cost_lo'] !== null && $x['cost_lo'] === $x['cost_hi']),
            $range($x['net_lo'], $x['net_hi'], $x['net_exact']), $x['net_exact'] ? $num($x['net_per_m_lo']) : '—', $num($x['coverage_percent']),
            $f['recommended'] === $x['key'] ? 'TAVSIYA' : '', implode(' ', $x['notes']),
        ], $f['variants']);

        $exchange = [
            ['Javob', $f['exchange']['answer_label']],
            ['Izoh', $f['exchange']['text']],
            [$f['exchange']['start_price_exact'] ? "Boshlang'ich narx (taxminiy)" : "Boshlang'ich narx (kamida, noma'lum materiallarsiz)", $num($f['exchange']['start_price'])],
            ["Boshlang'ich narx, 1 m", $num($f['exchange']['start_price_per_m'])],
            ['Lotdagi metall, kg', $num($f['exchange']['lot_metal_kg'])],
            ['', ''],
            ...array_map(fn ($c) => [$c['label'], strtoupper($c['status']).': '.$c['detail']], $f['exchange']['checklist']),
            ['', ''],
            ['', $f['exchange']['disclaimer']],
        ];

        $segments = array_map(fn ($s) => [
            $s['line'], $s['segment_code'], $s['cable_count'], $num($s['remaining_m']), $num($s['value_per_m']), $s['value'] === null ? '≥ '.$s['value_known_part'] : (float) $s['value'],
            $num($s['cost']), $num($s['net']), $s['verdict_label'], $s['is_complex'] ? 'murakkab' : '',
        ], $f['segments']);

        $sens = [];
        if ($f['sensitivity'] !== null) {
            foreach ($f['sensitivity']['rows'] as $row) {
                $sens[] = [($row['price_change'] > 0 ? '+' : '').$row['price_change'].' %', ...array_map(fn ($c) => (float) $c['net'], $row['cells'])];
            }
        }

        return [
            new ArrayExport('Xulosa', ["Ko'rsatkich", 'Qiymat'], $summary),
            new ArrayExport('1 metr', ['Material / xarajat', 'Birlik', '1 m dagi miqdor', 'Chiqim, %', 'Narx', "1 m qiymati, {$f['currency']}", 'Xarajatni qoplash, %'], $metre),
            new ArrayExport('Variantlar', ['Variant', 'Xulosa', 'Daromad', 'Xarajat', 'Sof natija', '1 m natija', 'Qoplash, %', '', 'Izoh'], $variants),
            new ArrayExport('Birja', ['Savol', 'Javob'], $exchange),
            new ArrayExport('Uchastkalar', ['Liniya', 'Uchastka', 'Kabellar', 'Qoldiq, kabel-m', '1 m qiymati', 'Material qiymati', "Xarajat (o'rtacha)", 'Natija', 'Xulosa', 'Belgi'], $segments),
            new ArrayExport('Sezgirlik', ['Narx o\'zgarishi \\ xarajat o\'zgarishi', ...array_map(fn ($c) => ($c > 0 ? '+' : '').$c.' %', $f['sensitivity']['cost_steps'] ?? [])], $sens),
        ];
    }
}

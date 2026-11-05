{{-- Pre-dismantling estimate for management. Plain Blade: edit freely. --}}
@extends('pdf.layout')

@php
    $v = $e['version'];
    $t = $v['snapshot']['totals'] ?? [];
    $s = $v['summary'];
    $m = fn ($x) => $x === null ? "noma'lum" : \App\Support\Format::number($x, 2);
    $money = fn ($x, $missing = 'narx kiritilmagan') => $x === null ? $missing : \App\Support\Format::number($x, 2);
    $q = fn ($x) => $x === null ? "noma'lum" : \App\Support\Format::number($x, 3);
@endphp

@section('title', 'Smeta '.$e['number'])

@section('content')
    <div class="demo" style="border-color:#1c4f82;color:#1c4f82;font-weight:bold;">SMETA / TAXMINIY HISOB-KITOB — amalda bajarilgan xarajat yoki ombor kirimi emas</div>
    @if ($e['is_demo'])
        <div class="demo">DEMO ma'lumot — haqiqiy smeta emas</div>
    @endif
    <h1>Demontaj ishlari smetasi va omborga topshirish prognozi</h1>
    <div class="subtitle">
        {{ $e['number'] }} — {{ $e['title'] }}@if ($e['variant_label']) ({{ $e['variant_label'] }})@endif,
        {{ $v['version_no'] }}-versiya, holati: {{ __('enums.estimate_status.'.$v['status']) }}
    </div>

    <table class="meta">
        <tr><td class="label">Tashkilot</td><td>{{ $e['organization'] }}</td></tr>
        <tr><td class="label">Tanlangan obyektlar</td><td>{{ collect($v['selection_labels'])->flatten()->join('; ') ?: '—' }}</td></tr>
        <tr><td class="label">Hisob-kitob sanasi</td><td>{{ $v['calculated_at'] ? \Illuminate\Support\Carbon::parse($v['calculated_at'])->format('d.m.Y H:i') : '—' }}</td></tr>
        <tr><td class="label">Valyuta</td><td>{{ $s['currency'] }}</td></tr>
    </table>

    <table>
        <tr>
            <th>Trassa uzunligi, m</th><th>Kabellar</th><th>Boshlang'ich, kabel-m</th><th>Tarixiy demontaj</th><th>Platformada demontaj</th>
            <th>O'g'irlangan / yo'qolgan</th><th>Boshqa kamaytirish</th><th>Demontaj uchun qoldiq, kabel-m</th><th>Noaniq</th>
        </tr>
        <tr>
            <td class="num">{{ $m($t['route_m'] ?? null) }}</td><td class="num">{{ $t['cable_count'] ?? 0 }}</td><td class="num">{{ $m($t['baseline_m'] ?? null) }}</td>
            <td class="num">{{ $m($t['historical_m'] ?? '0') }}</td><td class="num">{{ $m($t['platform_m'] ?? '0') }}</td><td class="num">{{ $m($t['theft_m'] ?? '0') }}</td>
            <td class="num">{{ $m($t['other_m'] ?? '0') }}</td><td class="num"><b>{{ $m($t['remaining_m'] ?? null) }}</b></td><td class="num">{{ $m($t['uncertain_m'] ?? '0') }}</td>
        </tr>
    </table>

    <h1 style="font-size:12px;text-align:left;">1. Demontaj ishlari xarajatlari smetasi</h1>
    <table>
        <tr><th>Toifa</th><th>Tavsif</th><th>Birlik</th><th>Miqdor</th><th>Birlik narxi</th><th>Summa</th><th>Formula / asos</th><th>Narx manbasi, sanasi</th></tr>
        @forelse ($v['lines'] as $l)
            <tr>
                <td>{{ $l['category'] }}</td><td>{{ $l['description'] }}</td><td>{{ $l['unit'] }}</td>
                <td class="num">{{ $q($l['quantity']) }}</td>
                <td class="num {{ $l['unit_price'] === null ? 'warn' : '' }}">{{ $money($l['unit_price']) }}</td>
                <td class="num">{{ $l['amount'] === null ? '—' : \App\Support\Format::number($l['amount'], 2) }}</td>
                <td>{{ $l['formula'] }}@if ($l['norm_source'])<br>Norma: {{ $l['norm_source'] }}@endif @if ($l['basis'])<br>{{ $l['basis'] }}@endif</td>
                <td>{{ $l['price_source'] ?? '—' }} {{ $l['price_date'] ? \Illuminate\Support\Carbon::parse($l['price_date'])->format('d.m.Y') : '' }}</td>
            </tr>
        @empty
            <tr><td colspan="8">Xarajat satri kiritilmagan.</td></tr>
        @endforelse
        @foreach ($s['by_category'] as $c)
            <tr>
                <td colspan="5"><b>{{ $c['name'] }}</b>@if (! $c['complete']) <span class="warn">(to'liq emas: {{ $c['unpriced_lines'] }} satrda narx yo'q)</span>@endif</td>
                <td class="num"><b>{{ $c['amount'] === null ? '≥ '.\App\Support\Format::number($c['known_part'], 2) : \App\Support\Format::number($c['amount'], 2) }}</b></td>
                <td colspan="2">1 kabel-m: {{ $c['per_cable_m'] === null ? "hisoblab bo'lmaydi" : \App\Support\Format::number($c['per_cable_m'], 2) }}</td>
            </tr>
        @endforeach
        <tr>
            <td colspan="5"><b>JAMI SMETA</b></td>
            <td class="num"><b>{{ $s['cost_total'] === null ? '≥ '.\App\Support\Format::number($s['cost_known_part'], 2).' (to\'liq emas)' : \App\Support\Format::number($s['cost_total'], 2) }}</b></td>
            <td colspan="2"><b>1 fizik kabel-metr: {{ $s['cost_per_cable_m'] === null ? "hisoblab bo'lmaydi" : \App\Support\Format::number($s['cost_per_cable_m'], 2).' '.$s['currency'].'/m' }}</b></td>
        </tr>
    </table>

    <h1 style="font-size:12px;text-align:left;">2. Olinishi kutilayotgan materiallar va omborga topshirish prognozi</h1>
    <table>
        <tr><th>Material</th><th>Birlik</th><th>Nazariy miqdor</th><th>Qaytarish, %</th><th>Omborga kutilayotgan</th><th>Birlik bahosi</th><th>Baho manbasi, sanasi</th><th>Qiymat</th></tr>
        @foreach ($v['recovery'] as $r)
            <tr>
                <td>{{ $r['name'] }}</td><td>{{ $r['unit'] === 'pcs' ? 'dona' : $r['unit'] }}</td>
                <td class="num">{{ $r['theoretical_quantity'] === null ? "noma'lum (ma'lum qismi ".\App\Support\Format::number($r['theoretical_known_part'], 3).')' : \App\Support\Format::number($r['theoretical_quantity'], 3) }}</td>
                <td class="num">{{ $r['expected_recovery_percent'] === null ? 'kiritilmagan' : \App\Support\Format::number($r['expected_recovery_percent'], 2) }}</td>
                <td class="num">{{ $q($r['expected_warehouse_quantity']) }}</td>
                <td class="num">{{ $r['unit_price'] === null ? 'baho kiritilmagan' : \App\Support\Format::number($r['unit_price'], 2).' '.$r['price_currency'] }}</td>
                <td>{{ $r['price_source'] ?? '—' }} {{ $r['price_date'] ? \Illuminate\Support\Carbon::parse($r['price_date'])->format('d.m.Y') : '' }}</td>
                <td class="num">{{ $r['value'] === null ? '—' : \App\Support\Format::number($r['value'], 2) }}</td>
            </tr>
        @endforeach
    </table>
    <p>Nazariy, amalda ajratib olingan va ombor qabul qilgan miqdor alohida ko'rsatkichlar; bu jadval faqat prognoz.
        Sof iqtisodiy natija: {{ $s['net_result'] === null ? $s['net_result_reason'] : \App\Support\Format::number($s['net_result'], 2).' '.$s['currency'] }}</p>

    @if (! empty($v['snapshot']['warnings']))
        <h1 style="font-size:12px;text-align:left;">Ogohlantirishlar</h1>
        <ul>
            @foreach ($v['snapshot']['warnings'] as $w)
                <li class="{{ $w['level'] === 'warning' ? 'warn' : '' }}">{{ $w['message'] }}</li>
            @endforeach
        </ul>
    @endif

    <p style="font-size:8px;color:#495057;">
        @foreach ($v['snapshot']['formulas'] ?? [] as $f){{ $f }}. @endforeach
        Material tarkibi manbalari: reyestrdagi tasdiqlangan tarkib versiyalari (kabel → uchastka → liniya → kabel turi).
    </p>

    <table class="signatures">
        <tr>
            <td>Hisob-kitobni tuzdi: {{ $v['prepared_by'] ?? '____________' }}<br>Sana: {{ $v['created_at'] ? \Illuminate\Support\Carbon::parse($v['created_at'])->format('d.m.Y') : '________' }}</td>
            <td>Texnik tekshirdi: {{ $v['technical_checked_by'] ?? '____________' }}<br>Sana: {{ $v['technical_checked_at'] ? \Illuminate\Support\Carbon::parse($v['technical_checked_at'])->format('d.m.Y') : '________' }}</td>
            <td>Narxlarni tekshirdi: {{ $v['prices_checked_by'] ?? '____________' }}<br>Sana: {{ $v['prices_checked_at'] ? \Illuminate\Support\Carbon::parse($v['prices_checked_at'])->format('d.m.Y') : '________' }}</td>
            <td>Tasdiqladi: {{ $v['approved_by'] ?? '____________' }}<br>Sana: {{ $v['approved_at'] ? \Illuminate\Support\Carbon::parse($v['approved_at'])->format('d.m.Y') : '________' }}</td>
        </tr>
    </table>
@endsection

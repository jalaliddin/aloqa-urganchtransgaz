{{-- Economic justification of dismantling for management. Plain Blade: edit freely. --}}
@extends('pdf.layout')

@php
    $cur = $f['currency'] === 'UZS' ? "so'm" : $f['currency'];
    $m = fn ($x, $d = 2) => $x === null ? "noma'lum" : \App\Support\Format::number($x, $d);
    $range = fn ($lo, $hi, $exact) => $exact ? $m($lo) : (($lo === null ? '…' : '≥ '.$m($lo)).($hi === null ? '' : ' … '.$m($hi)));
    $pm = $f['per_metre'];
    $verdictColor = ['profitable' => '#2b8a3e', 'marginal' => '#e67700', 'unprofitable' => '#c92a2a', 'indeterminate' => '#495057', 'not_entered' => '#868e96', 'baseline' => '#495057'];
@endphp

@section('title', 'Iqtisodiy asoslash '.$estimate['number'])

@section('content')
    <div class="demo" style="border-color:#1c4f82;color:#1c4f82;font-weight:bold;">SMETA / TAXMINIY HISOB-KITOB — iqtisodiy asoslash, amaldagi xarajat yoki ombor kirimi emas</div>
    @if ($estimate['is_demo'])
        <div class="demo">DEMO ma'lumot — haqiqiy hisob-kitob emas</div>
    @endif
    <h1>Demontaj ishlari o'zini oqlaydimi: variantlar va xulosa</h1>
    <div class="subtitle">
        {{ $estimate['number'] }} — {{ $estimate['title'] }}@if ($estimate['variant_label']) ({{ $estimate['variant_label'] }})@endif,
        {{ $version->version_no }}-versiya, {{ $estimate['organization'] }}
    </div>

    <table class="meta">
        <tr><td class="label">Obyektlar</td><td>{{ collect($selection)->flatten()->join('; ') ?: '—' }}</td></tr>
        <tr><td class="label">Demontaj uchun qoldiq</td><td>{{ $m($f['remaining_m']) }} kabel-m (trassa {{ $m($f['route_m']) }} m, {{ $f['cable_count'] }} kabel)</td></tr>
        <tr><td class="label">Hisob-kitob sanasi</td><td>{{ $version->calculated_at?->format('d.m.Y H:i') ?? '—' }}</td></tr>
    </table>

    <table>
        <tr>
            <th style="width:33%">1 metr kabeldan olinadi</th>
            <th style="width:33%">1 metrni demontaj qilishga sarflanadi</th>
            <th>O'z kuchimiz bilan demontaj</th>
        </tr>
        <tr>
            <td class="num" style="font-size:14px;">{{ $pm['value_complete'] ? '' : '≥ ' }}{{ $m($pm['value_lo']) }} {{ $cur }}</td>
            <td class="num" style="font-size:14px;">{{ $pm['cost_complete'] ? '' : '≥ ' }}{{ $m($pm['cost_lo']) }} {{ $cur }}</td>
            <td style="font-size:14px;font-weight:bold;color:{{ $verdictColor[$f['own_verdict']] }}">
                {{ $f['own_verdict_label'] }}@if ($pm['net'] !== null) ({{ (float) $pm['net'] > 0 ? '+' : '' }}{{ $m($pm['net']) }} {{ $cur }}/m, qoplash {{ $m($pm['coverage_percent'], 1) }} %)@endif
            </td>
        </tr>
    </table>

    <h1 style="font-size:12px;text-align:left;">Xulosa</h1>
    <ol>
        @foreach ($f['conclusions'] as $c)
            <li>{{ $c }}</li>
        @endforeach
    </ol>

    <h1 style="font-size:12px;text-align:left;">1 metr kabel: nima olinadi va nima sarflanadi</h1>
    <table>
        <tr><th>Material</th><th>1 m dagi miqdor</th><th>Omborga yetib borishi</th><th>Narx</th><th>1 m qiymati, {{ $cur }}</th><th>Xarajatni qoplaydi</th></tr>
        @foreach ($f['materials'] as $row)
            <tr>
                <td>{{ $row['name'] }}</td>
                <td class="num">{{ $m($row['quantity_per_m'], 4) }} {{ $row['unit'] === 'pcs' ? 'dona' : $row['unit'] }}</td>
                <td class="num">{{ $m($row['recovery_percent'], 1) }} %@if ($row['recovery_assumed']) (faraz)@endif</td>
                <td class="num {{ $row['price'] === null ? 'warn' : '' }}">{{ $row['price'] === null ? 'narx kiritilmagan' : $m($row['price']).' / '.($row['unit'] === 'pcs' ? 'dona' : $row['unit']) }}</td>
                <td class="num">{{ $m($row['value_per_m']) }}</td>
                <td class="num">{{ $row['cost_share_percent'] === null ? '—' : $m($row['cost_share_percent'], 1).' %' }}</td>
            </tr>
        @endforeach
        <tr><th colspan="4">Jami olinadi</th><th class="num">{{ $pm['value_complete'] ? '' : '≥ ' }}{{ $m($pm['value_lo']) }}</th><th></th></tr>
    </table>
    <table>
        <tr><th>Xarajat toifasi</th><th>1 m ga, {{ $cur }}</th><th>Ulushi</th></tr>
        @foreach ($f['costs'] as $c)
            <tr><td>{{ $c['name'] }}</td><td class="num">{{ $c['per_m'] === null ? "to'liq emas" : $m($c['per_m']) }}</td><td class="num">{{ $c['share_percent'] === null ? '—' : $m($c['share_percent'], 1).' %' }}</td></tr>
        @endforeach
        <tr><th>Jami sarflanadi</th><th class="num">{{ $pm['cost_complete'] ? '' : '≥ ' }}{{ $m($pm['cost_lo']) }}</th><th></th></tr>
    </table>

    <h1 style="font-size:12px;text-align:left;">Variantlar</h1>
    <table>
        <tr><th>Variant</th><th>Daromad, {{ $cur }}</th><th>Xarajat, {{ $cur }}</th><th>Sof natija, {{ $cur }}</th><th>1 m natija</th><th>Xulosa</th></tr>
        @foreach ($f['variants'] as $v)
            <tr @if ($f['recommended'] === $v['key']) style="background:#e6fcf5;" @endif>
                <td><b>{{ $v['label'] }}</b>@if ($f['recommended'] === $v['key']) — TAVSIYA @endif<br><span style="color:#495057">{{ $v['description'] }}</span>
                    @foreach ($v['notes'] as $n)<br><span style="color:#868e96">{{ $n }}</span>@endforeach</td>
                <td class="num">{{ $v['income_lo'] === null && $v['income_hi'] === null ? '—' : $range($v['income_lo'], $v['income_hi'], $v['income_lo'] === $v['income_hi']) }}</td>
                <td class="num">{{ $v['cost_lo'] === null && $v['cost_hi'] === null ? '—' : $range($v['cost_lo'], $v['cost_hi'], $v['cost_lo'] === $v['cost_hi']) }}</td>
                <td class="num">{{ $v['net_lo'] === null && $v['net_hi'] === null ? '—' : $range($v['net_lo'], $v['net_hi'], $v['net_exact']) }}</td>
                <td class="num">{{ $v['net_exact'] ? $m($v['net_per_m_lo']) : '—' }}</td>
                <td style="color:{{ $verdictColor[$v['verdict']] }};font-weight:bold;">{{ $v['verdict_label'] }}</td>
            </tr>
        @endforeach
    </table>

    @if ($f['break_even'])
        @php($b = $f['break_even'])
        <h1 style="font-size:12px;text-align:left;">Zararsizlik nuqtasi</h1>
        <table>
            <tr><th>1 m uchun ruxsat etiladigan eng katta xarajat</th><th>Narxlar qancha o'zgarsa teng bo'ladi</th><th>Omborga kamida yetib borishi kerak</th></tr>
            <tr>
                <td class="num">{{ $m($b['max_cost_per_m']) }} {{ $cur }}/m</td>
                <td class="num">{{ $b['price_change_percent'] === null ? '—' : ($b['price_change_percent'] > 0 ? '+' : '').$m($b['price_change_percent'], 1).' %' }}</td>
                <td class="num">{{ $b['recovery_percent'] === null ? '—' : $m($b['recovery_percent'], 1).' %' }}@if (($b['recovery_percent'] ?? 0) > 100) (erishib bo'lmaydi)@endif</td>
            </tr>
        </table>
    @endif

    @if ($f['sensitivity'])
        <h1 style="font-size:12px;text-align:left;">Sezgirlik: o'z kuchimiz bilan demontaj sof natijasi, {{ $cur }}</h1>
        <table style="font-size:8px;">
            <tr><th>Narx \ xarajat</th>@foreach ($f['sensitivity']['cost_steps'] as $c)<th class="num">{{ $c > 0 ? '+' : '' }}{{ $c }} %</th>@endforeach</tr>
            @foreach ($f['sensitivity']['rows'] as $row)
                <tr>
                    <th>{{ $row['price_change'] > 0 ? '+' : '' }}{{ $row['price_change'] }} %</th>
                    @foreach ($row['cells'] as $cell)
                        <td class="num" style="color:{{ $verdictColor[$cell['verdict']] }}">{{ $m($cell['net'], 0) }}</td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    @endif

    <h1 style="font-size:12px;text-align:left;">Birja savdosiga chiqarish mumkinmi?</h1>
    <p><b>{{ $f['exchange']['answer_label'] }}.</b> {{ $f['exchange']['text'] }}
        @if ($f['exchange']['start_price'] !== null) Taxminiy boshlang'ich narx: {{ $f['exchange']['start_price_exact'] ? '' : 'kamida ' }}{{ $m($f['exchange']['start_price']) }} {{ $cur }} ({{ $m($f['exchange']['start_price_per_m']) }} {{ $cur }}/m){{ $f['exchange']['start_price_exact'] ? '' : " — noma'lum materiallarsiz" }}.@endif</p>
    <table>
        <tr><th>Shart</th><th>Holat</th><th>Izoh</th></tr>
        @foreach ($f['exchange']['checklist'] as $c)
            <tr>
                <td>{{ $c['label'] }}</td>
                <td class="{{ $c['status'] === 'blocker' ? 'warn' : '' }}">{{ ['ok' => 'bajarilgan', 'warning' => 'diqqat', 'blocker' => "to'siq", 'info' => "ma'lumot"][$c['status']] }}</td>
                <td>{{ $c['detail'] }}</td>
            </tr>
        @endforeach
    </table>
    <p style="font-size:8px;color:#495057;">{{ $f['exchange']['disclaimer'] }}</p>

    @if (count($f['segments']) > 1)
        <h1 style="font-size:12px;text-align:left;">Uchastkalar bo'yicha</h1>
        <table style="font-size:8px;">
            <tr><th>Uchastka</th><th>Qoldiq, kabel-m</th><th>1 m qiymati</th><th>Material qiymati</th><th>Xarajat (o'rtacha)</th><th>Natija</th><th>Xulosa</th></tr>
            @foreach ($f['segments'] as $s)
                <tr>
                    <td>{{ $s['segment_code'] }}@if ($s['is_complex']) <span class="warn">(murakkab)</span>@endif</td>
                    <td class="num">{{ $m($s['remaining_m']) }}</td>
                    <td class="num">{{ $m($s['value_per_m']) }}</td>
                    <td class="num">{{ $s['value'] === null ? '≥ '.$m($s['value_known_part']) : $m($s['value']) }}</td>
                    <td class="num">{{ $m($s['cost']) }}</td>
                    <td class="num">{{ $m($s['net']) }}</td>
                    <td style="color:{{ $verdictColor[$s['verdict']] }}">{{ $s['verdict_label'] }}</td>
                </tr>
            @endforeach
        </table>
        <p style="font-size:8px;color:#495057;">Xarajat uchastkalarga 1 kabel-metr bo'yicha o'rtacha taqsimlangan; murakkab uchastkalarda haqiqiy xarajat yuqori bo'lishi mumkin.</p>
    @endif

    <p style="font-size:8px;color:#495057;"><b>Farazlar:</b> @foreach ($f['assumptions'] as $a){{ $a }} @endforeach
        @if ($f['missing'] !== []) <b>Yetishmayotgan ma'lumot:</b> {{ implode('; ', $f['missing']) }}.@endif</p>

    <table class="signatures">
        <tr>
            <td>Hisob-kitobni tuzdi: ____________<br>Sana: ________</td>
            <td>Texnik tekshirdi: {{ $version->technicalChecker?->name ?? '____________' }}</td>
            <td>Narxlarni tekshirdi: {{ $version->pricesChecker?->name ?? '____________' }}</td>
            <td>Tasdiqladi: {{ $version->approver?->name ?? '____________' }}</td>
        </tr>
    </table>
@endsection

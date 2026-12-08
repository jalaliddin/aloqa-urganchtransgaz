@extends('pdf.layout')

@section('title', 'Bayonnoma '.$p->number)

@php
    $a = $p->analysis ?? [];
    $cur = ($a['currency'] ?? 'UZS') === 'UZS' ? "so'm" : $a['currency'];
    $money = fn ($v) => $v === null ? "noma'lum" : \App\Support\Format::number($v, 2).' '.$cur;
    $net = function ($v) use ($money) {
        if ($v['verdict'] === 'not_entered') return "ma'lumot kiritilmagan";
        if ($v['net_exact']) return $money($v['net_lo']);
        if ($v['net_hi'] === null) return 'kamida '.$money($v['net_lo']);
        return $money($v['net_lo']).' — '.$money($v['net_hi']);
    };
    $roleOrder = ['chair' => 0, 'member' => 1, 'secretary' => 2];
    $roleLabel = ['chair' => 'Komissiya raisi', 'member' => "Komissiya a'zosi", 'secretary' => 'Kotib'];
    $members = collect($p->members ?? [])->filter(fn ($m) => trim((string) ($m['full_name'] ?? '')) !== '')->sortBy(fn ($m) => $roleOrder[$m['role']] ?? 1)->values();
    $variants = collect($a['variants'] ?? []);
    $chosen = $variants->firstWhere('key', $p->chosen_variant);
    $org = $p->estimate->organization?->name ?? 'Markaziy apparat';
    $pm = $a['per_metre'] ?? [];
@endphp

@section('content')
    <style>
        .doc { font-size: 11px; line-height: 1.45; }
        .doc p { margin: 0 0 6px; text-align: justify; }
        .org { text-align: center; font-weight: bold; margin-bottom: 8px; }
        .draft { border: 1px dashed #868e96; color: #868e96; padding: 3px; text-align: center; margin-bottom: 8px; }
        .row td { border: none; padding: 0 0 8px; }
        ol { margin: 0 0 8px 18px; padding: 0; }
        ol li { margin-bottom: 4px; text-align: justify; }
        .chosen { font-weight: bold; }
    </style>
    <div class="doc">
        @if ($p->is_demo)
            <div class="demo">DEMO MA'LUMOT — haqiqiy hujjat emas</div>
        @endif
        @if ($p->status->value !== 'signed')
            <div class="draft">LOYIHA — imzolanmagan nusxa</div>
        @endif

        <div class="org">{{ $org }}</div>
        <h1>Bayonnoma № {{ $p->number }}</h1>
        <div class="subtitle">aloqa kabel liniyasini demontaj qilishning iqtisodiy maqsadga muvofiqligi bo'yicha komissiya yig'ilishi</div>
        <table class="row"><tr><td>{{ $p->place }}</td><td style="text-align: right">{{ $p->meeting_date->format('d.m.Y') }}</td></tr></table>

        <p><b>Komissiya tarkibi:</b></p>
        <table>
            @foreach ($members as $m)
                <tr><td style="width: 26%">{{ $roleLabel[$m['role']] ?? '' }}</td><td style="width: 34%">{{ $m['full_name'] }}</td><td>{{ $m['position'] ?? '' }}</td></tr>
            @endforeach
        </table>

        <p><b>Kun tartibi:</b> {{ $p->agenda }}</p>

        <p><b>Eshitildi:</b></p>
        @foreach (preg_split('/\R/', (string) $p->heard) as $line)
            @if (trim($line) !== '')
                <p>{{ $line }}</p>
            @endif
        @endforeach

        <p><b>Asosiy ko'rsatkichlar</b> ({{ $p->estimate->number }} smetasi, {{ $p->version->version_no }}-versiya):</p>
        <table>
            <tr><th>1 metr kabeldan olinadigan qiymat</th><th>1 metr demontaj xarajati</th><th>1 metrdan sof natija</th><th>Xulosa</th></tr>
            <tr>
                <td class="num">{{ ($pm['value_complete'] ?? true) ? '' : 'kamida ' }}{{ $money($pm['value_lo'] ?? null) }}</td>
                <td class="num">{{ $money($pm['cost_lo'] ?? null) }}</td>
                <td class="num">{{ ($pm['net'] ?? null) !== null ? $money($pm['net']) : (($pm['net_lo'] ?? null) !== null ? 'kamida '.$money($pm['net_lo']) : "noma'lum") }}</td>
                <td>{{ $a['own_verdict_label'] ?? '' }}</td>
            </tr>
        </table>
        <table>
            <tr><th>Variant</th><th class="num">Sof natija</th><th>Baho</th><th>Tizim tavsiyasi</th></tr>
            @foreach ($variants as $v)
                <tr class="{{ $v['key'] === $p->chosen_variant ? 'chosen' : '' }}">
                    <td>{{ $v['label'] }}{{ $v['key'] === $p->chosen_variant ? ' — tanlandi' : '' }}</td>
                    <td class="num">{{ $net($v) }}</td>
                    <td>{{ $v['verdict_label'] }}</td>
                    <td>{{ $v['key'] === $p->recommended_variant ? 'tavsiya etilgan' : '' }}</td>
                </tr>
            @endforeach
        </table>

        <p><b>Komissiya qaror qildi:</b></p>
        <ol>
            @foreach ($p->decisions ?? [] as $d)
                <li>{{ $d }}</li>
            @endforeach
        </ol>

        @if ($p->chosen_variant && $p->recommended_variant && $p->chosen_variant !== $p->recommended_variant && $p->decision_reason)
            <p><b>Tizim tavsiyasidan farqli qaror asosi:</b> {{ $p->decision_reason }}</p>
        @endif
        @foreach ($members->where('opinion', 'dissent') as $m)
            <p><b>Alohida fikr</b> ({{ $m['full_name'] }}): {{ $m['note'] }}</p>
        @endforeach

        <table class="signatures">
            @foreach ($members as $m)
                <tr>
                    <td style="width: 28%">{{ $roleLabel[$m['role']] ?? '' }}</td>
                    <td style="width: 32%">____________________</td>
                    <td>{{ $m['full_name'] }}</td>
                </tr>
            @endforeach
        </table>

        @if ($p->status->value === 'signed')
            <p style="font-size: 9px; color: #495057">Imzolangan nusxa tizimda ro'yxatga olingan: {{ $p->signed_at?->format('d.m.Y H:i') }}, {{ $p->signer?->name }}.</p>
        @endif
    </div>
@endsection

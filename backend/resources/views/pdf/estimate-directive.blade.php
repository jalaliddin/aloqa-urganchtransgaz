@extends('pdf.layout')

@section('title', 'Buyruq '.($d->number ?? 'loyihasi'))

@section('content')
    <style>
        .doc { font-size: 12px; line-height: 1.5; }
        .doc p { margin: 0 0 8px; text-align: justify; }
        .org { text-align: center; font-weight: bold; font-size: 13px; }
        .kind { text-align: center; font-weight: bold; font-size: 16px; letter-spacing: 3px; margin: 10px 0; }
        .row td { border: none; padding: 0 0 10px; }
        .title { text-align: center; font-weight: bold; margin: 6px 40px 12px; }
        .draft { border: 1px dashed #868e96; color: #868e96; padding: 3px; text-align: center; margin-bottom: 8px; }
        ol { margin: 0 0 10px 18px; padding: 0; }
        ol li { margin-bottom: 6px; text-align: justify; }
        .who { color: #343a40; font-style: italic; }
        .sign td { border: none; padding-top: 28px; font-weight: bold; }
    </style>
    <div class="doc">
        @if ($d->is_demo)
            <div class="demo">DEMO MA'LUMOT — haqiqiy hujjat emas</div>
        @endif
        @if ($d->status->value !== 'issued')
            <div class="draft">BUYRUQ LOYIHASI — imzolanmagan, raqam va sana ro'yxatga olishda beriladi</div>
        @endif

        <div class="org">{{ $d->estimate->organization?->name ?? 'Markaziy apparat' }}</div>
        <div class="kind">BUYRUQ</div>
        <table class="row">
            <tr>
                <td style="width: 33%">{{ $d->order_date?->format('d.m.Y') ?? '«___» __________ 20__ y.' }}</td>
                <td style="width: 34%; text-align: center">{{ $d->place }}</td>
                <td style="text-align: right">№ {{ $d->number ?? '______' }}</td>
            </tr>
        </table>

        <div class="title">{{ $d->title }}</div>

        <p>{{ $d->preamble }} <b>BUYURAMAN:</b></p>

        <ol>
            @foreach ($d->items ?? [] as $item)
                <li>
                    {{ $item['text'] }}
                    @if (! empty($item['responsible']) || ! empty($item['deadline']))
                        <span class="who">
                            @if (! empty($item['responsible']))Mas'ul: {{ $item['responsible'] }}.@endif
                            @if (! empty($item['deadline'])) Muddat: {{ \Illuminate\Support\Carbon::parse($item['deadline'])->format('d.m.Y') }}.@endif
                        </span>
                    @endif
                </li>
            @endforeach
        </ol>

        <p>{{ str_starts_with((string) $d->basis, 'Asos') ? '' : 'Asos: ' }}{{ $d->basis }}</p>

        <table class="sign">
            <tr><td style="width: 50%">{{ $d->signer_position }}</td><td style="text-align: right">{{ $d->signer_name ?? '____________________' }}</td></tr>
        </table>
    </div>
@endsection

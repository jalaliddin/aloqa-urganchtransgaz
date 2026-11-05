{{-- Any report as a landscape table: same rows and totals as the Excel/CSV export. --}}
@extends('pdf.layout')

@section('title', $title)

@section('content')
    <h1>{{ $title }}</h1>
    <div class="subtitle">
        {{ now()->format('d.m.Y') }}
        @foreach ($filters as $key => $value)
            @if (! in_array($key, ['page', 'per_page'], true))
                · {{ $key }}: {{ is_bool($value) ? ($value ? 'ha' : "yo'q") : $value }}
            @endif
        @endforeach
    </div>
    <table style="font-size: 8px;">
        <thead>
            <tr>
                @foreach ($headings as $heading)
                    <th>{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    @foreach ($row as $i => $cell)
                        @php($type = $columns[$i]['type'] ?? 'text')
                        @if (is_float($cell) || is_int($cell))
                            <td class="num">{{ \App\Support\Format::number($cell, in_array($type, ['mass', 'quantity'], true) ? 3 : 2) }}</td>
                        @else
                            <td>{{ $cell }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($headings) }}">Ma'lumot topilmadi.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection

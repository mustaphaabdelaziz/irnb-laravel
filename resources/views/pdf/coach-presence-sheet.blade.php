@php
    $L = fn (string $key) => \App\Support\UiLang::get($key);
    $start = $rtl ? 'right' : 'left';
    $footer = ($branch ? $branch.' · ' : '').$monthLabel.' — '.strtr($L('att.sheet.page'), ['{page}' => '{PAGENO}', '{pages}' => '{nbpg}']);
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-size: 9px; color: #1e293b; }
        .title { font-size: 15px; font-weight: bold; color: #02a85c; }
        .sub { font-size: 11px; color: #334155; margin-bottom: 6px; }
        table.sheet { width: 100%; border-collapse: collapse; }
        table.sheet th { background: #f1f5f9; color: #334155; font-size: 8px; padding: 2px; border: 1px solid #94a3b8; text-align: center; }
        table.sheet td { height: 6mm; padding: 1px 2px; border: 1px solid #94a3b8; text-align: center; font-size: 8px; font-weight: bold; }
        td.name { text-align: {{ $start }}; white-space: nowrap; }
        th.total, td.total { background: #f8fafc; }
        .legend { margin-top: 5px; font-size: 8px; color: #64748b; }
        .muted { color: #64748b; }
    </style>
</head>
<body>
    <htmlpagefooter name="sheet"><div style="font-size:7px; color:#94a3b8; text-align:center;">{{ $footer }}</div></htmlpagefooter>
    <sethtmlpagefooter name="sheet" value="on" />

    @include('pdf.partials.header')
    <div class="title">{{ $L('coach.sheet.title') }}</div>
    <div class="sub">@if ($branch){{ $L('branch') }}: <b>{{ $branch }}</b> &middot; @endif{{ $L('coach.sheet.month') }}: <b>{{ $monthLabel }}</b></div>

    @if ($rows === [])
        <div class="muted">{{ $L('coach.sheet.none') }}</div>
    @else
        <table class="sheet">
            <thead>
                <tr>
                    <th>{{ $L('att.coach') }}</th>
                    @foreach ($days as $day)
                        <th>{{ $day }}</th>
                    @endforeach
                    <th class="total">{{ $L('coach.page.counted') }}</th>
                    <th class="total">{{ $L('coach.page.absences') }}</th>
                    <th class="total">{{ $L('coach.page.replacements') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td class="name">{{ $row['name'] }}</td>
                        @foreach ($days as $day)
                            <td>{{ $row['cells'][$day] ?? '' }}</td>
                        @endforeach
                        <td class="total">{{ $row['present'] }}</td>
                        <td class="total">{{ $row['absent'] }}</td>
                        <td class="total">{{ $row['replacements'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div class="legend">{{ $L('coach.sheet.legend') }}</div>
    @endif
</body>
</html>

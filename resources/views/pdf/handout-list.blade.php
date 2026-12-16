@php
    $L = fn (string $key) => \App\Support\UiLang::get($key);
    $title = trim($clubName.' '.$shortName);
    $footer = $title.' — '.strtr($L('att.sheet.page'), ['{page}' => '{PAGENO}', '{pages}' => '{nbpg}']);
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-size: 11px; color: #1e293b; }
        table.head { width: 100%; border-bottom: 2px solid #0070c0; margin-bottom: 10px; }
        table.head td { vertical-align: middle; padding-bottom: 6px; }
        .club { font-size: 26px; font-weight: bold; color: #0070c0; text-align: center; }
        .title { font-size: 15px; font-weight: bold; color: #0f172a; }
        .sub { font-size: 10px; color: #64748b; margin-bottom: 6px; }
        table.stats { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table.stats td { width: 25%; text-align: center; padding: 5px; border: 1px solid #b6cde3; background: #f5f9fd; }
        table.stats .n { font-size: 14px; font-weight: bold; color: #0f3d66; }
        table.stats .l { font-size: 9px; color: #64748b; }
        table.rows { width: 100%; border-collapse: collapse; }
        table.rows th { background: #e8f1fa; color: #0f3d66; font-size: 10px; padding: 5px; border: 1px solid #b6cde3; text-align: center; }
        table.rows td { padding: 5px; border: 1px solid #cbd5e1; height: 22px; }
        td.c { text-align: center; }
        td.sign { width: 22%; }
        .num { font-family: monospace; }
        .empty { padding: 20px; text-align: center; color: #94a3b8; }
    </style>
</head>
<body>
    <htmlpagefooter name="list"><div style="font-size:7px; color:#94a3b8; text-align:center;">{{ $footer }}</div></htmlpagefooter>
    <sethtmlpagefooter name="list" value="on" />

    <table class="head" dir="rtl">
        <tr>
            <td style="width:15%; text-align:center;">
                @if (!empty($logo))<img src="{{ $logo }}" style="width:22mm; height:22mm;">@endif
            </td>
            <td style="width:70%; text-align:center;"><div class="club" dir="rtl">{{ $title }}</div></td>
            <td style="width:15%; text-align:center;">
                @if (!empty($logo))<img src="{{ $logo }}" style="width:22mm; height:22mm;">@endif
            </td>
        </tr>
    </table>

    <div class="title">{{ $handout }}</div>
    <div class="sub"><bdi dir="ltr">{{ $printedOn }}</bdi></div>

    <table class="stats">
        <tr>
            <td><div class="n">{{ $stats['total'] }}</div><div class="l">{{ $L('total_players') }}</div></td>
            <td><div class="n">{{ $stats['taken'] }}</div><div class="l">{{ $L('handout.state.taken') }}</div></td>
            <td><div class="n">{{ $stats['partial'] }}</div><div class="l">{{ $L('handout.state.partial') }}</div></td>
            <td><div class="n">{{ $stats['not_taken'] }}</div><div class="l">{{ $L('handout.state.not_taken') }}</div></td>
        </tr>
    </table>

    @if (count($rows) === 0)
        <div class="empty">{{ $L('handout.no_players') }}</div>
    @else
        <table class="rows">
            <thead>
                <tr>
                    <th>#</th>
                    <th>{{ $L('col.player_name') }}</th>
                    <th>{{ $L('col.category') }}</th>
                    @foreach ($pieces as $piece)
                        <th>{{ $piece['name'] }}</th>
                    @endforeach
                    <th>{{ $L('handout.size') }}</th>
                    <th>{{ $L('handout.shirt_number') }}</th>
                    <th>{{ $L('handout.signature') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $i => $row)
                    <tr>
                        <td class="c">{{ $i + 1 }}</td>
                        <td>{{ $row['player']['fullname'] ?? '-' }}</td>
                        <td>{{ $row['category']['name'] ?? '-' }}</td>
                        @foreach ($pieces as $piece)
                            <td class="c">{{ in_array($piece['id'], $row['piece_ids'], true) ? '✓' : '' }}</td>
                        @endforeach
                        <td class="c">{{ $row['size'] }}</td>
                        <td class="c num">{{ $row['shirt_number'] }}</td>
                        <td class="sign"></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>

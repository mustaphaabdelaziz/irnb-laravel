@php
    $L = fn (string $key) => \App\Support\UiLang::get($key);
    $money = fn ($value) => number_format((float) $value, 2, ',', ' ').' '.$club['currency'];
    $start = $rtl ? 'right' : 'left';
    $closing = (float) $statement['closing'];
    $deductions = array_values(array_filter($statement['adjustments'], fn (array $a) => (float) $a['amount'] < 0));
    $footer = strtr($L('att.sheet.page'), ['{page}' => '{PAGENO}', '{pages}' => '{nbpg}']);
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-size: 10px; color: #1e293b; }
        .title { font-size: 17px; font-weight: bold; color: #02a85c; margin-top: 4px; }
        .sub { font-size: 11px; color: #334155; margin-bottom: 8px; }
        .h { font-size: 11px; font-weight: bold; margin: 10px 0 3px; color: #334155; }
        table.t { width: 100%; border-collapse: collapse; }
        table.t th { background: #f1f5f9; color: #334155; font-size: 9px; padding: 3px 4px; border: 1px solid #94a3b8; text-align: {{ $start }}; }
        table.t td { padding: 3px 4px; border: 1px solid #cbd5e1; vertical-align: top; }
        td.num, th.num { text-align: {{ $rtl ? 'left' : 'right' }}; white-space: nowrap; }
        td.lbl { background: #f8fafc; font-weight: bold; color: #475569; }
        .void { text-decoration: line-through; color: #94a3b8; }
        .closing td { font-size: 12px; font-weight: bold; }
        .muted { color: #64748b; }
    </style>
</head>
<body dir="{{ $rtl ? 'rtl' : 'ltr' }}">
    <htmlpagefooter name="stmt"><div style="font-size:7px; color:#94a3b8; text-align:center;"><bdo dir="ltr">{{ $from }} – {{ $to }}</bdo> — {{ $footer }}</div></htmlpagefooter>
    <sethtmlpagefooter name="stmt" value="on" />

    @include('pdf.partials.header')
    <div class="title">{{ $L('coach.statement.title') }}</div>
    <div class="sub"><b>{{ \App\Support\PdfText::ltrIfLatin($coach->name) }}</b> &middot; {{ $L('coach.money.period') }}: <bdo dir="ltr">{{ $from }} – {{ $to }}</bdo></div>

    <table class="t">
        <tr><td class="lbl">{{ $L('coach.money.opening') }}</td><td class="num"><bdo dir="ltr">{{ $money($statement['opening']) }}</bdo></td></tr>
    </table>

    <div class="h">{{ $L('coach.money.sessions') }}</div>
    <table class="t">
        <thead>
            <tr>
                <th style="width:22%;">{{ $L('date') }}</th>
                <th>{{ $L('coach.money.reason') }}</th>
                <th class="num" style="width:18%;">{{ $L('coach.money.amount') }}</th>
                <th style="width:16%;">{{ $L('coach.money.status') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td><bdo dir="ltr">{{ $row['date'] }}@if ($row['time']) {{ $row['time'] }}@endif</bdo></td>
                    <td>@if ($row['type'] === 'adjustment')<b>{{ $L('coach.money.bonus') }}</b> · @endif{{ \App\Support\PdfText::ltrIfLatin($row['label']) }}</td>
                    <td class="num"><bdo dir="ltr">{{ $money($row['amount']) }}</bdo></td>
                    <td>{{ $row['status'] ? $L('coach.status.'.$row['status']) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">—</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($deductions !== [])
        <div class="h">{{ $L('coach.money.adjustments') }}</div>
        <table class="t">
            <thead>
                <tr>
                    <th style="width:22%;">{{ $L('date') }}</th>
                    <th>{{ $L('coach.money.reason') }}</th>
                    <th class="num" style="width:18%;">{{ $L('coach.money.amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($deductions as $a)
                    <tr>
                        <td><bdo dir="ltr">{{ $a['date'] }}</bdo></td>
                        <td><b>{{ $L('coach.money.deduction') }}</b> · {{ \App\Support\PdfText::ltrIfLatin($a['reason']) }}</td>
                        <td class="num"><bdo dir="ltr">{{ $money(abs((float) $a['amount'])) }}</bdo></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($statement['payments'] !== [])
        <div class="h">{{ $L('coach.money.payments') }}</div>
        <table class="t">
            <thead>
                <tr>
                    <th style="width:16%;">{{ $L('date') }}</th>
                    <th class="num">{{ $L('coach.money.gross') }}</th>
                    <th class="num">{{ $L('coach.money.withheld') }}</th>
                    <th class="num">{{ $L('coach.money.net') }}</th>
                    <th>{{ $L('coach.money.reference') }}</th>
                    <th>{{ $L('coach.money.status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($statement['payments'] as $p)
                    <tr @if ($p['state'] === 'void') class="void" @endif>
                        <td><bdo dir="ltr">{{ $p['date'] }}</bdo></td>
                        <td class="num"><bdo dir="ltr">{{ $money($p['gross']) }}</bdo></td>
                        <td class="num"><bdo dir="ltr">{{ $money($p['withheld']) }}</bdo></td>
                        <td class="num"><bdo dir="ltr">{{ $money($p['net']) }}</bdo></td>
                        <td>@if ($p['reference'])<bdo dir="ltr">{{ $p['reference'] }}</bdo>@else — @endif</td>
                        <td>{{ $L('coach.payment_state.'.$p['state']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="h">&nbsp;</div>
    <table class="t">
        @foreach (['earned', 'deductions', 'paid_gross', 'withheld', 'net_paid'] as $key)
            <tr><td class="lbl" style="width:60%;">{{ $L('coach.money.'.$key) }}</td><td class="num"><bdo dir="ltr">{{ $money($statement['totals'][$key]) }}</bdo></td></tr>
        @endforeach
        <tr class="closing">
            <td class="lbl">{{ $closing < 0 ? $L('coach.money.advance') : $L('coach.money.closing') }}</td>
            <td class="num"><bdo dir="ltr">{{ $money(abs($closing)) }}</bdo></td>
        </tr>
    </table>

    <table style="width:100%; margin-top:30px; text-align:center; font-size:11px;">
        <tr>
            <td style="width:33%; vertical-align:top;">
                <div style="font-weight:bold;">{{ $L('coach.sign.coach') }}</div>
                <div style="margin-top:4px;">{{ \App\Support\PdfText::ltrIfLatin($coach->name) }}</div>
                @include('pdf.partials.sign-line')
            </td>
            <td style="width:33%; vertical-align:top;">
                <div style="font-weight:bold;">{{ $L('po.pdf.treasurer') }}</div>
                <div style="margin-top:4px;">{{ \App\Support\PdfText::ltrIfLatin($signatories['treasurer'] ?? '') }}</div>
                @include('pdf.partials.sign-line')
            </td>
            <td style="width:33%; vertical-align:top;">
                <div style="font-weight:bold;">{{ $L('po.pdf.president') }}</div>
                <div style="margin-top:4px;">{{ \App\Support\PdfText::ltrIfLatin($signatories['president'] ?? '') }}</div>
                @include('pdf.partials.sign-line')
            </td>
        </tr>
    </table>
</body>
</html>

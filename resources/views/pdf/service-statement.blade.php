@php
    $L = fn (string $key) => \App\Support\UiLang::get($key);
    $money = fn ($value) => number_format((float) $value, 2, ',', ' ').' '.$club['currency'];
    $start = $rtl ? 'right' : 'left';
    $closing = (float) $statement['closing'];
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
    <htmlpagefooter name="stmt"><div style="font-size:7px; color:#94a3b8; text-align:center;">{{ \App\Support\PdfText::dateRange($from, $to) }} — {{ $footer }}</div></htmlpagefooter>
    <sethtmlpagefooter name="stmt" value="on" />

    @include('pdf.partials.header')
    <div class="title">{{ $L('svc.statement.title') }}</div>
    <div class="sub">
        <b>{{ \App\Support\PdfText::ltrIfLatin($service->name) }}</b>
        &middot; {{ $L('svc.supplier') }}: {{ \App\Support\PdfText::ltrIfLatin($service->supplier?->name) }}
        &middot; {{ $L('svc.statement.period') }}: {{ \App\Support\PdfText::dateRange($from, $to) }}
    </div>

    <table class="t">
        <tr><td class="lbl">{{ (float) $statement['opening'] < 0 ? $L('svc.money.advance') : $L('svc.money.opening') }}</td><td class="num"><bdo dir="ltr">{{ $money(abs((float) $statement['opening'])) }}</bdo></td></tr>
    </table>

    <div class="h">{{ $L('svc.trips') }}</div>
    <table class="t">
        <thead>
            <tr>
                <th style="width:16%;">{{ $L('date') }}</th>
                <th>{{ $L('svc.statement.details') }}</th>
                <th style="width:22%;">{{ $L('svc.default_tags') }}</th>
                <th class="num" style="width:16%;">{{ $L('svc.price') }}</th>
                <th style="width:14%;">{{ $L('svc.money.paid_status') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td><bdo dir="ltr">{{ $row['date'] }}</bdo></td>
                    <td>@if ($row['label'] !== ''){{ \App\Support\PdfText::ltrIfLatin($row['label']) }}@else — @endif</td>
                    <td>@if ($row['tags'] !== ''){{ \App\Support\PdfText::ltrIfLatin($row['tags']) }}@else — @endif</td>
                    <td class="num"><bdo dir="ltr">{{ $money($row['amount']) }}</bdo></td>
                    <td>{{ $row['status'] ? $L('svc.pay_status.'.$row['status']) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">—</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($statement['payments'] !== [])
        <div class="h">{{ $L('svc.money.payments') }}</div>
        <table class="t">
            <thead>
                <tr>
                    <th style="width:16%;">{{ $L('date') }}</th>
                    <th>{{ $L('svc.money.method') }}</th>
                    <th>{{ $L('svc.money.invoice') }}</th>
                    <th class="num" style="width:16%;">{{ $L('svc.money.amount') }}</th>
                    <th style="width:18%;">{{ $L('svc.money.status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($statement['payments'] as $p)
                    <tr @if ($p['state'] === 'void') class="void" @endif>
                        <td><bdo dir="ltr">{{ $p['date'] }}</bdo></td>
                        <td>{{ $L('svc.method.'.$p['method']) }}@if ($p['reference']) · <bdo dir="ltr">{{ $p['reference'] }}</bdo>@endif</td>
                        <td>@if ($p['invoice_number'])<bdo dir="ltr">{{ $p['invoice_number'] }}</bdo>@else — @endif</td>
                        <td class="num"><bdo dir="ltr">{{ $money($p['amount']) }}</bdo></td>
                        <td>{{ $L('svc.payment_state.'.$p['state']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="h">&nbsp;</div>
    <table class="t">
        <tr><td class="lbl" style="width:60%;">{{ $L('svc.money.owed') }}</td><td class="num"><bdo dir="ltr">{{ $money($statement['totals']['owed']) }}</bdo></td></tr>
        <tr><td class="lbl">{{ $L('svc.money.paid') }}</td><td class="num"><bdo dir="ltr">{{ $money($statement['totals']['paid']) }}</bdo></td></tr>
        <tr class="closing">
            <td class="lbl">{{ $closing < 0 ? $L('svc.money.advance') : $L('svc.money.closing') }}</td>
            <td class="num"><bdo dir="ltr">{{ $money(abs($closing)) }}</bdo></td>
        </tr>
    </table>

    {{-- Treasurer and president: the name row is always printed (nbsp when empty) so the lines align. --}}
    <table style="width:100%; margin-top:36px; text-align:center; font-size:11px;">
        <tr>
            @foreach ([[$L('po.pdf.treasurer'), $signatories['treasurer'] ?? ''], [$L('po.pdf.president'), $signatories['president'] ?? '']] as [$label, $name])
                <td style="width:50%; vertical-align:top;">
                    <div style="font-weight:bold;">{{ $label }}</div>
                    <div style="margin-top:4px;">@if (trim((string) $name) !== ''){{ \App\Support\PdfText::ltrIfLatin($name) }}@else&nbsp;@endif</div>
                    @include('pdf.partials.sign-line')
                </td>
            @endforeach
        </tr>
    </table>
</body>
</html>

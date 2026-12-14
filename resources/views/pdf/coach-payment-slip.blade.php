@php
    $L = fn (string $key) => \App\Support\UiLang::get($key);
    $money = fn ($value) => number_format((float) $value, 2, ',', ' ').' '.$club['currency'];
    $after = (float) $balanceAfter;
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-size: 12px; color: #1e293b; }
        .title { font-size: 20px; font-weight: bold; text-align: center; margin: 6px 0 14px; }
        table.info { width: 100%; border-collapse: collapse; }
        table.info td { padding: 7px 6px; border: 1px solid #cbd5e1; vertical-align: top; }
        table.info td.label { background: #f8fafc; color: #475569; width: 35%; font-weight: bold; }
        .amount { font-size: 16px; font-weight: bold; }
    </style>
</head>
<body dir="{{ $rtl ? 'rtl' : 'ltr' }}">
    @include('pdf.partials.header')

    <div class="title">{{ $L('coach.slip.title') }}</div>

    <table class="info">
        <tr><td class="label">{{ $L('coach.sign.coach') }}</td><td>{{ \App\Support\PdfText::ltrIfLatin($coach->name) }}</td></tr>
        <tr><td class="label">{{ $L('po.subject') }}</td><td>{{ \App\Support\PdfText::ltrIfLatin($subject) }}</td></tr>
        @if ($payment->period_from && $payment->period_to)
            <tr><td class="label">{{ $L('coach.money.period') }}</td><td><bdo dir="ltr">{{ $payment->period_from }} – {{ $payment->period_to }}</bdo></td></tr>
        @endif
        <tr><td class="label">{{ $L('date') }}</td><td><bdo dir="ltr">{{ $row['date'] }}</bdo></td></tr>
        <tr><td class="label">{{ $L('coach.money.gross') }}</td><td><bdo dir="ltr">{{ $money($payment->gross) }}</bdo></td></tr>
        <tr><td class="label">{{ $L('coach.money.withholding_rate') }}</td><td><bdo dir="ltr">{{ number_format((float) $payment->withholding_rate, 2, ',', ' ') }} %</bdo></td></tr>
        <tr><td class="label">{{ $L('coach.money.withheld') }}</td><td><bdo dir="ltr">{{ $money($payment->withheld) }}</bdo></td></tr>
        <tr><td class="label">{{ $L('coach.money.net') }}</td><td class="amount"><bdo dir="ltr">{{ $money($payment->net) }}</bdo></td></tr>
        <tr><td class="label">{{ $L('coach.slip.net_words') }}</td><td>{{ $words }}</td></tr>
        <tr><td class="label">{{ $L('coach.money.method') }}</td><td>{{ \App\Support\PdfText::ltrIfLatin($method) }}</td></tr>
        <tr><td class="label">{{ $L('coach.money.reference') }}</td><td>@if ($row['reference'])<bdo dir="ltr">{{ $row['reference'] }}</bdo>@else — @endif</td></tr>
        <tr><td class="label">{{ $L('coach.money.status') }}</td><td>{{ $L('coach.payment_state.'.$row['state']) }}</td></tr>
        <tr>
            <td class="label">{{ $L('coach.slip.balance_after') }}</td>
            <td>@if ($after < 0){{ $L('coach.money.advance') }}: @endif<bdo dir="ltr">{{ $money(abs($after)) }}</bdo></td>
        </tr>
    </table>

    <table style="width:100%; margin-top:40px; text-align:center; font-size:12px;">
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

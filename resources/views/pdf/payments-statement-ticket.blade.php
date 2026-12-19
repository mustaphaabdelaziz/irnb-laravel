{{-- 80mm payments statement (كشف الدفعات): several subscriptions and their payments on one ticket.
     Not a receipt: no print log, no verify code, no ORIGINAL/DUPLICATA. Black only, like pdf.receipt-ticket. --}}
@php
    $money = fn ($value) => number_format((float) $value, 2).' '.$club['currency'];
    // mPDF mirrors the tables only from <body dir>; values then sit at the far end of the line.
    $end = $rtl ? 'left' : 'right';
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-size: 8.5pt; color: #000; }
        .center { text-align: center; }
        .club { font-size: 11pt; font-weight: bold; }
        .small { font-size: 7pt; }
        .branch { font-size: 8.5pt; font-weight: bold; margin-top: 1mm; }
        .title { font-size: 11pt; font-weight: bold; margin-top: 2mm; }
        .notice { border: 0.4mm solid #000; padding: 0.6mm 2mm; font-weight: bold; font-size: 8pt; }
        .rule { border-top: 0.3mm dashed #000; margin: 1.6mm 0; height: 0; }
        .rule-strong { border-top: 0.5mm solid #000; margin: 1.6mm 0; height: 0; }
        table.rows { width: 100%; border-collapse: collapse; }
        table.rows td { padding: 0.5mm 0; vertical-align: top; }
        table.rows td.value { font-weight: bold; }
        table.total td { font-size: 10pt; font-weight: bold; padding: 0.5mm 0; }
    </style>
</head>
<body dir="{{ $rtl ? 'rtl' : 'ltr' }}">
    <div class="center">
        @include('pdf.partials.ticket-club', ['club' => $club])
        @if ($branches)
            <div class="branch">{{ __('Branch') }}: {{ $branches }}</div>
        @endif

        <div class="title">{{ __('Payments statement') }}</div>
        <div style="margin-top:1mm;">
            <span class="notice">{{ __('This statement is not a receipt.') }}</span>
        </div>
    </div>

    <div class="rule-strong"></div>

    <table class="rows">
        <tr><td>{{ __('Date') }}</td><td class="value" align="{{ $end }}"><bdo dir="ltr">{{ $date }}</bdo></td></tr>
    </table>

    <div class="rule"></div>
    <table class="rows">
        <tr><td colspan="2" style="font-weight:bold; font-size:9.5pt;">{{ $player->fullname }}</td></tr>
        @if ($memberId)
            <tr><td>{{ __('Membership No.') }}</td><td class="value" align="{{ $end }}">{{ $memberId }}</td></tr>
        @endif
        @if ($memberCategory)
            <tr><td>{{ __('Category') }}</td><td class="value" align="{{ $end }}">{{ $memberCategory }}</td></tr>
        @endif
    </table>

    @foreach ($blocks as $block)
        <div class="rule"></div>
        <table class="rows">
            <tr><td colspan="2" style="font-weight:bold;">{{ $block['label'] }}</td></tr>
            @if ($block['season'])
                <tr><td>{{ __('Season') }}</td><td class="value" align="{{ $end }}">{{ $block['season'] }}</td></tr>
            @endif
            @if ($block['exempt'])
                <tr><td>{{ __('Status') }}</td><td class="value" align="{{ $end }}">{{ __('Exempt') }}</td></tr>
            @else
                <tr><td>{{ __('Amount due') }}</td><td class="value" align="{{ $end }}">{{ $money($block['owed']) }}</td></tr>
            @endif
            @forelse ($block['payments'] as $payment)
                <tr><td><bdo dir="ltr">{{ $payment['date'] }}</bdo> · {{ $payment['method'] }}</td><td align="{{ $end }}">{{ $money($payment['amount']) }}</td></tr>
            @empty
                <tr><td colspan="2" class="small">{{ __('No payments yet') }}</td></tr>
            @endforelse
            <tr><td>{{ __('Paid to date') }}</td><td class="value" align="{{ $end }}">{{ $money($block['paid']) }}</td></tr>
            @unless ($block['exempt'])
                <tr><td>{{ __('Remaining') }}</td><td class="value" align="{{ $end }}">{{ $block['remaining'] > 0 ? $money($block['remaining']) : __('Fully paid') }}</td></tr>
            @endunless
        </table>
    @endforeach

    <div class="rule-strong"></div>
    <table class="rows total">
        <tr><td>{{ __('Total paid') }}</td><td align="{{ $end }}">{{ $money($totalPaid) }}</td></tr>
        <tr><td>{{ __('Total remaining') }}</td><td align="{{ $end }}">{{ $money($totalRemaining) }}</td></tr>
    </table>
    <div class="rule-strong"></div>

    <table class="rows small">
        <tr><td>{{ __('Printed at') }}</td><td class="value" align="{{ $end }}"><bdo dir="ltr">{{ $printedAt }}</bdo></td></tr>
        <tr><td>{{ __('Printed by') }}</td><td class="value" align="{{ $end }}">{{ $printedBy ?? '—' }}</td></tr>
    </table>
</body>
</html>

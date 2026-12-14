{{-- Coach, treasurer, president. The name row is always printed (nbsp when empty) so the three lines align. --}}
@php
    $names = [
        [$L('coach.sign.coach'), $coach->name],
        [$L('po.pdf.treasurer'), $signatories['treasurer'] ?? ''],
        [$L('po.pdf.president'), $signatories['president'] ?? ''],
    ];
@endphp
<table style="width:100%; margin-top:36px; text-align:center; font-size:11px;">
    <tr>
        @foreach ($names as [$label, $name])
            <td style="width:33%; vertical-align:top;">
                <div style="font-weight:bold;">{{ $label }}</div>
                <div style="margin-top:4px;">@if (trim((string) $name) !== ''){{ \App\Support\PdfText::ltrIfLatin($name) }}@else&nbsp;@endif</div>
                @include('pdf.partials.sign-line')
            </td>
        @endforeach
    </tr>
</table>

{{-- The club block at the top of an 80 mm ticket (pdf.receipt-ticket, pdf.payments-statement-ticket).
     Uses the page's .club and .small styles. --}}
@if (!empty($club['logo']))
    <img src="{{ $club['logo'] }}" style="width:16mm; height:16mm;"><br>
@endif
<div class="club">{{ $club['name'] }}</div>
@if (!empty($club['address']))
    <div class="small">{{ $club['address'] }}</div>
@endif
@if (!empty($club['phone']))
    <div class="small">{{ $club['phone'] }}</div>
@endif

<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $orders->count() === 1 ? 'Optical Docket '.$orders->first()->order_id : 'Optical Dockets ('.$orders->count().')' }}</title>
    @include('optical.thermal.head')
</head>
<body>
<div class="no-print"><span class="small">80mm thermal</span><button type="button" onclick="window.print()">{{ $orders->count() === 1 ? 'Print docket' : 'Print '.$orders->count().' dockets' }}</button></div>
@foreach($orders as $order)
    @include('optical.partials.docket-sheet', ['order' => $order])
@endforeach
{{-- Opened with ?print=1 (the Print buttons): print straight away. --}}
@if(request()->boolean('print'))@include('clinical.thermal.auto-print')@endif
</body>
</html>

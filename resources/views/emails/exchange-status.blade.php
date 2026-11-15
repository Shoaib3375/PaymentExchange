@extends('emails.layout')
@section('content')
<h1>{{ $title }}</h1>
<p class="subtitle">Exchange order update</p>

<p>Hi <strong>{{ $name }}</strong>,</p>
<p>{{ $body }}</p>

@if($reference ?? null)
<div class="info-box">
  <p class="label">Order Reference</p>
  <p class="value">{{ $reference }}</p>
  @if($fromCurrency ?? null)
  <div class="divider" style="margin:12px 0;"></div>
  <p class="label">Exchange</p>
  <p class="value">{{ $amount }} {{ $fromCurrency }} → {{ $toCurrency }}</p>
  @endif
</div>
@endif

<div style="text-align:center;">
  <a href="{{ $ordersUrl }}" class="btn">View Order</a>
</div>
@endsection

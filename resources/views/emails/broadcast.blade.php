@extends('emails.layout')
@section('content')
<h1>{{ $title }}</h1>
<p class="subtitle">Message from PaymentExchange</p>

<p>Hi <strong>{{ $name }}</strong>,</p>

{!! nl2br(e($message)) !!}

<div style="text-align:center; margin-top:28px;">
  <a href="{{ $dashboardUrl }}" class="btn">Go to Dashboard</a>
</div>
@endsection

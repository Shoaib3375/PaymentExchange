@extends('emails.layout')
@section('content')
<h1>KYC Approved ✓</h1>
<p class="subtitle">Your identity has been verified</p>

<p>Hi <strong>{{ $name }}</strong>,</p>
<p>Your identity verification (KYC) has been reviewed and <strong>approved</strong>. You now have full access to all PaymentExchange features.</p>

<div class="info-box">
  <p class="label">Account Status</p>
  <p><span class="badge badge-green">Verified</span></p>
  <p class="label" style="margin-top:12px;">Verified On</p>
  <p class="value">{{ $approvedAt }}</p>
</div>

<div style="text-align:center;">
  <a href="{{ $dashboardUrl }}" class="btn">Start Exchanging</a>
</div>

<p style="font-size:13px; color:#5B6B70;">
  Your verified status allows higher transaction limits and access to all supported currencies and networks.
</p>
@endsection

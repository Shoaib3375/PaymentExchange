@extends('emails.layout')
@section('content')
<h1>Welcome to PaymentExchange 👋</h1>
<p class="subtitle">Your account is ready</p>

<p>Hi <strong>{{ $name }}</strong>,</p>
<p>Your account has been created successfully. Start exchanging crypto instantly with live rates and on-chain settlement.</p>

<div style="text-align:center;">
  <a href="{{ $dashboardUrl }}" class="btn">Go to Dashboard</a>
</div>

<div class="divider"></div>

<p style="font-size:13px; color:#5B6B70;">
  To keep your account secure, please verify your email address if you haven't already, and consider enabling two-factor authentication in your security settings.
</p>
@endsection

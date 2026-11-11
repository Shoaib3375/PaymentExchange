@extends('emails.layout')
@section('content')
<h1>Verify your email address</h1>
<p class="subtitle">One click to activate your account</p>

<p>Hi <strong>{{ $name }}</strong>,</p>
<p>Click the button below to verify your email address and activate your PaymentExchange account.</p>

<div style="text-align:center;">
  <a href="{{ $verificationUrl }}" class="btn">Verify Email Address</a>
</div>

<div class="alert-box">
  <p>This link expires in <strong>60 minutes</strong>. If you did not create an account, no action is required.</p>
</div>

<p style="font-size:13px; color:#5B6B70;">
  If the button doesn't work, copy and paste this URL into your browser:<br/>
  <a href="{{ $verificationUrl }}" style="color:#5B6B70; word-break:break-all;">{{ $verificationUrl }}</a>
</p>
@endsection

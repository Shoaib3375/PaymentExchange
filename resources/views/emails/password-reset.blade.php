@extends('emails.layout')
@section('content')
<h1>Reset your password</h1>
<p class="subtitle">Password reset request</p>

<p>Hi <strong>{{ $name }}</strong>,</p>
<p>We received a request to reset the password for your account. Click the button below to choose a new password.</p>

<div style="text-align:center;">
  <a href="{{ $resetUrl }}" class="btn">Reset Password</a>
</div>

<div class="alert-box">
  <p>This link expires in <strong>60 minutes</strong>. If you didn't request a password reset, you can safely ignore this email — your password won't change.</p>
</div>

<p style="font-size:13px; color:#5B6B70;">
  If the button doesn't work, copy and paste this URL:<br/>
  <a href="{{ $resetUrl }}" style="color:#5B6B70; word-break:break-all;">{{ $resetUrl }}</a>
</p>
@endsection

@extends('emails.layout')
@section('content')
<h1>Security Alert</h1>
<p class="subtitle">{{ $eventLabel }}</p>

<p>Hi <strong>{{ $name }}</strong>,</p>
<p>A security-related event occurred on your account.</p>

<div class="security-box">
  <p><strong>{{ $eventLabel }}</strong><br/>
  {{ $description }}</p>
</div>

<div class="info-box">
  <p class="label">Time</p>
  <p class="value">{{ $occurredAt }}</p>
  @if($ipAddress ?? null)
  <p class="label" style="margin-top:8px;">IP Address</p>
  <p class="value">{{ $ipAddress }}</p>
  @endif
</div>

<p>If this was you, no action is needed. If you did not perform this action, secure your account immediately:</p>

<div style="text-align:center;">
  <a href="{{ $securityUrl }}" class="btn">Review Security Settings</a>
</div>
@endsection

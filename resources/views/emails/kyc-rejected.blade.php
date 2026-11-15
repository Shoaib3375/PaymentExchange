@extends('emails.layout')
@section('content')
<h1>KYC Review Update</h1>
<p class="subtitle">Action required on your verification</p>

<p>Hi <strong>{{ $name }}</strong>,</p>
<p>Your identity verification submission has been reviewed. Unfortunately, we were unable to approve it at this time.</p>

<div class="info-box">
  <p class="label">Status</p>
  <p><span class="badge badge-red">Not Approved</span></p>
  <p class="label" style="margin-top:12px;">Reason</p>
  <p>{{ $reason }}</p>
</div>

<p>You can re-submit your documents with the requested corrections:</p>

<div style="text-align:center;">
  <a href="{{ $kycUrl }}" class="btn">Re-submit Documents</a>
</div>

<p style="font-size:13px; color:#5B6B70;">
  If you have questions about this decision, please <a href="{{ $supportUrl }}">contact our support team</a>.
</p>
@endsection

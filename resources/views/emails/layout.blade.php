<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title>{{ $subject ?? config('app.name') }}</title>
<style>
  body { margin:0; padding:0; background:#F4F5F0; font-family: 'Helvetica Neue', Arial, sans-serif; color:#1B2B30; }
  .wrapper { max-width:600px; margin:32px auto; background:#ffffff; border-radius:8px; overflow:hidden; border:1px solid #E4E8DF; }
  .header { background:#12222C; padding:28px 40px; text-align:center; }
  .header .logo { display:inline-flex; align-items:center; gap:10px; text-decoration:none; }
  .header .logo-icon { width:36px; height:36px; background:#C9A227; border-radius:6px; display:inline-flex; align-items:center; justify-content:center; }
  .header .logo-text { color:#F4F5F0; font-size:20px; font-weight:700; letter-spacing:-0.5px; }
  .header .logo-text span { color:#C9A227; }
  .body { padding:40px 40px 32px; }
  .body h1 { font-size:22px; font-weight:700; margin:0 0 8px; color:#12222C; }
  .body .subtitle { font-size:14px; color:#5B6B70; margin:0 0 28px; }
  .body p { font-size:15px; line-height:1.65; margin:0 0 16px; color:#1B2B30; }
  .btn { display:inline-block; background:#C9A227; color:#12222C !important; font-weight:700; font-size:14px; text-decoration:none; padding:14px 32px; border-radius:6px; margin:20px 0; }
  .info-box { background:#F4F5F0; border-radius:6px; padding:16px 20px; margin:20px 0; }
  .info-box p { margin:4px 0; font-size:14px; }
  .info-box .label { color:#5B6B70; font-size:12px; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:2px; }
  .info-box .value { font-weight:600; font-family:monospace; }
  .divider { height:1px; background:#E4E8DF; margin:24px 0; }
  .footer { background:#F4F5F0; padding:24px 40px; text-align:center; border-top:1px solid #E4E8DF; }
  .footer p { font-size:12px; color:#8FA3AD; margin:4px 0; }
  .footer a { color:#8FA3AD; }
  .badge { display:inline-block; padding:3px 10px; border-radius:99px; font-size:12px; font-weight:600; }
  .badge-green { background:#D1FAE5; color:#065F46; }
  .badge-red   { background:#FEE2E2; color:#991B1B; }
  .badge-gold  { background:#FEF3C7; color:#92400E; }
  .badge-blue  { background:#DBEAFE; color:#1E40AF; }
  .alert-box { border-left:4px solid #C9A227; background:#FFFBEB; padding:12px 16px; border-radius:0 6px 6px 0; margin:20px 0; }
  .alert-box p { margin:0; font-size:14px; color:#92400E; }
  .security-box { border-left:4px solid #DC2626; background:#FEF2F2; padding:12px 16px; border-radius:0 6px 6px 0; margin:20px 0; }
  .security-box p { margin:0; font-size:14px; color:#991B1B; }
</style>
</head>
<body>
<div class="wrapper">
  {{-- Header --}}
  <div class="header">
    <div class="logo">
      <div class="logo-icon">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#12222C" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
          <path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/>
        </svg>
      </div>
      <span class="logo-text">Payment<span>Exchange</span></span>
    </div>
  </div>

  {{-- Body --}}
  <div class="body">
    @yield('content')
  </div>

  {{-- Footer --}}
  <div class="footer">
    <p>© {{ date('Y') }} PaymentExchange. All rights reserved.</p>
    <p>
      <a href="{{ config('app.frontend_url', config('app.url')) }}">paymentexchange.io</a>
      &nbsp;·&nbsp;
      <a href="{{ config('app.frontend_url', config('app.url')) }}/support">Support</a>
      &nbsp;·&nbsp;
      <a href="{{ config('app.frontend_url', config('app.url')) }}/privacy">Privacy Policy</a>
    </p>
    <p style="margin-top:12px; color:#C5CEC5; font-size:11px;">
      This email was sent to {{ $recipientEmail ?? '' }}.
      If you did not request this, you can safely ignore it.
    </p>
  </div>
</div>
</body>
</html>

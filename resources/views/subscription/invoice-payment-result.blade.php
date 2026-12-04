@php
  [$title, $message] = match ($state) {
      'paid' => ['Payment received', 'Thank you. This invoice is paid.'],
      'processing' => ['Payment processing', 'Your payment is being processed. The invoice status will update shortly.'],
      'cancelled' => ['Payment cancelled', 'You have not been charged. You can pay this invoice whenever you are ready.'],
      default => ['Payment unavailable', 'Online payment is not available right now. Please try again later.'],
  };
@endphp
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>{{ $title }}</title>
  <style>
    body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; box-sizing: border-box; background: #f4f5f7; color: #1d2327; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
    main { width: 100%; max-width: 420px; padding: 28px; box-sizing: border-box; border-radius: 10px; background: #fff; box-shadow: 0 2px 12px rgba(0, 0, 0, .08); text-align: center; }
    h1 { margin: 0 0 8px; font-size: 22px; }
    p { margin: 0 0 12px; color: #50575e; line-height: 1.5; }
    .summary { color: #1d2327; font-weight: 600; }
    a { display: inline-block; margin-top: 6px; padding: 11px 22px; border-radius: 6px; background: #2271b1; color: #fff; font-weight: 600; text-decoration: none; }
  </style>
</head>
<body>
  <main>
    <h1>{{ $title }}</h1>
    <p>{{ $message }}</p>
    <p class="summary">{{ $invoice->invoice_number }} &middot; {{ $invoice->formattedAmount() }}</p>
    @if ($state === 'cancelled')
      <a href="{{ $payUrl }}">Pay Now</a>
    @endif
  </main>
</body>
</html>

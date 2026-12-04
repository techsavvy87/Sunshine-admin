@extends('layouts.main')
@section('title', 'Pay Invoice')

@section('content')
@php
  $badgeClass = match ($invoice->status) {
      'paid' => 'badge-soft badge-success',
      'overdue' => 'badge-soft badge-error',
      default => 'badge-soft badge-warning',
  };
@endphp
<div class="flex items-center justify-between">
  <h3 class="text-lg font-medium">Pay Invoice</h3>
  <div class="breadcrumbs hidden p-0 text-sm sm:inline">
    <ul>
      <li><a href="{{ route('dashboard') }}">Sunshine</a></li>
      <li><a href="{{ route('subscription.invoices.index') }}">Invoices</a></li>
      <li class="opacity-80">{{ $invoice->invoice_number }}</li>
    </ul>
  </div>
</div>

<div class="mt-3 max-w-xl">
  @include('layouts.alerts')

  <div class="card bg-base-100 shadow">
    <div class="card-body p-5">
      <div class="flex items-start justify-between gap-3">
        <div>
          <p class="text-sm text-base-content/60">Invoice</p>
          <p class="font-mono text-sm">{{ $invoice->invoice_number }}</p>
        </div>
        <span class="badge badge-sm {{ $badgeClass }}">{{ $invoice->statusLabel() }}</span>
      </div>

      <p class="mt-3 text-3xl font-semibold">{{ $invoice->formattedAmount() }}</p>

      <dl class="mt-3 divide-y divide-base-200 text-sm">
        <div class="flex justify-between gap-4 py-2">
          <dt class="text-base-content/60">Billing period</dt>
          <dd class="text-end font-medium">{{ $invoice->billingPeriodLabel() }}</dd>
        </div>
        <div class="flex justify-between gap-4 py-2">
          <dt class="text-base-content/60">Due date</dt>
          <dd class="text-end font-medium">{{ $invoice->due_date->format('M j, Y') }}</dd>
        </div>
        <div class="flex justify-between gap-4 py-2">
          <dt class="text-base-content/60">Grace period expires</dt>
          <dd class="text-end font-medium">{{ $invoice->graceEndsOn()->format('M j, Y') }}</dd>
        </div>
      </dl>

      @if ($invoice->notes)
        <p class="mt-2 whitespace-pre-line text-sm text-base-content/70">{{ $invoice->notes }}</p>
      @endif

      <div class="mt-4">
        @if ($invoice->isPaid())
          <p class="text-sm font-medium text-success">This invoice is paid{{ $invoice->paid_at ? ' (' . $invoice->paid_at->format('M j, Y') . ')' : '' }}.</p>
        @elseif ($paymentsEnabled && $invoice->canPayOnline())
          <form action="{{ route('subscription.invoices.pay', $invoice) }}" method="POST">
            @csrf
            <button type="submit" class="btn btn-primary w-full">
              <span class="iconify lucide--credit-card size-4"></span>
              Pay Now
            </button>
          </form>
          <p class="mt-2 text-center text-xs text-base-content/60">You'll complete payment securely on Stripe.</p>
        @else
          <button type="button" class="btn btn-primary w-full" disabled>Pay Now</button>
          <p class="mt-2 text-center text-xs text-base-content/60">{{ $paymentsEnabled ? 'Payment is being set up' : 'Online payment unavailable' }}</p>
        @endif
      </div>

      <a href="{{ route('subscription.invoices.index') }}" class="link mt-2 text-center text-sm">View all invoices</a>
    </div>
  </div>
</div>
@endsection

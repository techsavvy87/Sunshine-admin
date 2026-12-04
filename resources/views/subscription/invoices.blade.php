@extends('layouts.main')
@section('title', 'Invoices')

@section('content')
<div class="flex items-center justify-between">
  <h3 class="text-lg font-medium">Invoices</h3>
  <div class="breadcrumbs hidden p-0 text-sm sm:inline">
    <ul>
      <li><a href="{{ route('dashboard') }}">Sunshine</a></li>
      <li class="opacity-80">Invoices</li>
    </ul>
  </div>
</div>

<div class="mt-3">
  @include('layouts.alerts')

  <div class="card bg-base-100 shadow">
    <div class="card-body p-4">
      <h4 class="font-medium">Platform Subscription Invoices</h4>
      <p class="text-sm text-base-content/60">Monthly invoices from PawPrint for your platform subscription.</p>

      <div class="mt-4 overflow-x-auto">
        <table class="table table-sm">
          <thead>
            <tr>
              <th>Invoice Number</th>
              <th>Billing Period</th>
              <th>Amount</th>
              <th>Due Date</th>
              <th>Grace Period Expires</th>
              <th>Status</th>
              <th class="text-end">Payment</th>
            </tr>
          </thead>
          <tbody>
            @forelse ($invoices as $invoice)
              @php
                $badgeClass = match ($invoice->status) {
                    'paid' => 'badge-soft badge-success',
                    'overdue' => 'badge-soft badge-error',
                    default => 'badge-soft badge-warning',
                };
              @endphp
              <tr>
                <td class="text-sm align-top">
                  <span class="font-mono text-xs">{{ $invoice->invoice_number }}</span>
                  @if ($invoice->notes)
                    <p class="mt-1 max-w-md whitespace-pre-line text-xs text-base-content/70">{{ $invoice->notes }}</p>
                  @endif
                </td>
                <td class="text-sm whitespace-nowrap align-top">{{ $invoice->billingPeriodLabel() }}</td>
                <td class="text-sm font-medium align-top">{{ $invoice->formattedAmount() }}</td>
                <td class="text-sm whitespace-nowrap align-top">{{ $invoice->due_date->format('M j, Y') }}</td>
                <td class="text-sm whitespace-nowrap align-top">
                  {{ $invoice->graceEndsOn()->format('M j, Y') }}
                  <span class="block text-xs text-base-content/60">{{ $invoice->grace_period_days }} {{ \Illuminate\Support\Str::plural('day', $invoice->grace_period_days) }} after due date</span>
                </td>
                <td class="text-sm align-top">
                  <span class="badge badge-sm {{ $badgeClass }}">
                    @if ($invoice->isPaid())
                      <span class="iconify lucide--check size-3"></span>
                    @endif
                    {{ $invoice->statusLabel() }}
                  </span>
                </td>
                <td class="text-sm text-end align-top whitespace-nowrap">
                  @if ($invoice->isPaid())
                    <span class="text-xs text-base-content/60">Paid{{ $invoice->paid_at ? ' on ' . $invoice->paid_at->format('M j, Y') : '' }}</span>
                  @elseif ($paymentsEnabled && $invoice->canPayOnline())
                    <form action="{{ route('subscription.invoices.pay', $invoice) }}" method="POST" class="inline">
                      @csrf
                      <button type="submit" class="btn btn-primary btn-sm">
                        <span class="iconify lucide--credit-card size-4"></span>
                        Pay Now
                      </button>
                    </form>
                  @else
                    <button type="button" class="btn btn-primary btn-sm" disabled>
                      <span class="iconify lucide--credit-card size-4"></span>
                      Pay Now
                    </button>
                    <span class="mt-1 block text-xs text-base-content/60">{{ $paymentsEnabled ? 'Payment is being set up' : 'Online payment unavailable' }}</span>
                  @endif
                </td>
              </tr>
            @empty
              <tr>
                <td colspan="7" class="py-8 text-center text-base-content/60">No invoices yet.</td>
              </tr>
            @endforelse
          </tbody>
        </table>
      </div>

      @if ($invoices->hasPages())
        <div class="mt-4">
          {{ $invoices->links('layouts.pagination', ['items' => $invoices]) }}
        </div>
      @endif
    </div>
  </div>
</div>
@endsection

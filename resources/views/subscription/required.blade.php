@extends('layouts.main')
@section('title', 'Payment Required')

@section('content')
<div class="flex items-center justify-between">
  <h3 class="text-lg font-medium">Payment Required</h3>
</div>

<div class="mt-3">
  <div class="card bg-base-100 shadow">
    <div class="card-body items-center text-center">
      <span class="iconify lucide--key-round size-8 text-base-content/50"></span>
      <p class="text-base-content/70">Portal features are unavailable until the outstanding invoice is paid.</p>
    </div>
  </div>
</div>

<dialog id="subscription_required_modal" class="modal">
  <div class="modal-box">
    <div class="flex items-center justify-center">
      <span class="iconify lucide--credit-card size-10 text-error"></span>
    </div>
    <h3 class="mt-3 text-center text-lg font-semibold">Payment Required</h3>
    @if ($isOwner)
      <p class="pt-4 text-center text-base-content/80">
        The grace period for this invoice ended on {{ $invoice->graceEndsOn()->format('M j, Y') }}.
        Pay it to restore access to your dashboard and all management features.
      </p>
      <div class="my-4 rounded-box bg-base-200 p-3 text-center">
        <div class="font-medium">{{ $invoice->invoice_number }}</div>
        <div class="text-xl font-semibold">{{ $invoice->formattedAmount() }}</div>
        <div class="text-sm text-base-content/70">Due {{ $invoice->due_date->format('M j, Y') }}</div>
      </div>
      @if ($invoiceCount > 1)
        <p class="pb-3 text-center text-sm text-base-content/70">
          {{ $invoiceCount }} invoices are past their grace period. All of them must be paid to restore access.
        </p>
      @endif
      @unless ($canPay)
        <p class="pb-3 text-center text-sm text-error">Online payment is not available right now. Please try again later.</p>
      @endunless
      <div class="flex flex-wrap items-center justify-center gap-2 mt-2">
        <a href="{{ route('logout') }}" class="btn btn-ghost">Log out</a>
        <a href="{{ route('subscription.invoices.index') }}" class="btn btn-outline">View Invoices</a>
        @if ($canPay)
          <form method="POST" action="{{ route('subscription.invoices.pay', $invoice) }}">
            @csrf
            <button type="submit" class="btn btn-primary">Pay Now</button>
          </form>
        @endif
      </div>
    @else
      <p class="py-4 text-center text-base-content/80">
        This facility has an unpaid invoice, so portal features are unavailable.
        Please contact the facility owner.
      </p>
      <div class="flex items-center justify-center mt-2">
        <a href="{{ route('logout') }}" class="btn btn-primary">Log out</a>
      </div>
    @endif
  </div>
</dialog>
@endsection

@section('page-js')
<script>
  (function () {
    var modal = document.getElementById('subscription_required_modal');
    // Keep the modal open: access stays restricted until the invoice is paid.
    modal.addEventListener('cancel', function (e) { e.preventDefault(); });
    modal.showModal();
  })();
</script>
@endsection

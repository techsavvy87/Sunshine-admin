<?php

namespace App\Http\Controllers\web;

use App\Http\Controllers\Controller;
use App\Models\PlatformInvoice;
use App\Services\PlatformInvoice\PlatformInvoiceService;
use App\Services\Subscription\SubscriptionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Owner portal → Invoices: monthly platform invoices from PawPrint.
 * Route names live under subscription.* so the owner can still pay while
 * portal access is restricted by an invoice past its grace period.
 */
class PlatformInvoiceController extends Controller
{
    public function __construct(private PlatformInvoiceService $invoices)
    {
    }

    /**
     * Shown while an invoice is unpaid past its grace period.
     */
    public function required()
    {
        $restricting = $this->invoices->restrictingInvoices();

        if ($restricting->isEmpty()) {
            return redirect()->route('dashboard');
        }

        $isOwner = isFacilityOwner();
        $invoice = $restricting->first();
        $invoiceCount = $restricting->count();
        $canPay = $this->invoices->paymentsAvailable() && $invoice->canPayOnline();

        return view('subscription.required', compact('isOwner', 'invoice', 'invoiceCount', 'canPay'));
    }

    public function index()
    {
        if (!isFacilityOwner()) {
            return redirect()->route('dashboard');
        }

        $this->invoices->markOverdue();

        $invoices = PlatformInvoice::orderByDesc('due_date')->orderByDesc('id')->paginate(15);
        $paymentsEnabled = $this->invoices->paymentsAvailable();

        return view('subscription.invoices', compact('invoices', 'paymentsEnabled'));
    }

    /**
     * Landing page for the email payment link. Opening it never starts a
     * payment, so email link scanners cannot create Stripe sessions.
     */
    public function show(PlatformInvoice $invoice)
    {
        if (!isFacilityOwner()) {
            return redirect()->route('dashboard');
        }

        $this->invoices->markOverdue();
        $invoice->refresh();
        $paymentsEnabled = $this->invoices->paymentsAvailable();

        return view('subscription.invoice-pay', compact('invoice', 'paymentsEnabled'));
    }

    public function pay(Request $request, PlatformInvoice $invoice)
    {
        if (!isFacilityOwner()) {
            return redirect()->route('dashboard');
        }

        if (!$this->invoices->paymentsAvailable()) {
            return redirect()->route('subscription.invoices.index')->with([
                'status' => 'fail',
                'message' => 'Online payment is not available right now. Please try again later.',
            ]);
        }

        try {
            return redirect()->away($this->invoices->createCheckoutUrl($invoice, $request->user()));
        } catch (SubscriptionException $e) {
            $message = $e->getMessage();
        } catch (\Throwable $e) {
            Log::error('Unable to start platform invoice payment', ['invoice' => $invoice->uuid, 'error' => $e->getMessage()]);
            $message = 'We could not reach the payment provider. Please try again.';
        }

        return redirect()->route('subscription.invoices.index')->with(['status' => 'fail', 'message' => $message]);
    }

    public function success(Request $request)
    {
        if (!isFacilityOwner()) {
            return redirect()->route('dashboard');
        }

        $sessionId = (string) $request->query('session_id');
        $invoice = null;

        if ($sessionId !== '' && $this->invoices->paymentsAvailable()) {
            try {
                // Verified directly with Stripe; the webhook does the same idempotently.
                $invoice = $this->invoices->completeCheckout($sessionId);
            } catch (\Throwable $e) {
                Log::warning('Unable to confirm platform invoice payment after checkout', ['session_id' => $sessionId, 'error' => $e->getMessage()]);
            }
        }

        return redirect()->route('subscription.invoices.index')->with($invoice?->isPaid()
            ? ['status' => 'success', 'message' => 'Payment received. Invoice ' . $invoice->invoice_number . ' is paid.']
            : ['status' => 'success', 'message' => 'Your payment is being processed. The invoice status will update shortly.']);
    }
}

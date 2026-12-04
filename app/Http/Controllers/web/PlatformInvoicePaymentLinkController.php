<?php

namespace App\Http\Controllers\web;

use App\Http\Controllers\Controller;
use App\Models\PlatformInvoice;
use App\Services\PlatformInvoice\PlatformInvoiceService;
use App\Services\Subscription\SubscriptionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Email "Pay Now" link: goes straight to Stripe Checkout without a login.
 * Each link only works for its own invoice and exposes nothing in the portal.
 */
class PlatformInvoicePaymentLinkController extends Controller
{
    public function __construct(private PlatformInvoiceService $invoices)
    {
    }

    public function start(Request $request, PlatformInvoice $invoice)
    {
        $this->authorizeLink($request, $invoice);

        if ($invoice->isPaid()) {
            return $this->result($invoice, 'paid');
        }

        if (!$this->invoices->paymentsAvailable() || !$invoice->canPayOnline()) {
            return $this->result($invoice, 'unavailable');
        }

        try {
            return redirect()->away($this->invoices->createCheckoutUrl($invoice));
        } catch (SubscriptionException $e) {
            return $this->result($invoice, $invoice->fresh()->isPaid() ? 'paid' : 'unavailable');
        } catch (\Throwable $e) {
            Log::error('Unable to start platform invoice payment from email link', ['invoice' => $invoice->uuid, 'error' => $e->getMessage()]);

            return $this->result($invoice, 'unavailable');
        }
    }

    public function complete(Request $request, PlatformInvoice $invoice)
    {
        $this->authorizeLink($request, $invoice);

        $sessionId = (string) $request->query('session_id');

        if ($sessionId !== '' && $this->invoices->paymentsAvailable()) {
            try {
                $this->invoices->completeInvoiceCheckout($invoice, $sessionId);
            } catch (\Throwable $e) {
                Log::warning('Unable to confirm platform invoice payment after checkout', ['invoice' => $invoice->uuid, 'error' => $e->getMessage()]);
            }
        }

        $invoice->refresh();
        $state = $invoice->isPaid() ? 'paid' : 'processing';

        if (auth()->check() && isFacilityOwner()) {
            return redirect()->route('subscription.invoices.index')->with([
                'status' => 'success',
                'message' => $invoice->isPaid()
                    ? 'Payment received. Invoice ' . $invoice->invoice_number . ' is paid.'
                    : 'Your payment is being processed. The invoice status will update shortly.',
            ]);
        }

        return $this->result($invoice, $state);
    }

    public function cancelled(Request $request, PlatformInvoice $invoice)
    {
        $this->authorizeLink($request, $invoice);

        if (auth()->check() && isFacilityOwner()) {
            return redirect()->route('subscription.invoices.index');
        }

        return $this->result($invoice, $invoice->isPaid() ? 'paid' : 'cancelled');
    }

    private function authorizeLink(Request $request, PlatformInvoice $invoice): void
    {
        $expected = $invoice->paymentToken();

        // 404 so an invalid link reveals nothing about the invoice.
        abort_unless($expected && hash_equals($expected, (string) $request->query('token')), 404);
    }

    private function result(PlatformInvoice $invoice, string $state)
    {
        return response()->view('subscription.invoice-payment-result', [
            'invoice' => $invoice,
            'state' => $state,
            'payUrl' => route('platform-invoice.pay', ['invoice' => $invoice, 'token' => $invoice->paymentToken()]),
        ])->header('X-Robots-Tag', 'noindex')->header('Referrer-Policy', 'no-referrer');
    }
}

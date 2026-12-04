<?php

namespace App\Http\Controllers\web;

use App\Http\Controllers\Controller;
use App\Models\StripeSubscriptionWebhookEvent;
use App\Services\PlatformInvoice\PlatformInvoiceService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

/**
 * Receives Stripe events for platform invoice payments.
 * The pet owner -> facility payments use StripeWebhookController instead.
 */
class SubscriptionWebhookController extends Controller
{
    public function __construct(private PlatformInvoiceService $platformInvoices)
    {
    }

    public function handle(Request $request)
    {
        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('stripe-signature'),
                (string) config('subscription.webhook_secret')
            );
        } catch (\UnexpectedValueException $e) {
            Log::error('Invalid subscription webhook payload', ['error' => $e->getMessage()]);
            return response('Invalid payload', 400);
        } catch (SignatureVerificationException $e) {
            Log::error('Invalid subscription webhook signature', ['error' => $e->getMessage()]);
            return response('Invalid signature', 400);
        }

        try {
            // Recording the event id in the same transaction makes redelivered
            // events a no-op, while a failed attempt rolls back and is retried.
            DB::transaction(function () use ($event) {
                StripeSubscriptionWebhookEvent::create([
                    'stripe_event_id' => $event->id,
                    'type' => $event->type,
                ]);

                $this->dispatch($event);
            });
        } catch (UniqueConstraintViolationException $e) {
            Log::info('Duplicate subscription webhook skipped', ['event_id' => $event->id]);
        } catch (\Throwable $e) {
            report($e);
            return response('Webhook processing failed', 500);
        }

        return response('OK', 200);
    }

    private function dispatch(Event $event): void
    {
        $object = $event->data->object;

        if (config('pawprint.payments_enabled')
            && in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)
            && $this->platformInvoices->isPlatformInvoiceSession($object)) {
            $this->platformInvoices->markPaidFromCheckoutSession($object);
            return;
        }

        Log::info('Unhandled subscription webhook event', ['type' => $event->type]);
    }
}

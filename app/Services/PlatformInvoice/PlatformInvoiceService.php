<?php

namespace App\Services\PlatformInvoice;

use App\Mail\PlatformInvoiceReminderMail;
use App\Models\Notification;
use App\Models\PlatformInvoice;
use App\Models\PlatformInvoiceReminder;
use App\Models\User;
use App\Services\Subscription\StripeSubscriptionGateway;
use App\Services\Subscription\SubscriptionException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Stripe\StripeObject;

/**
 * Manual monthly platform invoices: received from PawPrint (WordPress), paid
 * through the platform Stripe account, and synced back to WordPress.
 */
class PlatformInvoiceService
{
    public const CHECKOUT_TYPE = 'platform_invoice';

    private const REMINDER_MAX_EMAIL_ATTEMPTS = 5;

    public function __construct(private StripeSubscriptionGateway $gateway)
    {
    }

    /* ---------------------------------------------------------------------
     * Receiving invoices from WordPress
     * ------------------------------------------------------------------ */

    /**
     * Store an invoice sent by WordPress. Re-deliveries of the same UUID are
     * a no-op, so retries never create duplicates or duplicate notifications.
     *
     * @return array{0: PlatformInvoice, 1: bool} [invoice, created]
     */
    public function receive(array $data): array
    {
        if ($existing = PlatformInvoice::where('uuid', $data['uuid'])->first()) {
            $this->refreshCallback($existing, $data);

            return [$existing, false];
        }

        try {
            $invoice = DB::transaction(function () use ($data) {
                $owners = $this->facilityOwners();

                $invoice = PlatformInvoice::create([
                    'uuid' => $data['uuid'],
                    'invoice_number' => $data['invoice_number'],
                    'wordpress_facility_owner_id' => (int) $data['facility_owner_id'],
                    'user_id' => $owners->first()?->id,
                    'amount' => $data['amount'],
                    'currency' => strtoupper($data['currency']),
                    'due_date' => $data['due_date'],
                    'period_start' => $data['period_start'],
                    'period_end' => $data['period_end'],
                    'grace_period_days' => (int) $data['grace_period_days'],
                    'notes' => $data['notes'] ?? null,
                    'status' => PlatformInvoice::STATUS_SENT,
                    // WordPress sends UTC; store it in the app's timezone like every other date.
                    'issued_at' => isset($data['issued_at']) ? Carbon::parse($data['issued_at'])->setTimezone(config('app.timezone')) : now(),
                    'wordpress_callback_url' => $data['callback_url'],
                    'wordpress_callback_secret' => $data['callback_secret'],
                ]);

                // An invoice that arrives after its grace period is already overdue.
                if ($invoice->shouldBeOverdue()) {
                    $invoice->update(['status' => PlatformInvoice::STATUS_OVERDUE]);
                }

                $this->notifyOwners($invoice, $owners);

                return $invoice;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Concurrent delivery of the same invoice.
            return [PlatformInvoice::where('uuid', $data['uuid'])->firstOrFail(), false];
        }

        return [$invoice, true];
    }

    /**
     * A signed re-delivery may supply the WordPress callback for an invoice
     * received before callbacks existed. No notification is created.
     */
    private function refreshCallback(PlatformInvoice $invoice, array $data): void
    {
        $invoice->update([
            'wordpress_callback_url' => $data['callback_url'],
            'wordpress_callback_secret' => $data['callback_secret'],
        ]);

        if ($invoice->isPaid()) {
            $this->syncToWordPress($invoice);
        }
    }

    /**
     * Users holding the facility Owner/Admin role (same rule as isFacilityOwner()).
     */
    public function facilityOwners(): Collection
    {
        return User::whereHas('roles', fn ($q) => $q->whereRaw('LOWER(title) in (?, ?)', ['owner', 'admin']))
            ->orderBy('id')
            ->get();
    }

    private function notifyOwners(PlatformInvoice $invoice, Collection $owners): void
    {
        $message = sprintf(
            'Invoice %s for %s is due %s.',
            $invoice->invoice_number,
            $invoice->formattedAmount(),
            $invoice->due_date->format('M j, Y')
        );

        foreach ($owners as $owner) {
            $this->createNotification($owner, $invoice, 'New subscription invoice', $message);
        }
    }

    private function createNotification(User $owner, PlatformInvoice $invoice, string $title, string $message): void
    {
        $notification = new Notification;
        $notification->user_id = $owner->id;
        $notification->sender_id = null;
        $notification->title = $title;
        $notification->message = $message;
        $notification->type = 'platform_invoice';
        $notification->metadata = ['platform_invoice_id' => $invoice->id];
        $notification->is_read = false;
        $notification->save();
    }

    /* ---------------------------------------------------------------------
     * Grace period reminders (email + in-app)
     * ------------------------------------------------------------------ */

    /**
     * Send the reminder due today for each unpaid invoice in its grace period.
     * Runs once a day. Each owner gets each reminder once, and a day missed
     * by the scheduler is caught up on the next run.
     *
     * @return int Reminders delivered (bell or email) to an owner in this run.
     */
    public function sendGraceReminders(): int
    {
        if (!config('subscription.enabled')) {
            return 0;
        }

        $invoices = $this->outstanding()->filter(
            // The invoice email itself is the notice on the day it is issued.
            fn (PlatformInvoice $invoice) => $invoice->graceReminderStage() && !$invoice->issued_at?->isSameDay(today())
        );

        if ($invoices->isEmpty()) {
            return 0;
        }

        $owners = $this->facilityOwners();
        $sent = 0;

        foreach ($invoices as $invoice) {
            $stage = $invoice->graceReminderStage();
            $content = $this->reminderContent($invoice, $stage);

            foreach ($owners as $owner) {
                $sent += $this->deliverReminder($invoice, $owner, $stage, $content) ? 1 : 0;
            }
        }

        return $sent;
    }

    private function deliverReminder(PlatformInvoice $invoice, User $owner, string $stage, array $content): bool
    {
        $reminder = PlatformInvoiceReminder::firstOrCreate([
            'platform_invoice_id' => $invoice->id,
            'user_id' => $owner->id,
            'stage' => $stage,
        ]);
        $delivered = false;

        if (!$reminder->notified_at) {
            $this->createNotification($owner, $invoice, $content['title'], $content['message']);
            $reminder->update(['notified_at' => now()]);
            $delivered = true;
        }

        // Grace reminder email is turned off for now. Uncomment to enable it
        // (email once per stage; a failed email is retried on the next run).
        // if ($reminder->emailed_at || !$owner->email || $reminder->email_attempts >= self::REMINDER_MAX_EMAIL_ATTEMPTS) {
        //     return $delivered;
        // }
        //
        // try {
        //     Mail::to($owner->email)->send(new PlatformInvoiceReminderMail([
        //         ...$content,
        //         'recipient_name' => $owner->name,
        //     ]));
        //     $reminder->update(['emailed_at' => now()]);
        //
        //     return true;
        // } catch (\Throwable $e) {
        //     $reminder->increment('email_attempts');
        //     Log::warning('Unable to email platform invoice reminder', [
        //         'invoice' => $invoice->invoice_number,
        //         'stage' => $stage,
        //         'user_id' => $owner->id,
        //         'error' => $e->getMessage(),
        //     ]);
        //
        //     return $delivered;
        // }

        return $delivered;
    }

    private function reminderContent(PlatformInvoice $invoice, string $stage): array
    {
        $isFinal = $stage === PlatformInvoice::REMINDER_FINAL;
        $graceEnds = $invoice->graceEndsOn()->format('M j, Y');
        $dueDate = $invoice->due_date->format('M j, Y');
        $canPay = $this->paymentsAvailable() && $invoice->canPayOnline();

        $message = $isFinal
            ? sprintf('Invoice %s for %s must be paid by %s to avoid losing portal access.', $invoice->invoice_number, $invoice->formattedAmount(), $graceEnds)
            : sprintf('Invoice %s for %s was due %s. Pay by %s to keep portal access.', $invoice->invoice_number, $invoice->formattedAmount(), $dueDate, $graceEnds);

        return [
            'title' => $isFinal ? 'Final payment reminder' : 'Invoice payment reminder',
            'subject' => $isFinal
                ? sprintf('Final reminder: pay invoice %s by %s', $invoice->invoice_number, $graceEnds)
                : sprintf('Payment reminder: invoice %s', $invoice->invoice_number),
            'message' => $message,
            'is_final' => $isFinal,
            'invoice_number' => $invoice->invoice_number,
            'billing_period' => $invoice->billingPeriodLabel(),
            'amount' => $invoice->formattedAmount(),
            'due_date' => $dueDate,
            'grace_ends' => $graceEnds,
            'action_label' => $canPay ? 'Pay Now' : 'View Invoice',
            'action_url' => $canPay
                ? route('platform-invoice.pay', ['invoice' => $invoice, 'token' => $invoice->paymentToken()])
                : route('subscription.invoices.index'),
        ];
    }

    /* ---------------------------------------------------------------------
     * Listing / status
     * ------------------------------------------------------------------ */

    /**
     * Unpaid invoices, oldest due date first.
     */
    public function outstanding(): Collection
    {
        return PlatformInvoice::where('status', '!=', PlatformInvoice::STATUS_PAID)
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Unpaid invoices whose grace period has ended, oldest first.
     */
    public function restrictingInvoices(): Collection
    {
        if (!config('subscription.enabled')) {
            return new Collection();
        }

        return $this->outstanding()
            ->filter(fn (PlatformInvoice $invoice) => $invoice->isPastGrace())
            ->values();
    }

    /**
     * The portal is open unless an invoice is unpaid past its grace period.
     */
    public function hasPortalAccess(): bool
    {
        return $this->restrictingInvoices()->isEmpty();
    }

    /**
     * The invoice to remind the owner about: the oldest unpaid one.
     */
    public function invoiceForReminder(): ?PlatformInvoice
    {
        return config('subscription.enabled') ? $this->outstanding()->first() : null;
    }

    /**
     * Flag unpaid invoices whose grace period has ended, for display.
     * Access is decided by hasPortalAccess(), not by this stored status.
     */
    public function markOverdue(): int
    {
        $count = 0;

        PlatformInvoice::where('status', PlatformInvoice::STATUS_SENT)
            ->whereDate('due_date', '<', today())
            ->get()
            ->filter(fn (PlatformInvoice $invoice) => $invoice->shouldBeOverdue())
            ->each(function (PlatformInvoice $invoice) use (&$count) {
                $invoice->update(['status' => PlatformInvoice::STATUS_OVERDUE]);
                $count++;
            });

        return $count;
    }

    /* ---------------------------------------------------------------------
     * Payment (platform Stripe account)
     * ------------------------------------------------------------------ */

    public function paymentsAvailable(): bool
    {
        return (bool) config('pawprint.payments_enabled') && filled(config('subscription.secret_key'));
    }

    public function createCheckoutUrl(PlatformInvoice $invoice, ?User $payer = null): string
    {
        if ($invoice->isPaid()) {
            throw new SubscriptionException('This invoice has already been paid.');
        }

        if (!$invoice->canPayOnline()) {
            throw new SubscriptionException('Online payment is not ready for this invoice yet. Please try again later.');
        }

        // Reuse an open Checkout session so a double click cannot lead to two payments.
        if ($invoice->stripe_checkout_session_id) {
            try {
                $existing = $this->gateway->retrieveCheckoutSession($invoice->stripe_checkout_session_id);
                if (data_get($existing, 'status') === 'open' && data_get($existing, 'url')) {
                    return $existing->url;
                }
                if (data_get($existing, 'payment_status') === 'paid') {
                    $this->markPaidFromCheckoutSession($existing);
                    throw new SubscriptionException('This invoice has already been paid.');
                }
            } catch (SubscriptionException $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::info('Previous platform invoice checkout session unavailable', ['invoice' => $invoice->uuid, 'error' => $e->getMessage()]);
            }
        }

        $metadata = [
            'type' => self::CHECKOUT_TYPE,
            'facility_key' => (string) config('subscription.facility_key'),
            'platform_invoice_uuid' => $invoice->uuid,
            'invoice_number' => $invoice->invoice_number,
        ];

        $email = $payer?->email ?? $invoice->user?->email;
        $linkParams = ['invoice' => $invoice, 'token' => $invoice->paymentToken()];

        // Public return pages: the payer may have come from an email, signed out.
        $session = $this->gateway->createCheckoutSession([
            'mode' => 'payment',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($invoice->currency),
                    'unit_amount' => $invoice->amountInCents(),
                    'product_data' => ['name' => 'Platform subscription invoice ' . $invoice->invoice_number],
                ],
            ]],
            ...($email ? ['customer_email' => $email] : []),
            'client_reference_id' => (string) config('subscription.facility_key'),
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            'success_url' => route('platform-invoice.complete', $linkParams) . '&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('platform-invoice.cancelled', $linkParams),
        ]);

        $invoice->update(['stripe_checkout_session_id' => $session->id]);

        return $session->url;
    }

    public function isPlatformInvoiceSession($session): bool
    {
        return data_get($session, 'mode') === 'payment'
            && data_get($session, 'metadata.type') === self::CHECKOUT_TYPE;
    }

    public function completeCheckout(string $sessionId): ?PlatformInvoice
    {
        return $this->markPaidFromCheckoutSession($this->gateway->retrieveCheckoutSession($sessionId));
    }

    /**
     * Confirm a checkout for this specific invoice (public return page).
     */
    public function completeInvoiceCheckout(PlatformInvoice $invoice, string $sessionId): ?PlatformInvoice
    {
        $session = $this->gateway->retrieveCheckoutSession($sessionId);

        if (data_get($session, 'metadata.platform_invoice_uuid') !== $invoice->uuid) {
            return null;
        }

        return $this->markPaidFromCheckoutSession($session);
    }

    /**
     * Mark the invoice paid from a Stripe Checkout session verified by Stripe
     * (webhook signature or direct API retrieval). Idempotent: a second call
     * for an already-paid invoice changes nothing.
     */
    public function markPaidFromCheckoutSession(StripeObject $session): ?PlatformInvoice
    {
        if (!$this->isPlatformInvoiceSession($session)
            || data_get($session, 'metadata.facility_key') !== (string) config('subscription.facility_key')) {
            Log::warning('Ignoring checkout session that is not a platform invoice for this facility', ['session' => $session->id ?? null]);
            return null;
        }

        if (data_get($session, 'payment_status') !== 'paid') {
            return null;
        }

        $uuid = (string) data_get($session, 'metadata.platform_invoice_uuid');

        $invoice = DB::transaction(function () use ($session, $uuid) {
            $invoice = PlatformInvoice::where('uuid', $uuid)->lockForUpdate()->first();
            if (!$invoice) {
                Log::error('Paid checkout session references unknown platform invoice', ['uuid' => $uuid]);
                return null;
            }

            if ($invoice->isPaid()) {
                if ($invoice->stripe_checkout_session_id !== $session->id) {
                    Log::warning('Platform invoice paid twice; refund the duplicate payment', [
                        'invoice' => $invoice->invoice_number,
                        'session' => $session->id,
                    ]);
                }
                return $invoice;
            }

            $amountTotal = (int) data_get($session, 'amount_total', 0);
            $currency = strtolower((string) data_get($session, 'currency'));

            if ($amountTotal !== $invoice->amountInCents() || $currency !== strtolower($invoice->currency)) {
                Log::error('Platform invoice payment amount mismatch', [
                    'invoice' => $invoice->invoice_number,
                    'expected' => $invoice->amountInCents(),
                    'received' => $amountTotal,
                    'currency' => $currency,
                ]);
                return null;
            }

            $paymentIntent = data_get($session, 'payment_intent');

            $invoice->update([
                'status' => PlatformInvoice::STATUS_PAID,
                'paid_at' => now(),
                'amount_paid' => $amountTotal / 100,
                'stripe_checkout_session_id' => $session->id,
                'stripe_payment_intent_id' => is_string($paymentIntent) ? $paymentIntent : data_get($paymentIntent, 'id'),
            ]);

            // Notify WordPress only once the paid status is committed.
            DB::afterCommit(fn () => $this->syncToWordPress($invoice->fresh()));

            return $invoice;
        });

        return $invoice;
    }

    /**
     * Catch payments whose browser never returned and whose webhook was not
     * delivered, by asking Stripe about each unpaid invoice's Checkout session.
     */
    public function reconcileCheckoutSessions(): int
    {
        if (!$this->paymentsAvailable()) {
            return 0;
        }

        $paid = 0;

        PlatformInvoice::where('status', '!=', PlatformInvoice::STATUS_PAID)
            ->whereNotNull('stripe_checkout_session_id')
            ->orderBy('id')
            ->get()
            ->each(function (PlatformInvoice $invoice) use (&$paid) {
                try {
                    $result = $this->completeCheckout($invoice->stripe_checkout_session_id);
                    $paid += $result?->isPaid() ? 1 : 0;
                } catch (\Throwable $e) {
                    Log::warning('Unable to reconcile platform invoice checkout', ['invoice' => $invoice->invoice_number, 'error' => $e->getMessage()]);
                }
            });

        return $paid;
    }

    /* ---------------------------------------------------------------------
     * Sync paid status back to WordPress
     * ------------------------------------------------------------------ */

    /**
     * Push the paid status to WordPress. Safe to call repeatedly: WordPress
     * treats an already-paid invoice as success.
     */
    public function syncToWordPress(PlatformInvoice $invoice): bool
    {
        if (!$invoice->isPaid() || $invoice->wordpress_synced_at) {
            return true;
        }

        try {
            $url = $this->wordPressStatusUrl($invoice);
            $secret = (string) $invoice->wordpress_callback_secret;

            if ($secret === '') {
                throw new \RuntimeException('WordPress callback secret is missing for this invoice.');
            }

            $body = json_encode([
                'event' => 'invoice.paid',
                'invoice_uuid' => $invoice->uuid,
                'invoice_number' => $invoice->invoice_number,
                'facility_owner_id' => (int) $invoice->wordpress_facility_owner_id,
                'status' => PlatformInvoice::STATUS_PAID,
                'paid_at' => $invoice->paid_at?->toIso8601String(),
                'amount_paid' => number_format((float) $invoice->amount_paid, 2, '.', ''),
                'currency' => strtoupper($invoice->currency),
                'payment_reference' => $invoice->stripe_payment_intent_id ?? $invoice->stripe_checkout_session_id,
            ], JSON_UNESCAPED_SLASHES);

            $response = Http::withHeaders(PawPrintSignature::headers($body, $secret))
                ->acceptJson()
                ->timeout(15)
                ->withOptions(['allow_redirects' => false])
                ->withBody($body, 'application/json')
                ->post($url);

            if (!$response->successful()) {
                throw new \RuntimeException('WordPress responded with HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 300));
            }

            $invoice->forceFill([
                'wordpress_synced_at' => now(),
                'wordpress_sync_error' => null,
            ])->save();

            return true;
        } catch (\Throwable $e) {
            Log::warning('Unable to sync paid platform invoice to WordPress', ['invoice' => $invoice->invoice_number, 'error' => $e->getMessage()]);

            $invoice->forceFill([
                'wordpress_sync_attempts' => $invoice->wordpress_sync_attempts + 1,
                'wordpress_sync_error' => mb_substr($e->getMessage(), 0, 1000),
            ])->save();

            return false;
        }
    }

    /**
     * Retry paid invoices that WordPress has not acknowledged yet.
     */
    public function retryPendingSyncs(int $maxAttempts = 50): int
    {
        $synced = 0;

        PlatformInvoice::where('status', PlatformInvoice::STATUS_PAID)
            ->whereNull('wordpress_synced_at')
            ->where('wordpress_sync_attempts', '<', $maxAttempts)
            ->orderBy('id')
            ->get()
            ->each(function (PlatformInvoice $invoice) use (&$synced) {
                $synced += $this->syncToWordPress($invoice) ? 1 : 0;
            });

        return $synced;
    }

    /**
     * WordPress endpoint from the invoice WordPress signed — never from a
     * browser request. Plain HTTP is only accepted for local development.
     */
    private function wordPressStatusUrl(PlatformInvoice $invoice): string
    {
        $url = (string) $invoice->wordpress_callback_url;
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $allowHttp = config('pawprint.allow_insecure_wordpress_url') || app()->environment('local');

        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new \RuntimeException('WordPress callback URL is missing for this invoice.');
        }

        if ($scheme !== 'https' && !($scheme === 'http' && $allowHttp)) {
            throw new \RuntimeException('WordPress callback URL must use HTTPS.');
        }

        return $url;
    }
}

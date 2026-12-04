<?php

use App\Models\Invoice;
use App\Models\Notification;
use App\Models\PlatformInvoice;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformInvoice\PawPrintSignature;
use App\Services\Subscription\StripeSubscriptionGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Stripe\StripeObject;
use Tests\Support\FakeStripeSubscriptionGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'subscription.enabled' => true,
        'subscription.facility_key' => 'sunshine-test',
        'subscription.webhook_secret' => 'whsec_test',
        'subscription.secret_key' => 'sk_test_fake',
        // One-line base64 form, exactly as WordPress shows it on Platform Connection.
        'pawprint.public_key' => wordPressTestKeys()['public'],
        'pawprint.signature_tolerance' => 300,
        'pawprint.payments_enabled' => true,
    ]);

    $this->gateway = new FakeStripeSubscriptionGateway();
    $this->app->instance(StripeSubscriptionGateway::class, $this->gateway);

    $this->owner = User::factory()->create();
    $this->owner->roles()->attach(Role::forceCreate(['title' => 'Owner', 'description' => 'Owner']));

    $this->staff = User::factory()->create();
    $this->staff->roles()->attach(Role::forceCreate(['title' => 'Staff Member', 'description' => 'Staff']));

    Http::fake(['pawprint.test/*' => Http::response(['status' => 'paid'], 200)]);
});

function platformInvoicePayload(array $overrides = []): array
{
    return array_merge([
        'uuid' => (string) Str::uuid(),
        'invoice_number' => 'PPD-202612-000001',
        'facility_owner_id' => 12,
        'amount' => '49.00',
        'currency' => 'USD',
        'due_date' => now()->addDays(14)->toDateString(),
        'period_start' => now()->addDays(14)->toDateString(),
        'period_end' => now()->addDays(14)->addMonthNoOverflow()->subDay()->toDateString(),
        'grace_period_days' => 7,
        'notes' => 'December platform subscription',
        'issued_at' => now()->toIso8601String(),
        'callback_url' => 'https://pawprint.test/wp-json/pawprint/v1/facility-invoices/status',
        'callback_secret' => str_repeat('a1', 32),
        // WordPress signs the host it sends to; test requests go to "localhost".
        'platform_host' => 'localhost',
    ], $overrides);
}

/**
 * Sign like WordPress does: ECDSA P-256 over "<timestamp>.<body>".
 */
function signLikeWordPress(string $body, int $timestamp, ?string $privateKeyPem = null): string
{
    $privateKeyPem ??= wordPressTestKeys()['private'];
    openssl_sign($timestamp . '.' . $body, $signature, $privateKeyPem, OPENSSL_ALGO_SHA256);

    return 'es256=' . base64_encode($signature);
}

function sendPlatformInvoice($test, array $payload, ?int $timestamp = null, ?string $signature = null)
{
    $body = json_encode($payload);
    $timestamp ??= time();

    return $test->call('POST', 'http://localhost/api/v1/pawprint/facility-invoices', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PAWPRINT_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_PAWPRINT_SIGNATURE' => $signature ?? signLikeWordPress($body, $timestamp),
    ], $body);
}

function paidCheckoutSession(PlatformInvoice $invoice, array $overrides = []): array
{
    return array_replace_recursive([
        'id' => 'cs_pi_' . $invoice->id,
        'object' => 'checkout.session',
        'mode' => 'payment',
        'status' => 'complete',
        'payment_status' => 'paid',
        'amount_total' => $invoice->amountInCents(),
        'currency' => 'usd',
        'payment_intent' => 'pi_' . $invoice->id,
        'metadata' => [
            'type' => 'platform_invoice',
            'facility_key' => 'sunshine-test',
            'platform_invoice_uuid' => $invoice->uuid,
        ],
    ], $overrides);
}

function sendStripeEvent($test, string $type, array $object, ?string $eventId = null)
{
    $payload = json_encode([
        'id' => $eventId ?? 'evt_' . uniqid(),
        'object' => 'event',
        'type' => $type,
        'data' => ['object' => $object],
    ]);
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_test');

    return $test->call('POST', '/stripe/subscription-webhook', [], [], [], [
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        'CONTENT_TYPE' => 'application/json',
    ], $payload);
}

test('billing period is stored and shown as a date range', function () {
    sendPlatformInvoice($this, platformInvoicePayload([
        'due_date' => '2026-12-01',
        'period_start' => '2026-12-01',
        'period_end' => '2026-12-31',
    ]))->assertCreated();

    expect(PlatformInvoice::firstOrFail()->billingPeriodLabel())->toBe('Dec 1 – Dec 31, 2026');
});

test('invoice with a billing period ending before it starts is rejected', function () {
    sendPlatformInvoice($this, platformInvoicePayload([
        'period_start' => '2026-12-31',
        'period_end' => '2026-12-01',
    ]))->assertUnprocessable();

    expect(PlatformInvoice::count())->toBe(0);
});

test('signed invoice from WordPress is stored, linked to the owner and notifies them', function () {
    $payload = platformInvoicePayload();

    sendPlatformInvoice($this, $payload)->assertCreated()->assertJsonPath('invoice.status', 'sent');

    $invoice = PlatformInvoice::firstOrFail();
    expect($invoice->uuid)->toBe($payload['uuid'])
        ->and($invoice->user_id)->toBe($this->owner->id)
        ->and($invoice->wordpress_facility_owner_id)->toBe(12)
        ->and((string) $invoice->amount)->toBe('49.00')
        ->and($invoice->grace_period_days)->toBe(7)
        ->and($invoice->notes)->toBe('December platform subscription');

    // Customer appointment invoices are untouched.
    expect(Invoice::count())->toBe(0);

    $notification = Notification::where('user_id', $this->owner->id)->firstOrFail();
    expect($notification->type)->toBe('platform_invoice');
    expect(Notification::where('user_id', $this->staff->id)->exists())->toBeFalse();
});

test('re-delivering the same invoice does not create a duplicate or a second notification', function () {
    $payload = platformInvoicePayload();

    sendPlatformInvoice($this, $payload)->assertCreated();
    sendPlatformInvoice($this, $payload, timestamp: time() - 1)->assertOk()->assertJsonPath('duplicate', true);

    expect(PlatformInvoice::count())->toBe(1);
    expect(Notification::count())->toBe(1);
});

test('requests not signed by WordPress, stale, for another platform, or replayed are rejected', function () {
    $payload = platformInvoicePayload();
    $body = json_encode($payload);

    // Signed with a different key (not the PawPrint WordPress site).
    $otherPem = generateTestKeyPair()['private'];
    sendPlatformInvoice($this, $payload, signature: signLikeWordPress($body, time(), $otherPem))->assertUnauthorized();

    // Body changed after signing.
    $timestamp = time();
    $tampered = json_encode(array_merge($payload, ['amount' => '1.00']));
    $this->call('POST', 'http://localhost/api/v1/pawprint/facility-invoices', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PAWPRINT_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_PAWPRINT_SIGNATURE' => signLikeWordPress($body, $timestamp),
    ], $tampered)->assertUnauthorized();

    sendPlatformInvoice($this, $payload, timestamp: time() - 3600)->assertUnauthorized();
    sendPlatformInvoice($this, $payload, signature: 'es256=garbage')->assertUnauthorized();

    // Validly signed, but addressed to another facility's platform.
    sendPlatformInvoice($this, platformInvoicePayload(['platform_host' => 'other-facility.com']))->assertForbidden();

    // Exact replay of a captured request.
    $timestamp = time();
    $signature = signLikeWordPress($body, $timestamp);
    sendPlatformInvoice($this, $payload, $timestamp, $signature)->assertCreated();
    sendPlatformInvoice($this, $payload, $timestamp, $signature)->assertStatus(409);

    expect(PlatformInvoice::count())->toBe(1);
});

test('platform without PAWPRINT_PUBLIC_KEY refuses invoices', function () {
    config(['pawprint.public_key' => null]);

    sendPlatformInvoice($this, platformInvoicePayload())->assertStatus(503);
    expect(PlatformInvoice::count())->toBe(0);
});

test('invalid invoice data is rejected', function () {
    sendPlatformInvoice($this, platformInvoicePayload(['amount' => '-5', 'due_date' => 'tomorrow']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount', 'due_date']);

    expect(PlatformInvoice::count())->toBe(0);
});

test('owner sees invoices with amount, due date, grace period, notes and status', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();

    $this->actingAs($this->owner)->get(route('subscription.invoices.index'))
        ->assertOk()
        ->assertSee('PPD-202612-000001')
        ->assertSee('$49.00')
        ->assertSee('7 days')
        ->assertSee('December platform subscription')
        ->assertSee('Unpaid')
        ->assertSee(PlatformInvoice::firstOrFail()->billingPeriodLabel())
        ->assertSee(PlatformInvoice::firstOrFail()->graceEndsOn()->format('M j, Y'))
        ->assertSee(route('subscription.invoices.pay', PlatformInvoice::firstOrFail()), false)
        ->assertSee('Pay Now');

    $this->actingAs($this->staff)->get(route('subscription.invoices.index'))->assertRedirect(route('dashboard'));
});

test('owner reaches invoices from the avatar menu', function () {
    $html = $this->actingAs($this->owner)->get(route('subscription.invoices.index'))->assertOk()->getContent();

    $accountMenu = substr($html, strpos($html, 'My Account'), strpos($html, 'Logout') - strpos($html, 'My Account'));

    expect($accountMenu)->toContain('href="' . route('subscription.invoices.index') . '"');
});

test('paid invoices stay listed for reference without a payment button', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();
    $invoice->update(['status' => 'paid', 'paid_at' => '2026-12-02 10:00:00', 'amount_paid' => '49.00']);

    $this->actingAs($this->owner)->get(route('subscription.invoices.index'))
        ->assertOk()
        ->assertSee('PPD-202612-000001')
        ->assertSee('Paid on Dec 2, 2026')
        ->assertDontSee('Pay Now');
});

test('unpaid invoice is shown as overdue after the grace period', function () {
    sendPlatformInvoice($this, platformInvoicePayload(['due_date' => now()->subDays(10)->toDateString(), 'grace_period_days' => 3]))
        ->assertCreated();

    expect(PlatformInvoice::firstOrFail()->status)->toBe('overdue');

    $this->actingAs($this->owner)->get(route('subscription.invoices.index'))->assertOk()->assertSee('Overdue');
});

test('owner pays through Stripe checkout and the webhook marks it paid and syncs WordPress once', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();

    $this->actingAs($this->owner)->post(route('subscription.invoices.pay', $invoice))
        ->assertRedirect('https://checkout.stripe.test/cs_test');

    $session = $this->gateway->createdCheckoutSessions[0];
    expect($session['mode'])->toBe('payment')
        ->and($session['line_items'][0]['price_data']['unit_amount'])->toBe(4900)
        ->and($session['metadata']['platform_invoice_uuid'])->toBe($invoice->uuid);

    $paid = paidCheckoutSession($invoice);
    sendStripeEvent($this, 'checkout.session.completed', $paid, 'evt_paid_1')->assertOk();
    // Redelivered event and a second event for the same session change nothing.
    sendStripeEvent($this, 'checkout.session.completed', $paid, 'evt_paid_1')->assertOk();
    sendStripeEvent($this, 'checkout.session.async_payment_succeeded', $paid, 'evt_paid_2')->assertOk();

    $invoice->refresh();
    expect($invoice->status)->toBe('paid')
        ->and($invoice->stripe_payment_intent_id)->toBe('pi_' . $invoice->id)
        ->and($invoice->wordpress_synced_at)->not->toBeNull();

    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $request) use ($invoice) {
        $timestamp = $request->header('X-PawPrint-Timestamp')[0];

        return $request->url() === 'https://pawprint.test/wp-json/pawprint/v1/facility-invoices/status'
            && $request['invoice_uuid'] === $invoice->uuid
            && $request['status'] === 'paid'
            && $request['amount_paid'] === '49.00'
            && $request->header('X-PawPrint-Signature')[0] === PawPrintSignature::sign($request->body(), str_repeat('a1', 32), (int) $timestamp);
    });
});

test('webhook rejects an invalid signature', function () {
    $this->call('POST', '/stripe/subscription-webhook', [], [], [], [
        'HTTP_STRIPE_SIGNATURE' => 't=' . time() . ',v1=bad',
        'CONTENT_TYPE' => 'application/json',
    ], json_encode(['id' => 'evt_bad', 'type' => 'checkout.session.completed', 'data' => ['object' => []]]))->assertStatus(400);

    expect(\App\Models\StripeSubscriptionWebhookEvent::count())->toBe(0);
});

test('old subscription pages and Stripe events are gone', function () {
    expect(\Illuminate\Support\Facades\Route::has('subscription.index'))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Route::has('subscription.checkout'))->toBeFalse();

    $this->actingAs($this->owner)->get('/subscription')->assertNotFound();

    // A leftover event from an old Stripe subscription is acknowledged and ignored.
    sendStripeEvent($this, 'customer.subscription.deleted', ['id' => 'sub_old', 'object' => 'subscription'])->assertOk();

    $this->actingAs($this->owner)->get(route('subscription.invoices.index'))
        ->assertOk()
        ->assertDontSee('>Subscription<', false);
});

test('returning from checkout marks the invoice paid without waiting for the webhook', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();
    $this->gateway->checkoutSessions['cs_return'] = paidCheckoutSession($invoice, ['id' => 'cs_return']);

    $this->actingAs($this->owner)->get(route('subscription.invoices.success', ['session_id' => 'cs_return']))
        ->assertRedirect(route('subscription.invoices.index'));

    expect($invoice->fresh()->status)->toBe('paid');
});

test('payments with the wrong amount or unpaid status are not accepted', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();

    sendStripeEvent($this, 'checkout.session.completed', paidCheckoutSession($invoice, ['amount_total' => 100]))->assertOk();
    sendStripeEvent($this, 'checkout.session.completed', paidCheckoutSession($invoice, ['id' => 'cs_unpaid', 'payment_status' => 'unpaid']))->assertOk();

    expect($invoice->fresh()->status)->toBe('sent');
    Http::assertNothingSent();
});

test('failed WordPress sync is retried by the scheduled command', function () {
    // Replace the default success stub from beforeEach: first call fails, retry succeeds.
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake(['pawprint.test/*' => Http::sequence()->push('error', 500)->push(['status' => 'paid'], 200)]);

    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();

    sendStripeEvent($this, 'checkout.session.completed', paidCheckoutSession($invoice))->assertOk();
    expect($invoice->fresh())
        ->status->toBe('paid')
        ->wordpress_synced_at->toBeNull()
        ->wordpress_sync_attempts->toBe(1);

    $this->artisan('platform-invoices:sync')->assertSuccessful();

    expect($invoice->fresh()->wordpress_synced_at)->not->toBeNull();
});

test('paying an already paid invoice is refused', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();
    sendStripeEvent($this, 'checkout.session.completed', paidCheckoutSession($invoice))->assertOk();

    $this->actingAs($this->owner)->post(route('subscription.invoices.pay', $invoice))
        ->assertRedirect(route('subscription.invoices.index'))
        ->assertSessionHas('status', 'fail');

    expect($this->gateway->createdCheckoutSessions)->toBeEmpty();
});

test('email payment link returns a signed-out owner to the invoice after login', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();
    $link = route('subscription.invoices.show', $invoice);

    $this->get($link)->assertRedirect(route('login'));
    $this->post(route('login-handle'), ['email' => $this->owner->email, 'password' => 'password'])
        ->assertRedirect($link);

    // Opening the link shows the invoice but never starts a payment.
    $this->get($link)
        ->assertOk()
        ->assertSee('PPD-202612-000001')
        ->assertSee('$49.00')
        ->assertSee('Pay Now')
        ->assertSee(route('subscription.invoices.pay', $invoice), false);
    expect($this->gateway->createdCheckoutSessions)->toBeEmpty();
});

test('email pay link goes straight to Stripe without login and completes payment', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();
    $token = hash_hmac('sha256', 'pay-link|' . $invoice->uuid, str_repeat('a1', 32));

    $this->get(route('platform-invoice.pay', ['invoice' => $invoice, 'token' => $token]))
        ->assertRedirect('https://checkout.stripe.test/cs_test');

    $session = $this->gateway->createdCheckoutSessions[0];
    expect($session['customer_email'])->toBe($this->owner->email)
        ->and($session['success_url'])->toContain('session_id={CHECKOUT_SESSION_ID}');

    $this->gateway->checkoutSessions['cs_email'] = paidCheckoutSession($invoice, ['id' => 'cs_email']);

    $this->get(route('platform-invoice.complete', ['invoice' => $invoice, 'token' => $token, 'session_id' => 'cs_email']))
        ->assertOk()
        ->assertSee('Payment received');

    expect($invoice->fresh()->status)->toBe('paid');
    Http::assertSentCount(1);

    // Reopening the link after payment never starts another checkout.
    $this->get(route('platform-invoice.pay', ['invoice' => $invoice, 'token' => $token]))
        ->assertOk()
        ->assertSee('Payment received');
    expect($this->gateway->createdCheckoutSessions)->toHaveCount(1);
});

test('email pay link rejects a wrong token and another invoice session', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();
    $other = platformInvoicePayload(['invoice_number' => 'PPD-202612-000002']);
    sendPlatformInvoice($this, $other)->assertCreated();
    $otherInvoice = PlatformInvoice::where('uuid', $other['uuid'])->firstOrFail();

    $this->get(route('platform-invoice.pay', ['invoice' => $invoice, 'token' => 'wrong']))->assertNotFound();
    $this->get(route('platform-invoice.pay', ['invoice' => $invoice]))->assertNotFound();
    expect($this->gateway->createdCheckoutSessions)->toBeEmpty();

    // A paid session for another invoice cannot complete this one.
    $this->gateway->checkoutSessions['cs_other'] = paidCheckoutSession($otherInvoice, ['id' => 'cs_other']);
    $this->get(route('platform-invoice.complete', ['invoice' => $invoice, 'token' => $invoice->paymentToken(), 'session_id' => 'cs_other']))
        ->assertOk()
        ->assertSee('Payment processing');

    expect($invoice->fresh()->status)->toBe('sent')
        ->and($otherInvoice->fresh()->status)->toBe('sent');
});

test('normal login still goes to the dashboard', function () {
    $this->post(route('login-handle'), ['email' => $this->owner->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard'));
});

test('customer account is refused at the portal login and left signed out', function () {
    $customer = User::factory()->create();
    $customer->roles()->attach(Role::forceCreate(['title' => 'Customer', 'description' => 'Customer']));

    $this->from(route('login'))
        ->post(route('login-handle'), ['email' => $customer->email, 'password' => 'password', 'remember_me' => 'on'])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'fail')
        ->assertSessionHas('message', 'Required administrator access.');

    $this->assertGuest();
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('login checks invoices: open within grace, payment first after it, open again once paid', function () {
    $login = fn () => $this->post(route('login-handle'), ['email' => $this->owner->email, 'password' => 'password']);

    $this->travelTo(today()->setTime(10, 0));
    sendPlatformInvoice($this, platformInvoicePayload([
        'due_date' => now()->subDay()->toDateString(),
        'grace_period_days' => 3,
    ]))->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();

    // Unpaid but within the grace period.
    $login()->assertRedirect(route('dashboard'));
    auth()->logout();

    // Unpaid after the grace period.
    $this->travelTo($invoice->graceEndsOn()->addDay()->setTime(10, 0));
    $login()->assertRedirect(route('subscription.required'));
    $this->get(route('subscription.required'))->assertOk()->assertSee('Pay Now');
    auth()->logout();

    // Payment confirmed.
    sendStripeEvent($this, 'checkout.session.completed', paidCheckoutSession($invoice->fresh()))->assertOk();
    $login()->assertRedirect(route('dashboard'));
});

test('email payment link still opens after login while access is restricted', function () {
    sendPlatformInvoice($this, platformInvoicePayload([
        'due_date' => now()->subDays(10)->toDateString(),
        'grace_period_days' => 1,
    ]))->assertCreated();
    $link = route('subscription.invoices.show', PlatformInvoice::firstOrFail());

    $this->get($link)->assertRedirect(route('login'));
    $this->post(route('login-handle'), ['email' => $this->owner->email, 'password' => 'password'])
        ->assertRedirect($link);
    $this->get($link)->assertOk()->assertSee('Pay Now');
});

test('email payment link is owner-only and shows paid invoices without a payment button', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();

    $this->actingAs($this->staff)->get(route('subscription.invoices.show', $invoice))
        ->assertRedirect(route('dashboard'));

    $invoice->update(['status' => 'paid', 'paid_at' => '2026-12-02 10:00:00', 'amount_paid' => '49.00']);

    $this->actingAs($this->owner)->get(route('subscription.invoices.show', $invoice))
        ->assertOk()
        ->assertSee('This invoice is paid')
        ->assertDontSee('Pay Now');
});

test('scheduled sync confirms a paid checkout when the browser and webhook never arrived', function () {
    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();
    $invoice->update(['stripe_checkout_session_id' => 'cs_lost']);
    $this->gateway->checkoutSessions['cs_lost'] = paidCheckoutSession($invoice, ['id' => 'cs_lost']);

    $this->artisan('platform-invoices:sync')->assertSuccessful();

    expect($invoice->fresh())
        ->status->toBe('paid')
        ->wordpress_synced_at->not->toBeNull();
    Http::assertSentCount(1);
});

test('callback secret is encrypted and re-delivery adds it without a new notification', function () {
    $payload = platformInvoicePayload();
    sendPlatformInvoice($this, $payload)->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();
    expect(DB::table('platform_invoices')->value('wordpress_callback_secret'))->not->toBe($payload['callback_secret']);

    $invoice->update(['wordpress_callback_url' => null, 'wordpress_callback_secret' => null]);
    expect($invoice->fresh()->canPayOnline())->toBeFalse();
    $this->actingAs($this->owner)->post(route('subscription.invoices.pay', $invoice))->assertSessionHas('status', 'fail');
    expect($this->gateway->createdCheckoutSessions)->toBeEmpty();

    $notifications = Notification::count();
    sendPlatformInvoice($this, $payload)->assertOk();

    expect($invoice->fresh()->canPayOnline())->toBeTrue()
        ->and(Notification::count())->toBe($notifications);
});

test('with payments disabled Pay Now is shown disabled and cannot start a payment', function () {
    config(['pawprint.payments_enabled' => false]);

    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();

    $this->actingAs($this->owner)->get(route('subscription.invoices.index'))
        ->assertOk()
        ->assertSee('PPD-202612-000001')
        ->assertSee('Pay Now')
        ->assertSee('Online payment unavailable')
        ->assertDontSee(route('subscription.invoices.pay', $invoice), false);

    $this->actingAs($this->owner)->post(route('subscription.invoices.pay', $invoice))
        ->assertRedirect(route('subscription.invoices.index'))
        ->assertSessionHas('status', 'fail');

    // A Stripe event for the invoice is ignored while payments are off.
    sendStripeEvent($this, 'checkout.session.completed', paidCheckoutSession($invoice))->assertOk();

    expect($this->gateway->createdCheckoutSessions)->toBeEmpty();
    expect($invoice->fresh()->status)->toBe('sent');
    Http::assertNothingSent();
});

/**
 * Temporary ECDSA P-256 key pair standing in for the WordPress signing key.
 * Generated in memory — no key files and unrelated to the real .env key.
 *
 * @return array{private: string, public: string} PEM private key, one-line base64 public key
 */
function generateTestKeyPair(): array
{
    // Windows PHP builds (e.g. XAMPP) need an explicit openssl.cnf to generate keys.
    $config = null;
    foreach ([getenv('OPENSSL_CONF') ?: null, PHP_BINDIR . '/extras/ssl/openssl.cnf', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf'] as $path) {
        if ($path && is_readable($path)) {
            $config = $path;
            break;
        }
    }
    $options = $config ? ['config' => $config] : [];

    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + $options);
    openssl_pkey_export($key, $privatePem, null, $options);

    return [
        'private' => $privatePem,
        'public' => preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']),
    ];
}

/**
 * One key pair per test run (key generation is relatively slow).
 */
function wordPressTestKeys(): array
{
    static $keys = null;

    return $keys ??= generateTestKeyPair();
}

test('issue time sent in UTC is stored in the app timezone', function () {
    sendPlatformInvoice($this, platformInvoicePayload(['issued_at' => '2026-11-26T02:39:49+00:00']))->assertCreated();

    expect(PlatformInvoice::firstOrFail()->issued_at->equalTo(\Illuminate\Support\Carbon::parse('2026-11-26T02:39:49+00:00')))->toBeTrue();
});

test('invoice notification reaches the owner bell', function () {
    \Illuminate\Support\Facades\DB::table('permissions')->insert(['id' => 28, 'title' => 'Notifications', 'created_at' => now(), 'updated_at' => now()]);
    \Illuminate\Support\Facades\DB::table('roles_permissions')->insert([
        'role_id' => $this->owner->roles()->first()->id,
        'permission_id' => 28,
        'can_read' => 1,
        'can_update' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    sendPlatformInvoice($this, platformInvoicePayload())->assertCreated();

    $this->actingAs($this->owner)->getJson(route('list-notification-user'))
        ->assertOk()
        ->assertJsonPath('result.0.type', 'platform_invoice')
        ->assertJsonPath('result.0.title', 'New subscription invoice');

    $notification = Notification::where('user_id', $this->owner->id)->firstOrFail();
    $this->actingAs($this->owner)->get(route('open-notification', $notification->id))
        ->assertRedirect(route('subscription.invoices.index'));
});

test('portal access follows the invoice through due date, grace period, restriction and payment', function () {
    \Illuminate\Support\Facades\Route::middleware(['web', 'auth', 'subscription'])->get('/_test/portal', fn () => 'portal ok');

    $this->travelTo(now()->startOfDay()->addHours(12));
    sendPlatformInvoice($this, platformInvoicePayload([
        'due_date' => now()->addDays(2)->toDateString(),
        'grace_period_days' => 3,
    ]))->assertCreated();
    $invoice = PlatformInvoice::firstOrFail();

    // Sent, before the due date: open, with a notice for the owner only.
    $this->actingAs($this->owner)->get('/_test/portal')->assertOk();
    $this->actingAs($this->owner)->get(route('subscription.invoices.index'))->assertSee('is due');

    // Last day of the grace period: still open, with a payment reminder.
    $this->travelTo($invoice->graceEndsOn()->setTime(23, 0));
    $this->actingAs($this->staff)->get('/_test/portal')->assertOk();
    $this->actingAs($this->owner)->get(route('subscription.invoices.index'))
        ->assertSee('is past due')
        ->assertSee($invoice->graceEndsOn()->format('M j, Y'));

    // The day after: owner and staff are restricted, even if the scheduler never ran.
    $this->travelTo($invoice->graceEndsOn()->addDay()->setTime(0, 1));
    expect($invoice->fresh()->status)->toBe(PlatformInvoice::STATUS_SENT);
    $this->actingAs($this->owner)->get('/_test/portal')->assertRedirect(route('subscription.required'));
    $this->actingAs($this->staff)->get('/_test/portal')->assertRedirect(route('subscription.required'));
    $this->actingAs($this->owner)->getJson('/_test/portal')->assertStatus(402);

    $this->actingAs($this->owner)->get(route('subscription.required'))
        ->assertOk()
        ->assertSee('Payment Required')
        ->assertSee('Pay Now')
        ->assertSee(route('subscription.invoices.pay', $invoice), false);
    $this->actingAs($this->staff)->get(route('subscription.required'))
        ->assertOk()
        ->assertSee('contact the facility owner')
        ->assertDontSee('Pay Now');

    // The owner can still start the payment while restricted.
    $this->actingAs($this->owner)->post(route('subscription.invoices.pay', $invoice))
        ->assertRedirect('https://checkout.stripe.test/cs_test');

    // Stripe confirms: access returns for everyone.
    sendStripeEvent($this, 'checkout.session.completed', paidCheckoutSession($invoice->fresh()))->assertOk();
    expect($invoice->fresh()->isPaid())->toBeTrue();
    $this->actingAs($this->owner)->get('/_test/portal')->assertOk();
    $this->actingAs($this->staff)->get('/_test/portal')->assertOk();
    $this->actingAs($this->owner)->get(route('subscription.required'))->assertRedirect(route('dashboard'));
});

test('every invoice past its grace period must be paid before access returns', function () {
    \Illuminate\Support\Facades\Route::middleware(['web', 'auth', 'subscription'])->get('/_test/portal', fn () => 'portal ok');

    foreach ([1, 2] as $n) {
        sendPlatformInvoice($this, platformInvoicePayload([
            'invoice_number' => 'PPD-OLD-' . $n,
            'due_date' => now()->subDays(20 - $n)->toDateString(),
            'grace_period_days' => 3,
        ]))->assertCreated();
    }

    $first = PlatformInvoice::where('invoice_number', 'PPD-OLD-1')->firstOrFail();
    $second = PlatformInvoice::where('invoice_number', 'PPD-OLD-2')->firstOrFail();

    $this->actingAs($this->owner)->get(route('subscription.required'))->assertSee('PPD-OLD-1')->assertSee('2 invoices');

    sendStripeEvent($this, 'checkout.session.completed', paidCheckoutSession($first))->assertOk();
    $this->actingAs($this->owner)->get('/_test/portal')->assertRedirect(route('subscription.required'));

    sendStripeEvent($this, 'checkout.session.completed', paidCheckoutSession($second))->assertOk();
    $this->actingAs($this->owner)->get('/_test/portal')->assertOk();
});

function reminderInvoice($test, int $graceDays = 5): PlatformInvoice
{
    $test->travelTo(today()->setTime(10, 0));
    sendPlatformInvoice($test, platformInvoicePayload([
        'due_date' => now()->addDays(2)->toDateString(),
        'grace_period_days' => $graceDays,
    ]))->assertCreated();

    return PlatformInvoice::firstOrFail();
}

function reminderBellCount($owner): int
{
    return Notification::where('user_id', $owner->id)->where('title', 'like', '%payment reminder%')->count();
}

test('grace reminders go to the bell once at the start and once before the end, without email', function () {
    \Illuminate\Support\Facades\Mail::fake();
    $invoice = reminderInvoice($this);

    // Before the due date: nothing.
    $this->artisan('platform-invoices:send-grace-reminders')->assertSuccessful();
    expect(reminderBellCount($this->owner))->toBe(0);

    // Due date: first reminder, sent only once.
    $this->travelTo($invoice->due_date->copy()->setTime(9, 0));
    $this->artisan('platform-invoices:send-grace-reminders');
    $this->artisan('platform-invoices:send-grace-reminders');
    expect(reminderBellCount($this->owner))->toBe(1)
        ->and(reminderBellCount($this->staff))->toBe(0);

    // Day before the grace period ends: final reminder.
    $this->travelTo($invoice->graceEndsOn()->subDay()->setTime(9, 0));
    $this->artisan('platform-invoices:send-grace-reminders');
    $this->artisan('platform-invoices:send-grace-reminders');
    expect(reminderBellCount($this->owner))->toBe(2);

    // After the grace period: restricted, no more reminders.
    $this->travelTo($invoice->graceEndsOn()->addDay()->setTime(10, 0));
    $this->artisan('platform-invoices:send-grace-reminders');
    expect(reminderBellCount($this->owner))->toBe(2);

    \Illuminate\Support\Facades\Mail::assertNothingSent();
});

test('a paid invoice gets no grace reminder', function () {
    \Illuminate\Support\Facades\Mail::fake();
    $invoice = reminderInvoice($this);
    $invoice->update(['status' => PlatformInvoice::STATUS_PAID, 'paid_at' => now(), 'wordpress_synced_at' => now()]);

    $this->travelTo($invoice->due_date->copy()->setTime(10, 0));
    $this->artisan('platform-invoices:send-grace-reminders');

    \Illuminate\Support\Facades\Mail::assertNothingSent();
    expect(reminderBellCount($this->owner))->toBe(0);
});

test('a failed reminder email is retried without a second bell notification', function () {
    $invoice = reminderInvoice($this);
    $this->travelTo($invoice->due_date->copy()->setTime(10, 0));

    \Illuminate\Support\Facades\Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('SMTP down'));
    $this->artisan('platform-invoices:send-grace-reminders')->assertSuccessful();
    expect(reminderBellCount($this->owner))->toBe(1)
        ->and(\App\Models\PlatformInvoiceReminder::first()->emailed_at)->toBeNull();

    \Illuminate\Support\Facades\Mail::swap(new \Illuminate\Support\Testing\Fakes\MailFake(app('mail.manager')));
    $this->artisan('platform-invoices:send-grace-reminders')->assertSuccessful();

    \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\PlatformInvoiceReminderMail::class, 1);
    expect(reminderBellCount($this->owner))->toBe(1)
        ->and(\App\Models\PlatformInvoiceReminder::first()->emailed_at)->not->toBeNull();
})->skip('Grace reminder email is commented out for now.');

test('a short grace period sends one final reminder instead of two', function () {
    \Illuminate\Support\Facades\Mail::fake();
    $invoice = reminderInvoice($this, 1);

    $this->travelTo($invoice->due_date->copy()->setTime(10, 0));
    $this->artisan('platform-invoices:send-grace-reminders');
    $this->travelTo($invoice->graceEndsOn()->setTime(10, 0));
    $this->artisan('platform-invoices:send-grace-reminders');

    expect(reminderBellCount($this->owner))->toBe(1)
        ->and(Notification::where('user_id', $this->owner->id)->where('title', 'Final payment reminder')->count())->toBe(1);
});

test('access is never restricted when subscription enforcement is turned off', function () {
    \Illuminate\Support\Facades\Route::middleware(['web', 'auth', 'subscription'])->get('/_test/portal', fn () => 'portal ok');
    sendPlatformInvoice($this, platformInvoicePayload([
        'due_date' => now()->subDays(30)->toDateString(),
        'grace_period_days' => 1,
    ]))->assertCreated();

    config(['subscription.enabled' => false]);

    $this->actingAs($this->owner)->get('/_test/portal')->assertOk();
});

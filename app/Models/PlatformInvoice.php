<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Monthly platform subscription invoice sent by PawPrint (WordPress).
 * Not to be confused with App\Models\Invoice (customer appointments).
 */
class PlatformInvoice extends Model
{
    public const STATUS_SENT = 'sent';
    public const STATUS_PAID = 'paid';
    public const STATUS_OVERDUE = 'overdue';

    public const REMINDER_STARTED = 'started';
    public const REMINDER_FINAL = 'final';

    protected $fillable = [
        'uuid',
        'invoice_number',
        'wordpress_facility_owner_id',
        'user_id',
        'amount',
        'currency',
        'due_date',
        'period_start',
        'period_end',
        'grace_period_days',
        'notes',
        'status',
        'issued_at',
        'paid_at',
        'amount_paid',
        'stripe_checkout_session_id',
        'stripe_payment_intent_id',
        'wordpress_callback_url',
        'wordpress_callback_secret',
        'wordpress_synced_at',
        'wordpress_sync_attempts',
        'wordpress_sync_error',
    ];

    protected $hidden = ['wordpress_callback_secret'];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'due_date' => 'date',
        'period_start' => 'date',
        'period_end' => 'date',
        'grace_period_days' => 'integer',
        'issued_at' => 'datetime',
        'paid_at' => 'datetime',
        'wordpress_callback_secret' => 'encrypted',
        'wordpress_synced_at' => 'datetime',
        'wordpress_sync_attempts' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    /**
     * Payable only when WordPress can be told about the payment afterwards.
     */
    public function canPayOnline(): bool
    {
        return !$this->isPaid() && $this->wordpress_callback_url && $this->wordpress_callback_secret;
    }

    /**
     * Token in the email payment link. WordPress computes the same value from
     * the per-invoice secret, so links work without a login.
     */
    public function paymentToken(): ?string
    {
        $secret = (string) $this->wordpress_callback_secret;

        return $secret === '' ? null : hash_hmac('sha256', 'pay-link|' . $this->uuid, $secret);
    }

    /**
     * Last day the invoice can be paid before portal access is restricted.
     */
    public function graceEndsOn(): Carbon
    {
        return $this->due_date->copy()->addDays($this->grace_period_days);
    }

    /**
     * Unpaid from the due date through the last grace day: access continues.
     */
    public function isInGracePeriod(?Carbon $today = null): bool
    {
        $today ??= today();

        return !$this->isPaid() && $today->gte($this->due_date) && $today->lte($this->graceEndsOn());
    }

    /**
     * Unpaid after the last grace day: portal access is restricted. Worked out
     * from the dates so it does not depend on the scheduler having run.
     */
    public function isPastGrace(?Carbon $today = null): bool
    {
        $today ??= today();

        return !$this->isPaid() && $today->gt($this->graceEndsOn());
    }

    /**
     * Grace reminder due today: "final" from the day before the grace period
     * ends, "started" before that, null outside the grace period.
     */
    public function graceReminderStage(?Carbon $today = null): ?string
    {
        $today ??= today();

        if (!$this->isInGracePeriod($today)) {
            return null;
        }

        return $today->gte($this->graceEndsOn()->subDay()) ? self::REMINDER_FINAL : self::REMINDER_STARTED;
    }

    public function shouldBeOverdue(?Carbon $today = null): bool
    {
        $today ??= today();

        return $this->status === self::STATUS_SENT && $today->gt($this->graceEndsOn());
    }

    public function amountInCents(): int
    {
        return (int) round(((float) $this->amount) * 100);
    }

    public function formattedAmount(): string
    {
        return strtoupper($this->currency) === 'USD'
            ? '$' . number_format((float) $this->amount, 2)
            : number_format((float) $this->amount, 2) . ' ' . strtoupper($this->currency);
    }

    /**
     * "Dec 1 – Dec 31, 2026", or with both years when the period crosses one.
     */
    public function billingPeriodLabel(): string
    {
        if (!$this->period_start || !$this->period_end) {
            return '-';
        }

        $startFormat = $this->period_start->year === $this->period_end->year ? 'M j' : 'M j, Y';

        return $this->period_start->format($startFormat) . ' – ' . $this->period_end->format('M j, Y');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PAID => 'Paid',
            self::STATUS_OVERDUE => 'Overdue',
            default => 'Unpaid',
        };
    }
}

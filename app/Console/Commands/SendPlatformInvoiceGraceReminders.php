<?php

namespace App\Console\Commands;

use App\Services\PlatformInvoice\PlatformInvoiceService;
use Illuminate\Console\Command;

class SendPlatformInvoiceGraceReminders extends Command
{
    protected $signature = 'platform-invoices:send-grace-reminders';

    protected $description = 'Send the daily grace period reminders for unpaid platform invoices';

    public function handle(PlatformInvoiceService $invoices): int
    {
        // First, so an invoice just confirmed as paid gets no reminder.
        $invoices->reconcileCheckoutSessions();
        $reminders = $invoices->sendGraceReminders();

        $this->info("Delivered {$reminders} grace reminder(s).");

        return self::SUCCESS;
    }
}

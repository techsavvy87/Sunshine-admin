<?php

namespace App\Console\Commands;

use App\Services\PlatformInvoice\PlatformInvoiceService;
use Illuminate\Console\Command;

class SyncPlatformInvoices extends Command
{
    protected $signature = 'platform-invoices:sync';

    protected $description = 'Flag overdue platform invoices and retry syncing paid invoices to PawPrint WordPress';

    public function handle(PlatformInvoiceService $invoices): int
    {
        $overdue = $invoices->markOverdue();
        $reconciled = $invoices->reconcileCheckoutSessions();
        $synced = $invoices->retryPendingSyncs();

        $this->info("Marked {$overdue} invoice(s) overdue; confirmed {$reconciled} payment(s) with Stripe; synced {$synced} paid invoice(s) to WordPress.");

        return self::SUCCESS;
    }
}

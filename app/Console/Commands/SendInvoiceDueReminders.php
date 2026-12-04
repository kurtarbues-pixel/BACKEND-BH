<?php

namespace App\Console\Commands;

use App\Services\InvoiceDueReminderService;
use Illuminate\Console\Command;

class SendInvoiceDueReminders extends Command
{
    protected $signature = 'invoices:send-due-reminders';

    protected $description = 'Send deduplicated in-app reminders for unpaid invoices near or just past their due dates.';

    public function handle(InvoiceDueReminderService $reminders): int
    {
        $summary = $reminders->sendDueReminders();
        $this->info("Sent {$summary['sent']} reminder(s); {$summary['failed']} invoice(s) failed.");
        return self::SUCCESS;
    }
}

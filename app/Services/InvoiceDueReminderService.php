<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceReminderDelivery;
use App\Models\Notification;
use App\Models\Role;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class InvoiceDueReminderService
{
    /** @return array{sent:int,failed:int,stages:array<string,int>} */
    public function sendDueReminders(): array
    {
        $today = BusinessTime::today();
        $stageDates = [
            $today->copy()->addDays(5)->toDateString() => 'five_days',
            $today->copy()->addDays(3)->toDateString() => 'three_days',
            $today->toDateString() => 'due_today',
            $today->copy()->subDay()->toDateString() => 'overdue_one_day',
        ];
        $summary = ['sent' => 0, 'failed' => 0, 'stages' => []];

        Invoice::query()
            ->where(function ($query) use ($stageDates) {
                foreach (array_keys($stageDates) as $date) {
                    $query->orWhereDate('due_date', $date);
                }
            })
            ->whereIn('status', [Invoice::UNPAID, Invoice::PARTIAL, Invoice::OVERDUE])
            ->whereRaw('total_amount_due > amount_paid')
            ->whereHas('lease.tenant', fn ($query) => $query->where('is_active', true)
                ->whereHas('role', fn ($role) => $role->where('name', Role::TENANT)))
            ->orderBy('id')
            ->chunkById(100, function ($invoices) use (&$summary, $stageDates) {
                foreach ($invoices as $invoice) {
                    try {
                        $stage = $stageDates[$invoice->due_date->toDateString()] ?? null;
                        if ($stage && $this->deliver((int) $invoice->id, $stage)) {
                            $summary['sent']++;
                            $summary['stages'][$stage] = ($summary['stages'][$stage] ?? 0) + 1;
                        }
                    } catch (Throwable $exception) {
                        $summary['failed']++;
                        Log::error('Invoice due reminder failed for an invoice.', [
                            'invoice_id' => $invoice->id,
                            'exception' => $exception,
                        ]);
                    }
                }
            });

        Log::info('Invoice due reminder run completed.', $summary + ['business_date' => BusinessTime::date()]);
        return $summary;
    }

    private function deliver(int $invoiceId, string $stage): bool
    {
        return DB::transaction(function () use ($invoiceId, $stage) {
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
            $lease = $invoice->lease()->with(['tenant.role', 'room'])->first();
            $tenant = $lease?->tenant;
            if (! $lease || ! $tenant || ! $tenant->is_active || ! $tenant->isTenant()) return false;
            if (! in_array($invoice->status, [Invoice::UNPAID, Invoice::PARTIAL, Invoice::OVERDUE], true)) return false;

            $balance = $invoice->remainingBalance();
            if (bccomp($balance, '0.00', 2) <= 0) return false;

            $due = $invoice->due_date->toDateString();
            $dueBusinessDate = CarbonImmutable::createFromFormat('!Y-m-d', $due, BusinessTime::timezone());
            $days = (int) BusinessTime::today()->diffInDays($dueBusinessDate, false);
            if (! $this->stageMatches($stage, $days)) return false;
            if (InvoiceReminderDelivery::query()->where('invoice_id', $invoice->id)->where('stage', $stage)->exists()) return false;

            $purpose = $this->purpose($invoice);
            $isRegularRent = ! $invoice->invoice_type || $invoice->invoice_type === Invoice::REGULAR;
            [$title, $body] = $this->content($stage, $purpose, $isRegularRent, (float) $balance, $due);
            $notification = Notification::create([
                'user_id' => $tenant->id,
                'type' => 'invoice.reminder.'.$stage,
                'title' => $title,
                'body' => $body,
                'data' => ['invoice_id' => $invoice->id, 'reminder_stage' => $stage, 'due_date' => $due],
            ]);

            InvoiceReminderDelivery::create([
                'invoice_id' => $invoice->id,
                'tenant_id' => $tenant->id,
                'notification_id' => $notification->id,
                'stage' => $stage,
                'due_date' => $due,
                'balance_at_delivery' => $balance,
            ]);
            return true;
        });
    }

    private function stageMatches(string $stage, int $daysUntilDue): bool
    {
        return match ($stage) {
            'five_days' => $daysUntilDue === 5,
            'three_days' => $daysUntilDue === 3,
            'due_today' => $daysUntilDue === 0,
            'overdue_one_day' => $daysUntilDue === -1,
            default => false,
        };
    }

    private function purpose(Invoice $invoice): string
    {
        return match ($invoice->invoice_type) {
            Invoice::FIRST_MONTH_RENT => "First month's rent",
            Invoice::SECURITY_DEPOSIT => $invoice->description ?: 'Security deposit',
            Invoice::RESERVATION_FEE => $invoice->description ?: 'Reservation fee',
            Invoice::OTHER_UPFRONT => $invoice->description ?: 'Upfront payment',
            default => $invoice->description ?: 'Rent and additional charges',
        };
    }

    /** @return array{string,string} */
    private function content(string $stage, string $purpose, bool $isRegularRent, float $balance, string $dueDate): array
    {
        $amount = '₱'.number_format($balance, 2);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $dueDate, BusinessTime::timezone())->format('F j, Y');
        $subject = $isRegularRent ? 'rent payment' : strtolower($purpose).' payment';

        return match ($stage) {
            'five_days' => [
                $isRegularRent ? 'Upcoming Rent Payment' : 'Upcoming '.$purpose.' Payment',
                "Your {$subject} balance of {$amount} is due in 5 days, on {$date}. Please settle your outstanding balance before the due date.",
            ],
            'three_days' => [
                $isRegularRent ? 'Rent Payment Reminder' : $purpose.' Payment Reminder',
                "Your {$subject} balance of {$amount} is due in 3 days, on {$date}.",
            ],
            'due_today' => [
                $isRegularRent ? 'Rent Payment Due Today' : $purpose.' Payment Due Today',
                "Your {$subject} outstanding balance of {$amount} is due today, {$date}. Please settle the balance.",
            ],
            'overdue_one_day' => [
                $isRegularRent ? 'Overdue Rent Payment' : 'Overdue '.$purpose.' Payment',
                "Your {$subject} balance of {$amount} was due on {$date} and is 1 day overdue.",
            ],
            default => throw new \InvalidArgumentException('Unknown invoice reminder stage.'),
        };
    }
}

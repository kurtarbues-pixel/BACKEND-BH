<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceReminderDelivery;
use App\Models\Lease;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Room;
use App\Models\User;
use App\Services\InvoiceDueReminderService;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceDueReminderTest extends TestCase
{
    use RefreshDatabase;

    private function makeInvoice(User $tenant, User $landlord, array $attributes = []): Invoice
    {
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $lease = Lease::create([
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'landlord_id' => $landlord->id,
            'start_date' => BusinessTime::date(),
            'end_date' => BusinessTime::today()->addYear()->toDateString(),
            'monthly_rent' => 2000,
            'status' => 'active',
            'active_room_id' => $room->id,
            'agreement_status' => 'accepted',
        ]);

        return Invoice::create(array_merge([
            'lease_id' => $lease->id,
            'billing_period' => BusinessTime::period(),
            'invoice_type' => Invoice::REGULAR,
            'description' => null,
            'base_rent' => 2000,
            'additional_charges_total' => 0,
            'total_amount_due' => 2000,
            'amount_paid' => 0,
            'status' => Invoice::UNPAID,
            'due_date' => BusinessTime::today()->addDays(5)->toDateString(),
        ], $attributes));
    }

    public function test_all_four_stages_use_invoice_due_date_and_snapshot_the_current_balance_once(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $admin = User::factory()->admin()->create();
        $today = BusinessTime::today();
        $invoice = $this->makeInvoice($tenant, $landlord, ['due_date' => $today->addDays(5)->toDateString()]);
        $service = app(InvoiceDueReminderService::class);

        $this->assertSame(1, $service->sendDueReminders()['sent']);
        $this->assertSame(0, $service->sendDueReminders()['sent']);
        $invoice->update(['amount_paid' => 500, 'status' => Invoice::PARTIAL]);

        $this->travelTo($today->addDays(2));
        $this->assertSame(1, $service->sendDueReminders()['sent']);
        $this->assertSame(0, $service->sendDueReminders()['sent']);
        $this->travelTo($today->addDays(5));
        $this->assertSame(1, $service->sendDueReminders()['sent']);
        $invoice->update(['status' => Invoice::OVERDUE]);
        $this->travelTo($today->addDays(6));
        $this->assertSame(1, $service->sendDueReminders()['sent']);

        $notifications = Notification::where('user_id', $tenant->id)->orderBy('id')->get();
        $this->assertCount(4, $notifications);
        $this->assertSame([
            'invoice.reminder.five_days', 'invoice.reminder.three_days',
            'invoice.reminder.due_today', 'invoice.reminder.overdue_one_day',
        ], $notifications->pluck('type')->all());
        $this->assertStringContainsString('₱2,000.00', $notifications[0]->body);
        $this->assertStringContainsString('₱1,500.00', $notifications[1]->body);
        $this->assertSame($invoice->id, $notifications[0]->data['invoice_id']);
        $this->assertSame(4, InvoiceReminderDelivery::where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, Notification::where('user_id', $landlord->id)->count());
        $this->assertSame(0, Notification::where('user_id', $admin->id)->count());
    }

    public function test_paid_invoices_are_skipped_and_future_reminders_stop_after_payment(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $today = BusinessTime::today();
        $paid = $this->makeInvoice($tenant, $landlord, [
            'due_date' => $today->addDays(5)->toDateString(), 'amount_paid' => 2000, 'status' => Invoice::PAID,
        ]);
        $paidButWithLegacyBalance = $this->makeInvoice($tenant, $landlord, [
            'billing_period' => $today->format('Y-m'), 'due_date' => $today->addDays(5)->toDateString(),
            'amount_paid' => 2000, 'status' => Invoice::PAID,
        ]);
        $partiallyDue = $this->makeInvoice($tenant, $landlord, [
            'billing_period' => $today->addMonth()->format('Y-m'), 'due_date' => $today->addDays(5)->toDateString(),
        ]);

        app(InvoiceDueReminderService::class)->sendDueReminders();
        $this->assertSame(1, Notification::where('type', 'invoice.reminder.five_days')->count());
        $partiallyDue->update(['amount_paid' => 2000, 'status' => Invoice::PAID]);
        $this->travelTo($today->addDays(2));
        app(InvoiceDueReminderService::class)->sendDueReminders();
        $this->assertSame(0, Notification::where('type', 'invoice.reminder.three_days')->count());
        $this->assertSame(0, InvoiceReminderDelivery::whereIn('invoice_id', [$paid->id, $paidButWithLegacyBalance->id])->count());
    }

    public function test_upfront_invoice_uses_its_description_and_not_a_monthly_rent_label(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $invoice = $this->makeInvoice($tenant, $landlord, [
            'invoice_type' => Invoice::SECURITY_DEPOSIT,
            'description' => 'Refundable security deposit',
            'due_date' => BusinessTime::today()->addDays(5)->toDateString(),
        ]);

        app(InvoiceDueReminderService::class)->sendDueReminders();
        $notification = Notification::where('user_id', $tenant->id)->firstOrFail();
        $this->assertSame('Upcoming Refundable security deposit Payment', $notification->title);
        $this->assertStringContainsString('refundable security deposit payment', strtolower($notification->body));
        $this->assertStringNotContainsString('rent payment', strtolower($notification->body));
        $this->assertSame($invoice->id, $notification->data['invoice_id']);
    }

    public function test_failed_payment_record_does_not_hide_the_remaining_invoice_balance(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $invoice = $this->makeInvoice($tenant, $landlord);
        Payment::create([
            'invoice_id' => $invoice->id,
            'recorded_by' => $tenant->id,
            'amount' => 2000,
            'transaction_status' => 'failed',
            'method' => 'gcash_simulated',
            'failure_reason' => 'Simulation declined',
        ]);

        app(InvoiceDueReminderService::class)->sendDueReminders();
        $notification = Notification::where('user_id', $tenant->id)->firstOrFail();
        $this->assertStringContainsString('₱2,000.00', $notification->body);
        $this->assertSame('2000.00', $invoice->fresh()->remainingBalance());
    }

    public function test_invoice_for_an_inactive_or_non_tenant_account_is_not_notified(): void
    {
        $roomOwner = User::factory()->landlord()->create();
        $invalidRecipient = User::factory()->landlord()->create(['is_active' => false]);
        $invoice = $this->makeInvoice($invalidRecipient, $roomOwner);

        $summary = app(InvoiceDueReminderService::class)->sendDueReminders();

        $this->assertSame(0, $summary['sent']);
        $this->assertSame(0, Notification::count());
        $this->assertSame(0, InvoiceReminderDelivery::where('invoice_id', $invoice->id)->count());
    }

    public function test_one_invoice_failure_does_not_stop_other_invoice_reminders(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $today = BusinessTime::today();
        $failedInvoice = $this->makeInvoice($tenant, $landlord, ['due_date' => $today->addDays(5)->toDateString()]);
        $nextInvoice = $this->makeInvoice($tenant, $landlord, [
            'billing_period' => $today->addMonth()->format('Y-m'), 'due_date' => $today->addDays(5)->toDateString(),
        ]);
        Notification::creating(function (Notification $notification) use ($failedInvoice) {
            if ((int) ($notification->data['invoice_id'] ?? 0) === (int) $failedInvoice->id) {
                throw new \RuntimeException('Test-only failure for one invoice.');
            }
        });

        try {
            $summary = app(InvoiceDueReminderService::class)->sendDueReminders();
        } finally {
            Notification::flushEventListeners();
        }

        $this->assertSame(1, $summary['sent']);
        $this->assertSame(1, $summary['failed']);
        $this->assertDatabaseHas('notifications', ['user_id' => $tenant->id, 'type' => 'invoice.reminder.five_days']);
        $this->assertDatabaseHas('invoice_reminder_deliveries', ['invoice_id' => $nextInvoice->id, 'stage' => 'five_days']);
        $this->assertDatabaseMissing('invoice_reminder_deliveries', ['invoice_id' => $failedInvoice->id]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Payment;
use App\Models\Room;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminCollectionSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dashboard_reports_aggregates_without_double_counting_invoice_paid_amounts(): void
    {
        $admin = User::factory()->admin()->create();
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = Lease::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => BusinessTime::date(), 'monthly_rent' => 1000, 'status' => 'active',
            'active_room_id' => $room->id,
        ]);
        $roomTwo = Room::factory()->create(['landlord_id' => $landlord->id]);
        $leaseTwo = Lease::create([
            'room_id' => $roomTwo->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => BusinessTime::date(), 'monthly_rent' => 500, 'status' => 'active',
            'active_room_id' => $roomTwo->id,
        ]);
        $invoiceOne = $this->invoice($lease, 1000, 300);
        $invoiceTwo = $this->invoice($leaseTwo, 500, 400);
        $depositInvoice = $this->invoice($lease, 200, 200, Invoice::SECURITY_DEPOSIT);
        $paidAt = BusinessTime::now()->utc();
        Payment::create(['invoice_id' => $invoiceOne->id, 'recorded_by' => $landlord->id, 'amount' => 300, 'method' => 'cash', 'transaction_status' => 'succeeded', 'reference_number' => 'QA-SUM-1', 'paid_at' => $paidAt]);
        Payment::create(['invoice_id' => $invoiceTwo->id, 'recorded_by' => $tenant->id, 'amount' => 400, 'method' => 'gcash_simulated', 'transaction_status' => 'succeeded', 'reference_number' => 'QA-SUM-2', 'paid_at' => $paidAt]);
        Payment::create(['invoice_id' => $depositInvoice->id, 'recorded_by' => $tenant->id, 'amount' => 200, 'method' => 'gcash_simulated', 'transaction_status' => 'succeeded', 'reference_number' => 'QA-DEPOSIT', 'paid_at' => $paidAt]);
        Payment::create(['invoice_id' => $invoiceOne->id, 'recorded_by' => $tenant->id, 'amount' => 900, 'method' => 'gcash_simulated', 'transaction_status' => 'failed', 'reference_number' => 'QA-FAIL', 'paid_at' => null]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/dashboard')->assertOk()
            ->assertJsonPath('finance.payments_recorded', 4)
            ->assertJsonPath('finance.successful_payments_count', 3)
            ->assertJsonPath('finance.total_collected', '700.00')
            ->assertJsonPath('finance.security_deposits_collected', '200.00')
            ->assertJsonPath('finance.monthly_security_deposits_collected', '200.00')
            ->assertJsonPath('finance.outstanding_balance', '800.00')
            ->assertJsonPath('finance.invoices_generated', 3)
            ->assertJsonPath('finance.total_invoiced', '1700.00')
            ->assertJsonPath('finance.monthly_payments_count', 3);
    }

    public function test_admin_cannot_read_or_manage_individual_billing_transactions(): void
    {
        $admin = User::factory()->admin()->create();
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = Lease::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => BusinessTime::date(), 'monthly_rent' => 1000, 'status' => 'active',
        ]);
        $invoice = $this->invoice($lease, 1000, 0);
        $payment = Payment::create([
            'invoice_id' => $invoice->id,
            'recorded_by' => $tenant->id,
            'amount' => 100,
            'method' => 'gcash_simulated',
            'transaction_status' => 'succeeded',
            'reference_number' => 'QA-ADMIN-RECEIPT',
            'paid_at' => BusinessTime::now()->utc(),
        ]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/invoices')->assertForbidden();
        $this->getJson("/api/invoices/{$invoice->id}")->assertForbidden();
        $this->getJson("/api/invoices/{$invoice->id}/pdf")->assertForbidden();
        $this->getJson("/api/payments/{$payment->id}/receipt.pdf")->assertForbidden();
        $this->postJson('/api/invoices/generate')->assertForbidden();
        $this->postJson("/api/invoices/{$invoice->id}/payments", ['amount' => 1000, 'method' => 'cash'])->assertForbidden();
    }

    public function test_admin_collection_summary_endpoint_is_not_available_to_landlords_or_tenants(): void
    {
        foreach ([User::factory()->landlord()->create(), User::factory()->tenant()->create()] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/admin/dashboard')->assertForbidden();
        }
    }

    private function invoice(Lease $lease, int $total, int $paid, string $type = Invoice::REGULAR): Invoice
    {
        return Invoice::create([
            'lease_id' => $lease->id,
            'billing_period' => BusinessTime::period(),
            'invoice_type' => $type,
            'base_rent' => $total,
            'additional_charges_total' => 0,
            'total_amount_due' => $total,
            'amount_paid' => $paid,
            'status' => $paid >= $total ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
            'due_date' => BusinessTime::today()->addDays(5)->toDateString(),
        ]);
    }
}

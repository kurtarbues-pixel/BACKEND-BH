<?php

namespace Tests\Feature;

use App\Models\Inquiry;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Notification;
use App\Models\Room;
use App\Models\User;
use App\Models\Payment;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaseDraftWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function approve(User $landlord, Inquiry $inquiry, Room $room, array $terms = []): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($landlord);
        return $this->postJson("/api/inquiries/{$inquiry->id}/approve", array_merge([
            'monthly_rent' => $room->price,
            'start_date' => BusinessTime::date(),
            'end_date' => null,
        ], $terms));
    }

    public function test_approval_prepares_one_lease_and_tenant_acceptance_activates_it_idempotently(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available', 'price' => 5200]);
        Sanctum::actingAs($tenant);
        $this->postJson("/api/rooms/{$room->id}/inquiries", [
            'message' => 'I would like to rent this room.',
            'renter_type' => 'student', 'occupant_arrangement' => 'alone', 'expected_length_of_stay' => '6 months',
            'requested_spaces' => 1,
            'desired_start_date' => BusinessTime::date(),
        ])->assertCreated();
        $inquiry = Inquiry::where('room_id', $room->id)->where('tenant_id', $tenant->id)->firstOrFail();

        $first = $this->approve($landlord, $inquiry, $room, ['monthly_rent' => 5600])
            ->assertOk()
            ->assertJsonPath('inquiry.status', 'Approved')
            ->assertJsonPath('lease.status', 'draft')
            ->assertJsonPath('lease.agreement_status', 'pending')
            ->assertJsonPath('lease.monthly_rent', '5600.00');
        $leaseId = $first->json('lease.id');
        $this->assertSame('reserved', $room->fresh()->status);
        $this->assertSame(Inquiry::APPROVED, $inquiry->fresh()->status);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $tenant->id,
            'type' => 'lease.agreement_ready',
        ]);

        // A repeated landlord approval returns the same lease and keeps its confirmed terms.
        $this->approve($landlord, $inquiry, $room, ['monthly_rent' => 9999])
            ->assertOk()->assertJsonPath('lease.id', $leaseId)->assertJsonPath('lease.monthly_rent', '5600.00');
        $this->assertSame(1, Lease::where('inquiry_id', $inquiry->id)->count());
        $this->assertSame(1, Notification::where('user_id', $tenant->id)->where('type', 'lease.agreement_ready')->count());

        // Older clients that still submit an offer acceptance get the prepared lease, not another one.
        Sanctum::actingAs($tenant);
        $this->postJson("/api/inquiries/{$inquiry->id}/accept")
            ->assertOk()->assertJsonPath('lease.id', $leaseId)->assertJsonPath('lease.agreement_status', 'pending');

        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk()->assertJsonPath('lease.status', 'active')->assertJsonPath('lease.agreement_status', 'accepted');
        $this->assertSame(Inquiry::CONVERTED, $inquiry->fresh()->status);
        $this->assertSame('occupied', $room->fresh()->status);
        $this->assertSame($room->id, Lease::findOrFail($leaseId)->active_room_id);
        $this->getJson('/api/leases')
            ->assertOk()
            ->assertJsonFragment(['id' => $leaseId, 'status' => 'active', 'agreement_status' => 'accepted']);

        // Repeated acceptance is safe and does not duplicate records or notifications.
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk()->assertJsonPath('lease.status', 'active');
        $this->assertSame(1, Lease::where('inquiry_id', $inquiry->id)->count());
        $this->assertSame(1, Notification::where('user_id', $landlord->id)->where('type', 'lease.activated')->count());
        $this->assertSame(0, Invoice::where('lease_id', $leaseId)->count());
    }

    public function test_legacy_offer_accept_does_not_create_a_second_stage_draft_lease(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'reserved']);
        $inquiry = Inquiry::factory()->create([
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'status' => Inquiry::APPROVED,
            'offer_expires_at' => now()->addDay(),
        ]);

        Sanctum::actingAs($tenant);
        $this->postJson("/api/inquiries/{$inquiry->id}/accept")
            ->assertStatus(409);

        $this->assertSame(0, Lease::where('inquiry_id', $inquiry->id)->count());
        $this->assertSame(Inquiry::APPROVED, $inquiry->fresh()->status);
        $this->assertSame(0, Notification::where('type', 'lease.draft')->count());
    }

    public function test_future_start_acceptance_stays_scheduled_until_start_date(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);
        $start = BusinessTime::today()->addDays(5)->toDateString();
        $end = BusinessTime::today()->addMonths(6)->toDateString();

        $leaseId = $this->approve($landlord, $inquiry, $room, [
            'start_date' => $start, 'end_date' => $end, 'monthly_rent' => 4500,
        ])->assertOk()->json('lease.id');

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk()->assertJsonPath('lease.status', 'draft')->assertJsonPath('lease.start_date', $start)->assertJsonPath('lease.upfront_payment_state', 'scheduled');

        $this->assertSame('reserved', $room->fresh()->status);
        $this->getJson("/api/rooms/{$room->id}")
            ->assertOk()->assertJsonPath('data.occupancy_status', 'vacant')->assertJsonPath('data.current_tenant_count', 0);
        $this->getJson("/api/rooms/{$room->id}/availability-calendar?start_date={$start}&end_date={$start}")
            ->assertOk()->assertJsonPath('days.0.event', 'draft-hold')->assertJsonPath('days.0.occupancy_status', 'vacant');

        $this->travelTo(BusinessTime::today()->addDays(5)->startOfDay());
        $this->artisan('leases:activate-scheduled')->assertExitCode(0);
        $this->assertSame('active', Lease::findOrFail($leaseId)->status);
    }

    public function test_upfront_offer_creates_separate_invoices_and_activates_after_all_are_paid(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available', 'price' => 5200]);
        $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);
        $terms = [
            'monthly_rent' => 5200,
            'start_date' => BusinessTime::today()->addDays(5)->toDateString(),
            'upfront_payments' => [
                'first_month_rent' => '5200.00',
                'security_deposit' => '10000.00',
                'reservation_fee' => '500.00',
                'other_amount' => '250.00',
                'other_description' => 'Key and access card',
            ],
        ];
        $leaseId = $this->approve($landlord, $inquiry, $room, $terms)->assertOk()->json('lease.id');
        $this->assertSame('5200.00', data_get(Lease::findOrFail($leaseId)->agreementSnapshot(), 'upfront_payments.first_month_rent'));

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk()->assertJsonPath('lease.status', 'draft')->assertJsonPath('lease.agreement_status', 'accepted');
        $this->assertSame('reserved', $room->fresh()->status);
        $this->assertSame(4, Invoice::where('lease_id', $leaseId)->count());
        $this->assertDatabaseHas('invoices', ['lease_id' => $leaseId, 'invoice_type' => Invoice::SECURITY_DEPOSIT, 'total_amount_due' => '10000.00']);
        $this->assertDatabaseHas('notifications', ['user_id' => $tenant->id, 'type' => 'invoice.new']);

        $upfrontInvoices = Invoice::where('lease_id', $leaseId)->orderBy('id')->get();
        foreach ($upfrontInvoices as $invoice) {
            $this->postJson("/api/invoices/{$invoice->id}/simulated-payments", [
                'amount' => $invoice->total_amount_due,
                'method' => 'gcash_simulated',
                'client_uuid' => (string) Str::uuid(),
                'simulate_failure' => true,
            ])->assertOk()->assertJsonPath('payment.transaction_status', 'failed');
        }
        $this->assertSame('draft', Lease::findOrFail($leaseId)->status);

        foreach ($upfrontInvoices as $invoice) {
            $this->postJson("/api/invoices/{$invoice->id}/simulated-payments", [
                'amount' => $invoice->total_amount_due,
                'method' => 'gcash_simulated',
                'client_uuid' => (string) Str::uuid(),
            ])->assertCreated()->assertJsonPath('invoice.status', 'Paid');
        }

        $this->assertSame('draft', Lease::findOrFail($leaseId)->status);
        $this->assertSame('reserved', $room->fresh()->status);
        $this->assertSame(8, Payment::count());

        $this->travelTo(BusinessTime::today()->addDays(5)->startOfDay());
        $this->artisan('leases:activate-scheduled')->assertExitCode(0);
        $this->assertSame('active', Lease::findOrFail($leaseId)->status);
        $this->assertSame('occupied', $room->fresh()->status);

        // The separately invoiced first month's rent is not billed again as ordinary rent.
        app(\App\Services\InvoiceGenerator::class)->generate(Lease::findOrFail($leaseId)->start_date->format('Y-m'));
        $this->assertSame(1, Invoice::where('lease_id', $leaseId)->where('invoice_type', Invoice::FIRST_MONTH_RENT)->count());
        $this->assertSame(0, Invoice::where('lease_id', $leaseId)->where('invoice_type', Invoice::REGULAR)->where('base_rent', '>', 0)->count());
    }

    public function test_only_selected_upfront_charges_are_included_and_invoiced(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available', 'price' => 5200]);
        $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);

        $leaseId = $this->approve($landlord, $inquiry, $room, [
            'upfront_payments' => [
                'security_deposit' => '1500.00',
                'other_amount' => '250.00',
                'other_description' => 'Key deposit',
            ],
        ])->assertOk()->json('lease.id');

        $snapshotPayments = data_get(Lease::findOrFail($leaseId)->agreementSnapshot(), 'upfront_payments');
        $this->assertSame([
            'security_deposit' => '1500.00',
            'other_amount' => '250.00',
            'other_description' => 'Key deposit',
        ], $snapshotPayments);

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk();

        $this->assertSame(2, Invoice::where('lease_id', $leaseId)->count());
        $this->assertDatabaseHas('invoices', [
            'lease_id' => $leaseId,
            'invoice_type' => Invoice::SECURITY_DEPOSIT,
            'total_amount_due' => '1500.00',
        ]);
        $this->assertDatabaseHas('invoices', [
            'lease_id' => $leaseId,
            'invoice_type' => Invoice::OTHER_UPFRONT,
            'description' => 'Key deposit',
            'total_amount_due' => '250.00',
        ]);
        $this->assertDatabaseMissing('invoices', [
            'lease_id' => $leaseId,
            'invoice_type' => Invoice::FIRST_MONTH_RENT,
        ]);
        $this->assertDatabaseMissing('invoices', [
            'lease_id' => $leaseId,
            'invoice_type' => Invoice::RESERVATION_FEE,
        ]);
    }

    public function test_approval_rejects_invalid_selected_upfront_charges(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);

        foreach ([
            ['security_deposit' => '0'],
            ['reservation_fee' => null],
            ['other_amount' => '25.00'],
            ['other_amount' => '25.00', 'other_description' => '   '],
        ] as $upfrontPayments) {
            $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);
            $this->approve($landlord, $inquiry, $room, ['upfront_payments' => $upfrontPayments])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(array_key_exists('other_amount', $upfrontPayments)
                    ? ['upfront_payments.other_description']
                    : ['upfront_payments.'.array_key_first($upfrontPayments)]);
        }
    }

    public function test_edited_unaccepted_draft_is_ready_for_acceptance_without_another_send_step(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available', 'price' => 4000]);
        $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);
        $leaseId = $this->approve($landlord, $inquiry, $room, [
            'upfront_payments' => ['security_deposit' => '700.00'],
        ])->assertOk()->json('lease.id');

        $this->patchJson("/api/leases/{$leaseId}", [
            'start_date' => BusinessTime::today()->addDays(2)->toDateString(),
            'end_date' => BusinessTime::today()->addMonths(5)->toDateString(),
            'monthly_rent' => 4300,
        ])->assertOk()->assertJsonPath('data.agreement_status', 'pending')->assertJsonPath('data.monthly_rent', '4300.00');
        $this->assertSame('700.00', data_get(Lease::findOrFail($leaseId)->agreementSnapshot(), 'upfront_payments.security_deposit'));
        $this->assertSame(2, Notification::where('user_id', $tenant->id)->where('type', 'lease.agreement_ready')->count());

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk()->assertJsonPath('lease.status', 'draft')->assertJsonPath('lease.monthly_rent', '4300.00')->assertJsonPath('lease.upfront_payment_state', 'awaiting_payment');
        $this->assertDatabaseHas('invoices', ['lease_id' => $leaseId, 'invoice_type' => Invoice::SECURITY_DEPOSIT, 'total_amount_due' => '700.00']);
        $this->assertSame(1, Lease::where('inquiry_id', $inquiry->id)->count());
    }

    public function test_expired_or_rejected_requests_cannot_be_accepted_and_expiry_releases_draft_hold(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);
        $leaseId = $this->approve($landlord, $inquiry, $room)->assertOk()->json('lease.id');

        $inquiry->update(['offer_expires_at' => now()->subMinute()]);
        $this->artisan('inquiries:expire-offers')->assertExitCode(0);
        $this->assertSame(Inquiry::REJECTED, $inquiry->fresh()->status);
        $this->assertSame('terminated', Lease::findOrFail($leaseId)->status);
        $this->assertSame('available', $room->fresh()->status);

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])->assertUnprocessable();

        $rejectedRoom = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $rejected = Inquiry::factory()->create(['room_id' => $rejectedRoom->id, 'tenant_id' => $tenant->id]);
        Sanctum::actingAs($landlord);
        $this->postJson("/api/inquiries/{$rejected->id}/reject")->assertOk();
        $this->assertSame(Inquiry::REJECTED, $rejected->fresh()->status);
        $this->assertSame(0, Lease::where('inquiry_id', $rejected->id)->count());
    }

    public function test_another_tenant_cannot_accept_the_prepared_lease(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $otherTenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);
        $leaseId = $this->approve($landlord, $inquiry, $room)->assertOk()->json('lease.id');

        Sanctum::actingAs($otherTenant);
        $this->getJson('/api/leases')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])->assertNotFound();
        $this->assertSame('draft', Lease::findOrFail($leaseId)->status);
    }

    public function test_tenant_can_decline_prepared_lease_and_release_the_room(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);
        $leaseId = $this->approve($landlord, $inquiry, $room)->assertOk()->json('lease.id');

        Sanctum::actingAs($tenant);
        $this->postJson("/api/inquiries/{$inquiry->id}/decline")->assertOk();

        $this->assertSame(Inquiry::REJECTED, $inquiry->fresh()->status);
        $this->assertSame('terminated', Lease::findOrFail($leaseId)->status);
        $this->assertSame('available', $room->fresh()->status);
        $this->assertSame(0, Lease::where('room_id', $room->id)->where('status', 'active')->count());
    }

    public function test_accepted_lease_terms_cannot_be_silently_edited_and_walk_in_creation_remains_available(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);
        $leaseId = $this->approve($landlord, $inquiry, $room)->assertOk()->json('lease.id');

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])->assertOk();

        Sanctum::actingAs($landlord);
        $this->patchJson("/api/leases/{$leaseId}", ['monthly_rent' => 9999])
            ->assertUnprocessable()->assertJsonValidationErrors('lease');
        $this->assertSame((string) $room->price, (string) Lease::findOrFail($leaseId)->monthly_rent);

        $walkIn = User::factory()->tenant()->create();
        $walkInRoom = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $this->postJson('/api/leases', [
            'room_id' => $walkInRoom->id,
            'tenant_id' => $walkIn->id,
            'start_date' => BusinessTime::date(),
            'monthly_rent' => 4200,
        ])->assertCreated()->assertJsonPath('data.status', 'active');
        $this->assertSame('occupied', $walkInRoom->fresh()->status);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Inquiry;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Notification;
use App\Models\Room;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        // Repeated acceptance is safe and does not duplicate records or notifications.
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk()->assertJsonPath('lease.status', 'active');
        $this->assertSame(1, Lease::where('inquiry_id', $inquiry->id)->count());
        $this->assertSame(1, Notification::where('user_id', $landlord->id)->where('type', 'lease.activated')->count());
        $this->assertSame(0, Invoice::where('lease_id', $leaseId)->count());
    }

    public function test_future_start_acceptance_activates_contract_but_keeps_room_reserved_until_start(): void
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
            ->assertOk()->assertJsonPath('lease.status', 'active')->assertJsonPath('lease.start_date', $start);

        $this->assertSame('reserved', $room->fresh()->status);
        $this->getJson("/api/rooms/{$room->id}")
            ->assertOk()->assertJsonPath('data.occupancy_status', 'vacant')->assertJsonPath('data.current_tenant_count', 0);
        $this->getJson("/api/rooms/{$room->id}/availability-calendar?start_date={$start}&end_date={$start}")
            ->assertOk()->assertJsonPath('days.0.event', 'upcoming')->assertJsonPath('days.0.occupancy_status', 'upcoming');
    }

    public function test_edited_unaccepted_draft_is_ready_for_acceptance_without_another_send_step(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available', 'price' => 4000]);
        $inquiry = Inquiry::factory()->create(['room_id' => $room->id, 'tenant_id' => $tenant->id]);
        $leaseId = $this->approve($landlord, $inquiry, $room)->assertOk()->json('lease.id');

        $this->patchJson("/api/leases/{$leaseId}", [
            'start_date' => BusinessTime::today()->addDays(2)->toDateString(),
            'end_date' => BusinessTime::today()->addMonths(5)->toDateString(),
            'monthly_rent' => 4300,
        ])->assertOk()->assertJsonPath('data.agreement_status', 'pending')->assertJsonPath('data.monthly_rent', '4300.00');
        $this->assertSame(2, Notification::where('user_id', $tenant->id)->where('type', 'lease.agreement_ready')->count());

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk()->assertJsonPath('lease.status', 'active')->assertJsonPath('lease.monthly_rent', '4300.00');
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

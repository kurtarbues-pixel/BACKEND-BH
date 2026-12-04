<?php

namespace Tests\Feature;

use App\Models\Lease;
use App\Models\Room;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RentalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_landlord_blocks_dates_and_tenant_sees_them_unavailable(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $start = now()->addDays(4)->toDateString();
        $end = now()->addDays(6)->toDateString();

        Sanctum::actingAs($landlord);
        $this->postJson("/api/rooms/{$room->id}/availability-blocks", [
            'start_date' => $start, 'end_date' => $end, 'reason' => 'Repairs',
        ])->assertCreated();

        Sanctum::actingAs($tenant);
        $calendar = $this->getJson("/api/rooms/{$room->id}/availability-calendar?start_date={$start}&end_date={$end}")->assertOk();
        $calendar->assertJsonPath('days.0.available', false)->assertJsonPath('days.0.reason', 'Repairs');
        $this->postJson("/api/rooms/{$room->id}/inquiries", [
            'message' => 'I would like to rent this room.', 'renter_type' => 'student', 'occupant_arrangement' => 'alone', 'requested_spaces' => 1, 'desired_start_date' => $start,
        ])->assertUnprocessable();
    }

    public function test_walk_in_lease_can_end_without_inspections_and_damage_still_bills(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);

        Sanctum::actingAs($landlord);
        $response = $this->postJson('/api/leases', [
            'room_id' => $room->id, 'tenant_id' => $tenant->id,
            'start_date' => BusinessTime::date(), 'monthly_rent' => 4500,
        ])->assertCreated();
        $leaseId = $response->json('data.id');
        $this->assertSame('occupied', $room->fresh()->status);

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk()->assertJsonPath('lease.agreement_status', 'accepted');
        $pdfResponse = $this->get("/api/leases/{$leaseId}/agreement.pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $pdfResponse->getContent());

        $otherTenant = User::factory()->tenant()->create();
        Sanctum::actingAs($landlord);
        $this->postJson('/api/leases', [
            'room_id' => $room->id, 'tenant_id' => $otherTenant->id,
            'start_date' => now()->addDays(10)->toDateString(), 'monthly_rent' => 4500,
        ])->assertUnprocessable();

        $this->postJson("/api/leases/{$leaseId}/end", [
            'damages_amount' => '850.00', 'damage_description' => 'Door repair',
        ])->assertOk()->assertJsonPath('lease.status', 'ended');
        $this->assertSame('available', $room->fresh()->status);
        $this->assertDatabaseHas('pending_charges', ['lease_id' => $leaseId, 'category' => 'OTHER', 'status' => 'billed']);
        $this->assertDatabaseHas('invoices', ['lease_id' => $leaseId, 'total_amount_due' => '850.00']);
        $this->postJson("/api/leases/{$leaseId}/inspections", [
            'kind' => 'move_out', 'inspection_date' => BusinessTime::date(), 'condition' => 'Legacy route should be unavailable.',
        ])->assertNotFound();
    }
    public function test_tenant_cannot_end_another_users_lease_and_inspection_endpoint_is_removed(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = Lease::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => now()->toDateString(), 'monthly_rent' => 4000, 'status' => 'active',
            'agreement_status' => 'accepted', 'agreement_accepted_at' => now(), 'active_room_id' => $room->id,
        ]);

        Sanctum::actingAs(User::factory()->tenant()->create());
        $this->postJson("/api/leases/{$lease->id}/end")->assertForbidden();
        $this->postJson("/api/leases/{$lease->id}/inspections", [])->assertNotFound();
        $this->assertSame('active', $lease->fresh()->status);
    }
    public function test_lease_ends_without_inspection_and_preserves_historical_inspection_records(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $lease = Lease::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => BusinessTime::today()->subDays(4)->toDateString(),
            'monthly_rent' => 4000, 'status' => 'active', 'active_room_id' => $room->id,
            'agreement_status' => 'accepted', 'agreement_accepted_at' => now(),
        ]);
        $historicalInspection = \App\Models\LeaseInspection::create([
            'lease_id' => $lease->id, 'recorded_by' => $landlord->id, 'kind' => 'move_in',
            'inspection_date' => BusinessTime::today()->subDays(4)->toDateString(), 'condition' => 'Historical condition record',
            'status' => 'completed', 'completed_at' => now(),
        ]);

        Sanctum::actingAs($landlord);
        $this->postJson("/api/leases/{$lease->id}/end")->assertOk()->assertJsonPath('lease.status', 'ended');

        $this->assertDatabaseHas('lease_inspections', ['id' => $historicalInspection->id, 'condition' => 'Historical condition record']);
        $this->assertSame('available', $room->fresh()->status);
    }
    public function test_tenant_can_accept_and_admin_can_view_lease_without_any_inspection_step(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $admin = User::factory()->admin()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = Lease::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => now()->toDateString(), 'monthly_rent' => 4000, 'status' => 'active',
            'agreement_status' => 'pending',
        ]);

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$lease->id}/agreement/accept", ['agreement_accepted' => true])
            ->assertOk()->assertJsonPath('lease.agreement_status', 'accepted');

        Sanctum::actingAs($admin);
        $this->getJson("/api/rooms/{$room->id}/availability-calendar?start_date=".now()->toDateString().'&end_date='.now()->addDays(2)->toDateString())->assertOk();
        $this->get("/api/leases/{$lease->id}/agreement.pdf")->assertOk();
        $this->postJson("/api/leases/{$lease->id}/inspections", [])->assertNotFound();
    }

    public function test_landlord_cannot_manually_activate_an_accepted_lease_offer(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'reserved']);
        $inquiry = \App\Models\Inquiry::factory()->create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'status' => \App\Models\Inquiry::CONVERTED,
        ]);
        $lease = Lease::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'inquiry_id' => $inquiry->id, 'start_date' => BusinessTime::date(), 'monthly_rent' => 4000,
            'status' => 'draft', 'agreement_status' => 'accepted', 'agreement_accepted_at' => now(),
        ]);

        Sanctum::actingAs($landlord);
        $this->postJson("/api/leases/{$lease->id}/activate")
            ->assertNotFound();
        $this->assertSame('reserved', $room->fresh()->status);
        $this->assertSame('draft', $lease->fresh()->status);
    }
    public function test_landlord_cannot_block_or_reopen_another_landlords_room(): void
    {
        $owner = User::factory()->landlord()->create();
        $otherLandlord = User::factory()->landlord()->create();
        $room = Room::factory()->create(['landlord_id' => $owner->id]);

        Sanctum::actingAs($otherLandlord);
        $this->postJson("/api/rooms/{$room->id}/availability-blocks", [
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
        ])->assertForbidden();

        Sanctum::actingAs($owner);
        $block = $this->postJson("/api/rooms/{$room->id}/availability-blocks", [
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
        ])->assertCreated()->json('block.id');

        Sanctum::actingAs($otherLandlord);
        $this->deleteJson("/api/rooms/{$room->id}/availability-blocks/{$block}")->assertForbidden();
    }

    public function test_landlord_cannot_mark_a_room_available_while_an_active_lease_covers_today(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        Lease::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => now()->toDateString(), 'monthly_rent' => 4000, 'status' => 'active',
            'active_room_id' => $room->id,
        ]);

        Sanctum::actingAs($landlord);
        $this->patchJson("/api/rooms/{$room->id}/availability", ['status' => 'available'])
            ->assertUnprocessable();
        $this->assertSame('occupied', $room->fresh()->status);
    }
}

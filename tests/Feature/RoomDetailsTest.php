<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\Lease;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoomDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_can_load_listing_details_from_the_authorized_room_endpoint(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create([
            'landlord_id' => $landlord->id,
            'title' => 'QA Room Detail',
            'type' => 'Single room',
            'capacity' => 2,
            'description' => 'A bright room near the entrance.',
            'location' => 'East Wing, 2nd floor',
            'price' => '2500.00',
            'amenities' => ['Wi-Fi', 'Aircon'],
            'status' => 'available',
        ]);
        Sanctum::actingAs($tenant);

        $this->getJson("/api/rooms/{$room->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $room->id)
            ->assertJsonPath('data.capacity', 2)
            ->assertJsonPath('data.type', 'Single room')
            ->assertJsonPath('data.description', 'A bright room near the entrance.')
            ->assertJsonPath('data.location', 'East Wing, 2nd floor')
            ->assertJsonPath('data.status', 'available')
            ->assertJsonPath('data.amenities.0', 'Wi-Fi')
            ->assertJsonPath('data.landlord.id', $landlord->id)
            ->assertJsonCount(0, 'data.images');
    }

    public function test_tenant_cannot_view_ineligible_room_details_or_submit_an_inquiry_for_them(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        Lease::create([
            'room_id' => $room->id, 'tenant_id' => User::factory()->tenant()->create()->id, 'landlord_id' => $landlord->id,
            'start_date' => now()->toDateString(), 'monthly_rent' => 2500, 'status' => 'active',
            'active_room_id' => $room->id, 'agreement_status' => 'accepted', 'agreement_accepted_at' => now(),
        ]);
        Sanctum::actingAs($tenant);

        $this->getJson("/api/rooms/{$room->id}")->assertForbidden();
        $this->postJson("/api/rooms/{$room->id}/inquiries", [
            'message' => 'I would like to rent this occupied room.',
            'renter_type' => 'student', 'occupant_arrangement' => 'alone', 'expected_length_of_stay' => '6 months', 'desired_start_date' => \App\Support\BusinessTime::date(),
            'requested_spaces' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('dates');

        $this->assertDatabaseMissing('inquiries', ['room_id' => $room->id, 'tenant_id' => $tenant->id]);
    }

    public function test_landlord_can_view_only_their_own_room_details(): void
    {
        $owner = User::factory()->landlord()->create();
        $otherLandlord = User::factory()->landlord()->create();
        $ownRoom = Room::factory()->create(['landlord_id' => $owner->id, 'status' => 'maintenance']);
        $otherRoom = Room::factory()->create(['landlord_id' => $otherLandlord->id, 'status' => 'available']);
        Sanctum::actingAs($owner);

        $this->getJson("/api/rooms/{$ownRoom->id}")->assertOk()->assertJsonPath('data.id', $ownRoom->id);
        $this->getJson("/api/rooms/{$otherRoom->id}")->assertForbidden();
    }

    public function test_landlord_room_details_show_only_active_lease_occupants_and_minimal_tenant_data(): void
    {
        $landlord = User::factory()->landlord()->create();
        $otherLandlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create(['phone' => '09171234567']);
        $otherTenant = User::factory()->tenant()->create();
        $occupiedRoom = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $vacantRoom = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $otherRoom = Room::factory()->create(['landlord_id' => $otherLandlord->id, 'status' => 'occupied']);

        $activeLease = Lease::create([
            'room_id' => $occupiedRoom->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'monthly_rent' => 4800,
            'status' => 'active', 'active_room_id' => $occupiedRoom->id,
        ]);
        Lease::create([
            'room_id' => $vacantRoom->id, 'tenant_id' => $otherTenant->id, 'landlord_id' => $landlord->id,
            'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'monthly_rent' => 4200,
            'status' => 'ended', 'active_room_id' => null,
        ]);
        Lease::create([
            'room_id' => $otherRoom->id, 'tenant_id' => $otherTenant->id, 'landlord_id' => $otherLandlord->id,
            'start_date' => '2026-01-01', 'end_date' => null, 'monthly_rent' => 5000,
            'status' => 'active', 'active_room_id' => $otherRoom->id,
        ]);

        Sanctum::actingAs($landlord);

        $this->getJson("/api/rooms/{$occupiedRoom->id}")
            ->assertOk()
            ->assertJsonPath('data.active_lease.id', $activeLease->id)
            ->assertJsonPath('data.active_lease.status', 'active')
            ->assertJsonPath('data.active_lease.start_date', '2026-01-01')
            ->assertJsonPath('data.active_lease.end_date', '2026-12-31')
            ->assertJsonPath('data.active_lease.tenant.name', $tenant->name)
            ->assertJsonMissingPath('data.active_lease.tenant.email')
            ->assertJsonMissingPath('data.active_lease.tenant.phone');

        $this->getJson("/api/rooms/{$vacantRoom->id}")
            ->assertOk()
            ->assertJsonPath('data.active_lease', null);

        $this->getJson("/api/rooms/{$otherRoom->id}")->assertForbidden();
    }
}

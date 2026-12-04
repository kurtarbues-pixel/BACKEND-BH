<?php

namespace Tests\Feature;

use App\Models\Lease;
use App\Models\Room;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoomOccupancyConsistencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_lease_marks_a_room_occupied_even_if_room_status_says_available(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $lease = $this->lease($room, $landlord, $tenant, 'active', BusinessTime::today()->subDay()->toDateString(), BusinessTime::today()->addDay()->toDateString(), $room->id);

        Sanctum::actingAs($landlord);
        $this->getJson("/api/rooms/{$room->id}")
            ->assertOk()
            ->assertJsonPath('data.occupancy_status', 'occupied')
            ->assertJsonPath('data.current_tenant_count', 1)
            ->assertJsonPath('data.active_lease.id', $lease->id)
            ->assertJsonPath('data.current_leases.0.tenant.name', $tenant->name);
        $this->getJson('/api/landlord/dashboard')
            ->assertOk()
            ->assertJsonPath('occupancy.occupied', 1);

        Sanctum::actingAs(User::factory()->tenant()->create());
        $this->getJson("/api/rooms/{$room->id}")
            ->assertOk()
            ->assertJsonPath('data.occupancy_status', 'occupied')
            ->assertJsonPath('data.current_tenant_count', 1)
            ->assertJsonMissingPath('data.current_leases');
    }

    public function test_expired_and_non_active_lease_records_do_not_make_a_stale_occupied_room_occupied(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $pastStart = BusinessTime::today()->subDays(10)->toDateString();
        $pastEnd = BusinessTime::today()->subDay()->toDateString();
        foreach (['active', 'ended', 'cancelled', 'rejected', 'voided'] as $status) {
            $this->lease($room, $landlord, $tenant, $status, $pastStart, $pastEnd);
        }

        Sanctum::actingAs($landlord);
        $this->getJson("/api/rooms/{$room->id}")
            ->assertOk()
            ->assertJsonPath('data.occupancy_status', 'vacant')
            ->assertJsonPath('data.current_tenant_count', 0)
            ->assertJsonPath('data.active_lease', null)
            ->assertJsonPath('data.current_leases', []);
        $this->getJson('/api/landlord/dashboard')
            ->assertOk()
            ->assertJsonPath('occupancy.occupied', 0);

        Sanctum::actingAs(User::factory()->tenant()->create());
        $this->getJson('/api/rooms?per_page=50')
            ->assertOk()
            ->assertJsonFragment(['id' => $room->id, 'occupancy_status' => 'vacant']);
    }

    public function test_future_lease_is_not_current_occupancy_yet(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'reserved']);
        $this->lease($room, $landlord, $tenant, 'active', BusinessTime::today()->addDays(4)->toDateString(), BusinessTime::today()->addDays(30)->toDateString());

        Sanctum::actingAs($landlord);
        $this->getJson("/api/rooms/{$room->id}")
            ->assertOk()
            ->assertJsonPath('data.occupancy_status', 'vacant')
            ->assertJsonPath('data.current_tenant_count', 0);
    }

    public function test_calendar_does_not_mark_a_stale_occupied_room_as_occupied_without_a_current_lease(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $this->lease($room, $landlord, $tenant, 'ended', BusinessTime::today()->subDays(10)->toDateString(), BusinessTime::today()->subDay()->toDateString());

        Sanctum::actingAs($landlord);
        $this->getJson('/api/rooms/'.$room->id.'/availability-calendar?start_date='.BusinessTime::date().'&end_date='.BusinessTime::today()->addDay()->toDateString())
            ->assertOk()
            ->assertJsonPath('days.0.occupancy_status', 'vacant')
            ->assertJsonPath('days.0.event', 'available')
            ->assertJsonPath('days.0.available', true);
    }

    public function test_room_resource_returns_all_current_tenants_when_legacy_records_allow_shared_occupancy(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenantOne = User::factory()->tenant()->create();
        $tenantTwo = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied', 'capacity' => 2]);
        $start = BusinessTime::today()->subDays(2)->toDateString();
        $this->lease($room, $landlord, $tenantOne, 'active', $start, null);
        $this->lease($room, $landlord, $tenantTwo, 'active', $start, null);

        Sanctum::actingAs($landlord);
        $this->getJson("/api/rooms/{$room->id}")
            ->assertOk()
            ->assertJsonPath('data.occupancy_status', 'occupied')
            ->assertJsonPath('data.current_tenant_count', 2)
            ->assertJsonCount(2, 'data.current_leases');
    }

    private function lease(Room $room, User $landlord, User $tenant, string $status, string $start, ?string $end, ?int $activeRoomId = null): Lease
    {
        return Lease::create([
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'landlord_id' => $landlord->id,
            'start_date' => $start,
            'end_date' => $end,
            'monthly_rent' => 4500,
            'status' => $status,
            'agreement_status' => 'accepted',
            'active_room_id' => $activeRoomId,
        ]);
    }
}

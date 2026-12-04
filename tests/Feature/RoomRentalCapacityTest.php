<?php

namespace Tests\Feature;

use App\Models\Inquiry;
use App\Models\Lease;
use App\Models\Room;
use App\Models\User;
use App\Services\RoomAvailabilityService;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoomRentalCapacityTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_rooms_default_to_entire_room_and_any_commitment_blocks_the_whole_listing(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenantA = User::factory()->tenant()->create();
        User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'capacity' => 4]);
        $this->assertSame('entire_room', $room->fresh()->rental_arrangement);

        $this->activeLease($landlord, $tenantA, $room, 2);
        try {
            app(RoomAvailabilityService::class)->assertAvailable($room->fresh(), BusinessTime::date(), null, null, null, 1);
            $this->fail('An entire-room rental should be unavailable once committed, even if occupant capacity remains.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('dates', $exception->errors());
        }
        $this->assertSame('active', Lease::query()->where('tenant_id', $tenantA->id)->value('status'));
    }

    public function test_individual_space_offers_share_a_room_until_capacity_is_full_and_ending_one_releases_only_its_spaces(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenants = User::factory()->count(3)->tenant()->create();
        $room = Room::factory()->create([
            'landlord_id' => $landlord->id,
            'capacity' => 2,
            'rental_arrangement' => 'individual_space',
            'status' => 'available',
        ]);

        $leaseIds = [];
        foreach ($tenants->take(2) as $tenant) {
            Sanctum::actingAs($tenant);
            $application = $this->postJson("/api/rooms/{$room->id}/inquiries", [
                'message' => 'I would like to rent this available space.',
                'renter_type' => 'student', 'occupant_arrangement' => 'alone', 'expected_length_of_stay' => '6 months',
                'desired_start_date' => BusinessTime::date(), 'occupant_count' => 1,
                'requested_spaces' => 1,
            ])->assertCreated()->json('data.id');

            Sanctum::actingAs($landlord);
            $leaseId = $this->postJson("/api/inquiries/{$application}/approve", [
                'monthly_rent' => 2500,
                'start_date' => BusinessTime::date(),
            ])->assertOk()->json('lease.id');
            $leaseIds[] = $leaseId;

            Sanctum::actingAs($tenant);
            $this->postJson("/api/leases/{$leaseId}/agreement/accept", ['agreement_accepted' => true])
                ->assertOk()->assertJsonPath('lease.status', 'active');
        }

        $this->assertDatabaseCount('leases', 2);
        $this->assertSame(2, Lease::query()->where('room_id', $room->id)->where('status', 'active')->sum('reserved_spaces'));

        Sanctum::actingAs($tenants[2]);
        $roomData = $this->getJson("/api/rooms/{$room->id}")->assertOk()->json('data');
        $this->assertSame(2, $roomData['maximum_capacity']);
        $this->assertSame(2, $roomData['occupied_spaces']);
        $this->assertSame(0, $roomData['available_spaces']);
        $this->postJson("/api/rooms/{$room->id}/inquiries", [
            'message' => 'I would like to rent this available space.',
            'renter_type' => 'student', 'occupant_arrangement' => 'alone', 'expected_length_of_stay' => '6 months',
            'desired_start_date' => BusinessTime::date(), 'occupant_count' => 1,
            'requested_spaces' => 1,
        ])->assertUnprocessable();

        Sanctum::actingAs($landlord);
        $this->postJson("/api/leases/{$leaseIds[0]}/end")->assertOk()->assertJsonPath('lease.status', 'ended');
        $roomData = $this->getJson("/api/rooms/{$room->id}")->assertOk()->json('data');
        $this->assertSame(1, $roomData['occupied_spaces']);
        $this->assertSame(1, $roomData['available_spaces']);
        $this->assertSame('available', $room->fresh()->status);

        Sanctum::actingAs($tenants[2]);
        $this->postJson("/api/rooms/{$room->id}/inquiries", [
            'message' => 'I would like to rent the remaining space.',
            'renter_type' => 'student', 'occupant_arrangement' => 'alone', 'expected_length_of_stay' => '6 months',
            'desired_start_date' => BusinessTime::date(), 'occupant_count' => 1,
            'requested_spaces' => 1,
        ])->assertCreated();
    }

    public function test_capacity_cannot_be_exceeded_by_an_approval_and_spaces_are_checked_for_requested_dates(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'capacity' => 2, 'rental_arrangement' => 'individual_space']);
        $this->activeLease($landlord, $tenant, $room, 2);

        $this->expectException(ValidationException::class);
        app(RoomAvailabilityService::class)->assertAvailable($room->fresh(), BusinessTime::date(), null, null, null, 1);
    }

    public function test_room_creation_requires_capacity_for_individual_space_rentals(): void
    {
        $landlord = User::factory()->landlord()->create();
        Sanctum::actingAs($landlord);
        $payload = ['title' => 'Shared unit', 'location' => 'Cagayan de Oro', 'price' => 3000, 'rental_arrangement' => 'individual_space'];
        $this->postJson('/api/rooms', $payload)->assertUnprocessable()->assertJsonValidationErrors('capacity');
        $response = $this->postJson('/api/rooms', $payload + ['capacity' => 3])->assertCreated();
        $this->assertSame('individual_space', $response->json('data.rental_arrangement'));
        $this->assertSame(3, $response->json('data.maximum_capacity'));
        $this->assertDatabaseHas('rooms', ['id' => $response->json('data.id'), 'rental_arrangement' => 'individual_space', 'capacity' => 3]);
    }

    public function test_application_requires_a_whole_positive_space_count_within_room_capacity(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create([
            'landlord_id' => $landlord->id,
            'capacity' => 2,
            'rental_arrangement' => 'individual_space',
            'status' => 'available',
        ]);
        Sanctum::actingAs($tenant);

        $base = [
            'message' => 'I would like to rent a space in this room.',
            'renter_type' => 'student', 'occupant_arrangement' => 'alone',
            'desired_start_date' => BusinessTime::date(), 'occupant_count' => 1,
        ];
        $this->postJson("/api/rooms/{$room->id}/inquiries", $base)
            ->assertUnprocessable()->assertJsonValidationErrors('requested_spaces');
        foreach ([0, -1, 1.5] as $invalidCount) {
            $this->postJson("/api/rooms/{$room->id}/inquiries", $base + ['requested_spaces' => $invalidCount])
                ->assertUnprocessable()->assertJsonValidationErrors('requested_spaces');
        }
        $this->postJson("/api/rooms/{$room->id}/inquiries", $base + ['requested_spaces' => 3])
            ->assertUnprocessable()->assertJsonValidationErrors('spaces');

        $this->assertDatabaseCount('inquiries', 0);
    }

    public function test_future_and_ended_lease_ranges_are_compared_by_overlap_not_lease_count(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'capacity' => 1, 'rental_arrangement' => 'individual_space']);
        $futureStart = BusinessTime::today()->addDays(5)->toDateString();
        Lease::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => $futureStart, 'end_date' => BusinessTime::today()->addDays(10)->toDateString(),
            'monthly_rent' => 2000, 'status' => 'active', 'active_room_id' => $room->id, 'reserved_spaces' => 1,
        ]);
        $availability = app(RoomAvailabilityService::class);
        $availability->assertAvailable($room, BusinessTime::date(), BusinessTime::today()->addDays(4)->toDateString());
        try {
            $availability->assertAvailable($room, $futureStart, BusinessTime::today()->addDays(10)->toDateString());
            $this->fail('An overlapping future lease must reserve its space.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('spaces', $exception->errors());
        }
        Lease::query()->where('room_id', $room->id)->update(['status' => 'ended', 'active_room_id' => null]);
        $availability->assertAvailable($room->fresh(), $futureStart, BusinessTime::today()->addDays(10)->toDateString());
    }

    private function activeLease(User $landlord, User $tenant, Room $room, int $spaces): Lease
    {
        return Lease::create([
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'landlord_id' => $landlord->id,
            'start_date' => BusinessTime::date(),
            'monthly_rent' => 2500,
            'status' => 'active',
            'active_room_id' => $room->id,
            'reserved_spaces' => $spaces,
            'agreement_status' => 'accepted',
            'agreement_accepted_at' => now(),
        ]);
    }
}

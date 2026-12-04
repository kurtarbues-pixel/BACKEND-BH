<?php

namespace Tests\Feature;

use App\Models\Inquiry;
use App\Models\Room;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RenterInformationTest extends TestCase
{
    use RefreshDatabase;

    public function test_renter_information_is_saved_visible_to_both_parties_and_persists_after_lease_preparation(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'capacity' => 4, 'status' => 'available']);
        Sanctum::actingAs($tenant);

        $application = $this->postJson("/api/rooms/{$room->id}/inquiries", [
            'renter_type' => 'working_professional',
            'requested_spaces' => 3,
            'occupant_arrangement' => 'family',
            'desired_start_date' => BusinessTime::date(),
            'message' => null,
        ])->assertCreated()
            ->assertJsonPath('data.renter_type', 'working_professional')
            ->assertJsonPath('data.requested_spaces', 3)
            ->assertJsonPath('data.occupant_arrangement', 'family')
            ->json('data');

        $this->assertDatabaseHas('inquiries', [
            'id' => $application['id'], 'tenant_id' => $tenant->id, 'room_id' => $room->id,
            'renter_type' => 'working_professional', 'requested_spaces' => 3,
            'occupant_arrangement' => 'family', 'expected_length_of_stay' => null, 'message' => '',
        ]);

        Sanctum::actingAs($landlord);
        $this->getJson('/api/inquiries')->assertOk()
            ->assertJsonPath('data.0.tenant.id', $tenant->id)
            ->assertJsonPath('data.0.renter_type', 'working_professional')
            ->assertJsonPath('data.0.occupant_arrangement', 'family');
        $leaseId = $this->postJson("/api/inquiries/{$application['id']}/approve", [
            'monthly_rent' => 4000,
            'start_date' => BusinessTime::date(),
        ])->assertOk()->json('lease.id');

        $this->assertDatabaseHas('leases', ['id' => $leaseId, 'inquiry_id' => $application['id']]);
        Sanctum::actingAs($tenant);
        $this->getJson('/api/inquiries')->assertOk()
            ->assertJsonPath('data.0.status', 'Approved')
            ->assertJsonPath('data.0.lease_id', $leaseId)
            ->assertJsonPath('data.0.expected_length_of_stay', null);

        $otherTenant = User::factory()->tenant()->create();
        Sanctum::actingAs($otherTenant);
        $this->getJson('/api/inquiries')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_renter_fields_and_expected_move_in_date_are_required_and_validated_without_expected_stay(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'capacity' => 2, 'status' => 'available']);
        Sanctum::actingAs($tenant);

        $this->postJson("/api/rooms/{$room->id}/inquiries", ['message' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['renter_type', 'requested_spaces', 'occupant_arrangement', 'desired_start_date']);

        $this->postJson("/api/rooms/{$room->id}/inquiries", [
            'renter_type' => 'unknown', 'requested_spaces' => 1, 'occupant_arrangement' => 'alone',
            'desired_start_date' => BusinessTime::today()->subDay()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['renter_type', 'desired_start_date']);
    }

    public function test_occupant_arrangement_must_match_occupant_count(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        Sanctum::actingAs($tenant);

        foreach ([
            ['alone', 2], ['family', 1], ['friends', 1],
        ] as [$arrangement, $occupants]) {
            $room = Room::factory()->create(['landlord_id' => $landlord->id, 'capacity' => 4]);
            $this->postJson("/api/rooms/{$room->id}/inquiries", [
                'renter_type' => 'student', 'occupant_arrangement' => $arrangement,
                'requested_spaces' => $occupants, 'desired_start_date' => BusinessTime::date(),
            ])->assertUnprocessable()->assertJsonValidationErrors('occupant_arrangement');
        }

        foreach ([
            ['alone', 1], ['family', 2], ['friends', 2], ['other', 1],
        ] as [$arrangement, $occupants]) {
            $room = Room::factory()->create(['landlord_id' => $landlord->id, 'capacity' => 4]);
            $this->postJson("/api/rooms/{$room->id}/inquiries", [
                'renter_type' => 'student', 'occupant_arrangement' => $arrangement,
                'requested_spaces' => $occupants, 'desired_start_date' => BusinessTime::date(),
            ])->assertCreated();
        }
    }

    public function test_individual_space_occupant_count_is_separate_from_capacity_spaces(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create([
            'landlord_id' => $landlord->id, 'capacity' => 4,
            'rental_arrangement' => 'individual_space', 'status' => 'available',
        ]);
        Sanctum::actingAs($tenant);
        $payload = [
            'renter_type' => 'student', 'occupant_arrangement' => 'family',
            'occupant_count' => 3, 'requested_spaces' => 1,
            'desired_start_date' => BusinessTime::date(),
        ];

        $response = $this->postJson("/api/rooms/{$room->id}/inquiries", $payload)->assertCreated()
            ->assertJsonPath('data.occupant_count', 3)
            ->assertJsonPath('data.requested_spaces', 1);
        $this->assertDatabaseHas('inquiries', [
            'id' => $response->json('data.id'), 'occupant_count' => 3, 'requested_spaces' => 1,
        ]);

        $anotherTenant = User::factory()->tenant()->create();
        Sanctum::actingAs($anotherTenant);
        $tooManySpaces = Room::factory()->create([
            'landlord_id' => $landlord->id, 'capacity' => 2,
            'rental_arrangement' => 'individual_space', 'status' => 'available',
        ]);
        $this->postJson("/api/rooms/{$tooManySpaces->id}/inquiries", array_replace($payload, ['requested_spaces' => 3]))
            ->assertUnprocessable()->assertJsonValidationErrors('spaces');
    }

    public function test_landlord_approval_rechecks_stored_arrangement_and_occupant_count(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'capacity' => 4]);
        $application = Inquiry::factory()->create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id,
            'occupant_arrangement' => 'family', 'requested_spaces' => 1,
        ]);
        Sanctum::actingAs($landlord);

        $this->postJson("/api/inquiries/{$application->id}/approve", [
            'monthly_rent' => 4000, 'start_date' => BusinessTime::date(),
        ])->assertUnprocessable()->assertJsonValidationErrors('occupant_arrangement');

        $this->assertDatabaseCount('leases', 0);
    }
}

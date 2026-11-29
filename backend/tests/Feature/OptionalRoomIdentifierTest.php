<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OptionalRoomIdentifierTest extends TestCase
{
    use RefreshDatabase;

    public function test_landlord_can_create_multiple_listings_without_unit_identifiers(): void
    {
        Sanctum::actingAs(User::factory()->landlord()->create());

        foreach (['Upstairs room', 'Bed space'] as $title) {
            $this->postJson('/api/rooms', [
                'title' => $title,
                'price' => 4200,
                'location' => 'Sample Street, Malaybalay',
            ])->assertCreated()
                ->assertJsonPath('data.room_number', '');
        }

        $this->assertDatabaseCount('rooms', 2);
        $this->assertDatabaseHas('rooms', ['title' => 'Upstairs room', 'room_number' => null]);
        $this->assertDatabaseHas('rooms', ['title' => 'Bed space', 'room_number' => null]);
    }

    public function test_landlord_can_create_and_edit_named_unit_or_space_identifiers(): void
    {
        $landlord = User::factory()->landlord()->create();
        Sanctum::actingAs($landlord);

        $created = $this->postJson('/api/rooms', [
            'room_number' => 'Bed Space 2',
            'title' => 'Quiet upstairs space',
            'type' => 'Bed Space',
            'price' => 4200,
            'location' => 'Sample Street, Malaybalay',
        ])->assertCreated()->assertJsonPath('data.room_number', 'Bed Space 2');

        $roomId = $created->json('data.id');
        $this->putJson("/api/rooms/{$roomId}", ['room_number' => 'Upstairs Room'])
            ->assertOk()->assertJsonPath('data.room_number', 'Upstairs Room');
        $this->assertDatabaseHas('rooms', ['id' => $roomId, 'room_number' => 'Upstairs Room']);

        $this->putJson("/api/rooms/{$roomId}", ['room_number' => null])
            ->assertOk()->assertJsonPath('data.room_number', '');
        $this->assertDatabaseHas('rooms', ['id' => $roomId, 'room_number' => null]);
    }

    public function test_existing_room_identifier_is_preserved_when_editing_and_duplicate_identifiers_are_rejected(): void
    {
        $landlord = User::factory()->landlord()->create();
        $existing = Room::factory()->create(['landlord_id' => $landlord->id, 'room_number' => 'Unit 101']);
        $other = Room::factory()->create(['landlord_id' => $landlord->id, 'room_number' => 'Unit 102']);
        Sanctum::actingAs($landlord);

        $this->putJson("/api/rooms/{$existing->id}", [
            'room_number' => 'Unit 101',
            'title' => 'Updated listing title',
            'price' => 5000,
            'location' => $existing->location,
        ])->assertOk()->assertJsonPath('data.room_number', 'Unit 101');

        $this->putJson("/api/rooms/{$other->id}", [
            'room_number' => 'Unit 101',
        ])->assertUnprocessable()->assertJsonValidationErrors(['room_number']);

        $this->assertDatabaseHas('rooms', ['id' => $existing->id, 'room_number' => 'Unit 101']);
        $this->assertDatabaseHas('rooms', ['id' => $other->id, 'room_number' => 'Unit 102']);
    }
}

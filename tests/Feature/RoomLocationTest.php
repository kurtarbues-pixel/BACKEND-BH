<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoomLocationTest extends TestCase
{
    use RefreshDatabase;

    private function address(): array
    {
        return [
            'location' => '12 Rizal Street',
            'street_landmark' => '12 Rizal Street',
            'province' => 'Bukidnon',
            'province_code' => '1001300000',
            'province_type' => 'province',
            'city_municipality' => 'City of Malaybalay',
            'city_municipality_code' => '1001312000',
            'barangay' => 'Barangay 1',
            'barangay_code' => '1001312038',
        ];
    }

    public function test_landlord_can_create_a_room_with_structured_location_and_get_formatted_address(): void
    {
        $landlord = User::factory()->landlord()->create();
        Sanctum::actingAs($landlord);

        $this->postJson('/api/rooms', [
            'room_number' => 'LOC-101',
            'title' => 'Room with a selected location',
            'price' => 4500,
            ...$this->address(),
        ])
            ->assertCreated()
            ->assertJsonPath('data.location', '12 Rizal Street, Barangay 1, City of Malaybalay, Bukidnon')
            ->assertJsonPath('data.province_code', '1001300000')
            ->assertJsonPath('data.city_municipality', 'City of Malaybalay')
            ->assertJsonPath('data.barangay', 'Barangay 1');

        $this->assertDatabaseHas('rooms', [
            'room_number' => 'LOC-101',
            'location' => '12 Rizal Street',
            'province' => 'Bukidnon',
            'city_municipality' => 'City of Malaybalay',
            'barangay' => 'Barangay 1',
            'street_landmark' => '12 Rizal Street',
        ]);
    }

    public function test_landlord_can_edit_structured_location_without_affecting_legacy_room_addresses(): void
    {
        $landlord = User::factory()->landlord()->create();
        $room = Room::factory()->create([
            'landlord_id' => $landlord->id,
            'location' => 'Old building, east wing',
        ]);
        Sanctum::actingAs($landlord);

        $this->putJson("/api/rooms/{$room->id}", [
            'room_number' => $room->room_number,
            'title' => $room->title,
            'price' => $room->price,
            ...$this->address(),
        ])
            ->assertOk()
            ->assertJsonPath('data.location', '12 Rizal Street, Barangay 1, City of Malaybalay, Bukidnon');

        $this->assertDatabaseHas('rooms', [
            'id' => $room->id,
            'location' => '12 Rizal Street',
            'province' => 'Bukidnon',
            'barangay' => 'Barangay 1',
        ]);

        $legacy = Room::factory()->create([
            'landlord_id' => $landlord->id,
            'location' => 'Tinago, Natumulan, Tagum, Davao del Norte',
        ]);
        $this->getJson("/api/rooms/{$legacy->id}")
            ->assertOk()
            ->assertJsonPath('data.location', 'Tinago, Natumulan, Tagum, Davao del Norte');
    }

    public function test_new_room_location_requires_a_complete_hierarchy(): void
    {
        Sanctum::actingAs(User::factory()->landlord()->create());

        $this->postJson('/api/rooms', [
            'room_number' => 'LOC-102',
            'title' => 'Incomplete location',
            'price' => 4500,
            'province' => 'Bukidnon',
            'province_code' => '1001300000',
            'street_landmark' => '12 Rizal Street',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['city_municipality', 'barangay']);
    }

    public function test_room_edit_rejects_a_partial_structured_location(): void
    {
        $landlord = User::factory()->landlord()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        Sanctum::actingAs($landlord);

        $this->putJson("/api/rooms/{$room->id}", [
            'province' => 'Bukidnon',
            'province_code' => '1013000000',
            'province_type' => 'province',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['city_municipality', 'barangay', 'street_landmark']);
    }

    public function test_independent_city_is_saved_without_adding_a_false_province_to_display_address(): void
    {
        Sanctum::actingAs(User::factory()->landlord()->create());

        $this->postJson('/api/rooms', [
            'room_number' => 'BAG-101',
            'title' => 'Room in an independent city',
            'price' => 4500,
            'location' => 'Upper Loakan Road',
            'street_landmark' => 'Upper Loakan Road',
            'province' => 'Independent cities / municipalities (no province)',
            'province_code' => null,
            'province_type' => 'independent',
            'city_municipality' => 'City of Baguio',
            'city_municipality_code' => '1430300000',
            'barangay' => 'Apugan-Loakan',
            'barangay_code' => '1430300001',
        ])
            ->assertCreated()
            ->assertJsonPath('data.location', 'Upper Loakan Road, Apugan-Loakan, City of Baguio')
            ->assertJsonPath('data.province_type', 'independent');
    }
}

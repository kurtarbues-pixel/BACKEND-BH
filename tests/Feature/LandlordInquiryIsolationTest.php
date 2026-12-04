<?php

namespace Tests\Feature;

use App\Models\Inquiry;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LandlordInquiryIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_landlord_only_sees_and_can_decide_requests_for_their_own_rooms(): void
    {
        $owner = User::factory()->landlord()->create();
        $otherLandlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $ownRoom = Room::factory()->create(['landlord_id' => $owner->id]);
        $otherRoom = Room::factory()->create(['landlord_id' => $otherLandlord->id]);
        $ownInquiry = Inquiry::factory()->create([
            'room_id' => $ownRoom->id,
            'tenant_id' => $tenant->id,
            'status' => Inquiry::PENDING,
        ]);
        $otherInquiry = Inquiry::factory()->create([
            'room_id' => $otherRoom->id,
            'tenant_id' => $tenant->id,
            'status' => Inquiry::PENDING,
        ]);

        Sanctum::actingAs($owner);

        $this->getJson('/api/inquiries')
            ->assertOk()
            ->assertJsonFragment(['id' => $ownInquiry->id])
            ->assertJsonMissing(['id' => $otherInquiry->id]);

        $this->postJson("/api/inquiries/{$otherInquiry->id}/approve")->assertForbidden();
        $this->postJson("/api/inquiries/{$otherInquiry->id}/reject")->assertForbidden();

        $this->assertSame(Inquiry::PENDING, $otherInquiry->fresh()->status);
        $this->assertSame(Inquiry::PENDING, $ownInquiry->fresh()->status);
    }
}

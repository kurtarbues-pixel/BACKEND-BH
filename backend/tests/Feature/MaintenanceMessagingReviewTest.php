<?php

namespace Tests\Feature;

use App\Models\Lease;
use App\Models\MaintenanceRequest;
use App\Models\Notification;
use App\Models\Room;
use App\Models\RentalReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MaintenanceMessagingReviewTest extends TestCase
{
    use RefreshDatabase;

    private function lease(User $landlord, User $tenant, Room $room, string $status = 'active'): Lease
    {
        return Lease::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'start_date' => now()->subMonth()->toDateString(), 'end_date' => $status === 'ended' ? now()->subDay()->toDateString() : null,
            'monthly_rent' => 4000, 'status' => $status, 'active_room_id' => $status === 'active' ? $room->id : null,
        ]);
    }

    public function test_tenant_submits_maintenance_and_only_property_landlord_can_update_it(): void
    {
        Storage::fake('public');
        $landlord = User::factory()->landlord()->create();
        $otherLandlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = $this->lease($landlord, $tenant, $room);

        Sanctum::actingAs($tenant);
        $response = $this->postJson('/api/maintenance-requests', [
            'lease_id' => $lease->id, 'title' => 'Leaking tap', 'category' => 'plumbing', 'description' => 'Water is leaking under the sink.',
            'photo' => UploadedFile::fake()->createWithContent(
                'leak.png',
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a9ioAAAAASUVORK5CYII=')
            ),
        ])->assertCreated();
        $requestId = $response->json('id');
        $this->assertDatabaseHas('maintenance_requests', ['id' => $requestId, 'status' => 'pending', 'category' => 'plumbing']);
        $this->assertSame(1, Notification::where('user_id', $landlord->id)->where('type', 'maintenance')->count());
        $this->assertSame(1, Notification::where('user_id', $tenant->id)->where('type', 'maintenance')->count());

        Sanctum::actingAs($otherLandlord);
        $this->getJson('/api/maintenance-requests')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson("/api/maintenance-requests/{$requestId}", ['status' => 'in_progress'])->assertNotFound();

        Sanctum::actingAs($landlord);
        $this->patchJson("/api/maintenance-requests/{$requestId}", ['status' => 'in_progress'])->assertOk()->assertJsonPath('status', 'in_progress');
        $this->patchJson("/api/maintenance-requests/{$requestId}", ['status' => 'resolved'])->assertOk()->assertJsonPath('status', 'resolved');
        $this->patchJson("/api/maintenance-requests/{$requestId}", ['status' => 'resolved'])->assertOk()->assertJsonPath('status', 'resolved');
        $this->assertSame(3, Notification::where('user_id', $tenant->id)->where('type', 'maintenance')->count());
        $this->assertSame(1, Notification::where('user_id', $landlord->id)->where('type', 'maintenance')->count());
    }

    public function test_status_update_notifies_only_tenant_associated_with_that_lease(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenantOne = User::factory()->tenant()->create();
        $tenantTwo = User::factory()->tenant()->create();
        $roomOne = Room::factory()->create(['landlord_id' => $landlord->id]);
        $roomTwo = Room::factory()->create(['landlord_id' => $landlord->id]);
        $leaseOne = $this->lease($landlord, $tenantOne, $roomOne);
        $leaseTwo = $this->lease($landlord, $tenantTwo, $roomTwo);

        Sanctum::actingAs($tenantOne);
        $requestOne = $this->postJson('/api/maintenance-requests', [
            'lease_id' => $leaseOne->id, 'title' => 'Tenant one issue', 'description' => 'This issue belongs to tenant one.',
        ])->assertCreated()->json();
        Sanctum::actingAs($tenantTwo);
        $requestTwo = $this->postJson('/api/maintenance-requests', [
            'lease_id' => $leaseTwo->id, 'title' => 'Tenant two issue', 'description' => 'This issue belongs to tenant two.',
        ])->assertCreated()->json();

        $this->assertSame(2, Notification::where('user_id', $landlord->id)->where('type', 'maintenance')->count());

        Sanctum::actingAs($landlord);
        $this->patchJson("/api/maintenance-requests/{$requestOne['id']}", ['status' => 'in_progress'])->assertOk();

        $this->assertSame(2, Notification::where('user_id', $tenantOne->id)->where('type', 'maintenance')->count());
        $this->assertSame(1, Notification::where('user_id', $tenantTwo->id)->where('type', 'maintenance')->count());
        $this->assertSame(2, Notification::where('user_id', $landlord->id)->where('type', 'maintenance')->count());
        $this->assertDatabaseHas('notifications', [
            'user_id' => $tenantOne->id,
            'type' => 'maintenance',
            'body' => 'Tenant one issue is now in progress.',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $tenantTwo->id,
            'body' => 'Tenant one issue is now in progress.',
        ]);

        $this->patchJson("/api/maintenance-requests/{$requestOne['id']}", ['status' => 'in_progress'])->assertOk();
        $this->assertSame(2, Notification::where('user_id', $tenantOne->id)->where('type', 'maintenance')->count());
        $this->assertSame(2, Notification::where('user_id', $landlord->id)->where('type', 'maintenance')->count());
    }

    public function test_tenant_can_replace_and_remove_photo_on_own_pending_request(): void
    {
        Storage::fake('public');
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = $this->lease($landlord, $tenant, $room);
        $oldPath = 'maintenance/'.$lease->id.'/old-proof.jpg';
        Storage::disk('public')->put($oldPath, 'old photo');
        $request = MaintenanceRequest::create([
            'lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'title' => 'Leaking tap', 'description' => 'Water is under the sink.', 'photo_path' => $oldPath,
        ]);

        Sanctum::actingAs($tenant);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a9ioAAAAASUVORK5CYII=');
        $this->post("/api/maintenance-requests/{$request->id}", [
            '_method' => 'PATCH', 'photo' => UploadedFile::fake()->createWithContent('replacement.png', $png),
        ])->assertOk()->assertJsonPath('photo_url', Storage::disk('public')->url(MaintenanceRequest::findOrFail($request->id)->photo_path));

        $replacementPath = MaintenanceRequest::findOrFail($request->id)->photo_path;
        $this->assertNotSame($oldPath, $replacementPath);
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($replacementPath);
        $this->getJson('/api/maintenance-requests')->assertOk()
            ->assertJsonPath('data.0.photo_path', $replacementPath)
            ->assertJsonPath('data.0.photo_url', Storage::disk('public')->url($replacementPath));

        $this->patchJson("/api/maintenance-requests/{$request->id}", ['remove_photo' => true])
            ->assertOk()->assertJsonPath('photo_path', null)->assertJsonPath('photo_url', null);
        Storage::disk('public')->assertMissing($replacementPath);
        $this->getJson('/api/maintenance-requests')->assertOk()->assertJsonPath('data.0.photo_path', null)->assertJsonPath('data.0.photo_url', null);
    }

    public function test_photo_edits_are_private_pending_only_and_validate_uploads(): void
    {
        Storage::fake('public');
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $otherTenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = $this->lease($landlord, $tenant, $room);
        $savedPath = 'maintenance/'.$lease->id.'/evidence.png';
        Storage::disk('public')->put($savedPath, 'evidence');
        $request = MaintenanceRequest::create([
            'lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'title' => 'Broken window', 'description' => 'Window latch is broken.', 'photo_path' => $savedPath,
        ]);

        Sanctum::actingAs($otherTenant);
        $this->patchJson("/api/maintenance-requests/{$request->id}", ['remove_photo' => true])->assertNotFound();

        Sanctum::actingAs($landlord);
        $this->patchJson("/api/maintenance-requests/{$request->id}", ['status' => 'in_progress'])->assertOk();
        Sanctum::actingAs($tenant);
        $this->patchJson("/api/maintenance-requests/{$request->id}", ['remove_photo' => true])->assertUnprocessable();
        $this->post("/api/maintenance-requests/{$request->id}", [
            '_method' => 'PATCH', 'photo' => UploadedFile::fake()->create('not-an-image.txt', 1, 'text/plain'),
        ])->assertUnprocessable();
        $this->post("/api/maintenance-requests/{$request->id}", [
            '_method' => 'PATCH', 'photo' => UploadedFile::fake()->create('too-large.jpg', 4097, 'image/jpeg'),
        ])->assertUnprocessable();

        $this->assertDatabaseHas('maintenance_requests', ['id' => $request->id, 'photo_path' => $savedPath, 'status' => 'in_progress']);
        Storage::disk('public')->assertExists($savedPath);
    }

    public function test_tenant_and_landlord_can_message_only_within_their_lease(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $otherTenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = $this->lease($landlord, $tenant, $room);

        Sanctum::actingAs($tenant);
        $conversation = $this->postJson("/api/leases/{$lease->id}/conversation")->assertOk()->json('conversation.id');
        $this->postJson("/api/conversations/{$conversation}/messages", ['body' => 'Hello, the tap is leaking.'])->assertCreated();
        $this->assertDatabaseHas('notifications', ['user_id' => $landlord->id, 'type' => 'message']);
        $this->assertDatabaseMissing('notifications', ['user_id' => $tenant->id, 'type' => 'message']);

        Sanctum::actingAs($otherTenant);
        $this->getJson("/api/conversations/{$conversation}")->assertNotFound();

        Sanctum::actingAs($landlord);
        $this->getJson('/api/conversations')->assertOk()->assertJsonPath('data.0.unread_count', 1);
        $this->getJson("/api/conversations/{$conversation}")->assertOk()->assertJsonCount(1, 'messages');
        $this->postJson("/api/conversations/{$conversation}/messages", ['body' => 'Thanks, I will send maintenance tomorrow.'])->assertCreated();
        $this->assertDatabaseHas('notifications', ['user_id' => $tenant->id, 'type' => 'message']);
    }

    public function test_landlord_can_choose_room_tenant_and_conversations_remain_lease_scoped(): void
    {
        $landlord = User::factory()->landlord()->create();
        $otherLandlord = User::factory()->landlord()->create();
        $tenantOne = User::factory()->tenant()->create();
        $tenantTwo = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $vacantRoom = Room::factory()->create(['landlord_id' => $landlord->id]);
        $activeLease = $this->lease($landlord, $tenantOne, $room);
        $pastLease = $this->lease($landlord, $tenantTwo, $room, 'ended');

        Sanctum::actingAs($landlord);
        $leaseRows = $this->getJson('/api/leases')->assertOk()->json('data');
        $this->assertCount(2, $leaseRows);
        $this->assertNotContains($vacantRoom->id, collect($leaseRows)->pluck('room.id')->all());

        $firstResponse = $this->postJson("/api/leases/{$activeLease->id}/conversation")->assertOk();
        $activeConversationId = $firstResponse->json('conversation.id');
        $this->assertSame($tenantOne->id, $firstResponse->json('conversation.tenant_id'));
        $this->assertSame($activeConversationId, $this->postJson("/api/leases/{$activeLease->id}/conversation")->assertOk()->json('conversation.id'));

        $pastResponse = $this->postJson("/api/leases/{$pastLease->id}/conversation")->assertOk();
        $pastConversationId = $pastResponse->json('conversation.id');
        $this->assertNotSame($activeConversationId, $pastConversationId);
        $this->assertSame($tenantTwo->id, $pastResponse->json('conversation.tenant_id'));
        $this->getJson('/api/conversations')->assertOk()->assertJsonCount(2, 'data');

        Sanctum::actingAs($tenantTwo);
        $this->getJson("/api/conversations/{$activeConversationId}")->assertNotFound();
        $this->getJson("/api/conversations/{$pastConversationId}")->assertOk();

        Sanctum::actingAs($otherLandlord);
        $this->postJson("/api/leases/{$activeLease->id}/conversation")->assertNotFound();
        $this->getJson("/api/conversations/{$activeConversationId}")->assertNotFound();
    }

    public function test_completed_four_day_rental_publishes_immediately_and_duplicate_review_is_blocked(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'available']);
        $lease = $this->lease($landlord, $tenant, $room, 'ended');
        $lease->update(['start_date' => now()->subDays(4)->toDateString()]);

        Sanctum::actingAs($tenant);
        $response = $this->postJson("/api/leases/{$lease->id}/reviews", ['rating' => 5, 'review' => 'The room was clean and the landlord was helpful.'])
            ->assertCreated()->assertJsonPath('status', 'published');
        $this->postJson("/api/leases/{$lease->id}/reviews", ['rating' => 4, 'review' => 'Another review for the same rental.'])->assertUnprocessable();
        $this->getJson("/api/rooms/{$room->id}/reviews")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $response->json('id'));
        $this->getJson('/api/rooms')->assertOk()->assertJsonFragment(['average_rating' => '5.0', 'review_count' => 1]);
    }

    public function test_room_rating_uses_only_its_published_reviews_for_completed_leases(): void
    {
        $landlord = User::factory()->landlord()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $ratings = [1, 2, 3, 4, 5];

        foreach ($ratings as $rating) {
            $tenant = User::factory()->tenant()->create();
            $lease = $this->lease($landlord, $tenant, $room, 'ended');
            Sanctum::actingAs($tenant);
            $this->postJson("/api/leases/{$lease->id}/reviews", [
                'rating' => $rating,
                'review' => "Verified rental feedback with rating {$rating}.",
            ])->assertCreated()->assertJsonPath('status', 'published')->assertJsonPath('rating', $rating);
        }

        $hiddenTenant = User::factory()->tenant()->create();
        $hiddenLease = $this->lease($landlord, $hiddenTenant, $room, 'ended');
        RentalReview::create([
            'lease_id' => $hiddenLease->id, 'room_id' => $room->id, 'tenant_id' => $hiddenTenant->id,
            'rating' => 1, 'review' => 'A hidden review does not affect the public average.', 'status' => 'hidden',
        ]);

        $otherRoom = Room::factory()->create(['landlord_id' => $landlord->id]);
        $otherTenant = User::factory()->tenant()->create();
        $otherLease = $this->lease($landlord, $otherTenant, $otherRoom, 'ended');
        Sanctum::actingAs($otherTenant);
        $this->postJson("/api/leases/{$otherLease->id}/reviews", ['rating' => 1, 'review' => 'This review belongs to another listing.'])->assertCreated();

        Sanctum::actingAs($landlord);
        $this->getJson("/api/rooms/{$room->id}/reviews")->assertOk()->assertJsonCount(5, 'data');
        $roomRows = collect($this->getJson('/api/rooms')->assertOk()->json('data'));
        $publicRoom = $roomRows->firstWhere('id', $room->id);
        $this->assertSame('3.0', $publicRoom['average_rating']);
        $this->assertSame(5, $publicRoom['review_count']);
        $this->getJson("/api/rooms/{$otherRoom->id}/reviews")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_tenant_can_review_after_lease_is_ended_without_an_inspection(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = $this->lease($landlord, $tenant, $room, 'active');
        $lease->update(['start_date' => now()->subYears(2)->toDateString()]);

        Sanctum::actingAs($landlord);
        $this->postJson("/api/leases/{$lease->id}/end")->assertOk()->assertJsonPath('lease.status', 'ended');
        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$lease->id}/reviews", ['rating' => 4, 'review' => 'A comfortable long term stay.'])
            ->assertCreated()->assertJsonPath('status', 'published');
    }

    public function test_active_lease_and_another_tenants_lease_cannot_be_reviewed(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $otherTenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $activeLease = $this->lease($landlord, $tenant, $room, 'active');
        $endedLease = $this->lease($landlord, $otherTenant, Room::factory()->create(['landlord_id' => $landlord->id]), 'ended');

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$activeLease->id}/reviews", ['rating' => 5, 'review' => 'I am trying to review early.'])
            ->assertUnprocessable()->assertJsonValidationErrors('lease');
        $this->postJson("/api/leases/{$endedLease->id}/reviews", ['rating' => 5, 'review' => 'This is not my completed rental.'])
            ->assertNotFound();
        $this->assertDatabaseCount('rental_reviews', 0);
    }

    public function test_review_reports_are_admin_resolved_and_landlords_cannot_moderate_reviews(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $reporter = User::factory()->tenant()->create();
        $admin = User::factory()->admin()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = $this->lease($landlord, $tenant, $room, 'ended');

        Sanctum::actingAs($tenant);
        $review = $this->postJson("/api/leases/{$lease->id}/reviews", ['rating' => 5, 'review' => 'The room was clean and comfortable.'])
            ->assertCreated()->assertJsonPath('status', 'published')->json();
        $this->postJson("/api/reviews/{$review['id']}/reports", ['reason' => 'spam'])->assertUnprocessable();

        Sanctum::actingAs($landlord);
        $report = $this->postJson("/api/reviews/{$review['id']}/reports", ['reason' => 'false_information', 'details' => 'Please investigate this statement.'])
            ->assertCreated()->json('report');
        $this->postJson("/api/reviews/{$review['id']}/reports", ['reason' => 'other'])->assertUnprocessable();
        $this->patchJson("/api/admin/reviews/{$review['id']}", ['status' => 'hidden'])->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/reviews')->assertOk()
            ->assertJsonFragment(['reason' => 'false_information'])
            ->assertJsonPath('data.0.reports_count', 1);
        $this->patchJson("/api/admin/review-reports/{$report['id']}", ['resolution' => 'dismiss'])
            ->assertOk()->assertJsonPath('status', 'resolved');
        $this->getJson("/api/rooms/{$room->id}/reviews")->assertOk()->assertJsonCount(1, 'data');

        Sanctum::actingAs($reporter);
        $secondReport = $this->postJson("/api/reviews/{$review['id']}/reports", ['reason' => 'abusive'])->assertCreated()->json('report');
        Sanctum::actingAs($admin);
        $this->patchJson("/api/admin/review-reports/{$secondReport['id']}", ['resolution' => 'hide_review'])
            ->assertOk()->assertJsonPath('resolution', 'hide_review');
        $this->getJson("/api/rooms/{$room->id}/reviews")->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('rental_reviews', ['id' => $review['id'], 'status' => 'hidden']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'review.reported']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'review.hidden']);
    }
}

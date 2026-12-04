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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

    public function test_repeat_rentals_reuse_the_same_room_conversation_and_keep_history(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $firstLease = $this->lease($landlord, $tenant, $room, 'ended');
        $secondLease = $this->lease($landlord, $tenant, $room);
        $otherRoomLease = $this->lease($landlord, $tenant, Room::factory()->create(['landlord_id' => $landlord->id]), 'ended');

        Sanctum::actingAs($tenant);
        $conversationId = $this->postJson("/api/leases/{$firstLease->id}/conversation")->assertOk()->json('conversation.id');
        $this->postJson("/api/conversations/{$conversationId}/messages", ['body' => 'Keeping our previous discussion.'])->assertCreated();
        $this->assertSame($conversationId, $this->postJson("/api/leases/{$secondLease->id}/conversation")->assertOk()->json('conversation.id'));
        $otherRoomConversation = $this->postJson("/api/leases/{$otherRoomLease->id}/conversation")->assertOk()->json('conversation.id');
        $this->assertNotSame($conversationId, $otherRoomConversation);
        $this->assertDatabaseCount('lease_conversations', 2);
        $this->getJson("/api/conversations/{$conversationId}")->assertOk()->assertJsonCount(1, 'messages');
    }

    public function test_users_can_edit_and_soft_delete_only_their_own_messages(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $lease = $this->lease($landlord, $tenant, $room);

        Sanctum::actingAs($tenant);
        $conversationId = $this->postJson("/api/leases/{$lease->id}/conversation")->assertOk()->json('conversation.id');
        $messageId = $this->postJson("/api/conversations/{$conversationId}/messages", ['body' => 'Original text'])->assertCreated()->json('id');
        $this->patchJson("/api/conversations/{$conversationId}/messages/{$messageId}", ['body' => 'Updated text'])
            ->assertOk()->assertJsonPath('body', 'Updated text')->assertJsonStructure(['edited_at']);

        Sanctum::actingAs($landlord);
        $this->patchJson("/api/conversations/{$conversationId}/messages/{$messageId}", ['body' => 'Unauthorized edit'])->assertForbidden();
        $this->deleteJson("/api/conversations/{$conversationId}/messages/{$messageId}")->assertForbidden();

        Sanctum::actingAs($tenant);
        $this->deleteJson("/api/conversations/{$conversationId}/messages/{$messageId}")->assertOk()->assertJsonPath('body', 'This message was deleted.');
        $this->assertDatabaseHas('conversation_messages', [
            'id' => $messageId, 'conversation_id' => $conversationId,
            'body' => 'This message was deleted.',
        ]);
        $this->assertNotNull(\App\Models\ConversationMessage::findOrFail($messageId)->deleted_at);
    }

    public function test_conversation_migration_consolidates_without_deleting_records_or_losing_message_state(): void
    {
        // Recreate the original MySQL index layout after a prior partial run:
        // the lease foreign key is backed only by the legacy unique index.
        Schema::table('lease_conversations', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->dropIndex('lease_conversations_lease_id_index');
            $table->unique('lease_id', 'lease_conversations_lease_id_unique');
        });

        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $otherTenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);
        $otherRoom = Room::factory()->create(['landlord_id' => $landlord->id]);
        $firstLease = $this->lease($landlord, $tenant, $room, 'ended');
        $repeatLease = $this->lease($landlord, $tenant, $room, 'ended');
        $unrelatedLease = $this->lease($landlord, $otherTenant, $otherRoom, 'ended');

        // room_id is nullable during a partially applied migration; the old
        // lease unique key still permits a separate row for each rental.
        $canonicalId = DB::table('lease_conversations')->insertGetId([
            'lease_id' => $firstLease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'room_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $duplicateId = DB::table('lease_conversations')->insertGetId([
            'lease_id' => $repeatLease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'room_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $unrelatedId = DB::table('lease_conversations')->insertGetId([
            'lease_id' => $unrelatedLease->id, 'tenant_id' => $otherTenant->id, 'landlord_id' => $landlord->id,
            'room_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $created = now()->subMinutes(4)->startOfSecond();
        $readAt = now()->subMinutes(2)->startOfSecond();
        $firstMessageId = DB::table('conversation_messages')->insertGetId([
            'conversation_id' => $canonicalId, 'sender_id' => $tenant->id, 'body' => 'Original message',
            'read_at' => null, 'created_at' => $created, 'updated_at' => $created,
        ]);
        $secondMessageId = DB::table('conversation_messages')->insertGetId([
            'conversation_id' => $duplicateId, 'sender_id' => $landlord->id, 'body' => 'Read reply',
            'read_at' => $readAt, 'created_at' => $readAt, 'updated_at' => $readAt,
        ]);
        $notification = Notification::create([
            'user_id' => $tenant->id, 'type' => 'message', 'title' => 'New message',
            'body' => 'A reply arrived.', 'data' => ['conversation_id' => $duplicateId],
        ]);

        $migration = require database_path('migrations/2026_12_03_000001_consolidate_room_conversations_and_add_message_editing.php');
        $migration->up();
        $migration->up(); // Re-running after a partially applied attempt is safe.

        $this->assertDatabaseCount('lease_conversations', 3);
        $this->assertDatabaseCount('conversation_messages', 2);
        $this->assertDatabaseHas('lease_conversations', ['id' => $canonicalId, 'lease_id' => $firstLease->id, 'room_id' => $room->id, 'merged_into_id' => null]);
        $this->assertDatabaseHas('lease_conversations', ['id' => $duplicateId, 'lease_id' => $repeatLease->id, 'room_id' => null, 'merged_into_id' => $canonicalId]);
        $this->assertDatabaseHas('lease_conversations', ['id' => $unrelatedId, 'room_id' => $otherRoom->id, 'merged_into_id' => null]);
        $this->assertDatabaseHas('conversation_messages', [
            'id' => $firstMessageId, 'conversation_id' => $canonicalId, 'sender_id' => $tenant->id,
            'body' => 'Original message', 'read_at' => null, 'created_at' => $created,
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'id' => $secondMessageId, 'conversation_id' => $canonicalId, 'sender_id' => $landlord->id,
            'body' => 'Read reply', 'read_at' => $readAt, 'created_at' => $readAt,
        ]);
        $this->assertSame($canonicalId, (int) data_get($notification->fresh()->data, 'conversation_id'));
        $this->assertTrue(Schema::hasIndex('lease_conversations', ['landlord_id', 'tenant_id', 'room_id'], 'unique'));
        $this->assertFalse(Schema::hasIndex('lease_conversations', ['lease_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('lease_conversations', 'lease_conversations_lease_id_index'));
        $this->assertTrue(collect(Schema::getForeignKeys('lease_conversations'))->contains(fn (array $key) => ($key['columns'] ?? []) === ['lease_id'] && ($key['foreign_table'] ?? null) === 'leases'));
        $this->assertTrue(Schema::hasColumn('conversation_messages', 'deleted_at'));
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
        $publishedReviews = $this->getJson("/api/rooms/{$room->id}/reviews")->assertOk()->assertJsonCount(5, 'data');
        $publishedRatings = collect($publishedReviews->json('data'))
            ->pluck('rating')
            ->map(fn ($rating) => (int) $rating)
            ->sort()
            ->values()
            ->all();
        $this->assertSame($ratings, $publishedRatings);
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

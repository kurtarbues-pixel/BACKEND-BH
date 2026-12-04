<?php

namespace Tests\Feature;

use App\Models\Lease;
use App\Models\LeaveRequest;
use App\Models\Notification;
use App\Models\Room;
use App\Models\User;
use App\Services\LeaseLifecycleService;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveRequestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_and_landlord_leave_request_lists_load_when_empty(): void
    {
        $tenant = User::factory()->tenant()->create();
        $landlord = User::factory()->landlord()->create();

        Sanctum::actingAs($tenant);
        $this->getJson('/api/leave-requests')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($landlord);
        $this->getJson('/api/leave-requests')->assertOk()->assertJsonCount(0, 'data');
    }

    private function lease(User $tenant, User $landlord, Room $room, ?string $end = null): Lease
    {
        return Lease::create([
            'tenant_id' => $tenant->id,
            'landlord_id' => $landlord->id,
            'room_id' => $room->id,
            'active_room_id' => $room->id,
            'status' => 'active',
            'agreement_status' => 'accepted',
            'monthly_rent' => 4500,
            'start_date' => BusinessTime::date(),
            'end_date' => $end ?? BusinessTime::today()->addMonths(3)->toDateString(),
        ]);
    }

    public function test_tenant_can_submit_notice_and_only_the_responsible_landlord_is_notified(): void
    {
        $landlord = User::factory()->landlord()->create();
        $otherLandlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $end = BusinessTime::today()->addMonths(2)->toDateString();
        $lease = $this->lease($tenant, $landlord, $room, $end);

        Sanctum::actingAs($tenant);
        $this->postJson("/api/leases/{$lease->id}/leave-requests", [
            'request_type' => 'end_of_lease', 'requested_move_out_date' => $end,
            'reason' => 'Moving closer to school',
        ])->assertCreated()->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('leave_requests', ['lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'status' => 'pending']);
        $this->assertSame(1, Notification::where('user_id', $landlord->id)->where('type', 'leave_request.submitted')->count());
        $this->assertSame(0, Notification::where('user_id', $otherLandlord->id)->count());
        $this->assertSame(0, Notification::where('user_id', $tenant->id)->count());
        $this->assertSame('active', $lease->fresh()->status);
        $this->assertSame('occupied', $room->fresh()->status);
        Sanctum::actingAs($landlord);
        $this->getJson("/api/rooms/{$room->id}/availability-calendar?start_date={$end}&end_date={$end}")
            ->assertOk()->assertJsonPath('days.0.available', false)->assertJsonPath('days.0.leave_request.status', 'pending');
    }

    public function test_dates_and_duplicate_open_requests_are_validated(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $end = BusinessTime::today()->addMonths(2)->toDateString();
        $lease = $this->lease($tenant, $landlord, $room, $end);
        Sanctum::actingAs($tenant);

        $this->postJson("/api/leases/{$lease->id}/leave-requests", ['request_type' => 'early_termination', 'requested_move_out_date' => $end])->assertUnprocessable();
        $this->postJson("/api/leases/{$lease->id}/leave-requests", ['request_type' => 'end_of_lease', 'requested_move_out_date' => BusinessTime::today()->addMonth()->toDateString()])->assertUnprocessable();
        $this->postJson("/api/leases/{$lease->id}/leave-requests", ['request_type' => 'early_termination', 'requested_move_out_date' => BusinessTime::today()->addMonth()->toDateString()])->assertCreated();
        $this->postJson("/api/leases/{$lease->id}/leave-requests", ['request_type' => 'early_termination', 'requested_move_out_date' => BusinessTime::today()->addDays(20)->toDateString()])->assertUnprocessable();
    }

    public function test_tenant_and_landlord_cannot_access_another_parties_requests(): void
    {
        $landlord = User::factory()->landlord()->create();
        $otherLandlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $otherTenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $lease = $this->lease($tenant, $landlord, $room);
        $leave = LeaveRequest::create([
            'lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'request_type' => 'early_termination', 'requested_move_out_date' => BusinessTime::today()->addMonth()->toDateString(), 'status' => 'pending',
        ]);

        Sanctum::actingAs($otherTenant);
        $this->patchJson("/api/leave-requests/{$leave->id}/cancel")->assertNotFound();
        Sanctum::actingAs($otherLandlord);
        $this->getJson('/api/leave-requests')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson("/api/leave-requests/{$leave->id}/respond", ['status' => 'approved', 'agreed_move_out_date' => $leave->requested_move_out_date])->assertNotFound();
        Sanctum::actingAs($otherTenant);
        $this->getJson('/api/leave-requests')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_landlord_must_explain_rejection_and_approval_does_not_end_lease(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $lease = $this->lease($tenant, $landlord, $room);
        $leave = LeaveRequest::create([
            'lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'request_type' => 'early_termination', 'requested_move_out_date' => BusinessTime::today()->addMonth()->toDateString(), 'status' => 'pending',
        ]);
        Sanctum::actingAs($landlord);
        $this->patchJson("/api/leave-requests/{$leave->id}/respond", ['status' => 'rejected'])->assertUnprocessable();
        $this->patchJson("/api/leave-requests/{$leave->id}/respond", ['status' => 'approved', 'agreed_move_out_date' => $leave->requested_move_out_date->toDateString()])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame('active', $lease->fresh()->status);
        $this->assertSame('occupied', $room->fresh()->status);
        $this->assertSame(1, Notification::where('user_id', $tenant->id)->where('type', 'leave_request.approved')->count());
        $this->patchJson("/api/leave-requests/{$leave->id}/respond", ['status' => 'approved', 'agreed_move_out_date' => $leave->requested_move_out_date->toDateString()])->assertUnprocessable();
        $this->assertSame(1, Notification::where('user_id', $tenant->id)->where('type', 'leave_request.approved')->count());
        Sanctum::actingAs($tenant);
        $this->patchJson("/api/leave-requests/{$leave->id}/cancel")->assertUnprocessable();
    }

    public function test_tenant_can_cancel_only_pending_request_and_notifies_landlord(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $lease = $this->lease($tenant, $landlord, $room);
        $leave = LeaveRequest::create([
            'lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'request_type' => 'early_termination', 'requested_move_out_date' => BusinessTime::today()->addMonth()->toDateString(), 'status' => 'pending',
        ]);
        Sanctum::actingAs($tenant);
        $this->patchJson("/api/leave-requests/{$leave->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(1, Notification::where('user_id', $landlord->id)->where('type', 'leave_request.cancelled')->count());
    }

    public function test_landlord_can_reject_with_explanation_and_only_notifies_the_tenant(): void
    {
        $landlord = User::factory()->landlord()->create();
        $unrelatedLandlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $lease = $this->lease($tenant, $landlord, $room);
        $leave = LeaveRequest::create([
            'lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'request_type' => 'early_termination', 'requested_move_out_date' => BusinessTime::today()->addMonth()->toDateString(), 'status' => 'pending',
        ]);
        Sanctum::actingAs($landlord);
        $this->patchJson("/api/leave-requests/{$leave->id}/respond", [
            'status' => 'rejected', 'landlord_response' => 'Please discuss the lease terms with me first.',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(1, Notification::where('user_id', $tenant->id)->where('type', 'leave_request.rejected')->count());
        $this->assertSame(0, Notification::where('user_id', $unrelatedLandlord->id)->count());
        $this->assertSame('active', $lease->fresh()->status);
    }

    public function test_approved_move_out_date_is_added_to_calendar_without_releasing_the_room(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $lease = $this->lease($tenant, $landlord, $room);
        $date = BusinessTime::today()->addMonth()->toDateString();
        $leave = LeaveRequest::create([
            'lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'request_type' => 'early_termination', 'requested_move_out_date' => $date, 'agreed_move_out_date' => $date, 'status' => 'approved',
        ]);
        Sanctum::actingAs($landlord);
        $this->getJson("/api/rooms/{$room->id}/availability-calendar?start_date={$date}&end_date={$date}")
            ->assertOk()->assertJsonPath('days.0.available', false)->assertJsonPath('days.0.occupancy_status', 'upcoming')
            ->assertJsonPath('days.0.leave_request.id', $leave->id)->assertJsonPath('days.0.leave_request.status', 'approved');
        Sanctum::actingAs($tenant);
        $this->getJson("/api/rooms/{$room->id}/availability-calendar?start_date={$date}&end_date={$date}")
            ->assertForbidden();
        $this->assertSame('active', $lease->fresh()->status);
        $this->assertSame('occupied', $room->fresh()->status);
    }

    public function test_lease_cannot_be_ended_before_an_approved_agreed_date_and_completes_afterward(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id, 'status' => 'occupied']);
        $lease = $this->lease($tenant, $landlord, $room);
        $date = BusinessTime::today()->addDays(2)->toDateString();
        $leave = LeaveRequest::create([
            'lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'request_type' => 'early_termination', 'requested_move_out_date' => $date, 'agreed_move_out_date' => $date, 'status' => 'approved',
        ]);
        try { app(LeaseLifecycleService::class)->end($lease); $this->fail('Expected agreed date guard.'); }
        catch (\Illuminate\Validation\ValidationException) { $this->assertSame('active', $lease->fresh()->status); }
        $this->travelTo(BusinessTime::today()->addDays(2)->startOfDay());
        app(LeaseLifecycleService::class)->end($lease->fresh());
        $this->assertSame('completed', $leave->fresh()->status);
        $this->assertSame('ended', $lease->fresh()->status);
        $this->assertSame('available', $room->fresh()->status);
        $this->assertSame(1, Notification::where('user_id', $tenant->id)->where('type', 'leave_request.completed')->count());
    }
}

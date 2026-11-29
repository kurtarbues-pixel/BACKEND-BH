<?php

namespace Tests\Feature;

use App\Models\Lease;
use App\Models\Room;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoomAvailabilityCalendarTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_marks_only_the_active_lease_date_range_as_occupied(): void
    {
        [$landlord, $tenant, $room] = $this->makeRental();
        $today = BusinessTime::today();
        Sanctum::actingAs($landlord);
        $start = $today->subDay()->toDateString();
        $end = $today->addDay()->toDateString();
        $lease = $this->makeLease($landlord, $tenant, $room, $start, $end, 'active');

        Sanctum::actingAs($landlord);
        $response = $this->calendar($room, $today->toDateString(), $today->addDays(3)->toDateString())->assertOk();

        $response->assertJsonPath('days.0.event', 'occupied')
            ->assertJsonPath('days.0.available', false)
            ->assertJsonPath('days.0.room_id', $room->id)
            ->assertJsonPath('days.0.room_number', $room->room_number)
            ->assertJsonPath('days.1.event', 'upcoming')
            ->assertJsonPath('days.1.available', false)
            ->assertJsonPath('days.3.event', 'available')
            ->assertJsonPath('days.3.available', true);
        $this->assertSame('active', $lease->fresh()->status);
        $this->assertSame($end, $lease->fresh()->end_date->toDateString());
    }

    public function test_calendar_marks_upcoming_active_lease_dates_without_changing_lease(): void
    {
        [$landlord, $tenant, $room] = $this->makeRental();
        $today = BusinessTime::today();
        Sanctum::actingAs($landlord);
        $start = $today->addDays(2)->toDateString();
        $end = $today->addDays(4)->toDateString();
        $lease = $this->makeLease($landlord, $tenant, $room, $start, $end, 'active');

        Sanctum::actingAs($landlord);
        $response = $this->calendar($room, $today->toDateString(), $today->addDays(5)->toDateString())->assertOk();
        $response->assertJsonPath('days.0.event', 'lease-hold')
            ->assertJsonPath('days.2.event', 'upcoming')
            ->assertJsonPath('days.4.event', 'upcoming')
            ->assertJsonPath('days.5.event', 'available')
            ->assertJsonPath('days.5.available', true);
        $this->assertSame('active', $lease->fresh()->status);
        $this->assertSame($start, $lease->fresh()->start_date->toDateString());
    }

    public function test_expired_ended_and_voided_lease_records_do_not_mark_future_dates_occupied(): void
    {
        [$landlord, $tenant, $room] = $this->makeRental();
        $today = BusinessTime::today();
        Sanctum::actingAs($landlord);
        $pastStart = $today->subDays(8)->toDateString();
        $pastEnd = $today->subDays(2)->toDateString();
        $this->makeLease($landlord, $tenant, $room, $pastStart, $pastEnd, 'ended');
        $response = $this->calendar($room, $today->toDateString(), $today->addDays(1)->toDateString())->assertOk();
        $response->assertJsonPath('days.0.event', 'available')->assertJsonPath('days.0.available', true);

        $room->update(['status' => 'available']);
        Lease::query()->where('room_id', $room->id)->delete();
        $this->makeLease($landlord, $tenant, $room, $pastStart, $pastEnd, 'voided');
        $response = $this->calendar($room, $today->toDateString(), $today->addDays(1)->toDateString())->assertOk();
        $response->assertJsonPath('days.0.event', 'available')->assertJsonPath('days.0.available', true);
    }

    public function test_calendar_is_scoped_to_the_room_owner(): void
    {
        [$landlord, , $room] = $this->makeRental();
        Sanctum::actingAs(User::factory()->landlord()->create());

        $this->calendar($room, BusinessTime::date(), BusinessTime::today()->addDay()->toDateString())->assertForbidden();
    }

    private function makeRental(): array
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->tenant()->create();
        $room = Room::factory()->create(['landlord_id' => $landlord->id]);

        return [$landlord, $tenant, $room];
    }

    private function makeLease(User $landlord, User $tenant, Room $room, string $start, string $end, string $status): Lease
    {
        return Lease::create([
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'landlord_id' => $landlord->id,
            'start_date' => $start,
            'end_date' => $end,
            'monthly_rent' => 4200,
            'status' => $status,
            'active_room_id' => $status === 'active' ? $room->id : null,
        ]);
    }

    private function calendar(Room $room, string $start, string $end)
    {
        return $this->getJson("/api/rooms/{$room->id}/availability-calendar?start_date={$start}&end_date={$end}");
    }
}

<?php

namespace App\Services;

use App\Models\Inquiry;
use App\Models\Lease;
use App\Models\LeaveRequest;
use App\Models\Room;
use App\Models\RoomAvailabilityBlock;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Centralized date-aware room capacity and availability rules. */
class RoomAvailabilityService
{
    public function assertAvailable(
        Room $room,
        string $startDate,
        ?string $endDate = null,
        ?int $exceptInquiryId = null,
        ?int $exceptLeaseId = null,
        int $spaces = 1,
    ): void {
        $endDate ??= '9999-12-31';
        if ($room->status === 'maintenance') {
            throw ValidationException::withMessages(['dates' => 'This room is under maintenance.']);
        }
        if (! in_array($room->status, ['available', 'reserved', 'occupied'], true)) {
            throw ValidationException::withMessages(['dates' => 'This room is not currently available.']);
        }
        if ($spaces < 1) {
            throw ValidationException::withMessages(['spaces' => 'At least one space must be reserved.']);
        }

        $blocked = RoomAvailabilityBlock::query()->where('room_id', $room->id)
            ->whereDate('start_date', '<=', $endDate)->whereDate('end_date', '>=', $startDate)->exists();
        if ($blocked) {
            throw ValidationException::withMessages(['dates' => 'The requested dates overlap with landlord-blocked availability.']);
        }

        $leases = Lease::query()->where('room_id', $room->id)->whereIn('status', ['active', 'draft'])
            ->when($exceptLeaseId, fn ($query) => $query->where('id', '!=', $exceptLeaseId))
            ->whereDate('start_date', '<=', $endDate)
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $startDate))
            ->get(['id', 'start_date', 'end_date', 'status', 'reserved_spaces']);

        $offers = Inquiry::query()->where('room_id', $room->id)->where('status', Inquiry::APPROVED)
            ->where('offer_expires_at', '>', now())
            ->when($exceptInquiryId, fn ($query) => $query->where('id', '!=', $exceptInquiryId))
            // Application approval creates a draft lease. Do not count that offer twice.
            ->whereDoesntHave('lease')
            ->where(fn ($query) => $query->whereNull('desired_start_date')->orWhereDate('desired_start_date', '<=', $endDate))
            ->where(fn ($query) => $query->whereNull('desired_end_date')->orWhereDate('desired_end_date', '>=', $startDate))
            ->get(['id', 'desired_start_date', 'desired_end_date', 'requested_spaces']);

        $capacity = max(1, (int) ($room->capacity ?: 1));
        $recordedCapacity = $room->capacity ? (int) $room->capacity : null;
        if (($room->rental_arrangement ?? 'entire_room') === 'individual_space' && $spaces > $capacity) {
            throw ValidationException::withMessages(['spaces' => "The requested number of spaces exceeds this room's capacity of {$capacity}."]);
        }
        if (($room->rental_arrangement ?? 'entire_room') === 'entire_room' && $recordedCapacity !== null && $spaces > $recordedCapacity) {
            throw ValidationException::withMessages(['spaces' => "The requested number of occupants exceeds this room's capacity of {$recordedCapacity}."]);
        }
        if (($room->rental_arrangement ?? 'entire_room') === 'entire_room') {
            if ($leases->isNotEmpty() || $offers->isNotEmpty()) {
                throw ValidationException::withMessages(['dates' => 'This entire-room listing is already occupied or reserved for the requested dates.']);
            }
            return;
        }

        $commitments = [];
        foreach ($leases as $lease) {
            $commitments[] = [
                'start' => $lease->start_date->toDateString(),
                'end' => $lease->end_date?->toDateString(),
                'spaces' => max(1, (int) ($lease->reserved_spaces ?: 1)),
            ];
        }
        foreach ($offers as $offer) {
            $commitments[] = [
                'start' => $offer->desired_start_date?->toDateString() ?? BusinessTime::date(),
                'end' => $offer->desired_end_date?->toDateString(),
                'spaces' => max(1, (int) ($offer->requested_spaces ?: 1)),
            ];
        }

        $candidate = ['start' => $startDate, 'end' => $endDate, 'spaces' => $spaces];
        $all = [...$commitments, $candidate];
        $points = [];
        foreach ($all as $commitment) {
            $points[] = $commitment['start'];
            if ($commitment['end'] && $commitment['end'] < '9999-12-31') {
                $points[] = CarbonImmutable::parse($commitment['end'])->addDay()->toDateString();
            }
        }

        foreach (array_unique($points) as $point) {
            if ($point < $startDate || $point > $endDate) continue;
            $used = collect($commitments)->sum(function (array $commitment) use ($point) {
                return $commitment['start'] <= $point && (! $commitment['end'] || $commitment['end'] >= $point)
                    ? $commitment['spaces'] : 0;
            });
            if ($used + $spaces > $capacity) {
                throw ValidationException::withMessages(['spaces' => "Only ".max(0, $capacity - $used)." space(s) remain available for the requested dates."]);
            }
        }
    }

    /** Counts current occupants and upcoming/draft reservations for listing summaries. */
    public function capacitySummary(Room $room): array
    {
        $capacity = max(1, (int) ($room->capacity ?: 1));
        $today = BusinessTime::date();
        $leases = Lease::query()->where('room_id', $room->id)->whereIn('status', ['active', 'draft'])
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $today))
            ->get(['id', 'start_date', 'end_date', 'status', 'reserved_spaces']);
        $occupied = $leases->filter(fn (Lease $lease) => $lease->status === 'active'
            && $lease->start_date->toDateString() <= $today
            && (! $lease->end_date || $lease->end_date->toDateString() >= $today))
            ->sum(fn (Lease $lease) => max(1, (int) ($lease->reserved_spaces ?: 1)));
        $reserved = $leases->filter(fn (Lease $lease) => $lease->status === 'draft'
            || $lease->start_date->toDateString() > $today)
            ->sum(fn (Lease $lease) => max(1, (int) ($lease->reserved_spaces ?: 1)));
        $unleasedOffers = Inquiry::query()->where('room_id', $room->id)->where('status', Inquiry::APPROVED)
            ->where('offer_expires_at', '>', now())->whereDoesntHave('lease')
            ->get(['id', 'requested_spaces']);
        $reserved += $unleasedOffers->sum(fn (Inquiry $inquiry) => max(1, (int) ($inquiry->requested_spaces ?: 1)));
        $occupied = (int) $occupied;
        $reserved = (int) $reserved;
        $available = max(0, $capacity - $occupied - $reserved);

        return [
            'maximum_capacity' => (int) ($room->capacity ?: 0),
            'occupied_spaces' => $occupied,
            'reserved_spaces' => $reserved,
            'available_spaces' => ($room->rental_arrangement ?? 'entire_room') === 'entire_room'
                ? ($occupied + $reserved > 0 ? 0 : $capacity)
                : $available,
        ];
    }

    public function refreshRoomStatus(Room $room): void
    {
        if ($room->status === 'maintenance') return;
        $summary = $this->capacitySummary($room);
        $status = $summary['available_spaces'] === 0
            ? (($summary['occupied_spaces'] > 0) ? 'occupied' : 'reserved')
            : 'available';
        if ($room->status !== $status) $room->update(['status' => $status]);
    }

    public function assertCapacityContainsExistingCommitments(Room $room, int $capacity): void
    {
        $leases = Lease::query()->where('room_id', $room->id)->whereIn('status', ['active', 'draft'])
            ->get(['start_date', 'end_date', 'reserved_spaces']);
        $offers = Inquiry::query()->where('room_id', $room->id)->where('status', Inquiry::APPROVED)
            ->where('offer_expires_at', '>', now())->whereDoesntHave('lease')
            ->get(['desired_start_date', 'desired_end_date', 'requested_spaces']);
        $commitments = $leases->map(fn (Lease $lease) => [
            'start' => $lease->start_date->toDateString(), 'end' => $lease->end_date?->toDateString(),
            'spaces' => max(1, (int) ($lease->reserved_spaces ?: 1)),
        ])->concat($offers->map(fn (Inquiry $offer) => [
            'start' => $offer->desired_start_date?->toDateString() ?? BusinessTime::date(),
            'end' => $offer->desired_end_date?->toDateString(), 'spaces' => max(1, (int) ($offer->requested_spaces ?: 1)),
        ]));
        $points = [];
        foreach ($commitments as $commitment) {
            $points[] = $commitment['start'];
            if ($commitment['end'] && $commitment['end'] < '9999-12-31') $points[] = CarbonImmutable::parse($commitment['end'])->addDay()->toDateString();
        }
        foreach (array_unique($points) as $point) {
            $used = $commitments->sum(fn (array $commitment) => $commitment['start'] <= $point
                && (! $commitment['end'] || $commitment['end'] >= $point) ? $commitment['spaces'] : 0);
            if ($used > $capacity) {
                throw ValidationException::withMessages(['capacity' => 'Maximum capacity cannot be lower than the spaces already committed for overlapping dates.']);
            }
        }
    }

    public function calendar(Room $room, string $startDate, string $endDate, bool $includeLandlordLeaveRequests = false): array
    {
        $start = CarbonImmutable::parse($startDate);
        $end = CarbonImmutable::parse($endDate);
        $today = BusinessTime::date();
        $blocks = $room->availabilityBlocks()->whereDate('start_date', '<=', $endDate)->whereDate('end_date', '>=', $startDate)->get();
        $leases = Lease::query()->where('room_id', $room->id)->where('landlord_id', $room->landlord_id)
            ->whereIn('status', ['active', 'draft'])->whereDate('start_date', '<=', $endDate)
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $startDate))
            ->orderBy('start_date')->get(['id', 'start_date', 'end_date', 'status', 'reserved_spaces']);
        $activeLeases = $leases->where('status', 'active')->values();
        $upcomingWholeRoomLease = ($room->rental_arrangement ?? 'entire_room') === 'entire_room'
            ? $activeLeases->first(fn (Lease $lease) => $lease->start_date->toDateString() > $today)
            : null;
        $leaveRequests = $includeLandlordLeaveRequests
            ? LeaveRequest::query()->where('landlord_id', $room->landlord_id)->whereIn('lease_id', $activeLeases->pluck('id'))
                ->whereIn('status', [LeaveRequest::PENDING, LeaveRequest::APPROVED])
                ->get(['id', 'lease_id', 'request_type', 'requested_move_out_date', 'agreed_move_out_date', 'status'])
            : collect();
        $offers = Inquiry::query()->where('room_id', $room->id)->where('status', Inquiry::APPROVED)
            ->where('offer_expires_at', '>', now())->whereDoesntHave('lease')->get();
        $days = [];

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $todayLeases = $leases->filter(fn (Lease $lease) => $lease->status === 'active'
                && $lease->start_date->toDateString() <= $date && (! $lease->end_date || $lease->end_date->toDateString() >= $date));
            $occupied = (int) $todayLeases->sum(fn (Lease $lease) => max(1, (int) ($lease->reserved_spaces ?: 1)));
            $draftReserved = (int) $leases->filter(fn (Lease $lease) => $lease->status === 'draft'
                && $lease->start_date->toDateString() <= $date && (! $lease->end_date || $lease->end_date->toDateString() >= $date))
                ->sum(fn (Lease $lease) => max(1, (int) ($lease->reserved_spaces ?: 1)));
            $offerReserved = (int) $offers->filter(fn (Inquiry $offer) => (!$offer->desired_start_date || $offer->desired_start_date->toDateString() <= $date)
                && (!$offer->desired_end_date || $offer->desired_end_date->toDateString() >= $date))
                ->sum(fn (Inquiry $offer) => max(1, (int) ($offer->requested_spaces ?: 1)));
            $capacity = max(1, (int) ($room->capacity ?: 1));
            $reserved = $draftReserved + $offerReserved;
            $availableSpaces = ($room->rental_arrangement ?? 'entire_room') === 'entire_room'
                ? ($occupied + $reserved > 0 ? 0 : $capacity)
                : max(0, $capacity - $occupied - $reserved);
            $reason = null;
            $event = 'available';
            $leaveRequest = $leaveRequests->first(fn (LeaveRequest $leave) =>
                ($leave->status === LeaveRequest::APPROVED ? $leave->agreed_move_out_date?->toDateString() : $leave->requested_move_out_date->toDateString()) === $date
            );
            if ($room->status === 'maintenance') { $event = 'maintenance'; $reason = 'Under maintenance'; }
            elseif ($upcomingWholeRoomLease && $date < $upcomingWholeRoomLease->start_date->toDateString()) { $event = 'lease-hold'; $reason = 'Room held for an upcoming active lease'; }
            elseif ($availableSpaces === 0) { $event = $occupied > 0 ? ($date > $today ? 'upcoming' : 'occupied') : 'draft-hold'; $reason = $occupied > 0 ? 'All spaces are occupied or reserved' : 'Reserved for an upcoming rental'; }
            else {
                $block = $blocks->first(fn ($item) => $date >= $item->start_date->toDateString() && $date <= $item->end_date->toDateString());
                if ($block) { $event = 'blocked'; $reason = $block->reason ?: 'Unavailable'; }
            }
            $days[] = [
                'date' => $date, 'available' => $availableSpaces > 0 && ! in_array($event, ['blocked', 'maintenance', 'lease-hold'], true),
                'occupancy_status' => $occupied > 0 ? ($date > $today ? 'upcoming' : 'occupied') : 'vacant',
                'occupied_spaces' => $occupied, 'reserved_spaces' => $reserved, 'available_spaces' => $availableSpaces,
                'event' => $event, 'reason' => $reason, 'room_id' => $room->id,
                'room_number' => $room->room_number, 'room_title' => $room->title,
                'leave_request' => $leaveRequest ? ['id' => $leaveRequest->id, 'status' => $leaveRequest->status,
                    'request_type' => $leaveRequest->request_type, 'move_out_date' => $leaveRequest->status === LeaveRequest::APPROVED
                        ? $leaveRequest->agreed_move_out_date?->toDateString() : $leaveRequest->requested_move_out_date->toDateString()] : null,
            ];
        }
        return $days;
    }
}

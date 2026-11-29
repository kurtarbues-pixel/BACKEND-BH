<?php

namespace App\Services;

use App\Models\Inquiry;
use App\Models\Lease;
use App\Models\Room;
use App\Models\RoomAvailabilityBlock;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class RoomAvailabilityService
{
    public function assertAvailable(Room $room, string $startDate, ?string $endDate = null, ?int $exceptInquiryId = null, ?int $exceptLeaseId = null): void
    {
        $endDate ??= '9999-12-31';

        if ($room->status === 'maintenance') {
            throw ValidationException::withMessages(['dates' => 'This room is under maintenance.']);
        }

        $lease = Lease::query()->where('room_id', $room->id)->where('status', 'active')
            ->when($exceptLeaseId, fn ($query) => $query->where('id', '!=', $exceptLeaseId))
            ->whereDate('start_date', '<=', $endDate)
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $startDate))
            ->first();
        if ($lease) {
            throw ValidationException::withMessages(['dates' => 'This room is covered by an active lease for the requested dates.']);
        }

        $draftLease = Lease::query()->where('room_id', $room->id)->where('status', 'draft')
            ->when($exceptLeaseId, fn ($query) => $query->where('id', '!=', $exceptLeaseId))
            ->whereDate('start_date', '<=', $endDate)
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $startDate))
            ->first();
        if ($draftLease) {
            throw ValidationException::withMessages(['dates' => 'This room is reserved while its draft lease is being reviewed.']);
        }

        $blocked = RoomAvailabilityBlock::query()->where('room_id', $room->id)
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->exists();
        if ($blocked) {
            throw ValidationException::withMessages(['dates' => 'The requested dates overlap with landlord-blocked availability.']);
        }

        $offer = Inquiry::query()->where('room_id', $room->id)
            ->where('status', Inquiry::APPROVED)
            ->where('offer_expires_at', '>', now())
            ->when($exceptInquiryId, fn ($query) => $query->where('id', '!=', $exceptInquiryId))
            ->where(function ($query) use ($startDate, $endDate) {
                $query->whereNull('desired_start_date')
                    ->orWhere(function ($dated) use ($startDate, $endDate) {
                        $dated->whereDate('desired_start_date', '<=', $endDate)
                            ->where(function ($range) use ($startDate) {
                                $range->whereNull('desired_end_date')->orWhereDate('desired_end_date', '>=', $startDate);
                            });
                    });
            })
            ->exists();
        if ($offer) {
            throw ValidationException::withMessages(['dates' => 'These dates are currently held by another rental offer.']);
        }

        if (! in_array($room->status, ['available', 'reserved', 'occupied'], true)) {
            throw ValidationException::withMessages(['dates' => 'This room is not currently available.']);
        }
    }

    public function calendar(Room $room, string $startDate, string $endDate): array
    {
        $start = CarbonImmutable::parse($startDate);
        $end = CarbonImmutable::parse($endDate);
        $today = BusinessTime::date();
        $blocks = $room->availabilityBlocks()
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->get();
        $activeLeases = Lease::query()->where('room_id', $room->id)
            ->where('landlord_id', $room->landlord_id)
            ->where('status', 'active')
            ->orderBy('start_date')
            ->get(['id', 'start_date', 'end_date']);
        $draftLeases = Lease::query()->where('room_id', $room->id)->where('status', 'draft')
            ->where('landlord_id', $room->landlord_id)
            ->whereDate('start_date', '<=', $endDate)
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $startDate))
            ->get(['id', 'start_date', 'end_date']);
        $offer = Inquiry::query()->where('room_id', $room->id)
            ->where('status', Inquiry::APPROVED)->where('offer_expires_at', '>', now())
            ->first();
        $days = [];

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $reason = null;
            $event = 'available';
            $available = true;
            $coveredLease = $activeLeases->first(fn (Lease $lease) => $lease->start_date->toDateString() <= $date
                && (! $lease->end_date || $lease->end_date->toDateString() >= $date));
            $coveredDraft = $draftLeases->first(fn (Lease $lease) => $lease->start_date->toDateString() <= $date
                && (! $lease->end_date || $lease->end_date->toDateString() >= $date));
            $blockingLease = $activeLeases->first(fn (Lease $lease) => $lease->start_date->toDateString() > $today);

            if ($room->status === 'maintenance') {
                $reason = 'Under maintenance';
                $event = 'maintenance';
                $available = false;
            } elseif ($blockingLease && $date < $blockingLease->start_date->toDateString()) {
                $reason = 'Room held for an upcoming active lease';
                $event = 'lease-hold';
                $available = false;
            } elseif ($coveredLease) {
                $event = $date > $today ? 'upcoming' : 'occupied';
                $reason = $event === 'upcoming' ? 'Upcoming active lease' : 'Covered by active lease';
                $available = false;
            } elseif ($coveredDraft) {
                $reason = 'Reserved while the draft lease is reviewed';
                $event = 'draft-hold';
                $available = false;
            } elseif ($offer && (! $offer->desired_start_date || ($date >= $offer->desired_start_date->toDateString() && (! $offer->desired_end_date || $date <= $offer->desired_end_date->toDateString())))) {
                $reason = 'Held for a rental offer';
                $event = 'offer-hold';
                $available = false;
            } else {
                $block = $blocks->first(fn ($item) => $date >= $item->start_date->toDateString() && $date <= $item->end_date->toDateString());
                if ($block) {
                    $reason = $block->reason ?: 'Unavailable';
                    $event = 'blocked';
                    $available = false;
                } elseif ($room->status !== 'available' && $room->status !== 'reserved' && $room->status !== 'occupied') {
                    $reason = 'Unavailable';
                    $event = 'unavailable';
                    $available = false;
                }
            }

            $days[] = [
                'date' => $date,
                'available' => $available,
                'occupancy_status' => $coveredLease ? ($date > $today ? 'upcoming' : 'occupied') : 'vacant',
                'event' => $event,
                'reason' => $reason,
                'room_id' => $room->id,
                'room_number' => $room->room_number,
                'room_title' => $room->title,
            ];
        }

        return $days;
    }
}

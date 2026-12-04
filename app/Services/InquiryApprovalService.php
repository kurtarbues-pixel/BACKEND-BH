<?php

namespace App\Services;

use App\Models\Inquiry;
use App\Models\Lease;
use App\Models\Notification;
use App\Support\BusinessTime;
use App\Services\TenantActiveRental;
use App\Models\Room;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Services\RoomAvailabilityService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class InquiryApprovalService
{
    /**
     * Approve an application and create the complete lease for tenant review.
     * The operation is idempotent for already-approved applications.
     *
     * @param array{monthly_rent:numeric,start_date:string,end_date?:string|null} $terms
     * @return array{inquiry:Inquiry,lease:?Lease,created:bool}
     */
    public function approve(Inquiry $inquiry, array $terms): array
    {
        $tenantId = (int) Inquiry::whereKey($inquiry->id)->value('tenant_id');

        $result = DB::transaction(function () use ($inquiry, $terms, $tenantId) {
            $tenantRental = app(TenantActiveRental::class);
            $tenantRental->lockTenant($tenantId);
            $inquiry = Inquiry::whereKey($inquiry->id)->lockForUpdate()->firstOrFail();

            if ($inquiry->status === Inquiry::APPROVED) {
                $existingLease = Lease::where('inquiry_id', $inquiry->id)->first();
                return ['inquiry' => $inquiry->fresh(['room', 'tenant']), 'lease' => $existingLease, 'created' => false];
            }

            if (! $inquiry->canTransitionTo(Inquiry::APPROVED)) {
                throw ValidationException::withMessages([
                    'status' => 'This inquiry cannot be approved from its current state.',
                ]);
            }

            $tenantRental->assertNoActiveLease($tenantId);

            $room = Room::whereKey($inquiry->room_id)->lockForUpdate()->firstOrFail();

            $occupantCount = $room->rental_arrangement === 'individual_space'
                ? $inquiry->occupant_count
                : $inquiry->requested_spaces;
            if ($occupantCount !== null) {
                $occupantCount = (int) $occupantCount;
                if (($inquiry->occupant_arrangement === 'alone' && $occupantCount !== 1)
                    || (in_array($inquiry->occupant_arrangement, ['family', 'friends'], true) && $occupantCount < 2)) {
                    throw ValidationException::withMessages([
                        'occupant_arrangement' => 'The renter arrangement and occupant count do not match. Ask the tenant to submit a corrected application.',
                    ]);
                }
            }

            $startDate = $terms['start_date'];
            $endDate = $terms['end_date'] ?? null;
            $upfrontInput = $terms['upfront_payments'] ?? [];
            $upfrontPayments = [];
            foreach (['first_month_rent', 'security_deposit', 'reservation_fee', 'other_amount'] as $amountKey) {
                if (array_key_exists($amountKey, $upfrontInput)) {
                    $upfrontPayments[$amountKey] = number_format((float) $upfrontInput[$amountKey], 2, '.', '');
                }
            }
            if (array_key_exists('other_amount', $upfrontPayments)) {
                $upfrontPayments['other_description'] = trim((string) $upfrontInput['other_description']);
            }
            app(RoomAvailabilityService::class)->assertAvailable(
                $room,
                $startDate,
                $endDate,
                null,
                null,
                (int) ($inquiry->requested_spaces ?: 1),
            );

            $otherPending = Inquiry::where('room_id', $room->id)
                ->where('id', '!=', $inquiry->id)
                ->where('status', Inquiry::PENDING)
                ->exists();
            if ($otherPending) {
                throw ValidationException::withMessages(['applicants' => 'Review and decline other applicants before making an offer. This keeps the first-qualified applicant decision explicit.']);
            }

            $inquiry->update([
                'status' => Inquiry::APPROVED,
                'offer_expires_at' => now()->addHours(24),
            ]);

            $lease = Lease::create([
                'room_id' => $room->id,
                'tenant_id' => $inquiry->tenant_id,
                'landlord_id' => $room->landlord_id,
                'inquiry_id' => $inquiry->id,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'monthly_rent' => $terms['monthly_rent'],
                'status' => 'draft',
                'active_room_id' => null,
                'reserved_spaces' => (int) ($inquiry->requested_spaces ?: 1),
                'agreement_status' => 'pending',
                'agreement_accepted_at' => null,
                'agreement_accepted_ip' => null,
                'agreement_snapshot' => [
                    'landlord_name' => $room->landlord?->name ?? 'Landlord',
                    'tenant_name' => $inquiry->tenant?->name ?? 'Tenant',
                    'room_number' => $room->room_number,
                    'room_title' => $room->title,
                    'location' => $room->formattedLocation(),
                    'monthly_rent' => (string) $terms['monthly_rent'],
                    'reserved_spaces' => (int) ($inquiry->requested_spaces ?: 1),
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'upfront_payments' => $upfrontPayments,
                ],
            ]);

            app(RoomAvailabilityService::class)->refreshRoomStatus($room);
            Notification::create([
                'user_id' => $inquiry->tenant_id,
                'type' => 'lease.agreement_ready',
                'title' => 'Lease Ready for Review',
                'body' => 'Your landlord prepared the lease for '.($room->title ?: 'Room '.$room->room_number).'. Review the rent and dates in My Rental and accept within 24 hours.',
                'data' => [
                    'inquiry_id' => $inquiry->id,
                    'lease_id' => $lease->id,
                    'room_id' => $room->id,
                    'room_number' => $room->room_number,
                    'room_title' => $room->title,
                    'offer_expires_at' => $inquiry->offer_expires_at?->toIso8601String(),
                    'monthly_rent' => $terms['monthly_rent'],
                    'upfront_payments' => $upfrontPayments,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                ],
            ]);

            return ['inquiry' => $inquiry->fresh(['room', 'tenant']), 'lease' => $lease, 'created' => true];
        });

        if ($result['created']) {
            ActivityLogger::log('inquiry.offer_approved', $result['inquiry'], ['lease_id' => $result['lease']?->id]);
        }

        return $result;
    }

    /**
     * Compatibility endpoint for older clients: this returns an already prepared
     * lease but never accepts an offer or creates a second, landlord-reviewed draft.
     */
    public function accept(Inquiry $inquiry): Lease
    {
        $tenantId = (int) Inquiry::whereKey($inquiry->id)->value('tenant_id');

        return DB::transaction(function () use ($inquiry, $tenantId) {
            $tenantRental = app(TenantActiveRental::class);
            $tenantRental->lockTenant($tenantId);
            $lockedInquiry = Inquiry::query()->whereKey($inquiry->id)->lockForUpdate()->firstOrFail();
            $lease = Lease::query()->where('inquiry_id', $lockedInquiry->id)->lockForUpdate()->first();

            if ($lease && in_array($lockedInquiry->status, [Inquiry::APPROVED, Inquiry::CONVERTED], true)) {
                return $lease->load(['room', 'tenant', 'landlord']);
            }

            // Preserve the API's established active-rental validation without
            // allowing this legacy endpoint to create or advance a lease.
            $tenantRental->assertNoActiveLease($tenantId);
            throw new ConflictHttpException('The approved request does not have lease terms ready yet. Wait for the landlord to prepare them in Room Requests.');
        });
    }
    public function reject(Inquiry $inquiry, ?string $reason = null): Inquiry
    {
        return DB::transaction(function () use ($inquiry, $reason) {
            $inquiry = Inquiry::whereKey($inquiry->id)->lockForUpdate()->firstOrFail();
            if (! $inquiry->canTransitionTo(Inquiry::REJECTED)) {
                throw ValidationException::withMessages(['status' => 'This inquiry cannot be rejected from its current state.']);
            }

            $room = Room::whereKey($inquiry->room_id)->lockForUpdate()->firstOrFail();
            $this->cancelUnacceptedDraft($inquiry);
            $inquiry->update(['status' => Inquiry::REJECTED, 'decision_reason' => $reason]);
            $this->refreshRoomHold($room, $inquiry->id);
            ActivityLogger::log('inquiry.rejected', $inquiry);

            Notification::create([
                'user_id' => $inquiry->tenant_id,
                'type' => 'inquiry.rejected',
                'title' => 'Application Update',
                'body' => 'Your application for Room '.$inquiry->room?->room_number.' was not approved.'.($reason ? " Reason: {$reason}" : ''),
                'data' => [
                    'inquiry_id' => $inquiry->id,
                    'room_id' => $inquiry->room_id,
                    'room_number' => $inquiry->room?->room_number,
                    'room_title' => $inquiry->room?->title,
                    'reason' => $reason,
                ],
            ]);

            return $inquiry->fresh();
        });
    }

    public function declineOffer(Inquiry $inquiry, ?string $reason = null): Inquiry
    {
        return DB::transaction(function () use ($inquiry, $reason) {
            $inquiry = Inquiry::whereKey($inquiry->id)->lockForUpdate()->firstOrFail();
            $room = Room::whereKey($inquiry->room_id)->lockForUpdate()->firstOrFail();
            if ($inquiry->status !== Inquiry::APPROVED || ! $inquiry->offer_expires_at || $inquiry->offer_expires_at->isPast()) {
                throw new ConflictHttpException('There is no pending offer for this request.');
            }

            $inquiry->update(['status' => Inquiry::REJECTED, 'decision_reason' => $reason]);
            $this->cancelUnacceptedDraft($inquiry);
            $this->refreshRoomHold($room, $inquiry->id);

            // Notify landlord that offer was declined
            if ($room->landlord_id) {
                Notification::create([
                    'user_id' => $room->landlord_id,
                    'type' => 'inquiry.declined',
                    'title' => 'Rental Offer Declined',
                    'body' => ($inquiry->tenant?->name ?? 'Applicant').' declined the offer for Room '.$room->room_number.'. The room is now available.',
                    'data' => [
                        'inquiry_id' => $inquiry->id,
                        'room_id' => $room->id,
                        'room_number' => $room->room_number,
                    ],
                ]);
            }

            ActivityLogger::log('inquiry.offer_declined', $inquiry);
            return $inquiry->fresh();
        });
    }

    public function cancelUnacceptedDraft(Inquiry $inquiry): void
    {
        $lease = Lease::query()->where('inquiry_id', $inquiry->id)->lockForUpdate()->first();
        if (! $lease || $lease->status !== 'draft') return;
        if ($lease->agreement_status === 'accepted') {
            throw ValidationException::withMessages(['lease' => 'An accepted lease cannot be cancelled through the room request. Use the lease ending workflow.']);
        }

        $lease->update(['status' => 'terminated', 'active_room_id' => null]);
    }

    public function refreshRoomHold(Room $room, ?int $exceptInquiryId = null): void
    {
        app(RoomAvailabilityService::class)->refreshRoomStatus($room);
    }
}

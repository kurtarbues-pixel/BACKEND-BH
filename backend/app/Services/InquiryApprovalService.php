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

            $taken = Lease::where('active_room_id', $room->id)->exists();
            $held = Inquiry::where('room_id', $room->id)
                ->where('status', Inquiry::APPROVED)
                ->where('offer_expires_at', '>', now())
                ->where('id', '!=', $inquiry->id)
                ->exists();
            if ($taken || $held || $room->status === 'occupied') {
                throw new ConflictHttpException('This room was just taken or offered to another applicant.');
            }

            if ($room->status !== 'available') {
                throw new ConflictHttpException('This room is not available for a new offer.');
            }

            $startDate = $terms['start_date'];
            $endDate = $terms['end_date'] ?? null;
            app(RoomAvailabilityService::class)->assertAvailable(
                $room,
                $startDate,
                $endDate,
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
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                ],
            ]);

            $room->update(['status' => 'reserved']);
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

    public function accept(Inquiry $inquiry): Lease
    {
        $tenantId = (int) Inquiry::whereKey($inquiry->id)->value('tenant_id');
        $result = DB::transaction(function () use ($inquiry, $tenantId) {
            $tenantRental = app(TenantActiveRental::class);
            $tenantRental->lockTenant($tenantId);
            $inquiry = Inquiry::whereKey($inquiry->id)->lockForUpdate()->firstOrFail();

            // A retry after a committed acceptance returns the same draft instead of creating another.
            if ($inquiry->status === Inquiry::CONVERTED) {
                $existingLease = Lease::where('inquiry_id', $inquiry->id)->first();
                if ($existingLease) {
                    return ['lease' => $existingLease->load(['room', 'tenant', 'landlord']), 'created' => false];
                }
                throw new ConflictHttpException('This application was already accepted and no draft lease is available.');
            }

            // New approvals already have a lease ready for tenant review. Keep the
            // old offer-accept endpoint idempotent for clients with an old page open.
            if ($inquiry->status === Inquiry::APPROVED) {
                $preparedLease = Lease::where('inquiry_id', $inquiry->id)->first();
                if ($preparedLease) {
                    return ['lease' => $preparedLease->load(['room', 'tenant', 'landlord']), 'created' => false];
                }
            }

            $tenantRental->assertNoActiveLease($tenantId);
            $room = Room::whereKey($inquiry->room_id)->lockForUpdate()->firstOrFail();

            if ($inquiry->status !== Inquiry::APPROVED || ! $inquiry->offer_expires_at || $inquiry->offer_expires_at->isPast()) {
                if ($inquiry->status === Inquiry::APPROVED) {
                    $inquiry->update(['status' => Inquiry::REJECTED, 'decision_reason' => 'The rental offer expired.']);
                    if (! Lease::where('active_room_id', $room->id)->exists()) {
                        $hasOtherOffer = Inquiry::where('room_id', $room->id)->where('id', '!=', $inquiry->id)
                            ->where('status', Inquiry::APPROVED)->where('offer_expires_at', '>', now())->exists();
                        $room->update(['status' => $hasOtherOffer ? 'reserved' : 'available']);
                    }
                }
                throw new ConflictHttpException('This rental offer has expired or is no longer available.');
            }

            if (Lease::where('active_room_id', $room->id)->exists()) {
                throw new ConflictHttpException('This room was just taken.');
            }

            $startDate = $inquiry->desired_start_date?->toDateString() ?? BusinessTime::date();
            $endDate = $inquiry->desired_end_date?->toDateString();
            app(RoomAvailabilityService::class)->assertAvailable($room, $startDate, $endDate, $inquiry->id);

            $lease = Lease::create([
                'room_id' => $room->id,
                'tenant_id' => $inquiry->tenant_id,
                'landlord_id' => $room->landlord_id,
                'inquiry_id' => $inquiry->id,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'monthly_rent' => $room->price,
                'status' => 'draft',
                'active_room_id' => null,
                'agreement_status' => 'draft',
                'agreement_accepted_at' => null,
                'agreement_accepted_ip' => null,
                'agreement_snapshot' => [
                    'landlord_name' => $room->landlord?->name ?? 'Landlord',
                    'tenant_name' => $inquiry->tenant?->name ?? 'Tenant',
                    'room_number' => $room->room_number,
                    'room_title' => $room->title,
                    'location' => $room->formattedLocation(),
                    'monthly_rent' => (string) $room->price,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                ],
            ]);

            // The accepted offer continues to hold the room, but occupancy starts only on activation.
            $room->update(['status' => 'reserved']);
            $inquiry->update(['status' => Inquiry::CONVERTED]);

            $inquiry = $inquiry->fresh(['tenant', 'room']);

            // This is the rental offer acceptance. The digital lease still needs review and acceptance.
            if ($room->landlord_id) {
                Notification::create([
                    'user_id' => $room->landlord_id,
                    'type' => 'lease.draft',
                    'title' => 'Draft Lease Ready for Review',
                    'body' => $inquiry->tenant?->name.' accepted the rental offer for Room '.$room->room_number.'. Review and complete the draft lease.',
                    'data' => [
                        'lease_id' => $lease->id,
                        'inquiry_id' => $inquiry->id,
                        'room_id' => $room->id,
                        'room_number' => $room->room_number,
                        'tenant_name' => $inquiry->tenant?->name,
                    ],
                ]);
            }

            Notification::create([
                'user_id' => $inquiry->tenant_id,
                'type' => 'lease.draft',
                'title' => 'Rental Offer Accepted',
                'body' => 'Your acceptance for Room '.$room->room_number.' was received. Your landlord will review the draft lease before it is sent to you.',
                'data' => ['lease_id' => $lease->id, 'inquiry_id' => $inquiry->id, 'room_id' => $room->id],
            ]);

            return ['lease' => $lease->fresh(['room', 'tenant', 'landlord']), 'created' => true];
        });

        $lease = $result['lease'];
        if ($result['created']) {
            ActivityLogger::log('inquiry.offer_accepted', $inquiry->fresh(), ['lease_id' => $lease->id]);
        }

        return $lease;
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
        $activeLease = Lease::query()->where('room_id', $room->id)->where('status', 'active')->orderBy('start_date')->first();
        if ($activeLease) {
            $room->update(['status' => $activeLease->start_date->toDateString() > BusinessTime::date() ? 'reserved' : 'occupied']);
            return;
        }

        $hasDraft = Lease::query()->where('room_id', $room->id)->where('status', 'draft')->exists();
        $hasOffer = Inquiry::query()->where('room_id', $room->id)->where('id', '!=', $exceptInquiryId)
            ->where('status', Inquiry::APPROVED)->where('offer_expires_at', '>', now())->exists();
        $room->update(['status' => $hasDraft || $hasOffer ? 'reserved' : 'available']);
    }
}

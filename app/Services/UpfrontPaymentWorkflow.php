<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Notification;
use App\Models\Room;
use App\Support\BusinessTime;
use Illuminate\Validation\ValidationException;

/** Activates accepted offer leases only after every required upfront invoice is paid. */
class UpfrontPaymentWorkflow
{
    public function activateLeaseIfSettled(Invoice $invoice, RoomAvailabilityService $availability): bool
    {
        if (! in_array($invoice->invoice_type, [
            Invoice::FIRST_MONTH_RENT,
            Invoice::SECURITY_DEPOSIT,
            Invoice::RESERVATION_FEE,
            Invoice::OTHER_UPFRONT,
        ], true)) {
            return false;
        }

        $lease = Lease::query()->with('tenant')->whereKey($invoice->lease_id)->lockForUpdate()->firstOrFail();
        return $this->activateAcceptedLease($lease, $availability, true);
    }

    /** Activate an accepted application lease only once its start date arrives and all upfront invoices are settled. */
    public function activateAcceptedLease(Lease $lease, RoomAvailabilityService $availability, bool $requireUpfront = false): bool
    {
        $lease = Lease::query()->with('tenant')->whereKey($lease->id)->lockForUpdate()->firstOrFail();
        if ($lease->status !== 'draft' || $lease->agreement_status !== 'accepted') {
            return false;
        }

        $hasUpfront = Invoice::query()->where('lease_id', $lease->id)
            ->whereIn('invoice_type', [Invoice::FIRST_MONTH_RENT, Invoice::SECURITY_DEPOSIT, Invoice::RESERVATION_FEE, Invoice::OTHER_UPFRONT])
            ->exists();
        if ($requireUpfront && ! $hasUpfront) return false;
        if ($lease->start_date->toDateString() > BusinessTime::date()) return false;

        $stillOwed = Invoice::query()
            ->where('lease_id', $lease->id)
            ->whereIn('invoice_type', [Invoice::FIRST_MONTH_RENT, Invoice::SECURITY_DEPOSIT, Invoice::RESERVATION_FEE, Invoice::OTHER_UPFRONT])
            ->whereRaw('total_amount_due > amount_paid')
            ->exists();
        if ($stillOwed) return false;

        if (Lease::query()->where('tenant_id', $lease->tenant_id)->where('status', 'active')->where('id', '!=', $lease->id)->exists()) {
            throw ValidationException::withMessages(['rental' => ['Another active rental prevents this lease from activating. Contact the landlord.']]);
        }

        $room = Room::query()->whereKey($lease->room_id)->lockForUpdate()->firstOrFail();
        $availability->assertAvailable(
            $room,
            $lease->start_date->toDateString(),
            $lease->end_date?->toDateString(),
            $lease->inquiry_id,
            $lease->id,
            (int) ($lease->reserved_spaces ?: 1),
        );

        $lease->status = 'active';
        $lease->active_room_id = $lease->room_id;
        $lease->save();
        $availability->refreshRoomStatus($room);

        foreach (array_filter([$lease->landlord_id, $lease->tenant_id]) as $recipientId) {
            Notification::create([
                'user_id' => $recipientId,
                'type' => 'lease.activated',
                'title' => $hasUpfront ? 'Upfront payments complete; lease active' : 'Lease active from its start date',
                'body' => ($hasUpfront ? 'Required upfront payments for ' : 'The agreement for ').($room->title ?: 'this rental').($hasUpfront ? ' are complete and' : ' is now'). ' active from its agreed start date. This does not confirm physical move-in.',
                'data' => ['lease_id' => $lease->id, 'room_id' => $lease->room_id],
            ]);
        }

        ActivityLogger::log('lease.activated', $lease, ['activation_reason' => $hasUpfront ? 'upfront_payments_completed' : 'scheduled_start_date']);

        return true;
    }
}

<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Lease;
use App\Models\LeaveRequest;
use App\Models\Notification;
use App\Models\PendingCharge;
use App\Models\Room;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaseLifecycleService
{
    public function end(Lease $lease, ?float $damageAmount = null, ?string $damageDescription = null, bool $scheduled = false): Lease
    {
        return DB::transaction(function () use ($lease, $damageAmount, $damageDescription, $scheduled) {
            $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['lease' => 'This lease is already ended.']);
            }

            $today = BusinessTime::date();
            $approvedLeave = LeaveRequest::query()->where('lease_id', $locked->id)
                ->where('status', LeaveRequest::APPROVED)->lockForUpdate()->latest()->first();
            if ($approvedLeave && $approvedLeave->agreed_move_out_date?->toDateString() > $today) {
                throw ValidationException::withMessages(['lease' => 'This leave request is approved for '.$approvedLeave->agreed_move_out_date->toDateString().'. The lease cannot end before that date.']);
            }
            if ($scheduled && (! $locked->end_date || $locked->end_date->toDateString() >= $today)) {
                throw ValidationException::withMessages(['lease' => 'This lease has not passed its rental end date.']);
            }
            if (! $scheduled && $locked->start_date && $locked->start_date->toDateString() > $today) {
                throw ValidationException::withMessages(['lease' => 'A scheduled lease cannot be ended before its start date.']);
            }

            $room = Room::query()->whereKey($locked->room_id)->lockForUpdate()->firstOrFail();
            $effectiveEndDate = $locked->end_date && $locked->end_date->toDateString() < $today
                ? $locked->end_date->toDateString()
                : $today;
            $locked->update(['status' => 'ended', 'end_date' => $effectiveEndDate, 'active_room_id' => null]);
            if ($approvedLeave && $approvedLeave->agreed_move_out_date?->toDateString() <= $today) {
                $approvedLeave->update(['status' => LeaveRequest::COMPLETED, 'completed_at' => now()]);
                Notification::create([
                    'user_id' => $approvedLeave->tenant_id,
                    'type' => 'leave_request.completed',
                    'title' => 'Leave Request Completed',
                    'body' => 'Your rental has ended through the lease process and the approved leave request is complete.',
                    'data' => ['leave_request_id' => $approvedLeave->id, 'lease_id' => $locked->id, 'room_id' => $room->id],
                ]);
                ActivityLogger::log('leave_request.completed', $approvedLeave, ['lease_id' => $locked->id]);
            }

            if (($damageAmount ?? 0) > 0) {
                $this->recordDamageCharge($locked, $damageAmount, $damageDescription);
            }

            if ($room->status !== 'maintenance') {
                app(RoomAvailabilityService::class)->refreshRoomStatus($room);
            }

            $recipients = array_filter([$locked->tenant_id, $scheduled ? $locked->landlord_id : null]);
            foreach (array_unique($recipients) as $recipientId) {
                Notification::create([
                    'user_id' => $recipientId,
                    'type' => 'lease.ended',
                    'title' => 'Rental Ended',
                    'body' => 'The rental for '.($room->title ?: 'the room').' ended on '.$effectiveEndDate.'.',
                    'data' => ['lease_id' => $locked->id, 'room_id' => $room->id],
                ]);
            }
            ActivityLogger::log('lease.ended', $locked, ['end_date' => $effectiveEndDate, 'scheduled' => $scheduled]);

            return $locked->fresh(['room.images', 'room.landlord', 'tenant.role', 'landlord.role', 'charges']);
        });
    }

    private function recordDamageCharge(Lease $lease, float $amount, ?string $description): void
    {
        $charge = PendingCharge::create([
            'lease_id' => $lease->id,
            'category' => 'OTHER',
            'description' => substr(trim('Room damage'.($description ? ': '.$description : '')), 0, 255),
            'amount' => $amount,
            'status' => 'pending',
        ]);

        $invoice = $lease->invoices()
            ->whereIn('status', [Invoice::UNPAID, Invoice::PARTIAL, Invoice::OVERDUE])
            ->latest('billing_period')->first();
        if ($invoice) {
            $invoice->additional_charges_total = bcadd((string) $invoice->additional_charges_total, (string) $amount, 2);
            $invoice->total_amount_due = bcadd((string) $invoice->total_amount_due, (string) $amount, 2);
            $invoice->save();
        } else {
            $period = BusinessTime::period();
            while ($lease->invoices()->where('billing_period', $period)->exists()) {
                $period = \Carbon\Carbon::createFromFormat('Y-m', $period)->addMonth()->format('Y-m');
            }
            $invoice = Invoice::create([
                'lease_id' => $lease->id,
                'billing_period' => $period,
                'base_rent' => 0,
                'additional_charges_total' => $amount,
                'total_amount_due' => $amount,
                'amount_paid' => 0,
                'status' => Invoice::UNPAID,
                'due_date' => BusinessTime::today()->addDays(5)->toDateString(),
            ]);
        }

        $charge->update(['status' => 'billed', 'invoice_id' => $invoice->id]);
    }
}

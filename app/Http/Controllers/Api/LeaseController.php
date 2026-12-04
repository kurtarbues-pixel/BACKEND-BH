<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreChargeRequest;
use App\Http\Requests\StoreLeaseRequest;
use App\Http\Requests\UpdateLeaseRequest;
use App\Http\Resources\LeaseResource;
use App\Models\Lease;
use App\Models\PendingCharge;
use App\Models\Room;
use App\Models\User;
use App\Models\Invoice;
use App\Models\Inquiry;
use App\Models\Notification;
use App\Services\ActivityLogger;
use App\Services\LeaseLifecycleService;
use App\Services\RoomAvailabilityService;
use App\Services\LeaseAgreementPdf;
use App\Services\TenantActiveRental;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaseController extends Controller
{
    public function store(StoreLeaseRequest $request, RoomAvailabilityService $availability, TenantActiveRental $tenantRental)
    {
        $data = $request->validated();
        $lease = DB::transaction(function () use ($request, $data, $availability, $tenantRental) {
            $tenantRental->lockTenant((int) $data['tenant_id']);
            $tenantRental->assertNoActiveLease((int) $data['tenant_id']);
            $room = Room::query()->lockForUpdate()->findOrFail($data['room_id']);
            $tenant = User::with('role')->findOrFail($data['tenant_id']);

            if (! $tenant->isTenant() || ! $tenant->is_active) {
                throw ValidationException::withMessages(['tenant_id' => 'Choose an active tenant account.']);
            }

            if (! $request->user()->isAdmin() && $room->landlord_id !== $request->user()->id) {
                abort(403);
            }

            $startDate = $data['start_date'];
            $endDate = $data['end_date'] ?? null;
            $spaces = (int) ($data['reserved_spaces'] ?? 1);
            $availability->assertAvailable($room, $startDate, $endDate, null, null, $spaces);

            $lease = Lease::create([
                'room_id' => $room->id,
                'tenant_id' => $tenant->id,
                'landlord_id' => $room->landlord_id,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'] ?? null,
                'monthly_rent' => $data['monthly_rent'] ?? $room->price,
                'status' => 'active',
                'active_room_id' => $room->id,
                'reserved_spaces' => $spaces,
                'agreement_status' => 'pending',
            ]);
            $availability->refreshRoomStatus($room);

            return $lease->load(['room.images', 'room.landlord', 'tenant.role', 'landlord.role', 'charges']);
        });

        ActivityLogger::log('lease.created', $lease);

        return (new LeaseResource($lease))->response()->setStatusCode(201);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $query = Lease::query()->with(['room.images', 'room.landlord', 'tenant.role', 'landlord.role', 'charges']);

        if ($user->isTenant()) {
            $query->where('tenant_id', $user->id);
        } elseif ($user->isLandlord()) {
            $query->where('landlord_id', $user->id);
        } elseif (! $user->isAdmin()) {
            abort(403);
        }

        return LeaseResource::collection($query->latest()->paginate(20));
    }

    public function update(UpdateLeaseRequest $request, Lease $lease, RoomAvailabilityService $availability)
    {
        abort_unless($request->user()->isAdmin() || $request->user()->can('update', $lease), 403);
        $data = $request->validated();
        $data = $request->validated();
        $lease = DB::transaction(function () use ($data, $lease, $availability) {
            $locked = Lease::query()->with(['room', 'landlord', 'tenant'])->whereKey($lease->id)->lockForUpdate()->firstOrFail();
            $room = Room::query()->whereKey($locked->room_id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('room', $room);
            $priorAgreementSnapshot = $locked->agreementSnapshot();
            $termsChanged = collect(['start_date', 'end_date', 'monthly_rent', 'reserved_spaces'])->contains(function ($field) use ($data, $locked) {
                if (! array_key_exists($field, $data)) return false;
                if ($field === 'monthly_rent') return bccomp((string) $data[$field], (string) $locked->monthly_rent, 2) !== 0;
                if ($field === 'reserved_spaces') return (int) $data[$field] !== (int) ($locked->reserved_spaces ?: 1);
                $newDate = $data[$field] ? \Illuminate\Support\Carbon::parse($data[$field])->toDateString() : null;
                return $newDate !== $locked->{$field}?->toDateString();
            });
            if ($termsChanged && ($locked->status !== 'draft' || $locked->agreement_status === 'accepted')) {
                throw ValidationException::withMessages(['lease' => 'Accepted or active lease terms cannot be edited. Use an explicit lease amendment process.']);
            }
            $availability->assertAvailable(
                $room,
                $data['start_date'] ?? $locked->start_date->toDateString(),
                array_key_exists('end_date', $data) ? $data['end_date'] : $locked->end_date?->toDateString(),
                $locked->inquiry_id,
                $locked->id,
                (int) ($data['reserved_spaces'] ?? $locked->reserved_spaces ?? 1),
            );
            if ($termsChanged && $locked->status === 'draft') {
                $data['agreement_status'] = 'pending';
                $data['agreement_accepted_at'] = null;
                $data['agreement_accepted_ip'] = null;
                $data['agreement_snapshot'] = array_merge($priorAgreementSnapshot, [
                    'landlord_name' => $locked->landlord?->name ?? 'Landlord', 'tenant_name' => $locked->tenant?->name ?? 'Tenant',
                    'room_number' => $room->room_number, 'room_title' => $room->title, 'location' => $room->formattedLocation(),
                    'monthly_rent' => (string) ($data['monthly_rent'] ?? $locked->monthly_rent),
                    'start_date' => $data['start_date'] ?? $locked->start_date->toDateString(),
                    'end_date' => array_key_exists('end_date', $data) ? $data['end_date'] : $locked->end_date?->toDateString(),
                    'reserved_spaces' => (int) ($data['reserved_spaces'] ?? $locked->reserved_spaces ?? 1),
                    'upfront_payments' => $priorAgreementSnapshot['upfront_payments'] ?? [],
                ]);
            }
            $locked->update($data);
            if ($termsChanged && $locked->status === 'draft') {
                Notification::create([
                    'user_id' => $locked->tenant_id, 'type' => 'lease.agreement_ready', 'title' => 'Lease Terms Updated',
                    'body' => 'Your landlord updated the unaccepted lease terms. Review the current rent and dates in My Rental.',
                    'data' => ['lease_id' => $locked->id, 'room_id' => $locked->room_id, 'inquiry_id' => $locked->inquiry_id],
                ]);
            }
            return $locked->fresh(['room.images', 'room.landlord', 'tenant.role', 'landlord.role', 'charges']);
        });

        ActivityLogger::log('lease.updated', $lease);
        return new LeaseResource($lease);
    }

    public function acceptAgreement(Request $request, Lease $lease, TenantActiveRental $tenantRental, RoomAvailabilityService $availability)
    {
        abort_unless($request->user()->isTenant() && $lease->tenant_id === $request->user()->id, 404);
        $request->validate(['agreement_accepted' => ['required', 'accepted']]);
        $tenantId = (int) $lease->tenant_id;

        return DB::transaction(function () use ($request, $lease, $tenantRental, $availability, $tenantId) {
            $tenantRental->lockTenant($tenantId);
            $locked = Lease::with(['room', 'tenant', 'landlord'])->whereKey($lease->id)->lockForUpdate()->firstOrFail();
            if ($locked->agreement_status === 'accepted' && in_array($locked->status, ['active', 'draft'], true)) {
                return response()->json(['lease' => new LeaseResource($locked->load(['room.images', 'tenant.role', 'landlord.role', 'charges']))]);
            }
            if (! in_array($locked->status, ['active', 'draft'], true)
                || $locked->agreement_status !== 'pending') {
                throw ValidationException::withMessages(['agreement' => 'This lease agreement is no longer awaiting acceptance.']);
            }

            if ((int) $locked->room?->landlord_id !== (int) $locked->landlord_id) {
                abort(404);
            }

            $wasDraft = $locked->status === 'draft';
            $inquiry = null;
            if ($wasDraft) {
                if (! $locked->inquiry_id) {
                    throw ValidationException::withMessages(['lease' => 'This draft is not linked to an approved room application.']);
                }
                $lockedRoom = Room::query()->whereKey($locked->room_id)->lockForUpdate()->firstOrFail();
                $locked->setRelation('room', $lockedRoom);
                $inquiry = Inquiry::query()->whereKey($locked->inquiry_id)->lockForUpdate()->firstOrFail();
                if ((int) $inquiry->tenant_id !== $tenantId || (int) $inquiry->room_id !== (int) $locked->room_id) {
                    abort(404);
                }
                if ($inquiry->status === Inquiry::APPROVED
                    && (! $inquiry->offer_expires_at || $inquiry->offer_expires_at->isPast())) {
                    throw ValidationException::withMessages(['agreement' => 'This lease review period has expired. Contact the landlord to submit a new request.']);
                }
                if (! in_array($inquiry->status, [Inquiry::APPROVED, Inquiry::CONVERTED], true)) {
                    throw ValidationException::withMessages(['agreement' => 'This room request is no longer eligible for lease acceptance.']);
                }
                if (Lease::query()->where('tenant_id', $tenantId)->where('status', 'active')->where('id', '!=', $locked->id)->exists()) {
                    throw ValidationException::withMessages(['rental' => 'You already have an active rental.']);
                }

                $availability->assertAvailable(
                    $locked->room,
                    $locked->start_date->toDateString(),
                    $locked->end_date?->toDateString(),
                    $inquiry->id,
                    $locked->id,
                    (int) ($locked->reserved_spaces ?: 1),
                );
            } elseif (Lease::query()->where('tenant_id', $tenantId)->where('status', 'active')->where('id', '!=', $locked->id)->exists()) {
                throw ValidationException::withMessages(['rental' => 'You already have another active rental.']);
            }

            if (! $locked->start_date || (float) $locked->monthly_rent <= 0) {
                throw ValidationException::withMessages(['lease' => 'The lease must have a valid start date and monthly rent before acceptance.']);
            }

            $snapshot = $locked->agreementSnapshot();
            $upfrontPayments = $snapshot['upfront_payments'] ?? [];
            $upfrontRows = [
                [Invoice::FIRST_MONTH_RENT, 'first_month_rent', "First month's rent"],
                [Invoice::SECURITY_DEPOSIT, 'security_deposit', 'Security deposit'],
                [Invoice::RESERVATION_FEE, 'reservation_fee', 'Reservation fee'],
                [Invoice::OTHER_UPFRONT, 'other_amount', trim((string) ($upfrontPayments['other_description'] ?? '')) ?: 'Other agreed upfront charge'],
            ];
            $requiredUpfrontTotal = '0.00';
            foreach ($upfrontRows as [, $amountKey]) {
                $requiredUpfrontTotal = bcadd($requiredUpfrontTotal, (string) ($upfrontPayments[$amountKey] ?? '0.00'), 2);
            }
            $hasUpfrontRequirement = bccomp($requiredUpfrontTotal, '0.00', 2) > 0;

            $locked->agreement_status = 'accepted';
            $locked->agreement_accepted_at = now();
            $locked->agreement_accepted_ip = $request->ip();
            $locked->agreement_snapshot = [
                'landlord_name' => $locked->landlord?->name ?? 'Landlord',
                'tenant_name' => $locked->tenant?->name ?? 'Tenant',
                'room_number' => $locked->room?->room_number ?? '—',
                'room_title' => $locked->room?->title ?? 'Rental room',
                'location' => $locked->room?->formattedLocation() ?? '',
                'monthly_rent' => (string) $locked->monthly_rent,
                'reserved_spaces' => (int) ($locked->reserved_spaces ?: 1),
                'start_date' => $locked->start_date?->toDateString(),
                'end_date' => $locked->end_date?->toDateString(),
                'upfront_payments' => $upfrontPayments,
            ];
            if ($wasDraft) {
                if (! $hasUpfrontRequirement && $locked->start_date->toDateString() <= BusinessTime::date()) {
                    $locked->status = 'active';
                    $locked->active_room_id = $locked->room_id;
                }
            }
            $locked->save();

            if ($wasDraft && $inquiry) {
                $inquiry->update(['status' => Inquiry::CONVERTED, 'offer_expires_at' => null]);
                $availability->refreshRoomStatus($locked->room);
            }

            if ($wasDraft && $hasUpfrontRequirement) {
                $billingPeriod = $locked->start_date->format('Y-m');
                foreach ($upfrontRows as [$invoiceType, $amountKey, $label]) {
                    $amount = number_format((float) ($upfrontPayments[$amountKey] ?? 0), 2, '.', '');
                    if (bccomp($amount, '0.00', 2) <= 0) continue;
                    $description = $invoiceType === Invoice::OTHER_UPFRONT
                        ? (trim((string) ($upfrontPayments['other_description'] ?? '')) ?: $label)
                        : $label;
                    $invoice = Invoice::create([
                        'lease_id' => $locked->id,
                        'billing_period' => $billingPeriod,
                        'invoice_type' => $invoiceType,
                        'description' => $description,
                        'base_rent' => $amount,
                        'additional_charges_total' => '0.00',
                        'total_amount_due' => $amount,
                        'amount_paid' => '0.00',
                        'status' => Invoice::UNPAID,
                        'due_date' => BusinessTime::date(),
                    ]);
                    Notification::create([
                        'user_id' => $locked->tenant_id,
                        'type' => 'invoice.new',
                        'title' => 'Upfront payment required: '.$label,
                        'body' => $description.' of PHP '.number_format((float) $amount, 2).' is ready in My Payments. The lease will activate after all required upfront payments are complete.',
                        'data' => ['invoice_id' => $invoice->id, 'lease_id' => $locked->id, 'invoice_type' => $invoiceType, 'amount' => $amount],
                    ]);
                    if ($locked->landlord_id) {
                        Notification::create([
                            'user_id' => $locked->landlord_id,
                            'type' => 'invoice.new',
                            'title' => 'Upfront payment request created',
                            'body' => $description.' for '.$locked->tenant?->name.' is awaiting payment.',
                            'data' => ['invoice_id' => $invoice->id, 'lease_id' => $locked->id, 'invoice_type' => $invoiceType],
                        ]);
                    }
                }
            }
            ActivityLogger::log('lease.agreement_accepted', $locked);

            if ($wasDraft && $hasUpfrontRequirement) {
                Notification::create([
                    'user_id' => $locked->landlord_id,
                    'type' => 'lease.payment_pending',
                    'title' => 'Lease accepted; upfront payment pending',
                    'body' => $locked->tenant?->name.' accepted the lease terms. The room remains reserved until required upfront invoices are paid.',
                    'data' => ['lease_id' => $locked->id, 'inquiry_id' => $locked->inquiry_id, 'room_id' => $locked->room_id],
                ]);
            } elseif ($wasDraft && $locked->status === 'active') {
                $startsLater = $locked->start_date->toDateString() > BusinessTime::date();
                Notification::create([
                    'user_id' => $locked->landlord_id,
                    'type' => 'lease.activated',
                    'title' => 'Tenant Accepted — Lease Active',
                    'body' => $locked->tenant?->name.' accepted the lease for Room '.$locked->room?->room_number.'.'.($startsLater ? ' It is reserved until '.$locked->start_date->toDateString().'.' : ' The room is now occupied.'),
                    'data' => ['lease_id' => $locked->id, 'inquiry_id' => $locked->inquiry_id, 'room_id' => $locked->room_id],
                ]);
                ActivityLogger::log('lease.activated', $locked);
            } elseif ($wasDraft) {
                foreach (array_filter([$locked->landlord_id, $locked->tenant_id]) as $recipientId) {
                    Notification::create([
                        'user_id' => $recipientId,
                        'type' => 'lease.scheduled',
                        'title' => 'Lease accepted and scheduled',
                        'body' => 'The agreement is accepted. The lease is scheduled to start on '.$locked->start_date->toDateString().'; the room remains reserved until then.',
                        'data' => ['lease_id' => $locked->id, 'inquiry_id' => $locked->inquiry_id, 'room_id' => $locked->room_id],
                    ]);
                }
            } elseif ($locked->landlord_id) {
                Notification::create([
                    'user_id' => $locked->landlord_id,
                    'type' => 'lease.agreement_accepted',
                    'title' => 'Tenant Accepted the Lease Agreement',
                    'body' => $locked->tenant?->name.' accepted the lease terms for Room '.$locked->room?->room_number.'.',
                    'data' => ['lease_id' => $locked->id, 'room_id' => $locked->room_id],
                ]);
            }

            return response()->json(['lease' => new LeaseResource($locked->load(['room.images', 'tenant.role', 'landlord.role', 'charges']))]);
        });
    }

    public function agreementPdf(Request $request, Lease $lease, LeaseAgreementPdf $pdf)
    {
        $this->authorize('view', $lease);
        $lease->load(['room', 'tenant', 'landlord', 'charges', 'invoices']);
        $filename = 'BoardEase-Lease-Agreement-'.$lease->id.'.pdf';

        return response($pdf->generate($lease), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function end(Request $request, Lease $lease, LeaseLifecycleService $lifecycle)
    {
        abort_unless($request->user()->isAdmin() || $request->user()->can('end', $lease), 403);
        $data = $request->validate([
            'damages_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'damage_description' => ['nullable', 'string', 'max:1000'],
        ]);

        $endedLease = $lifecycle->end(
            $lease,
            (float) ($data['damages_amount'] ?? 0),
            $data['damage_description'] ?? null,
        );

        return response()->json(['lease' => new LeaseResource($endedLease)]);
    }

    public function storeCharge(StoreChargeRequest $request, Lease $lease)
    {
        abort_unless($request->user()->isAdmin() || $request->user()->can('charge', $lease), 403);
        $data = $request->validated();
        $data['billing_period'] = $data['billing_period'] ?? BusinessTime::period();

        [$charge, $idempotent] = DB::transaction(function () use ($lease, $data) {
            $lockedLease = Lease::whereKey($lease->id)->lockForUpdate()->firstOrFail();
            if (! $lockedLease->isActive()) {
                throw ValidationException::withMessages([
                    'lease' => 'Charges can only be added to an active lease.',
                ]);
            }

            if (! empty($data['client_uuid'])) {
                $existing = PendingCharge::where('client_uuid', $data['client_uuid'])->lockForUpdate()->first();
                if ($existing) {
                    $matches = $existing->lease_id === $lockedLease->id
                        && $existing->category === $data['category']
                        && bccomp((string) $existing->amount, (string) $data['amount'], 2) === 0
                        && $existing->billing_period === $data['billing_period']
                        && $existing->utility_type === ($data['utility_type'] ?? null);
                    if (! $matches) {
                        throw ValidationException::withMessages([
                            'client_uuid' => ['This charge request reference has already been used for different charge details.'],
                        ]);
                    }

                    return [$existing, true];
                }
            }

            $paidInvoiceExists = Invoice::where('lease_id', $lockedLease->id)
                ->where('billing_period', $data['billing_period'])
                ->where('status', Invoice::PAID)
                ->exists();
            if ($paidInvoiceExists) {
                throw ValidationException::withMessages([
                    'billing_period' => ['This billing period is already paid. Choose a different billing period for the new charge.'],
                ]);
            }

            $charge = PendingCharge::create([
                'lease_id' => $lockedLease->id,
                'category' => $data['category'],
                'description' => $data['description'] ?? null,
                'amount' => $data['amount'],
                'status' => 'pending',
                'client_uuid' => $data['client_uuid'] ?? null,
                'billing_period' => $data['billing_period'],
                'utility_type' => $data['utility_type'] ?? null,
            ]);

            return [$charge, false];
        });

        if (! $idempotent) {
            ActivityLogger::log('charge.created', $charge, ['lease_id' => $lease->id, 'billing_period' => $charge->billing_period]);
            $charge->loadMissing('lease.tenant');
            if ($charge->lease?->tenant_id) {
                \App\Models\Notification::create([
                    'user_id' => $charge->lease->tenant_id,
                    'type' => 'charge.created',
                    'title' => 'Additional charge added',
                    'body' => 'A charge of PHP '.number_format((float) $charge->amount, 2).' was added to your '.$charge->billing_period.' billing period.'.($charge->description ? ' '.$charge->description : ''),
                    'data' => ['charge_id' => $charge->id, 'lease_id' => $charge->lease_id, 'invoice_id' => $charge->invoice_id, 'period' => $charge->billing_period],
                ]);
            }
        }

        return response()->json(['charge' => $charge, 'idempotent' => $idempotent], $idempotent ? 200 : 201);
    }

    public function voidCharge(Request $request, PendingCharge $charge)
    {
        abort_unless($request->user()->isAdmin() || $request->user()->can('charge', $charge->lease), 403);

        if ($charge->status !== 'pending') {
            throw ValidationException::withMessages([
                'charge' => 'Only pending charges can be voided.',
            ]);
        }

        $charge->update(['status' => 'voided']);
        ActivityLogger::log('charge.voided', $charge);
        $charge->loadMissing('lease.tenant');
        if ($charge->lease?->tenant_id) {
            \App\Models\Notification::create([
                'user_id' => $charge->lease->tenant_id,
                'type' => 'charge.voided',
                'title' => 'Additional charge removed',
                'body' => 'A pending charge of PHP '.number_format((float) $charge->amount, 2).' for '.$charge->billing_period.' was voided.'.($charge->description ? ' '.$charge->description : ''),
                'data' => ['charge_id' => $charge->id, 'lease_id' => $charge->lease_id, 'period' => $charge->billing_period],
            ]);
        }

        return response()->json(['charge' => $charge->fresh()]);
    }
}

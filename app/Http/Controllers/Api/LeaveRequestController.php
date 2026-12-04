<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LeaveRequestResource;
use App\Models\Lease;
use App\Models\LeaveRequest;
use App\Models\Notification;
use App\Services\ActivityLogger;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveRequestController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = LeaveRequest::query()->with(['tenant:id,name', 'lease.room:id,title,room_number']);
        if ($user->isTenant()) $query->where('tenant_id', $user->id);
        elseif ($user->isLandlord()) $query->where('landlord_id', $user->id);
        else abort(403);

        return LeaveRequestResource::collection($query->latest()->paginate(30));
    }

    public function store(Request $request, Lease $lease)
    {
        abort_unless($request->user()->isTenant() && (int) $lease->tenant_id === (int) $request->user()->id, 404);
        $data = $request->validate([
            'request_type' => ['required', 'in:early_termination,end_of_lease'],
            'requested_move_out_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:5000'],
            'message' => ['nullable', 'string', 'max:5000'],
        ]);

        $created = DB::transaction(function () use ($request, $lease, $data) {
            Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();
            $locked = Lease::query()->with('room')->whereKey($lease->id)->firstOrFail();
            abort_unless((int) $locked->tenant_id === (int) $request->user()->id
                && (int) $locked->room?->landlord_id === (int) $locked->landlord_id, 404);
            $today = BusinessTime::date();
            $date = $data['requested_move_out_date'];
            if ($locked->status !== 'active' || $locked->start_date->toDateString() > $today
                || ($locked->end_date && $locked->end_date->toDateString() < $today)) {
                throw ValidationException::withMessages(['lease' => 'A leave request requires a current active lease.']);
            }
            if ($date < $today || $date < $locked->start_date->toDateString()) {
                throw ValidationException::withMessages(['requested_move_out_date' => 'Choose a move-out date within the current lease period.']);
            }
            if ($data['request_type'] === 'early_termination'
                && $locked->end_date && $date >= $locked->end_date->toDateString()) {
                throw ValidationException::withMessages(['requested_move_out_date' => 'An early termination date must be before the scheduled lease end date.']);
            }
            if ($data['request_type'] === 'end_of_lease'
                && (! $locked->end_date || $date !== $locked->end_date->toDateString())) {
                throw ValidationException::withMessages(['requested_move_out_date' => 'An end-of-lease notice must use the scheduled lease end date.']);
            }
            $existing = LeaveRequest::query()->where('lease_id', $locked->id)
                ->whereIn('status', [LeaveRequest::PENDING, LeaveRequest::APPROVED])->exists();
            if ($existing) throw ValidationException::withMessages(['lease' => 'There is already an open leave request for this lease.']);

            $leave = LeaveRequest::create([
                'lease_id' => $locked->id,
                'tenant_id' => $locked->tenant_id,
                'landlord_id' => $locked->landlord_id,
                'request_type' => $data['request_type'],
                'requested_move_out_date' => $date,
                'reason' => $data['reason'] ?? null,
                'message' => $data['message'] ?? null,
                'status' => LeaveRequest::PENDING,
            ]);
            $this->notify($locked->landlord_id, 'leave_request.submitted', 'New Leave Request',
                ($request->user()->name ?: 'A tenant').' submitted a leave request for '.($locked->room?->title ?: 'a rental listing').' with a requested move-out date of '.$date.'.', $leave);
            ActivityLogger::log('leave_request.submitted', $leave, ['lease_id' => $locked->id]);
            return $leave;
        });

        return (new LeaveRequestResource($created->load(['tenant:id,name', 'lease.room:id,title,room_number'])))->response()->setStatusCode(201);
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest)
    {
        abort_unless($request->user()->isTenant() && (int) $leaveRequest->tenant_id === (int) $request->user()->id, 404);
        $leave = DB::transaction(function () use ($leaveRequest) {
            $leave = LeaveRequest::query()->whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail();
            if ($leave->status !== LeaveRequest::PENDING) {
                throw ValidationException::withMessages(['request' => 'Only pending leave requests can be cancelled.']);
            }
            $leave->update(['status' => LeaveRequest::CANCELLED, 'cancelled_at' => now()]);
            $this->notify($leave->landlord_id, 'leave_request.cancelled', 'Leave Request Cancelled',
                'A tenant cancelled a pending leave request.', $leave);
            ActivityLogger::log('leave_request.cancelled', $leave, ['lease_id' => $leave->lease_id]);
            return $leave;
        });
        return new LeaveRequestResource($leave->load(['tenant:id,name', 'lease.room:id,title,room_number']));
    }

    public function respond(Request $request, LeaveRequest $leaveRequest)
    {
        abort_unless($request->user()->isLandlord() && (int) $leaveRequest->landlord_id === (int) $request->user()->id, 404);
        $data = $request->validate([
            'status' => ['required', 'in:approved,rejected'],
            'agreed_move_out_date' => ['required_if:status,approved', 'nullable', 'date_format:Y-m-d'],
            'landlord_response' => ['required_if:status,rejected', 'nullable', 'string', 'max:5000'],
        ]);
        $leave = DB::transaction(function () use ($leaveRequest, $data) {
            $leave = LeaveRequest::query()->whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail();
            $lease = Lease::query()->whereKey($leave->lease_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $leave->landlord_id === (int) $lease->landlord_id, 404);
            if ($leave->status !== LeaveRequest::PENDING || $lease->status !== 'active') {
                throw ValidationException::withMessages(['request' => 'This request is no longer pending for an active lease.']);
            }
            $date = $data['agreed_move_out_date'] ?? null;
            if ($data['status'] === LeaveRequest::APPROVED) {
                $today = BusinessTime::date();
                if (! $date || $date < $today || $date < $lease->start_date->toDateString()
                    || ($lease->end_date && $date > $lease->end_date->toDateString())
                    || ($leave->request_type === 'end_of_lease' && $date !== $lease->end_date?->toDateString())
                    || ($leave->request_type === 'early_termination' && $lease->end_date && $date >= $lease->end_date->toDateString())) {
                    throw ValidationException::withMessages(['agreed_move_out_date' => 'The agreed date must follow the selected request type and fall within the lease period.']);
                }
            }
            $leave->update([
                'status' => $data['status'],
                'agreed_move_out_date' => $date,
                'landlord_response' => $data['landlord_response'] ?? null,
                'responded_at' => now(),
            ]);
            $this->notify($leave->tenant_id, 'leave_request.'.$data['status'],
                $data['status'] === LeaveRequest::APPROVED ? 'Leave Request Approved' : 'Leave Request Rejected',
                $data['status'] === LeaveRequest::APPROVED
                    ? 'Your agreed move-out date is '.$date.'. Your lease remains active until it is ended through the normal process.'
                    : 'Your leave request was rejected: '.($data['landlord_response'] ?? ''), $leave);
            ActivityLogger::log('leave_request.'.$data['status'], $leave, [
                'lease_id' => $lease->id,
                'agreed_move_out_date' => $date,
            ]);
            return $leave;
        });
        return new LeaveRequestResource($leave->load(['tenant:id,name', 'lease.room:id,title,room_number']));
    }

    private function notify(int $userId, string $type, string $title, string $body, LeaveRequest $leave): void
    {
        Notification::create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => ['leave_request_id' => $leave->id, 'lease_id' => $leave->lease_id, 'room_id' => $leave->lease?->room_id],
        ]);
    }
}

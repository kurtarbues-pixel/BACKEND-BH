<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lease;
use App\Models\RentalReview;
use App\Models\RentalReviewReport;
use App\Services\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;

class RentalReviewController extends Controller
{
    public function forRoom(Request $request, int $room)
    {
        $query = RentalReview::with('tenant:id,name')
            ->where('room_id', $room)
            ->where('status', 'published')
            ->whereHas('lease', fn ($lease) => $lease->where('status', 'ended'))
            ->latest();
        $reviews = $query->paginate(20);
        if ($request->user()) {
            $reviews->getCollection()->each(function (RentalReview $review) use ($request) {
                $review->setAttribute('reported_by_user', $review->reports()->where('reported_by', $request->user()->id)->exists());
            });
        }
        return $reviews;
    }

    public function mine(Request $request)
    {
        abort_unless($request->user()->isTenant(), 403);
        $leases = Lease::with(['room:id,room_number,title'])->where('tenant_id', $request->user()->id)->latest()->get();
        $existing = RentalReview::where('tenant_id', $request->user()->id)->get()->keyBy('lease_id');
        return response()->json(['data' => $leases->map(fn ($lease) => [
            'lease' => $lease, 'review' => $existing->get($lease->id),
        ])]);
    }

    public function store(Request $request, Lease $lease)
    {
        abort_unless($request->user()->isTenant() && $lease->tenant_id === $request->user()->id, 404);
        $data = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'review' => ['required', 'string', 'min:10', 'max:3000']]);
        $review = DB::transaction(function () use ($lease, $request, $data) {
            $locked = Lease::whereKey($lease->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'ended') {
                throw ValidationException::withMessages(['lease' => 'You can review a room after your lease has ended.']);
            }
            if ($locked->review()->exists()) {
                throw ValidationException::withMessages(['lease' => 'You have already reviewed this rental.']);
            }

            $review = RentalReview::create([
                'lease_id' => $locked->id,
                'room_id' => $locked->room_id,
                'tenant_id' => $request->user()->id,
                'status' => 'published',
                ...$data,
            ]);
            ActivityLogger::log('review.published', $review, ['room_id' => $locked->room_id]);
            return $review;
        });

        return response()->json($review, 201);
    }

    public function report(Request $request, RentalReview $review)
    {
        abort_unless($request->user()->isTenant() || $request->user()->isLandlord(), 403);
        if ($review->tenant_id === $request->user()->id) {
            throw ValidationException::withMessages(['review' => 'You cannot report your own review.']);
        }
        if ($review->status !== 'published') {
            throw ValidationException::withMessages(['review' => 'Only published reviews can be reported.']);
        }

        $data = $request->validate([
            'reason' => ['required', 'in:spam,abusive,false_information,privacy,other'],
            'details' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $report = DB::transaction(function () use ($review, $request, $data) {
                $lockedReview = RentalReview::whereKey($review->id)->lockForUpdate()->firstOrFail();
                if ($lockedReview->status !== 'published') {
                    throw ValidationException::withMessages(['review' => 'Only published reviews can be reported.']);
                }
                if ($lockedReview->reports()->where('reported_by', $request->user()->id)->exists()) {
                    throw ValidationException::withMessages(['review' => 'You have already reported this review.']);
                }
                $report = RentalReviewReport::create([
                    'review_id' => $lockedReview->id,
                    'reported_by' => $request->user()->id,
                    'reason' => $data['reason'],
                    'details' => $data['details'] ?? null,
                ]);
                ActivityLogger::log('review.reported', $report, ['review_id' => $lockedReview->id]);
                return $report;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['review' => 'You have already reported this review.']);
        }

        return response()->json(['message' => 'Report sent to Admin for review.', 'report' => $report], 201);
    }

    public function index(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);
        return RentalReview::with(['tenant:id,name', 'room:id,room_number,title', 'reports.reporter:id,name'])->withCount('reports')->latest()->paginate(30);
    }

    public function moderate(Request $request, RentalReview $review)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate(['status' => ['required', 'in:published,hidden']]);
        $review->update(['status' => $data['status'], 'moderated_by' => $request->user()->id, 'moderated_at' => now()]);
        ActivityLogger::log($data['status'] === 'hidden' ? 'review.hidden' : 'review.published', $review, ['status' => $data['status']]);
        return response()->json($review->fresh(['tenant:id,name', 'room:id,room_number,title']));
    }

    public function resolveReport(Request $request, RentalReviewReport $report)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'resolution' => ['required', 'in:dismiss,hide_review'],
            'moderator_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $report = DB::transaction(function () use ($request, $report, $data) {
            $locked = RentalReviewReport::with('review')->whereKey($report->id)->lockForUpdate()->firstOrFail();
            if ($data['resolution'] === 'hide_review' && $locked->review->status !== 'hidden') {
                $locked->review->update(['status' => 'hidden', 'moderated_by' => $request->user()->id, 'moderated_at' => now()]);
                ActivityLogger::log('review.hidden', $locked->review, ['report_id' => $locked->id]);
            }
            $locked->update([
                'status' => 'resolved',
                'resolution' => $data['resolution'],
                'moderator_note' => $data['moderator_note'] ?? null,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
            ActivityLogger::log('review.report.resolved', $locked, ['resolution' => $data['resolution']]);
            return $locked->fresh(['review.room:id,room_number,title', 'review.tenant:id,name', 'reporter:id,name', 'reviewer:id,name']);
        });

        return response()->json($report);
    }
}

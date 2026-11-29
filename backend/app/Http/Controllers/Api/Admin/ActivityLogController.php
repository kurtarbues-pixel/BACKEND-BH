<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:160'],
            'actor' => ['nullable', 'string', 'max:120'],
            'role' => ['nullable', 'string', 'in:admin,landlord,tenant,staff'],
            'activity_type' => ['nullable', 'string', 'max:160'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $query = ActivityLog::query()->with('user.role');
        $loginActions = ['auth.login', 'auth.logout'];

        if (($filters['activity_type'] ?? null) === 'login') {
            $query->whereIn('action', $loginActions);
        } elseif (($filters['activity_type'] ?? null) === 'all') {
            // Explicitly include login activity only when requested.
        } elseif (! empty($filters['activity_type'])) {
            $query->where('action', $filters['activity_type']);
        } else {
            // Keep frequent sign-in events out of the default view while retaining
            // them in the database and making them available through a filter.
            $query->whereNotIn('action', $loginActions);
        }

        if (! empty($filters['actor'])) {
            $actor = trim($filters['actor']);
            $query->whereHas('user', fn ($userQuery) => $userQuery
                ->where('name', 'like', '%'.$actor.'%')
                ->orWhere('email', 'like', '%'.$actor.'%'));
        }

        if (! empty($filters['role'])) {
            $query->whereHas('user.role', fn ($roleQuery) => $roleQuery->where('name', $filters['role']));
        }

        if (! empty($filters['search'])) {
            $term = trim($filters['search']);
            $query->where(function ($searchQuery) use ($term) {
                $searchQuery->where('action', 'like', '%'.$term.'%')
                    ->orWhere('subject_type', 'like', '%'.$term.'%')
                    ->orWhere('subject_id', 'like', '%'.$term.'%')
                    ->orWhereRaw('CAST(properties AS CHAR) LIKE ?', ['%'.$term.'%'])
                    ->orWhereHas('user', fn ($userQuery) => $userQuery
                        ->where('name', 'like', '%'.$term.'%')
                        ->orWhere('email', 'like', '%'.$term.'%'));
            });
        }

        if (! empty($filters['date_from'])) {
            $from = CarbonImmutable::parse($filters['date_from'], BusinessTime::timezone())->startOfDay()->utc();
            $query->where('created_at', '>=', $from);
        }

        if (! empty($filters['date_to'])) {
            $to = CarbonImmutable::parse($filters['date_to'], BusinessTime::timezone())->endOfDay()->utc();
            $query->where('created_at', '<=', $to);
        }

        $logs = $query
            ->latest()
            ->paginate((int) ($filters['per_page'] ?? 30));

        $actions = ActivityLog::query()->select('action')->distinct()->orderBy('action')->pluck('action');

        return response()->json([
            'data' => $logs->map(fn (ActivityLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'user' => $log->user?->toAuthArray(),
                'subject_type' => $log->subject_type,
                'subject_id' => $log->subject_id,
                'properties' => $log->properties,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at,
            ])->values(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'actions' => $actions,
            ],
        ]);
    }
}

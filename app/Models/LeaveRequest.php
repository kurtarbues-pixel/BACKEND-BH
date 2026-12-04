<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveRequest extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';
    public const COMPLETED = 'completed';

    protected $fillable = [
        'lease_id', 'tenant_id', 'landlord_id', 'request_type',
        'requested_move_out_date', 'agreed_move_out_date', 'reason', 'message',
        'status', 'landlord_response', 'responded_at', 'cancelled_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'requested_move_out_date' => 'date',
            'agreed_move_out_date' => 'date',
            'responded_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function lease(): BelongsTo { return $this->belongsTo(Lease::class); }
    public function tenant(): BelongsTo { return $this->belongsTo(User::class, 'tenant_id'); }
    public function landlord(): BelongsTo { return $this->belongsTo(User::class, 'landlord_id'); }
}

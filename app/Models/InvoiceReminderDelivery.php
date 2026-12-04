<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceReminderDelivery extends Model
{
    protected $fillable = [
        'invoice_id', 'tenant_id', 'notification_id', 'stage', 'due_date', 'balance_at_delivery',
    ];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'balance_at_delivery' => 'decimal:2'];
    }

    public function invoice(): BelongsTo { return $this->belongsTo(Invoice::class); }
    public function tenant(): BelongsTo { return $this->belongsTo(User::class, 'tenant_id'); }
    public function notification(): BelongsTo { return $this->belongsTo(Notification::class); }
}

<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Models\Invoice;
use App\Support\BusinessTime;

class LeaseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $upfrontInvoices = $this->status === 'draft' && $this->agreement_status === 'accepted'
            ? $this->invoices()->whereIn('invoice_type', [Invoice::FIRST_MONTH_RENT, Invoice::SECURITY_DEPOSIT, Invoice::RESERVATION_FEE, Invoice::OTHER_UPFRONT])->get(['total_amount_due', 'amount_paid'])
            : collect();
        $upfrontBalance = $upfrontInvoices->reduce(fn ($total, $invoice) => $total + max(0, (float) $invoice->total_amount_due - (float) $invoice->amount_paid), 0.0);
        $upfrontState = null;
        if ($this->status === 'draft' && $this->agreement_status === 'accepted') {
            $upfrontState = $upfrontBalance > 0 ? 'awaiting_payment'
                : ($this->start_date?->toDateString() > BusinessTime::date() ? 'scheduled' : 'ready');
        }

        return [
            'id' => $this->id,
            'room_id' => $this->room_id,
            'inquiry_id' => $this->inquiry_id,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'monthly_rent' => $this->monthly_rent,
            'reserved_spaces' => max(1, (int) ($this->reserved_spaces ?: 1)),
            'outstanding_balance' => number_format((float) ($this->invoices()->selectRaw('COALESCE(SUM(total_amount_due - amount_paid), 0) as balance')->value('balance') ?? 0), 2, '.', ''),
            'status' => $this->status,
            'agreement_status' => $this->agreement_status,
            'agreement_accepted_at' => $this->agreement_accepted_at,
            'agreement_snapshot' => $this->agreementSnapshot(),
            'upfront_payment_state' => $upfrontState,
            'upfront_payment_balance' => number_format($upfrontBalance, 2, '.', ''),
            'room' => $this->whenLoaded('room', fn () => new RoomResource($this->room)),
            'tenant' => $this->whenLoaded('tenant', fn () => $this->tenant->toAuthArray()),
            'landlord' => $this->whenLoaded('landlord', fn () => $this->landlord->toAuthArray()),
            'charges' => $this->whenLoaded('charges', fn () => $this->charges->map(fn ($charge) => [
                'id' => $charge->id,
                'category' => $charge->category,
                'description' => $charge->description,
                'utility_type' => $charge->utility_type,
                'billing_period' => $charge->billing_period,
                'amount' => $charge->amount,
                'status' => $charge->status,
                'invoice_id' => $charge->invoice_id,
                'created_at' => $charge->created_at,
            ])),
        ];
    }
}

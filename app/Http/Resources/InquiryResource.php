<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InquiryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'message' => $this->message,
            'renter_type' => $this->renter_type,
            'occupant_arrangement' => $this->occupant_arrangement,
            'occupant_count' => $this->occupant_count,
            'expected_length_of_stay' => $this->expected_length_of_stay,
            'requested_spaces' => max(1, (int) ($this->requested_spaces ?: 1)),
            'desired_start_date' => $this->desired_start_date?->toDateString(),
            'desired_end_date' => $this->desired_end_date?->toDateString(),
            'status' => ucfirst($this->status),
            'offer_expires_at' => $this->offer_expires_at,
            'lease_id' => $this->whenLoaded('lease', fn () => $this->lease?->id),
            'decision_reason' => $this->decision_reason,
            'room' => $this->whenLoaded('room', fn () => new RoomResource($this->room)),
            'tenant' => $this->whenLoaded('tenant', fn () => $this->tenant->toAuthArray()),
            'created_at' => $this->created_at,
        ];
    }
}

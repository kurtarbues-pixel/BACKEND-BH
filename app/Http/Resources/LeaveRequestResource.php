<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $lease = $this->lease;
        $room = $lease?->room;

        return [
            'id' => $this->id,
            'lease_id' => $this->lease_id,
            'tenant_id' => $this->tenant_id,
            'landlord_id' => $this->landlord_id,
            'request_type' => $this->request_type,
            'requested_move_out_date' => $this->requested_move_out_date?->toDateString(),
            'agreed_move_out_date' => $this->agreed_move_out_date?->toDateString(),
            'reason' => $this->reason,
            'message' => $this->message,
            'status' => $this->status,
            'landlord_response' => $this->landlord_response,
            'responded_at' => $this->responded_at?->toISOString(),
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'tenant' => $this->whenLoaded('tenant', fn () => [
                'id' => $this->tenant?->id,
                'name' => $this->tenant?->name,
            ]),
            'lease' => $lease ? [
                'id' => $lease->id,
                'start_date' => $lease->start_date?->toDateString(),
                'end_date' => $lease->end_date?->toDateString(),
                'monthly_rent' => $lease->monthly_rent,
                'room' => $room ? [
                    'id' => $room->id,
                    'title' => $room->title,
                    'room_number' => $room->room_number,
                ] : null,
            ] : null,
        ];
    }
}

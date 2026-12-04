<?php

namespace App\Http\Resources;

use App\Services\RoomAvailabilityService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RoomResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $currentLeases = $this->resource->relationLoaded('currentLeases')
            ? $this->currentLeases
            : $this->currentLeases()->with('tenant:id,name')->get();
        $currentOccupancyCount = $currentLeases->count();
        $capacity = app(RoomAvailabilityService::class)->capacitySummary($this->resource);
        $arrangement = $this->rental_arrangement ?? 'entire_room';
        $displayStatus = $this->status === 'maintenance' ? 'maintenance'
            : ($capacity['available_spaces'] === 0 ? ($capacity['occupied_spaces'] > 0 ? 'occupied' : 'reserved') : 'available');
        $maySeeTenants = $request->user()?->isLandlord() && $this->landlord_id === $request->user()->id;
        $occupants = $maySeeTenants ? $currentLeases->map(fn ($lease) => [
            'id' => $lease->id,
            'start_date' => $lease->start_date?->toDateString(),
            'end_date' => $lease->end_date?->toDateString(),
            'monthly_rent' => $lease->monthly_rent,
            'status' => $lease->status,
            'tenant' => $lease->tenant ? ['name' => $lease->tenant->name] : null,
        ])->values() : null;

        return [
            'id' => $this->id,
            'room_number' => $this->room_number ?? '',
            'title' => $this->title,
            'type' => $this->type,
            'capacity' => $this->capacity,
            'rental_arrangement' => $arrangement,
            'maximum_capacity' => $this->capacity,
            'occupied_spaces' => $capacity['occupied_spaces'],
            'reserved_spaces' => $capacity['reserved_spaces'],
            'available_spaces' => $capacity['available_spaces'],
            'description' => $this->description,
            'location' => $this->formattedLocation(),
            'province' => $this->province,
            'province_code' => $this->province_code,
            'province_type' => $this->province_type,
            'city_municipality' => $this->city_municipality,
            'city_municipality_code' => $this->city_municipality_code,
            'barangay' => $this->barangay,
            'barangay_code' => $this->barangay_code,
            'street_landmark' => $this->street_landmark ?: $this->location,
            'price' => $this->price,
            'amenities' => $this->amenities ?? [],
            'status' => $displayStatus,
            'occupancy_status' => $capacity['occupied_spaces'] > 0 ? 'occupied' : 'vacant',
            'current_tenant_count' => $currentOccupancyCount,
            'is_reserved' => $displayStatus === 'reserved',
            'average_rating' => number_format((float) $this->reviews()->where('status', 'published')->whereHas('lease', fn ($lease) => $lease->where('status', 'ended'))->avg('rating'), 1, '.', ''),
            'review_count' => $this->reviews()->where('status', 'published')->whereHas('lease', fn ($lease) => $lease->where('status', 'ended'))->count(),
            'landlord_id' => $request->user()?->isAdmin() || $request->user()?->isLandlord() ? $this->landlord_id : null,
            'landlord' => $this->whenLoaded('landlord', fn () => [
                'id' => $this->landlord->id,
                'name' => $this->landlord->name,
                'email' => $request->user() ? $this->landlord->email : null,
                'phone' => $request->user() ? $this->landlord->phone : null,
            ]),
            'current_leases' => $this->when($maySeeTenants, $occupants),
            'active_lease' => $this->when($maySeeTenants, $occupants?->first()),
            'images' => $this->whenLoaded('images', fn () => $this->images->map(fn ($image) => [
                'id' => $image->id,
                'url' => $image->url,
            ])),
            'created_at' => $this->created_at,
        ];
    }
}

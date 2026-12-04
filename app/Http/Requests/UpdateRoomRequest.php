<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() || ($this->user()?->can('update', $this->route('room')) ?? false);
    }

    public function rules(): array
    {
        return [
            'room_number' => ['sometimes', 'nullable', 'string', 'max:20'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:50'],
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'rental_arrangement' => ['sometimes', 'in:entire_room,individual_space'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'location' => ['sometimes', 'required_without:street_landmark', 'string', 'max:255'],
            'province' => ['nullable', 'required_with:province_code,province_type,city_municipality,city_municipality_code,barangay,barangay_code,street_landmark', 'string', 'max:100'],
            'province_code' => ['nullable', 'required_if:province_type,province,region', 'string', 'max:20'],
            'province_type' => ['nullable', 'required_with:province,province_code,city_municipality,city_municipality_code,barangay,barangay_code,street_landmark', 'in:province,region,independent'],
            'city_municipality' => ['nullable', 'required_with:province,province_code,province_type,city_municipality_code,barangay,barangay_code,street_landmark', 'string', 'max:100'],
            'city_municipality_code' => ['nullable', 'required_with:province,province_code,province_type,city_municipality,barangay,barangay_code,street_landmark', 'string', 'max:20'],
            'barangay' => ['nullable', 'required_with:province,province_code,province_type,city_municipality,city_municipality_code,barangay_code,street_landmark', 'string', 'max:100'],
            'barangay_code' => ['nullable', 'required_with:province,province_code,province_type,city_municipality,city_municipality_code,barangay,street_landmark', 'string', 'max:20'],
            'street_landmark' => ['nullable', 'required_with:province,province_code,province_type,city_municipality,city_municipality_code,barangay,barangay_code', 'string', 'max:255'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0.01'],
            'amenities' => ['nullable', 'array'],
            'amenities.*' => ['string', 'max:100'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $room = $this->route('room');
            $arrangement = $this->input('rental_arrangement', $room?->rental_arrangement ?? 'entire_room');
            $capacity = $this->input('capacity', $room?->capacity);
            if ($arrangement === 'individual_space' && (! is_numeric($capacity) || (int) $capacity < 1)) {
                $validator->errors()->add('capacity', 'Maximum capacity is required for individual space rentals.');
            }
            if ($room && $this->exists('rental_arrangement') && $arrangement !== ($room->rental_arrangement ?? 'entire_room')
                && ($room->leases()->whereIn('status', ['active', 'draft'])->exists())) {
                $validator->errors()->add('rental_arrangement', 'Rental arrangement cannot be changed while active or draft leases exist.');
            }
        });
    }
}

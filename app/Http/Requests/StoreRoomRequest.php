<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', \App\Models\Room::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'room_number' => ['nullable', 'string', 'max:20'],
            'title' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:50'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'rental_arrangement' => ['sometimes', 'in:entire_room,individual_space'],
            'description' => ['nullable', 'string', 'max:10000'],
            'location' => ['nullable', 'required_without:street_landmark', 'string', 'max:255'],
            'province' => ['nullable', 'required_with:city_municipality,barangay,street_landmark', 'string', 'max:100'],
            'province_code' => ['nullable', 'required_if:province_type,province,region', 'string', 'max:20'],
            'province_type' => ['nullable', 'required_with:province', 'in:province,region,independent'],
            'city_municipality' => ['nullable', 'required_with:province,barangay,street_landmark', 'string', 'max:100'],
            'city_municipality_code' => ['nullable', 'required_with:city_municipality', 'string', 'max:20'],
            'barangay' => ['nullable', 'required_with:province,city_municipality,street_landmark', 'string', 'max:100'],
            'barangay_code' => ['nullable', 'required_with:barangay', 'string', 'max:20'],
            'street_landmark' => ['nullable', 'required_with:province,city_municipality,barangay', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0.01'],
            'amenities' => ['nullable', 'array'],
            'amenities.*' => ['string', 'max:100'],
            'status' => ['nullable', 'in:available,maintenance'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->input('rental_arrangement', 'entire_room') === 'individual_space' && ! $this->filled('capacity')) {
                $validator->errors()->add('capacity', 'Maximum capacity is required for individual space rentals.');
            }
        });
    }
}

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
}

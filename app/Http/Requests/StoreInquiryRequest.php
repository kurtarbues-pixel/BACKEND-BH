<?php

namespace App\Http\Requests;

use App\Models\Inquiry;
use App\Models\Room;
use App\Support\BusinessTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreInquiryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Inquiry::class) ?? false;
    }

    public function rules(): array
    {
        $room = $this->route('room');
        $isIndividualSpace = $room instanceof Room && $room->rental_arrangement === 'individual_space';

        return [
            'message' => ['nullable', 'string', 'max:2000'],
            'renter_type' => ['required', 'in:student,working_professional,self_employed,other'],
            'occupant_arrangement' => ['required', 'in:alone,family,friends,other'],
            'requested_spaces' => ['required', 'integer', 'min:1', 'max:100'],
            'occupant_count' => $isIndividualSpace ? ['required', 'integer', 'min:1', 'max:100'] : ['prohibited'],
            'desired_start_date' => [
                'required', 'date_format:Y-m-d',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value && is_string($value) && $value < BusinessTime::date()) {
                        $fail('The desired start date must be today or later in Philippine time.');
                    }
                },
            ],
            'desired_end_date' => ['nullable', 'date', 'after_or_equal:desired_start_date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $room = $this->route('room');
            if (! $room instanceof Room) return;

            $arrangement = $this->input('occupant_arrangement');
            $countField = $room->rental_arrangement === 'individual_space' ? 'occupant_count' : 'requested_spaces';
            $count = $this->input($countField);
            if (! is_numeric($count) || (int) $count != $count) return;
            $count = (int) $count;

            if ($arrangement === 'alone' && $count !== 1) {
                $validator->errors()->add('occupant_arrangement', 'Alone must be selected with exactly 1 occupant.');
            } elseif (in_array($arrangement, ['family', 'friends'], true) && $count < 2) {
                $validator->errors()->add('occupant_arrangement', ucfirst($arrangement).' must include at least 2 occupants.');
            }
        });
    }
}

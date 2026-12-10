<?php

namespace App\Http\Requests\Api\V1\WaitingList;

use App\Rules\FullName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWaitingListEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The patient is `patient_id`, or `patient_name` and `phone` — found by
     * phone if the clinic knows them, created if not, as a booking does —
     * and the visit type, since whether the day is full depends on it.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'patient_id' => ['nullable', 'integer'],
            // A name typed for a new patient: three parts. A patient picked by
            // id keeps the name already on file.
            'patient_name' => [
                'required_without:patient_id', 'nullable', 'string', 'max:255',
                Rule::when(! $this->filled('patient_id'), [new FullName]),
            ],
            'phone' => ['required_without:patient_id', 'nullable', 'string', 'max:32'],
            // Somebody new on a number that already has patients, as on
            // POST /bookings.
            'new_patient' => ['nullable', 'boolean'],
            // Required: "full" depends on how long the visit is.
            'visit_type_id' => ['required', 'integer'],
        ];
    }
}

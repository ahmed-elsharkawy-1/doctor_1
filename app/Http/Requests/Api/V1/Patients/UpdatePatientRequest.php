<?php

namespace App\Http\Requests\Api\V1\Patients;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Both fields every time: the patient page edits them together.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return self::detailRules();
    }

    /**
     * Shared with the web patient page, so the two accept the same input.
     *
     * @return array<string, list<mixed>>
     */
    public static function detailRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:32'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }
}

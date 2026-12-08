<?php

namespace App\Http\Requests\Api\V1\Patients;

use App\Models\Patient;
use App\Rules\FullName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;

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
        return self::detailRules($this->currentName());
    }

    /** The name on file, so leaving it as it is never trips the rule. */
    private function currentName(): ?string
    {
        $clinic = $this->attributes->get('clinic');

        return $clinic === null ? null : Patient::query()
            ->where('clinic_id', $clinic->id)
            ->whereKey((int) $this->route('patient'))
            ->value('name');
    }

    /**
     * Shared with the web patient page, so the two accept the same input.
     *
     * A name being changed must be in three parts, like a new patient's. The
     * name already on file passes as it is, so correcting only the phone of
     * a patient saved with a short name still works.
     *
     * @param  string|null  $currentName  the name on file now; null when the
     *                                    patient is not this clinic's, which
     *                                    the controller answers with a 404
     * @return array<string, list<mixed>>
     */
    public static function detailRules(?string $currentName): array
    {
        return [
            'name' => [
                'required', 'string', 'max:255',
                Rule::when(
                    static fn (Fluent $input): bool => $currentName !== null
                        && trim((string) $input->get('name')) !== trim($currentName),
                    [new FullName],
                ),
            ],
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

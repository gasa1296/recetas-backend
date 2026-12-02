<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\JsonValidationResponse;
use App\Models\Specialty;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SpecialtyRequest extends FormRequest
{
    use JsonValidationResponse;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $specialtyId = Specialty::where('user_id', auth()->id())->value('id');

        return [
            'name' => ['required', 'string', 'max:255'],
            'identification' => ['required', 'array'],
            'identification.medic_society' => [
                'required',
                'string',
                'max:255',
                Rule::unique('specialties', 'identification->medic_society')->ignore($specialtyId),
            ],
            'identification.medic_registration' => [
                'required',
                'numeric',
                'digits:7',
                Rule::unique('specialties', 'identification->medic_registration')->ignore($specialtyId),
            ],
        ];
    }

    /**
     * Custom attribute names for validation errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => __('validation.attributes.specialty_name'),
            'identification' => __('validation.attributes.specialty.identification'),
            'identification.medic_society' => __('validation.attributes.specialty.identification.medic_society'),
            'identification.medic_registration' => __('validation.attributes.specialty.identification.medic_registration'),
        ];
    }
}

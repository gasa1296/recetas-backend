<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\JsonValidationResponse;
use App\Models\Prescription;
use App\Rules\ValidBase64Image;
use Illuminate\Foundation\Http\FormRequest;

class FinishPrescriptionRequest extends FormRequest
{
    use JsonValidationResponse;

    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $prescriptionParam = $this->route('prescription');
        $prescriptionDoctorSignature = null;

        if ($prescriptionParam instanceof Prescription) {
            $prescriptionDoctorSignature = $prescriptionParam->user?->saved_signature;
        } elseif (is_numeric($prescriptionParam)) {
            $prescriptionDoctorSignature = Prescription::query()
                ->with('user')
                ->find((int) $prescriptionParam)?->user?->saved_signature;
        }

        $hasSavedSignature = ! empty($prescriptionDoctorSignature) || ! empty(auth()->user()?->saved_signature);

        return [
            'signature' => [
                $hasSavedSignature ? 'nullable' : 'required',
                'string',
                new ValidBase64Image,
            ],
            'save_signature' => ['nullable', 'boolean'],
            'async' => ['nullable', 'boolean'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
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
            'signature' => __('validation.attributes.signature'),
            'save_signature' => __('validation.attributes.save_signature'),
            'override_reason' => 'justificación clínica',
        ];
    }
}

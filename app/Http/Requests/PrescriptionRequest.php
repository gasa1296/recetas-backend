<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\JsonValidationResponse;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PrescriptionRequest extends FormRequest
{
    use JsonValidationResponse;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return auth()->check();
    }

    public function prepareForValidation(): void
    {
        $pressure = $this->input('pressure');
        if ($this->has('pressure')) {
            $pressureStr = is_null($pressure) ? null : trim((string) $pressure);
            $this->merge([
                'pressure' => $pressureStr === '' ? null : $pressureStr,
            ]);
        }

        $this->merge([
            'specialty_id' => auth()->user()?->specialty?->id,
        ]);

        if (! $this->has('medicaments')) {
            return;
        }

        $rawMedicaments = $this->input('medicaments');
        if (! is_array($rawMedicaments)) {
            return;
        }

        if (empty($rawMedicaments)) {
            $this->merge(['medicaments' => []]);

            return;
        }

        $normalized = [];
        foreach ($rawMedicaments as $index => $medicament) {
            if (! is_array($medicament)) {
                $normalized[$index] = $medicament;

                continue;
            }

            $key = ! empty($medicament['id']) ? $medicament['id'] : $index;
            $normalized[$key] = [
                'id' => $medicament['id'] ?? null,
                'dosage' => $medicament['dosage'] ?? null,
                'frequency' => $medicament['frequency'] ?? null,
                'duration' => $medicament['duration'] ?? null,
                'medicament_quantity' => $medicament['medicament_quantity'] ?? null,
                'medicament_quantity_letters' => $medicament['medicament_quantity_letters'] ?? null,
                'recommended_brand' => $medicament['recommended_brand'] ?? null,
                'brand_id' => $medicament['brand_id'] ?? null,
                'laboratory_id' => $medicament['laboratory_id'] ?? null,
            ];
        }

        $this->merge(['medicaments' => $normalized]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'temp' => ['nullable', 'numeric', 'min:0'],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'height' => ['nullable', 'numeric', 'min:0'],
            'pressure' => ['nullable', 'string', 'max:20', 'regex:/^\d{2,3}(\.\d{1,2})?(\/\d{2,3}(\.\d{1,2})?)?$/'],
            'saturation' => ['nullable', 'numeric', 'min:0'],
            'ppm' => ['nullable', 'numeric', 'min:0'],
            'allergy' => ['nullable', 'string'],
            'diagnostic' => ['nullable', 'string'],
            'diet' => ['nullable', 'string'],
            'comments' => ['nullable', 'string'],
            'medicaments' => ['nullable', 'array'],
            'medicaments.*.id' => ['required_with:medicaments', 'integer', 'exists:medicaments,id'],
            'medicaments.*.dosage' => ['required_with:medicaments', 'string'],
            'medicaments.*.frequency' => ['required_with:medicaments', 'string'],
            'medicaments.*.duration' => ['required_with:medicaments', 'string'],
            'medicaments.*.medicament_quantity' => ['required_with:medicaments', 'numeric', 'min:0'],
            'medicaments.*.medicament_quantity_letters' => ['nullable', 'string'],
            'medicaments.*.recommended_brand' => ['nullable', 'string'],
            'medicaments.*.brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'medicaments.*.laboratory_id' => ['nullable', 'integer', 'exists:laboratories,id'],
            'room_id' => ['required', 'integer', Rule::exists('rooms', 'id')->where('user_id', auth()->id())],
            'specialty_id' => ['required', 'integer', Rule::exists('specialties', 'id')->where('user_id', auth()->id())],
            'patient_id' => ['required', 'integer', Rule::exists('patients', 'id')->where('user_id', auth()->id())],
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
            'temp' => __('validation.attributes.temp'),
            'weight' => __('validation.attributes.weight'),
            'height' => __('validation.attributes.height'),
            'pressure' => __('validation.attributes.pressure'),
            'saturation' => __('validation.attributes.saturation'),
            'ppm' => __('validation.attributes.ppm'),
            'allergy' => __('validation.attributes.allergy'),
            'diagnostic' => __('validation.attributes.diagnostic'),
            'diet' => __('validation.attributes.diet'),
            'comments' => __('validation.attributes.comments'),
            'medicaments' => __('validation.attributes.medicaments'),
            'medicaments.*.dosage' => __('validation.attributes.medicaments.*.dosage'),
            'medicaments.*.frequency' => __('validation.attributes.medicaments.*.frequency'),
            'medicaments.*.duration' => __('validation.attributes.medicaments.*.duration'),
            'medicaments.*.medicament_quantity' => __('validation.attributes.medicaments.*.medicament_quantity'),
            'medicaments.*.medicament_quantity_letters' => __('validation.attributes.medicaments.*.medicament_quantity_letters'),
            'medicaments.*.recommended_brand' => __('validation.attributes.medicaments.*.recommended_brand'),
            'medicaments.*.brand_id' => __('validation.attributes.medicaments.*.brand_id'),
            'medicaments.*.laboratory_id' => __('validation.attributes.medicaments.*.laboratory_id'),
            'room_id' => __('validation.attributes.room_id'),
            'specialty_id' => __('validation.attributes.specialty_id'),
            'patient_id' => __('validation.attributes.patient_id'),
        ];
    }
}

<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\JsonValidationResponse;
use App\Models\File;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PatientMediaUploadRequest extends FormRequest
{
    use JsonValidationResponse;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                'max:51200', // 50MB max
                'mimes:jpg,jpeg,png,webp,gif,bmp,mp4,mov,avi,webm,pdf',
            ],
            'category' => [
                'required',
                'string',
                Rule::in(File::VALID_CATEGORIES),
            ],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:3000'],
            'evolution_stage' => [
                'nullable',
                'string',
                Rule::in(File::VALID_STAGES),
            ],
            'meta' => [
                'nullable',
                'array',
                'max:20',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    $encoded = json_encode($value);
                    if ($encoded === false || strlen($encoded) > 8192) {
                        $fail('Los metadatos exceden el tamaño máximo permitido.');

                        return;
                    }

                    $maxDepth = static function (array $items, int $depth = 1) use (&$maxDepth): int {
                        $max = $depth;
                        foreach ($items as $item) {
                            if (is_array($item)) {
                                $max = max($max, $maxDepth($item, $depth + 1));
                            }
                        }

                        return $max;
                    };

                    if ($maxDepth($value) > 3) {
                        $fail('Los metadatos exceden la profundidad máxima permitida.');
                    }
                },
            ],
        ];
    }

    /**
     * Custom attribute names for validation errors.
     */
    public function attributes(): array
    {
        return [
            'file' => __('validation.attributes.medical_file'),
            'category' => __('validation.attributes.medical_category'),
            'title' => __('validation.attributes.title'),
            'description' => __('validation.attributes.attachment_description'),
            'evolution_stage' => __('validation.attributes.evolution_stage'),
            'meta' => __('validation.attributes.meta'),
        ];
    }
}

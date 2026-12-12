<?php

namespace App\Http\Requests;

use App\DTOs\AnalyticsFilter;
use App\Http\Requests\Concerns\JsonValidationResponse;
use Illuminate\Foundation\Http\FormRequest;

class StatisticsFilterRequest extends FormRequest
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
        return [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'room_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'period' => ['nullable', 'string', 'max:32'],
        ];
    }

    public function toFilter(): AnalyticsFilter
    {
        return AnalyticsFilter::fromValidated($this->validated(), $this->user());
    }
}

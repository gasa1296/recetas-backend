<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class ValidBase64Image implements ValidationRule
{
    private const MAX_BYTES = 2097152; // 2 MB

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            $fail('La firma debe ser una imagen PNG o JPEG válida en formato Base64.');

            return;
        }

        $raw = trim($value);
        if (preg_match('/^data:image\/(png|jpeg|jpg);base64,/i', $raw, $matches)) {
            $raw = substr($raw, strlen($matches[0]));
        } elseif (str_starts_with($raw, 'data:')) {
            $fail('El formato de imagen de la firma no es compatible; use PNG o JPEG.');

            return;
        }

        $clean = preg_replace('/\s+/', '', $raw) ?? '';
        if ($clean === '' || ! preg_match('/^[A-Za-z0-9+\/]*={0,2}$/', $clean)) {
            $fail('La firma contiene caracteres Base64 inválidos.');

            return;
        }

        $binary = base64_decode($clean, true);
        if ($binary === false || strlen($binary) === 0 || strlen($binary) > self::MAX_BYTES) {
            $fail('La imagen de la firma excede el tamaño máximo permitido o no pudo decodificarse.');

            return;
        }

        $imageInfo = @getimagesizefromstring($binary);
        if (! is_array($imageInfo) || ! in_array($imageInfo[2] ?? 0, [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            $fail('La firma decodificada no corresponde a una imagen PNG o JPEG válida.');
        }
    }
}

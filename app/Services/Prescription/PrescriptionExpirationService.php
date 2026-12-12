<?php

namespace App\Services\Prescription;

use App\Models\Medicament;
use App\Models\Prescription;
use Illuminate\Support\Carbon;

class PrescriptionExpirationService
{
    /**
     * Calculate the expiration days and date for a given prescription based on its medicaments.
     *
     * @return array{days: int, expires_at: Carbon}
     */
    public function calculateExpiration(Prescription $prescription): array
    {
        $expirationDaysConf = config('custom.prescription.expiration_days', []);
        $minDays = (int) ($expirationDaysConf['default'] ?? 30);

        foreach ($prescription->medicaments as $medicament) {
            /** @var Medicament $medicament */
            if ((bool) ($medicament->is_controlled_substance ?? false)) {
                $minDays = min($minDays, 0);
            }

            $groupRaw = trim((string) ($medicament->group ?? ''));
            $candidate = $groupRaw !== '' ? $groupRaw : (string) ($medicament->type ?? '');
            $normalizedCandidate = $this->normalize($candidate);

            if ($normalizedCandidate === '') {
                continue;
            }

            foreach ($expirationDaysConf as $family => $days) {
                if ($family === 'default') {
                    continue;
                }

                $normalizedFamily = $this->normalize((string) $family);
                if ($normalizedFamily !== '' && str_contains($normalizedCandidate, $normalizedFamily)) {
                    $minDays = min($minDays, (int) $days);
                }
            }
        }

        $expiresAt = now()->addDays($minDays)->endOfDay();

        return [
            'days' => $minDays,
            'expires_at' => $expiresAt,
        ];
    }

    protected function normalize(string $value): string
    {
        $lower = mb_strtolower(trim($value));

        return strtr($lower, [
            'á' => 'a',
            'é' => 'e',
            'í' => 'i',
            'ó' => 'o',
            'ú' => 'u',
            'ü' => 'u',
            'ñ' => 'n',
        ]);
    }
}

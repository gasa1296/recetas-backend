<?php

namespace App\Services\Patient;

use App\Http\Resources\AppointmentResource;
use App\Http\Resources\ExaminationResource;
use App\Http\Resources\PatientMediaResource;
use App\Http\Resources\PatientResource;
use App\Http\Resources\PrescriptionResource;
use App\Models\Patient;

class PatientClinicalRecordService
{
    private const RECENT_LIMIT = 20;

    /**
     * Build a 360-degree longitudinal clinical summary for a patient.
     *
     * @return array<string, mixed>
     */
    public function build(Patient $patient): array
    {
        $patient->loadCount(['prescriptions', 'examinations', 'appointments', 'media']);

        $patient->load([
            'prescriptions' => fn ($q) => $q->with(['medicaments', 'room', 'specialty', 'dispensations.items'])
                ->orderByDesc('created_at')
                ->limit(self::RECENT_LIMIT),
            'examinations' => fn ($q) => $q->withCount('files')->with('files')
                ->orderByDesc('examined_at')
                ->limit(self::RECENT_LIMIT),
            'appointments' => fn ($q) => $q->with(['room', 'specialty'])
                ->orderByDesc('starts_at')
                ->limit(self::RECENT_LIMIT),
            'media' => fn ($q) => $q->orderByDesc('created_at')
                ->limit(self::RECENT_LIMIT),
        ]);

        $vitalsTimeline = $patient->prescriptions
            ->reverse()
            ->values()
            ->map(function ($prescription): array {
                $weight = $prescription->weight !== null ? (float) $prescription->weight : null;
                $height = $prescription->height !== null ? (float) $prescription->height : null;
                $bmi = null;

                if ($weight !== null && $weight > 0 && $height !== null && $height > 0) {
                    $heightMeters = $height > 3 ? ($height / 100.0) : $height;
                    if ($heightMeters > 0) {
                        $bmi = round($weight / ($heightMeters * $heightMeters), 1);
                    }
                }

                [$systolic, $diastolic] = $this->parsePressure($prescription->pressure);

                return [
                    'prescription_id' => $prescription->id,
                    'recorded_at' => $prescription->created_at?->toIso8601String(),
                    'temp' => $prescription->temp !== null ? (float) $prescription->temp : null,
                    'weight' => $weight,
                    'height' => $height,
                    'bmi' => $bmi,
                    'pressure' => $prescription->pressure,
                    'systolic' => $systolic,
                    'diastolic' => $diastolic,
                    'saturation' => $prescription->saturation !== null ? (float) $prescription->saturation : null,
                    'ppm' => $prescription->ppm !== null ? (float) $prescription->ppm : null,
                ];
            })
            ->filter(fn (array $point): bool => $point['temp'] !== null
                || $point['weight'] !== null
                || $point['height'] !== null
                || $point['pressure'] !== null
                || $point['saturation'] !== null
                || $point['ppm'] !== null)
            ->values();

        $latestWithBmi = $vitalsTimeline->reverse()->first(fn (array $v): bool => $v['bmi'] !== null);
        $latestBmi = $latestWithBmi['bmi'] ?? null;

        $knownAllergies = $patient->prescriptions()
            ->whereNotNull('allergy')
            ->where('allergy', '!=', '')
            ->orderByDesc('created_at')
            ->limit(50)
            ->pluck('allergy')
            ->filter(fn ($a): bool => is_string($a) && trim($a) !== '')
            ->flatMap(fn ($a): array => array_map('trim', preg_split('/[,;]+/', $a) ?: []))
            ->filter()
            ->unique(fn ($a): string => mb_strtolower($a))
            ->values()
            ->all();

        return [
            'patient' => new PatientResource($patient),
            'summary' => [
                'prescriptions_count' => (int) ($patient->prescriptions_count ?? $patient->prescriptions->count()),
                'examinations_count' => (int) ($patient->examinations_count ?? $patient->examinations->count()),
                'appointments_count' => (int) ($patient->appointments_count ?? $patient->appointments->count()),
                'media_count' => (int) ($patient->media_count ?? $patient->media->count()),
                'latest_bmi' => $latestBmi,
                'bmi_category' => $this->classifyBmi($latestBmi),
                'known_allergies' => $knownAllergies,
            ],
            'vitals_timeline' => $vitalsTimeline->all(),
            'recent_prescriptions' => PrescriptionResource::collection($patient->prescriptions)->resolve(),
            'examinations' => ExaminationResource::collection($patient->examinations)->resolve(),
            'appointments' => AppointmentResource::collection($patient->appointments)->resolve(),
            'media' => PatientMediaResource::collection($patient->media)->resolve(),
        ];
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    protected function parsePressure(?string $pressure): array
    {
        if (empty($pressure)) {
            return [null, null];
        }

        if (preg_match('/^(\d{2,3})\s*\/\s*(\d{2,3})$/', trim($pressure), $matches)) {
            return [(int) $matches[1], (int) $matches[2]];
        }

        if (is_numeric(trim($pressure))) {
            return [(int) trim($pressure), null];
        }

        return [null, null];
    }

    protected function classifyBmi(?float $bmi): ?string
    {
        if ($bmi === null) {
            return null;
        }

        return match (true) {
            $bmi < 18.5 => 'Bajo peso',
            $bmi < 25.0 => 'Normopeso',
            $bmi < 30.0 => 'Sobrepeso',
            default => 'Obesidad',
        };
    }
}

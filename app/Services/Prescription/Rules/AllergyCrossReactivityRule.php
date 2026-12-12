<?php

namespace App\Services\Prescription\Rules;

use App\Contracts\ClinicalSafetyRuleInterface;
use App\DTOs\ClinicalSafetyContext;
use App\Models\Patient;
use App\Services\Prescription\PharmacologyCatalog;

class AllergyCrossReactivityRule implements ClinicalSafetyRuleInterface
{
    public function __construct(
        protected PharmacologyCatalog $catalog,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function evaluate(ClinicalSafetyContext $context): array
    {
        $combinedAllergyText = $this->collectAllergyText($context->allergyText, $context->patient);
        $normalizedAllergy = $this->catalog->normalize($combinedAllergyText);

        if ($normalizedAllergy === '') {
            return [];
        }

        $alerts = [];

        foreach ($context->medicaments->values() as $med) {
            $medName = trim("{$med->active_ingredient}");
            $normMed = $this->catalog->normalize($medName);
            $normGroup = $this->catalog->normalize((string) $med->group);
            $matchedReason = null;

            if ($normMed !== '' && str_contains($normalizedAllergy, $normMed)) {
                $matchedReason = "Coincidencia directa con el principio activo ({$medName}).";
            }

            if ($matchedReason === null && is_array($med->allergy_keywords)) {
                foreach ($med->allergy_keywords as $keyword) {
                    $normKw = $this->catalog->normalize((string) $keyword);
                    if ($normKw !== '' && str_contains($normalizedAllergy, $normKw)) {
                        $matchedReason = "Coincidencia con palabra clave de alergia ({$keyword}).";
                        break;
                    }
                }
            }

            if ($matchedReason === null) {
                foreach (PharmacologyCatalog::ALLERGY_FAMILIES as $family) {
                    $patientHasFamily = $this->catalog->containsAny($normalizedAllergy, $family['triggers']);
                    $drugInFamily = $this->catalog->containsAny($normMed.' '.$normGroup, $family['drugs']);

                    if ($patientHasFamily && $drugInFamily) {
                        $matchedReason = "Posible reactividad cruzada en familia {$family['family_label']}.";
                        break;
                    }
                }
            }

            if ($matchedReason !== null) {
                $alerts[] = [
                    'code' => 'ALLERGY_CROSS_REACTIVITY',
                    'category' => 'allergy',
                    'severity' => 'high',
                    'title' => "Alerta de Alergia: {$medName}",
                    'message' => $matchedReason." Alergia registrada: \"{$combinedAllergyText}\".",
                    'medicaments' => [$medName],
                ];
            }
        }

        return $alerts;
    }

    protected function collectAllergyText(?string $allergyText, ?Patient $patient): string
    {
        $parts = [];

        if (! empty(trim((string) $allergyText))) {
            $parts[] = trim((string) $allergyText);
        }

        if ($patient) {
            $historical = $patient->prescriptions()
                ->whereNotNull('allergy')
                ->where('allergy', '!=', '')
                ->pluck('allergy')
                ->filter()
                ->unique()
                ->all();

            foreach ($historical as $item) {
                $trimmed = trim((string) $item);
                if ($trimmed !== '' && ! in_array($trimmed, $parts, true)) {
                    $parts[] = $trimmed;
                }
            }
        }

        return implode(', ', $parts);
    }
}

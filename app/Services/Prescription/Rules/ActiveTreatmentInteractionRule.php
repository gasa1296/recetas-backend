<?php

namespace App\Services\Prescription\Rules;

use App\Contracts\ClinicalSafetyRuleInterface;
use App\DTOs\ClinicalSafetyContext;
use App\Services\Prescription\PharmacologyCatalog;

class ActiveTreatmentInteractionRule implements ClinicalSafetyRuleInterface
{
    public function __construct(
        protected PharmacologyCatalog $catalog,
        protected DrugInteractionRule $drugInteractionRule,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function evaluate(ClinicalSafetyContext $context): array
    {
        if (! $context->includeActiveTreatments || $context->patient === null || $context->medicaments->isEmpty()) {
            return [];
        }

        $activeStatus = (string) config('custom.prescription.status_keys.active');
        $partialStatus = (string) config('custom.prescription.status_keys.partially_dispensed');

        $activePrescriptions = $context->patient->prescriptions()
            ->with('medicaments')
            ->whereIn('status', [$activeStatus, $partialStatus])
            ->where(function ($q): void {
                $q->whereNull('expires_at')
                    ->orWhereDate('expires_at', '>=', now()->toDateString());
            })
            ->when(
                $context->excludePrescriptionId !== null,
                fn ($q) => $q->where('id', '!=', $context->excludePrescriptionId)
            )
            ->get();

        if ($activePrescriptions->isEmpty()) {
            return [];
        }

        $alerts = [];
        $reportedPairs = [];
        $reportedDuplications = [];

        foreach ($activePrescriptions as $activePrescription) {
            $contextLabel = "Tratamiento activo en récipe #{$activePrescription->id}";

            foreach ($context->medicaments as $newMed) {
                $normNew = $this->catalog->normalize((string) $newMed->active_ingredient);

                foreach ($activePrescription->medicaments as $activeMed) {
                    $normActive = $this->catalog->normalize((string) $activeMed->active_ingredient);

                    if ($normNew !== '' && $normNew === $normActive) {
                        $dupKey = $activePrescription->id.':'.$normNew;
                        if (! isset($reportedDuplications[$dupKey])) {
                            $reportedDuplications[$dupKey] = true;
                            $alerts[] = [
                                'code' => 'ACTIVE_TREATMENT_DUPLICATION',
                                'category' => 'duplication',
                                'severity' => 'medium',
                                'title' => "Duplicidad con tratamiento activo: {$newMed->active_ingredient}",
                                'message' => "El paciente ya mantiene {$activeMed->active_ingredient} vigente en el récipe #{$activePrescription->id}.",
                                'medicaments' => [$newMed->active_ingredient],
                            ];
                        }
                    }

                    $this->drugInteractionRule->evaluatePair(
                        $newMed,
                        $activeMed,
                        $alerts,
                        $reportedPairs,
                        $contextLabel
                    );
                }
            }
        }

        return $alerts;
    }
}

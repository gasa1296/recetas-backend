<?php

namespace App\Services\Prescription\Rules;

use App\Contracts\ClinicalSafetyRuleInterface;
use App\DTOs\ClinicalSafetyContext;
use App\Services\Prescription\PharmacologyCatalog;

class ControlledSubstanceRule implements ClinicalSafetyRuleInterface
{
    public function __construct(
        protected PharmacologyCatalog $catalog,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function evaluate(ClinicalSafetyContext $context): array
    {
        $alerts = [];

        foreach ($context->medicaments->values() as $med) {
            if ($this->catalog->isControlled($med)) {
                $medName = trim("{$med->active_ingredient}");
                $alerts[] = [
                    'code' => 'CONTROLLED_SUBSTANCE',
                    'category' => 'controlled_substance',
                    'severity' => 'medium',
                    'title' => "Sustancia Controlada / Psicotrópica: {$medName}",
                    'message' => 'Requiere talonario especial / validación física adicional conforme a normativa sanitaria.',
                    'medicaments' => [$medName],
                ];
            }
        }

        return $alerts;
    }
}

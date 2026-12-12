<?php

namespace App\Services\Prescription\Rules;

use App\Contracts\ClinicalSafetyRuleInterface;
use App\DTOs\ClinicalSafetyContext;
use App\Services\Prescription\PharmacologyCatalog;

class TherapeuticDuplicationRule implements ClinicalSafetyRuleInterface
{
    public function __construct(
        protected PharmacologyCatalog $catalog,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function evaluate(ClinicalSafetyContext $context): array
    {
        $medList = $context->medicaments->values();
        $count = $medList->count();
        $alerts = [];

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $medA = $medList[$i];
                $medB = $medList[$j];
                $normA = $this->catalog->normalize((string) $medA->active_ingredient);
                $normB = $this->catalog->normalize((string) $medB->active_ingredient);

                if ($normA !== '' && $normA === $normB) {
                    $alerts[] = [
                        'code' => 'THERAPEUTIC_DUPLICATION',
                        'category' => 'duplication',
                        'severity' => 'medium',
                        'title' => "Duplicidad terapéutica: {$medA->active_ingredient}",
                        'message' => 'El mismo principio activo aparece más de una vez en la prescripción.',
                        'medicaments' => [$medA->active_ingredient, $medB->active_ingredient],
                    ];
                }

                if ($this->catalog->isNsaid($medA) && $this->catalog->isNsaid($medB) && $normA !== $normB) {
                    $alerts[] = [
                        'code' => 'NSAID_DUPLICATION',
                        'category' => 'duplication',
                        'severity' => 'medium',
                        'title' => "Duplicidad de AINEs: {$medA->active_ingredient} + {$medB->active_ingredient}",
                        'message' => 'Asociar dos AINEs no mejora la eficacia analgésica y eleva el riesgo gastrointestinal y renal.',
                        'medicaments' => [$medA->active_ingredient, $medB->active_ingredient],
                    ];
                }
            }
        }

        return $alerts;
    }
}

<?php

namespace App\Services\Prescription\Rules;

use App\Contracts\ClinicalSafetyRuleInterface;
use App\DTOs\ClinicalSafetyContext;
use App\Models\Medicament;
use App\Services\Prescription\PharmacologyCatalog;

class DrugInteractionRule implements ClinicalSafetyRuleInterface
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
        $reportedPairs = [];

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $this->evaluatePair($medList[$i], $medList[$j], $alerts, $reportedPairs);
            }
        }

        return $alerts;
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @param  array<string, bool>  $reportedPairs
     */
    public function evaluatePair(
        Medicament $medA,
        Medicament $medB,
        array &$alerts,
        array &$reportedPairs,
        ?string $contextSuffix = null,
    ): void {
        $normA = $this->catalog->normalize((string) $medA->active_ingredient);
        $normB = $this->catalog->normalize((string) $medB->active_ingredient);

        foreach (PharmacologyCatalog::INTERACTION_RULES as $rule) {
            $matchesAB = $this->catalog->containsAny($normA, $rule['group_a']) && $this->catalog->containsAny($normB, $rule['group_b']);
            $matchesBA = $this->catalog->containsAny($normB, $rule['group_a']) && $this->catalog->containsAny($normA, $rule['group_b']);
            $pairKey = $rule['id'].':'.min($medA->id, $medB->id).'-'.max($medA->id, $medB->id);

            if (($matchesAB || $matchesBA) && ! isset($reportedPairs[$pairKey])) {
                $reportedPairs[$pairKey] = true;
                $alerts[] = [
                    'code' => 'DRUG_INTERACTION',
                    'category' => 'interaction',
                    'severity' => $rule['severity'],
                    'title' => "{$rule['title']}: {$medA->active_ingredient} + {$medB->active_ingredient}",
                    'message' => $contextSuffix ? "{$rule['message']} ({$contextSuffix})" : $rule['message'],
                    'medicaments' => [$medA->active_ingredient, $medB->active_ingredient],
                ];
            }
        }

        $this->checkStoredInteractions($medA, $medB, $alerts, $reportedPairs, $contextSuffix);
        $this->checkStoredInteractions($medB, $medA, $alerts, $reportedPairs, $contextSuffix);
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @param  array<string, bool>  $reportedPairs
     */
    protected function checkStoredInteractions(
        Medicament $source,
        Medicament $target,
        array &$alerts,
        array &$reportedPairs,
        ?string $contextSuffix = null,
    ): void {
        if (! is_array($source->interactions)) {
            return;
        }

        $normTarget = $this->catalog->normalize($target->active_ingredient.' '.$target->group);

        foreach ($source->interactions as $keyword) {
            $normKw = $this->catalog->normalize((string) $keyword);
            $pairKey = 'stored:'.$normKw.':'.min($source->id, $target->id).'-'.max($source->id, $target->id);
            if ($normKw !== '' && str_contains($normTarget, $normKw) && ! isset($reportedPairs[$pairKey])) {
                $reportedPairs[$pairKey] = true;
                $message = "El registro farmacológico de {$source->active_ingredient} advierte precaución con {$keyword}.";
                if ($contextSuffix) {
                    $message .= " ({$contextSuffix})";
                }

                $alerts[] = [
                    'code' => 'VADEMECUM_INTERACTION',
                    'category' => 'interaction',
                    'severity' => 'medium',
                    'title' => "Interacción reportada en Vademécum: {$source->active_ingredient} + {$target->active_ingredient}",
                    'message' => $message,
                    'medicaments' => [$source->active_ingredient, $target->active_ingredient],
                ];
            }
        }
    }
}

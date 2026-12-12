<?php

namespace App\Contracts;

use App\DTOs\ClinicalSafetyContext;

interface ClinicalSafetyRuleInterface
{
    /**
     * Evaluate the clinical safety rule and return a list of structured alerts.
     *
     * @return list<array<string, mixed>>
     */
    public function evaluate(ClinicalSafetyContext $context): array;
}

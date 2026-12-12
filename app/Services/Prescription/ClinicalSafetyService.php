<?php

namespace App\Services\Prescription;

use App\Contracts\ClinicalSafetyRuleInterface;
use App\DTOs\ClinicalSafetyContext;
use App\Models\Medicament;
use App\Models\Patient;
use App\Services\Prescription\Rules\ActiveTreatmentInteractionRule;
use App\Services\Prescription\Rules\AllergyCrossReactivityRule;
use App\Services\Prescription\Rules\ControlledSubstanceRule;
use App\Services\Prescription\Rules\DrugInteractionRule;
use App\Services\Prescription\Rules\TherapeuticDuplicationRule;
use Illuminate\Support\Collection;

class ClinicalSafetyService
{
    /** @var list<ClinicalSafetyRuleInterface> */
    protected array $rules;

    /**
     * @param  iterable<ClinicalSafetyRuleInterface>|null  $rules
     */
    public function __construct(
        protected ?PharmacologyCatalog $catalog = null,
        ?iterable $rules = null,
    ) {
        $this->catalog ??= new PharmacologyCatalog;

        if ($rules !== null) {
            $this->rules = [];
            foreach ($rules as $rule) {
                $this->rules[] = $rule;
            }
        } else {
            $drugInteractionRule = new DrugInteractionRule($this->catalog);
            $this->rules = [
                new AllergyCrossReactivityRule($this->catalog),
                new ControlledSubstanceRule($this->catalog),
                new TherapeuticDuplicationRule($this->catalog),
                $drugInteractionRule,
                new ActiveTreatmentInteractionRule($this->catalog, $drugInteractionRule),
            ];
        }
    }

    /**
     * Evaluate allergies, drug interactions, duplications, active treatments, and controlled substance status.
     *
     * @param  Collection<int, Medicament>  $medicaments
     * @return array{
     *   has_alerts: bool,
     *   has_high_risk: bool,
     *   requires_special_control: bool,
     *   alerts: list<array<string, mixed>>
     * }
     */
    public function evaluate(
        Collection $medicaments,
        ?string $allergyText = null,
        ?Patient $patient = null,
        ?int $excludePrescriptionId = null,
        bool $includeActiveTreatments = true,
    ): array {
        $context = new ClinicalSafetyContext(
            medicaments: $medicaments->values(),
            allergyText: $allergyText,
            patient: $patient,
            excludePrescriptionId: $excludePrescriptionId,
            includeActiveTreatments: $includeActiveTreatments,
        );

        $alerts = [];
        foreach ($this->rules as $rule) {
            foreach ($rule->evaluate($context) as $alert) {
                $alerts[] = $alert;
            }
        }

        $requiresControl = $context->medicaments->contains(fn (Medicament $m): bool => $this->isControlled($m));
        $hasHigh = collect($alerts)->contains(fn (array $a): bool => ($a['severity'] ?? '') === 'high');

        return [
            'has_alerts' => ! empty($alerts),
            'has_high_risk' => $hasHigh,
            'requires_special_control' => $requiresControl,
            'alerts' => $alerts,
        ];
    }

    public function isControlled(Medicament $medicament): bool
    {
        return $this->catalog->isControlled($medicament);
    }
}

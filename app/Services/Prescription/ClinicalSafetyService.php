<?php

namespace App\Services\Prescription;

use App\Models\Medicament;
use App\Models\Patient;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ClinicalSafetyService
{
    /**
     * Cross-reactive allergy family keywords.
     *
     * @var array<string, array{family_label: string, triggers: list<string>, drugs: list<string>}>
     */
    private const ALLERGY_FAMILIES = [
        'penicillin' => [
            'family_label' => 'Betalactámicos / Penicilinas',
            'triggers' => ['penicilina', 'amoxicilina', 'ampicilina', 'betalactamico', 'betalactamicos', 'augmentin', 'sultamicilina', 'piperacilina', 'cefalosporina'],
            'drugs' => ['amoxicilina', 'ampicilina', 'penicilina', 'sultamicilina', 'piperacilina', 'oxacilina', 'dicloxacilina', 'cefadroxilo', 'cefalexina', 'ceftriaxona', 'cefixima', 'cefuroxima'],
        ],
        'nsaid' => [
            'family_label' => 'AINEs (Antiinflamatorios No Esteroideos)',
            'triggers' => ['aine', 'aines', 'ibuprofeno', 'aspirina', 'acido acetilsalicilico', 'diclofenac', 'ketoprofeno', 'ketorolac', 'dipirona', 'metamizol'],
            'drugs' => ['ibuprofeno', 'diclofenac', 'ketoprofeno', 'ketorolac', 'ketorolaco', 'naproxeno', 'meloxicam', 'celecoxib', 'acido acetilsalicilico', 'aspirina', 'metamizol', 'dipirona', 'indometacina', 'piroxicam'],
        ],
        'sulfa' => [
            'family_label' => 'Sulfonamidas',
            'triggers' => ['sulfa', 'sulfas', 'sulfonamida', 'sulfametoxazol', 'trimetoprim'],
            'drugs' => ['sulfametoxazol', 'trimetoprim', 'sulfadiazina', 'sulfasalazina', 'furosemida', 'celecoxib'],
        ],
        'macrolide' => [
            'family_label' => 'Macrólidos',
            'triggers' => ['macrolido', 'macrolidos', 'azitromicina', 'claritromicina', 'eritromicina'],
            'drugs' => ['azitromicina', 'claritromicina', 'eritromicina'],
        ],
        'quinolone' => [
            'family_label' => 'Fluoroquinolonas',
            'triggers' => ['quinolona', 'fluoroquinolona', 'ciprofloxacina', 'levofloxacina'],
            'drugs' => ['ciprofloxacina', 'levofloxacina', 'moxifloxacina', 'norfloxacina'],
        ],
    ];

    /**
     * High/medium clinical drug-drug interaction rules.
     *
     * @var list<array{id: string, severity: string, title: string, message: string, group_a: list<string>, group_b: list<string>}>
     */
    private const INTERACTION_RULES = [
        [
            'id' => 'anticoagulant_nsaid',
            'severity' => 'high',
            'title' => 'Riesgo de hemorragia digestiva y sistémica',
            'message' => 'La coadministración de anticoagulantes o antiagregantes con AINEs incrementa significativamente el riesgo de sangrado.',
            'group_a' => ['warfarina', 'rivaroxaban', 'apixaban', 'dabigatran', 'clopidogrel', 'enoxaparina', 'heparina'],
            'group_b' => ['ibuprofeno', 'diclofenac', 'ketoprofeno', 'ketorolac', 'ketorolaco', 'naproxeno', 'meloxicam', 'acido acetilsalicilico', 'aspirina', 'celecoxib'],
        ],
        [
            'id' => 'raas_potassium',
            'severity' => 'high',
            'title' => 'Riesgo de hiperpotasemia y nefrotoxicidad',
            'message' => 'Combinación de bloqueadores del sistema renina-angiotensina con diurético ahorrador de potasio o doble bloqueo IECA/ARA-II.',
            'group_a' => ['enalapril', 'captopril', 'lisinopril', 'ramipril'],
            'group_b' => ['espironolactona', 'eplerenona', 'losartan', 'valsartan', 'candesartan', 'telmisartan', 'irbesartan'],
        ],
        [
            'id' => 'cns_depressants',
            'severity' => 'high',
            'title' => 'Depresión respiratoria y del SNC',
            'message' => 'La combinación de benzodiacepinas/hipnóticos con opioides genera depresión aditiva potencialmente fatal.',
            'group_a' => ['alprazolam', 'clonazepam', 'diazepam', 'lorazepam', 'bromazepam', 'midazolam', 'zolpidem'],
            'group_b' => ['tramadol', 'codeina', 'morfina', 'fentanilo', 'oxicodona'],
        ],
        [
            'id' => 'macrolide_statin',
            'severity' => 'medium',
            'title' => 'Riesgo de miopatía / rabdomiólisis',
            'message' => 'Los macrólidos inhibidores de CYP3A4 elevan las concentraciones séricas de estatinas.',
            'group_a' => ['claritromicina', 'eritromicina'],
            'group_b' => ['atorvastatina', 'simvastatina', 'lovastatina'],
        ],
        [
            'id' => 'tramadol_ssri',
            'severity' => 'high',
            'title' => 'Riesgo de síndrome serotoninérgico',
            'message' => 'El uso simultáneo de tramadol e inhibidores de recaptación de serotonina aumenta el riesgo de toxicidad serotoninérgica y convulsiones.',
            'group_a' => ['tramadol'],
            'group_b' => ['sertralina', 'fluoxetina', 'escitalopram', 'paroxetina', 'citalopram', 'venlafaxina', 'duloxetina'],
        ],
    ];

    /**
     * Evaluate allergies, drug interactions, duplications, and controlled substance status.
     *
     * @param  Collection<int, Medicament>  $medicaments
     * @return array{
     *   has_alerts: bool,
     *   has_high_risk: bool,
     *   requires_special_control: bool,
     *   alerts: list<array<string, mixed>>
     * }
     */
    public function evaluate(Collection $medicaments, ?string $allergyText = null, ?Patient $patient = null): array
    {
        $alerts = [];

        $combinedAllergyText = $this->collectAllergyText($allergyText, $patient);
        $normalizedAllergy = $this->normalize($combinedAllergyText);

        $medList = $medicaments->values();

        foreach ($medList as $med) {
            $medName = trim("{$med->active_ingredient}");
            $normMed = $this->normalize($medName);
            $normGroup = $this->normalize((string) $med->group);

            if ($normalizedAllergy !== '') {
                $matchedReason = null;

                if ($normMed !== '' && str_contains($normalizedAllergy, $normMed)) {
                    $matchedReason = "Coincidencia directa con el principio activo ({$medName}).";
                }

                if ($matchedReason === null && is_array($med->allergy_keywords)) {
                    foreach ($med->allergy_keywords as $keyword) {
                        $normKw = $this->normalize((string) $keyword);
                        if ($normKw !== '' && str_contains($normalizedAllergy, $normKw)) {
                            $matchedReason = "Coincidencia con palabra clave de alergia ({$keyword}).";
                            break;
                        }
                    }
                }

                if ($matchedReason === null) {
                    foreach (self::ALLERGY_FAMILIES as $family) {
                        $patientHasFamily = $this->containsAny($normalizedAllergy, $family['triggers']);
                        $drugInFamily = $this->containsAny($normMed.' '.$normGroup, $family['drugs']);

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

            if ($this->isControlled($med)) {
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

        // Pairwise Drug-Drug Interactions & Duplications
        $count = $medList->count();
        $reportedPairs = [];
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $medA = $medList[$i];
                $medB = $medList[$j];
                $normA = $this->normalize($medA->active_ingredient);
                $normB = $this->normalize($medB->active_ingredient);

                if ($normA === $normB) {
                    $alerts[] = [
                        'code' => 'THERAPEUTIC_DUPLICATION',
                        'category' => 'duplication',
                        'severity' => 'medium',
                        'title' => "Duplicidad terapéutica: {$medA->active_ingredient}",
                        'message' => 'El mismo principio activo aparece más de una vez en la prescripción.',
                        'medicaments' => [$medA->active_ingredient, $medB->active_ingredient],
                    ];
                }

                if ($this->containsAny($normA, self::ALLERGY_FAMILIES['nsaid']['drugs'])
                    && $this->containsAny($normB, self::ALLERGY_FAMILIES['nsaid']['drugs'])
                    && $normA !== $normB) {
                    $alerts[] = [
                        'code' => 'NSAID_DUPLICATION',
                        'category' => 'duplication',
                        'severity' => 'medium',
                        'title' => "Duplicidad de AINEs: {$medA->active_ingredient} + {$medB->active_ingredient}",
                        'message' => 'Asociar dos AINEs no mejora la eficacia analgésica y eleva el riesgo gastrointestinal y renal.',
                        'medicaments' => [$medA->active_ingredient, $medB->active_ingredient],
                    ];
                }

                foreach (self::INTERACTION_RULES as $rule) {
                    $matchesAB = $this->containsAny($normA, $rule['group_a']) && $this->containsAny($normB, $rule['group_b']);
                    $matchesBA = $this->containsAny($normB, $rule['group_a']) && $this->containsAny($normA, $rule['group_b']);
                    $pairKey = $rule['id'].':'.min($medA->id, $medB->id).'-'.max($medA->id, $medB->id);

                    if (($matchesAB || $matchesBA) && ! isset($reportedPairs[$pairKey])) {
                        $reportedPairs[$pairKey] = true;
                        $alerts[] = [
                            'code' => 'DRUG_INTERACTION',
                            'category' => 'interaction',
                            'severity' => $rule['severity'],
                            'title' => "{$rule['title']}: {$medA->active_ingredient} + {$medB->active_ingredient}",
                            'message' => $rule['message'],
                            'medicaments' => [$medA->active_ingredient, $medB->active_ingredient],
                        ];
                    }
                }

                // Metadata-driven interactions on stored Medicament records
                $this->checkStoredInteractions($medA, $medB, $alerts, $reportedPairs);
                $this->checkStoredInteractions($medB, $medA, $alerts, $reportedPairs);
            }
        }

        $requiresControl = $medList->contains(fn (Medicament $m) => $this->isControlled($m));
        $hasHigh = collect($alerts)->contains(fn (array $a) => ($a['severity'] ?? '') === 'high');

        return [
            'has_alerts' => ! empty($alerts),
            'has_high_risk' => $hasHigh,
            'requires_special_control' => $requiresControl,
            'alerts' => $alerts,
        ];
    }

    public function isControlled(Medicament $medicament): bool
    {
        if ((bool) $medicament->is_controlled_substance) {
            return true;
        }

        $normGroup = $this->normalize((string) $medicament->group);
        $normIng = $this->normalize((string) $medicament->active_ingredient);

        if (str_contains($normGroup, 'ansiolitico') || str_contains($normGroup, 'psicotrop')) {
            return true;
        }

        return $this->containsAny($normIng, [
            'alprazolam', 'clonazepam', 'diazepam', 'lorazepam', 'bromazepam',
            'midazolam', 'zolpidem', 'tramadol', 'morfina', 'codeina', 'oxicodona', 'fentanilo',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @param  array<string, bool>  $reportedPairs
     */
    protected function checkStoredInteractions(Medicament $source, Medicament $target, array &$alerts, array &$reportedPairs): void
    {
        if (! is_array($source->interactions)) {
            return;
        }

        $normTarget = $this->normalize($target->active_ingredient.' '.$target->group);

        foreach ($source->interactions as $keyword) {
            $normKw = $this->normalize((string) $keyword);
            $pairKey = 'stored:'.$normKw.':'.min($source->id, $target->id).'-'.max($source->id, $target->id);
            if ($normKw !== '' && str_contains($normTarget, $normKw) && ! isset($reportedPairs[$pairKey])) {
                $reportedPairs[$pairKey] = true;
                $alerts[] = [
                    'code' => 'VADEMECUM_INTERACTION',
                    'category' => 'interaction',
                    'severity' => 'medium',
                    'title' => "Interacción reportada en Vademécum: {$source->active_ingredient} + {$target->active_ingredient}",
                    'message' => "El registro farmacológico de {$source->active_ingredient} advierte precaución con {$keyword}.",
                    'medicaments' => [$source->active_ingredient, $target->active_ingredient],
                ];
            }
        }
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
                if (! in_array(trim((string) $item), $parts, true)) {
                    $parts[] = trim((string) $item);
                }
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param  list<string>  $needles
     */
    protected function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($haystack, $this->normalize($needle))) {
                return true;
            }
        }

        return false;
    }

    protected function normalize(string $text): string
    {
        $ascii = Str::ascii($text);

        return trim(mb_strtolower($ascii));
    }
}

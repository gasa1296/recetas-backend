<?php

namespace App\Services\Prescription;

use App\Models\Medicament;
use Illuminate\Support\Str;

class PharmacologyCatalog
{
    /**
     * Cross-reactive allergy family keywords.
     *
     * @var array<string, array{family_label: string, triggers: list<string>, drugs: list<string>}>
     */
    public const ALLERGY_FAMILIES = [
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
    public const INTERACTION_RULES = [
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
     * Controlled / psychotropic ingredient keywords.
     *
     * @var list<string>
     */
    public const CONTROLLED_INGREDIENTS = [
        'alprazolam', 'clonazepam', 'diazepam', 'lorazepam', 'bromazepam',
        'midazolam', 'zolpidem', 'tramadol', 'morfina', 'codeina', 'oxicodona', 'fentanilo',
    ];

    /**
     * Canonical clinical profiles shared by Vademecum importer and safety rules.
     *
     * @var list<array{pattern: string, group: string, is_controlled_substance: bool, allergy_keywords: list<string>, interactions: list<string>}>
     */
    private const CLINICAL_PROFILES = [
        [
            'pattern' => '/(alprazolam|clonazepam|diazepam|lorazepam|bromazepam|midazolam|zolpidem)/',
            'group' => 'Ansiolitico',
            'is_controlled_substance' => true,
            'allergy_keywords' => ['benzodiacepina', 'ansiolitico'],
            'interactions' => ['tramadol', 'morfina', 'codeina', 'alcohol'],
        ],
        [
            'pattern' => '/(tramadol|morfina|codeina|oxicodona|fentanilo)/',
            'group' => 'Analgesico Opioide',
            'is_controlled_substance' => true,
            'allergy_keywords' => ['opioide', 'morfina'],
            'interactions' => ['alprazolam', 'clonazepam', 'diazepam', 'sertralina', 'fluoxetina'],
        ],
        [
            'pattern' => '/(amoxicilina|ampicilina|penicilina|sultamicilina|piperacilina|oxacilina)/',
            'group' => 'Antibiotico Betalactamico',
            'is_controlled_substance' => false,
            'allergy_keywords' => ['penicilina', 'betalactamico', 'amoxicilina'],
            'interactions' => ['metotrexato', 'warfarina'],
        ],
        [
            'pattern' => '/(ibuprofeno|diclofenac|ketoprofeno|ketorolac|naproxeno|meloxicam|celecoxib|aspirina|acetilsalicilico)/',
            'group' => 'AINE',
            'is_controlled_substance' => false,
            'allergy_keywords' => ['aine', 'aspirina', 'ibuprofeno', 'salicilato'],
            'interactions' => ['warfarina', 'rivaroxaban', 'clopidogrel', 'enalapril', 'losartan'],
        ],
        [
            'pattern' => '/(warfarina|rivaroxaban|apixaban|dabigatran|clopidogrel|enoxaparina)/',
            'group' => 'Anticoagulante / Antiagregante',
            'is_controlled_substance' => false,
            'allergy_keywords' => ['anticoagulante'],
            'interactions' => ['ibuprofeno', 'diclofenac', 'naproxeno', 'aspirina', 'ketoprofeno'],
        ],
        [
            'pattern' => '/(enalapril|captopril|lisinopril|ramipril|losartan|valsartan|candesartan|telmisartan)/',
            'group' => 'Antihipertensivo',
            'is_controlled_substance' => false,
            'allergy_keywords' => [],
            'interactions' => ['espironolactona', 'ibuprofeno', 'diclofenac'],
        ],
        [
            'pattern' => '/(azitromicina|claritromicina|eritromicina)/',
            'group' => 'Macrolido',
            'is_controlled_substance' => false,
            'allergy_keywords' => ['macrolido'],
            'interactions' => ['atorvastatina', 'simvastatina', 'warfarina'],
        ],
    ];

    /**
     * Infer canonical pharmacological metadata for a given active ingredient.
     *
     * @return array{group: string, is_controlled_substance: bool, allergy_keywords: list<string>, interactions: list<string>}
     */
    public function inferClinicalProfile(string $activeIngredient): array
    {
        $norm = $this->normalize($activeIngredient);

        foreach (self::CLINICAL_PROFILES as $profile) {
            if (preg_match($profile['pattern'], $norm)) {
                return [
                    'group' => $profile['group'],
                    'is_controlled_substance' => $profile['is_controlled_substance'],
                    'allergy_keywords' => $profile['allergy_keywords'],
                    'interactions' => $profile['interactions'],
                ];
            }
        }

        return [
            'group' => 'Especialidad Farmacéutica',
            'is_controlled_substance' => false,
            'allergy_keywords' => [],
            'interactions' => [],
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

        return $this->containsAny($normIng, self::CONTROLLED_INGREDIENTS);
    }

    public function isNsaid(Medicament $medicament): bool
    {
        $norm = $this->normalize($medicament->active_ingredient.' '.$medicament->group);

        return $this->containsAny($norm, self::ALLERGY_FAMILIES['nsaid']['drugs']);
    }

    /**
     * @param  list<string>  $needles
     */
    public function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            $normNeedle = $this->normalize($needle);
            if ($normNeedle !== '' && str_contains($haystack, $normNeedle)) {
                return true;
            }
        }

        return false;
    }

    public function normalize(string $text): string
    {
        return trim(mb_strtolower(Str::ascii($text)));
    }
}

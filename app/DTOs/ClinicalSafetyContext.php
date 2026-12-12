<?php

namespace App\DTOs;

use App\Models\Medicament;
use App\Models\Patient;
use Illuminate\Support\Collection;

readonly class ClinicalSafetyContext
{
    /**
     * @param  Collection<int, Medicament>  $medicaments
     */
    public function __construct(
        public Collection $medicaments,
        public ?string $allergyText = null,
        public ?Patient $patient = null,
        public ?int $excludePrescriptionId = null,
        public bool $includeActiveTreatments = true,
    ) {}
}

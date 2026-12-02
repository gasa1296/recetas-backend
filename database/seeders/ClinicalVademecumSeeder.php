<?php

namespace Database\Seeders;

use App\Models\Medicament;
use App\Services\Prescription\VademecumImporterService;
use Illuminate\Database\Seeder;

class ClinicalVademecumSeeder extends Seeder
{
    public function run(): void
    {
        $importer = app(VademecumImporterService::class);

        Medicament::query()->chunkById(200, function ($medicaments) use ($importer): void {
            foreach ($medicaments as $medicament) {
                $profile = $importer->inferClinicalProfile($medicament->active_ingredient);

                $medicament->update([
                    'group' => $medicament->group ?: $profile['group'],
                    'allergy_keywords' => ! empty($medicament->allergy_keywords) ? $medicament->allergy_keywords : $profile['allergy_keywords'],
                    'interactions' => ! empty($medicament->interactions) ? $medicament->interactions : $profile['interactions'],
                    'is_controlled_substance' => $medicament->is_controlled_substance || $profile['is_controlled_substance'],
                ]);
            }
        });
    }
}

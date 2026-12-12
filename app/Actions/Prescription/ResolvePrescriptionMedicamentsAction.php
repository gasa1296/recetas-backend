<?php

namespace App\Actions\Prescription;

use App\Models\Brand;

class ResolvePrescriptionMedicamentsAction
{
    /**
     * Resolve brand/laboratory associations and localized quantity text for prescription sync.
     *
     * @param  array<int|string, array<string, mixed>>  $medicaments
     * @return array<int, array<string, mixed>>
     */
    public function execute(array $medicaments): array
    {
        if (empty($medicaments)) {
            return [];
        }

        $directBrandIds = [];
        $recommendedNames = [];

        foreach ($medicaments as $item) {
            if (! empty($item['brand_id']) && empty($item['laboratory_id'])) {
                $directBrandIds[] = (int) $item['brand_id'];
            } elseif (empty($item['brand_id']) && ! empty($item['recommended_brand'])) {
                $recommendedNames[] = (string) $item['recommended_brand'];
            }
        }

        $brandsById = ! empty($directBrandIds)
            ? Brand::whereIn('id', array_unique($directBrandIds))->get()->keyBy('id')
            : collect();

        $brandsByName = collect();
        if (! empty($recommendedNames)) {
            $brandsByName = Brand::where(function ($query) use ($recommendedNames): void {
                foreach (array_unique($recommendedNames) as $name) {
                    $query->orWhere('name', 'like', "%{$name}%");
                }
            })->get();
        }

        $formatter = new \NumberFormatter(app()->getLocale(), \NumberFormatter::SPELLOUT);
        $syncPayload = [];

        foreach ($medicaments as $key => $item) {
            $medId = (int) ($item['id'] ?? $key);
            if ($medId <= 0) {
                continue;
            }

            $brandId = isset($item['brand_id']) && $item['brand_id'] !== null ? (int) $item['brand_id'] : null;
            $laboratoryId = isset($item['laboratory_id']) && $item['laboratory_id'] !== null ? (int) $item['laboratory_id'] : null;
            $recommendedBrand = isset($item['recommended_brand']) ? trim((string) $item['recommended_brand']) : null;

            if (! $brandId && ! empty($recommendedBrand)) {
                $matchedBrand = $brandsByName->first(
                    fn (Brand $b): bool => stripos($b->name, $recommendedBrand) !== false
                );
                if ($matchedBrand) {
                    $brandId = $matchedBrand->id;
                    $laboratoryId ??= $matchedBrand->laboratory_id;
                }
            } elseif ($brandId && ! $laboratoryId) {
                $brand = $brandsById->get($brandId);
                if ($brand) {
                    $laboratoryId = $brand->laboratory_id;
                }
            }

            $quantity = $item['medicament_quantity'] ?? null;
            $quantityLetters = $item['medicament_quantity_letters'] ?? null;
            if (empty($quantityLetters) && is_numeric($quantity)) {
                $formatted = $formatter->format((float) $quantity);
                $quantityLetters = is_string($formatted) ? $formatted : (string) $quantity;
            }

            $syncPayload[$medId] = [
                'dosage' => $item['dosage'] ?? null,
                'frequency' => $item['frequency'] ?? null,
                'duration' => $item['duration'] ?? null,
                'medicament_quantity' => $quantity,
                'medicament_quantity_letters' => $quantityLetters ?? '',
                'recommended_brand' => $recommendedBrand !== '' ? $recommendedBrand : null,
                'brand_id' => $brandId,
                'laboratory_id' => $laboratoryId,
            ];
        }

        return $syncPayload;
    }
}

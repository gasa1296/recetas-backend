<?php

namespace App\Models;

use Database\Factories\MedicamentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Table(timestamps: false)]
#[Fillable([
    'active_ingredient',
    'concentration',
    'type',
    'group',
    'sanitary_registration',
    'presentation',
    'indications',
    'contraindications',
    'interactions',
    'allergy_keywords',
    'is_controlled_substance',
])]
class Medicament extends Model
{
    /** @use HasFactory<MedicamentFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'interactions' => 'array',
            'allergy_keywords' => 'array',
            'is_controlled_substance' => 'boolean',
        ];
    }

    public function prescriptions(): BelongsToMany
    {
        return $this->belongsToMany(Prescription::class, MedicamentPrescription::class)
            ->withPivot('dosage', 'frequency', 'duration', 'medicament_quantity', 'medicament_quantity_letters', 'recommended_brand', 'brand_id', 'laboratory_id');
    }

    public function brands(): HasMany
    {
        return $this->hasMany(Brand::class);
    }
}

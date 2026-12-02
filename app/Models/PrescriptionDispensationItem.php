<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'prescription_dispensation_id',
    'medicament_id',
    'quantity_prescribed',
    'quantity_dispensed',
    'lot_number',
    'notes',
])]
class PrescriptionDispensationItem extends Model
{
    public function dispensation(): BelongsTo
    {
        return $this->belongsTo(PrescriptionDispensation::class, 'prescription_dispensation_id');
    }

    public function medicament(): BelongsTo
    {
        return $this->belongsTo(Medicament::class);
    }
}

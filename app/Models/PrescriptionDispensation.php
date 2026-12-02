<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'prescription_id',
    'dispensed_by_id',
    'pharmacy_name',
    'mode',
    'notes',
    'dispensed_at',
])]
class PrescriptionDispensation extends Model
{
    protected function casts(): array
    {
        return [
            'dispensed_at' => 'datetime',
        ];
    }

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    public function dispensedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispensed_by_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PrescriptionDispensationItem::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class Brand extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'laboratory_id',
        'medicament_id',
        'name',
        'sanitary_registration',
        'presentation',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function laboratory(): BelongsTo
    {
        return $this->belongsTo(Laboratory::class);
    }

    public function medicament(): BelongsTo
    {
        return $this->belongsTo(Medicament::class);
    }

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget('catalog_brands'));
        static::deleted(fn () => Cache::forget('catalog_brands'));
    }
}

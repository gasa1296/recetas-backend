<?php

namespace App\Filament\Resources\Prescriptions\Pages;

use App\Filament\Resources\Prescriptions\PrescriptionResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CreatePrescription extends CreateRecord
{
    protected static string $resource = PrescriptionResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $record = new (static::getModel());
        $record->forceFill($data);
        if (empty($record->prescription_hash)) {
            $record->prescription_hash = hash('sha256', json_encode($data).Str::random(16).microtime(true));
        }
        $record->save();

        return $record;
    }
}

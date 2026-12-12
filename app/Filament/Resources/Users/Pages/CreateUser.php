<?php

namespace App\Filament\Resources\Users\Pages;

use App\Contracts\CertificateManagerInterface;
use App\Filament\Resources\Users\UserResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $record = new (static::getModel());
        $record->forceFill($data);
        $record->signature_hash = hash('sha256', Str::random(64));
        $record->save();

        return $record;
    }

    protected function afterCreate(): void
    {
        $certificateManager = app(CertificateManagerInterface::class);
        $certificate = $certificateManager->generateForUser($this->record);

        $this->record->forceFill([
            'certificate_path' => $certificate['certificate_path'],
            'certificate_key_path' => $certificate['key_path'],
            'certificate_expires_at' => $certificate['expires_at'],
        ])->save();
    }
}

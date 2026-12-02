<?php

namespace App\Filament\Resources\Users\Tables;

use App\Contracts\CertificateManagerInterface;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('first_name')
                    ->searchable(),
                TextColumn::make('last_name')
                    ->searchable(),
                TextColumn::make('identification')
                    ->searchable(),
                TextColumn::make('email')
                    ->label('Email address')
                    ->searchable(),
                TextColumn::make('email_verified_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('medic_verified_at')
                    ->label('Verificación médica')
                    ->dateTime()
                    ->placeholder('Pendiente')
                    ->sortable(),
                TextColumn::make('roles.name')
                    ->badge()
                    ->separator(','),
                TextColumn::make('signature_hash')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deleted_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TrashedFilter::make(),
            ])
            ->recordActions([
                Action::make('approveMedic')
                    ->label('Aprobar Médico')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (User $record): bool => is_null($record->medic_verified_at) && $record->hasRole('medic'))
                    ->action(function (User $record): void {
                        $updates = [
                            'medic_verified_at' => now(),
                            'email_verified_at' => $record->email_verified_at ?? now(),
                        ];

                        if (! $record->hasValidCertificate()) {
                            $cert = app(CertificateManagerInterface::class)->generateForUser($record);
                            $updates['certificate_path'] = $cert['certificate_path'];
                            $updates['certificate_key_path'] = $cert['key_path'];
                            $updates['certificate_expires_at'] = $cert['expires_at'];
                        }

                        $record->update($updates);
                        app(AuditLoggerService::class)->log('medic.verified', $record, [
                            'identification' => $record->identification,
                        ]);
                    }),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }
}

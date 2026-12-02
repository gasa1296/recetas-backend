<?php

namespace App\Filament\Resources\AuditLogs\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AuditLogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Fecha / Hora')
                    ->dateTime('Y-m-d H:i:s')
                    ->sortable(),
                TextColumn::make('event')
                    ->label('Evento')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label('Usuario Actor')
                    ->placeholder('Sistema / Público')
                    ->searchable(['first_name', 'last_name', 'email']),
                TextColumn::make('auditable_type')
                    ->label('Entidad')
                    ->formatStateUsing(fn (?string $state): string => $state ? class_basename($state) : '-')
                    ->searchable(),
                TextColumn::make('auditable_id')
                    ->label('ID Entidad')
                    ->numeric()
                    ->placeholder('-'),
                TextColumn::make('ip_address')
                    ->label('IP')
                    ->searchable(),
            ])
            ->filters([
                SelectFilter::make('event')
                    ->label('Tipo de evento')
                    ->options([
                        'prescription.issued' => 'Emisión de receta',
                        'prescription.dispensed' => 'Dispensación',
                        'prescription.cloned' => 'Repetición de tratamiento',
                        'prescription.nulled' => 'Anulación de receta',
                        'prescription.public_pdf_downloaded' => 'Descarga pública PDF',
                        'medic.verified' => 'Aprobación de médico',
                        'profile.deleted' => 'Eliminación de perfil',
                    ]),
            ]);
    }
}

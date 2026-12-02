<?php

namespace App\Filament\Pharmacy\Resources\PrescriptionDispensations\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PrescriptionDispensationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('dispensed_at', 'desc')
            ->columns([
                TextColumn::make('dispensed_at')
                    ->label('Fecha de Despacho')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
                TextColumn::make('prescription.id')
                    ->label('Récipe #')
                    ->sortable(),
                TextColumn::make('prescription.patient.first_name')
                    ->label('Paciente')
                    ->formatStateUsing(fn ($record): string => trim(($record->prescription?->patient?->first_name ?? '').' '.($record->prescription?->patient?->last_name ?? '')))
                    ->searchable(),
                TextColumn::make('pharmacy_name')
                    ->label('Farmacia')
                    ->placeholder('Sin especificar')
                    ->searchable(),
                TextColumn::make('mode')
                    ->label('Modalidad')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'full' ? 'Total' : 'Parcial'),
                TextColumn::make('items_count')
                    ->counts('items')
                    ->label('Renglones'),
                TextColumn::make('dispensedBy.name')
                    ->label('Farmacéutico'),
            ]);
    }
}

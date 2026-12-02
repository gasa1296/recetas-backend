<?php

namespace App\Filament\Pharmacy\Resources\PrescriptionDispensations;

use App\Filament\Pharmacy\Resources\PrescriptionDispensations\Pages\ListPrescriptionDispensations;
use App\Filament\Pharmacy\Resources\PrescriptionDispensations\Tables\PrescriptionDispensationsTable;
use App\Models\PrescriptionDispensation;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class PrescriptionDispensationResource extends Resource
{
    protected static ?string $model = PrescriptionDispensation::class;

    protected static ?string $navigationLabel = 'Historial de Despachos';

    protected static ?string $modelLabel = 'Dispensación';

    protected static ?string $pluralModelLabel = 'Historial de Dispensaciones';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return PrescriptionDispensationsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPrescriptionDispensations::route('/'),
        ];
    }
}

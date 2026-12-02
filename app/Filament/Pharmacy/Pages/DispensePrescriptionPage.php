<?php

namespace App\Filament\Pharmacy\Pages;

use App\Models\Prescription;
use App\Services\Prescription\ClinicalSafetyService;
use App\Services\Prescription\DispensationService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class DispensePrescriptionPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static ?string $navigationLabel = 'Despachar Récipe';

    protected static ?string $title = 'Dispensación Farmacéutica de Récipes';

    protected string $view = 'filament.pharmacy.pages.dispense-prescription-page';

    public string $searchHash = '';

    public string $pharmacyName = '';

    public string $notes = '';

    /** @var array<int, int|string> */
    public array $quantities = [];

    /** @var array<int, string> */
    public array $lots = [];

    public ?int $loadedPrescriptionId = null;

    public ?Prescription $loadedPrescription = null;

    /** @var array<int, array<string, mixed>> */
    public array $ledgerItems = [];

    /** @var array<int, array<string, mixed>> */
    public array $dispensations = [];

    public bool $isControlledPrescription = false;

    public function lookupPrescription(): void
    {
        $raw = trim($this->searchHash);
        $hash = $raw;

        if (preg_match('/([a-fA-F0-9]{64})/', $raw, $matches)) {
            $hash = strtolower($matches[1]);
        }

        $prescription = Prescription::with([
            'patient',
            'user',
            'specialty',
            'room',
            'medicaments',
            'dispensations.items',
            'dispensations.dispensedBy',
        ])->where('prescription_hash', $hash)->first();

        if (! $prescription) {
            $this->loadedPrescription = null;
            $this->loadedPrescriptionId = null;
            $this->ledgerItems = [];
            $this->dispensations = [];

            Notification::make()
                ->title('Récipe no encontrado')
                ->body('No existe ninguna prescripción asociada al hash o enlace QR ingresado.')
                ->danger()
                ->send();

            return;
        }

        $this->hydratePrescriptionState($prescription);
    }

    public function submitDispensation(): void
    {
        if (! $this->loadedPrescriptionId) {
            return;
        }

        $actor = auth()->user();
        if (! $actor || (! $actor->hasRole('farmacia') && ! $actor->hasRole('admin'))) {
            Notification::make()
                ->title('Acceso no autorizado')
                ->danger()
                ->send();

            return;
        }

        $items = [];
        foreach ($this->ledgerItems as $entry) {
            $medId = (int) $entry['medicament_id'];
            $qty = (int) ($this->quantities[$medId] ?? 0);
            if ($qty > 0) {
                $items[] = [
                    'medicament_id' => $medId,
                    'quantity_dispensed' => $qty,
                    'lot_number' => $this->lots[$medId] ?? null,
                ];
            }
        }

        try {
            app(DispensationService::class)->dispense($this->loadedPrescriptionId, $actor, [
                'pharmacy_name' => $this->pharmacyName,
                'notes' => $this->notes,
                'items' => $items,
            ]);

            $fresh = Prescription::with([
                'patient',
                'user',
                'specialty',
                'room',
                'medicaments',
                'dispensations.items',
                'dispensations.dispensedBy',
            ])->findOrFail($this->loadedPrescriptionId);

            $this->hydratePrescriptionState($fresh);
            $this->notes = '';

            Notification::make()
                ->title('Dispensación registrada')
                ->body('El saldo por renglón y la bitácora médico-legal han sido actualizados.')
                ->success()
                ->send();
        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? 'No se pudo completar el despacho.';
            Notification::make()
                ->title('Error de validación')
                ->body($firstMessage)
                ->danger()
                ->send();
        }
    }

    protected function hydratePrescriptionState(Prescription $prescription): void
    {
        $this->loadedPrescription = $prescription;
        $this->loadedPrescriptionId = $prescription->id;

        $summary = app(DispensationService::class)->getLedgerSummary($prescription);
        $this->ledgerItems = $summary['items'];
        $this->dispensations = $summary['dispensations'];

        $safety = app(ClinicalSafetyService::class);
        $this->isControlledPrescription = $prescription->medicaments->contains(fn ($m) => $safety->isControlled($m));

        $this->quantities = [];
        $this->lots = [];
        foreach ($this->ledgerItems as $entry) {
            $medId = (int) $entry['medicament_id'];
            $this->quantities[$medId] = (int) $entry['quantity_remaining'];
            $this->lots[$medId] = '';
        }
    }
}

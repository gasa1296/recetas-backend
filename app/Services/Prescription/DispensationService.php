<?php

namespace App\Services\Prescription;

use App\Models\Prescription;
use App\Models\PrescriptionDispensation;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DispensationService
{
    public function __construct(
        protected AuditLoggerService $auditLogger,
    ) {}

    /**
     * Build per-medicament remaining balances and dispensation history for a prescription.
     *
     * @return array{items: array<int, array<string, mixed>>, dispensations: array<int, array<string, mixed>>}
     */
    public function getLedgerSummary(Prescription $prescription): array
    {
        $prescription->loadMissing(['medicaments', 'dispensations.items', 'dispensations.dispensedBy']);

        $dispensedByMedicament = [];
        foreach ($prescription->dispensations as $dispensation) {
            foreach ($dispensation->items as $item) {
                $medId = (int) $item->medicament_id;
                $dispensedByMedicament[$medId] = ($dispensedByMedicament[$medId] ?? 0) + (int) $item->quantity_dispensed;
            }
        }

        $items = $prescription->medicaments->map(function ($med) use ($dispensedByMedicament, $prescription) {
            $prescribed = max(0, (int) ($med->pivot->medicament_quantity ?? 0));
            $recordedDispensed = (int) ($dispensedByMedicament[(int) $med->id] ?? 0);

            $isFullyMarked = (int) $prescription->status === (int) config('custom.prescription.status_keys.fully_dispensed');
            if ($isFullyMarked && $recordedDispensed === 0 && $prescribed > 0) {
                $recordedDispensed = $prescribed;
            }

            $remaining = max(0, $prescribed - $recordedDispensed);

            return [
                'medicament_id' => $med->id,
                'active_ingredient' => $med->active_ingredient,
                'concentration' => $med->concentration,
                'type' => $med->type,
                'group' => $med->group,
                'quantity_prescribed' => $prescribed,
                'quantity_dispensed' => min($prescribed > 0 ? $prescribed : $recordedDispensed, $recordedDispensed),
                'quantity_remaining' => $remaining,
                'is_fully_dispensed' => $prescribed > 0 ? $remaining === 0 : $isFullyMarked,
            ];
        })->values()->all();

        $history = $prescription->dispensations->map(function (PrescriptionDispensation $dispensation) {
            return [
                'id' => $dispensation->id,
                'mode' => $dispensation->mode,
                'pharmacy_name' => $dispensation->pharmacy_name,
                'notes' => $dispensation->notes,
                'dispensed_at' => $dispensation->dispensed_at?->toIso8601String(),
                'dispensed_by_id' => $dispensation->dispensed_by_id,
                'dispensed_by' => $dispensation->dispensedBy ? [
                    'id' => $dispensation->dispensedBy->id,
                    'name' => trim("{$dispensation->dispensedBy->first_name} {$dispensation->dispensedBy->last_name}"),
                ] : null,
                'items' => $dispensation->items->map(fn ($item) => [
                    'medicament_id' => $item->medicament_id,
                    'quantity_prescribed' => (int) $item->quantity_prescribed,
                    'quantity_dispensed' => (int) $item->quantity_dispensed,
                    'lot_number' => $item->lot_number,
                    'notes' => $item->notes,
                ])->values()->all(),
            ];
        })->values()->all();

        return [
            'items' => $items,
            'dispensations' => $history,
        ];
    }

    /**
     * Execute a full, partial, or itemized dispensation inside an atomic DB transaction.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function dispense(int|string|Prescription $prescriptionOrHash, User $actor, array $payload = []): array
    {
        return DB::transaction(function () use ($prescriptionOrHash, $actor, $payload): array {
            $query = Prescription::query()->lockForUpdate();

            if ($prescriptionOrHash instanceof Prescription) {
                $prescriptionModel = $query->findOrFail($prescriptionOrHash->id);
            } elseif (is_int($prescriptionOrHash) || ctype_digit((string) $prescriptionOrHash)) {
                $prescriptionModel = $query->findOrFail((int) $prescriptionOrHash);
            } else {
                $prescriptionModel = $query->where('prescription_hash', $prescriptionOrHash)->firstOrFail();
            }

            $prescriptionModel->loadMissing(['medicaments', 'dispensations.items']);

            $activeStatus = (int) config('custom.prescription.status_keys.active');
            $partialStatus = (string) config('custom.prescription.status_keys.partially_dispensed');
            $fullStatus = (string) config('custom.prescription.status_keys.fully_dispensed');

            if ((int) $prescriptionModel->status !== $activeStatus && (int) $prescriptionModel->status !== (int) $partialStatus) {
                throw ValidationException::withMessages([
                    'status' => ['Prescription cannot be dispensed in its current state.'],
                ]);
            }

            if ($prescriptionModel->expires_at && now()->greaterThan($prescriptionModel->expires_at->copy()->endOfDay())) {
                throw ValidationException::withMessages([
                    'expires_at' => [__('messages.prescription_expired')],
                ]);
            }

            $summaryBefore = $this->getLedgerSummary($prescriptionModel);
            $ledgerByMedId = collect($summaryBefore['items'])->keyBy('medicament_id');

            $dispensedAt = now();
            $pharmacyName = isset($payload['pharmacy_name']) ? trim((string) $payload['pharmacy_name']) : null;
            $notes = isset($payload['notes']) ? trim((string) $payload['notes']) : null;
            $hasExplicitItems = array_key_exists('items', $payload) && $payload['items'] !== null;
            $rawItems = $payload['items'] ?? null;

            $dispensationItemsToCreate = [];

            if ($hasExplicitItems) {
                if (! is_array($rawItems) || empty($rawItems)) {
                    throw ValidationException::withMessages([
                        'items' => ['Debe indicar al menos una cantidad mayor a cero para registrar la dispensación.'],
                    ]);
                }

                $totalRequested = 0;
                $requestedByMed = [];

                foreach ($rawItems as $index => $entry) {
                    $medId = (int) ($entry['medicament_id'] ?? 0);
                    $qty = (int) ($entry['quantity_dispensed'] ?? 0);

                    if ($qty <= 0) {
                        continue;
                    }

                    if (! $ledgerByMedId->has($medId)) {
                        throw ValidationException::withMessages([
                            "items.{$index}.medicament_id" => ['El medicamento indicado no pertenece a esta prescripción.'],
                        ]);
                    }

                    $ledgerEntry = $ledgerByMedId->get($medId);
                    $remaining = (int) $ledgerEntry['quantity_remaining'];
                    $accumulated = ($requestedByMed[$medId] ?? 0) + $qty;

                    if ($accumulated > $remaining) {
                        throw ValidationException::withMessages([
                            "items.{$index}.quantity_dispensed" => [
                                "La cantidad acumulada a dispensar ({$accumulated}) supera el saldo pendiente ({$remaining}) para {$ledgerEntry['active_ingredient']}.",
                            ],
                        ]);
                    }

                    $requestedByMed[$medId] = $accumulated;
                    $totalRequested += $qty;
                    $dispensationItemsToCreate[] = [
                        'medicament_id' => $medId,
                        'quantity_prescribed' => (int) $ledgerEntry['quantity_prescribed'],
                        'quantity_dispensed' => $qty,
                        'lot_number' => isset($entry['lot_number']) ? trim((string) $entry['lot_number']) : null,
                        'notes' => isset($entry['notes']) ? trim((string) $entry['notes']) : null,
                    ];
                }

                if ($totalRequested === 0) {
                    throw ValidationException::withMessages([
                        'items' => ['Debe indicar al menos una cantidad mayor a cero para registrar la dispensación.'],
                    ]);
                }

                $newStatus = $this->resolveStatusAfterItems($ledgerByMedId, $dispensationItemsToCreate, $partialStatus, $fullStatus);
                $mode = $newStatus === $fullStatus ? 'full' : 'partial';
            } else {
                $requestedMode = ($payload['mode'] ?? 'full') === 'partial' ? 'partial' : 'full';
                $mode = $requestedMode;
                $newStatus = $requestedMode === 'partial' ? $partialStatus : $fullStatus;

                if ($requestedMode === 'full') {
                    foreach ($ledgerByMedId as $medId => $ledgerEntry) {
                        $remaining = (int) $ledgerEntry['quantity_remaining'];
                        if ($remaining > 0) {
                            $dispensationItemsToCreate[] = [
                                'medicament_id' => (int) $medId,
                                'quantity_prescribed' => (int) $ledgerEntry['quantity_prescribed'],
                                'quantity_dispensed' => $remaining,
                                'lot_number' => null,
                                'notes' => 'Despacho total automático',
                            ];
                        }
                    }
                }
            }

            $dispensation = $prescriptionModel->dispensations()->create([
                'dispensed_by_id' => $actor->id,
                'pharmacy_name' => $pharmacyName !== '' ? $pharmacyName : null,
                'mode' => $mode,
                'notes' => $notes !== '' ? $notes : null,
                'dispensed_at' => $dispensedAt,
            ]);

            if (! empty($dispensationItemsToCreate)) {
                $dispensation->items()->createMany($dispensationItemsToCreate);
            }

            $prescriptionModel->forceFill([
                'status' => $newStatus,
                'dispensed_by_id' => $actor->id,
                'dispensed_at' => $dispensedAt,
            ])->save();

            $prescriptionModel->unsetRelation('dispensations');
            $ledgerAfter = $this->getLedgerSummary($prescriptionModel->fresh(['medicaments', 'dispensations.items', 'dispensations.dispensedBy']));

            $this->auditLogger->log(
                'prescription.dispensed',
                $prescriptionModel,
                [
                    'dispensation_id' => $dispensation->id,
                    'mode' => $mode,
                    'new_status' => $newStatus,
                    'pharmacy_name' => $dispensation->pharmacy_name,
                    'items_count' => count($dispensationItemsToCreate),
                ],
                $actor
            );

            return [
                'status' => $prescriptionModel->status,
                'status_label' => config("custom.prescription.status.{$prescriptionModel->status}"),
                'dispensed_at' => $dispensedAt->toIso8601String(),
                'dispensed_by_id' => $actor->id,
                'dispensed_by' => [
                    'id' => $actor->id,
                    'name' => trim("{$actor->first_name} {$actor->last_name}"),
                ],
                'dispensation_id' => $dispensation->id,
                'ledger' => $ledgerAfter['items'],
                'dispensations' => $ledgerAfter['dispensations'],
            ];
        });
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $ledgerByMedId
     * @param  array<int, array<string, mixed>>  $newItems
     */
    protected function resolveStatusAfterItems($ledgerByMedId, array $newItems, string $partialStatus, string $fullStatus): string
    {
        $addedByMed = collect($newItems)->groupBy('medicament_id')->map(fn ($rows) => $rows->sum('quantity_dispensed'));

        $allCompleted = true;
        foreach ($ledgerByMedId as $medId => $entry) {
            $prescribed = (int) $entry['quantity_prescribed'];
            if ($prescribed <= 0) {
                continue;
            }
            $remainingAfter = (int) $entry['quantity_remaining'] - (int) ($addedByMed->get($medId) ?? 0);
            if ($remainingAfter > 0) {
                $allCompleted = false;
                break;
            }
        }

        return $allCompleted ? $fullStatus : $partialStatus;
    }
}

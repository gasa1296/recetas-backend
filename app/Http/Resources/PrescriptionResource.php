<?php

namespace App\Http\Resources;

use App\Services\Prescription\ClinicalSafetyService;
use App\Services\Prescription\DispensationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PrescriptionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $safetyService = app(ClinicalSafetyService::class);
        $ledgerSummary = null;
        $ledgerByMedId = collect();

        if ($this->relationLoaded('dispensations') && $this->relationLoaded('medicaments')) {
            $ledgerSummary = app(DispensationService::class)->getLedgerSummary($this->resource);
            $ledgerByMedId = collect($ledgerSummary['items'])->keyBy('medicament_id');
        }

        $clinicalEvaluation = null;
        if ($this->relationLoaded('medicaments')) {
            $patient = $this->relationLoaded('patient') ? $this->patient : null;
            $clinicalEvaluation = $safetyService->evaluate(
                $this->medicaments,
                $this->allergy,
                $patient,
                $this->id,
                false
            );
        }

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'patient_id' => $this->patient_id,
            'room_id' => $this->room_id,
            'specialty_id' => $this->specialty_id,
            'temp' => $this->temp,
            'weight' => $this->weight,
            'height' => $this->height,
            'pressure' => $this->pressure,
            'saturation' => $this->saturation,
            'ppm' => $this->ppm,
            'allergy' => $this->allergy,
            'diagnostic' => $this->diagnostic,
            'diet' => $this->diet,
            'comments' => $this->comments,
            'user' => $this->whenLoaded('user', fn () => new MedicResource($this->user)),
            'room' => $this->whenLoaded('room', fn () => new RoomResource($this->room)),
            'patient' => $this->whenLoaded('patient', fn () => new PatientResource($this->patient)),
            'specialty' => $this->whenLoaded('specialty', fn () => new SpecialtyResource($this->specialty)),
            'dispensed_by' => $this->whenLoaded('dispensedBy', fn () => new MedicResource($this->dispensedBy)),
            'medicaments' => $this->whenLoaded('medicaments', fn () => $this->medicaments->map(function ($medicament) use ($ledgerByMedId, $safetyService) {
                $ledger = $ledgerByMedId->get($medicament->id);
                $prescribedQty = $medicament->pivot->medicament_quantity;

                return [
                    'id' => $medicament->id,
                    'active_ingredient' => $medicament->active_ingredient,
                    'concentration' => $medicament->concentration,
                    'type' => $medicament->type,
                    'group' => $medicament->group,
                    'sanitary_registration' => $medicament->sanitary_registration,
                    'presentation' => $medicament->presentation,
                    'is_controlled_substance' => $safetyService->isControlled($medicament),
                    'dosage' => $medicament->pivot->dosage,
                    'frequency' => $medicament->pivot->frequency,
                    'duration' => $medicament->pivot->duration,
                    'medicament_quantity' => $prescribedQty,
                    'dispensed_quantity' => $ledger['quantity_dispensed'] ?? 0,
                    'remaining_quantity' => $ledger['quantity_remaining'] ?? ($prescribedQty !== null ? (int) $prescribedQty : 0),
                    'medicament_quantity_letters' => $medicament->pivot->medicament_quantity_letters,
                    'recommended_brand' => $medicament->pivot->recommended_brand,
                ];
            })),
            'is_controlled_prescription' => $clinicalEvaluation['requires_special_control'] ?? false,
            'clinical_alerts' => $clinicalEvaluation['alerts'] ?? [],
            'dispensations' => $this->whenLoaded('dispensations', fn () => $ledgerSummary['dispensations'] ?? []),
            'status' => $this->status,
            'pretty_status' => $this->pretty_status,
            'prescription_hash' => $this->prescription_hash,
            'dispensed_by_id' => $this->dispensed_by_id,
            'dispensed_at' => $this->dispensed_at?->toIso8601String(),
            'issued_at' => $this->issued_at?->toIso8601String(),
            'expires_at' => $this->expires_at,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

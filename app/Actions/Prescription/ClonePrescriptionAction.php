<?php

namespace App\Actions\Prescription;

use App\Models\Prescription;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClonePrescriptionAction
{
    public function __construct(
        protected AuditLoggerService $auditLogger,
    ) {}

    public function execute(Prescription $source, User $actor): Prescription
    {
        $source->loadMissing(['medicaments', 'patient']);

        $cloned = DB::transaction(function () use ($source, $actor): Prescription {
            $clone = new Prescription;
            $clone->forceFill([
                'user_id' => $actor->id,
                'patient_id' => $source->patient_id,
                'room_id' => $source->room_id,
                'specialty_id' => $source->specialty_id,
                'allergy' => $source->allergy,
                'diagnostic' => $source->diagnostic,
                'diet' => $source->diet,
                'comments' => $source->comments,
                'status' => config('custom.prescription.status_keys.draft', 0),
                'prescription_hash' => hash('sha256', $source->id.Str::random(24).microtime(true)),
            ]);
            $clone->save();

            $syncPayload = [];
            foreach ($source->medicaments as $med) {
                $syncPayload[$med->id] = [
                    'dosage' => $med->pivot->dosage,
                    'frequency' => $med->pivot->frequency,
                    'duration' => $med->pivot->duration,
                    'medicament_quantity' => $med->pivot->medicament_quantity,
                    'medicament_quantity_letters' => $med->pivot->medicament_quantity_letters,
                    'recommended_brand' => $med->pivot->recommended_brand,
                    'brand_id' => $med->pivot->brand_id,
                    'laboratory_id' => $med->pivot->laboratory_id,
                ];
            }

            if (! empty($syncPayload)) {
                $clone->medicaments()->sync($syncPayload);
            }

            return $clone;
        });

        $this->auditLogger->log('prescription.cloned', $cloned, [
            'source_prescription_id' => $source->id,
            'patient_id' => $source->patient_id,
        ], $actor);

        return $cloned;
    }
}

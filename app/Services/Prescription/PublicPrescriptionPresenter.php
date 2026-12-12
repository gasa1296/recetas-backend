<?php

namespace App\Services\Prescription;

use App\Models\Medicament;
use App\Models\Prescription;
use Illuminate\Http\Request;

class PublicPrescriptionPresenter
{
    public function __construct(
        protected DispensationService $dispensationService,
        protected ClinicalSafetyService $clinicalSafetyService,
        protected PhiAccessGuard $phiAccessGuard,
        protected PdfIntegrityVerifier $pdfIntegrityVerifier,
    ) {}

    /**
     * Build view data for the HTML public verification page.
     *
     * @return array<string, mixed>
     */
    public function presentHtml(Request $request, Prescription $prescription): array
    {
        $prescription->loadMissing([
            'medicaments',
            'patient',
            'room',
            'specialty',
            'user',
            'signed_file',
            'dispensations.items',
            'dispensations.dispensedBy',
        ]);

        $isValid = $this->isCurrentlyValid($prescription);
        $hashOrId = $prescription->prescription_hash ?? $prescription->id;
        $phiUnlocked = $this->phiAccessGuard->isUnlocked($request, $prescription);
        $integrity = $this->pdfIntegrityVerifier->verify($prescription);
        $ledgerSummary = $this->dispensationService->getLedgerSummary($prescription);
        $isControlledPrescription = $prescription->medicaments->contains(
            fn (Medicament $m): bool => $this->clinicalSafetyService->isControlled($m)
        );

        $pdfUrl = route('public.prescription.show', [
            'prescription' => $hashOrId,
            'format' => 'pdf',
        ]);

        $dispenseUrl = route('public.prescription.dispense', [
            'prescription' => $hashOrId,
        ]);

        $authUser = auth('sanctum')->user() ?? auth()->user();
        $canDispense = (bool) ($authUser && ($authUser->hasRole('farmacia') || $authUser->hasRole('admin')));

        return [
            'prescription' => $prescription,
            'isValid' => $isValid,
            'statusLabel' => config("custom.prescription.status.{$prescription->status}"),
            'pdfUrl' => $pdfUrl,
            'dispenseUrl' => $dispenseUrl,
            'phiUnlocked' => $phiUnlocked,
            'maskedPatientName' => $this->phiAccessGuard->maskName($prescription->patient?->first_name, $prescription->patient?->last_name),
            'maskedPatientId' => $this->phiAccessGuard->maskIdentification($prescription->patient?->identification),
            'integrity' => $integrity,
            'canDispense' => $canDispense,
            'verificationAttempted' => $request->hasSession() && $request->session()->has('phi_unlock_error'),
            'ledgerItems' => collect($ledgerSummary['items'])->keyBy('medicament_id'),
            'dispensations' => $ledgerSummary['dispensations'],
            'isControlledPrescription' => $isControlledPrescription,
        ];
    }

    /**
     * Build payload for the JSON public verification endpoint.
     *
     * @return array<string, mixed>
     */
    public function presentJson(Request $request, Prescription $prescription): array
    {
        $prescription->loadMissing([
            'medicaments',
            'patient',
            'room',
            'specialty',
            'user',
            'dispensedBy',
            'signed_file',
            'dispensations.items',
            'dispensations.dispensedBy',
        ]);

        $isValid = $this->isCurrentlyValid($prescription);
        $hashOrId = $prescription->prescription_hash ?? $prescription->id;
        $unlocked = $this->phiAccessGuard->isUnlocked($request, $prescription);
        $integrity = $this->pdfIntegrityVerifier->verify($prescription);
        $ledgerSummary = $this->dispensationService->getLedgerSummary($prescription);
        $ledgerByMedId = collect($ledgerSummary['items'])->keyBy('medicament_id');
        $isControlledPrescription = $prescription->medicaments->contains(
            fn (Medicament $m): bool => $this->clinicalSafetyService->isControlled($m)
        );

        $pdfUrl = $unlocked
            ? route('public.prescription.show', [
                'prescription' => $hashOrId,
                'format' => 'pdf',
            ])
            : null;

        return [
            'id' => $prescription->id,
            'prescription_hash' => $prescription->prescription_hash,
            'status' => $prescription->status,
            'status_label' => config("custom.prescription.status.{$prescription->status}"),
            'is_valid' => $isValid,
            'is_controlled_prescription' => $isControlledPrescription,
            'phi_unlocked' => $unlocked,
            'issued_at' => ($prescription->issued_at ?? $prescription->updated_at)?->toIso8601String(),
            'expires_at' => $prescription->expires_at,
            'dispensed_at' => $prescription->dispensed_at?->toIso8601String(),
            'dispensed_by_id' => $prescription->dispensed_by_id,
            'dispensed_by' => $prescription->dispensedBy ? [
                'id' => $prescription->dispensedBy->id,
                'name' => trim("{$prescription->dispensedBy->first_name} {$prescription->dispensedBy->last_name}"),
            ] : null,
            'signature_verification' => array_merge($integrity, [
                'issuer_type' => 'institutional_pki',
                'verification_channel' => 'official_web_ssl',
                'security_notice' => 'Documento firmado digitalmente con integridad criptográfica verificada mediante huella SHA-256.',
            ]),
            'pdf_url' => $pdfUrl,
            'doctor' => [
                'name' => $prescription->user ? "{$prescription->user->first_name} {$prescription->user->last_name}" : null,
                'identification' => $prescription->user?->identification,
                'specialty' => $prescription->specialty?->name,
            ],
            'patient' => [
                'name' => $unlocked
                    ? ($prescription->patient ? "{$prescription->patient->first_name} {$prescription->patient->last_name}" : null)
                    : $this->phiAccessGuard->maskName($prescription->patient?->first_name, $prescription->patient?->last_name),
                'identification' => $unlocked
                    ? $prescription->patient?->identification
                    : $this->phiAccessGuard->maskIdentification($prescription->patient?->identification),
            ],
            'room' => [
                'name' => $prescription->room?->name,
                'address' => $prescription->room?->address,
            ],
            'medicaments' => $prescription->medicaments->map(function (Medicament $m) use ($ledgerByMedId): array {
                $ledger = $ledgerByMedId->get($m->id);

                return [
                    'id' => $m->id,
                    'active_ingredient' => $m->active_ingredient,
                    'dosage' => $m->pivot->dosage,
                    'frequency' => $m->pivot->frequency,
                    'duration' => $m->pivot->duration,
                    'medicament_quantity' => $m->pivot->medicament_quantity,
                    'dispensed_quantity' => $ledger['quantity_dispensed'] ?? 0,
                    'remaining_quantity' => $ledger['quantity_remaining'] ?? (int) ($m->pivot->medicament_quantity ?? 0),
                    'recommended_brand' => $m->pivot->recommended_brand,
                    'is_controlled_substance' => $this->clinicalSafetyService->isControlled($m),
                ];
            }),
            'dispensations' => $ledgerSummary['dispensations'],
        ];
    }

    protected function isCurrentlyValid(Prescription $prescription): bool
    {
        return (string) $prescription->status === (string) config('custom.prescription.status_keys.active')
            && (! $prescription->expires_at || now()->lessThanOrEqualTo($prescription->expires_at->copy()->endOfDay()));
    }
}

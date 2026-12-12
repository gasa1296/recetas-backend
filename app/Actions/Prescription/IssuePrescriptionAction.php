<?php

namespace App\Actions\Prescription;

use App\Contracts\DigitalSignerInterface;
use App\Contracts\PrescriptionRendererInterface;
use App\Models\Prescription;
use App\Models\User;
use App\Notifications\PrescriptionReadyNotification;
use App\Services\Media\FileStorageService;
use App\Services\Prescription\PrescriptionExpirationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IssuePrescriptionAction
{
    public function __construct(
        protected PrescriptionExpirationService $expirationService,
        protected PrescriptionRendererInterface $renderer,
        protected DigitalSignerInterface $signer,
        protected FileStorageService $fileStorage,
    ) {}

    /**
     * Complete and issue a draft prescription inside an atomic transaction.
     *
     * @param  Prescription  $prescription  The prescription in draft state
     * @param  User  $doctor  The issuing doctor
     * @param  string|null  $signature  Optional base64 or handwritten signature
     * @param  bool  $saveSignature  Whether to save this signature on the doctor profile
     */
    public function execute(
        Prescription $prescription,
        User $doctor,
        ?string $signature = null,
        bool $saveSignature = false
    ): Prescription {
        return DB::transaction(function () use ($prescription, $doctor, $signature, $saveSignature): Prescription {
            $lockedPrescription = Prescription::query()
                ->lockForUpdate()
                ->with(['user', 'patient', 'room', 'specialty', 'medicaments'])
                ->findOrFail($prescription->id);

            $draftStatus = (string) config('custom.prescription.status_keys.draft');
            if ((string) $lockedPrescription->status !== $draftStatus) {
                throw ValidationException::withMessages([
                    'status' => ['La receta médica ya fue emitida o no se encuentra en estado borrador.'],
                ]);
            }

            $expirationData = $this->expirationService->calculateExpiration($lockedPrescription);
            $expirationDays = $expirationData['days'];
            $expiresAt = $expirationData['expires_at'];

            $effectiveSignature = $signature ?: $doctor->saved_signature;

            if ($saveSignature && ! empty($signature)) {
                $doctor->update(['saved_signature' => $signature]);
            }

            $signatureForPdf = $expirationDays != 0 ? $effectiveSignature : null;
            $pdfContent = $this->renderer->render($lockedPrescription, $signatureForPdf);
            $issuedAt = now();
            $activeStatus = config('custom.prescription.status_keys.active');

            if ($expirationDays == 0) {
                $this->fileStorage->storePrescriptionPdf($lockedPrescription, $pdfContent, 'unsigned');
                $lockedPrescription->forceFill([
                    'status' => $activeStatus,
                    'expires_at' => $expiresAt,
                    'issued_at' => $issuedAt,
                ])->save();

                return $lockedPrescription->fresh(['user', 'patient', 'room', 'specialty', 'medicaments']);
            }

            $signerName = trim("{$doctor->first_name} {$doctor->last_name}");
            $metadata = [
                'Name' => ! empty($signerName) ? $signerName : config('app.name'),
                'Location' => $lockedPrescription->room?->address ?? '',
                'Reason' => 'Prescripción Médica #'.$lockedPrescription->id.($lockedPrescription->room ? ' - '.$lockedPrescription->room->name : ''),
                'ContactInfo' => $doctor->email,
            ];

            $signedPdf = $this->signer->signPdf($pdfContent, $doctor, $metadata);
            $this->fileStorage->storePrescriptionPdf($lockedPrescription, $signedPdf, 'signed');

            $lockedPrescription->forceFill([
                'status' => $activeStatus,
                'expires_at' => $expiresAt,
                'issued_at' => $issuedAt,
            ])->save();

            $freshPrescription = $lockedPrescription->fresh(['user', 'patient', 'room', 'specialty', 'medicaments', 'signed_file']);

            if ($freshPrescription->patient) {
                DB::afterCommit(function () use ($freshPrescription): void {
                    $freshPrescription->patient?->notify(new PrescriptionReadyNotification($freshPrescription));
                });
            }

            return $freshPrescription;
        });
    }
}

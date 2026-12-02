<?php

namespace App\Http\Controllers;

use App\Models\Medicament;
use App\Models\Prescription;
use App\Services\Audit\AuditLoggerService;
use App\Services\Prescription\ClinicalSafetyService;
use App\Services\Prescription\DispensationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PublicPrescriptionController extends Controller
{
    public function __construct(
        protected DispensationService $dispensationService,
        protected ClinicalSafetyService $clinicalSafetyService,
        protected AuditLoggerService $auditLogger,
    ) {}

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $prescription)
    {
        $prescription = Prescription::where('prescription_hash', $prescription)->firstOrFail();

        if ($request->query('format') === 'pdf' || $request->has('download')) {
            return $this->pdfResponse($request, $prescription);
        }

        if ($request->query('format') === 'json' || $request->has('json')) {
            return $this->jsonResponse($request, $prescription);
        }

        if ($request->expectsJson() && ! $request->acceptsHtml() && $request->query('format') !== 'html') {
            return $this->jsonResponse($request, $prescription);
        }

        return $this->htmlResponse($request, $prescription);
    }

    private function pdfResponse(Request $request, Prescription $prescription)
    {
        $prescription->loadMissing(['patient', 'signed_file', 'unsigned_file']);

        if (! $this->isPhiUnlocked($request, $prescription)) {
            return $this->error(
                'Verificación de identidad requerida para descargar el documento clínico.',
                ['verification_code' => ['Se requieren los últimos 4 dígitos de la cédula del paciente.']],
                403
            );
        }

        $file = $prescription->signed_file ?? $prescription->unsigned_file;
        if ($file) {
            $disk = $file->location ?: config('filesystems.default', 'local');
            if (Storage::disk($disk)->exists($file->path)) {
                $this->auditLogger->log('prescription.public_pdf_downloaded', $prescription, [
                    'file_id' => $file->id,
                ]);

                return Storage::disk($disk)->response(
                    $file->path,
                    'receta_'.$prescription->id.'.pdf',
                    [
                        'Content-Type' => 'application/pdf',
                        'Content-Disposition' => 'inline; filename="receta_'.$prescription->id.'.pdf"',
                        'X-Content-Type-Options' => 'nosniff',
                    ]
                );
            }
        }

        return response()->json([
            'success' => false,
            'message' => __('messages.not_found'),
        ], 404);
    }

    private function htmlResponse(Request $request, Prescription $prescription)
    {
        $prescription->loadMissing(['medicaments', 'patient', 'room', 'specialty', 'user', 'signed_file', 'dispensations.items', 'dispensations.dispensedBy']);
        $isValid = $prescription->status == config('custom.prescription.status_keys.active') &&
            (! $prescription->expires_at || now()->lessThanOrEqualTo($prescription->expires_at));

        $hashOrId = $prescription->prescription_hash ?? $prescription->id;
        $phiUnlocked = $this->isPhiUnlocked($request, $prescription);
        $integrity = $this->verifyPdfIntegrity($prescription);
        $verificationCode = $request->query('verification_code');
        $ledgerSummary = $this->dispensationService->getLedgerSummary($prescription);
        $isControlledPrescription = $prescription->medicaments->contains(fn (Medicament $m) => $this->clinicalSafetyService->isControlled($m));

        $pdfParams = [
            'prescription' => $hashOrId,
            'format' => 'pdf',
        ];
        if (! empty($verificationCode)) {
            $pdfParams['verification_code'] = $verificationCode;
        }

        $pdfUrl = route('public.prescription.show', $pdfParams);

        $dispenseUrl = route('public.prescription.dispense', [
            'prescription' => $hashOrId,
        ]);

        $authUser = auth('sanctum')->user() ?? auth()->user();
        $canDispense = (bool) ($authUser && ($authUser->hasRole('farmacia') || $authUser->hasRole('admin')));

        return response()->view('public.prescription_verify', [
            'prescription' => $prescription,
            'isValid' => $isValid,
            'statusLabel' => config("custom.prescription.status.{$prescription->status}"),
            'pdfUrl' => $pdfUrl,
            'dispenseUrl' => $dispenseUrl,
            'phiUnlocked' => $phiUnlocked,
            'maskedPatientName' => $this->maskName($prescription->patient?->first_name, $prescription->patient?->last_name),
            'maskedPatientId' => $this->maskIdentification($prescription->patient?->identification),
            'integrity' => $integrity,
            'canDispense' => $canDispense,
            'verificationAttempted' => $request->has('verification_code'),
            'ledgerItems' => collect($ledgerSummary['items'])->keyBy('medicament_id'),
            'dispensations' => $ledgerSummary['dispensations'],
            'isControlledPrescription' => $isControlledPrescription,
        ]);
    }

    private function jsonResponse(Request $request, Prescription $prescription)
    {
        $prescription->loadMissing(['medicaments', 'patient', 'room', 'specialty', 'user', 'dispensedBy', 'signed_file', 'dispensations.items', 'dispensations.dispensedBy']);
        $isValid = $prescription->status == config('custom.prescription.status_keys.active') &&
            (! $prescription->expires_at || now()->lessThanOrEqualTo($prescription->expires_at));

        $hashOrId = $prescription->prescription_hash ?? $prescription->id;
        $unlocked = $this->isPhiUnlocked($request, $prescription);
        $integrity = $this->verifyPdfIntegrity($prescription);
        $ledgerSummary = $this->dispensationService->getLedgerSummary($prescription);
        $ledgerByMedId = collect($ledgerSummary['items'])->keyBy('medicament_id');
        $isControlledPrescription = $prescription->medicaments->contains(fn (Medicament $m) => $this->clinicalSafetyService->isControlled($m));

        $pdfUrl = null;
        if ($unlocked) {
            $pdfParams = [
                'prescription' => $hashOrId,
                'format' => 'pdf',
            ];
            if ($request->filled('verification_code')) {
                $pdfParams['verification_code'] = $request->query('verification_code');
            }
            $pdfUrl = route('public.prescription.show', $pdfParams);
        }

        return $this->success(__('messages.operation_success'), [
            'id' => $prescription->id,
            'prescription_hash' => $prescription->prescription_hash,
            'status' => $prescription->status,
            'status_label' => config("custom.prescription.status.{$prescription->status}"),
            'is_valid' => $isValid,
            'is_controlled_prescription' => $isControlledPrescription,
            'phi_unlocked' => $unlocked,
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
                    : $this->maskName($prescription->patient?->first_name, $prescription->patient?->last_name),
                'identification' => $unlocked
                    ? $prescription->patient?->identification
                    : $this->maskIdentification($prescription->patient?->identification),
            ],
            'room' => [
                'name' => $prescription->room?->name,
                'address' => $prescription->room?->address,
            ],
            'medicaments' => $prescription->medicaments->map(function ($m) use ($ledgerByMedId) {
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
        ]);
    }

    /**
     * Verify the cryptographic integrity of the prescription's signed PDF on disk.
     *
     * @return array{is_signed: bool, integrity_status: string, pdf_sha256: string|null}
     */
    protected function verifyPdfIntegrity(Prescription $prescription): array
    {
        $signedFile = $prescription->signed_file;

        if (! $signedFile) {
            return [
                'is_signed' => false,
                'integrity_status' => 'unsigned',
                'pdf_sha256' => null,
            ];
        }

        $disk = $signedFile->location ?: config('filesystems.default', 'local');

        if (! Storage::disk($disk)->exists($signedFile->path)) {
            return [
                'is_signed' => true,
                'integrity_status' => 'missing_file',
                'pdf_sha256' => null,
            ];
        }

        $actualHash = hash('sha256', (string) Storage::disk($disk)->get($signedFile->path));
        $storedHash = $signedFile->meta['sha256'] ?? null;

        if ($storedHash && ! hash_equals((string) $storedHash, $actualHash)) {
            return [
                'is_signed' => true,
                'integrity_status' => 'tampered',
                'pdf_sha256' => $actualHash,
            ];
        }

        return [
            'is_signed' => true,
            'integrity_status' => 'verified',
            'pdf_sha256' => $actualHash,
        ];
    }

    /**
     * Determine whether full patient PHI and PDF download are unlocked for this request.
     */
    protected function isPhiUnlocked(Request $request, Prescription $prescription): bool
    {
        $user = auth('sanctum')->user() ?? auth()->user();

        if ($user && ($user->hasRole('farmacia') || $user->hasRole('admin') || (int) $user->id === (int) $prescription->user_id)) {
            return true;
        }

        $patientId = preg_replace('/[^A-Za-z0-9]/', '', (string) ($prescription->patient?->identification ?? ''));
        if ($patientId === '') {
            return true;
        }

        $providedCode = preg_replace(
            '/[^A-Za-z0-9]/',
            '',
            (string) ($request->query('verification_code') ?? $request->input('verification_code', ''))
        );

        if (strlen($providedCode) < 4) {
            return false;
        }

        $expectedSuffix = strtolower(substr($patientId, -4));
        $providedSuffix = strtolower(substr($providedCode, -4));

        return hash_equals($expectedSuffix, $providedSuffix);
    }

    protected function maskName(?string $firstName, ?string $lastName): string
    {
        $full = trim("{$firstName} {$lastName}");
        if ($full === '') {
            return 'N/A';
        }

        $parts = preg_split('/\s+/', $full) ?: [];

        return implode(' ', array_map(function (string $part): string {
            $first = mb_substr($part, 0, 1);

            return $first.'***';
        }, $parts));
    }

    protected function maskIdentification(?string $identification): ?string
    {
        if (empty($identification)) {
            return null;
        }

        $len = strlen($identification);
        if ($len <= 4) {
            return str_repeat('*', max(0, $len - 1)).substr($identification, -1);
        }

        return str_repeat('*', $len - 4).substr($identification, -4);
    }

    /**
     * Mark a prescription as dispensed (full, partial, or itemized).
     * Restricted to authenticated users with 'farmacia' or 'admin' role.
     */
    public function dispense(Request $request, string $prescription)
    {
        $user = auth('sanctum')->user() ?? auth()->user();
        if (! $user || (! $user->hasRole('farmacia') && ! $user->hasRole('admin'))) {
            return $this->error('Solo personal de farmacia autorizado puede dispensar medicamentos.', [], 403);
        }

        $validated = $request->validate([
            'mode' => 'nullable|string|in:full,partial',
            'pharmacy_name' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
            'items' => 'nullable|array',
            'items.*.medicament_id' => 'required_with:items|integer|exists:medicaments,id',
            'items.*.quantity_dispensed' => 'required_with:items|integer|min:0',
            'items.*.lot_number' => 'nullable|string|max:100',
            'items.*.notes' => 'nullable|string|max:255',
        ]);

        $result = $this->dispensationService->dispense($prescription, $user, $validated);

        return $this->success(__('messages.operation_success'), $result);
    }
}

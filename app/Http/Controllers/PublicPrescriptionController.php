<?php

namespace App\Http\Controllers;

use App\Models\Prescription;
use App\Services\Audit\AuditLoggerService;
use App\Services\Prescription\DispensationService;
use App\Services\Prescription\PhiAccessGuard;
use App\Services\Prescription\PublicPrescriptionPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PublicPrescriptionController extends Controller
{
    public function __construct(
        protected DispensationService $dispensationService,
        protected AuditLoggerService $auditLogger,
        protected PhiAccessGuard $phiAccessGuard,
        protected PublicPrescriptionPresenter $presenter,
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

    /**
     * Verify patient identity via POST and issue a short-lived PHI unlock session/token.
     */
    public function unlock(Request $request, string $prescription)
    {
        $prescriptionModel = Prescription::where('prescription_hash', $prescription)->firstOrFail();

        $validated = $request->validate([
            'verification_code' => ['required', 'string', 'min:4', 'max:32'],
        ]);

        $result = $this->phiAccessGuard->attemptUnlock(
            $request,
            $prescriptionModel,
            $validated['verification_code']
        );

        if (! $result['unlocked']) {
            if ($request->expectsJson()) {
                return $this->error(
                    'Código de verificación incorrecto.',
                    ['verification_code' => ['Código de verificación incorrecto.']],
                    403
                );
            }

            return redirect()
                ->route('public.prescription.show', ['prescription' => $prescriptionModel->prescription_hash])
                ->with('phi_unlock_error', 'Código de verificación incorrecto.');
        }

        if ($request->expectsJson()) {
            return $this->success(__('messages.operation_success'), [
                'unlocked' => true,
                'unlock_token' => $result['token'],
                'expires_at' => $result['expires_at'],
            ]);
        }

        return redirect()->route('public.prescription.show', [
            'prescription' => $prescriptionModel->prescription_hash,
        ]);
    }

    private function pdfResponse(Request $request, Prescription $prescription)
    {
        $prescription->loadMissing(['patient', 'signed_file', 'unsigned_file']);

        if (! $this->phiAccessGuard->isUnlocked($request, $prescription)) {
            return $this->error(
                'Verificación de identidad requerida para descargar el documento clínico.',
                ['verification_code' => ['Debe verificar la identidad del paciente mediante el flujo autorizado.']],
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
        return response()->view(
            'public.prescription_verify',
            $this->presenter->presentHtml($request, $prescription)
        );
    }

    private function jsonResponse(Request $request, Prescription $prescription)
    {
        return $this->success(
            __('messages.operation_success'),
            $this->presenter->presentJson($request, $prescription)
        );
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

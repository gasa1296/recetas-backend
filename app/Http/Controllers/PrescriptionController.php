<?php

namespace App\Http\Controllers;

use App\Actions\Prescription\IssuePrescriptionAction;
use App\Http\Requests\FinishPrescriptionRequest;
use App\Http\Requests\PrescriptionRequest;
use App\Http\Requests\SearchRequest;
use App\Http\Resources\PrescriptionCollection;
use App\Http\Resources\PrescriptionResource;
use App\Jobs\IssuePrescriptionJob;
use App\Models\Medicament;
use App\Models\Patient;
use App\Models\Prescription;
use App\Notifications\PrescriptionReadyNotification;
use App\Services\Audit\AuditLoggerService;
use App\Services\Media\FileStorageService;
use App\Services\Prescription\ClinicalSafetyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PrescriptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(SearchRequest $request): JsonResponse
    {
        $this->authorize('viewAny', Prescription::class);

        $user = auth()->user();
        $prescriptions = ($user->hasRole('admin')
            ? Prescription::query()->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            : $user->prescriptions())
            ->with(['medicaments', 'patient', 'room', 'specialty', 'dispensations.items'])
            ->orderBy('created_at', 'desc');

        if ($request->has('status') && $request->input('status') !== null && $request->input('status') !== '') {
            $prescriptions->where('status', $request->integer('status'));
        }

        if ($request->has('search')) {
            $search = $request->input('search');
            $prescriptions = $prescriptions->where(function ($q) use ($search) {
                $q->whereLike('diagnostic', "%$search%", false)
                    ->orWhereHas('patient', function ($pq) use ($search) {
                        $pq->whereLike('first_name', "%$search%", false)
                            ->orWhereLike('last_name', "%$search%", false)
                            ->orWhereLike('identification', "%$search%", false);
                    });
            });
        }

        return (new PrescriptionCollection($prescriptions->paginate(10)))->response();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PrescriptionRequest $request): JsonResponse
    {
        $this->authorize('create', Prescription::class);

        $data = $request->validated();
        $data['prescription_hash'] = hash('sha256', json_encode($data).Str::random(16).microtime(true));

        $prescription = auth()
            ->user()
            ->prescriptions()
            ->create($data);
        if (! empty($data['medicaments'])) {
            $prescription->medicaments()->sync($data['medicaments']);
        }

        return $this->success(
            __('messages.operation_success'),
            new PrescriptionResource(
                $prescription->load(['medicaments', 'patient', 'room', 'specialty', 'dispensations.items']),
            ),
        );
    }

    /**
     * Display the specified resource.
     */
    public function show(int $prescription): JsonResponse
    {
        $user = auth()->user();
        $prescriptionModel = $user->hasRole('admin')
            ? Prescription::findOrFail($prescription)
            : $user->prescriptions()->findOrFail($prescription);

        $this->authorize('view', $prescriptionModel);

        return $this->success(
            __('messages.operation_success'),
            new PrescriptionResource(
                $prescriptionModel->load(['medicaments', 'patient', 'room', 'specialty', 'user', 'dispensations.items', 'dispensations.dispensedBy']),
            ),
        );
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(
        PrescriptionRequest $request,
        int $prescription,
    ): JsonResponse {
        $user = auth()->user();
        $prescriptionModel = $user->hasRole('admin')
            ? Prescription::where('status', config('custom.prescription.status_keys.draft'))->findOrFail($prescription)
            : $user->prescriptions()->where('status', config('custom.prescription.status_keys.draft'))->findOrFail($prescription);

        $this->authorize('update', $prescriptionModel);

        $data = $request->validated();
        $prescriptionModel->update($data);

        if (! empty($data['medicaments'])) {
            $prescriptionModel->medicaments()->sync($data['medicaments']);
        }

        return $this->success(
            __('messages.operation_success'),
            new PrescriptionResource(
                $prescriptionModel->load(['medicaments', 'patient', 'room', 'specialty', 'dispensations.items']),
            ),
        );
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(int $prescription): JsonResponse
    {
        $user = auth()->user();

        DB::transaction(function () use ($user, $prescription): void {
            $prescriptionModel = $user->hasRole('admin')
                ? Prescription::where('status', config('custom.prescription.status_keys.draft'))->lockForUpdate()->findOrFail($prescription)
                : $user->prescriptions()->where('status', config('custom.prescription.status_keys.draft'))->lockForUpdate()->findOrFail($prescription);

            $this->authorize('delete', $prescriptionModel);
            $prescriptionModel->delete();
        });

        return $this->success(
            __('messages.operation_success'),
        );
    }

    public function finishPrescription(
        FinishPrescriptionRequest $request,
        int $prescription,
        IssuePrescriptionAction $issuePrescription,
        AuditLoggerService $auditLogger
    ): JsonResponse {
        $user = auth()->user();

        if (config('custom.prescription.require_medic_approval', false)
            && ! $user->hasRole('admin')
            && is_null($user->medic_verified_at)) {
            return $this->error(
                'Su cuenta médica está pendiente de verificación por un administrador antes de emitir recetas firmadas.',
                [],
                403
            );
        }

        $prescriptionModel = $user->hasRole('admin')
            ? Prescription::where('status', config('custom.prescription.status_keys.draft'))->findOrFail($prescription)
            : $user->prescriptions()->where('status', config('custom.prescription.status_keys.draft'))->findOrFail($prescription);

        $this->authorize('update', $prescriptionModel);

        if ($request->boolean('async')) {
            IssuePrescriptionJob::dispatch(
                $prescriptionModel,
                $user,
                $request->input('signature'),
                $request->boolean('save_signature') && $request->filled('signature')
            );

            $auditLogger->log('prescription.issue_queued', $prescriptionModel, [
                'patient_id' => $prescriptionModel->patient_id,
            ], $user);

            return response()->json([
                'success' => true,
                'message' => 'La prescripción está siendo procesada y firmada.',
                'data' => new PrescriptionResource(
                    $prescriptionModel->load(['medicaments', 'patient', 'room', 'specialty', 'user', 'dispensations.items'])
                ),
            ], 202);
        }

        $issued = $issuePrescription->execute(
            $prescriptionModel,
            $user,
            $request->input('signature'),
            $request->boolean('save_signature') && $request->filled('signature')
        );

        $auditLogger->log('prescription.issued', $issued, [
            'patient_id' => $issued->patient_id,
            'expires_at' => $issued->expires_at?->toDateString(),
            'prescription_hash' => $issued->prescription_hash,
        ], $user);

        return $this->success(
            __('messages.operation_success'),
            new PrescriptionResource(
                $issued->load(['medicaments', 'patient', 'room', 'specialty', 'user', 'dispensations.items']),
            ),
        );
    }

    public function nullPrescription(int $prescription, AuditLoggerService $auditLogger): JsonResponse
    {
        $user = auth()->user();
        $prescriptionModel = $user->hasRole('admin')
            ? Prescription::where('status', config('custom.prescription.status_keys.active'))->findOrFail($prescription)
            : $user->prescriptions()->where('status', config('custom.prescription.status_keys.active'))->findOrFail($prescription);

        $this->authorize('nullify', $prescriptionModel);

        $prescriptionModel->update([
            'status' => config('custom.prescription.status_keys.nulled'),
        ]);

        $auditLogger->log('prescription.nulled', $prescriptionModel, [
            'patient_id' => $prescriptionModel->patient_id,
        ], $user);

        return $this->success(
            __('messages.operation_success'),
            new PrescriptionResource(
                $prescriptionModel->load(['medicaments', 'patient', 'room', 'specialty', 'user', 'dispensations.items']),
            ),
        );
    }

    /**
     * Clone an existing prescription into a new draft for chronic treatment renewal.
     */
    public function clonePrescription(int $prescription, AuditLoggerService $auditLogger): JsonResponse
    {
        $this->authorize('create', Prescription::class);

        $user = auth()->user();
        $source = ($user->hasRole('admin')
            ? Prescription::query()
            : $user->prescriptions())
            ->with(['medicaments', 'patient'])
            ->findOrFail($prescription);

        $this->authorize('view', $source);

        $cloned = DB::transaction(function () use ($source, $user): Prescription {
            $clone = Prescription::create([
                'user_id' => $user->id,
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

        $auditLogger->log('prescription.cloned', $cloned, [
            'source_prescription_id' => $source->id,
            'patient_id' => $source->patient_id,
        ], $user);

        return $this->success(
            __('messages.operation_success'),
            new PrescriptionResource(
                $cloned->load(['medicaments', 'patient', 'room', 'specialty', 'dispensations.items']),
            ),
        );
    }

    /**
     * Evaluate allergies, interactions, therapeutic duplication, and controlled status in real time.
     */
    public function clinicalCheck(Request $request, ClinicalSafetyService $safetyService): JsonResponse
    {
        $this->authorize('create', Prescription::class);

        $validated = $request->validate([
            'patient_id' => 'nullable|integer|exists:patients,id',
            'allergy' => 'nullable|string|max:1000',
            'medicament_ids' => 'required|array|min:1',
            'medicament_ids.*' => 'integer|exists:medicaments,id',
        ]);

        $patient = null;
        if (! empty($validated['patient_id'])) {
            $user = auth()->user();
            $patient = $user->hasRole('admin')
                ? Patient::findOrFail($validated['patient_id'])
                : $user->patients()->findOrFail($validated['patient_id']);
            $this->authorize('view', $patient);
        }

        $medicaments = Medicament::whereIn('id', $validated['medicament_ids'])->get();
        $result = $safetyService->evaluate($medicaments, $validated['allergy'] ?? null, $patient);

        return $this->success(__('messages.operation_success'), $result);
    }

    /**
     * Display the specified resource.
     */
    public function getFile(string $prescription, FileStorageService $fileStorage)
    {
        $user = auth()->user();
        $allowedStatuses = [
            config('custom.prescription.status_keys.active'),
            config('custom.prescription.status_keys.partially_dispensed'),
            config('custom.prescription.status_keys.fully_dispensed'),
        ];

        $query = $user->hasRole('admin')
            ? Prescription::query()
            : $user->prescriptions();

        $prescriptionModel = $query
            ->whereIn('status', $allowedStatuses)
            ->whereNotNull('expires_at')
            ->with(['signed_file', 'unsigned_file'])
            ->findOrFail($prescription);

        $this->authorize('view', $prescriptionModel);

        $file = $prescriptionModel->signed_file ?? $prescriptionModel->unsigned_file;

        if (! $file || ! $fileStorage->exists($file)) {
            return $this->error(
                __('messages.not_found'),
                404
            );
        }

        return $fileStorage->response($file, "receta_{$prescriptionModel->id}.pdf", [
            'Content-Type' => 'application/pdf',
        ]);
    }

    /**
     * Resend the prescription ready notification email with signed PDF to the patient.
     */
    public function resend(int $prescription): JsonResponse
    {
        $user = auth()->user();
        $prescriptionModel = $user->hasRole('admin')
            ? Prescription::with(['patient', 'signed_file'])->findOrFail($prescription)
            : $user->prescriptions()->with(['patient', 'signed_file'])->findOrFail($prescription);

        $this->authorize('view', $prescriptionModel);

        if ((int) $prescriptionModel->status !== (int) config('custom.prescription.status_keys.active')) {
            return $this->error(
                'Solo se pueden reenviar recetas médicas emitidas y activas.',
                [],
                422
            );
        }

        if (empty($prescriptionModel->patient?->email)) {
            return $this->error(
                'El paciente no tiene una dirección de correo electrónico registrada para el reenvío.',
                [],
                422
            );
        }

        $prescriptionModel->patient->notify(new PrescriptionReadyNotification($prescriptionModel));

        return $this->success(
            __('messages.operation_success')
        );
    }
}

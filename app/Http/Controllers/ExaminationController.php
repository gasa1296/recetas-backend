<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExaminationFileRequest;
use App\Http\Requests\ExaminationRequest;
use App\Http\Resources\ExaminationResource;
use App\Http\Resources\PatientMediaResource;
use App\Models\Examination;
use App\Models\File;
use App\Models\Patient;
use App\Services\Media\FileStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ExaminationController extends Controller
{
    public function __construct(
        protected FileStorageService $fileStorage
    ) {}

    /**
     * Display a listing of the examinations for a patient.
     */
    public function index(Request $request, int $patient): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Examination::class);

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $patientModel = $this->findAuthorizedPatient($patient);

        $query = $patientModel->examinations()->withCount('files')->with(['files.user', 'user']);

        if ($request->filled('type')) {
            $query->type($request->query('type'));
        }

        if ($request->filled('status')) {
            $query->status($request->query('status'));
        }

        if (! empty($validated['from']) || ! empty($validated['to'])) {
            $query->dateRange($validated['from'] ?? null, $validated['to'] ?? null);
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('laboratory_name', 'like', "%{$search}%")
                    ->orWhere('findings', 'like', "%{$search}%");
            });
        }

        $perPage = (int) ($validated['per_page'] ?? 15);
        $examinations = $query->paginate($perPage);

        return ExaminationResource::collection($examinations);
    }

    /**
     * Store a newly created examination for a patient.
     */
    public function store(ExaminationRequest $request, int $patient): JsonResponse
    {
        $this->authorize('create', Examination::class);

        $patientModel = $this->findAuthorizedPatient($patient);

        $data = $request->validated();
        unset($data['file']);

        $data['user_id'] = auth()->id();

        $examination = $patientModel->examinations()->create($data);

        if ($request->hasFile('file')) {
            $this->attachFileToExamination($request->file('file'), $examination, $patientModel);
        }

        return (new ExaminationResource($examination->load(['files.user', 'user', 'patient'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified examination.
     */
    public function show(int $patient, int $examination): ExaminationResource
    {
        $patientModel = $this->findAuthorizedPatient($patient);
        $examinationModel = $patientModel->examinations()->findOrFail($examination);

        $this->authorize('view', $examinationModel);

        return new ExaminationResource(
            $examinationModel->load(['files.user', 'user', 'patient', 'prescription'])
        );
    }

    /**
     * Update the specified examination in storage.
     */
    public function update(ExaminationRequest $request, int $patient, int $examination): ExaminationResource
    {
        $patientModel = $this->findAuthorizedPatient($patient);
        $examinationModel = $patientModel->examinations()->findOrFail($examination);

        $this->authorize('update', $examinationModel);

        $data = $request->validated();
        unset($data['file']);

        $examinationModel->update($data);

        if ($request->hasFile('file')) {
            $this->attachFileToExamination($request->file('file'), $examinationModel, $patientModel);
        }

        return new ExaminationResource($examinationModel->load(['files.user', 'user', 'patient']));
    }

    /**
     * Remove the specified examination from storage.
     */
    public function destroy(int $patient, int $examination): Response
    {
        $patientModel = $this->findAuthorizedPatient($patient);
        $examinationModel = $patientModel->examinations()->findOrFail($examination);

        $this->authorize('delete', $examinationModel);

        $examinationModel->delete();

        return response()->noContent();
    }

    /**
     * Add an additional file attachment to the examination.
     */
    public function addFile(ExaminationFileRequest $request, int $patient, int $examination): JsonResponse
    {
        $patientModel = $this->findAuthorizedPatient($patient);
        $examinationModel = $patientModel->examinations()->findOrFail($examination);

        $this->authorize('update', $examinationModel);

        $file = $this->attachFileToExamination(
            $request->file('file'),
            $examinationModel,
            $patientModel,
            $request->input('title'),
            $request->input('description')
        );

        return (new PatientMediaResource($file->load('user')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Remove a file attachment from the examination.
     */
    public function removeFile(int $patient, int $examination, int $file): Response
    {
        $patientModel = $this->findAuthorizedPatient($patient);
        $examinationModel = $patientModel->examinations()->findOrFail($examination);

        $this->authorize('update', $examinationModel);

        $fileModel = $examinationModel->files()->findOrFail($file);

        $this->fileStorage->deleteFile($fileModel);

        return response()->noContent();
    }

    protected function findAuthorizedPatient(int $patientId): Patient
    {
        $user = auth()->user();

        return $user->hasRole('admin')
            ? Patient::findOrFail($patientId)
            : $user->patients()->findOrFail($patientId);
    }

    /**
     * Helper to store and attach an uploaded file to an examination.
     */
    protected function attachFileToExamination($uploadedFile, Examination $examination, Patient $patient, ?string $title = null, ?string $description = null): File
    {
        $stored = $this->fileStorage->storeUploadedFile($uploadedFile, "patients/{$patient->id}/examinations/{$examination->id}");

        return $examination->files()->create([
            'type' => $stored['type'],
            'category' => File::CATEGORY_EXAMINATION,
            'title' => $title ?: pathinfo($stored['filename'], PATHINFO_FILENAME),
            'description' => $description,
            'mime_type' => $stored['mime_type'],
            'size' => $stored['size'],
            'meta' => [
                'examination_id' => $examination->id,
                'examination_name' => $examination->name,
                'examination_type' => $examination->type,
            ],
            'user_id' => auth()->id(),
            'location' => $stored['location'],
            'path' => $stored['path'],
            'filename' => $stored['filename'],
        ]);
    }
}

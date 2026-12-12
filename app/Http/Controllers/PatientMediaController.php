<?php

namespace App\Http\Controllers;

use App\Http\Requests\PatientMediaUpdateRequest;
use App\Http\Requests\PatientMediaUploadRequest;
use App\Http\Resources\PatientMediaResource;
use App\Models\File;
use App\Models\Patient;
use App\Services\Media\FileStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PatientMediaController extends Controller
{
    public function __construct(
        protected FileStorageService $fileStorage
    ) {}

    /**
     * Display a listing of the media files for a patient.
     */
    public function index(Request $request, Patient $patient): AnonymousResourceCollection
    {
        $this->authorizePatient($patient);

        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $patient->media()->with('user');

        if ($request->filled('category')) {
            $query->where('category', $request->query('category'));
        }

        if ($request->filled('evolution_stage')) {
            $query->where('meta->evolution_stage', $request->query('evolution_stage'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('filename', 'like', "%{$search}%");
            });
        }

        $perPage = (int) ($validated['per_page'] ?? 20);
        $media = $query->paginate($perPage);

        return PatientMediaResource::collection($media);
    }

    /**
     * Store a newly created media file for a patient.
     */
    public function store(PatientMediaUploadRequest $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient);

        $stored = $this->fileStorage->storeUploadedFile($request->file('file'), "patients/{$patient->id}/media");

        $meta = $request->input('meta', []);
        if ($request->filled('evolution_stage')) {
            $meta['evolution_stage'] = $request->input('evolution_stage');
        }

        $file = $patient->media()->create([
            'type' => $stored['type'],
            'category' => $request->input('category'),
            'title' => $request->input('title') ?: pathinfo($stored['filename'], PATHINFO_FILENAME),
            'description' => $request->input('description'),
            'mime_type' => $stored['mime_type'],
            'size' => $stored['size'],
            'meta' => $meta,
            'user_id' => auth()->id(),
            'location' => $stored['location'],
            'path' => $stored['path'],
            'filename' => $stored['filename'],
        ]);

        return (new PatientMediaResource($file->load('user')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified media metadata.
     */
    public function show(Patient $patient, File $file): PatientMediaResource
    {
        $this->validateOwnership($patient, $file, 'view');

        return new PatientMediaResource($file->load('user'));
    }

    /**
     * Stream the specified media file securely with caching and range support.
     */
    public function stream(Patient $patient, File $file): StreamedResponse
    {
        $this->validateOwnership($patient, $file, 'view');

        if (! $this->fileStorage->exists($file)) {
            abort(404, 'El archivo físico no se encuentra disponible.');
        }

        return $this->fileStorage->response($file, $file->filename, [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * Download the specified media file as an attachment.
     */
    public function download(Patient $patient, File $file): StreamedResponse
    {
        $this->validateOwnership($patient, $file, 'view');

        if (! $this->fileStorage->exists($file)) {
            abort(404, 'El archivo físico no se encuentra disponible.');
        }

        return $this->fileStorage->download($file);
    }

    /**
     * Update the specified media file metadata.
     */
    public function update(PatientMediaUpdateRequest $request, Patient $patient, File $file): PatientMediaResource
    {
        $this->validateOwnership($patient, $file, 'update');

        $data = $request->validated();

        if ($request->has('category')) {
            $file->category = $data['category'];
        }

        if ($request->has('title')) {
            $file->title = $data['title'];
        }

        if ($request->has('description')) {
            $file->description = $data['description'];
        }

        $meta = $file->meta ?? [];
        if ($request->has('meta')) {
            $meta = array_merge($meta, $request->input('meta', []));
        }
        if ($request->has('evolution_stage')) {
            $meta['evolution_stage'] = $request->input('evolution_stage');
        }
        $file->meta = $meta;

        $file->save();

        return new PatientMediaResource($file->load('user'));
    }

    /**
     * Remove the specified media file from storage.
     */
    public function destroy(Patient $patient, File $file): Response
    {
        $this->validateOwnership($patient, $file, 'delete');

        $this->fileStorage->deleteFile($file);

        return response()->noContent();
    }

    /**
     * Validate that the file belongs to the requested patient and user is authorized via FilePolicy.
     */
    protected function validateOwnership(Patient $patient, File $file, string $ability = 'view'): void
    {
        $this->authorizePatient($patient);

        if ($file->model_type !== Patient::class || (int) $file->model_id !== (int) $patient->id) {
            abort(404, 'El archivo no pertenece al paciente indicado.');
        }

        if (! auth()->user()->can($ability, $file)) {
            abort(404, 'El archivo no pertenece al paciente indicado.');
        }
    }

    /**
     * Authorize that the patient belongs to the authenticated medic using PatientPolicy.
     */
    protected function authorizePatient(Patient $patient): void
    {
        if (! auth()->user()->can('view', $patient)) {
            abort(404, 'Paciente no encontrado.');
        }
    }
}

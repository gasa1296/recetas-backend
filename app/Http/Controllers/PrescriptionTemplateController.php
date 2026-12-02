<?php

namespace App\Http\Controllers;

use App\Http\Requests\PrescriptionTemplateRequest;
use App\Http\Resources\PrescriptionTemplateResource;
use App\Models\PrescriptionTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PrescriptionTemplateController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PrescriptionTemplate::class);

        $user = auth()->user();
        $query = $user->hasRole('admin')
            ? PrescriptionTemplate::query()->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            : $user->prescriptionTemplates();

        $templates = $query
            ->with('medicaments')
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return $this->success(
            __('messages.operation_success'),
            PrescriptionTemplateResource::collection($templates),
        );
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PrescriptionTemplateRequest $request): JsonResponse
    {
        $this->authorize('create', PrescriptionTemplate::class);

        $data = $request->validated();

        $template = auth()
            ->user()
            ->prescriptionTemplates()
            ->create($data);

        if (! empty($data['medicaments'])) {
            $template->medicaments()->sync($data['medicaments']);
        }

        return $this->success(
            __('messages.operation_success'),
            new PrescriptionTemplateResource($template->loadMissing('medicaments')),
        );
    }

    /**
     * Display the specified resource.
     */
    public function show(int $prescriptionTemplate): JsonResponse
    {
        $user = auth()->user();
        $template = $user->hasRole('admin')
            ? PrescriptionTemplate::findOrFail($prescriptionTemplate)
            : $user->prescriptionTemplates()->findOrFail($prescriptionTemplate);

        $this->authorize('view', $template);

        return $this->success(
            __('messages.operation_success'),
            new PrescriptionTemplateResource($template->loadMissing('medicaments')),
        );
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(
        PrescriptionTemplateRequest $request,
        int $prescriptionTemplate,
    ): JsonResponse {
        $user = auth()->user();
        $template = $user->hasRole('admin')
            ? PrescriptionTemplate::findOrFail($prescriptionTemplate)
            : $user->prescriptionTemplates()->findOrFail($prescriptionTemplate);

        $this->authorize('update', $template);

        $data = $request->validated();
        $template->update($data);

        if (! empty($data['medicaments'])) {
            $template->medicaments()->sync($data['medicaments']);
        }

        return $this->success(
            __('messages.operation_success'),
            new PrescriptionTemplateResource($template->loadMissing('medicaments')),
        );
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(int $prescriptionTemplate): JsonResponse
    {
        $user = auth()->user();
        $template = $user->hasRole('admin')
            ? PrescriptionTemplate::findOrFail($prescriptionTemplate)
            : $user->prescriptionTemplates()->findOrFail($prescriptionTemplate);

        $this->authorize('delete', $template);
        $template->delete();

        return $this->success(
            __('messages.operation_success'),
        );
    }
}

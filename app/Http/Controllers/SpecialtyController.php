<?php

namespace App\Http\Controllers;

use App\Http\Requests\SpecialtyRequest;
use App\Http\Resources\SpecialtyResource;
use App\Models\Specialty;
use Illuminate\Http\JsonResponse;

class SpecialtyController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', Specialty::class);

        $specialty = auth()->user()->specialty;

        if ($specialty) {
            $this->authorize('view', $specialty);
        }

        return $this->success(
            __('messages.operation_success'),
            new SpecialtyResource($specialty),
        );
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SpecialtyRequest $request): JsonResponse
    {
        $this->authorize('create', Specialty::class);

        $user = auth()->user();
        $specialty = $user->specialty()->first();

        if ($specialty) {
            $this->authorize('update', $specialty);
            $specialty->update($request->validated());
        } else {
            $specialty = $user->specialty()->create($request->validated());
        }

        $user->setRelation('specialty', $specialty);

        return $this->success(
            __('messages.operation_success'),
            new SpecialtyResource($specialty),
        );
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(SpecialtyRequest $request): JsonResponse
    {
        $this->authorize('create', Specialty::class);

        $user = auth()->user();
        $specialty = $user->specialty()->first();

        if ($specialty) {
            $this->authorize('update', $specialty);
            $specialty->update($request->validated());
        } else {
            $specialty = $user->specialty()->create($request->validated());
        }

        $user->setRelation('specialty', $specialty);

        return $this->success(
            __('messages.operation_success'),
            new SpecialtyResource($specialty),
        );
    }
}

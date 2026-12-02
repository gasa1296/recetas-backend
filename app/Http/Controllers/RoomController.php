<?php

namespace App\Http\Controllers;

use App\Http\Requests\RoomRequest;
use App\Http\Resources\RoomResource;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoomController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Room::class);

        $user = auth()->user();
        $query = $user->hasRole('admin')
            ? Room::query()->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            : $user->rooms();

        $rooms = $query->paginate(10);

        return $this->success(
            __('messages.operation_success'),
            RoomResource::collection($rooms),
        );
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(RoomRequest $request): JsonResponse
    {
        $this->authorize('create', Room::class);

        $room = auth()->user()->rooms()->create($request->validated());

        return $this->success(
            __('messages.operation_success'),
            new RoomResource($room),
        );
    }

    /**
     * Display the specified resource.
     */
    public function show(int $room): JsonResponse
    {
        $user = auth()->user();
        $roomModel = $user->hasRole('admin')
            ? Room::findOrFail($room)
            : $user->rooms()->findOrFail($room);

        $this->authorize('view', $roomModel);

        return $this->success(
            __('messages.operation_success'),
            new RoomResource($roomModel),
        );
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(RoomRequest $request, int $room): JsonResponse
    {
        $user = auth()->user();
        $roomModel = $user->hasRole('admin')
            ? Room::findOrFail($room)
            : $user->rooms()->findOrFail($room);

        $this->authorize('update', $roomModel);
        $roomModel->update($request->validated());

        return $this->success(
            __('messages.operation_success'),
            new RoomResource($roomModel),
        );
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(int $room): JsonResponse
    {
        $user = auth()->user();
        $roomModel = $user->hasRole('admin')
            ? Room::findOrFail($room)
            : $user->rooms()->findOrFail($room);

        $this->authorize('delete', $roomModel);
        $roomModel->delete();

        return $this->success(__('messages.operation_success'));
    }
}

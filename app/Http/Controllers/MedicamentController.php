<?php

namespace App\Http\Controllers;

use App\Http\Requests\SearchRequest;
use App\Http\Resources\MedicamentCollection;
use App\Models\Medicament;
use Illuminate\Http\JsonResponse;

class MedicamentController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(SearchRequest $request): JsonResponse
    {
        if (! $request->has('search') || trim((string) $request->input('search')) === '') {
            $medicaments = Medicament::paginate(10);

            return (new MedicamentCollection($medicaments))->response();
        }

        $search = trim((string) $request->input('search'));
        $medicaments = Medicament::where(function ($q) use ($search): void {
            $q->whereLike('active_ingredient', "%{$search}%", false)
                ->orWhereLike('type', "%{$search}%", false)
                ->orWhereLike('group', "%{$search}%", false)
                ->orWhereLike('presentation', "%{$search}%", false)
                ->orWhereLike('sanitary_registration', "%{$search}%", false)
                ->orWhereHas('brands', function ($bq) use ($search): void {
                    $bq->whereLike('name', "%{$search}%", false);
                });
        })->paginate(10);

        return (new MedicamentCollection($medicaments))->response();
    }

    /**
     * Display the specified resource.
     */
    public function show(Medicament $medicament): JsonResponse
    {
        return $this->success(__('messages.operation_success'), $medicament->load('brands'));
    }
}

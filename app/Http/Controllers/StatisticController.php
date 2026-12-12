<?php

namespace App\Http\Controllers;

use App\Http\Requests\StatisticsFilterRequest;
use App\Services\Statistics\PrescriptionAnalyticsService;
use Illuminate\Http\JsonResponse;

class StatisticController extends Controller
{
    public function __construct(
        protected PrescriptionAnalyticsService $analyticsService
    ) {}

    /**
     * General KPI metrics.
     */
    public function overview(StatisticsFilterRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->analyticsService->getOverview($request->toFilter()),
        ]);
    }

    /**
     * Statistics by active ingredient / medicament.
     */
    public function byMedicament(StatisticsFilterRequest $request): JsonResponse
    {
        $result = $this->analyticsService->getByMedicament($request->toFilter());

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'total_items' => $result['total_items'],
        ]);
    }

    /**
     * Statistics by recommended brand.
     */
    public function byBrand(StatisticsFilterRequest $request): JsonResponse
    {
        $result = $this->analyticsService->getByBrand($request->toFilter());

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'total_branded' => $result['total_branded'],
        ]);
    }

    /**
     * Statistics by pharmaceutical laboratory.
     */
    public function byLaboratory(StatisticsFilterRequest $request): JsonResponse
    {
        $result = $this->analyticsService->getByLaboratory($request->toFilter());

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'total_items' => $result['total_items'],
        ]);
    }

    /**
     * Statistics by patient (top prescribed patients and adherence indicators).
     */
    public function byPatient(StatisticsFilterRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->analyticsService->getByPatient($request->toFilter()),
        ]);
    }

    /**
     * Monthly or daily prescription timeline.
     */
    public function timeline(StatisticsFilterRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->analyticsService->getTimeline($request->toFilter()),
        ]);
    }

    /**
     * Catalog of laboratories.
     */
    public function laboratories(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->analyticsService->getLaboratoriesCatalog(),
        ]);
    }

    /**
     * Catalog of brands.
     */
    public function brands(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->analyticsService->getBrandsCatalog(),
        ]);
    }
}

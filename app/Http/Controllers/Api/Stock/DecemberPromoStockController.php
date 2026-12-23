<?php

namespace App\Http\Controllers\Api\Stock;

use App\Classes\ApplicationEnvironment;
use App\Http\Controllers\ApiController;
use App\Http\Resources\Api\Stock\StockNewArrivalListResource;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DecemberPromoStockController extends ApiController
{
    public StockService $service;

    public function __construct(StockService $service)
    {
        $this->service = $service;
    }

    public function __invoke(Request $request): JsonResponse
    {
        $search = $request->input('search', $request->input('query'));
        $sort = $request->input('sort');

        if (empty($search)) {
            $page = max(1, (int) $request->input('page', 1));
            $cacheKey = 'december_promo_page:' . ApplicationEnvironment::$stock_model_string . ':' . ($sort ?: 'default') . ':p' . $page;

            $data = Cache::remember($cacheKey, 120, function () use ($sort) {
                return StockNewArrivalListResource::collection(
                    $this->service->getDecemberPromo(null, $sort)
                )->response()->getData(true);
            });

            return $this->sendPaginatedSuccessResponse($data);
        }

        return $this->sendPaginatedSuccessResponse(
            StockNewArrivalListResource::collection(
                $this->service->getDecemberPromo($search, $sort)
            )->response()->getData(true)
        );
    }
}

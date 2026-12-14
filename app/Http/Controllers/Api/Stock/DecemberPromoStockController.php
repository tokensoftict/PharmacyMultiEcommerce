<?php

namespace App\Http\Controllers\Api\Stock;

use App\Http\Controllers\ApiController;
use App\Http\Resources\Api\Stock\StockNewArrivalListResource;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DecemberPromoStockController extends ApiController
{
    public StockService $service;

    public function __construct(StockService $service)
    {
        $this->service = $service;
    }

    public function __invoke(Request $request): JsonResponse
    {
        return $this->sendPaginatedSuccessResponse(
            StockNewArrivalListResource::collection(
                $this->service->getDecemberPromo(
                    $request->input('search', $request->input('query')),
                    $request->input('sort')
                )
            )->response()->getData(true)
        );
    }
}

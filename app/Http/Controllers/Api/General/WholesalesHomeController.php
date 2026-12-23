<?php

namespace App\Http\Controllers\Api\General;

use App\Classes\HomePageApiParser;
use App\Http\Controllers\ApiController;
use App\Http\Resources\Api\General\GeneralResource;
use App\Models\Manufacturer;
use App\Models\NewStockArrival;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

class WholesalesHomeController extends ApiController
{
    public function __invoke()
    {
        $ttl = (int) env('HOME_API_CACHE_TTL', 300);

        if ($ttl > 0) {
            $payload = Cache::remember('home_api:wholesales', $ttl, fn () => $this->sendSuccessResponse($this->buildHomeData())->getData(true)['data']);
            return $this->sendSuccessResponse($payload);
        }

        return $this->sendSuccessResponse($this->buildHomeData());
    }

    private function buildHomeData(): array
    {
        $data = [];
        $components = [
            [
                "component" => "topBrands",
                "type" => "topBrands",
            ],
            [
                "component" => "ImageSlider",
                "type" => "ImageSlider",
            ],
            [
                "component" => "Horizontal_List",
                "type" => "manufacturers",
                "id" => 114,
                "limit" => 15,
                "label" => "PEACE PHARMACEUTICAL STORE",
                "seeAll" => "stock/114/by_manufacturer"
            ],
            /*
               [
                   "component" => "Horizontal_List",
                   "type" => "classifications",
                   "id" => 12,
                   "limit" => 15,
                   "label" => "ANTIMALARIAL",
                   "seeAll" => "stock/12/by_classification"
               ],
              */
            [
                "component" => "FlashDeals",
                "type" => "lowestClassifications",
                "label" => "LOWEST PRICE YOU CAN TRUST",
            ],
            [
                "component" => "Horizontal_List",
                "type" => "manufacturers",
                "id" => 161,
                "limit" => 15,
                "label" => "TUYIL PHARMACEUTICAL STORE",
                "seeAll" => "stock/161/by_manufacturer"
            ],
        ];

        foreach ($components as $component) {
            $data[] = array_merge($component, ["data" => HomePageApiParser::parseProductType($component)]);
        }

        //check for new Arrival
        $checkNewArrivals = [
            "component" => "Horizontal_List",
            "type" => "new_arrivals",
            "id" => "new-arrivals",
            "limit" => 15,
            "label" => "New Arrivals 🛍️",
            "seeAll" => "stock/new-arrivals"
        ];
        $NewArrivalData = HomePageApiParser::parseProductType($checkNewArrivals);
        if ($NewArrivalData->count() > 0) {
            $arrivalData = array_merge($checkNewArrivals, ["data" => $NewArrivalData]);
            $oneData = $data[2];
            $data[2] = $arrivalData;
            $data[] = $oneData;
        }


        $specialOffers = [
            "component" => "Horizontal_List",
            "type" => "specialOffers",
            "id" => "special-offers",
            "limit" => 15,
            "label" => "🔥Special Offers 🎉💥",
            "seeAll" => "stock/special-offers"
        ];


        $offers = HomePageApiParser::parseProductType($specialOffers);
        if ($offers->count() > 0) {
            $offerData = array_merge($specialOffers, ["data" => $offers]);
            $oneData = $data[3];
            $data[3] = $offerData;
            $data[] = $oneData;
        }

        $decemberPromo = [
            "component" => "Horizontal_List",
            "type" => "decemberPromo",
            "id" => "december-promo",
            "limit" => 15,
            "label" => "🔥DECEMBER PROMO 🎉💥",
            "seeAll" => "stock/december-promo",
        ];
        $decemberPromoData = HomePageApiParser::parseProductType($decemberPromo);
        if ($decemberPromoData->count() > 0) {
            $insertAt = $NewArrivalData->count() > 0 ? 3 : 2;
            array_splice($data, $insertAt, 0, [array_merge($decemberPromo, ["data" => $decemberPromoData])]);
        }

        $activePromos = \App\Models\Promotion::where('status_id', status('Approved'))
            ->where('app_id', 5) // Wholesales
            ->where('from_date', '<=', now())
            ->where('end_date', '>=', now())
            ->with(['promotion_items.stock'])
            ->get();

        $carouselItems = [];
        foreach ($activePromos as $promo) {
            $firstImage = null;
            $firstItem = $promo->promotion_items->first();
            if ($firstItem && $firstItem->stock) {
                $firstImage = $firstItem->stock->product_image;
            }

            if (!$firstImage) {
                // Try to find any stock in the promo that has an image
                foreach ($promo->promotion_items as $item) {
                    if ($item->stock && $item->stock->product_image) {
                        $firstImage = $item->stock->product_image;
                        break;
                    }
                }
            }

            $carouselItems[] = [
                "promotionId" => $promo->id,
                "title" => $promo->name,
                "startDate" => $promo->from_date->toIso8601String(),
                "endDate" => $promo->end_date->toIso8601String(),
                "image" => $firstImage ?? asset("logo/no-image.png"),
            ];
        }

        if (count($carouselItems) > 0) {
            array_unshift($data, [
                "component" => "PromoCarousel",
                "type" => "PromoCarousel",
                "data" => $carouselItems,
            ]);
        }

        return array_merge($promos ?? [], $data);
    }
}
